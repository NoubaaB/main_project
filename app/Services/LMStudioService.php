<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * OpenAI-compatible LM Studio API client supporting live model discovery
 * (`lms ls` CLI + `/api/v0/models` + `/v1/models`), strict LLM-only filtering,
 * reasoning_effort configuration, reasoning_content separation, defensive
 * <think>...</think> inline tag parsing, and real-time SSE streaming.
 */
class LMStudioService
{
    private Client $client;
    private string $baseUrl;
    private string $defaultModel;
    private string $apiKey;
    private int $defaultTimeout;
    private string $reasoningEffort = 'high';
    private bool $reasoningEffortUnsupported = false;
    private ?string $lastUsedModel = null;
    private bool $hasCustomClient = false;
    private bool $queryV0CatalogWithCustomClient = false;
    /** @var callable|null */
    private $lmsCommandRunner = null;
    private bool $hasCustomCliRunner = false;
    /** @var array<int, string> */
    private array $knownModels = [];

    public function __construct(?Client $client = null, ?string $baseUrl = null, ?string $defaultModel = null)
    {
        $configuredUrl = $baseUrl
            ?? config('services.lmstudio.url')
            ?? env('LM_STUDIO_URL', 'http://192.168.1.160:1234');

        $this->baseUrl = $this->normalizeBaseUrl((string) $configuredUrl);
        $configuredModel = $defaultModel
            ?? config('services.lmstudio.model')
            ?? env('LM_STUDIO_MODEL', 'qwen/qwen4-35b-a3b');
        $this->defaultModel = trim((string) $configuredModel) !== ''
            ? trim((string) $configuredModel)
            : 'qwen/qwen4-35b-a3b';

        $configuredKnown = config('services.lmstudio.known_models', ['qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b']);
        $this->knownModels = array_values(array_unique(array_filter(array_map(
            fn ($v) => trim((string) $v),
            is_array($configuredKnown) ? $configuredKnown : ['qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b']
        ), fn ($v) => $v !== '')));

        $this->apiKey = (string) (config('services.lmstudio.api_key') ?? env('LM_STUDIO_API_KEY', 'lm-studio'));
        $this->defaultTimeout = max(30, (int) (config('services.lmstudio.timeout') ?? env('LM_STUDIO_TIMEOUT', 120)));

        $this->hasCustomClient = $client !== null;
        $this->client = $client ?? new Client([
            'timeout' => $this->defaultTimeout,
            'connect_timeout' => 8,
            'verify' => false,
        ]);
    }

    /**
     * Inject a custom Guzzle client (useful for unit/integration testing).
     */
    public function setClient(Client $client): self
    {
        $this->client = $client;
        $this->hasCustomClient = true;
        $this->reasoningEffortUnsupported = false;
        return $this;
    }

    /**
     * Allow querying /api/v0/models alongside /v1/models even when a custom mocked Guzzle client is attached.
     */
    public function setQueryV0Catalog(bool $enabled = true): self
    {
        $this->queryV0CatalogWithCustomClient = $enabled;
        return $this;
    }

