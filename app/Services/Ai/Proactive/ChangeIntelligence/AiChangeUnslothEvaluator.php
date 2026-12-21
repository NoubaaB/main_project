<?php

namespace App\Services\Ai\Proactive\ChangeIntelligence;

use App\Services\Ai\UnslothClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use ReflectionProperty;
use Throwable;

/**
 * Bounded, circuit-broken Unsloth Studio JSON evaluator for ambiguous ERP change candidates.
 *
 * Security invariants:
 *  - NEVER invoked for mandatory_alert or ignore deterministic outcomes.
 *  - NEVER allowed to alter module, permission_codes, scope_context, target_route, or recipients.
 *  - NEVER allowed to suppress a mandatory_alert or authorize ERP writes.
 *  - Strictly fail-CLOSED on disabled AI, open circuit breaker, timeout, HTTP error, or malformed JSON.
 */
class AiChangeUnslothEvaluator
{
    public const CB_CACHE_FAILURES = 'ai_proactive:change_intel:cb:failures';
    public const CB_CACHE_OPENED_UNTIL = 'ai_proactive:change_intel:cb:opened_until';
    public const CB_CACHE_LAST_ERROR = 'ai_proactive:change_intel:cb:last_error';

    private const ALLOWED_SEVERITIES = ['info', 'warning', 'critical'];
    private const DEFAULT_MIN_CONFIDENCE = 0.55;

    public function __construct(
        private UnslothClient $unslothClient,
        private AiChangeSanitizer $sanitizer
    ) {}

    public function isAiEvaluationEnabled(): bool
    {
        if (app()->environment('production') && !(bool) config('ai_proactive.allow_in_production', false)) {
            return false;
        }

        return (bool) config('ai_proactive.enabled', false)
            && (bool) config('ai_proactive.change_intelligence.enabled', false)
            && (bool) config('ai_proactive.change_intelligence.ai_enabled', false);
    }

    public function isCircuitOpen(): bool
    {
        $openedUntil = Cache::get(self::CB_CACHE_OPENED_UNTIL);
        if (!is_numeric($openedUntil)) {
            return false;
        }

        if ((int) $openedUntil > time()) {
            return true;
        }

        // Cooldown expired: close circuit for half-open probe
        Cache::forget(self::CB_CACHE_OPENED_UNTIL);

        return false;
    }

