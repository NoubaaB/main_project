<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Log;

/**
 * OpenAI-compatible LM Studio API client supporting live model discovery,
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

    public function __construct(?Client $client = null, ?string $baseUrl = null, ?string $defaultModel = null)
    {
        $configuredUrl = $baseUrl
            ?? config('services.lmstudio.url')
            ?? env('LM_STUDIO_URL', 'http://192.168.1.160:1234');

        $this->baseUrl = $this->normalizeBaseUrl((string) $configuredUrl);
        $this->defaultModel = (string) ($defaultModel
            ?? config('services.lmstudio.model')
            ?? env('LM_STUDIO_MODEL', 'qwen/qwen3.8-27b'));
        $this->apiKey = (string) (config('services.lmstudio.api_key') ?? env('LM_STUDIO_API_KEY', 'lm-studio'));
        $this->defaultTimeout = max(30, (int) (config('services.lmstudio.timeout') ?? env('LM_STUDIO_TIMEOUT', 120)));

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
        $this->reasoningEffortUnsupported = false;
        return $this;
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
     * Discover models from LM Studio GET /v1/models with resilient fallback.
     *
     * @return array{
     *   models: array<int, array<string, mixed>>,
     *   default_model: string,
     *   lmstudio_online: bool,
     *   source: string
     * }
     */
    public function listModels(): array
    {
        $models = [];
        $online = false;
        $source = 'fallback';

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
                $source = 'live';

                foreach ($rawModels as $item) {
                    $id = (string) ($item['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $models[] = $this->formatModelMeta($id, $item);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('LMStudioService::listModels failed, using fallback model: ' . $e->getMessage());
        }

        // Guarantee the configured default model is always present as fallback or highlighted entry
        $hasDefault = false;
        foreach ($models as $m) {
            if ($m['id'] === $this->defaultModel) {
                $hasDefault = true;
                break;
            }
        }
        if (!$hasDefault) {
            array_unshift($models, $this->formatModelMeta($this->defaultModel, [
                'owned_by' => 'local-fallback',
            ]));
        }

        // Put chat-capable models before embedding-only models, with default model first
        usort($models, function (array $a, array $b): int {
            if ($a['is_default'] !== $b['is_default']) {
                return $a['is_default'] ? -1 : 1;
            }
            if ($a['is_embedding'] !== $b['is_embedding']) {
                return $a['is_embedding'] ? 1 : -1;
            }
            return strcmp($a['id'], $b['id']);
        });

        return [
            'models' => array_values($models),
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
        $model = (string) ($options['model'] ?? $this->defaultModel);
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
        $model = (string) ($options['model'] ?? $this->defaultModel);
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
        $model = (string) ($options['model'] ?? $this->defaultModel);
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

    private function endpoint(string $path): string
    {
        return $this->baseUrl . '/' . ltrim($path, '/');
    }

    private function formatModelMeta(string $id, array $raw = []): array
    {
        $lower = strtolower($id);
        $isEmbedding = str_contains($lower, 'embedding') || str_contains($lower, 'embed');
        $isDefault = ($id === $this->defaultModel);
        $supportsReasoning = !$isEmbedding && (
            str_contains($lower, 'qwen')
            || str_contains($lower, 'deepseek')
            || str_contains($lower, 'r1')
            || str_contains($lower, 'think')
            || str_contains($lower, 'gpt-oss')
        );

        // Friendly display name from model slug (e.g., "qwen/qwen3.8-27b" -> "Qwen 3.8 27B")
        $slug = str_contains($id, '/') ? substr($id, strpos($id, '/') + 1) : $id;
        $friendly = ucwords(str_replace(['-', '_'], ' ', $slug));
        $friendly = preg_replace('/\b(\d+)b\b/i', '$1B', (string) $friendly);

        $tag = $isEmbedding
            ? 'Embeddings'
            : ($supportsReasoning ? 'LM Studio • Reasoning' : 'LM Studio • Chat');

        return [
            'id' => $id,
            'name' => trim((string) $friendly),
            'tag' => $tag,
            'provider' => 'lmstudio',
            'owned_by' => (string) ($raw['owned_by'] ?? 'lmstudio'),
            'is_default' => $isDefault,
            'is_embedding' => $isEmbedding,
            'supports_reasoning' => $supportsReasoning,
        ];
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
