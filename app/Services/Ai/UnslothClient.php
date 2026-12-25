<?php

namespace App\Services\Ai;

use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Full-featured Unsloth Studio client supporting /v1/models & /api/inference/* lifecycle,
 * OpenAI-compatible chat/JSON completions, native tool calling, vision, and CoT SSE streaming.
 */
class UnslothClient
{
    public const CACHE_KEY_MODELS = 'unsloth.llm_models';
    public const CACHE_TTL_SECONDS = 30;

    public const CANONICAL_THINKING_MODES = ['off', 'none', 'on', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];
    public const THINKING_EFFORT_ORDER = ['minimal', 'low', 'medium', 'high', 'xhigh', 'max'];
    public const THINKING_OFF_MODES = ['off', 'none'];
    public const TAG_LOADED = 'AI • Loaded';
    public const TAG_DEFAULT = 'AI • Default';
    public const TAG_AVAILABLE = 'AI';

    protected Client $client;
    protected bool $hasCustomClient;
    protected bool $explicitBaseUrls;
    protected string $rootUrl;
    protected string $apiBaseUrl;
    protected string $apiKey;
    protected string $defaultModel;
    protected int $timeout;
    protected int $connectTimeout;

    /** @var array<int, array<string, mixed>>|null */
    protected ?array $inMemoryModels = null;

    /** @var array<string, mixed>|null */
    protected ?array $lastUnslothStatus = null;

    /** @var array<string, bool> */
    protected array $capabilityCacheKeys = [];

    protected ?string $lastDiscoveryError = null;