    public function recordSuccess(): void
    {
        Cache::forget(self::CB_CACHE_FAILURES);
        Cache::forget(self::CB_CACHE_OPENED_UNTIL);
        Cache::forget(self::CB_CACHE_LAST_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function recordFailure(?string $error = null): array
    {
        $threshold = max(1, (int) config('ai_proactive.change_intelligence.circuit_breaker_failure_threshold', 3));
        $cooldown = max(10, (int) config('ai_proactive.change_intelligence.circuit_breaker_cooldown_seconds', 300));

        $failures = (int) Cache::get(self::CB_CACHE_FAILURES, 0) + 1;
        Cache::put(self::CB_CACHE_FAILURES, $failures, now()->addSeconds(max($cooldown * 2, 600)));

        $safeError = $this->sanitizeError($error ?? 'Unknown AI evaluation error');
        Cache::put(self::CB_CACHE_LAST_ERROR, $safeError, now()->addSeconds(max($cooldown * 2, 600)));

        if ($failures >= $threshold) {
            $openedUntil = time() + $cooldown;
            Cache::put(self::CB_CACHE_OPENED_UNTIL, $openedUntil, now()->addSeconds($cooldown + 5));
        }

        return $this->circuitState();
    }

    public function resetCircuit(): void
    {
        $this->recordSuccess();
    }

    /**
     * @return array{
     *   open: bool,
     *   failures: int,
     *   threshold: int,
     *   cooldown_seconds: int,
     *   opened_until: ?string,
     *   last_error: ?string
     * }
     */
    public function circuitState(): array
    {
        $open = $this->isCircuitOpen();
        $openedUntilTs = Cache::get(self::CB_CACHE_OPENED_UNTIL);

        return [
            'open' => $open,
            'failures' => (int) Cache::get(self::CB_CACHE_FAILURES, 0),
            'threshold' => max(1, (int) config('ai_proactive.change_intelligence.circuit_breaker_failure_threshold', 3)),
            'cooldown_seconds' => max(10, (int) config('ai_proactive.change_intelligence.circuit_breaker_cooldown_seconds', 300)),
            'opened_until' => ($open && is_numeric($openedUntilTs)) ? date(DATE_ATOM, (int) $openedUntilTs) : null,
            'last_error' => is_string(Cache::get(self::CB_CACHE_LAST_ERROR)) ? (string) Cache::get(self::CB_CACHE_LAST_ERROR) : null,
        ];
    }

    /**
     * Evaluate an ambiguous deterministic candidate via Unsloth Studio JSON mode.
     *
     * @param array<string, mixed> $deterministicResult
     * @param array<string, mixed> $sanitizedPayload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function evaluate(array $deterministicResult, array $sanitizedPayload, array $options = []): array
    {
        $decision = (string) ($deterministicResult['decision'] ?? AiChangeSignificanceEngine::DECISION_IGNORE);
        $isMandatory = !empty($deterministicResult['mandatory'])
            || $decision === AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT;

        // Immutable security/ownership fields from deterministic layer — AI can NEVER change these.
        $lockedModule = (string) ($deterministicResult['module'] ?? 'system');
        $lockedPermissions = array_values((array) ($deterministicResult['permission_codes'] ?? []));
        $lockedRequiredPerm = (string) ($deterministicResult['required_permission'] ?? implode('|', $lockedPermissions));
        $lockedScopeContext = is_array($deterministicResult['scope_context'] ?? null) ? $deterministicResult['scope_context'] : [];
        $lockedTargetRoute = (string) ($deterministicResult['target_route'] ?? '/main-dashboard');
        $lockedDedupKey = (string) ($deterministicResult['dedup_key'] ?? '');

        // Mandatory deterministic alerts are NEVER routed to AI and NEVER suppressed.
        if ($isMandatory) {
            return $this->buildEnvelope(
                finalDecision: 'alert',
                significant: true,
                aiInvoked: false,
                aiModel: null,
                aiVerdict: null,
                aiError: null,
                severity: (string) ($deterministicResult['severity'] ?? 'warning'),
                title: (string) ($deterministicResult['title'] ?? 'Operational alert'),
                summary: (string) ($deterministicResult['summary'] ?? ''),
                recommendedAction: $this->extractActionText($deterministicResult['recommended_action'] ?? null),
                reasonCode: (string) ($deterministicResult['rule_code'] ?? 'MANDATORY_ALERT'),
                deterministicResult: $deterministicResult,
                lockedModule: $lockedModule,
                lockedPermissions: $lockedPermissions,
                lockedRequiredPerm: $lockedRequiredPerm,
                lockedScopeContext: $lockedScopeContext,
                lockedTargetRoute: $lockedTargetRoute,
                lockedDedupKey: $lockedDedupKey,
                mandatory: true
            );
        }

        if ($decision !== AiChangeSignificanceEngine::DECISION_AI_EVALUATE) {
            return $this->buildEnvelope(
                finalDecision: 'ignored',
                significant: false,
                aiInvoked: false,
                aiModel: null,
                aiVerdict: null,
                aiError: null,
                severity: 'info',
                title: (string) ($deterministicResult['title'] ?? ''),
                summary: (string) ($deterministicResult['summary'] ?? ''),
                recommendedAction: '',
                reasonCode: (string) ($deterministicResult['rule_code'] ?? 'IGNORED'),
                deterministicResult: $deterministicResult,
                lockedModule: $lockedModule,
                lockedPermissions: $lockedPermissions,
                lockedRequiredPerm: $lockedRequiredPerm,
                lockedScopeContext: $lockedScopeContext,
                lockedTargetRoute: $lockedTargetRoute,
                lockedDedupKey: $lockedDedupKey,
                mandatory: false
            );
        }

        if ($this->isCircuitOpen()) {
            return $this->buildEnvelope(
                finalDecision: 'circuit_open',
                significant: false,
                aiInvoked: false,
                aiModel: null,
                aiVerdict: null,
                aiError: 'AI change evaluator circuit breaker is open; failing closed.',
                severity: 'info',
                title: (string) ($deterministicResult['title'] ?? ''),
                summary: (string) ($deterministicResult['summary'] ?? ''),
                recommendedAction: '',
                reasonCode: 'CIRCUIT_OPEN_FAIL_CLOSED',
                deterministicResult: $deterministicResult,
                lockedModule: $lockedModule,
                lockedPermissions: $lockedPermissions,
                lockedRequiredPerm: $lockedRequiredPerm,
                lockedScopeContext: $lockedScopeContext,
                lockedTargetRoute: $lockedTargetRoute,
                lockedDedupKey: $lockedDedupKey,
                mandatory: false
            );
        }

        if (!$this->isAiEvaluationEnabled()) {
            return $this->buildEnvelope(
                finalDecision: 'ignored',
                significant: false,
                aiInvoked: false,
                aiModel: null,
                aiVerdict: null,
                aiError: 'AI change evaluation is disabled by configuration.',
                severity: 'info',
                title: (string) ($deterministicResult['title'] ?? ''),
                summary: (string) ($deterministicResult['summary'] ?? ''),
                recommendedAction: '',
                reasonCode: 'AI_EVALUATION_DISABLED',
                deterministicResult: $deterministicResult,
                lockedModule: $lockedModule,
                lockedPermissions: $lockedPermissions,
                lockedRequiredPerm: $lockedRequiredPerm,
                lockedScopeContext: $lockedScopeContext,
                lockedTargetRoute: $lockedTargetRoute,
                lockedDedupKey: $lockedDedupKey,
                mandatory: false
            );
        }

        $timeoutSeconds = max(5, (int) ($options['timeout'] ?? config('ai_proactive.change_intelligence.evaluation_timeout_seconds', 20)));
        $minConfidence = (float) ($options['min_confidence'] ?? self::DEFAULT_MIN_CONFIDENCE);
        $requestedModel = isset($options['model']) && is_string($options['model']) ? trim($options['model']) : null;
        $client = $this->resolveBoundedClient($timeoutSeconds);
        $modelName = $requestedModel ?: $client->getDefaultModel();

        // Defense-in-depth scrub before building prompt
        $safePayload = $this->sanitizer->scrubRecursive($sanitizedPayload);
        $messages = $this->buildPromptMessages($deterministicResult, is_array($safePayload) ? $safePayload : []);

        try {
            $resp = $client->chatJson($messages, $modelName, [
                'thinking_mode' => 'off',
                'temperature' => 0.1,
                'max_tokens' => 450,
                'response_format' => ['type' => 'json_object'],
            ]);
        } catch (Throwable $e) {
            $safeErr = $this->sanitizeError($e->getMessage());
            $this->recordFailure($safeErr);

            return $this->buildEnvelope(
                finalDecision: 'error_fail_closed',
                significant: false,
                aiInvoked: true,
                aiModel: $modelName,
                aiVerdict: null,
                aiError: $safeErr,
                severity: 'info',
                title: (string) ($deterministicResult['title'] ?? ''),
                summary: (string) ($deterministicResult['summary'] ?? ''),
                recommendedAction: '',
                reasonCode: 'UNSLOTH_EXCEPTION_FAIL_CLOSED',
                deterministicResult: $deterministicResult,
                lockedModule: $lockedModule,
                lockedPermissions: $lockedPermissions,
                lockedRequiredPerm: $lockedRequiredPerm,
                lockedScopeContext: $lockedScopeContext,
                lockedTargetRoute: $lockedTargetRoute,
                lockedDedupKey: $lockedDedupKey,
                mandatory: false
            );
        }

        $actualModel = is_string($resp['model'] ?? null) && trim($resp['model']) !== ''
            ? trim((string) $resp['model'])
            : $modelName;

        if (empty($resp['ok']) || !is_array($resp['data'] ?? null)) {
            $safeErr = $this->sanitizeError((string) ($resp['error'] ?? 'AI Engine returned invalid or empty JSON.'));
            $this->recordFailure($safeErr);

            return $this->buildEnvelope(
                finalDecision: 'error_fail_closed',
                significant: false,
                aiInvoked: true,
                aiModel: $actualModel,
                aiVerdict: null,
                aiError: $safeErr,
                severity: 'info',
                title: (string) ($deterministicResult['title'] ?? ''),
                summary: (string) ($deterministicResult['summary'] ?? ''),
                recommendedAction: '',
                reasonCode: 'MALFORMED_JSON_FAIL_CLOSED',
                deterministicResult: $deterministicResult,
                lockedModule: $lockedModule,
                lockedPermissions: $lockedPermissions,
                lockedRequiredPerm: $lockedRequiredPerm,
                lockedScopeContext: $lockedScopeContext,
                lockedTargetRoute: $lockedTargetRoute,
                lockedDedupKey: $lockedDedupKey,
                mandatory: false
            );
        }

        $validated = $this->validateVerdict($resp['data']);
        if (!$validated['valid']) {
            $safeErr = $this->sanitizeError((string) ($validated['error'] ?? 'AI verdict failed strict schema validation.'));
            $this->recordFailure($safeErr);

            return $this->buildEnvelope(
                finalDecision: 'error_fail_closed',
                significant: false,
                aiInvoked: true,
                aiModel: $actualModel,
                aiVerdict: null,
                aiError: $safeErr,
                severity: 'info',
                title: (string) ($deterministicResult['title'] ?? ''),
                summary: (string) ($deterministicResult['summary'] ?? ''),
                recommendedAction: '',
                reasonCode: 'SCHEMA_INVALID_FAIL_CLOSED',
                deterministicResult: $deterministicResult,
                lockedModule: $lockedModule,
                lockedPermissions: $lockedPermissions,
                lockedRequiredPerm: $lockedRequiredPerm,
                lockedScopeContext: $lockedScopeContext,
                lockedTargetRoute: $lockedTargetRoute,
                lockedDedupKey: $lockedDedupKey,
                mandatory: false
            );
        }

        $this->recordSuccess();
        $verdict = $validated['verdict'];

        $isSignificant = (bool) $verdict['significant'] && ((float) $verdict['confidence'] >= $minConfidence);
        $finalDecision = $isSignificant ? 'alert' : 'ignored';

        return $this->buildEnvelope(
            finalDecision: $finalDecision,
            significant: $isSignificant,
            aiInvoked: true,
            aiModel: $actualModel,
            aiVerdict: $verdict,
            aiError: null,
            severity: $isSignificant ? $verdict['severity'] : 'info',
            title: $verdict['title'],
            summary: $verdict['summary'],
            recommendedAction: $verdict['recommended_action'],
            reasonCode: $isSignificant ? $verdict['reason_code'] : ($verdict['significant'] ? 'LOW_CONFIDENCE_IGNORED' : $verdict['reason_code']),
            deterministicResult: $deterministicResult,
            lockedModule: $lockedModule,
            lockedPermissions: $lockedPermissions,
            lockedRequiredPerm: $lockedRequiredPerm,
            lockedScopeContext: $lockedScopeContext,
            lockedTargetRoute: $lockedTargetRoute,
            lockedDedupKey: $lockedDedupKey,
            mandatory: false
        );
    }

    /**
     * Validate AI verdict strictly against the Stage 6 JSON schema.
     *
     * @param array<string, mixed> $raw
     * @return array{valid: bool, verdict: ?array<string, mixed>, error: ?string}
     */
    public function validateVerdict(array $raw): array
    {
        $required = [
            'significant',
            'severity',
            'confidence',
            'reason_code',
            'title',
            'summary',
            'recommended_action',
        ];

        foreach ($required as $key) {
            if (!array_key_exists($key, $raw)) {
                return ['valid' => false, 'verdict' => null, 'error' => "Missing required schema field '{$key}'."];
            }
        }

        if (!is_bool($raw['significant'])) {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'significant' must be a strict boolean."];
        }

        if (!is_string($raw['severity'])) {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'severity' must be a string."];
        }
        $severity = strtolower(trim($raw['severity']));
        if (!in_array($severity, self::ALLOWED_SEVERITIES, true)) {
            return ['valid' => false, 'verdict' => null, 'error' => "Invalid severity '{$severity}'."];
        }

        if (!is_int($raw['confidence']) && !is_float($raw['confidence'])) {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'confidence' must be a float between 0 and 1."];
        }
        $confidence = (float) $raw['confidence'];
        if (is_nan($confidence) || is_infinite($confidence) || $confidence < 0.0 || $confidence > 1.0) {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'confidence' must be between 0.0 and 1.0."];
        }

        if (!is_string($raw['reason_code']) || trim($raw['reason_code']) === '') {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'reason_code' must be a non-empty string."];
        }
        $reasonCode = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '_', trim($raw['reason_code'])) ?? 'AI_VERDICT');
        $reasonCode = Str::limit($reasonCode, 64, '');

        if (!is_string($raw['title']) || trim($raw['title']) === '') {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'title' must be a non-empty string."];
        }

        if (!is_string($raw['summary']) || trim($raw['summary']) === '') {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'summary' must be a non-empty string."];
        }

        if (!is_string($raw['recommended_action'])) {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'recommended_action' must be a string."];
        }
        if ($raw['significant'] === true && trim($raw['recommended_action']) === '') {
            return ['valid' => false, 'verdict' => null, 'error' => "Field 'recommended_action' must be non-empty when significant=true."];
        }

        $scrubbedTitle = (string) $this->sanitizer->scrubRecursive(trim($raw['title']));
        $scrubbedSummary = (string) $this->sanitizer->scrubRecursive(trim($raw['summary']));
        $scrubbedAction = (string) $this->sanitizer->scrubRecursive(trim($raw['recommended_action']));

        return [
            'valid' => true,
            'verdict' => [
                'significant' => (bool) $raw['significant'],
                'severity' => $severity,
                'confidence' => round($confidence, 4),
                'reason_code' => $reasonCode,
                'title' => Str::limit($scrubbedTitle, 160, '…'),
                'summary' => Str::limit($scrubbedSummary, 500, '…'),
                'recommended_action' => Str::limit($scrubbedAction, 300, '…'),
            ],
            'error' => null,
        ];
    }

