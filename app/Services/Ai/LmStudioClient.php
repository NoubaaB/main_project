<?php

namespace App\Services\Ai;

use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Full-featured LM Studio client supporting native v1/v0 model discovery & loading,
 * lms CLI fallback, OpenAI-compatible chat/JSON completions, and CoT SSE streaming.
 */
class LmStudioClient
{
    public const CACHE_KEY_MODELS = 'lmstudio.llm_models';
    public const CACHE_TTL_SECONDS = 30;

    protected Client $client;
    protected bool $hasCustomClient;
    protected string $rootUrl;
    protected string $apiBaseUrl;
    protected string $apiKey;
    protected string $defaultModel;
    protected int $timeout;
    protected int $connectTimeout;

    /** @var callable|null */
    protected $lmsCommandRunner = null;

    /** @var array<int, array<string, mixed>>|null */
    protected ?array $inMemoryModels = null;

    public function __construct(
        ?Client $client = null,
        ?string $baseUrl = null,
        ?string $apiUrl = null,
        ?string $defaultModel = null,
        ?int $timeout = null
    ) {
        $this->hasCustomClient = ($client !== null);
        $this->timeout = max(5, (int) ($timeout ?? config('services.lmstudio.timeout', 180)));
        $this->connectTimeout = max(2, (int) config('services.lmstudio.connect_timeout', 10));
        $this->apiKey = (string) config('services.lmstudio.api_key', 'lm-studio');
        $this->defaultModel = trim((string) ($defaultModel ?? config('services.lmstudio.model', User::DEFAULT_AI_MODEL)))
            ?: User::DEFAULT_AI_MODEL;

        [$this->rootUrl, $this->apiBaseUrl] = $this->resolveBaseUrls($baseUrl, $apiUrl);

        $this->client = $client ?? new Client([
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
            'http_errors' => false,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);
    }

    public function getRootUrl(): string
    {
        return $this->rootUrl;
    }

    public function getApiBaseUrl(): string
    {
        return $this->apiBaseUrl;
    }

    public function getDefaultModel(): string
    {
        return $this->defaultModel;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    /**
     * Inject an optional CLI command runner for deterministic `lms ls` testing.
     * Callable signature: fn(array $args): ?string (returns stdout or null on failure).
     */
    public function setLmsCommandRunner(?callable $runner): self
    {
        $this->lmsCommandRunner = $runner;

        return $this;
    }

    /**
     * Determine whether a model ID or raw catalog entry is an embedding / rerank model.
     */
    public function isEmbeddingModel(string $id, array $raw = []): bool
    {
        return User::isEmbeddingModelId($id, $raw);
    }

    /**
     * Normalize thinking mode into ['off', 'low', 'medium', 'high'].
     */
    public function normalizeThinkingMode(?string $mode): string
    {
        $clean = strtolower(trim((string) ($mode ?? 'medium')));

        return match ($clean) {
            'off', 'none', 'disabled', 'false', '0' => 'off',
            'low', 'minimal' => 'low',
            'high', 'xhigh', 'max', 'deep' => 'high',
            default => 'medium',
        };
    }

    /**
     * Discover all non-embedding LLM/VLM models from LM Studio (/api/v1/models, /api/v0/models, /v1/models, lms CLI).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listLlmModels(bool $refresh = false): array
    {
        if (!$refresh && !$this->hasCustomClient) {
            $cached = $this->safeCacheGet(self::CACHE_KEY_MODELS);
            if (is_array($cached) && !empty($cached)) {
                $this->inMemoryModels = $cached;
                return $cached;
            }
        }

        if (!$refresh && $this->hasCustomClient && $this->inMemoryModels !== null) {
            return $this->inMemoryModels;
        }

        $discovered = [];

        // 1. Primary: LM Studio native v1 catalog (/api/v1/models)
        //    When a custom mocked client is injected and responds 200 on the first call
        //    (whether shaped as {models: [...]} or {data: [...]}), parse it without extra HTTP calls.
        $v1Native = $this->fetchJsonEndpoint($this->rootUrl . '/api/v1/models', 8);
        if ($v1Native['ok'] && is_array($v1Native['data'])) {
            $items = $v1Native['data']['models'] ?? $v1Native['data']['data'] ?? [];
            if (is_array($items)) {
                $discovered = $this->mergeModelCatalog($discovered, $items);
            }
        }

        // 2. Fallback: LM Studio /api/v0/models then OpenAI /v1/models if primary yielded nothing
        if (empty($discovered) && (!$this->hasCustomClient || !$v1Native['ok'])) {
            $v0 = $this->fetchJsonEndpoint($this->rootUrl . '/api/v0/models', 8);
            if ($v0['ok'] && is_array($v0['data'])) {
                $items = $v0['data']['data'] ?? $v0['data']['models'] ?? [];
                if (is_array($items)) {
                    $discovered = $this->mergeModelCatalog($discovered, $items);
                }
            }

            if (empty($discovered) && (!$this->hasCustomClient || !$v0['ok'])) {
                $openAi = $this->fetchJsonEndpoint($this->apiBaseUrl . '/models', 8);
                if ($openAi['ok'] && is_array($openAi['data'])) {
                    $items = $openAi['data']['data'] ?? $openAi['data']['models'] ?? [];
                    if (is_array($items)) {
                        $discovered = $this->mergeModelCatalog($discovered, $items);
                    }
                }
            }
        }

        // 3. Optional lms CLI fallback (or explicit runner override)
        if (empty($discovered) || $this->lmsCommandRunner !== null) {
            $cliModels = $this->discoverModelsViaLmsCli();
            if (!empty($cliModels)) {
                $discovered = $this->mergeModelCatalog($discovered, $cliModels);
            }
        }

        $models = $this->sortModels(array_values($discovered));
        $this->inMemoryModels = $models;

        if (!$this->hasCustomClient && !empty($models)) {
            $this->safeCachePut(self::CACHE_KEY_MODELS, $models, self::CACHE_TTL_SECONDS);
            $this->safeCachePut(
                'lmstudio.known_live_model_ids',
                array_values(array_column($models, 'id')),
                300
            );
            $aliases = [];
            foreach ($models as $m) {
                $canonicalId = (string) ($m['id'] ?? '');
                foreach (($m['loaded_instances'] ?? []) as $inst) {
                    $instId = trim((string) ($inst['id'] ?? ''));
                    if ($instId !== '' && $canonicalId !== '') {
                        $aliases[strtolower($instId)] = $canonicalId;
                    }
                }
            }
            if (!empty($aliases)) {
                $this->safeCachePut('lmstudio.instance_aliases', $aliases, 300);
            }
        }

        return $models;
    }

    /**
     * Discover models via `lms ls --json` or `lms ls` CLI fallback.
     *
     * @return array<int, array<string, mixed>>
     */
    public function discoverModelsViaLmsCli(): array
    {
        if ($this->hasCustomClient && $this->lmsCommandRunner === null) {
            return [];
        }

        $jsonOut = $this->runLmsCommand(['ls', '--json']);
        if ($jsonOut !== null && trim($jsonOut) !== '') {
            $decoded = json_decode($jsonOut, true);
            if (is_array($decoded)) {
                $items = $decoded['models'] ?? $decoded['data'] ?? $decoded;
                if (is_array($items)) {
                    $normalized = [];
                    foreach ($items as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $entry = $this->normalizeModelEntry($item);
                        if ($entry !== null) {
                            $normalized[] = $entry;
                        }
                    }
                    if (!empty($normalized)) {
                        return $normalized;
                    }
                }
            }
        }

        $textOut = $this->runLmsCommand(['ls']);
        if ($textOut === null || trim($textOut) === '') {
            return [];
        }

        return $this->parseLmsTextTable($textOut);
    }

    /**
     * Resolve a model alias/slug (e.g. "qwen4-35b-a3b" or loaded instance "qwen35b") to its canonical ID.
     */
    public function resolveModelIdAlias(?string $requestedModel, array $availableIds = []): string
    {
        $clean = trim((string) ($requestedModel ?? ''));
        if ($clean === '') {
            return $this->defaultModel;
        }

        $knownModels = $this->inMemoryModels ?? [];
        if (empty($knownModels) && !$this->hasCustomClient) {
            $cached = $this->safeCacheGet(self::CACHE_KEY_MODELS);
            if (is_array($cached)) {
                $knownModels = $cached;
            }
        }

        // First check loaded instance aliases (e.g. "qwen35b" -> "qwen/qwen4-35b-a3b")
        foreach ($knownModels as $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $canonical = (string) ($meta['id'] ?? $meta['key'] ?? '');
            if ($canonical === '') {
                continue;
            }
            if (!empty($meta['instance_id']) && strcasecmp((string) $meta['instance_id'], $clean) === 0) {
                return $canonical;
            }
            foreach (($meta['loaded_instances'] ?? []) as $inst) {
                $instId = (string) ($inst['id'] ?? '');
                if ($instId !== '' && strcasecmp($instId, $clean) === 0) {
                    return $canonical;
                }
            }
            $displayName = (string) ($meta['display_name'] ?? $meta['name'] ?? '');
            if ($displayName !== '' && strcasecmp($displayName, $clean) === 0) {
                return $canonical;
            }
        }

        $mergedIds = array_values(array_unique(array_filter(array_merge(
            $availableIds,
            array_column($knownModels, 'id'),
            [$this->defaultModel]
        ))));

        return User::resolveAiModelAlias($clean, $mergedIds);
    }

    /**
     * Return active loaded (or maximum) context window length for a model from cached/live catalog.
     */
    public function getModelContextLength(string $modelId): ?int
    {
        $clean = trim($modelId);
        if ($clean === '') {
            $clean = $this->defaultModel;
        }

        $catalog = $this->inMemoryModels;
        if ($catalog === null && !$this->hasCustomClient) {
            $cached = $this->safeCacheGet(self::CACHE_KEY_MODELS);
            if (is_array($cached) && !empty($cached)) {
                $catalog = $cached;
                $this->inMemoryModels = $cached;
            } else {
                try {
                    $catalog = $this->listLlmModels(false);
                } catch (\Throwable) {
                    $catalog = [];
                }
            }
        }

        if (!is_array($catalog) || empty($catalog)) {
            return null;
        }

        $matched = $this->findModelInCatalog($clean, $catalog);
        if ($matched === null) {
            $resolved = $this->resolveModelIdAlias($clean, array_column($catalog, 'id'));
            $matched = $this->findModelInCatalog($resolved, $catalog);
        }

        if ($matched === null) {
            return null;
        }

        $ctx = $matched['loaded_context_length'] ?? $matched['max_context_length'] ?? null;

        return ($ctx !== null && (int) $ctx > 0) ? (int) $ctx : null;
    }

    /**
     * Load a model into LM Studio memory if not already loaded.
     *
     * @return array{
     *   loaded: bool,
     *   already_loaded: bool,
     *   model: string,
     *   instance_id: string,
     *   context_length: ?int,
     *   load_time_ms: int
     * }
     */
    public function loadModel(string $modelId, ?int $contextLength = null): array
    {
        $clean = trim($modelId);
        if ($clean === '') {
            $clean = $this->defaultModel;
        }

        if ($this->isEmbeddingModel($clean)) {
            throw new \InvalidArgumentException("Embedding model '{$clean}' cannot be loaded for AI chat.");
        }

        $models = $this->listLlmModels(true);
        $matched = $this->findModelInCatalog($clean, $models);

        if ($matched !== null && !empty($matched['is_loaded']) && !empty($matched['instance_id'])) {
            return [
                'loaded' => true,
                'already_loaded' => true,
                'model' => (string) $matched['id'],
                'instance_id' => (string) $matched['instance_id'],
                'context_length' => $matched['loaded_context_length'] ?? $matched['max_context_length'] ?? $contextLength,
                'load_time_ms' => 0,
            ];
        }

        $targetKey = $matched['id'] ?? $this->resolveModelIdAlias($clean, array_column($models, 'id'));
        if ($this->isEmbeddingModel($targetKey)) {
            throw new \InvalidArgumentException("Embedding model '{$targetKey}' cannot be loaded for AI chat.");
        }

        $payload = [
            'model' => $targetKey,
            'echo_load_config' => true,
        ];
        if ($contextLength !== null && $contextLength > 0) {
            $payload['context_length'] = $contextLength;
        }

        $startedAt = microtime(true);
        $loadTimeout = max($this->timeout, 180);
        $resp = $this->postJsonEndpoint($this->rootUrl . '/api/v1/models/load', $payload, $loadTimeout);

        if ($resp['ok'] && is_array($resp['data'])) {
            return $this->buildLoadResult($resp['data'], $targetKey, $contextLength, $matched, $startedAt);
        }

        // If LM Studio rejects loading due to memory/VRAM guardrail and other models are loaded,
        // unload those non-target instances and retry loading the target model once.
        if (!$resp['ok'] && $this->isResourceGuardrailError((string) ($resp['error'] ?? ''))) {
            $otherInstances = $this->collectOtherLoadedInstanceIds($models, $targetKey);
            if (!empty($otherInstances)) {
                foreach ($otherInstances as $instId) {
                    try {
                        $this->unloadModel($instId);
                    } catch (\Throwable $e) {
                        Log::warning("[LmStudioClient] Guardrail unload failed for '{$instId}': " . $e->getMessage());
                    }
                }

                $retryResp = $this->postJsonEndpoint($this->rootUrl . '/api/v1/models/load', $payload, $loadTimeout);
                if ($retryResp['ok'] && is_array($retryResp['data'])) {
                    return $this->buildLoadResult($retryResp['data'], $targetKey, $contextLength, $matched, $startedAt);
                }
                $resp = $retryResp;
            }
        }

        // Fallback for older LM Studio builds lacking POST /api/v1/models/load:
        // send a minimal 1-token chat completion to trigger JIT model load.
        if (in_array((int) $resp['status'], [404, 405, 501], true)) {
            $warmup = $this->postJsonEndpoint(
                $this->apiBaseUrl . '/chat/completions',
                [
                    'model' => $targetKey,
                    'messages' => [['role' => 'user', 'content' => 'ok']],
                    'max_tokens' => 1,
                    'stream' => false,
                ],
                $loadTimeout
            );

            if ($warmup['ok']) {
                $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->clearModelCache();

                return [
                    'loaded' => true,
                    'already_loaded' => false,
                    'model' => $targetKey,
                    'instance_id' => (string) ($warmup['data']['model'] ?? $targetKey),
                    'context_length' => $contextLength ?? ($matched['max_context_length'] ?? null),
                    'load_time_ms' => max(0, $elapsedMs),
                ];
            }

            throw new \RuntimeException(
                $warmup['error'] ?: "Failed to warm up LM Studio model '{$targetKey}'."
            );
        }

        throw new \RuntimeException(
            $resp['error'] ?: "Failed to load LM Studio model '{$targetKey}' (HTTP {$resp['status']})."
        );
    }

    /**
     * Build a normalized loadModel() success payload and invalidate catalog cache.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $matched
     * @return array{
     *   loaded: bool,
     *   already_loaded: bool,
     *   model: string,
     *   instance_id: string,
     *   context_length: ?int,
     *   load_time_ms: int
     * }
     */
    protected function buildLoadResult(
        array $data,
        string $targetKey,
        ?int $contextLength,
        ?array $matched,
        float $startedAt
    ): array {
        $elapsedMs = isset($data['load_time_seconds'])
            ? (int) round(((float) $data['load_time_seconds']) * 1000)
            : (int) round((microtime(true) - $startedAt) * 1000);

        $instanceId = (string) ($data['instance_id'] ?? $targetKey);
        $resolvedCtx = $data['load_config']['context_length']
            ?? $contextLength
            ?? ($matched['max_context_length'] ?? null);

        $priorModels = $this->inMemoryModels;
        $this->clearModelCache();

        if (is_array($priorModels)) {
            $updated = false;
            foreach ($priorModels as &$entry) {
                if (strcasecmp((string) ($entry['id'] ?? ''), $targetKey) === 0) {
                    $entry['is_loaded'] = true;
                    $entry['state'] = 'loaded';
                    $entry['instance_id'] = $instanceId;
                    if ($resolvedCtx !== null) {
                        $entry['loaded_context_length'] = (int) $resolvedCtx;
                    }
                    $updated = true;
                    break;
                }
            }
            unset($entry);
            if (!$updated) {
                $priorModels[] = [
                    'id' => $targetKey,
                    'key' => $targetKey,
                    'is_loaded' => true,
                    'state' => 'loaded',
                    'instance_id' => $instanceId,
                    'loaded_context_length' => $resolvedCtx !== null ? (int) $resolvedCtx : null,
                ];
            }
            $this->inMemoryModels = $priorModels;
        }

        return [
            'loaded' => true,
            'already_loaded' => false,
            'model' => $targetKey,
            'instance_id' => $instanceId,
            'context_length' => $resolvedCtx !== null ? (int) $resolvedCtx : null,
            'load_time_ms' => max(0, $elapsedMs),
        ];
    }

    protected function isResourceGuardrailError(string $errorText): bool
    {
        return $errorText !== ''
            && (bool) preg_match('/insufficient|memory|guardrail|vram|overload|resources/i', $errorText);
    }

    /**
     * Collect active instance IDs for currently loaded models other than the target model.
     *
     * @param array<int, array<string, mixed>> $models
     * @return array<int, string>
     */
    protected function collectOtherLoadedInstanceIds(array $models, string $targetKey): array
    {
        $ids = [];
        foreach ($models as $entry) {
            if (!is_array($entry) || empty($entry['is_loaded'])) {
                continue;
            }
            $entryId = (string) ($entry['id'] ?? $entry['key'] ?? '');
            if ($entryId === '' || strcasecmp($entryId, $targetKey) === 0) {
                continue;
            }
            foreach (($entry['loaded_instances'] ?? []) as $inst) {
                $instId = trim((string) ($inst['id'] ?? ''));
                if ($instId !== '') {
                    $ids[] = $instId;
                }
            }
            if (empty($entry['loaded_instances']) && !empty($entry['instance_id'])) {
                $ids[] = trim((string) $entry['instance_id']);
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Unload an active model instance from LM Studio memory.
     *
     * @return array{unloaded: bool, instance_id: string}
     */
    public function unloadModel(string $instanceId): array
    {
        $clean = trim($instanceId);
        if ($clean === '') {
            throw new \InvalidArgumentException('Instance ID is required to unload a model.');
        }

        $resp = $this->postJsonEndpoint(
            $this->rootUrl . '/api/v1/models/unload',
            ['instance_id' => $clean],
            30
        );

        if (!$resp['ok']) {
            throw new \RuntimeException(
                $resp['error'] ?: "Failed to unload model instance '{$clean}' (HTTP {$resp['status']})."
            );
        }

        $this->safeCacheForget(self::CACHE_KEY_MODELS);
        if (is_array($this->inMemoryModels)) {
            foreach ($this->inMemoryModels as &$entry) {
                $instances = array_values(array_filter(
                    $entry['loaded_instances'] ?? [],
                    fn ($inst) => strcasecmp((string) ($inst['id'] ?? ''), $clean) !== 0
                ));
                if (count($instances) !== count($entry['loaded_instances'] ?? [])
                    || strcasecmp((string) ($entry['instance_id'] ?? ''), $clean) === 0
                ) {
                    $entry['loaded_instances'] = $instances;
                    $entry['is_loaded'] = !empty($instances);
                    $entry['state'] = !empty($instances) ? 'loaded' : 'not-loaded';
                    $entry['instance_id'] = $instances[0]['id'] ?? null;
                    if (empty($instances)) {
                        $entry['loaded_context_length'] = null;
                    }
                }
            }
            unset($entry);
        }

        return [
            'unloaded' => true,
            'instance_id' => $clean,
        ];
    }

    /**
     * Lightweight server health summary for diagnostics & status badges.
     *
     * @return array<string, mixed>
     */
    public function healthCheck(): array
    {
        try {
            $models = $this->listLlmModels(true);
            $loaded = array_values(array_filter($models, fn (array $m) => !empty($m['is_loaded'])));

            return [
                'online' => !empty($models),
                'url' => $this->rootUrl,
                'api_url' => $this->apiBaseUrl,
                'default_model' => $this->defaultModel,
                'models_count' => count($models),
                'loaded_models' => array_values(array_map(fn (array $m) => [
                    'id' => $m['id'],
                    'instance_id' => $m['instance_id'] ?? $m['id'],
                    'display_name' => $m['display_name'],
                ], $loaded)),
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'online' => false,
                'url' => $this->rootUrl,
                'api_url' => $this->apiBaseUrl,
                'default_model' => $this->defaultModel,
                'models_count' => 0,
                'loaded_models' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Execute a synchronous OpenAI-compatible chat completion.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @return array{
     *   content: string,
     *   reasoning: ?string,
     *   thinking_ms: ?int,
     *   model: string,
     *   execution_model: string,
     *   actual_model: string,
     *   thinking_mode: string,
     *   usage: array<string, mixed>,
     *   finish_reason: ?string,
     *   raw: array<string, mixed>
     * }
     */
    public function chat(array $messages, ?string $model = null, array $options = []): array
    {
        $thinkingMode = $this->normalizeThinkingMode($options['thinking_mode'] ?? 'medium');
        $resolved = $this->resolveExecutionTarget($model);
        $payload = $this->buildChatPayload($messages, $resolved['execution'], $thinkingMode, $options, false);

        $startedAt = microtime(true);
        $resp = $this->sendChatRequestWithRetry($payload, $thinkingMode, false);
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        $json = $resp['data'];
        $choice = $json['choices'][0] ?? [];
        $msg = is_array($choice['message'] ?? null) ? $choice['message'] : [];

        $rawContent = (string) ($msg['content'] ?? '');
        $nativeReasoning = trim((string) ($msg['reasoning_content'] ?? $msg['reasoning'] ?? ''));

        [$cleanAnswer, $inlineReasoning] = $this->splitThinkTags($rawContent);
        $combinedReasoning = $this->combineReasoning($nativeReasoning, $inlineReasoning);

        $thinkingMs = null;
        if ($combinedReasoning !== '') {
            $thinkingMs = $elapsedMs;
        }

        return [
            'content' => $cleanAnswer,
            'reasoning' => $combinedReasoning !== '' ? $combinedReasoning : null,
            'thinking_ms' => $thinkingMs,
            'model' => $resolved['canonical'],
            'execution_model' => $resolved['execution'],
            'actual_model' => (string) ($json['model'] ?? $resolved['execution']),
            'thinking_mode' => $thinkingMode,
            'usage' => is_array($json['usage'] ?? null) ? $json['usage'] : [],
            'finish_reason' => isset($choice['finish_reason']) ? (string) $choice['finish_reason'] : null,
            'raw' => $json,
        ];
    }

    /**
     * Execute a chat completion and parse a structured JSON object/array from the response.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @return array{
     *   ok: bool,
     *   data: ?array<string, mixed>,
     *   content: string,
     *   reasoning: ?string,
     *   model: string,
     *   usage: array<string, mixed>,
     *   error: ?string
     * }
     */
    public function chatJson(array $messages, ?string $model = null, array $options = []): array
    {
        $opts = array_merge([
            'thinking_mode' => 'off',
            'temperature' => 0.1,
        ], $options);

        try {
            $result = $this->chat($messages, $model, $opts);
        } catch (\Throwable $e) {
            // If strict response_format failed on the backend, retry without response_format once
            if (!empty($opts['response_format'])) {
                unset($opts['response_format']);
                $result = $this->chat($messages, $model, $opts);
            } else {
                throw $e;
            }
        }

        $decoded = $this->extractJsonFromText($result['content']);

        return [
            'ok' => is_array($decoded),
            'data' => is_array($decoded) ? $decoded : null,
            'content' => $result['content'],
            'reasoning' => $result['reasoning'],
            'model' => $result['model'],
            'usage' => $result['usage'],
            'error' => is_array($decoded) ? null : 'Unable to parse valid JSON from model response.',
        ];
    }

    /**
     * Stream OpenAI-compatible SSE chat completions, cleanly splitting CoT reasoning from answer text.
     *
     * Supported $callbacks keys:
     *  - onThinkingDelta(string $delta, int $elapsedMs): void
     *  - onThinkingDone(int $elapsedMs, bool $hasReasoning): void
     *  - onAnswerDelta(string $delta): void
     *  - onMeta(array $meta): void
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @param array<string, callable> $callbacks
     * @return array{
     *   content: string,
     *   reasoning: ?string,
     *   thinking_ms: ?int,
     *   total_ms: int,
     *   model: string,
     *   execution_model: string,
     *   actual_model: string,
     *   thinking_mode: string,
     *   usage: array<string, mixed>,
     *   finish_reason: ?string
     * }
     */
    public function streamChat(array $messages, ?string $model = null, array $options = [], array $callbacks = []): array
    {
        $thinkingMode = $this->normalizeThinkingMode($options['thinking_mode'] ?? 'medium');
        $resolved = $this->resolveExecutionTarget($model);
        $payload = $this->buildChatPayload($messages, $resolved['execution'], $thinkingMode, $options, true);

        $onThinkingDelta = $callbacks['onThinkingDelta'] ?? null;
        $onThinkingDone = $callbacks['onThinkingDone'] ?? null;
        $onAnswerDelta = $callbacks['onAnswerDelta'] ?? null;
        $onMeta = $callbacks['onMeta'] ?? null;

        $streamStartedAt = microtime(true);
        $response = $this->openStreamWithRetry($payload, $thinkingMode);
        $body = $response->getBody();

        $fullReasoning = '';
        $fullAnswer = '';
        $usage = [];
        $finishReason = null;
        $actualModel = $resolved['execution'];

        $thinkingStartedAt = null;
        $thinkingElapsedMs = 0;
        $thinkingDoneEmitted = false;
        $metaEmitted = false;

        // Streaming <think>...</think> state machine
        $checkedOpenTag = false;
        $inThinkTag = false;
        $openBuffer = '';
        $closeBuffer = '';

        $emitThinking = function (string $delta) use (
            &$fullReasoning,
            &$thinkingStartedAt,
            &$thinkingElapsedMs,
            $onThinkingDelta
        ): void {
            if ($delta === '') {
                return;
            }
            if ($thinkingStartedAt === null) {
                $thinkingStartedAt = microtime(true);
            }
            $thinkingElapsedMs = max(0, (int) round((microtime(true) - $thinkingStartedAt) * 1000));
            $fullReasoning .= $delta;
            if (is_callable($onThinkingDelta)) {
                $onThinkingDelta($delta, $thinkingElapsedMs);
            }
        };

        $finishThinking = function () use (
            &$thinkingStartedAt,
            &$thinkingElapsedMs,
            &$thinkingDoneEmitted,
            &$fullReasoning,
            $onThinkingDone
        ): void {
            if ($thinkingDoneEmitted) {
                return;
            }
            $thinkingDoneEmitted = true;
            $hasReasoning = ($fullReasoning !== '');
            if ($thinkingStartedAt !== null) {
                $thinkingElapsedMs = max($thinkingElapsedMs, (int) round((microtime(true) - $thinkingStartedAt) * 1000));
            }
            if (is_callable($onThinkingDone)) {
                $onThinkingDone($thinkingElapsedMs, $hasReasoning);
            }
        };

        $emitAnswer = function (string $delta) use (
            &$fullAnswer,
            $finishThinking,
            $onAnswerDelta
        ): void {
            if ($delta === '') {
                return;
            }
            $finishThinking();
            $fullAnswer .= $delta;
            if (is_callable($onAnswerDelta)) {
                $onAnswerDelta($delta);
            }
        };

        $processContentChunk = function (string $chunk) use (
            &$checkedOpenTag,
            &$inThinkTag,
            &$openBuffer,
            &$closeBuffer,
            $emitThinking,
            $emitAnswer,
            $finishThinking
        ): void {
            if ($chunk === '') {
                return;
            }

            if (!$checkedOpenTag) {
                $openBuffer .= $chunk;
                $trimmed = ltrim($openBuffer);
                if ($trimmed === '') {
                    return;
                }

                $lower = strtolower($trimmed);
                if (str_starts_with($lower, '<think>')) {
                    $checkedOpenTag = true;
                    $inThinkTag = true;
                    $after = substr($trimmed, 7);
                    $openBuffer = '';
                    if ($after !== '') {
                        $chunk = $after;
                    } else {
                        return;
                    }
                } elseif (str_starts_with('<think>', $lower)) {
                    // Still waiting to see whether partial prefix completes "<think>"
                    return;
                } else {
                    $checkedOpenTag = true;
                    $flush = $openBuffer;
                    $openBuffer = '';
                    $emitAnswer($flush);
                    return;
                }
            }

            if (!$inThinkTag) {
                $emitAnswer($chunk);
                return;
            }

            // Inside <think>...</think>: hold back up to 7 chars so split "</think>" is never leaked
            $combined = $closeBuffer . $chunk;
            $closeBuffer = '';
            $closePos = stripos($combined, '</think>');

            if ($closePos !== false) {
                $thinkPart = substr($combined, 0, $closePos);
                $afterPart = ltrim(substr($combined, $closePos + 8), "\r\n");
                $emitThinking($thinkPart);
                $inThinkTag = false;
                $finishThinking();
                if ($afterPart !== '') {
                    $emitAnswer($afterPart);
                }
                return;
            }

            $tailKeep = 7;
            if (strlen($combined) > $tailKeep) {
                $safeLen = strlen($combined) - $tailKeep;
                $emitThinking(substr($combined, 0, $safeLen));
                $closeBuffer = substr($combined, $safeLen);
            } else {
                $closeBuffer = $combined;
            }
        };

        $lineBuffer = '';
        $emptyReads = 0;
        while (!$body->eof()) {
            $bytes = $body->read(4096);
            if ($bytes === '') {
                if ($body->eof() || ++$emptyReads > 50) {
                    break;
                }
                continue;
            }
            $emptyReads = 0;
            $lineBuffer .= $bytes;

            while (($nlPos = strpos($lineBuffer, "\n")) !== false) {
                $line = trim(substr($lineBuffer, 0, $nlPos));
                $lineBuffer = substr($lineBuffer, $nlPos + 1);

                if ($line === '' || str_starts_with($line, ':')) {
                    continue;
                }

                if (!str_starts_with($line, 'data:')) {
                    continue;
                }

                $dataStr = trim(substr($line, 5));
                if ($dataStr === '[DONE]') {
                    break 2;
                }

                $event = json_decode($dataStr, true);
                if (!is_array($event)) {
                    continue;
                }

                if (!empty($event['model'])) {
                    $actualModel = (string) $event['model'];
                    if (!$metaEmitted && is_callable($onMeta)) {
                        $metaEmitted = true;
                        $onMeta([
                            'model' => $resolved['canonical'],
                            'execution_model' => $resolved['execution'],
                            'actual_model' => $actualModel,
                        ]);
                    }
                }

                if (isset($event['usage']) && is_array($event['usage'])) {
                    $usage = $event['usage'];
                }

                $choice = $event['choices'][0] ?? null;
                if (!is_array($choice)) {
                    continue;
                }

                if (!empty($choice['finish_reason'])) {
                    $finishReason = (string) $choice['finish_reason'];
                }

                $delta = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];

                $nativeReasoningDelta = (string) ($delta['reasoning_content'] ?? $delta['reasoning'] ?? '');
                if ($nativeReasoningDelta !== '') {
                    $emitThinking($nativeReasoningDelta);
                }

                $contentDelta = (string) ($delta['content'] ?? '');
                if ($contentDelta !== '') {
                    $processContentChunk($contentDelta);
                }
            }
        }

        // Flush any remaining buffers at EOF
        if ($openBuffer !== '') {
            $checkedOpenTag = true;
            $emitAnswer($openBuffer);
            $openBuffer = '';
        }

        if ($closeBuffer !== '') {
            if ($inThinkTag) {
                $emitThinking($closeBuffer);
                $inThinkTag = false;
            } else {
                $emitAnswer($closeBuffer);
            }
            $closeBuffer = '';
        }

        $finishThinking();

        $cleanReasoning = trim($fullReasoning);

        return [
            'content' => trim($fullAnswer),
            'reasoning' => $cleanReasoning !== '' ? $cleanReasoning : null,
            'thinking_ms' => $cleanReasoning !== '' ? $thinkingElapsedMs : null,
            'total_ms' => max(0, (int) round((microtime(true) - $streamStartedAt) * 1000)),
            'model' => $resolved['canonical'],
            'execution_model' => $resolved['execution'],
            'actual_model' => $actualModel,
            'thinking_mode' => $thinkingMode,
            'usage' => $usage,
            'finish_reason' => $finishReason,
        ];
    }

    /**
     * Resolve base root URL (http://host:port) and OpenAI API base URL (http://host:port/v1).
     *
     * @return array{0: string, 1: string}
     */
    protected function resolveBaseUrls(?string $baseUrl, ?string $apiUrl): array
    {
        $rawUrl = rtrim(trim((string) ($baseUrl ?? config('services.lmstudio.url', 'http://192.168.1.160'))), '/');
        $rawApi = rtrim(trim((string) ($apiUrl ?? config('services.lmstudio.api_url', ''))), '/');
        $defaultPort = (int) config('services.lmstudio.port', 1234);

        if ($baseUrl !== null) {
            $root = preg_replace('#/v1$#i', '', $rawUrl);
            $root = rtrim((string) $root, '/');
            if (parse_url($root, PHP_URL_PORT) === null && $defaultPort > 0 && $rawApi !== '') {
                $apiPort = parse_url($rawApi, PHP_URL_PORT);
                if ($apiPort !== null) {
                    $root .= ':' . $apiPort;
                }
            }
            $api = $apiUrl !== null ? $this->ensureV1Suffix($rawApi) : ($root . '/v1');

            return [$root, $api];
        }

        if ($rawUrl !== '' && str_ends_with(strtolower($rawUrl), '/v1')) {
            $root = rtrim((string) preg_replace('#/v1$#i', '', $rawUrl), '/');
            $api = $rawApi !== '' ? $this->ensureV1Suffix($rawApi) : ($root . '/v1');

            return [$root, $api];
        }

        $urlPort = $rawUrl !== '' ? parse_url($rawUrl, PHP_URL_PORT) : null;
        $urlHost = $rawUrl !== '' ? parse_url($rawUrl, PHP_URL_HOST) : null;
        $apiHost = $rawApi !== '' ? parse_url($rawApi, PHP_URL_HOST) : null;

        if ($urlPort === null) {
            // e.g. LM_STUDIO_URL=http://192.168.1.160 & LM_STUDIO_API_URL=http://192.168.1.160:1234/v1
            if ($rawApi !== '' && ($urlHost === null || $apiHost === $urlHost)) {
                $root = rtrim((string) preg_replace('#/v1$#i', '', $rawApi), '/');
                return [$root, $this->ensureV1Suffix($rawApi)];
            }

            $root = $rawUrl !== '' ? ($rawUrl . ':' . $defaultPort) : ('http://127.0.0.1:' . $defaultPort);
            return [$root, $root . '/v1'];
        }

        $root = $rawUrl;
        if ($rawApi !== '' && $apiHost === $urlHost && parse_url($rawApi, PHP_URL_PORT) === $urlPort) {
            $api = $this->ensureV1Suffix($rawApi);
        } else {
            $api = $root . '/v1';
        }

        return [$root, $api];
    }

    protected function ensureV1Suffix(string $url): string
    {
        $trimmed = rtrim($url, '/');
        if ($trimmed === '') {
            return '';
        }

        return str_ends_with(strtolower($trimmed), '/v1') ? $trimmed : ($trimmed . '/v1');
    }

    /**
     * Resolve requested model to canonical ID and active loaded instance ID (when known).
     *
     * @return array{canonical: string, execution: string}
     */
    protected function resolveExecutionTarget(?string $requestedModel): array
    {
        $clean = trim((string) ($requestedModel ?? ''));
        if ($clean === '') {
            $clean = $this->defaultModel;
        }

        if ($this->isEmbeddingModel($clean)) {
            throw new \InvalidArgumentException("Embedding model '{$clean}' cannot be used for chat inference.");
        }

        $known = $this->inMemoryModels;
        if ($known === null && !$this->hasCustomClient) {
            $cached = $this->safeCacheGet(self::CACHE_KEY_MODELS);
            $known = is_array($cached) ? $cached : $this->listLlmModels(false);
        }

        $catalog = is_array($known) ? $known : [];
        $canonical = $this->resolveModelIdAlias($clean, array_column($catalog, 'id'));
        if ($this->isEmbeddingModel($canonical)) {
            throw new \InvalidArgumentException("Embedding model '{$canonical}' cannot be used for chat inference.");
        }

        $matched = $this->findModelInCatalog($canonical, $catalog)
            ?? $this->findModelInCatalog($clean, $catalog);

        if ($matched !== null && !empty($matched['instance_id'])) {
            return [
                'canonical' => (string) $matched['id'],
                'execution' => (string) $matched['instance_id'],
            ];
        }

        return [
            'canonical' => $canonical,
            'execution' => $canonical,
        ];
    }

    /**
     * Build OpenAI-compatible /v1/chat/completions payload.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    protected function buildChatPayload(
        array $messages,
        string $model,
        string $thinkingMode,
        array $options,
        bool $stream
    ): array {
        $effort = match ($thinkingMode) {
            'off' => 'none',
            'low' => 'low',
            'high' => 'high',
            default => 'medium',
        };

        $payload = [
            'model' => $model,
            'messages' => array_values($messages),
            'stream' => $stream,
            'reasoning_effort' => $effort,
        ];

        if (isset($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        } else {
            $payload['temperature'] = $thinkingMode === 'off' ? 0.2 : 0.3;
        }

        if (!empty($options['max_tokens'])) {
            $payload['max_tokens'] = (int) $options['max_tokens'];
        }

        if (isset($options['top_p'])) {
            $payload['top_p'] = (float) $options['top_p'];
        }

        if (!empty($options['stop'])) {
            $payload['stop'] = $options['stop'];
        }

        if (!empty($options['response_format']) && is_array($options['response_format'])) {
            $payload['response_format'] = $options['response_format'];
        }

        return $payload;
    }

    /**
     * Execute synchronous chat completion with automatic retry if server rejects `reasoning_effort`.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string}
     */
    protected function sendChatRequestWithRetry(array $payload, string $thinkingMode, bool $stream): array
    {
        $resp = $this->postJsonEndpoint($this->apiBaseUrl . '/chat/completions', $payload, $this->timeout);
        if ($resp['ok'] && is_array($resp['data'])) {
            return $resp;
        }

        if ($this->shouldRetryWithoutReasoningEffort((int) $resp['status'], (string) ($resp['error'] ?? ''))) {
            $retryPayload = $this->stripReasoningEffortFallback($payload, $thinkingMode);
            $retryResp = $this->postJsonEndpoint($this->apiBaseUrl . '/chat/completions', $retryPayload, $this->timeout);
            if ($retryResp['ok'] && is_array($retryResp['data'])) {
                return $retryResp;
            }
            $resp = $retryResp;
        }

        throw new \RuntimeException(
            $resp['error'] ?: "LM Studio chat request failed (HTTP {$resp['status']})."
        );
    }

    /**
     * Open SSE stream with automatic retry if server rejects `reasoning_effort`.
     *
     * @param array<string, mixed> $payload
     */
    protected function openStreamWithRetry(array $payload, string $thinkingMode): \Psr\Http\Message\ResponseInterface
    {
        try {
            $response = $this->client->post($this->apiBaseUrl . '/chat/completions', [
                'json' => $payload,
                'stream' => true,
                'timeout' => $this->timeout,
                'connect_timeout' => $this->connectTimeout,
                'headers' => $this->authHeaders(['Accept' => 'text/event-stream']),
            ]);

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return $response;
            }

            $errBody = (string) $response->getBody();
            if ($this->shouldRetryWithoutReasoningEffort($status, $errBody)) {
                $retryPayload = $this->stripReasoningEffortFallback($payload, $thinkingMode);
                $retryResp = $this->client->post($this->apiBaseUrl . '/chat/completions', [
                    'json' => $retryPayload,
                    'stream' => true,
                    'timeout' => $this->timeout,
                    'connect_timeout' => $this->connectTimeout,
                    'headers' => $this->authHeaders(['Accept' => 'text/event-stream']),
                ]);
                if ($retryResp->getStatusCode() >= 200 && $retryResp->getStatusCode() < 300) {
                    return $retryResp;
                }
                throw new \RuntimeException($this->extractHttpErrorMessage((string) $retryResp->getBody(), $retryResp->getStatusCode()));
            }

            throw new \RuntimeException($this->extractHttpErrorMessage($errBody, $status));
        } catch (ClientException $e) {
            $status = $e->getResponse()?->getStatusCode() ?? 400;
            $errBody = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

            if ($this->shouldRetryWithoutReasoningEffort($status, $errBody)) {
                $retryPayload = $this->stripReasoningEffortFallback($payload, $thinkingMode);
                $retryResp = $this->client->post($this->apiBaseUrl . '/chat/completions', [
                    'json' => $retryPayload,
                    'stream' => true,
                    'timeout' => $this->timeout,
                    'connect_timeout' => $this->connectTimeout,
                    'headers' => $this->authHeaders(['Accept' => 'text/event-stream']),
                ]);
                if ($retryResp->getStatusCode() >= 200 && $retryResp->getStatusCode() < 300) {
                    return $retryResp;
                }
            }

            throw new \RuntimeException($this->extractHttpErrorMessage($errBody, $status), 0, $e);
        } catch (GuzzleException $e) {
            throw new \RuntimeException('LM Studio streaming request failed: ' . $e->getMessage(), 0, $e);
        }
    }

    protected function shouldRetryWithoutReasoningEffort(int $status, string $errorText): bool
    {
        if (!in_array($status, [400, 404, 422], true)) {
            return false;
        }

        return (bool) preg_match('/reasoning_effort|reasoning|unsupported|unknown\s+field|unrecognized/i', $errorText);
    }

    /**
     * Strip `reasoning_effort` for older servers and inject `/no_think` on the last user message when mode=off.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function stripReasoningEffortFallback(array $payload, string $thinkingMode): array
    {
        unset($payload['reasoning_effort']);

        if ($thinkingMode === 'off' && !empty($payload['messages']) && is_array($payload['messages'])) {
            for ($i = count($payload['messages']) - 1; $i >= 0; $i--) {
                if (($payload['messages'][$i]['role'] ?? '') === 'user') {
                    $content = $payload['messages'][$i]['content'] ?? '';
                    if (is_string($content) && !str_contains($content, '/no_think')) {
                        $payload['messages'][$i]['content'] = rtrim($content) . "\n/no_think";
                    }
                    break;
                }
            }
        }

        return $payload;
    }

    /**
     * Merge raw model entries into an associative map keyed by canonical model ID, filtering out embeddings.
     *
     * @param array<string, array<string, mixed>> $acc
     * @param array<int, mixed> $items
     * @return array<string, array<string, mixed>>
     */
    protected function mergeModelCatalog(array $acc, array $items): array
    {
        foreach ($items as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $entry = $this->normalizeModelEntry($raw);
            if ($entry === null) {
                continue;
            }
            $key = $entry['id'];
            if (!isset($acc[$key])) {
                $acc[$key] = $entry;
            } else {
                $acc[$key] = $this->mergeModelEntries($acc[$key], $entry);
            }
        }

        return $acc;
    }

    /**
     * Normalize a single model payload from /api/v1/models, /api/v0/models, /v1/models, or `lms ls`.
     * Returns null for embedding / rerank models or invalid entries.
     *
     * @return array<string, mixed>|null
     */
    protected function normalizeModelEntry(array $raw): ?array
    {
        $id = trim((string) ($raw['key'] ?? $raw['id'] ?? $raw['model'] ?? $raw['path'] ?? ''));
        if ($id === '' || $this->isEmbeddingModel($id, $raw)) {
            return null;
        }

        $displayProbe = trim((string) ($raw['display_name'] ?? $raw['name'] ?? ''));
        if ($displayProbe !== '' && $this->isEmbeddingModel($displayProbe, $raw)) {
            return null;
        }

        $slug = str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id;
        $displayName = $displayProbe !== '' ? $displayProbe : $this->humanizeModelName($slug);

        $rawType = strtolower(trim((string) ($raw['type'] ?? $raw['model_type'] ?? 'llm')));
        $type = in_array($rawType, ['vlm', 'llm'], true) ? $rawType : 'llm';

        $publisher = isset($raw['publisher']) && is_string($raw['publisher']) && trim($raw['publisher']) !== ''
            ? trim($raw['publisher'])
            : (str_contains($id, '/') ? substr($id, 0, strpos($id, '/')) : null);

        $architecture = isset($raw['architecture']) && is_string($raw['architecture'])
            ? trim($raw['architecture'])
            : (isset($raw['arch']) && is_string($raw['arch']) ? trim($raw['arch']) : null);

        $quantization = null;
        if (is_array($raw['quantization'] ?? null)) {
            $quantization = isset($raw['quantization']['name']) ? (string) $raw['quantization']['name'] : null;
        } elseif (!empty($raw['quantization']) && is_string($raw['quantization'])) {
            $quantization = trim($raw['quantization']);
        }

        $paramsString = isset($raw['params_string']) && is_string($raw['params_string']) && trim($raw['params_string']) !== ''
            ? trim($raw['params_string'])
            : (isset($raw['params']) && is_string($raw['params']) ? trim($raw['params']) : null);

        $maxContext = isset($raw['max_context_length'])
            ? (int) $raw['max_context_length']
            : (isset($raw['context_length']) ? (int) $raw['context_length'] : null);

        $loadedInstances = [];
        $loadedCtx = isset($raw['loaded_context_length']) ? (int) $raw['loaded_context_length'] : null;

        if (!empty($raw['loaded_instances']) && is_array($raw['loaded_instances'])) {
            foreach ($raw['loaded_instances'] as $inst) {
                if (!is_array($inst)) {
                    continue;
                }
                $instId = trim((string) ($inst['id'] ?? ''));
                if ($instId === '') {
                    continue;
                }
                $cfg = is_array($inst['config'] ?? null) ? $inst['config'] : [];
                if ($loadedCtx === null && isset($cfg['context_length'])) {
                    $loadedCtx = (int) $cfg['context_length'];
                }
                $loadedInstances[] = [
                    'id' => $instId,
                    'engine' => $inst['engine'] ?? null,
                    'config' => $cfg,
                ];
            }
        }

        $stateRaw = strtolower(trim((string) ($raw['state'] ?? '')));
        $isLoaded = !empty($loadedInstances) || $stateRaw === 'loaded' || !empty($raw['is_loaded']);
        if ($isLoaded && empty($loadedInstances)) {
            $loadedInstances[] = [
                'id' => $id,
                'engine' => null,
                'config' => $loadedCtx !== null ? ['context_length' => $loadedCtx] : [],
            ];
        }

        $instanceId = $loadedInstances[0]['id'] ?? ($isLoaded ? $id : null);

        $capabilities = $raw['capabilities'] ?? null;
        $supportsVision = $type === 'vlm';
        $supportsTools = false;
        $supportsReasoning = null;
        $reasoningOptions = null;

        if (is_array($capabilities)) {
            if (array_key_exists('vision', $capabilities)) {
                $supportsVision = (bool) $capabilities['vision'];
            } elseif (in_array('vision', $capabilities, true)) {
                $supportsVision = true;
            }

            if (array_key_exists('trained_for_tool_use', $capabilities)) {
                $supportsTools = (bool) $capabilities['trained_for_tool_use'];
            } elseif (array_key_exists('tool_use', $capabilities)) {
                $supportsTools = (bool) $capabilities['tool_use'];
            } elseif (in_array('tool_use', $capabilities, true)) {
                $supportsTools = true;
            }

            if (array_key_exists('reasoning', $capabilities)) {
                $rCap = $capabilities['reasoning'];
                if (is_bool($rCap)) {
                    $supportsReasoning = $rCap;
                } elseif (is_array($rCap)) {
                    $allowed = $rCap['allowed_options'] ?? $rCap['options'] ?? [];
                    if (is_array($allowed)) {
                        $reasoningOptions = array_values(array_map('strval', $allowed));
                        $nonOff = array_filter($reasoningOptions, fn ($opt) => !in_array(strtolower($opt), ['off', 'none', 'false'], true));
                        $supportsReasoning = !empty($nonOff);
                    } else {
                        $supportsReasoning = true;
                    }
                }
            }
        }

        if (isset($raw['supports_vision'])) {
            $supportsVision = (bool) $raw['supports_vision'];
        }
        if (isset($raw['supports_tools'])) {
            $supportsTools = (bool) $raw['supports_tools'];
        }
        if (isset($raw['supports_reasoning'])) {
            $supportsReasoning = (bool) $raw['supports_reasoning'];
        }
        if ($supportsReasoning === null) {
            $supportsReasoning = $this->inferReasoningSupport($id, $architecture);
        }

        $thinkingModes = $supportsReasoning ? ['off', 'low', 'medium', 'high'] : ['off'];
        $isDefault = strcasecmp($id, $this->defaultModel) === 0;

        return [
            'id' => $id,
            'key' => $id,
            'slug' => $slug,
            'name' => $displayName,
            'display_name' => $displayName,
            'publisher' => $publisher,
            'type' => $type,
            'architecture' => $architecture,
            'quantization' => $quantization,
            'params_string' => $paramsString,
            'max_context_length' => $maxContext,
            'loaded_context_length' => $loadedCtx,
            'loaded_instances' => $loadedInstances,
            'instance_id' => $instanceId,
            'is_loaded' => $isLoaded,
            'state' => $isLoaded ? 'loaded' : 'not-loaded',
            'is_default' => $isDefault,
            'is_embedding' => false,
            'supports_reasoning' => $supportsReasoning,
            'reasoning_options' => $reasoningOptions,
            'thinking_modes' => $thinkingModes,
            'supports_vision' => $supportsVision,
            'supports_tools' => $supportsTools,
            'tag' => $isLoaded ? 'LM Studio • Loaded' : 'LM Studio',
        ];
    }

    /**
     * Merge metadata from two sources for the same canonical model ID.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    protected function mergeModelEntries(array $base, array $incoming): array
    {
        $isLoaded = !empty($base['is_loaded']) || !empty($incoming['is_loaded']);
        $instances = !empty($base['loaded_instances']) ? $base['loaded_instances'] : ($incoming['loaded_instances'] ?? []);
        $supportsReasoning = !empty($base['supports_reasoning']) || !empty($incoming['supports_reasoning']);

        return array_merge($base, array_filter($incoming, fn ($v) => $v !== null && $v !== '' && $v !== []), [
            'id' => $base['id'],
            'key' => $base['key'],
            'is_loaded' => $isLoaded,
            'state' => $isLoaded ? 'loaded' : 'not-loaded',
            'loaded_instances' => $instances,
            'instance_id' => $base['instance_id'] ?? $incoming['instance_id'] ?? null,
            'supports_reasoning' => $supportsReasoning,
            'thinking_modes' => $supportsReasoning ? ['off', 'low', 'medium', 'high'] : ['off'],
            'tag' => $isLoaded ? 'LM Studio • Loaded' : 'LM Studio',
        ]);
    }

    protected function inferReasoningSupport(string $id, ?string $architecture): bool
    {
        $probe = strtolower($id . ' ' . ($architecture ?? ''));

        return (bool) preg_match('/(?:qwen[34]|qwq|deepseek[-_]?r1|\br1\b|gpt-oss|reasoning|think|\bo[134]\b)/i', $probe);
    }

    protected function humanizeModelName(string $slug): string
    {
        $clean = str_replace(['-', '_'], ' ', $slug);
        return ucwords($clean);
    }

    /**
     * @param array<int, array<string, mixed>> $models
     * @return array<int, array<string, mixed>>
     */
    protected function sortModels(array $models): array
    {
        usort($models, function (array $a, array $b): int {
            $loadedCmp = ((int) !empty($b['is_loaded'])) <=> ((int) !empty($a['is_loaded']));
            if ($loadedCmp !== 0) {
                return $loadedCmp;
            }
            $defaultCmp = ((int) !empty($b['is_default'])) <=> ((int) !empty($a['is_default']));
            if ($defaultCmp !== 0) {
                return $defaultCmp;
            }

            return strcasecmp((string) ($a['display_name'] ?? $a['id']), (string) ($b['display_name'] ?? $b['id']));
        });

        return $models;
    }

    /**
     * Match a model entry inside a discovered catalog by key, alias, slug, or loaded instance ID.
     *
     * @param array<int, array<string, mixed>> $catalog
     * @return array<string, mixed>|null
     */
    protected function findModelInCatalog(string $query, array $catalog): ?array
    {
        $needle = strtolower(trim($query));
        if ($needle === '') {
            return null;
        }
        $needleSlug = str_contains($needle, '/') ? substr($needle, strrpos($needle, '/') + 1) : $needle;

        foreach ($catalog as $entry) {
            $id = strtolower((string) ($entry['id'] ?? ''));
            $slug = strtolower((string) ($entry['slug'] ?? ''));
            $instId = strtolower((string) ($entry['instance_id'] ?? ''));

            if ($id === $needle || $slug === $needle || ($instId !== '' && $instId === $needle)) {
                return $entry;
            }

            foreach (($entry['loaded_instances'] ?? []) as $inst) {
                if (strtolower((string) ($inst['id'] ?? '')) === $needle) {
                    return $entry;
                }
            }
        }

        foreach ($catalog as $entry) {
            $slug = strtolower((string) ($entry['slug'] ?? ''));
            if ($slug === $needleSlug) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Split `<think>...</think>` blocks cleanly out of text.
     *
     * @return array{0: string, 1: string} [cleanAnswer, reasoning]
     */
    public function splitThinkTags(string $content): array
    {
        if (!str_contains(strtolower($content), '<think>')) {
            return [trim($content), ''];
        }

        $reasoningChunks = [];
        $clean = preg_replace_callback('/<think>(.*?)<\/think>/is', function (array $matches) use (&$reasoningChunks): string {
            $thought = trim((string) ($matches[1] ?? ''));
            if ($thought !== '') {
                $reasoningChunks[] = $thought;
            }
            return '';
        }, $content);

        // Handle unclosed trailing/leading `<think>` tag if truncated by max_tokens
        if (is_string($clean) && preg_match('/<think>(.*)$/is', $clean, $unclosed)) {
            $thought = trim((string) ($unclosed[1] ?? ''));
            if ($thought !== '') {
                $reasoningChunks[] = $thought;
            }
            $clean = preg_replace('/<think>.*$/is', '', $clean);
        }

        return [
            trim((string) $clean),
            trim(implode("\n\n", $reasoningChunks)),
        ];
    }

    protected function combineReasoning(string $native, string $inline): string
    {
        if ($native !== '' && $inline !== '') {
            return $native === $inline ? $native : ($native . "\n\n" . $inline);
        }

        return $native !== '' ? $native : $inline;
    }

    /**
     * Extract JSON object/array from markdown-fenced or prose-wrapped LLM output.
     *
     * @return array<string, mixed>|null
     */
    protected function extractJsonFromText(string $text): ?array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        $direct = json_decode($trimmed, true);
        if (is_array($direct)) {
            return $direct;
        }

        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $trimmed, $fence)) {
            $fenced = json_decode(trim($fence[1]), true);
            if (is_array($fenced)) {
                return $fenced;
            }
        }

        $firstBrace = strpos($trimmed, '{');
        $lastBrace = strrpos($trimmed, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $slice = substr($trimmed, $firstBrace, $lastBrace - $firstBrace + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $firstBracket = strpos($trimmed, '[');
        $lastBracket = strrpos($trimmed, ']');
        if ($firstBracket !== false && $lastBracket !== false && $lastBracket > $firstBracket) {
            $slice = substr($trimmed, $firstBracket, $lastBracket - $firstBracket + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    protected function clearModelCache(): void
    {
        $this->inMemoryModels = null;
        if (!$this->hasCustomClient) {
            $this->safeCacheForget(self::CACHE_KEY_MODELS);
        }
    }

    protected function safeCacheGet(string $key): mixed
    {
        return $this->runWithoutCacheWarnings(static fn () => Cache::get($key));
    }

    protected function safeCachePut(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->runWithoutCacheWarnings(static fn () => Cache::put($key, $value, $ttlSeconds));
    }

    protected function safeCacheForget(string $key): void
    {
        $this->runWithoutCacheWarnings(static fn () => Cache::forget($key));
    }

    protected function runWithoutCacheWarnings(callable $fn): mixed
    {
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            return $fn();
        } catch (\Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array{ok: bool, status: int, data: mixed, error: ?string}
     */
    protected function fetchJsonEndpoint(string $url, int $timeoutSeconds = 8): array
    {
        try {
            $response = $this->client->get($url, [
                'timeout' => $timeoutSeconds,
                'connect_timeout' => min(4, $this->connectTimeout),
                'headers' => $this->authHeaders(),
            ]);

            $status = $response->getStatusCode();
            $raw = (string) $response->getBody();
            $decoded = json_decode($raw, true);

            if ($status >= 200 && $status < 300 && is_array($decoded)) {
                return ['ok' => true, 'status' => $status, 'data' => $decoded, 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $status,
                'data' => $decoded,
                'error' => $this->extractHttpErrorMessage($raw, $status),
            ];
        } catch (RequestException $e) {
            $status = $e->getResponse()?->getStatusCode() ?? 0;
            $raw = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

            return [
                'ok' => false,
                'status' => $status,
                'data' => null,
                'error' => $this->extractHttpErrorMessage($raw, $status),
            ];
        } catch (GuzzleException|\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, data: mixed, error: ?string}
     */
    protected function postJsonEndpoint(string $url, array $payload, int $timeoutSeconds): array
    {
        try {
            $response = $this->client->post($url, [
                'json' => $payload,
                'timeout' => $timeoutSeconds,
                'connect_timeout' => $this->connectTimeout,
                'headers' => $this->authHeaders(),
            ]);

            $status = $response->getStatusCode();
            $raw = (string) $response->getBody();
            $decoded = json_decode($raw, true);

            if ($status >= 200 && $status < 300) {
                return [
                    'ok' => true,
                    'status' => $status,
                    'data' => is_array($decoded) ? $decoded : [],
                    'error' => null,
                ];
            }

            return [
                'ok' => false,
                'status' => $status,
                'data' => $decoded,
                'error' => $this->extractHttpErrorMessage($raw, $status),
            ];
        } catch (RequestException $e) {
            $status = $e->getResponse()?->getStatusCode() ?? 0;
            $raw = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

            return [
                'ok' => false,
                'status' => $status,
                'data' => null,
                'error' => $this->extractHttpErrorMessage($raw, $status),
            ];
        } catch (GuzzleException|\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    protected function authHeaders(array $extra = []): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];
        if ($this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        return array_merge($headers, $extra);
    }

    protected function extractHttpErrorMessage(string $rawBody, int $status): string
    {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $msg = $decoded['error']['message'] ?? $decoded['error'] ?? $decoded['message'] ?? null;
            if (is_string($msg) && trim($msg) !== '') {
                return trim($msg);
            }
        }

        $plain = trim($rawBody);
        return $plain !== '' ? $plain : "HTTP {$status}";
    }

    /**
     * Execute `lms` CLI subcommand via injected runner or Symfony Process.
     *
     * @param array<int, string> $args
     */
    protected function runLmsCommand(array $args): ?string
    {
        if ($this->lmsCommandRunner !== null) {
            try {
                $out = call_user_func($this->lmsCommandRunner, $args);
                return is_string($out) ? $out : null;
            } catch (\Throwable $e) {
                Log::debug('[LmStudioClient] Custom CLI runner failed: ' . $e->getMessage());
                return null;
            }
        }

        $bin = $this->resolveLmsBinary();
        if ($bin === null) {
            return null;
        }

        try {
            $process = new Process(array_merge([$bin], $args));
            $process->setTimeout(4);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function resolveLmsBinary(): ?string
    {
        $configured = trim((string) config('services.lmstudio.lms_path', 'lms'));
        $candidates = array_filter([
            $configured !== '' ? $configured : null,
            isset($_SERVER['USERPROFILE']) ? $_SERVER['USERPROFILE'] . '\\.lmstudio\\bin\\lms.exe' : null,
            isset($_SERVER['HOME']) ? $_SERVER['HOME'] . '/.lmstudio/bin/lms' : null,
            'lms',
        ]);

        foreach ($candidates as $candidate) {
            if (str_contains($candidate, DIRECTORY_SEPARATOR) || str_contains($candidate, '/')) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            } else {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Parse plain-text output from `lms ls`.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function parseLmsTextTable(string $output): array
    {
        $lines = preg_split('/\r?\n/', trim($output)) ?: [];
        $entries = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || preg_match('/^(?:MODEL|LLM|EMBEDDING|NAME|[-=\s]+)$/i', $trimmed)) {
                continue;
            }
            if (preg_match('/^(?:You have|Available|Loaded|Run )/i', $trimmed)) {
                continue;
            }

            $cols = preg_split('/\s{2,}/', $trimmed) ?: [];
            $id = trim((string) ($cols[0] ?? ''));
            if ($id === '' || str_starts_with($id, '-') || str_starts_with($id, '=') || preg_match('/^(?:MODEL|LLM|LLMS|EMBEDDING|EMBEDDINGS|NAME)$/i', $id)) {
                continue;
            }

            $upperLine = strtoupper($trimmed);
            $type = str_contains($upperLine, 'EMBED') ? 'embedding' : (str_contains($upperLine, 'VLM') ? 'vlm' : 'llm');
            $isLoaded = (bool) preg_match('/\bLOADED\b/i', $trimmed) && !preg_match('/NOT[-_\s]?LOADED/i', $trimmed);

            $entry = $this->normalizeModelEntry([
                'id' => $id,
                'type' => $type,
                'params_string' => $cols[1] ?? null,
                'architecture' => $cols[2] ?? null,
                'quantization' => $cols[3] ?? null,
                'state' => $isLoaded ? 'loaded' : 'not-loaded',
            ]);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }
}