    /**
     * Inject or clear a custom CLI runner for deterministic `lms ls` testing.
     * Signature: fn(array $args, string $binary): string|array{exit_code?: int, stdout: string}|null
     */
    public function setLmsCommandRunner(?callable $fn): self
    {
        $this->lmsCommandRunner = $fn;
        $this->hasCustomCliRunner = $fn !== null;
        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function getKnownModels(): array
    {
        return array_values(array_unique(array_merge([$this->defaultModel], $this->knownModels)));
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getDefaultModel(): string
    {
        return $this->defaultModel;
    }

    public function setDefaultModel(string $model): self
    {
        $this->defaultModel = $model;
        return $this;
    }

    public function setReasoningEffort(string $level): self
    {
        $normalized = strtolower(trim($level));
        if (in_array($normalized, ['low', 'medium', 'high'], true)) {
            $this->reasoningEffort = $normalized;
        }
        return $this;
    }

    public function getReasoningEffort(): string
    {
        return $this->reasoningEffort;
    }

    public function getLastUsedModel(): string
    {
        return $this->lastUsedModel ?? $this->defaultModel;
    }

    /**
     * Determine whether a model ID or metadata entry is an embedding / rerank model
     * (never eligible for conversational LLM/VLM chat).
     */
    public function isEmbeddingModel(string $id, array $raw = []): bool
    {
        if (!empty($raw['is_embedding'])) {
            return true;
        }

        $type = strtolower(trim((string) ($raw['type'] ?? $raw['model_type'] ?? $raw['modelType'] ?? '')));
        if (in_array($type, ['embedding', 'embeddings', 'rerank', 'reranker'], true)) {
            return true;
        }

        $arch = strtolower(trim((string) ($raw['arch'] ?? $raw['architecture'] ?? '')));
        if ($arch !== '' && preg_match('/(?:bert|nomic|bge|e5|minilm)/i', $arch)) {
            return true;
        }

        if (preg_match('/(?:embedding|embeddings|\bembed\b|nomic|(?:^|[\/_.-])bge[-_]?|(?:^|[\/_.-])e5[-_]?|rerank|minilm)/i', $id)) {
            return true;
        }

        return false;
    }

    /**
     * Resolve a bare model slug or alias (e.g., "qwen4-35b-a3b") to its canonical ID
     * (e.g., "qwen/qwen4-35b-a3b") using available discovered IDs and known models.
     */
    public function resolveModelIdAlias(?string $requestedModel, array $availableIds = []): string
    {
        $clean = trim((string) ($requestedModel ?? ''));
        if ($clean === '') {
            return $this->defaultModel;
        }

        $candidates = array_values(array_unique(array_filter(array_merge(
            array_map(fn ($v) => trim((string) $v), $availableIds),
            [$this->defaultModel],
            $this->knownModels
        ), fn ($v) => $v !== '')));

        if (in_array($clean, $candidates, true)) {
            return $clean;
        }

        $lowerClean = strtolower($clean);
        foreach ($candidates as $candidate) {
            if (strtolower($candidate) === $lowerClean) {
                return $candidate;
            }
        }

        $slugClean = str_contains($lowerClean, '/')
            ? substr($lowerClean, strrpos($lowerClean, '/') + 1)
            : $lowerClean;

        foreach ($candidates as $candidate) {
            $lowerCandidate = strtolower($candidate);
            $candidateSlug = str_contains($lowerCandidate, '/')
                ? substr($lowerCandidate, strrpos($lowerCandidate, '/') + 1)
                : $lowerCandidate;

            if ($candidateSlug === $slugClean) {
                return $candidate;
            }
        }

        $normalizedClean = (string) preg_replace('/[\s_]+/', '-', $slugClean);
        foreach ($candidates as $candidate) {
            $lowerCandidate = strtolower($candidate);
            $candidateSlug = str_contains($lowerCandidate, '/')
                ? substr($lowerCandidate, strrpos($lowerCandidate, '/') + 1)
                : $lowerCandidate;
            $normalizedCandidate = (string) preg_replace('/[\s_]+/', '-', $candidateSlug);

            if ($normalizedClean !== '' && $normalizedCandidate === $normalizedClean) {
                return $candidate;
            }
        }

        return $clean;
    }

    /**
     * Discover locally downloaded LM Studio models via `lms ls --json` (falling back
     * to `lms ls` plain-text table parsing) with a strict 4-second timeout.
     * Skipped automatically when a custom mocked HTTP client is injected unless a
     * custom CLI runner was also explicitly provided.
     *
     * @return array<int, array<string, mixed>>
     */
    public function discoverModelsViaLmsCli(bool $refresh = false): array
    {
        if ($this->hasCustomClient && !$this->hasCustomCliRunner) {
            return [];
        }

        $useCache = !$this->hasCustomClient && !$this->hasCustomCliRunner && !app()->runningUnitTests();
        $cacheKey = 'lmstudio_cli_models_' . md5((string) config('services.lmstudio.lms_path', 'lms'));

        if ($useCache) {
            if ($refresh) {
                Cache::forget($cacheKey);
            } else {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $cached;
                }
            }
        }

        $binary = $this->resolveLmsBinary();
        if ($binary === null) {
            return [];
        }

        $parsed = [];
        $jsonOutput = $this->runLmsCliArgs($binary, ['ls', '--json']);
        if ($jsonOutput !== null) {
            $jsonModels = $this->parseLmsJsonOutput($jsonOutput);
            if ($jsonModels !== null) {
                $parsed = $jsonModels;
            } else {
                $textOutput = $this->runLmsCliArgs($binary, ['ls']);
                if ($textOutput !== null) {
                    $parsed = $this->parseLmsLsTextOutput($textOutput);
                }
            }
        } else {
            $textOutput = $this->runLmsCliArgs($binary, ['ls']);
            if ($textOutput !== null) {
                $parsed = $this->parseLmsLsTextOutput($textOutput);
            }
        }

        if ($useCache) {
            Cache::put($cacheKey, $parsed, now()->addSeconds(15));
        }

        return $parsed;
    }

    /**
     * Discover models from LM Studio (`lms ls` CLI + `/api/v0/models` + `/v1/models`)
     * with resilient fallback and strict exclusion of embedding/reranker models by default.
     *
     * @return array{
     *   models: array<int, array<string, mixed>>,
     *   excluded_embedding_ids: array<int, string>,
     *   default_model: string,
     *   lmstudio_online: bool,
     *   source: string
     * }
     */
    public function listModels(bool $includeEmbeddings = false, bool $refresh = false): array
    {
        $cliModels = $this->discoverModelsViaLmsCli($refresh);
        $v0Models = [];
        $v1Models = [];
        $online = false;

        $shouldQueryV0 = !$this->hasCustomClient || $this->queryV0CatalogWithCustomClient;
        if ($shouldQueryV0) {
            try {
                $v0Response = $this->client->get($this->rootEndpoint('api/v0/models'), [
                    'timeout' => 4,
                    'connect_timeout' => 2,
                    'headers' => $this->defaultHeaders('application/json'),
                ]);

                if ($v0Response->getStatusCode() >= 200 && $v0Response->getStatusCode() < 300) {
                    $v0Body = json_decode((string) $v0Response->getBody(), true);
                    if (is_array($v0Body)) {
                        $online = true;
                        $rawV0 = is_array($v0Body['data'] ?? null)
                            ? $v0Body['data']
                            : (is_array($v0Body['models'] ?? null)
                                ? $v0Body['models']
                                : (array_is_list($v0Body) ? $v0Body : []));

                        foreach ($rawV0 as $item) {
                            if (!is_array($item)) {
                                continue;
                            }
                            $id = trim((string) ($item['id'] ?? $item['modelKey'] ?? $item['key'] ?? ''));
                            if ($id === '') {
                                continue;
                            }
                            $v0Models[] = array_merge($item, [
                                'id' => $id,
                                'discovery_source' => 'api_v0',
                            ]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::debug('LMStudioService::listModels /api/v0/models skipped: ' . $e->getMessage());
            }
        }

        try {
            $response = $this->client->get($this->endpoint('models'), [
                'timeout' => 8,
                'connect_timeout' => 5,
                'headers' => $this->defaultHeaders('application/json'),
            ]);

            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $body = json_decode((string) $response->getBody(), true);
                $rawModels = is_array($body['data'] ?? null) ? $body['data'] : [];
                $online = true;

                foreach ($rawModels as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $id = trim((string) ($item['id'] ?? ''));
                    if ($id === '') {
                        continue;
                    }
                    $v1Models[] = array_merge($item, [
                        'id' => $id,
                        'discovery_source' => 'api_v1',
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('LMStudioService::listModels failed, using fallback model: ' . $e->getMessage());
        }

        $source = $online
            ? 'live'
            : (!empty($cliModels) ? 'cli' : 'fallback');

        // Merge & deduplicate by ID (v1 baseline -> CLI -> v0 richest metadata)
        $mergedById = [];
        foreach ([$v1Models, $cliModels, $v0Models] as $batch) {
            foreach ($batch as $rawItem) {
                $id = (string) ($rawItem['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                if (!isset($mergedById[$id])) {
                    $mergedById[$id] = $rawItem;
                } else {
                    $mergedById[$id] = $this->mergeRawModelMeta($mergedById[$id], $rawItem);
                }
            }
        }

        $models = [];
        $excludedEmbeddingIds = [];
        foreach ($mergedById as $id => $rawItem) {
            $meta = $this->formatModelMeta($id, $rawItem);
            if ($meta['is_embedding']) {
                $excludedEmbeddingIds[] = $id;
                if (!$includeEmbeddings) {
                    continue;
                }
            }
            $models[] = $meta;
        }

        // Guarantee the configured default model is always present as fallback or highlighted entry
        $hasDefault = false;
        foreach ($models as $m) {
            if ($m['id'] === $this->defaultModel) {
                $hasDefault = true;
                break;
            }
        }
        if (!$hasDefault && !$this->isEmbeddingModel($this->defaultModel)) {
            array_unshift($models, $this->formatModelMeta($this->defaultModel, [
                'owned_by' => 'local-fallback',
                'state' => 'not-loaded',
            ]));
        }

        // Sort: default model first, non-embeddings before embeddings, loaded LLMs first, then alphabetically
        usort($models, function (array $a, array $b): int {
            if ($a['is_default'] !== $b['is_default']) {
                return $a['is_default'] ? -1 : 1;
            }
            if ($a['is_embedding'] !== $b['is_embedding']) {
                return $a['is_embedding'] ? 1 : -1;
            }
            if ($a['is_loaded'] !== $b['is_loaded']) {
                return $a['is_loaded'] ? -1 : 1;
            }
            return strcmp($a['id'], $b['id']);
        });

        return [
            'models' => array_values($models),
            'excluded_embedding_ids' => array_values(array_unique($excludedEmbeddingIds)),
            'default_model' => $this->defaultModel,
            'lmstudio_online' => $online,
            'source' => $source,
        ];
    }

    /**
     * Non-streaming chat completion call against POST /v1/chat/completions.
     * Separates reasoning_content and inline <think>...</think> tags cleanly.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     * @return array{
     *   content: string,
     *   reasoning: string,
     *   model: string,
     *   finish_reason: ?string,
     *   usage: array<string, mixed>,
     *   duration: float
     * }
     */
    public function chat(array $messages, array $options = []): array
    {
        $startedAt = microtime(true);
        $model = $this->resolveModelIdAlias((string) ($options['model'] ?? $this->defaultModel));
        $payload = $this->buildPayload($messages, $options, false);

        $response = $this->postWithReasoningEffortFallback($payload, [
            'timeout' => (int) ($options['timeout'] ?? $this->defaultTimeout),
            'headers' => $this->defaultHeaders('application/json', true),
        ]);

        $decoded = json_decode((string) $response->getBody(), true) ?: [];
        $choice = $decoded['choices'][0] ?? [];
        $message = $choice['message'] ?? [];

        $rawContent = (string) ($message['content'] ?? '');
        $rawReasoning = (string) ($message['reasoning_content'] ?? ($message['reasoning'] ?? ''));

        [$cleanContent, $inlineThinking] = $this->extractInlineThinkTags($rawContent);
        $combinedReasoning = trim($rawReasoning . ($rawReasoning !== '' && $inlineThinking !== '' ? "\n\n" : '') . $inlineThinking);

        $usedModel = (string) ($decoded['model'] ?? $model);
        $this->lastUsedModel = $usedModel;

        return [
            'content' => $cleanContent,
            'reasoning' => $combinedReasoning,
            'model' => $usedModel,
            'finish_reason' => $choice['finish_reason'] ?? null,
            'usage' => is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [],
            'duration' => round(microtime(true) - $startedAt, 2),
        ];
    }

    /**
     * Generate a raw SQL query from prompts (non-streaming, low temperature).
     */
    public function generateSQL(string $systemPrompt, string $userPrompt, array $options = []): ?string
    {
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];

        $result = $this->chat($messages, array_merge([
            'temperature' => 0.05,
            'max_tokens' => 3584,
            'reasoning_effort' => $options['reasoning_effort'] ?? 'low',
        ], $options));

        return $this->cleanSQL($result['content']);
    }

    /**
     * Request a JSON object from LM Studio and decode it defensively.
     */
    public function chatJson(string $systemPrompt, string $userPrompt, array $options = []): ?array
    {
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];

        $mergedOptions = array_merge([
            'temperature' => 0.1,
            'max_tokens' => 8192,
            'reasoning_effort' => $options['reasoning_effort'] ?? 'none',
            'timeout' => max(360, $this->defaultTimeout),
            'read_timeout' => max(360, $this->defaultTimeout),
        ], $options);

        $onProgress = is_callable($options['on_progress'] ?? null) ? $options['on_progress'] : null;
        unset($mergedOptions['on_progress'], $mergedOptions['stream']);

        $useStreaming = (bool) ($options['stream'] ?? !app()->runningUnitTests());
        if ($useStreaming) {
            $lastBeat = 0.0;
            $beat = function () use ($onProgress, &$lastBeat): void {
                if (!$onProgress) {
                    return;
                }
                $now = microtime(true);
                if ($now - $lastBeat >= 3.0) {
                    $lastBeat = $now;
                    $onProgress();
                }
            };

            $result = $this->streamChat($messages, $mergedOptions, $beat, $beat);
        } else {
            $result = $this->chat($messages, $mergedOptions);
        }

        return $this->decodeJsonObject($result['content']);
    }

    /**
     * Real-time SSE streaming chat completion against POST /v1/chat/completions.
     * Dispatches thinking deltas (`delta.reasoning_content` + inline `<think>...</think>`)
     * and answer deltas (`delta.content`) live as chunks arrive from LM Studio.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     * @param callable|null $onThinking fn(string $delta, float $elapsedSeconds): void
     * @param callable|null $onAnswer fn(string $delta): void
     * @return array{
     *   content: string,
     *   reasoning: string,
     *   model: string,
     *   thinking_time: float,
     *   total_time: float,
     *   finish_reason: ?string,
     *   stats: array<string, mixed>
     * }
     */
    public function streamChat(
        array $messages,
        array $options = [],
        ?callable $onThinking = null,
        ?callable $onAnswer = null
    ): array {
        $startedAt = microtime(true);
        $model = $this->resolveModelIdAlias((string) ($options['model'] ?? $this->defaultModel));
        $payload = $this->buildPayload($messages, $options, true);

        $streamTimeout = max(240, $this->defaultTimeout);
        $response = $this->postWithReasoningEffortFallback($payload, [
            'stream' => true,
            'timeout' => (int) ($options['timeout'] ?? $streamTimeout),
            'read_timeout' => (int) ($options['read_timeout'] ?? $streamTimeout),
            'headers' => $this->defaultHeaders('text/event-stream', true),
        ]);

        $body = $response->getBody();
        $buffer = '';
        $fullThinking = '';
        $fullAnswer = '';
        $usedModel = $model;
        $finishReason = null;
        $stats = [];

        $firstThinkingAt = null;
        $firstAnswerAt = null;
        $thinkingEndedAt = null;

        // State machine for defensive <think>...</think> splitting inside delta.content
        $inInlineThink = false;
        $pendingTagBuffer = '';

        $emitThinking = function (string $chunk) use (
            &$fullThinking,
            &$firstThinkingAt,
            $startedAt,
            $onThinking
        ): void {
            if ($chunk === '') {
                return;
            }
            if ($firstThinkingAt === null) {
                $firstThinkingAt = microtime(true);
            }
            $fullThinking .= $chunk;
            if ($onThinking) {
                $elapsed = round(microtime(true) - $startedAt, 2);
                $onThinking($chunk, $elapsed);
            }
        };

        $emitAnswer = function (string $chunk) use (
            &$fullAnswer,
            &$firstAnswerAt,
            &$thinkingEndedAt,
            $firstThinkingAt,
            $onAnswer
        ): void {
            if ($chunk === '') {
                return;
            }
            if ($firstAnswerAt === null) {
                $firstAnswerAt = microtime(true);
                if ($firstThinkingAt !== null && $thinkingEndedAt === null) {
                    $thinkingEndedAt = $firstAnswerAt;
                }
            }
            $fullAnswer .= $chunk;
            if ($onAnswer) {
                $onAnswer($chunk);
            }
        };

        $processContentDelta = function (string $delta) use (
            &$inInlineThink,
            &$pendingTagBuffer,
            $emitThinking,
            $emitAnswer
        ): void {
            $text = $pendingTagBuffer . $delta;
            $pendingTagBuffer = '';

            while ($text !== '') {
                if ($inInlineThink) {
                    $closePos = stripos($text, '</think>');
                    if ($closePos !== false) {
                        $emitThinking(substr($text, 0, $closePos));
                        $text = substr($text, $closePos + 8);
                        $inInlineThink = false;
                        continue;
                    }

                    // Hold back a potential partial '</think>' suffix at chunk boundary
                    $partialLen = $this->partialClosingTagLength($text, '</think>');
                    if ($partialLen > 0) {
                        $emitThinking(substr($text, 0, strlen($text) - $partialLen));
                        $pendingTagBuffer = substr($text, -$partialLen);
                    } else {
                        $emitThinking($text);
                    }
                    break;
                }

                $openPos = stripos($text, '<think>');
                if ($openPos !== false) {
                    $emitAnswer(substr($text, 0, $openPos));
                    $text = substr($text, $openPos + 7);
                    $inInlineThink = true;
                    continue;
                }

                // Hold back a potential partial '<think>' suffix at chunk boundary
                $partialLen = $this->partialClosingTagLength($text, '<think>');
                if ($partialLen > 0) {
                    $emitAnswer(substr($text, 0, strlen($text) - $partialLen));
                    $pendingTagBuffer = substr($text, -$partialLen);
                } else {
                    $emitAnswer($text);
                }
                break;
            }
        };

        while (!$body->eof()) {
            if (function_exists('connection_aborted') && connection_aborted()) {
                break;
            }

            $chunk = $body->read(1024);
            if ($chunk === '') {
                continue;
            }
            $buffer .= $chunk;

            while (($newlinePos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newlinePos));
                $buffer = substr($buffer, $newlinePos + 1);

                if ($line === '' || str_starts_with($line, ':')) {
                    continue;
                }

                if (!str_starts_with($line, 'data:')) {
                    continue;
                }

                $jsonStr = trim(substr($line, 5));
                if ($jsonStr === '[DONE]') {
                    break 2;
                }

                $event = json_decode($jsonStr, true);
                if (!is_array($event)) {
                    continue;
                }

                if (!empty($event['model'])) {
                    $usedModel = (string) $event['model'];
                }
                if (is_array($event['stats'] ?? null)) {
                    $stats = $event['stats'];
                }

                $choice = $event['choices'][0] ?? null;
                if (!is_array($choice)) {
                    continue;
                }

                if (isset($choice['finish_reason']) && $choice['finish_reason'] !== null) {
                    $finishReason = (string) $choice['finish_reason'];
                }

                $delta = $choice['delta'] ?? [];
                if (!is_array($delta)) {
                    continue;
                }

                // 1. Native reasoning_content / reasoning field (Qwen 3.8 / DeepSeek / LM Studio)
                $reasoningDelta = $delta['reasoning_content'] ?? ($delta['reasoning'] ?? null);
                if (is_string($reasoningDelta) && $reasoningDelta !== '') {
                    $emitThinking($reasoningDelta);
                }

                // 2. Content field (also parses inline <think>...</think> defensively)
                if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
                    $processContentDelta($delta['content']);
                }
            }
        }

        // Flush any remaining tag buffer once stream closes
        if ($pendingTagBuffer !== '') {
            if ($inInlineThink) {
                $emitThinking($pendingTagBuffer);
            } else {
                $emitAnswer($pendingTagBuffer);
            }
        }

        $finishedAt = microtime(true);
        $thinkingTime = 0.0;
        if ($firstThinkingAt !== null) {
            $endRef = $thinkingEndedAt ?? $finishedAt;
            $thinkingTime = round(max(0.0, $endRef - $firstThinkingAt), 2);
        }

        $this->lastUsedModel = $usedModel;

        return [
            'content' => $fullAnswer,
            'reasoning' => $fullThinking,
            'model' => $usedModel,
            'thinking_time' => $thinkingTime,
            'total_time' => round($finishedAt - $startedAt, 2),
            'finish_reason' => $finishReason,
            'stats' => $stats,
        ];
    }

    /**
     * Extract inline <think>...</think> blocks from non-streaming text.
     *
     * @return array{0: string, 1: string} [cleanContent, extractedThinking]
     */
    public function extractInlineThinkTags(string $text): array
    {
        $thoughts = [];
        $cleaned = preg_replace_callback('/<think>([\s\S]*?)<\/think>/i', function (array $matches) use (&$thoughts): string {
            $thought = trim($matches[1]);
            if ($thought !== '') {
                $thoughts[] = $thought;
            }
            return '';
        }, $text);

        return [trim((string) $cleaned), trim(implode("\n\n", $thoughts))];
    }

    /**
     * Clean generated SQL output (strip markdown fences, think tags, extra commentary).
     */
    public function cleanSQL(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        [$text] = $this->extractInlineThinkTags($raw);
        $text = trim($text);

        if (preg_match('/```(?:sql)?\s*([\s\S]*?)\s*```/i', $text, $match)) {
            $text = trim($match[1]);
        }

        $text = rtrim($text, "; \t\n\r\0\x0B");

        // Extract starting at SELECT or WITH if minor preamble leaked
        if (!preg_match('/^(SELECT|WITH)\b/i', $text) && preg_match('/\b((?:SELECT|WITH)\b[\s\S]+)/i', $text, $sqlMatch)) {
            $text = trim($sqlMatch[1]);
            $text = rtrim($text, "; \t\n\r\0\x0B");
        }

        return $text !== '' ? $text : null;
    }

    /**
     * Decode a JSON object or array from an AI text response, resilient to
     * markdown fences, trailing prose, or garbage outside balanced braces.
     */
    public function decodeJsonObject(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        [$text] = $this->extractInlineThinkTags($raw);
        $text = trim($text);

        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $text, $match)) {
            $candidate = trim($match[1]);
            $decoded = json_decode($candidate, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            $balanced = $this->decodeFirstBalancedJson($candidate);
            if ($balanced !== null) {
                return $balanced;
            }
        }

        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $balanced = $this->decodeFirstBalancedJson($text);
        if ($balanced !== null) {
            return $balanced;
        }

        // Fallback bracket scan if response is a JSON array without an enclosing object
        $firstBracket = strpos($text, '[');
        $lastBracket = strrpos($text, ']');
        if ($firstBracket !== false && $lastBracket !== false && $lastBracket > $firstBracket) {
            $slice = substr($text, $firstBracket, $lastBracket - $firstBracket + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Walk text respecting JSON strings and escapes to extract the first valid balanced `{...}` object.
     */
    private function decodeFirstBalancedJson(string $text): ?array
    {
        $len = strlen($text);
        $depth = 0;
        $start = null;
        $inString = false;
        $escape = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];

            if ($inString) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;
                    continue;
                }
                if ($ch === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($ch === '"') {
                if ($start !== null) {
                    $inString = true;
                }
                continue;
            }

            if ($ch === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($ch === '}' && $depth > 0) {
                $depth--;
                if ($depth === 0 && $start !== null) {
                    $slice = substr($text, $start, $i - $start + 1);
                    $decoded = json_decode($slice, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                    $start = null;
                }
            }
        }

        return null;
    }

    private function buildPayload(array $messages, array $options, bool $stream): array
    {
        $model = $this->resolveModelIdAlias((string) ($options['model'] ?? $this->defaultModel));
        $effort = strtolower((string) ($options['reasoning_effort'] ?? $this->reasoningEffort));

        $payload = [
            'model' => $model,
            'messages' => array_values($messages),
            'stream' => $stream,
            'temperature' => (float) ($options['temperature'] ?? 0.25),
        ];

        if (isset($options['max_tokens']) && (int) $options['max_tokens'] > 0) {
            $payload['max_tokens'] = (int) $options['max_tokens'];
        }

        if (
            !$this->reasoningEffortUnsupported
            && in_array($effort, ['none', 'minimal', 'low', 'medium', 'high'], true)
            && !($options['omit_reasoning_effort'] ?? false)
        ) {
            $payload['reasoning_effort'] = $effort;
        }

        return $payload;
    }

    /**
     * Execute POST /chat/completions and retry once without reasoning_effort
     * if an older OpenAI-compatible backend rejects that field.
     */
    private function postWithReasoningEffortFallback(array $payload, array $guzzleOptions)
    {
        $url = $this->endpoint('chat/completions');

        try {
            return $this->client->post($url, array_merge($guzzleOptions, ['json' => $payload]));
        } catch (ClientException $e) {
            $status = $e->getResponse()?->getStatusCode();
            $errBody = $e->getResponse() ? (string) $e->getResponse()->getBody() : '';
            if (
                isset($payload['reasoning_effort'])
                && in_array($status, [400, 422], true)
                && preg_match('/reasoning_effort|unrecognized|unknown|extra_forbidden|unsupported/i', $errBody)
            ) {
                Log::info('LMStudioService: Retrying without reasoning_effort parameter for backend compatibility.');
                $this->reasoningEffortUnsupported = true;
                unset($payload['reasoning_effort']);
                return $this->client->post($url, array_merge($guzzleOptions, ['json' => $payload]));
            }
            throw $e;
        }
    }

    private function normalizeBaseUrl(string $url): string
    {
        $trimmed = rtrim(trim($url), '/');
        if ($trimmed === '') {
            $trimmed = 'http://192.168.1.160:1234';
        }
        if (!str_ends_with(strtolower($trimmed), '/v1')) {
            $trimmed .= '/v1';
        }
        return $trimmed;
    }

    private function defaultHeaders(string $accept, bool $withContentType = false): array
    {
        $headers = ['Accept' => $accept];
        if ($withContentType) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }
        return $headers;
    }

    private function getRootUrl(): string
    {
        if (str_ends_with(strtolower($this->baseUrl), '/v1')) {
            return substr($this->baseUrl, 0, -3);
        }
        return $this->baseUrl;
    }

    private function rootEndpoint(string $path): string
    {
        return rtrim($this->getRootUrl(), '/') . '/' . ltrim($path, '/');
    }

    private function endpoint(string $path): string
    {
        return $this->baseUrl . '/' . ltrim($path, '/');
    }

    public function formatModelMeta(string $id, array $raw = []): array
    {
        $lower = strtolower($id);
        $isEmbedding = $this->isEmbeddingModel($id, $raw);
        $isDefault = ($id === $this->defaultModel);
        $supportsReasoning = !$isEmbedding && (
            str_contains($lower, 'qwen')
            || str_contains($lower, 'deepseek')
            || str_contains($lower, 'r1')
            || str_contains($lower, 'think')
            || str_contains($lower, 'gpt-oss')
            || str_contains($lower, 'reasoning')
            || !empty($raw['reasoning'])
        );

        $rawType = strtolower(trim((string) ($raw['type'] ?? $raw['model_type'] ?? $raw['modelType'] ?? '')));
        if ($isEmbedding) {
            $type = 'embeddings';
        } elseif ($rawType === 'vlm' || !empty($raw['vision'])) {
            $type = 'vlm';
        } else {
            $type = 'llm';
        }

        $loadedContextLength = null;
        foreach (['loaded_context_length', 'loadedContextLength'] as $ctxKey) {
            if (isset($raw[$ctxKey]) && is_numeric($raw[$ctxKey]) && (int) $raw[$ctxKey] > 0) {
                $loadedContextLength = (int) $raw[$ctxKey];
                break;
            }
        }

        $maxContextLength = null;
        foreach (['max_context_length', 'maxContextLength', 'context_length', 'contextLength'] as $ctxKey) {
            if (isset($raw[$ctxKey]) && is_numeric($raw[$ctxKey]) && (int) $raw[$ctxKey] > 0) {
                $maxContextLength = (int) $raw[$ctxKey];
                break;
            }
        }

        $contextLength = $loadedContextLength ?? $maxContextLength;

        $rawState = strtolower(trim((string) ($raw['state'] ?? $raw['status'] ?? '')));
        $isLoaded = $rawState === 'loaded'
            || !empty($raw['is_loaded'])
            || !empty($raw['loaded'])
            || !empty($raw['instances'])
            || ($loadedContextLength !== null && $loadedContextLength > 0);
        $state = $isLoaded ? 'loaded' : 'not-loaded';

        $quant = $raw['quantization'] ?? null;
        if (is_array($quant)) {
            $quant = $quant['name'] ?? ($quant['bits'] ?? null);
        }
        $quantization = is_string($quant) && trim($quant) !== '' ? trim($quant) : null;

        // Friendly display name from model slug (e.g., "qwen/qwen4-35b-a3b" -> "Qwen4 35B A3B")
        $slug = str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id;
        $friendly = ucwords(str_replace(['-', '_'], ' ', $slug));
        $friendly = (string) preg_replace('/\b(\d+)b\b/i', '$1B', (string) $friendly);
        $friendly = (string) preg_replace('/\ba(\d+)b\b/i', 'A$1B', $friendly);

        $tag = $isEmbedding
            ? 'Embeddings'
            : ($supportsReasoning ? 'LM Studio • Reasoning' : 'LM Studio • Chat');

        return [
            'id' => $id,
            'slug' => $slug,
            'name' => trim($friendly),
            'tag' => $tag,
            'type' => $type,
            'state' => $state,
            'is_loaded' => $isLoaded,
            'provider' => 'lmstudio',
            'owned_by' => (string) ($raw['owned_by'] ?? ($raw['publisher'] ?? 'lmstudio')),
            'is_default' => $isDefault,
            'is_embedding' => $isEmbedding,
            'supports_reasoning' => $supportsReasoning,
            'context_length' => $contextLength,
            'max_context_length' => $maxContextLength,
            'loaded_context_length' => $loadedContextLength,
            'quantization' => $quantization,
            'arch' => isset($raw['arch']) ? (string) $raw['arch'] : (isset($raw['architecture']) ? (string) $raw['architecture'] : null),
            'params' => isset($raw['params']) ? (string) $raw['params'] : (isset($raw['paramsString']) ? (string) $raw['paramsString'] : null),
        ];
    }

    private function resolveLmsBinary(): ?string
    {
        $configured = trim((string) (config('services.lmstudio.lms_path') ?? env('LM_STUDIO_LMS_PATH', 'lms')));
        if ($this->hasCustomCliRunner) {
            return $configured !== '' ? $configured : 'lms';
        }

        if ($configured !== '' && (str_contains($configured, '/') || str_contains($configured, '\\') || str_ends_with(strtolower($configured), '.exe'))) {
            if (is_file($configured)) {
                return $configured;
            }
        }

        $candidates = [];
        $userProfile = getenv('USERPROFILE') ?: ($_SERVER['USERPROFILE'] ?? '');
        if (is_string($userProfile) && $userProfile !== '') {
            $candidates[] = rtrim($userProfile, '/\\') . DIRECTORY_SEPARATOR . '.lmstudio' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'lms.exe';
        }

        $homeDrive = getenv('HOMEDRIVE') ?: '';
        $homePath = getenv('HOMEPATH') ?: '';
        if (is_string($homeDrive) && $homeDrive !== '' && is_string($homePath) && $homePath !== '') {
            $candidates[] = $homeDrive . rtrim($homePath, '/\\') . DIRECTORY_SEPARATOR . '.lmstudio' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'lms.exe';
        }

        $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
        if (is_string($home) && $home !== '') {
            $candidates[] = rtrim($home, '/\\') . '/.lmstudio/bin/lms';
        }
        $candidates[] = '/usr/local/bin/lms';
        $candidates[] = '/opt/homebrew/bin/lms';

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        $cmdName = ($configured !== '' && !str_contains($configured, '/') && !str_contains($configured, '\\'))
            ? $configured
            : 'lms';
        $pathEnv = (string) (getenv('PATH') ?: ($_SERVER['PATH'] ?? ''));
        if ($pathEnv !== '') {
            $isWindows = DIRECTORY_SEPARATOR === '\\';
            $names = $isWindows && !str_contains(strtolower($cmdName), '.')
                ? [$cmdName . '.exe', $cmdName . '.cmd', $cmdName . '.bat', $cmdName]
                : [$cmdName];

            foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
                $dir = trim($dir, " \t\n\r\0\x0B\"");
                if ($dir === '') {
                    continue;
                }
                foreach ($names as $name) {
                    $full = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
                    if (is_file($full) && ($isWindows || is_executable($full))) {
                        return $full;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $args
     */
    private function runLmsCliArgs(string $binary, array $args): ?string
    {
        if ($this->lmsCommandRunner !== null) {
            try {
                $res = ($this->lmsCommandRunner)($args, $binary);
            } catch (\Throwable $e) {
                Log::debug('LMStudioService custom CLI runner exception: ' . $e->getMessage());
                return null;
            }

            if (is_string($res)) {
                return trim($res) !== '' ? $res : null;
            }
            if (is_array($res)) {
                $exitCode = (int) ($res['exit_code'] ?? $res['exitCode'] ?? 0);
                $stdout = (string) ($res['stdout'] ?? '');
                return ($exitCode === 0 && trim($stdout) !== '') ? $stdout : null;
            }
            return null;
        }

        try {
            $process = new Process(array_merge([$binary], $args));
            $process->setTimeout(4);
            $process->run();

            if ($process->isSuccessful()) {
                $stdout = $process->getOutput();
                return trim($stdout) !== '' ? $stdout : null;
            }
        } catch (\Throwable $e) {
            Log::debug('LMStudioService lms CLI execution failed: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function parseLmsJsonOutput(string $raw): ?array
    {
        $clean = (string) preg_replace('/^\xEF\xBB\xBF/', '', trim($raw));
        $clean = (string) preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $clean);
        if ($clean === '') {
            return null;
        }

        $decoded = json_decode($clean, true);
        if (!is_array($decoded)) {
            $firstArr = strpos($clean, '[');
            $firstObj = strpos($clean, '{');
            $pos = null;
            if ($firstArr !== false && $firstObj !== false) {
                $pos = min($firstArr, $firstObj);
            } elseif ($firstArr !== false) {
                $pos = $firstArr;
            } elseif ($firstObj !== false) {
                $pos = $firstObj;
            }
            if ($pos !== null) {
                $decoded = json_decode(substr($clean, $pos), true);
            }
        }

        if (!is_array($decoded)) {
            return null;
        }

        $items = [];
        if (isset($decoded['models']) && is_array($decoded['models'])) {
            $items = $decoded['models'];
        } elseif (isset($decoded['data']) && is_array($decoded['data'])) {
            $items = $decoded['data'];
        } elseif (array_is_list($decoded)) {
            $items = $decoded;
        }

        $results = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['modelKey'] ?? $item['key'] ?? $item['id'] ?? $item['path'] ?? ''));
            if ($id === '') {
                continue;
            }

            $rawType = strtolower(trim((string) ($item['type'] ?? $item['modelType'] ?? $item['model_type'] ?? '')));
            $vision = !empty($item['vision']) || !empty($item['supportsVision']);
            if (in_array($rawType, ['embedding', 'embeddings', 'rerank', 'reranker'], true)) {
                $type = 'embeddings';
            } elseif ($rawType === 'vlm' || $vision) {
                $type = 'vlm';
            } else {
                $type = 'llm';
            }

            $quant = $item['quantization'] ?? null;
            if (is_array($quant)) {
                $quant = $quant['name'] ?? ($quant['bits'] ?? null);
            }

            $maxCtx = null;
            foreach (['max_context_length', 'maxContextLength', 'context_length', 'contextLength'] as $k) {
                if (isset($item[$k]) && is_numeric($item[$k]) && (int) $item[$k] > 0) {
                    $maxCtx = (int) $item[$k];
                    break;
                }
            }

            $loadedCtx = null;
            foreach (['loaded_context_length', 'loadedContextLength'] as $k) {
                if (isset($item[$k]) && is_numeric($item[$k]) && (int) $item[$k] > 0) {
                    $loadedCtx = (int) $item[$k];
                    break;
                }
            }

            $rawState = strtolower(trim((string) ($item['state'] ?? $item['status'] ?? '')));
            $isLoaded = $rawState === 'loaded'
                || !empty($item['loaded'])
                || !empty($item['is_loaded'])
                || !empty($item['instances'])
                || ($loadedCtx !== null && $loadedCtx > 0);

            $results[] = [
                'id' => $id,
                'type' => $type,
                'arch' => isset($item['arch']) ? (string) $item['arch'] : (isset($item['architecture']) ? (string) $item['architecture'] : null),
                'params' => isset($item['params']) ? (string) $item['params'] : (isset($item['paramsString']) ? (string) $item['paramsString'] : null),
                'quantization' => is_string($quant) && trim($quant) !== '' ? trim($quant) : null,
                'max_context_length' => $maxCtx,
                'loaded_context_length' => $loadedCtx,
                'state' => $isLoaded ? 'loaded' : 'not-loaded',
                'is_loaded' => $isLoaded,
                'owned_by' => (string) ($item['publisher'] ?? $item['owned_by'] ?? 'lmstudio-cli'),
                'discovery_source' => 'lms_cli_json',
            ];
        }

        return $results;
    }

    /**
     * Parse plain-text `lms ls` output (grouped sections LLM/VLM/EMBEDDING or tabular formats).
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseLmsLsTextOutput(string $raw): array
    {
        $clean = (string) preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $raw);
        $lines = preg_split('/\r?\n/', $clean) ?: [];

        $sectionType = 'llm';
        $colMap = [];
        $results = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^[\s─━═\-|+┌┐└┘├┤┬┴┼]+$/u', $trimmed)) {
                continue;
            }

            if (preg_match('/^(?:You have \d+|No models|Total\b|Tip:|Run\b|Use\b)/i', $trimmed)) {
                continue;
            }

            $pipeNormalized = trim((string) preg_replace('/[│|]+/u', '  ', $trimmed));
            $cols = array_values(array_filter(
                array_map('trim', preg_split('/\s{2,}|\t+/', $pipeNormalized) ?: []),
                fn (string $c): bool => $c !== ''
            ));
            if (empty($cols)) {
                continue;
            }

            $firstUpper = strtoupper($cols[0]);
            if (preg_match('/^(?:EMBEDDING|EMBEDDINGS)(?:\s|$)/i', $firstUpper)) {
                $sectionType = 'embeddings';
                $colMap = $this->mapLmsTableHeaders($cols);
                continue;
            }
            if (preg_match('/^VLM(?:\s|$)/i', $firstUpper)) {
                $sectionType = 'vlm';
                $colMap = $this->mapLmsTableHeaders($cols);
                continue;
            }
            if (preg_match('/^LLM(?:\s|$)/i', $firstUpper)) {
                $sectionType = 'llm';
                $colMap = $this->mapLmsTableHeaders($cols);
                continue;
            }
            if (in_array($firstUpper, ['MODEL', 'KEY', 'ID', 'MODEL KEY', 'MODEL / IDENTIFIER', 'IDENTIFIER', 'NAME'], true)) {
                $colMap = $this->mapLmsTableHeaders($cols);
                continue;
            }

            if (count($cols) === 1 && str_contains($cols[0], ' ')) {
                $cols = preg_split('/\s+/', $cols[0]) ?: $cols;
            }

            $rawFirst = (string) ($cols[0] ?? '');
            $bulletLoaded = (bool) preg_match('/^[✓✔●]/u', $rawFirst);
            $id = trim((string) preg_replace('/^[✓✔●•*>\s]+/u', '', $rawFirst));
            $id = trim((string) preg_replace('/\s*(?:\[loaded\]|\(loaded\))$/i', '', $id));
            if (preg_match('/\s*(?:\[loaded\]|\(loaded\))$/i', $rawFirst)) {
                $bulletLoaded = true;
            }

            if (
                $id === ''
                || !preg_match('/[a-z0-9]/i', $id)
                || preg_match('/^\d+(?:\.\d+)?\s*(?:GB|MB|KB|B)$/i', $id)
            ) {
                continue;
            }

            $type = $sectionType;
            $arch = null;
            $params = null;
            $quant = null;
            $maxCtx = null;
            $state = $bulletLoaded ? 'loaded' : 'not-loaded';

            $colCount = count($cols);
            for ($idx = 1; $idx < $colCount; $idx++) {
                $val = trim($cols[$idx]);
                if ($val === '' || $val === '-') {
                    continue;
                }

                $field = $colMap[$idx] ?? null;
                if ($field === 'type') {
                    if (preg_match('/^(?:embeddings?|rerank(?:er)?)$/i', $val)) {
                        $type = 'embeddings';
                    } elseif (preg_match('/^vlm$/i', $val)) {
                        $type = 'vlm';
                    } elseif (preg_match('/^llm$/i', $val)) {
                        $type = 'llm';
                    }
                    continue;
                }
                if ($field === 'arch') {
                    $arch = $val;
                    continue;
                }
                if ($field === 'params') {
                    $params = strtoupper($val);
                    continue;
                }
                if ($field === 'quantization') {
                    $quant = strtoupper($val);
                    continue;
                }
                if ($field === 'max_context_length') {
                    if (preg_match('/^(\d+)\s*k$/i', $val, $m)) {
                        $maxCtx = (int) $m[1] * 1024;
                    } elseif (is_numeric($val) && (int) $val > 0) {
                        $maxCtx = (int) $val;
                    }
                    continue;
                }
                if ($field === 'state') {
                    $state = preg_match('/\b(?:not[-_\s]?loaded|unloaded|idle)\b/i', $val)
                        ? 'not-loaded'
                        : (preg_match('/\bloaded\b/i', $val) ? 'loaded' : 'not-loaded');
                    continue;
                }
                if ($field === 'size') {
                    continue;
                }

                // Fallback heuristic classification for unmapped or trailing tokens
                if (preg_match('/^(?:embeddings?|rerank(?:er)?)$/i', $val)) {
                    $type = 'embeddings';
                } elseif (preg_match('/^vlm$/i', $val)) {
                    $type = 'vlm';
                } elseif (preg_match('/^llm$/i', $val)) {
                    $type = 'llm';
                } elseif (preg_match('/\b(?:not[-_\s]?loaded|unloaded|idle)\b/i', $val)) {
                    $state = 'not-loaded';
                } elseif (preg_match('/\bloaded\b/i', $val)) {
                    $state = 'loaded';
                } elseif ($quant === null && preg_match('/^(?:Q\d+_[A-Z0-9_]+|FP16|FP32|BF16|INT4|INT8|AWQ|GPTQ|MLX[-_]?\d+bit|\d+bit)$/i', $val)) {
                    $quant = strtoupper($val);
                } elseif ($params === null && preg_match('/^\d+(?:\.\d+)?[BMK]$/i', $val)) {
                    $params = strtoupper($val);
                } elseif ($maxCtx === null && preg_match('/^\d+$/', $val) && (int) $val >= 512) {
                    $maxCtx = (int) $val;
                } elseif (
                    $arch === null
                    && !preg_match('/^\d+(?:\.\d+)?\s*(?:GB|MB|KB|B)$/i', $val)
                    && preg_match('/^[a-z0-9._-]+$/i', $val)
                ) {
                    $arch = $val;
                }
            }

            if ($this->isEmbeddingModel($id, ['type' => $type, 'arch' => $arch])) {
                $type = 'embeddings';
            }

            $results[] = [
                'id' => $id,
                'type' => $type,
                'arch' => $arch,
                'params' => $params,
                'quantization' => $quant,
                'max_context_length' => $maxCtx,
                'loaded_context_length' => null,
                'state' => $state,
                'is_loaded' => $state === 'loaded',
                'owned_by' => 'lmstudio-cli',
                'discovery_source' => 'lms_cli_text',
            ];
        }

        return $results;
    }

    /**
     * @param array<int, string> $headers
     * @return array<int, string>
     */
    private function mapLmsTableHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $idx => $header) {
            if ($idx === 0) {
                $map[0] = 'id';
                continue;
            }
            $upper = strtoupper(trim($header));
            if (in_array($upper, ['TYPE', 'KIND'], true)) {
                $map[$idx] = 'type';
            } elseif (in_array($upper, ['ARCH', 'ARCHITECTURE'], true)) {
                $map[$idx] = 'arch';
            } elseif (in_array($upper, ['PARAMS', 'PARAMETERS', 'SIZE/PARAMS'], true)) {
                $map[$idx] = 'params';
            } elseif (in_array($upper, ['QUANT', 'QUANTIZATION'], true)) {
                $map[$idx] = 'quantization';
            } elseif (in_array($upper, ['CTX', 'MAX CTX', 'MAX_CTX', 'CONTEXT', 'MAX CONTEXT', 'MAX_CONTEXT_LENGTH'], true)) {
                $map[$idx] = 'max_context_length';
            } elseif (in_array($upper, ['STATE', 'STATUS'], true)) {
                $map[$idx] = 'state';
            } elseif (in_array($upper, ['SIZE', 'DISK', 'DISK SIZE'], true)) {
                $map[$idx] = 'size';
            }
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private function mergeRawModelMeta(array $existing, array $incoming): array
    {
        $merged = $existing;
        foreach ($incoming as $k => $v) {
            if ($v !== null && $v !== '' && $v !== []) {
                $merged[$k] = $v;
            }
        }

        $isLoaded = (($existing['state'] ?? '') === 'loaded')
            || (($incoming['state'] ?? '') === 'loaded')
            || !empty($existing['is_loaded'])
            || !empty($incoming['is_loaded'])
            || !empty($existing['loaded_context_length'])
            || !empty($incoming['loaded_context_length']);
        $merged['state'] = $isLoaded ? 'loaded' : 'not-loaded';
        $merged['is_loaded'] = $isLoaded;

        $existingType = strtolower((string) ($existing['type'] ?? ''));
        $incomingType = strtolower((string) ($incoming['type'] ?? ''));
        if (in_array($existingType, ['embedding', 'embeddings', 'rerank', 'reranker'], true)
            || in_array($incomingType, ['embedding', 'embeddings', 'rerank', 'reranker'], true)) {
            $merged['type'] = 'embeddings';
        } elseif ($existingType === 'vlm' || $incomingType === 'vlm') {
            $merged['type'] = 'vlm';
        } elseif ($existingType !== '' || $incomingType !== '') {
            $merged['type'] = $incomingType !== '' ? $incomingType : $existingType;
        }

        return $merged;
    }

    private function partialClosingTagLength(string $text, string $tag): int
    {
        $max = min(strlen($text), strlen($tag) - 1);
        for ($len = $max; $len >= 1; $len--) {
            if (strcasecmp(substr($text, -$len), substr($tag, 0, $len)) === 0) {
                return $len;
            }
        }
        return 0;
    }
}