    /**
     * @param array<string, mixed> $deterministicResult
     * @param array<string, mixed> $safePayload
     * @return array<int, array<string, string>>
     */
    private function buildPromptMessages(array $deterministicResult, array $safePayload): array
    {
        $systemPrompt = implode("\n", [
            'You are JUPITER ERP Change Intelligence Classifier (read-only).',
            'Your ONLY job is to classify whether a sanitized ERP database change merits alerting authorized operational users.',
            'Security rules:',
            '- You CANNOT select recipients, alter permissions, authorize data disclosure, or trigger database writes.',
            '- Output ONLY a single valid JSON object matching this exact schema (no markdown, no code fences, no extra text):',
            '  {"significant": boolean, "severity": "info"|"warning"|"critical", "confidence": number (0.0..1.0), "reason_code": string, "title": string, "summary": string, "recommended_action": string}',
            '- Set significant=false for routine operational entries/edits with normal values.',
            '- Set significant=true only when the change indicates an operational anomaly, meaningful price/weight/margin shift, unusual reversal, workflow risk, or policy exception.',
            '- Never include secrets, tokens, passwords, or PII in title/summary.',
        ]);

        $context = [
            'module' => $deterministicResult['module'] ?? 'unknown',
            'table_name' => $deterministicResult['table_name'] ?? 'unknown',
            'operation' => $deterministicResult['operation'] ?? 'updated',
            'record_count' => $deterministicResult['record_count'] ?? 1,
            'deterministic_rule' => $deterministicResult['rule_code'] ?? '',
            'metric_snapshot' => $deterministicResult['metric_snapshot'] ?? [],
            'sanitized_change' => $safePayload,
        ];

        $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = '{}';
        }
        if (strlen($encoded) > 6000) {
            $encoded = substr($encoded, 0, 6000) . '…';
        }