    public function __construct(
        ?Client $client = null,
        ?string $baseUrl = null,
        ?string $apiUrl = null,
        ?string $defaultModel = null,
        ?int $timeout = null
    ) {
        $this->hasCustomClient = ($client !== null);
        $this->explicitBaseUrls = ($baseUrl !== null || $apiUrl !== null);

        $configuredTimeout = config('services.unsloth.timeout');
        $this->timeout = max(5, (int) ($timeout ?? ($configuredTimeout !== null ? $configuredTimeout : 180)));

        $configuredConnect = config('services.unsloth.connect_timeout');
        $this->connectTimeout = max(2, (int) ($configuredConnect !== null ? $configuredConnect : 10));

        $this->apiKey = trim((string) config('services.unsloth.api_key', ''));

        $configuredModel = trim((string) config('services.unsloth.model', User::DEFAULT_AI_MODEL));
        $this->defaultModel = trim((string) ($defaultModel ?? ($configuredModel !== '' ? $configuredModel : User::DEFAULT_AI_MODEL)))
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

    /**
     * Verify configured LLM endpoints stay within localhost/private LAN unless explicitly authorized.
     */
    public function isEndpointAllowed(): bool
    {
        if ((bool) config('services.unsloth.allow_external_provider', false)) {
            return true;
        }

        foreach ([$this->rootUrl, $this->apiBaseUrl] as $url) {
            $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST)));
            if ($host === '') {
                return false;
            }
            if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.local')) {
                continue;
            }
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $isPublic = filter_var(
                    $host,
                    FILTER_VALIDATE_IP,
                    FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                ) !== false;
                if (!$isPublic) {
                    continue;
                }
            }

            return false;
        }

        return true;
    }

    private function assertEndpointAllowed(): void
    {
        if ($this->hasCustomClient) {
            return;
        }
        if (!$this->isEndpointAllowed()) {
            $message = 'External AI provider endpoint is blocked by server security policy.';
            $this->lastDiscoveryError = $message;
            throw new \RuntimeException($message);
        }
    }

    public function getDefaultModel(): string
    {
        return $this->defaultModel;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function getLastDiscoveryError(): ?string
    {
        return $this->lastDiscoveryError;
    }

    /**
     * Determine whether a model ID or raw catalog entry is an embedding / rerank model.
     */
    public function isEmbeddingModel(string $id, array $raw = []): bool
    {
        return User::isEmbeddingModelId($id, $raw);
    }

    /**
     * Normalize any user or runtime thinking mode alias into its canonical key while preserving all supported levels.
     */
    public function normalizeThinkingMode(?string $mode): string
    {
        $clean = strtolower(trim((string) ($mode ?? 'medium')));

        return match ($clean) {
            'off', 'disabled', 'false', '0' => 'off',
            'none' => 'none',
            'on', 'enabled', 'true', '1', 'auto' => 'on',
            'minimal', 'min' => 'minimal',
            'low' => 'low',
            'medium', 'med', 'balanced' => 'medium',
            'high' => 'high',
            'xhigh', 'x-high', 'extra_high', 'extra-high', 'very_high', 'deep' => 'xhigh',
            'max', 'maximum', 'full' => 'max',
            default => 'medium',
        };
    }

    /**
     * Reconcile a requested thinking mode against a specific model's supported thinking_modes,
     * falling back cleanly to the closest supported tier without throwing on unsupported values.
     *
     * @param array<int, string> $thinkingModes
     */
    public function reconcileThinkingModeForModel(?string $requestedMode, array $thinkingModes, ?string $defaultMode = null): string
    {
        $allowed = [];
        foreach ($thinkingModes as $rawMode) {
            if (!is_string($rawMode) || trim($rawMode) === '') {
                continue;
            }
            $norm = $this->normalizeThinkingMode($rawMode);
            if (in_array($norm, self::CANONICAL_THINKING_MODES, true) && !in_array($norm, $allowed, true)) {
                $allowed[] = $norm;
            }
        }

        if (empty($allowed)) {
            return 'off';
        }

        $fallbackDefault = ($defaultMode !== null && trim($defaultMode) !== '')
            ? $this->normalizeThinkingMode($defaultMode)
            : $allowed[0];
        if (!in_array($fallbackDefault, $allowed, true)) {
            $fallbackDefault = $allowed[0];
        }

        if ($requestedMode === null || trim($requestedMode) === '') {
            return $fallbackDefault;
        }

        $requested = $this->normalizeThinkingMode($requestedMode);
        if (in_array($requested, $allowed, true)) {
            return $requested;
        }

        // Off-family reconciliation ('off' <-> 'none', or lowest active mode if reasoning_always_on)
        if (in_array($requested, self::THINKING_OFF_MODES, true)) {
            if (in_array('off', $allowed, true)) {
                return 'off';
            }
            if (in_array('none', $allowed, true)) {
                return 'none';
            }
            foreach (['minimal', 'low', 'on', 'medium', 'high', 'xhigh', 'max'] as $lowest) {
                if (in_array($lowest, $allowed, true)) {
                    return $lowest;
                }
            }

            return $allowed[0];
        }

        $nonOff = array_values(array_filter(
            $allowed,
            static fn (string $m): bool => !in_array($m, self::THINKING_OFF_MODES, true)
        ));

        if (empty($nonOff)) {
            return $allowed[0];
        }

        if ($nonOff === ['on']) {
            return 'on';
        }

        if ($requested === 'on') {
            if (!in_array($fallbackDefault, self::THINKING_OFF_MODES, true)) {
                return $fallbackDefault;
            }
            foreach (['medium', 'low', 'high', 'minimal', 'xhigh', 'max'] as $pref) {
                if (in_array($pref, $nonOff, true)) {
                    return $pref;
                }
            }

            return $nonOff[0];
        }

        $ranks = [
            'minimal' => 1,
            'low' => 2,
            'medium' => 3,
            'high' => 4,
            'xhigh' => 5,
            'max' => 6,
        ];

        $targetRank = $ranks[$requested] ?? 3;
        $bestMode = $nonOff[0];
        $bestDistance = PHP_INT_MAX;

        foreach ($nonOff as $candidate) {
            if (!isset($ranks[$candidate])) {
                continue;
            }
            $dist = abs($ranks[$candidate] - $targetRank);
            if ($dist < $bestDistance) {
                $bestDistance = $dist;
                $bestMode = $candidate;
            } elseif ($dist === $bestDistance) {
                // On equidistant tie: high+ requests prefer the higher tier (e.g. high -> xhigh on Qwen3.8),
                // while lower requests prefer the lower tier unless fallbackDefault matches.
                if ($targetRank >= 4 && ($ranks[$candidate] > ($ranks[$bestMode] ?? 0))) {
                    $bestMode = $candidate;
                } elseif ($targetRank < 4 && $candidate === $fallbackDefault) {
                    $bestMode = $candidate;
                }
            }
        }

        return $bestMode;
    }

    /**
     * Resolve and clamp a requested thinking mode against a known model's detected profile
     * (reads in-memory/cached catalog only, never issuing extra HTTP requests).
     */
    public function resolveThinkingModeForModel(?string $modelId, ?string $requestedMode = null): string
    {
        $clean = trim((string) ($modelId ?? ''));
        $entry = $this->findKnownModelEntry($clean !== '' ? $clean : $this->defaultModel);

        if (is_array($entry) && !empty($entry['capabilities_detected']) && !empty($entry['thinking_modes']) && is_array($entry['thinking_modes'])) {
            return $this->reconcileThinkingModeForModel(
                $requestedMode,
                $entry['thinking_modes'],
                is_string($entry['default_thinking_mode'] ?? null) ? $entry['default_thinking_mode'] : null
            );
        }

        return $this->normalizeThinkingMode($requestedMode ?? 'medium');
    }

    /**
     * Build structured UI/API thinking_mode_options metadata for an ordered list of canonical modes.
     *
     * @param array<int, string> $thinkingModes
     * @param array<int, string> $reasoningEffortOptions
     * @return array<int, array{
     *   value: string,
     *   label_key: string,
     *   short_label_key: string,
     *   description_key: ?string,
     *   is_off: bool,
     *   is_default: bool,
     *   reasoning_effort: ?string
     * }>
     */
    public static function buildThinkingModeOptions(
        array $thinkingModes,
        string $defaultThinkingMode,
        array $reasoningEffortOptions = []
    ): array {
        $effortLookup = array_flip($reasoningEffortOptions);
        $options = [];

        foreach ($thinkingModes as $mode) {
            $clean = strtolower(trim((string) $mode));
            if ($clean === '' || !in_array($clean, self::CANONICAL_THINKING_MODES, true)) {
                continue;
            }

            $isOff = in_array($clean, self::THINKING_OFF_MODES, true);
            $reasoningEffort = null;
            if (isset($effortLookup[$clean])) {
                $reasoningEffort = $clean;
            } elseif (in_array($clean, self::THINKING_EFFORT_ORDER, true)) {
                $reasoningEffort = $clean;
            }

            $options[] = [
                'value' => $clean,
                'label_key' => 'thinking_' . $clean,
                'short_label_key' => 'ai_thinking_short_' . $clean,
                'description_key' => null,
                'is_off' => $isOff,
                'is_default' => ($clean === $defaultThinkingMode),
                'reasoning_effort' => $reasoningEffort,
            ];
        }

        return $options;
    }

    /**
     * Resolve exact per-model thinking capabilities dynamically from runtime status, catalog metadata, and Jinja chat_template.
     *
     * @param array<string, mixed> $meta
     * @return array{
     *   supports_reasoning: bool,
     *   reasoning_style: ?string,
     *   reasoning_always_on: bool,
     *   reasoning_effort_options: array<int, string>,
     *   thinking_modes: array<int, string>,
     *   default_thinking_mode: string,
     *   thinking_mode_options: array<int, array<string, mixed>>
     * }
     */
    public function resolveModelThinkingProfile(array $meta): array
    {
        $templateMeta = (!empty($meta['chat_template']) && is_string($meta['chat_template']))
            ? $this->parseThinkingTemplateMetadata($meta['chat_template'])
            : [
                'reasoning_effort_options' => [],
                'has_enable_thinking' => false,
                'has_think_tags' => false,
                'default_reasoning_effort' => null,
            ];

        $reasoningStyle = isset($meta['reasoning_style']) && is_string($meta['reasoning_style']) && trim($meta['reasoning_style']) !== ''
            ? strtolower(trim($meta['reasoning_style']))
            : null;
        $reasoningAlwaysOn = !empty($meta['reasoning_always_on']);

        $rawEffortLists = [
            $meta['reasoning_effort_levels'] ?? null,
            $meta['reasoning_effort_options'] ?? null,
            $meta['supported_reasoning_efforts'] ?? null,
            $meta['reasoning_options'] ?? null,
            $templateMeta['reasoning_effort_options'],
        ];

        $normalizedEfforts = [];
        foreach ($rawEffortLists as $list) {
            if (!is_array($list) || empty($list)) {
                continue;
            }
            $cleaned = $this->normalizeAndOrderThinkingTokens($list);
            if (!empty($cleaned)) {
                $normalizedEfforts = $cleaned;
                break;
            }
        }

        $explicitThinkingModes = [];
        if (!empty($meta['explicit_thinking_modes']) && is_array($meta['explicit_thinking_modes'])) {
            $explicitThinkingModes = $this->normalizeAndOrderThinkingTokens($meta['explicit_thinking_modes']);
        }

        $hasNonOffInExplicit = !empty(array_filter(
            $explicitThinkingModes,
            static fn (string $m): bool => !in_array($m, self::THINKING_OFF_MODES, true)
        ));
        $hasNonOffInEfforts = !empty(array_filter(
            $normalizedEfforts,
            static fn (string $m): bool => !in_array($m, self::THINKING_OFF_MODES, true)
        ));

        if (array_key_exists('supports_reasoning', $meta) && is_bool($meta['supports_reasoning'])) {
            $supportsReasoning = $meta['supports_reasoning'];
        } elseif ($hasNonOffInExplicit || $hasNonOffInEfforts || $templateMeta['has_enable_thinking']) {
            $supportsReasoning = true;
        } else {
            $supportsReasoning = false;
        }

        $thinkingModes = ['off'];
        $reasoningEffortOptions = [];

        if (!$supportsReasoning) {
            $thinkingModes = ['off'];
            $reasoningEffortOptions = [];
        } elseif (!empty($explicitThinkingModes)) {
            $modes = $explicitThinkingModes;
            if ($reasoningAlwaysOn) {
                $modes = array_values(array_filter(
                    $modes,
                    static fn (string $m): bool => !in_array($m, self::THINKING_OFF_MODES, true)
                ));
            }
            $thinkingModes = !empty($modes) ? $modes : ['on'];
            $reasoningEffortOptions = array_values(array_filter(
                $thinkingModes,
                static fn (string $m): bool => in_array($m, self::THINKING_EFFORT_ORDER, true) || $m === 'none'
            ));
        } elseif (!empty($normalizedEfforts)) {
            $effortTiers = array_values(array_filter(
                $normalizedEfforts,
                static fn (string $m): bool => in_array($m, self::THINKING_EFFORT_ORDER, true)
            ));
            $hasExplicitNone = in_array('none', $normalizedEfforts, true);
            $hasExplicitOff = in_array('off', $normalizedEfforts, true);
            $usesEnableThinking = $templateMeta['has_enable_thinking']
                || ($reasoningStyle !== null && str_contains($reasoningStyle, 'enable_thinking'));

            $modes = [];
            if (!$reasoningAlwaysOn) {
                if ($hasExplicitNone && !$hasExplicitOff && !$usesEnableThinking) {
                    $modes[] = 'none';
                } else {
                    $modes[] = 'off';
                }
            }

            foreach ($effortTiers as $tier) {
                if (!in_array($tier, $modes, true)) {
                    $modes[] = $tier;
                }
            }

            if (empty($modes)) {
                $modes = $reasoningAlwaysOn ? ['on'] : ['off', 'on'];
            }

            $thinkingModes = $modes;
            $reasoningEffortOptions = array_values(array_filter(
                $thinkingModes,
                static fn (string $m): bool => in_array($m, self::THINKING_EFFORT_ORDER, true)
                    || ($m === 'none' && $hasExplicitNone)
            ));
        } else {
            // Supports reasoning without explicit non-empty effort levels
            $isExplicitBinary = in_array($reasoningStyle, ['enable_thinking', 'boolean', 'toggle', 'tag', 'think_tag'], true)
                || $templateMeta['has_enable_thinking']
                || $templateMeta['has_think_tags']
                || !empty($meta['has_explicit_empty_effort_levels']);

            if ($isExplicitBinary) {
                $thinkingModes = $reasoningAlwaysOn ? ['on'] : ['off', 'on'];
                $reasoningEffortOptions = [];
                if ($reasoningStyle === null && $templateMeta['has_enable_thinking']) {
                    $reasoningStyle = 'enable_thinking';
                }
            } elseif ($reasoningStyle !== null && str_contains($reasoningStyle, 'effort')) {
                $reasoningEffortOptions = ['low', 'medium', 'high'];
                $thinkingModes = $reasoningAlwaysOn
                    ? ['low', 'medium', 'high']
                    : ['off', 'low', 'medium', 'high'];
            } else {
                // Minimal runtime status reporting only supports_reasoning=true without style/template/levels
                $reasoningEffortOptions = [];
                $thinkingModes = $reasoningAlwaysOn
                    ? ['low', 'medium', 'high']
                    : ['off', 'low', 'medium', 'high'];
            }
        }

        // Determine default_thinking_mode guaranteed to be in $thinkingModes
        $defaultThinkingMode = $thinkingModes[0];
        if ($supportsReasoning) {
            $runtimeDefault = isset($meta['reasoning_effort_default']) && is_string($meta['reasoning_effort_default']) && trim($meta['reasoning_effort_default']) !== ''
                ? $this->normalizeThinkingMode($meta['reasoning_effort_default'])
                : null;

            if ($runtimeDefault !== null && in_array($runtimeDefault, $thinkingModes, true)) {
                $defaultThinkingMode = $runtimeDefault;
            } else {
                $picked = null;
                foreach (['medium', 'on', 'low', 'high', 'xhigh', 'minimal', 'max'] as $candidate) {
                    if (in_array($candidate, $thinkingModes, true)) {
                        $picked = $candidate;
                        break;
                    }
                }
                $defaultThinkingMode = $picked ?? $thinkingModes[0];
            }
        }

        return [
            'supports_reasoning' => $supportsReasoning,
            'reasoning_style' => $reasoningStyle,
            'reasoning_always_on' => $reasoningAlwaysOn,
            'reasoning_effort_options' => array_values($reasoningEffortOptions),
            'thinking_modes' => array_values($thinkingModes),
            'default_thinking_mode' => $defaultThinkingMode,
            'thinking_mode_options' => self::buildThinkingModeOptions(
                $thinkingModes,
                $defaultThinkingMode,
                $reasoningEffortOptions
            ),
        ];
    }

    /**
     * Sanitize error text for safe client/UI consumption: strips internal engine vendor names,
     * environment variable names, and private/local host URLs & ports.
     */
    public function sanitizeClientError(string $message): string
    {
        $clean = trim($message);
        if ($clean === '') {
            return 'AI Engine request failed.';
        }

        // Strip internal env var disclosures
        $clean = (string) preg_replace(
            '/\bUNSLOTH_[A-Z0-9_]+(?:=[^\s.,;)]+)?/i',
            'server security policy',
            $clean
        );

        // Strip internal URLs (http(s)://host:port/...) and raw local/RFC1918 IP:port patterns
        $clean = (string) preg_replace(
            '#https?://[^\s\'"<>,;)\]]+#i',
            'AI Engine',
            $clean
        );
        $clean = (string) preg_replace(
            '/\b(?:127\.0\.0\.1|localhost|192\.168\.\d{1,3}\.\d{1,3}|10\.\d{1,3}\.\d{1,3}\.\d{1,3}|172\.(?:1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3})(?::\d{2,5})?\b/i',
            'AI Engine',
            $clean
        );

        // Scrub vendor/runtime branding (preserve model slug after lmstudio-community/ or unsloth/)
        $clean = (string) preg_replace('/\b(?:lmstudio-community|lmstudio|unsloth)\//i', '', $clean);
        $clean = (string) preg_replace('/\bUnsloth(?:\s+Studio)?\b/i', 'AI Engine', $clean);
        $clean = (string) preg_replace('/\bLM[\s_-]*Studio\b/i', 'AI Engine', $clean);
        $clean = (string) preg_replace('/\blmstudio\b/i', 'AI Engine', $clean);

        // Collapse awkward duplicates created by substitutions
        $clean = (string) preg_replace('/\bAI Engine(?:\s+(?:at|on|to)\s+AI Engine)+\b/i', 'AI Engine', $clean);
        $clean = (string) preg_replace('/\bAI Engine(?:\s+AI Engine)+\b/i', 'AI Engine', $clean);
        $clean = (string) preg_replace('/\s{2,}/', ' ', $clean);

        return trim($clean);
    }

    /**
     * Format a model identifier cleanly for user-facing error messages without exposing vendor repo prefixes.
     */
    protected function formatModelDisplayForError(string $modelId): string
    {
        $clean = trim($modelId);
        if ($clean === '') {
            return 'AI model';
        }
        if (str_contains($clean, '/')) {
            $prefix = substr($clean, 0, strpos($clean, '/'));
            if (preg_match('/unsloth|lm[\s_-]*studio/i', $prefix)) {
                return substr($clean, strrpos($clean, '/') + 1);
            }
        }

        return $clean;
    }

    /**
     * Scrub vendor-branded publishers from public API model payloads.
     */
    protected function sanitizePublisher(?string $publisher): ?string
    {
        $clean = trim((string) ($publisher ?? ''));
        if ($clean === '' || preg_match('/unsloth|lm[\s_-]*studio/i', $clean)) {
            return null;
        }

        return $clean;
    }

    /**
     * Scrub vendor-branded engine names from loaded instance metadata.
     */
    protected function sanitizeEngineName(?string $engine): string
    {
        $clean = trim((string) ($engine ?? ''));
        if ($clean === '' || preg_match('/unsloth|lm[\s_-]*studio/i', $clean)) {
            return 'ai-engine';
        }

        return $clean;
    }

    /**
     * Scrub vendor-branded prefixes from model display names.
     */
    protected function sanitizeDisplayName(string $name, string $fallbackSlug): string
    {
        $clean = trim($name);
        if ($clean !== '' && str_contains($clean, '/')) {
            $prefix = substr($clean, 0, strpos($clean, '/'));
            if (preg_match('/unsloth|lm[\s_-]*studio/i', $prefix)) {
                $clean = trim(substr($clean, strrpos($clean, '/') + 1));
            }
        }

        return $clean !== '' ? $clean : $this->humanizeModelName($fallbackSlug);
    }

    /**
     * Normalize raw thinking/effort tokens and sort them in canonical ascending order.
     *
     * @param array<int, mixed> $tokens
     * @return array<int, string>
     */
    protected function normalizeAndOrderThinkingTokens(array $tokens): array
    {
        $seen = [];
        foreach ($tokens as $raw) {
            if (!is_scalar($raw)) {
                continue;
            }
            $str = strtolower(trim((string) $raw));
            if ($str === '') {
                continue;
            }
            // Only accept recognized thinking/effort tokens (do not turn arbitrary noise into 'medium')
            $mapped = match ($str) {
                'off', 'disabled', 'false', '0' => 'off',
                'none' => 'none',
                'on', 'enabled', 'true', '1' => 'on',
                'minimal', 'min' => 'minimal',
                'low' => 'low',
                'medium', 'med', 'balanced' => 'medium',
                'high' => 'high',
                'xhigh', 'x-high', 'extra_high', 'extra-high', 'very_high' => 'xhigh',
                'max', 'maximum', 'full' => 'max',
                default => null,
            };
            if ($mapped !== null) {
                $seen[$mapped] = true;
            }
        }

        $ordered = [];
        foreach (self::CANONICAL_THINKING_MODES as $canonical) {
            if (isset($seen[$canonical])) {
                $ordered[] = $canonical;
            }
        }

        return $ordered;
    }

    /**
     * Lookup a model entry from in-memory or cached catalog without performing network I/O.
     *
     * @return array<string, mixed>|null
     */
    protected function findKnownModelEntry(string $canonical, ?string $execution = null): ?array
    {
        $catalog = $this->inMemoryModels;
        if ($catalog === null && !$this->hasCustomClient) {
            $cached = $this->safeCacheGet(self::CACHE_KEY_MODELS);
            if (is_array($cached) && !empty($cached)) {
                $catalog = $cached;
            }
        }

        if (!is_array($catalog) || empty($catalog)) {
            return null;
        }

        $matched = $this->findModelInCatalog($canonical, $catalog);
        if ($matched === null && $execution !== null && $execution !== '') {
            $matched = $this->findModelInCatalog($execution, $catalog);
        }

        return $matched;
    }

    /**
     * Discover all non-embedding LLM/VLM models from Unsloth Studio (/v1/models, /api/inference/models, /api/inference/status).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listLlmModels(bool $refresh = false): array
    {
        $this->lastDiscoveryError = null;
        $this->assertEndpointAllowed();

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

        // 1. Unsloth Studio OpenAI catalog (/v1/models) with /api/inference/models fallback
        $v1OpenAi = $this->fetchJsonEndpoint($this->apiBaseUrl . '/models', 8);
        if ($v1OpenAi['ok'] && is_array($v1OpenAi['data'])) {
            $items = $v1OpenAi['data']['data'] ?? $v1OpenAi['data']['models'] ?? [];
            if (is_array($items)) {
                $discovered = $this->mergeModelCatalog($discovered, $items);
            }
        }

        $infModels = null;
        if (empty($discovered) && (!$this->hasCustomClient || !$v1OpenAi['ok'])) {
            $infModels = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/models', 8);
            if ($infModels['ok'] && is_array($infModels['data'])) {
                $items = $infModels['data']['data'] ?? $infModels['data']['models'] ?? [];
                if (is_array($items)) {
                    $discovered = $this->mergeModelCatalog($discovered, $items);
                }
            }
        }

        // 2. Enrich with live Unsloth runtime state from GET /api/inference/status
        $this->lastUnslothStatus = null;
        $statusResp = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/status', 8);

        // 3. Fetch local complete GGUF refs (ref:...) from GET /api/models/local
        //    so load/unload targets local weights without triggering HF downloads.
        $shouldProbeLocal = !$this->hasCustomClient || (bool) config('services.unsloth.probe_local_models', false);
        if ($shouldProbeLocal && !empty($discovered)) {
            $localResp = $this->fetchJsonEndpoint($this->rootUrl . '/api/models/local', 5);
            if ($localResp['ok'] && is_array($localResp['data'])) {
                $localItems = $localResp['data']['models'] ?? $localResp['data']['data'] ?? [];
                if (is_array($localItems)) {
                    $discovered = $this->attachUnslothLocalRefs($discovered, $localItems);
                }
            }
        }

        if ($statusResp['ok'] && is_array($statusResp['data'])) {
            $this->lastUnslothStatus = $statusResp['data'];
            $discovered = $this->enrichCatalogWithUnslothStatus($discovered, $statusResp['data']);
        }

        $discovered = $this->deduplicateUnslothCatalog($discovered);

        if (empty($discovered)) {
            $errors = [];
            if (!$v1OpenAi['ok'] && !empty($v1OpenAi['error'])) {
                $errors[] = '/v1/models: ' . $v1OpenAi['error'];
            }
            if (is_array($infModels) && !$infModels['ok'] && !empty($infModels['error'])) {
                $errors[] = '/api/inference/models: ' . $infModels['error'];
            }
            if (!$statusResp['ok'] && !empty($statusResp['error'])) {
                $errors[] = '/api/inference/status: ' . $statusResp['error'];
            }
            $this->lastDiscoveryError = !empty($errors)
                ? $this->sanitizeClientError('AI Engine discovery failed (' . implode('; ', $errors) . ').')
                : 'AI Engine is unreachable or returned no models.';
        }

        $models = $this->sortModels(array_values($discovered));
        $this->inMemoryModels = $models;

        if (!$this->hasCustomClient && !empty($models)) {
            $this->safeCachePut(self::CACHE_KEY_MODELS, $models, self::CACHE_TTL_SECONDS);
            $this->safeCachePut(
                'unsloth.known_live_model_ids',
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
                $this->safeCachePut('unsloth.instance_aliases', $aliases, 300);
            }
        }

        return $models;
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
     * Dynamically detect runtime capabilities for a model without hardcoding by model name.
     *
     * @return array{
     *   model: string,
     *   detected: bool,
     *   source: string,
     *   is_loaded: bool,
     *   supports_tools: bool,
     *   supports_vision: bool,
     *   supports_reasoning: bool,
     *   reasoning_effort_options: array<int, string>,
     *   context_length: ?int,
     *   max_context_length: ?int,
     *   parallel_slots: ?int,
     *   backend: string
     * }
     */
    public function detectModelCapabilities(?string $modelId = null, bool $refresh = false): array
    {
        $clean = trim((string) ($modelId ?? ''));
        if ($clean === '') {
            $clean = $this->defaultModel;
        }

        $initialCanonical = $this->resolveModelIdAlias($clean);
        if (!$refresh && !$this->hasCustomClient) {
            $cached = $this->safeCacheGet($this->capabilitiesCacheKey($initialCanonical));
            if (is_array($cached)) {
                return $cached;
            }
        }

        $catalog = [];
        if ($refresh) {
            try {
                $catalog = $this->listLlmModels(true);
            } catch (\Throwable) {
                $catalog = $this->inMemoryModels ?? [];
            }
        } elseif ($this->inMemoryModels !== null) {
            $catalog = $this->inMemoryModels;
        } else {
            try {
                $catalog = $this->listLlmModels(false);
            } catch (\Throwable) {
                $catalog = [];
            }
        }

        $canonical = $this->resolveModelIdAlias($clean, array_column($catalog, 'id'));
        $matched = $this->findModelInCatalog($canonical, $catalog)
            ?? $this->findModelInCatalog($clean, $catalog);
        if ($matched !== null && !empty($matched['id'])) {
            $canonical = (string) $matched['id'];
        }

        if (!$refresh && !$this->hasCustomClient && strcasecmp($canonical, $initialCanonical) !== 0) {
            $cachedCanonical = $this->safeCacheGet($this->capabilitiesCacheKey($canonical));
            if (is_array($cachedCanonical)) {
                return $cachedCanonical;
            }
        }

        $backend = 'unsloth';

        $detected = false;
        $source = 'none';
        $isLoaded = (bool) ($matched['is_loaded'] ?? false);
        $supportsTools = false;
        $supportsVision = false;
        $supportsReasoning = null;
        $reasoningStyle = is_string($matched['reasoning_style'] ?? null) ? $matched['reasoning_style'] : null;
        $reasoningAlwaysOn = (bool) ($matched['reasoning_always_on'] ?? false);
        $reasoningEffortDefault = null;
        $reasoningEffortOptions = [];
        $explicitThinkingModes = [];
        $chatTemplate = null;
        $contextLength = isset($matched['loaded_context_length']) && (int) $matched['loaded_context_length'] > 0
            ? (int) $matched['loaded_context_length']
            : null;
        $maxContextLength = isset($matched['max_context_length']) && (int) $matched['max_context_length'] > 0
            ? (int) $matched['max_context_length']
            : null;
        $parallelSlots = isset($matched['parallel_slots']) && is_numeric($matched['parallel_slots'])
            ? (int) $matched['parallel_slots']
            : null;

        if ($this->lastUnslothStatus === null && ($this->hasCustomClient || $this->isEndpointAllowed())) {
            $statusResp = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/status', 8);
            if ($statusResp['ok'] && is_array($statusResp['data'])) {
                $this->lastUnslothStatus = $statusResp['data'];
            }
        }

        if (is_array($this->lastUnslothStatus) && $this->statusMatchesModel($this->lastUnslothStatus, $canonical, $matched)) {
            $status = $this->lastUnslothStatus;
            $isLoaded = true;
            $detected = true;
            $source = 'engine_status';

            if (array_key_exists('supports_tools', $status)) {
                $supportsTools = (bool) $status['supports_tools'];
            } elseif ($matched !== null && !empty($matched['capabilities_detected'])) {
                $supportsTools = (bool) ($matched['supports_tools'] ?? false);
            }

            if (array_key_exists('is_vision', $status)) {
                $supportsVision = (bool) $status['is_vision'];
            } elseif (array_key_exists('supports_vision', $status)) {
                $supportsVision = (bool) $status['supports_vision'];
            } elseif ($matched !== null && !empty($matched['capabilities_detected'])) {
                $supportsVision = (bool) ($matched['supports_vision'] ?? false);
            }

            if (!empty($status['chat_template']) && is_string($status['chat_template'])) {
                $chatTemplate = $status['chat_template'];
            }
            if (!empty($status['reasoning_style']) && is_string($status['reasoning_style'])) {
                $reasoningStyle = trim($status['reasoning_style']);
            }
            if (array_key_exists('reasoning_always_on', $status)) {
                $reasoningAlwaysOn = (bool) $status['reasoning_always_on'];
            }
            if (!empty($status['reasoning_effort_default']) && is_string($status['reasoning_effort_default'])) {
                $reasoningEffortDefault = trim($status['reasoning_effort_default']);
            }
            if (!empty($status['thinking_modes']) && is_array($status['thinking_modes'])) {
                $explicitThinkingModes = array_values(array_map('strval', $status['thinking_modes']));
            }

            $statusEffortRaw = null;
            $hasExplicitEmptyEffortLevels = false;
            foreach (['reasoning_effort_levels', 'reasoning_effort_options', 'supported_reasoning_efforts'] as $effortKey) {
                if (array_key_exists($effortKey, $status) && is_array($status[$effortKey])) {
                    if (!empty($status[$effortKey])) {
                        $statusEffortRaw = array_values(array_map('strval', $status[$effortKey]));
                    } else {
                        $hasExplicitEmptyEffortLevels = true;
                    }
                    break;
                }
            }

            $reasoningEffortOptions = is_array($statusEffortRaw)
                ? $statusEffortRaw
                : (is_array($matched['reasoning_effort_options'] ?? null) ? $matched['reasoning_effort_options'] : []);

            if (array_key_exists('supports_reasoning', $status)) {
                $supportsReasoning = (bool) $status['supports_reasoning'];
            } elseif ($matched !== null && !empty($matched['capabilities_detected']) && array_key_exists('supports_reasoning', $matched)) {
                $supportsReasoning = (bool) $matched['supports_reasoning'];
            }

            if (isset($status['context_length']) && (int) $status['context_length'] > 0) {
                $contextLength = (int) $status['context_length'];
            }
            if (isset($status['max_context_length']) && (int) $status['max_context_length'] > 0) {
                $maxContextLength = (int) $status['max_context_length'];
            } elseif (isset($status['native_context_length']) && (int) $status['native_context_length'] > 0 && $maxContextLength === null) {
                $maxContextLength = (int) $status['native_context_length'];
            }
            if (isset($status['parallel_slots']) && is_numeric($status['parallel_slots'])) {
                $parallelSlots = (int) $status['parallel_slots'];
            }
        }

        if (!$detected && $matched !== null && !empty($matched['capabilities_detected'])) {
            $detected = true;
            $source = (string) ($matched['capabilities_source'] ?? 'model_catalog');
            if (strcasecmp($source, 'unsloth_inference_status') === 0) {
                $source = 'engine_status';
            }
            $supportsTools = (bool) ($matched['supports_tools'] ?? false);
            $supportsVision = (bool) ($matched['supports_vision'] ?? false);
            $supportsReasoning = (bool) ($matched['supports_reasoning'] ?? false);
            $reasoningStyle = is_string($matched['reasoning_style'] ?? null) ? $matched['reasoning_style'] : null;
            $reasoningAlwaysOn = (bool) ($matched['reasoning_always_on'] ?? false);
            $reasoningEffortOptions = is_array($matched['reasoning_effort_options'] ?? null)
                ? $matched['reasoning_effort_options']
                : (is_array($matched['reasoning_options'] ?? null) ? $matched['reasoning_options'] : []);
            if (!empty($matched['thinking_modes']) && is_array($matched['thinking_modes'])) {
                $explicitThinkingModes = $matched['thinking_modes'];
            }
        }

        $profileInput = [
            'reasoning_style' => $reasoningStyle,
            'reasoning_always_on' => $reasoningAlwaysOn,
            'reasoning_effort_options' => $reasoningEffortOptions,
            'reasoning_effort_default' => $reasoningEffortDefault,
            'explicit_thinking_modes' => $explicitThinkingModes,
            'has_explicit_empty_effort_levels' => $hasExplicitEmptyEffortLevels ?? false,
            'chat_template' => $chatTemplate,
        ];
        if (is_bool($supportsReasoning)) {
            $profileInput['supports_reasoning'] = $supportsReasoning;
        } elseif (!$detected) {
            $profileInput['supports_reasoning'] = false;
        }

        $thinkingProfile = $this->resolveModelThinkingProfile($profileInput);

        $result = [
            'model' => $canonical,
            'detected' => $detected,
            'source' => $source,
            'is_loaded' => $isLoaded,
            'supports_tools' => $supportsTools,
            'supports_vision' => $supportsVision,
            'supports_reasoning' => $thinkingProfile['supports_reasoning'],
            'reasoning_style' => $thinkingProfile['reasoning_style'],
            'reasoning_always_on' => $thinkingProfile['reasoning_always_on'],
            'reasoning_effort_options' => $thinkingProfile['reasoning_effort_options'],
            'thinking_modes' => $thinkingProfile['thinking_modes'],
            'default_thinking_mode' => $thinkingProfile['default_thinking_mode'],
            'thinking_mode_options' => $thinkingProfile['thinking_mode_options'],
            'context_length' => $contextLength,
            'max_context_length' => $maxContextLength,
            'parallel_slots' => $parallelSlots,
            'backend' => $backend,
        ];

        if (!$this->hasCustomClient) {
            $this->cacheModelCapabilities($canonical, $result);
        }

        return $result;
    }

    /**
     * Load a model into Unsloth Studio memory if not already loaded.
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

        $this->assertEndpointAllowed();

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

        $startedAt = microtime(true);
        $loadTimeout = max($this->timeout, 180);

        return $this->loadUnslothModel($targetKey, $contextLength, $matched, $models, $startedAt, $loadTimeout);
    }

    /**
     * Load a model on Unsloth Studio via POST /api/inference/load with optional status polling.
     *
     * @param array<string, mixed>|null $matched
     * @param array<int, array<string, mixed>> $models
     * @return array{
     *   loaded: bool,
     *   already_loaded: bool,
     *   model: string,
     *   instance_id: string,
     *   context_length: ?int,
     *   load_time_ms: int
     * }
     */
    protected function loadUnslothModel(
        string $targetKey,
        ?int $contextLength,
        ?array $matched,
        array $models,
        float $startedAt,
        int $loadTimeout
    ): array {
        $unslothTimeout = min(max($loadTimeout, 120), 300);
        $localRef = is_array($matched) ? trim((string) ($matched['local_ref'] ?? '')) : '';
        $localRef = ($localRef !== '' && str_starts_with($localRef, 'ref:')) ? $localRef : null;

        // Pre-check /api/inference/status before posting to /api/inference/load so we fail fast
        // if another model is already loading or guard/poll if this model is already in flight.
        $shouldPreflight = !$this->hasCustomClient || (bool) config('services.unsloth.preflight_status_check', false);
        if ($shouldPreflight) {
            $preCheck = $this->preflightUnslothLoadStatus($targetKey, $localRef, $contextLength, $matched, $startedAt);
            if ($preCheck !== null) {
                return $preCheck;
            }
        }

        $payload = $this->buildUnslothLoadPayload($targetKey, $contextLength, $matched);
        $resp = $this->postJsonEndpoint($this->rootUrl . '/api/inference/load', $payload, $unslothTimeout);

        if ($resp['ok'] && is_array($resp['data'])) {
            if ($this->unslothLoadNeedsPolling($resp)) {
                return $this->pollUnslothLoadUntilReady($targetKey, $contextLength, $matched, $startedAt, $unslothTimeout, $localRef);
            }

            return $this->buildLoadResult($resp['data'], $targetKey, $contextLength, $matched, $startedAt);
        }

        // Guardrail unload-and-retry when another model occupies VRAM/memory
        if (!$resp['ok'] && $this->isResourceGuardrailError((string) ($resp['error'] ?? ''))) {
            $otherModels = $this->collectOtherLoadedInstanceIds($models, $targetKey);
            if (!empty($otherModels)) {
                foreach ($otherModels as $otherId) {
                    try {
                        $this->unloadModel($otherId);
                    } catch (\Throwable $e) {
                        Log::warning("[UnslothClient] Unsloth guardrail unload failed for '{$otherId}': " . $e->getMessage());
                    }
                }

                $retryResp = $this->postJsonEndpoint($this->rootUrl . '/api/inference/load', $payload, $unslothTimeout);
                if ($retryResp['ok'] && is_array($retryResp['data'])) {
                    if ($this->unslothLoadNeedsPolling($retryResp)) {
                        return $this->pollUnslothLoadUntilReady($targetKey, $contextLength, $matched, $startedAt, $unslothTimeout, $localRef);
                    }

                    return $this->buildLoadResult($retryResp['data'], $targetKey, $contextLength, $matched, $startedAt);
                }
                $resp = $retryResp;
            }
        }

        if (in_array((int) $resp['status'], [404, 405, 501], true)) {
            return $this->warmupChatCompletionLoad($targetKey, $contextLength, $matched, $startedAt, $unslothTimeout);
        }

        // If the HTTP connection timed out while Unsloth Studio is loading a large GGUF in the background,
        // inspect /api/inference/status and poll until ready when the load is actually in flight.
        if ((int) $resp['status'] === 0 && !$this->hasCustomClient) {
            $probe = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/status', 5);
            if ($probe['ok'] && is_array($probe['data'])) {
                $st = $probe['data'];
                $matchTargets = array_values(array_filter([
                    strtolower($targetKey),
                    $localRef !== null ? strtolower($localRef) : '',
                ]));
                $loadingLower = array_map('strtolower', array_filter(array_map('strval', is_array($st['loading'] ?? null) ? $st['loading'] : [])));
                $loadedLower = array_map('strtolower', array_filter(array_map('strval', array_merge(
                    is_array($st['loaded'] ?? null) ? $st['loaded'] : [],
                    is_array($st['serving'] ?? null) ? $st['serving'] : []
                ))));
                $activeLower = strtolower(trim((string) ($st['active_model'] ?? $st['model_identifier'] ?? '')));

                if (empty($st['load_in_flight']) && (!empty(array_intersect($matchTargets, $loadedLower)) || ($activeLower !== '' && in_array($activeLower, $matchTargets, true)))) {
                    return $this->buildLoadResult($st, $targetKey, $contextLength, $matched, $startedAt);
                }

                if (!empty($st['load_in_flight']) || !empty(array_intersect($matchTargets, $loadingLower))) {
                    return $this->pollUnslothLoadUntilReady($targetKey, $contextLength, $matched, $startedAt, $unslothTimeout, $localRef);
                }
            }
        }

        $targetDisplay = $this->formatModelDisplayForError($targetKey);
        throw new \RuntimeException(
            $resp['error']
                ? $this->sanitizeClientError((string) $resp['error'])
                : "Failed to load AI model '{$targetDisplay}' (HTTP {$resp['status']})."
        );
    }

    /**
     * Pre-check GET /api/inference/status before posting to /api/inference/load.
     * Returns a completed load result if already loaded or finishes within a bounded in-flight check,
     * throws immediately if another model is in flight or an already-loading target is wedged, or returns null to proceed.
     *
     * @param array<string, mixed>|null $matched
     * @return array{
     *   loaded: bool,
     *   already_loaded: bool,
     *   model: string,
     *   instance_id: string,
     *   context_length: ?int,
     *   load_time_ms: int
     * }|null
     */
    protected function preflightUnslothLoadStatus(
        string $targetKey,
        ?string $localRef,
        ?int $contextLength,
        ?array $matched,
        float $startedAt
    ): ?array {
        $statusResp = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/status', 5);
        if (!$statusResp['ok'] || !is_array($statusResp['data'])) {
            return null;
        }

        $st = $statusResp['data'];
        $matchTargets = array_values(array_filter([
            strtolower($targetKey),
            $localRef !== null ? strtolower($localRef) : '',
        ]));
        $inFlight = !empty($st['load_in_flight']);
        $loadedLower = array_map('strtolower', array_filter(array_map('strval', array_merge(
            is_array($st['loaded'] ?? null) ? $st['loaded'] : [],
            is_array($st['serving'] ?? null) ? $st['serving'] : []
        ))));
        $activeLower = strtolower(trim((string) ($st['active_model'] ?? $st['model_identifier'] ?? '')));

        $isTargetLoaded = !empty(array_intersect($matchTargets, $loadedLower))
            || ($activeLower !== '' && in_array($activeLower, $matchTargets, true));

        if ($isTargetLoaded && !$inFlight) {
            return $this->buildLoadResult($st, $targetKey, $contextLength, $matched, $startedAt);
        }

        if (!$inFlight) {
            return null;
        }

        $loadingRaw = array_values(array_filter(array_map('strval', is_array($st['loading'] ?? null) ? $st['loading'] : [])));
        $loadingLower = array_map('strtolower', $loadingRaw);
        $targetIsLoading = !empty(array_intersect($matchTargets, $loadingLower));

        if (!$targetIsLoading) {
            $otherModel = $this->formatModelDisplayForError($loadingRaw[0] ?? 'another model');
            $targetDisplay = $this->formatModelDisplayForError($targetKey);
            throw new \RuntimeException(
                "AI Engine is currently busy loading '{$otherModel}'. Wait for it to finish or restart the AI Engine before loading '{$targetDisplay}'."
            );
        }

        return $this->pollWedgedInFlightLoad($targetKey, $localRef, $contextLength, $matched, $startedAt);
    }

    /**
     * Bounded 20s poll via /api/inference/load-progress + /api/inference/status when the target model
     * is already reported as in-flight before we issue a new load request.
     *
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
    protected function pollWedgedInFlightLoad(
        string $targetKey,
        ?string $localRef,
        ?int $contextLength,
        ?array $matched,
        float $startedAt
    ): array {
        $guardWindow = $this->hasCustomClient ? 0.5 : 20.0;
        $deadline = microtime(true) + $guardWindow;
        $pollIntervalUs = $this->hasCustomClient ? 10_000 : 2_000_000;
        $matchTargets = array_values(array_filter([
            strtolower($targetKey),
            $localRef !== null ? strtolower($localRef) : '',
        ]));

        $initialBytesLoaded = null;
        $lastBytesLoaded = 0;

        while (true) {
            $progResp = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/load-progress', 5);
            if ($progResp['ok'] && is_array($progResp['data'])) {
                $bytesLoaded = (int) ($progResp['data']['bytes_loaded'] ?? 0);
                if ($initialBytesLoaded === null) {
                    $initialBytesLoaded = $bytesLoaded;
                }
                $lastBytesLoaded = $bytesLoaded;
            }

            $statusResp = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/status', 5);
            if ($statusResp['ok'] && is_array($statusResp['data'])) {
                $st = $statusResp['data'];
                $inFlight = !empty($st['load_in_flight']);
                $loadedLower = array_map('strtolower', array_filter(array_map('strval', array_merge(
                    is_array($st['loaded'] ?? null) ? $st['loaded'] : [],
                    is_array($st['serving'] ?? null) ? $st['serving'] : []
                ))));
                $activeLower = strtolower(trim((string) ($st['active_model'] ?? $st['model_identifier'] ?? '')));
                $isTargetLoaded = !empty(array_intersect($matchTargets, $loadedLower))
                    || ($activeLower !== '' && in_array($activeLower, $matchTargets, true));

                if ($isTargetLoaded && !$inFlight) {
                    return $this->buildLoadResult($st, $targetKey, $contextLength, $matched, $startedAt);
                }

                if (!$inFlight && empty($st['loading']) && !$isTargetLoaded) {
                    $targetDisplay = $this->formatModelDisplayForError($targetKey);
                    throw new \RuntimeException("AI Engine stopped loading '{$targetDisplay}' before it became active.");
                }
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            usleep($pollIntervalUs);
        }

        $stalledNote = ($initialBytesLoaded !== null && $lastBytesLoaded <= $initialBytesLoaded)
            ? ' (load progress stalled with bytes_loaded unchanged)'
            : '';
        $targetDisplay = $this->formatModelDisplayForError($targetKey);

        throw new \RuntimeException(
            "AI Engine is already loading '{$targetDisplay}' and did not finish within 20s{$stalledNote}. Wait for it to complete or restart the AI Engine."
        );
    }

    /**
     * @param array<string, mixed>|null $matched
     * @return array<string, mixed>
     */
    protected function buildUnslothLoadPayload(string $targetKey, ?int $contextLength, ?array $matched): array
    {
        $localRef = is_array($matched) ? trim((string) ($matched['local_ref'] ?? '')) : '';
        if ($localRef !== '' && str_starts_with($localRef, 'ref:')) {
            $payload = [
                'model_path' => $localRef,
            ];
        } else {
            $payload = [
                'model_path' => $targetKey,
            ];

            $quant = is_array($matched) ? trim((string) ($matched['quantization'] ?? '')) : '';
            if ($quant !== '') {
                $payload['gguf_variant'] = $quant;
            }
        }

        if ($contextLength !== null && $contextLength > 0) {
            $payload['context_length'] = $contextLength;
            $payload['max_seq_length'] = $contextLength;
        }

        return $payload;
    }

    /**
     * @param array{ok: bool, status: int, data: mixed, error: ?string} $resp
     */
    protected function unslothLoadNeedsPolling(array $resp): bool
    {
        if ((int) ($resp['status'] ?? 0) === 202) {
            return true;
        }

        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        if (!empty($data['load_in_flight'])) {
            return true;
        }

        $loadStatus = strtolower(trim((string) ($data['status'] ?? '')));
        if (in_array($loadStatus, ['loading', 'queued', 'pending', 'starting'], true)) {
            return true;
        }

        return $loadStatus === 'ok' && empty($data['inference']) && empty($data['loaded']);
    }

    /**
     * Poll GET /api/inference/status until the target model is loaded and load_in_flight is false.
     *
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
    protected function pollUnslothLoadUntilReady(
        string $targetKey,
        ?int $contextLength,
        ?array $matched,
        float $startedAt,
        int $loadTimeout,
        ?string $localRef = null
    ): array {
        $deadline = $startedAt + max(10, $loadTimeout);
        $matchTargets = array_values(array_filter([
            strtolower($targetKey),
            $localRef !== null ? strtolower($localRef) : '',
        ]));
        $pollIntervalUs = $this->hasCustomClient ? 10_000 : 1_500_000;
        $sawInFlight = false;

        while (true) {
            $statusResp = $this->fetchJsonEndpoint($this->rootUrl . '/api/inference/status', 8);
            if ($statusResp['ok'] && is_array($statusResp['data'])) {
                $st = $statusResp['data'];

                if (!empty($st['_deferred_error']) && is_array($st['_deferred_error'])) {
                    $errMsg = $this->extractDetailMessage($st['_deferred_error']['detail'] ?? null)
                        ?: 'AI model load failed.';
                    throw new \RuntimeException($this->sanitizeClientError($errMsg));
                }

                if (!empty($st['error'])) {
                    $errMsg = is_string($st['error']) ? trim($st['error']) : ($st['error']['message'] ?? 'AI model load failed.');
                    throw new \RuntimeException($this->sanitizeClientError((string) $errMsg));
                }

                $inFlight = !empty($st['load_in_flight']);
                if ($inFlight || !empty($st['loading'])) {
                    $sawInFlight = true;
                }

                $loadedList = array_map(
                    'strtolower',
                    array_filter(array_map('strval', array_merge(
                        is_array($st['loaded'] ?? null) ? $st['loaded'] : [],
                        is_array($st['serving'] ?? null) ? $st['serving'] : []
                    )))
                );
                $activeModel = strtolower(trim((string) ($st['active_model'] ?? $st['model_identifier'] ?? '')));
                $isTargetLoaded = !empty(array_intersect($matchTargets, $loadedList))
                    || ($activeModel !== '' && in_array($activeModel, $matchTargets, true));

                if ($isTargetLoaded && !$inFlight) {
                    return $this->buildLoadResult($st, $targetKey, $contextLength, $matched, $startedAt);
                }

                if ($sawInFlight && !$inFlight && empty($st['loading']) && !$isTargetLoaded) {
                    $targetDisplay = $this->formatModelDisplayForError($targetKey);
                    throw new \RuntimeException("AI Engine stopped loading '{$targetDisplay}' before it became active.");
                }
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            usleep($pollIntervalUs);
        }

        $targetDisplay = $this->formatModelDisplayForError($targetKey);
        throw new \RuntimeException("Timed out waiting for AI Engine to load model '{$targetDisplay}'.");
    }

    /**
     * Trigger JIT model loading via a minimal 1-token chat completion.
     *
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
    protected function warmupChatCompletionLoad(
        string $targetKey,
        ?int $contextLength,
        ?array $matched,
        float $startedAt,
        int $loadTimeout
    ): array {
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
            $warmup['error'] ?: "Failed to warm up model '{$targetKey}'."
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

        $instanceId = trim((string) (
            $data['instance_id']
            ?? $data['model_identifier']
            ?? $data['active_model']
            ?? $data['model']
            ?? $targetKey
        )) ?: $targetKey;

        $resolvedCtx = $data['load_config']['context_length']
            ?? (isset($data['context_length']) && (int) $data['context_length'] > 0 ? (int) $data['context_length'] : null)
            ?? $contextLength
            ?? (isset($data['max_context_length']) && (int) $data['max_context_length'] > 0 ? (int) $data['max_context_length'] : null)
            ?? ($matched['max_context_length'] ?? null);

        $loadedTag = self::TAG_LOADED;

        $priorModels = $this->inMemoryModels;
        $this->clearModelCache();

        if (is_array($priorModels)) {
            $updated = false;
            foreach ($priorModels as &$entry) {
                if (strcasecmp((string) ($entry['id'] ?? ''), $targetKey) === 0) {
                    $entry['is_loaded'] = true;
                    $entry['state'] = 'loaded';
                    $entry['instance_id'] = $instanceId;
                    $entry['tag'] = $loadedTag;
                    if ($resolvedCtx !== null) {
                        $entry['loaded_context_length'] = (int) $resolvedCtx;
                    }
                    if (empty($entry['loaded_instances'])) {
                        $entry['loaded_instances'] = [[
                            'id' => $instanceId,
                            'engine' => 'ai-engine',
                            'config' => $resolvedCtx !== null ? ['context_length' => (int) $resolvedCtx] : [],
                        ]];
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
                    'tag' => $loadedTag,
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
     * Unload an active model instance from Unsloth Studio memory.
     *
     * @return array{unloaded: bool, instance_id: string}
     */
    public function unloadModel(string $instanceId): array
    {
        $clean = trim($instanceId);
        if ($clean === '') {
            throw new \InvalidArgumentException('Instance ID is required to unload a model.');
        }

        $this->assertEndpointAllowed();

        $modelPath = $clean;
        if (!str_starts_with($clean, 'ref:')) {
            $catalog = $this->inMemoryModels;
            if (!is_array($catalog) && !$this->hasCustomClient) {
                $cached = $this->safeCacheGet(self::CACHE_KEY_MODELS);
                $catalog = is_array($cached) ? $cached : null;
            }
            if (is_array($catalog)) {
                $matched = $this->findModelInCatalog($clean, $catalog);
                $localRef = is_array($matched) ? trim((string) ($matched['local_ref'] ?? '')) : '';
                if ($localRef !== '' && str_starts_with($localRef, 'ref:')) {
                    $modelPath = $localRef;
                }
            }
        }

        $resp = $this->postJsonEndpoint(
            $this->rootUrl . '/api/inference/unload',
            [
                'model_path' => $modelPath,
                'force_cancel_active' => true,
            ],
            15
        );

        if (!$resp['ok']) {
            $cleanDisplay = $this->formatModelDisplayForError($clean);
            throw new \RuntimeException(
                $resp['error']
                    ? $this->sanitizeClientError((string) $resp['error'])
                    : "Failed to unload model instance '{$cleanDisplay}' (HTTP {$resp['status']})."
            );
        }

        $this->lastUnslothStatus = null;
        $this->safeCacheForget(self::CACHE_KEY_MODELS);
        $this->clearCapabilityCaches();
        if (is_array($this->inMemoryModels)) {
            foreach ($this->inMemoryModels as &$entry) {
                $instances = array_values(array_filter(
                    $entry['loaded_instances'] ?? [],
                    fn ($inst) => strcasecmp((string) ($inst['id'] ?? ''), $clean) !== 0
                ));
                if (count($instances) !== count($entry['loaded_instances'] ?? [])
                    || strcasecmp((string) ($entry['instance_id'] ?? ''), $clean) === 0
                    || strcasecmp((string) ($entry['id'] ?? ''), $clean) === 0
                    || (!empty($entry['local_ref']) && strcasecmp((string) $entry['local_ref'], $clean) === 0)
                ) {
                    if (strcasecmp((string) ($entry['id'] ?? ''), $clean) === 0
                        || (!empty($entry['local_ref']) && strcasecmp((string) $entry['local_ref'], $clean) === 0)
                    ) {
                        $instances = [];
                    }
                    $entry['loaded_instances'] = $instances;
                    $entry['is_loaded'] = !empty($instances);
                    $entry['state'] = !empty($instances) ? 'loaded' : 'not-loaded';
                    $entry['instance_id'] = $instances[0]['id'] ?? null;
                    $entry['tag'] = !empty($instances) ? self::TAG_LOADED : self::TAG_AVAILABLE;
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
            $online = !empty($models);

            return [
                'online' => $online,
                'backend' => 'unsloth',
                'url' => $this->rootUrl,
                'api_url' => $this->apiBaseUrl,
                'default_model' => $this->defaultModel,
                'models_count' => count($models),
                'loaded_models' => array_values(array_map(fn (array $m) => [
                    'id' => $m['id'],
                    'instance_id' => $m['instance_id'] ?? $m['id'],
                    'display_name' => $m['display_name'],
                ], $loaded)),
                'error' => $online
                    ? null
                    : ($this->lastDiscoveryError ?: 'AI Engine is unreachable or returned no models.'),
            ];
        } catch (\Throwable $e) {
            return [
                'online' => false,
                'backend' => 'unsloth',
                'url' => $this->rootUrl,
                'api_url' => $this->apiBaseUrl,
                'default_model' => $this->defaultModel,
                'models_count' => 0,
                'loaded_models' => [],
                'error' => $this->sanitizeClientError($e->getMessage()),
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
     *   tool_calls: array<int, array<string, mixed>>,
     *   has_tool_calls: bool,
     *   raw: array<string, mixed>
     * }
     */
    public function chat(array $messages, ?string $model = null, array $options = []): array
    {
        $this->assertEndpointAllowed();
        $resolved = $this->resolveExecutionTarget($model);
        $matchedModel = $this->findKnownModelEntry($resolved['canonical'], $resolved['execution']);
        $thinkingMode = $this->resolveThinkingModeForModel(
            $resolved['canonical'],
            isset($options['thinking_mode']) ? (string) $options['thinking_mode'] : 'medium'
        );
        $payload = $this->buildChatPayload($messages, $resolved['execution'], $thinkingMode, $options, false, $matchedModel);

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
        $toolCalls = $this->normalizeToolCalls(is_array($msg['tool_calls'] ?? null) ? $msg['tool_calls'] : []);

        $toolsSent = !empty($payload['tools']);
        if ($toolsSent && empty($toolCalls) && AiContentSanitizer::hasLeakedToolCallXml($cleanAnswer)) {
            $recovered = AiContentSanitizer::extractXmlToolCalls($cleanAnswer);
            if (!empty($recovered)) {
                $toolCalls = $this->normalizeToolCalls($recovered);
            }
        }
        $cleanAnswer = AiContentSanitizer::stripLeakedToolCallXml($cleanAnswer);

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
            'tool_calls' => $toolCalls,
            'has_tool_calls' => !empty($toolCalls),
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
     * Stream OpenAI-compatible SSE chat completions, cleanly splitting CoT reasoning from answer text
     * and accumulating chunked tool_calls with cooperative cancellation support.
     *
     * Supported $callbacks keys:
     *  - onThinkingDelta(string $delta, int $elapsedMs): void
     *  - onThinkingDone(int $elapsedMs, bool $hasReasoning): void
     *  - onAnswerDelta(string $delta): void
     *  - onMeta(array $meta): void
     *  - onToolCallDelta(array $chunk): void
     *  - onToolCallsComplete(array $toolCalls): void
     *  - shouldAbort(): bool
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
     *   finish_reason: ?string,
     *   tool_calls: array<int, array<string, mixed>>,
     *   has_tool_calls: bool,
     *   aborted: bool
     * }
     */
    public function streamChat(array $messages, ?string $model = null, array $options = [], array $callbacks = []): array
    {
        $this->assertEndpointAllowed();
        $resolved = $this->resolveExecutionTarget($model);
        $matchedModel = $this->findKnownModelEntry($resolved['canonical'], $resolved['execution']);
        $thinkingMode = $this->resolveThinkingModeForModel(
            $resolved['canonical'],
            isset($options['thinking_mode']) ? (string) $options['thinking_mode'] : 'medium'
        );
        $payload = $this->buildChatPayload($messages, $resolved['execution'], $thinkingMode, $options, true, $matchedModel);

        $onThinkingDelta = $callbacks['onThinkingDelta'] ?? null;
        $onThinkingDone = $callbacks['onThinkingDone'] ?? null;
        $onAnswerDelta = $callbacks['onAnswerDelta'] ?? null;
        $onMeta = $callbacks['onMeta'] ?? null;
        $onToolCallDelta = $callbacks['onToolCallDelta'] ?? null;
        $onToolCallsComplete = $callbacks['onToolCallsComplete'] ?? null;
        $shouldAbort = $callbacks['shouldAbort'] ?? null;

        $streamStartedAt = microtime(true);
        $response = $this->openStreamWithRetry($payload, $thinkingMode);
        $body = $response->getBody();

        $fullReasoning = '';
        $fullAnswer = '';
        $rawStreamedAnswer = '';
        $toolsSent = !empty($payload['tools']);
        $usage = [];
        $finishReason = null;
        $actualModel = $resolved['execution'];
        $rawToolCallsByIndex = [];
        $aborted = false;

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

        $emitCleanAnswer = function (string $cleanDelta) use (
            &$fullAnswer,
            $finishThinking,
            $onAnswerDelta
        ): void {
            if ($cleanDelta === '') {
                return;
            }
            $finishThinking();
            $fullAnswer .= $cleanDelta;
            if (is_callable($onAnswerDelta)) {
                $onAnswerDelta($cleanDelta);
            }
        };

        $xmlAnswerFilter = AiContentSanitizer::createStreamXmlFilter($emitCleanAnswer);

        $emitAnswer = function (string $delta) use (
            &$rawStreamedAnswer,
            $xmlAnswerFilter
        ): void {
            if ($delta === '') {
                return;
            }
            $rawStreamedAnswer .= $delta;
            ($xmlAnswerFilter['push'])($delta);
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
            if (is_callable($shouldAbort) && $shouldAbort()) {
                $aborted = true;
                break;
            }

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
                if (is_callable($shouldAbort) && $shouldAbort()) {
                    $aborted = true;
                    break 2;
                }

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

                if (!empty($delta['tool_calls']) && is_array($delta['tool_calls'])) {
                    if ($inThinkTag && $closeBuffer !== '') {
                        $emitThinking($closeBuffer);
                        $closeBuffer = '';
                        $inThinkTag = false;
                    }
                    $finishThinking();

                    foreach ($delta['tool_calls'] as $tcChunk) {
                        if (!is_array($tcChunk)) {
                            continue;
                        }
                        $idx = isset($tcChunk['index']) ? (int) $tcChunk['index'] : count($rawToolCallsByIndex);
                        if (!isset($rawToolCallsByIndex[$idx])) {
                            $rawToolCallsByIndex[$idx] = [
                                'id' => '',
                                'type' => 'function',
                                'function' => [
                                    'name' => '',
                                    'arguments' => '',
                                ],
                            ];
                        }

                        if (isset($tcChunk['id']) && is_string($tcChunk['id']) && $tcChunk['id'] !== '') {
                            if ($rawToolCallsByIndex[$idx]['id'] === '') {
                                $rawToolCallsByIndex[$idx]['id'] = $tcChunk['id'];
                            }
                        }
                        if (isset($tcChunk['type']) && is_string($tcChunk['type']) && $tcChunk['type'] !== '') {
                            $rawToolCallsByIndex[$idx]['type'] = $tcChunk['type'];
                        }

                        $fnChunk = is_array($tcChunk['function'] ?? null) ? $tcChunk['function'] : [];
                        if (isset($fnChunk['name']) && is_string($fnChunk['name']) && $fnChunk['name'] !== '') {
                            if ($rawToolCallsByIndex[$idx]['function']['name'] === '') {
                                $rawToolCallsByIndex[$idx]['function']['name'] = $fnChunk['name'];
                            } elseif ($fnChunk['name'] !== $rawToolCallsByIndex[$idx]['function']['name']) {
                                $rawToolCallsByIndex[$idx]['function']['name'] .= $fnChunk['name'];
                            }
                        }
                        if (isset($fnChunk['arguments']) && is_string($fnChunk['arguments'])) {
                            $rawToolCallsByIndex[$idx]['function']['arguments'] .= $fnChunk['arguments'];
                        }

                        if (is_callable($onToolCallDelta)) {
                            $onToolCallDelta($tcChunk);
                        }
                    }
                }
            }
        }

        if ($aborted) {
            try {
                $body->close();
            } catch (\Throwable) {
                // ignore stream close error on abort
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

        ($xmlAnswerFilter['flush'])();
        $finishThinking();

        ksort($rawToolCallsByIndex);
        $toolCalls = $this->normalizeToolCalls(array_values($rawToolCallsByIndex));

        if (!$aborted && $toolsSent && empty($toolCalls) && AiContentSanitizer::hasLeakedToolCallXml($rawStreamedAnswer)) {
            $recovered = AiContentSanitizer::extractXmlToolCalls($rawStreamedAnswer);
            if (!empty($recovered)) {
                $toolCalls = $this->normalizeToolCalls($recovered);
            }
        }

        if (!$aborted && !empty($toolCalls) && is_callable($onToolCallsComplete)) {
            $onToolCallsComplete($toolCalls);
        }

        $cleanReasoning = trim($fullReasoning);
        $cleanFinalAnswer = AiContentSanitizer::stripLeakedToolCallXml(trim($fullAnswer));

        return [
            'content' => $cleanFinalAnswer,
            'reasoning' => $cleanReasoning !== '' ? $cleanReasoning : null,
            'thinking_ms' => $cleanReasoning !== '' ? $thinkingElapsedMs : null,
            'total_ms' => max(0, (int) round((microtime(true) - $streamStartedAt) * 1000)),
            'model' => $resolved['canonical'],
            'execution_model' => $resolved['execution'],
            'actual_model' => $actualModel,
            'thinking_mode' => $thinkingMode,
            'usage' => $usage,
            'finish_reason' => $finishReason,
            'tool_calls' => $toolCalls,
            'has_tool_calls' => !empty($toolCalls),
            'aborted' => $aborted,
        ];
    }

    /**
     * Normalize raw OpenAI/Unsloth tool_calls payloads with unique IDs and decoded argument diagnostics.
     *
     * @param array<int, mixed> $rawToolCalls
     * @return array<int, array{
     *   id: string,
     *   type: string,
     *   function: array{name: string, arguments: string},
     *   arguments_decoded: ?array<string, mixed>,
     *   arguments_valid: bool,
     *   arguments_error: ?string
     * }>
     */
    public function normalizeToolCalls(array $rawToolCalls): array
    {
        $normalized = [];
        $seenIds = [];

        foreach (array_values($rawToolCalls) as $idx => $tc) {
            if (!is_array($tc)) {
                continue;
            }

            $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
            $name = trim((string) ($fn['name'] ?? $tc['name'] ?? ''));
            $rawArgs = $fn['arguments'] ?? $tc['arguments'] ?? '';

            $rawId = trim((string) ($tc['id'] ?? ''));
            if ($rawId === '') {
                $rawId = 'call_' . ($idx + 1) . '_' . substr(md5($name . '|' . json_encode($rawArgs) . '|' . $idx), 0, 8);
            }
            $id = $rawId;
            $suffix = 2;
            while (isset($seenIds[$id])) {
                $id = $rawId . '_' . $suffix++;
            }
            $seenIds[$id] = true;

            $decoded = null;
            $valid = false;
            $err = null;

            if (is_array($rawArgs)) {
                $argsString = json_encode($rawArgs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
                $decoded = $rawArgs;
                $valid = true;
            } else {
                $argsString = (string) $rawArgs;
                $trimmedArgs = trim($argsString);
                if ($trimmedArgs === '') {
                    $argsString = '{}';
                    $decoded = [];
                    $valid = true;
                } else {
                    $parsed = json_decode($trimmedArgs, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($parsed)) {
                        $decoded = $parsed;
                        $valid = true;
                    } elseif (json_last_error() !== JSON_ERROR_NONE) {
                        $err = json_last_error_msg();
                    } else {
                        $err = 'Tool call arguments must decode to a JSON object.';
                    }
                }
            }

            $normalized[] = [
                'id' => $id,
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'arguments' => $argsString,
                ],
                'arguments_decoded' => $decoded,
                'arguments_valid' => $valid,
                'arguments_error' => $err,
            ];
        }

        return $normalized;
    }

    /**
     * Build an OpenAI-compatible assistant message containing tool_calls for multi-turn tool loops.
     *
     * @param array<int, array<string, mixed>> $toolCalls
     * @return array<string, mixed>
     */
    public static function buildAssistantToolCallMessage(array $toolCalls, ?string $content = null): array
    {
        $formattedCalls = [];
        foreach (array_values($toolCalls) as $idx => $tc) {
            if (!is_array($tc)) {
                continue;
            }
            $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
            $name = trim((string) ($fn['name'] ?? $tc['name'] ?? ''));
            $args = $fn['arguments'] ?? $tc['arguments'] ?? '{}';
            if (is_array($args)) {
                $args = json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            } else {
                $args = (string) $args;
                if (trim($args) === '') {
                    $args = '{}';
                }
            }
            $id = trim((string) ($tc['id'] ?? ''));
            if ($id === '') {
                $id = 'call_' . ($idx + 1);
            }

            $formattedCalls[] = [
                'id' => $id,
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'arguments' => $args,
                ],
            ];
        }

        return [
            'role' => 'assistant',
            'content' => ($content !== null && $content !== '') ? $content : null,
            'tool_calls' => $formattedCalls,
        ];
    }

    /**
     * Build an OpenAI-compatible role=tool message representing a tool execution result.
     *
     * @param array<string, mixed>|string $result
     * @return array<string, mixed>
     */
    public static function buildToolResultMessage(string $toolCallId, string $toolName, array|string $result): array
    {
        $content = is_array($result)
            ? (json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}')
            : $result;

        $msg = [
            'role' => 'tool',
            'tool_call_id' => $toolCallId,
            'content' => $content,
        ];

        $cleanName = trim($toolName);
        if ($cleanName !== '') {
            $msg['name'] = $cleanName;
        }

        return $msg;
    }

    /**
     * Append an assistant tool_calls turn and corresponding role=tool result messages to conversation history.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $toolCalls
     * @param array<string, array<string, mixed>|string> $toolResultsByCallId
     * @return array<int, array<string, mixed>>
     */
    public static function appendToolRoundMessages(
        array $messages,
        array $toolCalls,
        array $toolResultsByCallId,
        ?string $assistantContent = null
    ): array {
        $messages[] = self::buildAssistantToolCallMessage($toolCalls, $assistantContent);

        foreach ($toolCalls as $tc) {
            if (!is_array($tc)) {
                continue;
            }
            $callId = trim((string) ($tc['id'] ?? ''));
            $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
            $toolName = trim((string) ($fn['name'] ?? $tc['name'] ?? ''));
            $result = $toolResultsByCallId[$callId] ?? ['error' => 'No tool result provided for call ID ' . $callId];
            $messages[] = self::buildToolResultMessage($callId, $toolName, $result);
        }

        return $messages;
    }

    /**
     * Build a user message supporting plain text or OpenAI multimodal text + image_url content arrays.
     *
     * @param array<int, string|array<string, mixed>> $images
     * @return array<string, mixed>
     */
    public static function buildMultimodalUserMessage(string $text, array $images = []): array
    {
        if (empty($images)) {
            return [
                'role' => 'user',
                'content' => $text,
            ];
        }

        $parts = [];
        if (trim($text) !== '') {
            $parts[] = [
                'type' => 'text',
                'text' => $text,
            ];
        }

        foreach ($images as $img) {
            if (is_string($img)) {
                $url = trim($img);
                if ($url !== '') {
                    $parts[] = [
                        'type' => 'image_url',
                        'image_url' => ['url' => $url],
                    ];
                }
            } elseif (is_array($img)) {
                if (($img['type'] ?? '') === 'image_url' && is_array($img['image_url'] ?? null) && !empty($img['image_url']['url'])) {
                    $parts[] = $img;
                } else {
                    $url = trim((string) ($img['url'] ?? $img['data_url'] ?? $img['src'] ?? ''));
                    if ($url !== '') {
                        $imgObj = ['url' => $url];
                        if (!empty($img['detail']) && is_string($img['detail'])) {
                            $imgObj['detail'] = $img['detail'];
                        }
                        $parts[] = [
                            'type' => 'image_url',
                            'image_url' => $imgObj,
                        ];
                    }
                }
            }
        }

        if (empty($parts)) {
            return [
                'role' => 'user',
                'content' => $text,
            ];
        }

        return [
            'role' => 'user',
            'content' => $parts,
        ];
    }

    /**
     * Resolve base root URL (http://host:port) and OpenAI API base URL (http://host:port/v1).
     *
     * @return array{0: string, 1: string}
     */
    protected function resolveBaseUrls(?string $baseUrl, ?string $apiUrl): array
    {
        $cfgUrl = config('services.unsloth.url') ?: 'http://192.168.1.160:8888';
        $cfgApi = config('services.unsloth.api_url') ?: '';
        $cfgPort = config('services.unsloth.port') ?: 8888;

        $rawUrl = rtrim(trim((string) ($baseUrl ?? $cfgUrl)), '/');
        $rawApi = rtrim(trim((string) ($apiUrl ?? $cfgApi)), '/');
        $defaultPort = (int) $cfgPort;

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
            // e.g. UNSLOTH_STUDIO_URL=http://192.168.1.160 & UNSLOTH_STUDIO_API_URL=http://192.168.1.160:8888/v1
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
     * Build OpenAI-compatible /v1/chat/completions payload with dynamic per-model thinking mapping.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @param array<string, mixed>|null $modelEntry
     * @return array<string, mixed>
     */
    protected function buildChatPayload(
        array $messages,
        string $model,
        string $thinkingMode,
        array $options,
        bool $stream,
        ?array $modelEntry = null
    ): array {
        $payload = [
            'model' => $model,
            'messages' => $this->normalizePayloadMessages($messages),
            'stream' => $stream,
        ];

        $hasDetectedProfile = is_array($modelEntry) && !empty($modelEntry['capabilities_detected']);
        $modelSupportsReasoning = $hasDetectedProfile ? !empty($modelEntry['supports_reasoning']) : null;
        $modelThinkingModes = $hasDetectedProfile && is_array($modelEntry['thinking_modes'] ?? null)
            ? array_values($modelEntry['thinking_modes'])
            : [];
        $modelEffortOptions = $hasDetectedProfile && is_array($modelEntry['reasoning_effort_options'] ?? null)
            ? array_values($modelEntry['reasoning_effort_options'])
            : [];
        $reasoningStyle = $hasDetectedProfile && is_string($modelEntry['reasoning_style'] ?? null)
            ? strtolower(trim($modelEntry['reasoning_style']))
            : null;

        if ($hasDetectedProfile && $modelSupportsReasoning === false) {
            // Non-reasoning model: omit reasoning_effort / enable_thinking completely
        } elseif ($thinkingMode === 'off') {
            $payload['enable_thinking'] = false;
            $payload['chat_template_kwargs'] = ['enable_thinking' => false];
        } elseif ($thinkingMode === 'none') {
            $payload['reasoning_effort'] = 'none';
            if ($reasoningStyle !== null && str_contains($reasoningStyle, 'enable_thinking')) {
                $payload['enable_thinking'] = false;
                $payload['chat_template_kwargs'] = ['enable_thinking' => false];
            }
        } elseif ($thinkingMode === 'on') {
            $payload['enable_thinking'] = true;
            $payload['chat_template_kwargs'] = ['enable_thinking' => true];
        } else {
            // Effort tier: minimal | low | medium | high | xhigh | max
            $isBinaryOnlyModel = $hasDetectedProfile && (
                in_array($reasoningStyle, ['enable_thinking', 'boolean', 'toggle', 'tag', 'think_tag'], true)
                || $modelThinkingModes === ['off', 'on']
                || $modelThinkingModes === ['on']
            );

            if ($isBinaryOnlyModel) {
                // Binary thinking model (no effort levels): enable thinking cleanly without invalid effort string
                $payload['enable_thinking'] = true;
                $payload['chat_template_kwargs'] = ['enable_thinking' => true];
            } elseif ($hasDetectedProfile && !empty($modelEffortOptions)) {
                $effort = $this->reconcileThinkingModeForModel($thinkingMode, $modelEffortOptions);
                $payload['reasoning_effort'] = $effort;
                if ($reasoningStyle !== null && str_contains($reasoningStyle, 'enable_thinking')) {
                    $payload['enable_thinking'] = true;
                    $payload['chat_template_kwargs'] = ['enable_thinking' => true];
                }
            } else {
                // Unknown or minimal profile: preserve exact canonical effort level (with Qwen3.8/Qwen4 high->xhigh compatibility)
                $modelProbe = is_array($modelEntry) ? (string) ($modelEntry['id'] ?? $model) : $model;
                $payload['reasoning_effort'] = ($thinkingMode === 'high' && preg_match('/qwen(?:3\.8|4)/i', $modelProbe))
                    ? 'xhigh'
                    : $thinkingMode;
            }
        }

        $isThinkingOff = in_array($thinkingMode, self::THINKING_OFF_MODES, true)
            || ($hasDetectedProfile && $modelSupportsReasoning === false);

        if (isset($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        } else {
            $payload['temperature'] = $isThinkingOff ? 0.2 : 0.3;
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

        if (!empty($options['tools']) && is_array($options['tools'])) {
            $payload['tools'] = array_values($options['tools']);
            if (array_key_exists('tool_choice', $options) && $options['tool_choice'] !== null) {
                $payload['tool_choice'] = $options['tool_choice'];
            }
            if (array_key_exists('parallel_tool_calls', $options) && $options['parallel_tool_calls'] !== null) {
                $payload['parallel_tool_calls'] = (bool) $options['parallel_tool_calls'];
            }
        }

        return $payload;
    }

    /**
     * Normalize chat messages for multimodal user content, plain-text system messages,
     * assistant tool_calls (allowing content: null), and role=tool results.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    protected function normalizePayloadMessages(array $messages): array
    {
        $normalized = [];

        foreach ($messages as $msg) {
            if (!is_array($msg)) {
                continue;
            }

            $role = strtolower(trim((string) ($msg['role'] ?? 'user')));
            if ($role === '') {
                $role = 'user';
            }

            if ($role === 'system' || $role === 'developer') {
                $rawContent = $msg['content'] ?? '';
                if (is_array($rawContent)) {
                    $rawContent = $this->flattenContentPartsToText($rawContent);
                }
                $normalized[] = [
                    'role' => $role,
                    'content' => (string) $rawContent,
                ];
                continue;
            }

            if ($role === 'user') {
                $rawContent = $msg['content'] ?? '';
                if (is_array($rawContent)) {
                    $parts = [];
                    foreach ($rawContent as $part) {
                        if (is_string($part)) {
                            if ($part !== '') {
                                $parts[] = ['type' => 'text', 'text' => $part];
                            }
                            continue;
                        }
                        if (!is_array($part)) {
                            continue;
                        }
                        $partType = strtolower(trim((string) ($part['type'] ?? '')));
                        if ($partType === 'text') {
                            $parts[] = [
                                'type' => 'text',
                                'text' => (string) ($part['text'] ?? ''),
                            ];
                        } elseif ($partType === 'image_url') {
                            $imgVal = $part['image_url'] ?? null;
                            if (is_string($imgVal) && trim($imgVal) !== '') {
                                $parts[] = [
                                    'type' => 'image_url',
                                    'image_url' => ['url' => trim($imgVal)],
                                ];
                            } elseif (is_array($imgVal) && !empty($imgVal['url']) && is_string($imgVal['url'])) {
                                $imgObj = ['url' => trim($imgVal['url'])];
                                if (!empty($imgVal['detail']) && is_string($imgVal['detail'])) {
                                    $imgObj['detail'] = $imgVal['detail'];
                                }
                                $parts[] = [
                                    'type' => 'image_url',
                                    'image_url' => $imgObj,
                                ];
                            }
                        }
                    }
                    $normalized[] = [
                        'role' => 'user',
                        'content' => !empty($parts) ? $parts : '',
                    ];
                } else {
                    $normalized[] = [
                        'role' => 'user',
                        'content' => (string) $rawContent,
                    ];
                }
                continue;
            }

            if ($role === 'assistant') {
                $hasToolCalls = !empty($msg['tool_calls']) && is_array($msg['tool_calls']);
                $rawContent = $msg['content'] ?? ($hasToolCalls ? null : '');
                if (is_array($rawContent)) {
                    $rawContent = $this->flattenContentPartsToText($rawContent);
                }

                $entry = [
                    'role' => 'assistant',
                    'content' => ($rawContent === null) ? null : (string) $rawContent,
                ];

                if ($hasToolCalls) {
                    $outgoingCalls = [];
                    foreach (array_values($msg['tool_calls']) as $idx => $tc) {
                        if (!is_array($tc)) {
                            continue;
                        }
                        $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
                        $name = trim((string) ($fn['name'] ?? $tc['name'] ?? ''));
                        $args = $fn['arguments'] ?? $tc['arguments'] ?? '{}';
                        if (is_array($args)) {
                            $args = json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
                        } else {
                            $args = (string) $args;
                            if (trim($args) === '') {
                                $args = '{}';
                            }
                        }
                        $id = trim((string) ($tc['id'] ?? ''));
                        if ($id === '') {
                            $id = 'call_' . ($idx + 1);
                        }
                        $outgoingCalls[] = [
                            'id' => $id,
                            'type' => 'function',
                            'function' => [
                                'name' => $name,
                                'arguments' => $args,
                            ],
                        ];
                    }
                    if (!empty($outgoingCalls)) {
                        $entry['tool_calls'] = $outgoingCalls;
                        if ($entry['content'] === '') {
                            $entry['content'] = null;
                        }
                    }
                }

                $normalized[] = $entry;
                continue;
            }

            if ($role === 'tool') {
                $rawContent = $msg['content'] ?? '';
                if (is_array($rawContent)) {
                    $rawContent = json_encode($rawContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
                }
                $entry = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($msg['tool_call_id'] ?? ''),
                    'content' => (string) $rawContent,
                ];
                if (!empty($msg['name']) && is_string($msg['name'])) {
                    $entry['name'] = trim($msg['name']);
                }
                $normalized[] = $entry;
                continue;
            }

            $rawContent = $msg['content'] ?? '';
            if (is_array($rawContent)) {
                $rawContent = $this->flattenContentPartsToText($rawContent);
            }
            $normalized[] = [
                'role' => $role,
                'content' => (string) $rawContent,
            ];
        }

        return $normalized;
    }

    /**
     * Flatten multimodal/text content parts array into a single text string (dropping images).
     *
     * @param array<int, mixed> $parts
     */
    protected function flattenContentPartsToText(array $parts): string
    {
        $chunks = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                if (trim($part) !== '') {
                    $chunks[] = $part;
                }
            } elseif (is_array($part) && strtolower(trim((string) ($part['type'] ?? ''))) === 'text') {
                $text = (string) ($part['text'] ?? '');
                if (trim($text) !== '') {
                    $chunks[] = $text;
                }
            }
        }

        return implode("\n", $chunks);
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
            $resp['error']
                ? $this->sanitizeClientError((string) $resp['error'])
                : "AI Engine chat request failed (HTTP {$resp['status']})."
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
            throw new \RuntimeException('AI Engine streaming request failed: ' . $this->sanitizeClientError($e->getMessage()), 0, $e);
        }
    }

    protected function shouldRetryWithoutReasoningEffort(int $status, string $errorText): bool
    {
        if (!in_array($status, [400, 404, 422], true)) {
            return false;
        }

        return (bool) preg_match('/reasoning_effort|enable_thinking|chat_template_kwargs|xhigh|reasoning|unsupported|unknown\s+field|unrecognized/i', $errorText);
    }

    /**
     * Strip `reasoning_effort`, `enable_thinking`, `chat_template_kwargs` for older servers
     * and inject `/no_think` on the last user message (string or multimodal content array) when mode=off.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function stripReasoningEffortFallback(array $payload, string $thinkingMode): array
    {
        unset($payload['reasoning_effort'], $payload['enable_thinking'], $payload['chat_template_kwargs']);

        if (in_array($thinkingMode, self::THINKING_OFF_MODES, true) && !empty($payload['messages']) && is_array($payload['messages'])) {
            for ($i = count($payload['messages']) - 1; $i >= 0; $i--) {
                if (($payload['messages'][$i]['role'] ?? '') === 'user') {
                    $content = $payload['messages'][$i]['content'] ?? '';
                    if (is_string($content)) {
                        if (!str_contains($content, '/no_think')) {
                            $payload['messages'][$i]['content'] = rtrim($content) . "\n/no_think";
                        }
                    } elseif (is_array($content)) {
                        $alreadyHasNoThink = false;
                        $lastTextIdx = null;
                        foreach ($content as $partIdx => $part) {
                            if (is_array($part) && ($part['type'] ?? '') === 'text' && isset($part['text']) && is_string($part['text'])) {
                                $lastTextIdx = $partIdx;
                                if (str_contains($part['text'], '/no_think')) {
                                    $alreadyHasNoThink = true;
                                }
                            }
                        }
                        if (!$alreadyHasNoThink) {
                            if ($lastTextIdx !== null) {
                                $content[$lastTextIdx]['text'] = rtrim($content[$lastTextIdx]['text']) . "\n/no_think";
                            } else {
                                $content[] = ['type' => 'text', 'text' => '/no_think'];
                            }
                            $payload['messages'][$i]['content'] = $content;
                        }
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
     * Attach local complete GGUF `ref:...` identifiers from GET /api/models/local to catalog entries.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<int, mixed> $localItems
     * @return array<string, array<string, mixed>>
     */
    protected function attachUnslothLocalRefs(array $catalog, array $localItems): array
    {
        $completeRefs = [];
        foreach ($localItems as $item) {
            if (!is_array($item) || !empty($item['partial'])) {
                continue;
            }
            $refId = trim((string) ($item['id'] ?? ''));
            if ($refId === '' || !str_starts_with($refId, 'ref:')) {
                continue;
            }
            $completeRefs[] = [
                'ref' => $refId,
                'model_id' => trim((string) ($item['model_id'] ?? '')),
                'display_name' => trim((string) ($item['display_name'] ?? '')),
            ];
        }

        if (empty($completeRefs)) {
            return $catalog;
        }

        foreach ($catalog as $key => $entry) {
            if (!empty($entry['local_ref']) && str_starts_with((string) $entry['local_ref'], 'ref:')) {
                continue;
            }
            $entryId = (string) ($entry['id'] ?? '');
            $entryDisplay = (string) ($entry['display_name'] ?? '');
            $entrySlug = (string) ($entry['slug'] ?? '');

            foreach ($completeRefs as $candidate) {
                $matchesModelId = $candidate['model_id'] !== '' && strcasecmp($entryId, $candidate['model_id']) === 0;
                $matchesDisplay = $candidate['display_name'] !== ''
                    && ($entryDisplay !== '' && strcasecmp($entryDisplay, $candidate['display_name']) === 0
                        || ($entrySlug !== '' && strcasecmp($entrySlug, $candidate['display_name']) === 0));

                if ($matchesModelId || $matchesDisplay) {
                    $entry['local_ref'] = $candidate['ref'];
                    break;
                }
            }

            $catalog[$key] = $entry;
        }

        return $catalog;
    }

    /**
     * Enrich discovered catalog entries with live runtime info from Unsloth GET /api/inference/status.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, mixed> $status
     * @return array<string, array<string, mixed>>
     */
    protected function enrichCatalogWithUnslothStatus(array $catalog, array $status): array
    {
        $loadedNames = array_merge(
            is_array($status['loaded'] ?? null) ? $status['loaded'] : [],
            is_array($status['serving'] ?? null) ? $status['serving'] : []
        );
        $loadedLower = array_values(array_unique(array_filter(array_map(
            static fn ($v) => is_string($v) ? strtolower(trim($v)) : '',
            $loadedNames
        ))));

        $activeModel = trim((string) ($status['active_model'] ?? ''));
        $modelIdentifier = trim((string) ($status['model_identifier'] ?? ''));
        $activeIdsLower = array_values(array_unique(array_filter([
            strtolower($activeModel),
            strtolower($modelIdentifier),
        ])));

        $statusCtx = isset($status['context_length']) && (int) $status['context_length'] > 0
            ? (int) $status['context_length']
            : null;
        $statusMaxCtx = isset($status['max_context_length']) && (int) $status['max_context_length'] > 0
            ? (int) $status['max_context_length']
            : (isset($status['native_context_length']) && (int) $status['native_context_length'] > 0
                ? (int) $status['native_context_length']
                : null);

        foreach ($catalog as $key => $entry) {
            $idLower = strtolower((string) ($entry['id'] ?? ''));
            $slugLower = strtolower(trim((string) ($entry['slug'] ?? '')));
            $instLower = strtolower(trim((string) ($entry['instance_id'] ?? '')));
            $localRefLower = strtolower(trim((string) ($entry['local_ref'] ?? '')));
            $matchKeys = array_values(array_filter([$idLower, $localRefLower, $instLower, $slugLower]));

            $isActive = !empty($matchKeys) && !empty(array_intersect($matchKeys, $activeIdsLower));
            $isListedLoaded = !empty($matchKeys) && !empty(array_intersect($matchKeys, $loadedLower));
            $isLoaded = !empty($entry['is_loaded']) || $isActive || $isListedLoaded;

            if ($isLoaded) {
                $entry['is_loaded'] = true;
                $entry['state'] = 'loaded';
                $entry['tag'] = self::TAG_LOADED;
                $instanceId = $entry['instance_id'] ?: ($modelIdentifier !== '' ? $modelIdentifier : ($activeModel !== '' ? $activeModel : $entry['id']));
                $entry['instance_id'] = $instanceId;

                if (($isActive || count($loadedLower) <= 1) && $statusCtx !== null) {
                    $entry['loaded_context_length'] = $statusCtx;
                }

                if (empty($entry['loaded_instances'])) {
                    $entry['loaded_instances'] = [[
                        'id' => $instanceId,
                        'engine' => 'ai-engine',
                        'config' => !empty($entry['loaded_context_length'])
                            ? ['context_length' => (int) $entry['loaded_context_length']]
                            : [],
                    ]];
                }
            }

            if ($isActive || ($isListedLoaded && empty($activeIdsLower))) {
                $entry['capabilities_detected'] = true;
                $entry['capabilities_source'] = 'engine_status';

                if ($statusMaxCtx !== null && empty($entry['max_context_length'])) {
                    $entry['max_context_length'] = $statusMaxCtx;
                }

                $statusEffortRaw = null;
                $hasExplicitEmptyEffortLevels = false;
                foreach (['reasoning_effort_levels', 'reasoning_effort_options', 'supported_reasoning_efforts'] as $effortKey) {
                    if (array_key_exists($effortKey, $status) && is_array($status[$effortKey])) {
                        if (!empty($status[$effortKey])) {
                            $statusEffortRaw = array_values(array_map('strval', $status[$effortKey]));
                        } else {
                            $hasExplicitEmptyEffortLevels = true;
                        }
                        break;
                    }
                }

                $profileInput = [
                    'reasoning_style' => (!empty($status['reasoning_style']) && is_string($status['reasoning_style']))
                        ? trim($status['reasoning_style'])
                        : ($entry['reasoning_style'] ?? null),
                    'reasoning_always_on' => array_key_exists('reasoning_always_on', $status)
                        ? (bool) $status['reasoning_always_on']
                        : !empty($entry['reasoning_always_on']),
                    'reasoning_effort_levels' => $statusEffortRaw,
                    'reasoning_effort_options' => is_array($entry['reasoning_effort_options'] ?? null)
                        ? $entry['reasoning_effort_options']
                        : [],
                    'reasoning_effort_default' => (!empty($status['reasoning_effort_default']) && is_string($status['reasoning_effort_default']))
                        ? trim($status['reasoning_effort_default'])
                        : null,
                    'explicit_thinking_modes' => (!empty($status['thinking_modes']) && is_array($status['thinking_modes']))
                        ? array_values(array_map('strval', $status['thinking_modes']))
                        : [],
                    'has_explicit_empty_effort_levels' => $hasExplicitEmptyEffortLevels,
                    'chat_template' => (!empty($status['chat_template']) && is_string($status['chat_template']))
                        ? $status['chat_template']
                        : null,
                ];
                if (array_key_exists('supports_reasoning', $status)) {
                    $profileInput['supports_reasoning'] = (bool) $status['supports_reasoning'];
                }

                $thinkingProfile = $this->resolveModelThinkingProfile($profileInput);

                $entry['supports_reasoning'] = $thinkingProfile['supports_reasoning'];
                $entry['reasoning_style'] = $thinkingProfile['reasoning_style'];
                $entry['reasoning_always_on'] = $thinkingProfile['reasoning_always_on'];
                $entry['reasoning_effort_options'] = $thinkingProfile['reasoning_effort_options'];
                $entry['reasoning_options'] = !empty($thinkingProfile['reasoning_effort_options'])
                    ? $thinkingProfile['reasoning_effort_options']
                    : null;
                $entry['thinking_modes'] = $thinkingProfile['thinking_modes'];
                $entry['default_thinking_mode'] = $thinkingProfile['default_thinking_mode'];
                $entry['thinking_mode_options'] = $thinkingProfile['thinking_mode_options'];

                if (isset($status['parallel_slots']) && is_numeric($status['parallel_slots'])) {
                    $entry['parallel_slots'] = (int) $status['parallel_slots'];
                }

                if (array_key_exists('supports_tools', $status)) {
                    $entry['supports_tools'] = (bool) $status['supports_tools'];
                }
                if (array_key_exists('is_vision', $status)) {
                    $entry['supports_vision'] = (bool) $status['is_vision'];
                } elseif (array_key_exists('supports_vision', $status)) {
                    $entry['supports_vision'] = (bool) $status['supports_vision'];
                }
                if (!empty($status['gguf_variant']) && is_string($status['gguf_variant']) && empty($entry['quantization'])) {
                    $entry['quantization'] = trim($status['gguf_variant']);
                }
            }

            $catalog[$key] = $entry;
        }

        return $catalog;
    }

    /**
     * Fold bare-slug loaded runtime aliases (e.g. "Qwen3.8-27B-GGUF") emitted by Unsloth /v1/models
     * into their canonical publisher/repo entries (e.g. "lmstudio-community/Qwen3.8-27B-GGUF").
     *
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, array<string, mixed>>
     */
    protected function deduplicateUnslothCatalog(array $catalog): array
    {
        if (count($catalog) <= 1) {
            return $catalog;
        }

        $canonicalByRef = [];
        $canonicalBySlug = [];

        foreach ($catalog as $key => $entry) {
            $id = (string) ($entry['id'] ?? $key);
            if (!str_contains($id, '/')) {
                continue;
            }
            $ref = strtolower(trim((string) ($entry['local_ref'] ?? '')));
            if ($ref !== '' && str_starts_with($ref, 'ref:') && !isset($canonicalByRef[$ref])) {
                $canonicalByRef[$ref] = $key;
            }
            $slug = strtolower(trim((string) ($entry['slug'] ?? substr($id, strrpos($id, '/') + 1))));
            if ($slug !== '' && !isset($canonicalBySlug[$slug])) {
                $canonicalBySlug[$slug] = $key;
            }
        }

        foreach (array_keys($catalog) as $key) {
            if (!isset($catalog[$key])) {
                continue;
            }
            $entry = $catalog[$key];
            $id = (string) ($entry['id'] ?? $key);
            if (str_contains($id, '/')) {
                continue;
            }

            $ref = strtolower(trim((string) ($entry['local_ref'] ?? '')));
            $slug = strtolower(trim((string) ($entry['slug'] ?? $id)));

            $targetKey = null;
            if ($ref !== '' && isset($canonicalByRef[$ref])) {
                $targetKey = $canonicalByRef[$ref];
            } elseif ($slug !== '' && isset($canonicalBySlug[$slug])) {
                $targetKey = $canonicalBySlug[$slug];
            }

            if ($targetKey === null || $targetKey === $key || !isset($catalog[$targetKey])) {
                continue;
            }

            if (!empty($entry['is_loaded']) && empty($entry['loaded_instances'])) {
                $entry['loaded_instances'] = [[
                    'id' => $entry['instance_id'] ?: $id,
                    'engine' => 'ai-engine',
                    'config' => !empty($entry['loaded_context_length'])
                        ? ['context_length' => (int) $entry['loaded_context_length']]
                        : [],
                ]];
            }

            $canonical = $catalog[$targetKey];
            $merged = $this->mergeModelEntries($canonical, $entry);
            $merged['slug'] = $canonical['slug'] ?? $merged['slug'];
            $merged['publisher'] = $this->sanitizePublisher($canonical['publisher'] ?? $merged['publisher'] ?? null);
            $merged['is_default'] = !empty($canonical['is_default']) || !empty($entry['is_default']);

            if (!empty($canonical['instance_id']) || !empty($entry['instance_id'])) {
                $merged['instance_id'] = !empty($entry['is_loaded']) && !empty($entry['instance_id'])
                    ? $entry['instance_id']
                    : ($canonical['instance_id'] ?? $entry['instance_id']);
            }

            $catalog[$targetKey] = $merged;
            unset($catalog[$key]);
        }

        return $catalog;
    }

    /**
     * Normalize a single model payload from /v1/models, /api/inference/models, or /api/inference/status.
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
        $displayName = $this->sanitizeDisplayName($displayProbe, $slug);

        $rawType = strtolower(trim((string) ($raw['type'] ?? $raw['model_type'] ?? 'llm')));
        $type = in_array($rawType, ['vlm', 'llm'], true) ? $rawType : 'llm';

        $rawPublisher = isset($raw['publisher']) && is_string($raw['publisher']) && trim($raw['publisher']) !== ''
            ? trim($raw['publisher'])
            : (str_contains($id, '/') ? substr($id, 0, strpos($id, '/')) : null);
        $publisher = $this->sanitizePublisher($rawPublisher);

        $architecture = isset($raw['architecture']) && is_string($raw['architecture'])
            ? trim($raw['architecture'])
            : (isset($raw['arch']) && is_string($raw['arch']) ? trim($raw['arch']) : null);

        $quantization = null;
        if (is_array($raw['quantization'] ?? null)) {
            $quantization = isset($raw['quantization']['name']) ? (string) $raw['quantization']['name'] : null;
        } elseif (!empty($raw['quantization']) && is_string($raw['quantization'])) {
            $quantization = trim($raw['quantization']);
        } elseif (!empty($raw['quant']) && is_string($raw['quant'])) {
            $quantization = trim($raw['quant']);
        } elseif (!empty($raw['gguf_variant']) && is_string($raw['gguf_variant'])) {
            $quantization = trim($raw['gguf_variant']);
        }

        $paramsString = isset($raw['params_string']) && is_string($raw['params_string']) && trim($raw['params_string']) !== ''
            ? trim($raw['params_string'])
            : (isset($raw['params']) && is_string($raw['params']) && trim($raw['params']) !== ''
                ? trim($raw['params'])
                : $this->extractParamsString($id, $displayProbe));

        $maxContext = isset($raw['max_context_length'])
            ? (int) $raw['max_context_length']
            : (isset($raw['context_length'])
                ? (int) $raw['context_length']
                : (isset($raw['native_context_length']) ? (int) $raw['native_context_length'] : null));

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
                    'engine' => $this->sanitizeEngineName(is_string($inst['engine'] ?? null) ? $inst['engine'] : null),
                    'config' => $cfg,
                ];
            }
        }

        $stateRaw = strtolower(trim((string) ($raw['state'] ?? '')));
        $statusValue = '';
        if (is_array($raw['status'] ?? null)) {
            $statusValue = strtolower(trim((string) ($raw['status']['value'] ?? '')));
        } elseif (is_string($raw['status'] ?? null)) {
            $statusValue = strtolower(trim($raw['status']));
        }

        $isLoaded = !empty($loadedInstances)
            || $stateRaw === 'loaded'
            || $statusValue === 'loaded'
            || !empty($raw['is_loaded'])
            || !empty($raw['loaded']);

        if ($isLoaded && $loadedCtx === null && isset($raw['context_length']) && (int) $raw['context_length'] > 0) {
            $loadedCtx = (int) $raw['context_length'];
        }

        if ($isLoaded && empty($loadedInstances)) {
            $loadedInstances[] = [
                'id' => $id,
                'engine' => 'ai-engine',
                'config' => $loadedCtx !== null ? ['context_length' => $loadedCtx] : [],
            ];
        }

        $instanceId = $loadedInstances[0]['id'] ?? ($isLoaded ? $id : null);

        $capabilities = $raw['capabilities'] ?? null;
        $supportsVision = $type === 'vlm';
        $supportsTools = false;
        $supportsReasoning = null;
        $reasoningStyle = null;
        $reasoningAlwaysOn = false;
        $reasoningEffortDefault = null;
        $reasoningOptions = [];
        $explicitThinkingModes = [];
        $chatTemplate = null;
        $capabilitiesDetected = ($type === 'vlm');
        $capabilitiesSource = $capabilitiesDetected ? 'model_catalog' : null;
        $parallelSlots = isset($raw['parallel_slots']) && is_numeric($raw['parallel_slots'])
            ? (int) $raw['parallel_slots']
            : null;

        if (is_array($capabilities)) {
            if (array_key_exists('vision', $capabilities)) {
                $supportsVision = (bool) $capabilities['vision'];
                $capabilitiesDetected = true;
            } elseif (in_array('vision', $capabilities, true)) {
                $supportsVision = true;
                $capabilitiesDetected = true;
            }

            if (array_key_exists('trained_for_tool_use', $capabilities)) {
                $supportsTools = (bool) $capabilities['trained_for_tool_use'];
                $capabilitiesDetected = true;
            } elseif (array_key_exists('tool_use', $capabilities)) {
                $supportsTools = (bool) $capabilities['tool_use'];
                $capabilitiesDetected = true;
            } elseif (array_key_exists('tools', $capabilities)) {
                $supportsTools = (bool) $capabilities['tools'];
                $capabilitiesDetected = true;
            } elseif (in_array('tool_use', $capabilities, true) || in_array('trained_for_tool_use', $capabilities, true)) {
                $supportsTools = true;
                $capabilitiesDetected = true;
            }

            if (array_key_exists('reasoning', $capabilities)) {
                $capabilitiesDetected = true;
                $rCap = $capabilities['reasoning'];
                if (is_bool($rCap)) {
                    $supportsReasoning = $rCap;
                } elseif (is_array($rCap)) {
                    if (array_key_exists('always_on', $rCap)) {
                        $reasoningAlwaysOn = (bool) $rCap['always_on'];
                    }
                    if (!empty($rCap['style']) && is_string($rCap['style'])) {
                        $reasoningStyle = trim($rCap['style']);
                    }
                    if (!empty($rCap['default']) && is_string($rCap['default'])) {
                        $reasoningEffortDefault = trim($rCap['default']);
                    }
                    $allowed = $rCap['allowed_options'] ?? $rCap['options'] ?? $rCap['levels'] ?? [];
                    if (is_array($allowed) && !empty($allowed)) {
                        $reasoningOptions = array_values(array_map('strval', $allowed));
                        $nonOff = array_filter($reasoningOptions, fn ($opt) => !in_array(strtolower($opt), ['off', 'none', 'false'], true));
                        $supportsReasoning = !empty($nonOff);
                    } else {
                        $supportsReasoning = true;
                    }
                }
            }

            if ($capabilitiesDetected) {
                $capabilitiesSource = 'model_catalog';
            }
        }

        if (array_key_exists('supports_vision', $raw)) {
            $supportsVision = (bool) $raw['supports_vision'];
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        } elseif (array_key_exists('is_vision', $raw)) {
            $supportsVision = (bool) $raw['is_vision'];
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        }
        if (array_key_exists('supports_tools', $raw)) {
            $supportsTools = (bool) $raw['supports_tools'];
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        }
        if (array_key_exists('supports_reasoning', $raw)) {
            $supportsReasoning = (bool) $raw['supports_reasoning'];
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        }
        if (!empty($raw['reasoning_style']) && is_string($raw['reasoning_style'])) {
            $reasoningStyle = trim($raw['reasoning_style']);
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        }
        if (array_key_exists('reasoning_always_on', $raw)) {
            $reasoningAlwaysOn = (bool) $raw['reasoning_always_on'];
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        }
        if (!empty($raw['reasoning_effort_default']) && is_string($raw['reasoning_effort_default'])) {
            $reasoningEffortDefault = trim($raw['reasoning_effort_default']);
        }
        foreach (['reasoning_effort_levels', 'reasoning_effort_options', 'supported_reasoning_efforts'] as $effortKey) {
            if (!empty($raw[$effortKey]) && is_array($raw[$effortKey])) {
                $reasoningOptions = array_values(array_map('strval', $raw[$effortKey]));
                $capabilitiesDetected = true;
                $capabilitiesSource ??= 'model_catalog';
                break;
            }
        }
        if (!empty($raw['thinking_modes']) && is_array($raw['thinking_modes'])) {
            $explicitThinkingModes = array_values(array_map('strval', $raw['thinking_modes']));
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        }
        if (!empty($raw['chat_template']) && is_string($raw['chat_template'])) {
            $chatTemplate = $raw['chat_template'];
            $capabilitiesDetected = true;
            $capabilitiesSource ??= 'model_catalog';
        }

        $profileInput = [
            'reasoning_style' => $reasoningStyle,
            'reasoning_always_on' => $reasoningAlwaysOn,
            'reasoning_effort_options' => $reasoningOptions,
            'reasoning_effort_default' => $reasoningEffortDefault,
            'explicit_thinking_modes' => $explicitThinkingModes,
            'chat_template' => $chatTemplate,
        ];
        if (is_bool($supportsReasoning)) {
            $profileInput['supports_reasoning'] = $supportsReasoning;
        }

        $thinkingProfile = $this->resolveModelThinkingProfile($profileInput);

        $isDefault = strcasecmp($id, $this->defaultModel) === 0;
        $tag = $isLoaded ? self::TAG_LOADED : self::TAG_AVAILABLE;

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
            'capabilities_detected' => $capabilitiesDetected,
            'capabilities_source' => $capabilitiesSource,
            'supports_reasoning' => $thinkingProfile['supports_reasoning'],
            'reasoning_style' => $thinkingProfile['reasoning_style'],
            'reasoning_always_on' => $thinkingProfile['reasoning_always_on'],
            'reasoning_options' => !empty($thinkingProfile['reasoning_effort_options'])
                ? $thinkingProfile['reasoning_effort_options']
                : null,
            'reasoning_effort_options' => $thinkingProfile['reasoning_effort_options'],
            'thinking_modes' => $thinkingProfile['thinking_modes'],
            'default_thinking_mode' => $thinkingProfile['default_thinking_mode'],
            'thinking_mode_options' => $thinkingProfile['thinking_mode_options'],
            'supports_vision' => $supportsVision,
            'supports_tools' => $supportsTools,
            'parallel_slots' => $parallelSlots,
            'tag' => $tag,
        ];
    }

    /**
     * Extract parameter count token such as "35B-A3B" or "27B" from model ID or display name.
     */
    protected function extractParamsString(string $id, string $displayName = ''): ?string
    {
        $probe = trim($id . ' ' . $displayName);
        if ($probe === '') {
            return null;
        }

        if (preg_match('/(?:^|[-_\/\s])(\d+(?:\.\d+)?[BM](?:[-_]A\d+(?:\.\d+)?[BM])?)(?=$|[-_\/\s])/i', $probe, $m)) {
            return strtoupper(str_replace('_', '-', $m[1]));
        }

        return null;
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
        $instances = array_merge(
            is_array($base['loaded_instances'] ?? null) ? $base['loaded_instances'] : [],
            is_array($incoming['loaded_instances'] ?? null) ? $incoming['loaded_instances'] : []
        );
        if (count($instances) > 1) {
            $seenInst = [];
            $instances = array_values(array_filter($instances, static function ($inst) use (&$seenInst): bool {
                $instId = strtolower(trim((string) ($inst['id'] ?? '')));
                if ($instId === '' || isset($seenInst[$instId])) {
                    return false;
                }
                $seenInst[$instId] = true;
                return true;
            }));
        }
        $supportsReasoning = !empty($base['supports_reasoning']) || !empty($incoming['supports_reasoning']);
        $supportsVision = !empty($base['supports_vision']) || !empty($incoming['supports_vision']);
        $supportsTools = !empty($base['supports_tools']) || !empty($incoming['supports_tools']);
        $capabilitiesDetected = !empty($base['capabilities_detected']) || !empty($incoming['capabilities_detected']);
        $incomingDetected = !empty($incoming['capabilities_detected']);
        $preferredSource = $incomingDetected ? $incoming : (!empty($base['capabilities_detected']) ? $base : $incoming);

        $reasoningStyle = $preferredSource['reasoning_style'] ?? $incoming['reasoning_style'] ?? $base['reasoning_style'] ?? null;
        $reasoningAlwaysOn = (bool) ($preferredSource['reasoning_always_on'] ?? ($incoming['reasoning_always_on'] ?? $base['reasoning_always_on'] ?? false));
        $reasoningEffortOptions = !empty($preferredSource['reasoning_effort_options'])
            ? $preferredSource['reasoning_effort_options']
            : (!empty($incoming['reasoning_effort_options']) ? $incoming['reasoning_effort_options'] : ($base['reasoning_effort_options'] ?? []));

        $explicitThinkingModes = [];
        if ($incomingDetected && !empty($incoming['thinking_modes']) && is_array($incoming['thinking_modes'])) {
            $explicitThinkingModes = $incoming['thinking_modes'];
        } elseif (!empty($base['capabilities_detected']) && !empty($base['thinking_modes']) && is_array($base['thinking_modes'])) {
            $explicitThinkingModes = $base['thinking_modes'];
        }

        $thinkingProfile = $this->resolveModelThinkingProfile([
            'supports_reasoning' => $supportsReasoning,
            'reasoning_style' => is_string($reasoningStyle) ? $reasoningStyle : null,
            'reasoning_always_on' => $reasoningAlwaysOn,
            'reasoning_effort_options' => is_array($reasoningEffortOptions) ? $reasoningEffortOptions : [],
            'explicit_thinking_modes' => $explicitThinkingModes,
            'reasoning_effort_default' => is_string($preferredSource['default_thinking_mode'] ?? null)
                ? $preferredSource['default_thinking_mode']
                : null,
        ]);

        $capSource = $incoming['capabilities_source'] ?? $base['capabilities_source'] ?? null;
        if (is_string($capSource) && strcasecmp($capSource, 'unsloth_inference_status') === 0) {
            $capSource = 'engine_status';
        }
        $tag = $isLoaded ? self::TAG_LOADED : self::TAG_AVAILABLE;

        return array_merge($base, array_filter($incoming, fn ($v) => $v !== null && $v !== '' && $v !== []), [
            'id' => $base['id'],
            'key' => $base['key'],
            'publisher' => $this->sanitizePublisher($base['publisher'] ?? $incoming['publisher'] ?? null),
            'is_loaded' => $isLoaded,
            'state' => $isLoaded ? 'loaded' : 'not-loaded',
            'loaded_instances' => $instances,
            'instance_id' => $base['instance_id'] ?? $incoming['instance_id'] ?? null,
            'capabilities_detected' => $capabilitiesDetected,
            'capabilities_source' => $capSource,
            'supports_reasoning' => $thinkingProfile['supports_reasoning'],
            'reasoning_style' => $thinkingProfile['reasoning_style'],
            'reasoning_always_on' => $thinkingProfile['reasoning_always_on'],
            'supports_vision' => $supportsVision,
            'supports_tools' => $supportsTools,
            'reasoning_options' => !empty($thinkingProfile['reasoning_effort_options'])
                ? $thinkingProfile['reasoning_effort_options']
                : null,
            'reasoning_effort_options' => $thinkingProfile['reasoning_effort_options'],
            'parallel_slots' => $incoming['parallel_slots'] ?? $base['parallel_slots'] ?? null,
            'thinking_modes' => $thinkingProfile['thinking_modes'],
            'default_thinking_mode' => $thinkingProfile['default_thinking_mode'],
            'thinking_mode_options' => $thinkingProfile['thinking_mode_options'],
            'tag' => $tag,
        ]);
    }

    /**
     * Parse allowed `reasoning_effort` values dynamically from a GGUF Jinja chat_template string
     * (sorted in canonical ascending order).
     *
     * @return array<int, string>
     */
    protected function parseReasoningEffortOptionsFromChatTemplate(?string $chatTemplate): array
    {
        return $this->parseThinkingTemplateMetadata($chatTemplate)['reasoning_effort_options'];
    }

    /**
     * Parse thinking controls (`reasoning_effort`, `enable_thinking`, `<think>`, defaults)
     * from a model's Jinja chat_template string.
     *
     * @return array{
     *   reasoning_effort_options: array<int, string>,
     *   has_enable_thinking: bool,
     *   has_think_tags: bool,
     *   default_reasoning_effort: ?string
     * }
     */
    protected function parseThinkingTemplateMetadata(?string $chatTemplate): array
    {
        $tpl = trim((string) ($chatTemplate ?? ''));
        if ($tpl === '') {
            return [
                'reasoning_effort_options' => [],
                'has_enable_thinking' => false,
                'has_think_tags' => false,
                'default_reasoning_effort' => null,
            ];
        }

        $found = [];

        if (preg_match_all('/reasoning_effort\s+(?:not\s+)?in\s*[\[\(]([^\]\)]+)[\]\)]/i', $tpl, $listMatches)) {
            foreach ($listMatches[1] as $inner) {
                if (preg_match_all('/[\'"]([a-z0-9_-]+)[\'"]/i', $inner, $litMatches)) {
                    foreach ($litMatches[1] as $opt) {
                        $found[] = strtolower(trim($opt));
                    }
                }
            }
        }

        if (preg_match_all('/reasoning_effort\s+in\s*\{([^}]+)\}/i', $tpl, $dictMatches)) {
            foreach ($dictMatches[1] as $inner) {
                if (preg_match_all('/[\'"]([a-z0-9_-]+)[\'"]\s*:/i', $inner, $keyMatches)) {
                    foreach ($keyMatches[1] as $opt) {
                        $found[] = strtolower(trim($opt));
                    }
                }
            }
        }

        if (preg_match_all('/reasoning_effort\s*(?:==|!=)\s*[\'"]([a-z0-9_-]+)[\'"]/i', $tpl, $eqMatches)) {
            foreach ($eqMatches[1] as $opt) {
                $found[] = strtolower(trim($opt));
            }
        }

        if (preg_match_all('/[\'"]([a-z0-9_-]+)[\'"]\s*(?:==|!=)\s*reasoning_effort/i', $tpl, $revEqMatches)) {
            foreach ($revEqMatches[1] as $opt) {
                $found[] = strtolower(trim($opt));
            }
        }

        $defaultEffort = null;
        if (preg_match('/reasoning_effort\s*\|\s*default\(\s*[\'"]([a-z0-9_-]+)[\'"]\s*\)/i', $tpl, $defMatch)) {
            $candidate = strtolower(trim($defMatch[1]));
            $orderedDef = $this->normalizeAndOrderThinkingTokens([$candidate]);
            if (!empty($orderedDef)) {
                $defaultEffort = $orderedDef[0];
                $found[] = $defaultEffort;
            }
        }

        $ordered = $this->normalizeAndOrderThinkingTokens($found);
        $hasEnableThinking = (bool) preg_match('/\benable_thinking\b/i', $tpl);
        $hasThinkTags = (bool) preg_match('/<think>|<\/think>/i', $tpl);

        return [
            'reasoning_effort_options' => $ordered,
            'has_enable_thinking' => $hasEnableThinking,
            'has_think_tags' => $hasThinkTags,
            'default_reasoning_effort' => $defaultEffort,
        ];
    }

    /**
     * Check whether an Unsloth /api/inference/status payload corresponds to a given canonical model.
     *
     * @param array<string, mixed> $status
     * @param array<string, mixed>|null $matched
     */
    protected function statusMatchesModel(array $status, string $canonical, ?array $matched): bool
    {
        $slug = str_contains($canonical, '/') ? substr($canonical, strrpos($canonical, '/') + 1) : $canonical;
        $matchTargets = array_values(array_unique(array_filter(array_map(
            static fn ($v) => is_string($v) ? strtolower(trim($v)) : '',
            [
                $canonical,
                $slug,
                $matched['local_ref'] ?? '',
                $matched['instance_id'] ?? '',
            ]
        ))));

        if (empty($matchTargets)) {
            return false;
        }

        $statusIds = array_values(array_unique(array_filter(array_map(
            static fn ($v) => is_string($v) ? strtolower(trim($v)) : '',
            array_merge(
                [$status['active_model'] ?? '', $status['model_identifier'] ?? ''],
                is_array($status['loaded'] ?? null) ? $status['loaded'] : [],
                is_array($status['serving'] ?? null) ? $status['serving'] : []
            )
        ))));

        return !empty(array_intersect($matchTargets, $statusIds));
    }

    protected function capabilitiesCacheKey(string $canonical): string
    {
        return 'unsloth.capabilities.' . md5(strtolower(trim($canonical)));
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function cacheModelCapabilities(string $canonical, array $result): void
    {
        $key = $this->capabilitiesCacheKey($canonical);
        $this->capabilityCacheKeys[$key] = true;
        $this->safeCachePut($key, $result, 60);

        $index = $this->safeCacheGet('unsloth.capabilities_index');
        $keys = is_array($index) ? $index : [];
        if (!in_array($key, $keys, true)) {
            $keys[] = $key;
            $this->safeCachePut('unsloth.capabilities_index', $keys, 300);
        }
    }

    protected function clearCapabilityCaches(): void
    {
        if ($this->hasCustomClient) {
            $this->capabilityCacheKeys = [];
            return;
        }

        $keys = array_keys($this->capabilityCacheKeys);
        $index = $this->safeCacheGet('unsloth.capabilities_index');
        if (is_array($index)) {
            array_push($keys, ...$index);
        }

        $modelIds = [$this->defaultModel];
        if (is_array($this->inMemoryModels)) {
            foreach ($this->inMemoryModels as $entry) {
                if (!empty($entry['id'])) {
                    $modelIds[] = (string) $entry['id'];
                }
            }
        }
        foreach (User::ALL_AI_MODELS as $knownId) {
            $modelIds[] = $knownId;
        }

        foreach (array_unique($modelIds) as $id) {
            if (is_string($id) && trim($id) !== '') {
                $keys[] = $this->capabilitiesCacheKey($id);
            }
        }

        foreach (array_unique($keys) as $key) {
            $this->safeCacheForget($key);
        }

        $this->safeCacheForget('unsloth.capabilities_index');
        $this->capabilityCacheKeys = [];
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
            $localRef = strtolower((string) ($entry['local_ref'] ?? ''));

            if ($id === $needle
                || $slug === $needle
                || ($instId !== '' && $instId === $needle)
                || ($localRef !== '' && $localRef === $needle)
            ) {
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

        // Fuzzy slug match stripping optional -gguf / _gguf suffixes (e.g. qwen/qwen4-35b-a3b -> Qwen4-35B-A3B-GGUF)
        $stripGguf = static fn (string $s): string => (string) preg_replace('/[-_]gguf$/i', '', $s);
        $needleStripped = $stripGguf($needleSlug);
        if ($needleStripped !== '') {
            foreach ($catalog as $entry) {
                $slug = strtolower((string) ($entry['slug'] ?? ''));
                if ($slug !== '' && $stripGguf($slug) === $needleStripped) {
                    return $entry;
                }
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
        $this->lastUnslothStatus = null;
        if (!$this->hasCustomClient) {
            $this->safeCacheForget(self::CACHE_KEY_MODELS);
            $this->clearCapabilityCaches();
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
            $raw = trim((string) $response->getBody());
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
            $raw = trim((string) $response->getBody());
            $decoded = json_decode($raw, true);

            if ($status >= 200 && $status < 300) {
                if (is_array($decoded) && !empty($decoded['_deferred_error']) && is_array($decoded['_deferred_error'])) {
                    $deferred = $decoded['_deferred_error'];
                    $deferredStatus = (int) ($deferred['status_code'] ?? 500);
                    $deferredMsg = $this->extractDetailMessage($deferred['detail'] ?? null) ?: "HTTP {$deferredStatus}";

                    return [
                        'ok' => false,
                        'status' => $deferredStatus,
                        'data' => $decoded,
                        'error' => $deferredMsg,
                    ];
                }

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
        $decoded = json_decode(trim($rawBody), true);
        if (is_array($decoded)) {
            if (!empty($decoded['_deferred_error']) && is_array($decoded['_deferred_error'])) {
                $deferredMsg = $this->extractDetailMessage($decoded['_deferred_error']['detail'] ?? null);
                if ($deferredMsg !== null) {
                    return $deferredMsg;
                }
            }

            $detailMsg = $this->extractDetailMessage($decoded['detail'] ?? null);
            if ($detailMsg !== null) {
                return $detailMsg;
            }

            $msg = $decoded['error']['message'] ?? $decoded['error'] ?? $decoded['message'] ?? null;
            if (is_string($msg) && trim($msg) !== '') {
                return trim($msg);
            }
        }

        $plain = trim($rawBody);
        return $plain !== '' ? $plain : "HTTP {$status}";
    }

    /**
     * Extract FastAPI `detail` (string, nested object, or Pydantic validation list `{loc, msg}`).
     */
    protected function extractDetailMessage(mixed $detail): ?string
    {
        if (is_string($detail)) {
            $trimmed = trim($detail);
            return $trimmed !== '' ? $trimmed : null;
        }

        if (!is_array($detail)) {
            return null;
        }

        if (!array_is_list($detail)) {
            if (isset($detail['message']) && is_string($detail['message']) && trim($detail['message']) !== '') {
                return trim($detail['message']);
            }
            if (isset($detail['detail'])) {
                return $this->extractDetailMessage($detail['detail']);
            }
            if (isset($detail['msg']) && is_string($detail['msg']) && trim($detail['msg']) !== '') {
                return trim($detail['msg']);
            }

            return null;
        }

        $parts = [];
        foreach ($detail as $item) {
            if (is_string($item) && trim($item) !== '') {
                $parts[] = trim($item);
                continue;
            }
            if (!is_array($item)) {
                continue;
            }

            $locRaw = is_array($item['loc'] ?? null) ? $item['loc'] : [];
            $locFiltered = array_values(array_filter(
                array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $locRaw),
                static fn (string $v) => $v !== '' && $v !== 'body'
            ));
            $locStr = implode('.', $locFiltered);
            $msgStr = isset($item['msg']) && is_string($item['msg']) ? trim($item['msg']) : '';

            if ($locStr !== '' && $msgStr !== '') {
                $parts[] = "{$locStr}: {$msgStr}";
            } elseif ($msgStr !== '') {
                $parts[] = $msgStr;
            } elseif ($locStr !== '') {
                $parts[] = $locStr;
            }
        }

        return !empty($parts) ? implode('; ', $parts) : null;
    }
}