        return [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => "Classify this sanitized ERP change:\n" . $encoded],
        ];
    }

    private function resolveBoundedClient(int $timeoutSeconds): UnslothClient
    {
        if (get_class($this->unslothClient) !== UnslothClient::class) {
            return $this->unslothClient;
        }

        try {
            $prop = new ReflectionProperty(UnslothClient::class, 'hasCustomClient');
            $prop->setAccessible(true);
            if ($prop->getValue($this->unslothClient) === true) {
                return $this->unslothClient;
            }
        } catch (Throwable) {
            return $this->unslothClient;
        }

        if ($this->unslothClient->getTimeout() <= $timeoutSeconds) {
            return $this->unslothClient;
        }

        return new UnslothClient(
            baseUrl: $this->unslothClient->getRootUrl(),
            apiUrl: $this->unslothClient->getApiBaseUrl(),
            defaultModel: $this->unslothClient->getDefaultModel(),
            timeout: $timeoutSeconds
        );
    }

    /**
     * @param array<string, mixed>|null $verdict
     * @param array<string, mixed> $deterministicResult
     * @param array<int, string> $lockedPermissions
     * @param array<string, mixed> $lockedScopeContext
     * @return array<string, mixed>
     */
    private function buildEnvelope(
        string $finalDecision,
        bool $significant,
        bool $aiInvoked,
        ?string $aiModel,
        ?array $aiVerdict,
        ?string $aiError,
        string $severity,
        string $title,
        string $summary,
        string $recommendedAction,
        string $reasonCode,
        array $deterministicResult,
        string $lockedModule,
        array $lockedPermissions,
        string $lockedRequiredPerm,
        array $lockedScopeContext,
        string $lockedTargetRoute,
        string $lockedDedupKey,
        bool $mandatory
    ): array {
        return [
            'final_decision' => $finalDecision,
            'significant' => $significant,
            'mandatory' => $mandatory,
            'ai_invoked' => $aiInvoked,
            'ai_model' => $aiModel,
            'ai_verdict' => $aiVerdict,
            'ai_error' => $aiError,
            'severity' => in_array($severity, self::ALLOWED_SEVERITIES, true) ? $severity : 'info',
            'reason_code' => $reasonCode,
            'title' => $title,
            'summary' => $summary,
            'recommended_action' => [
                'kind' => 'change_review',
                'module' => $lockedModule,
                'route' => $lockedTargetRoute,
                'summary' => $recommendedAction,
                'executable' => false,
            ],
            // Strictly locked to deterministic evaluation — never AI-controlled
            'module' => $lockedModule,
            'table_name' => (string) ($deterministicResult['table_name'] ?? ''),
            'operation' => (string) ($deterministicResult['operation'] ?? 'updated'),
            'record_count' => (int) ($deterministicResult['record_count'] ?? 1),
            'permission_codes' => $lockedPermissions,
            'required_permission' => $lockedRequiredPerm,
            'scope_context' => $lockedScopeContext,
            'target_route' => $lockedTargetRoute,
            'dedup_key' => $lockedDedupKey,
            'entity_type' => $deterministicResult['entity_type'] ?? null,
            'entity_id' => $deterministicResult['entity_id'] ?? null,
            'metric_snapshot' => $deterministicResult['metric_snapshot'] ?? [],
            'rule_version' => (string) ($deterministicResult['rule_version'] ?? AiChangeSignificanceEngine::RULE_VERSION),
            'deterministic_decision' => (string) ($deterministicResult['decision'] ?? AiChangeSignificanceEngine::DECISION_IGNORE),
        ];
    }

    private function extractActionText(mixed $action): string
    {
        if (is_string($action)) {
            return $action;
        }
        if (is_array($action)) {
            return (string) ($action['summary'] ?? $action['label'] ?? '');
        }

        return '';
    }

    private function sanitizeError(string $message): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
        $clean = (string) $this->sanitizer->scrubRecursive($clean);
        $clean = $this->unslothClient->sanitizeClientError($clean);

        return Str::limit($clean, 480, '…');
    }
}
