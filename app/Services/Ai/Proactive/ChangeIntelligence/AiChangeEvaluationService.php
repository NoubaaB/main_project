<?php

namespace App\Services\Ai\Proactive\ChangeIntelligence;

use App\Jobs\DeliverAiAlertReverbJob;
use App\Jobs\DeliverAiAlertWebPushJob;
use App\Models\AiChangeEvaluation;
use App\Models\AiProactiveAlert;
use App\Support\TransactionAfterCommit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Core Change Intelligence batch evaluator & alert orchestrator (Stage 6).
 *
 * Execution order:
 *  1. Verify runtime kill switches & non-production gate (fail closed).
 *  2. Re-sanitize all events strictly through AiChangeSanitizer allowlists.
 *  3. Run deterministic AiChangeSignificanceEngine FIRST.
 *  4. Enforce cooldown deduplication (distinct critical events never suppressed).
 *  5. Invoke bounded, circuit-broken AiChangeUnslothEvaluator ONLY for `ai_evaluate`
 *     when `ai_enabled=true` (fail closed on disabled/circuit-open/timeout/error).
 *  6. If significant, persist AiProactiveAlert FIRST, link AiChangeEvaluation,
 *     and dispatch DeliverAiAlertReverbJob + DeliverAiAlertWebPushJob after commit.
 */
class AiChangeEvaluationService
{
    public const CACHE_LAST_EVALUATION_AT = 'ai_change_last_evaluation_at';
    public const CACHE_LAST_ALERT_AT = 'ai_change_last_alert_at';
    public const CACHE_LAST_DECISION = 'ai_change_last_decision';

    public function __construct(
        private AiChangeModuleRegistry $registry,
        private AiChangeSanitizer $sanitizer,
        private AiChangeSignificanceEngine $significanceEngine,
        private AiChangeUnslothEvaluator $unslothEvaluator
    ) {}

    public function isRuntimeAllowed(): bool
    {
        if (app()->environment('production') && !(bool) config('ai_proactive.allow_in_production', false)) {
            return false;
        }

        return (bool) config('ai_proactive.enabled', false)
            && (bool) config('ai_proactive.change_intelligence.enabled', false);
    }

    /**
     * Evaluate a batch of raw or pre-sanitized change events, persist audit & alert,
     * and dispatch independent Reverb / Web Push delivery jobs after commit.
     *
     * @param array<int, array<string, mixed>> $events
     * @param array<string, mixed> $batchContext
     */
    public function processBatch(
        string $batchKey,
        array $events,
        ?string $correlationId = null,
        array $batchContext = []
    ): ?AiChangeEvaluation {
        if (!$this->isRuntimeAllowed()) {
            return null;
        }

        if (empty($events)) {
            return null;
        }

        $startedAt = microtime(true);
        $evaluationUuid = (string) Str::uuid();
        $now = now();

        $sanitizedEvents = $this->sanitizer->sanitizeBatch($events);
        if (empty($sanitizedEvents)) {
            return null;
        }

        $firstEvent = $sanitizedEvents[0];
        $firstMeta = is_array($firstEvent['meta'] ?? null) ? $firstEvent['meta'] : [];

        $actorUserId = $batchContext['actor_user_id'] ?? $firstMeta['actor_user_id'] ?? null;
        $actorUserId = is_numeric($actorUserId) ? (int) $actorUserId : null;

        $resolvedCorrelationId = $correlationId
            ?? (is_string($batchContext['correlation_id'] ?? null) ? $batchContext['correlation_id'] : null)
            ?? (is_string($firstMeta['correlation_id'] ?? null) ? $firstMeta['correlation_id'] : null);

        $totalCount = is_numeric($batchContext['total_count'] ?? null)
            ? max(count($sanitizedEvents), (int) $batchContext['total_count'])
            : count($sanitizedEvents);

        $isBulk = !empty($batchContext['is_bulk'])
            || !empty($firstMeta['is_bulk'])
            || $totalCount >= max(2, (int) config('ai_proactive.change_intelligence.bulk_mute_threshold', 15));

        $engineContext = [
            'batch_key' => $batchKey,
            'correlation_id' => $resolvedCorrelationId,
            'is_bulk' => $isBulk,
            'record_count' => $totalCount,
            'bulk_mute_threshold' => max(2, (int) config('ai_proactive.change_intelligence.bulk_mute_threshold', 15)),
        ];

        // Step 1: Deterministic Significance Engine ALWAYS runs first.
        $det = $this->significanceEngine->evaluateBatch($sanitizedEvents, $engineContext);
        $detDecision = (string) ($det['decision'] ?? AiChangeSignificanceEngine::DECISION_IGNORE);
        $isMandatory = !empty($det['mandatory'])
            || $detDecision === AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT;

        $module = (string) ($det['module'] ?? 'system');
        $tableName = (string) ($det['table_name'] ?? ($firstEvent['table'] ?? 'unknown'));
        $operation = (string) ($det['operation'] ?? ($firstEvent['operation'] ?? 'updated'));
        $recordCount = max(1, (int) ($det['record_count'] ?? $totalCount));
        $dedupKey = (string) ($det['dedup_key'] ?? '');

        $auditPayload = $this->buildAuditPayload($sanitizedEvents, $det, $resolvedCorrelationId, $isBulk);

        // Step 2: Fast exit for deterministic ignore (zero AI call, no alert)
        if ($detDecision === AiChangeSignificanceEngine::DECISION_IGNORE) {
            return $this->persistEvaluationOnly(
                evaluationUuid: $evaluationUuid,
                batchKey: $batchKey,
                correlationId: $resolvedCorrelationId,
                actorUserId: $actorUserId,
                module: $module,
                tableName: $tableName,
                operation: $operation,
                recordCount: $recordCount,
                deterministicDecision: $detDecision,
                aiInvoked: false,
                aiModel: null,
                aiVerdict: null,
                aiError: null,
                finalDecision: AiChangeEvaluation::FINAL_IGNORED,
                severity: (string) ($det['severity'] ?? 'info'),
                startedAt: $startedAt,
                sanitizedPayload: $auditPayload,
                evaluatedAt: $now
            );
        }

        // Step 3: Cooldown deduplication (distinct critical records/ops have distinct dedup_keys)
        $cooldownSeconds = max(0, (int) config('ai_proactive.change_intelligence.cooldown_seconds', 180));
        if ($dedupKey !== '' && $cooldownSeconds > 0 && Cache::has(self::cooldownCacheKey($dedupKey))) {
            return $this->persistEvaluationOnly(
                evaluationUuid: $evaluationUuid,
                batchKey: $batchKey,
                correlationId: $resolvedCorrelationId,
                actorUserId: $actorUserId,
                module: $module,
                tableName: $tableName,
                operation: $operation,
                recordCount: $recordCount,
                deterministicDecision: $detDecision,
                aiInvoked: false,
                aiModel: null,
                aiVerdict: null,
                aiError: null,
                finalDecision: AiChangeEvaluation::FINAL_DEDUPED,
                severity: (string) ($det['severity'] ?? 'info'),
                startedAt: $startedAt,
                sanitizedPayload: $auditPayload,
                evaluatedAt: $now
            );
        }

        // Step 4: Bounded AI evaluation (only invoked when detDecision === ai_evaluate && ai_enabled)
        $envelope = $this->unslothEvaluator->evaluate($det, $auditPayload);
        $finalDecision = (string) ($envelope['final_decision'] ?? AiChangeEvaluation::FINAL_IGNORED);
        $significant = !empty($envelope['significant']) && $finalDecision === AiChangeEvaluation::FINAL_ALERT;

        // Fail closed if mandatory/permission metadata is somehow empty
        $requiredPermission = trim((string) ($envelope['required_permission'] ?? $det['required_permission'] ?? ''));
        if ($significant && $requiredPermission === '') {
            $significant = false;
            $finalDecision = AiChangeEvaluation::FINAL_ERROR_FAIL_CLOSED;
            $envelope['ai_error'] = 'Fail-closed: missing required_permission on alert candidate.';
        }

        if (!$significant) {
            return $this->persistEvaluationOnly(
                evaluationUuid: $evaluationUuid,
                batchKey: $batchKey,
                correlationId: $resolvedCorrelationId,
                actorUserId: $actorUserId,
                module: $module,
                tableName: $tableName,
                operation: $operation,
                recordCount: $recordCount,
                deterministicDecision: $detDecision,
                aiInvoked: !empty($envelope['ai_invoked']),
                aiModel: is_string($envelope['ai_model'] ?? null) ? $envelope['ai_model'] : null,
                aiVerdict: is_array($envelope['ai_verdict'] ?? null) ? $envelope['ai_verdict'] : null,
                aiError: is_string($envelope['ai_error'] ?? null) ? $envelope['ai_error'] : null,
                finalDecision: $finalDecision,
                severity: (string) ($envelope['severity'] ?? 'info'),
                startedAt: $startedAt,
                sanitizedPayload: $auditPayload,
                evaluatedAt: $now
            );
        }

        // Step 5: Persist AiProactiveAlert FIRST, link AiChangeEvaluation, then dispatch delivery jobs after commit.
        $alertMetrics = $this->buildAlertMetrics(
            det: $det,
            envelope: $envelope,
            sanitizedEvents: $sanitizedEvents,
            actorUserId: $actorUserId,
            evaluationUuid: $evaluationUuid,
            correlationId: $resolvedCorrelationId,
            batchKey: $batchKey,
            isBulk: $isBulk,
            isMandatory: $isMandatory
        );

        $fingerprint = hash('sha256', $dedupKey !== '' ? $dedupKey : $evaluationUuid);
        $severity = (string) ($envelope['severity'] ?? $det['severity'] ?? 'warning');
        $targetRoute = (string) ($envelope['target_route'] ?? $det['target_route'] ?? '/main-dashboard');
        $reasonCode = (string) ($envelope['reason_code'] ?? $det['rule_code'] ?? 'CHANGE_INTELLIGENCE');
        $entityType = $envelope['entity_type'] ?? $det['entity_type'] ?? null;
        $entityId = $envelope['entity_id'] ?? $det['entity_id'] ?? null;
        $cooldownUntil = $cooldownSeconds > 0 ? $now->copy()->addSeconds($cooldownSeconds) : null;

        /** @var array{alert: AiProactiveAlert, evaluation: AiChangeEvaluation} $persisted */
        $persisted = DB::transaction(function () use (
            $evaluationUuid,
            $batchKey,
            $resolvedCorrelationId,
            $actorUserId,
            $module,
            $tableName,
            $operation,
            $recordCount,
            $detDecision,
            $envelope,
            $det,
            $severity,
            $requiredPermission,
            $fingerprint,
            $targetRoute,
            $reasonCode,
            $entityType,
            $entityId,
            $alertMetrics,
            $auditPayload,
            $cooldownUntil,
            $startedAt,
            $now
        ): array {
            $alert = AiProactiveAlert::create([
                'alert_uuid' => (string) Str::uuid(),
                'run_id' => null,
                'monitor_key' => Str::limit('change_intelligence:' . $module, 64, ''),
                'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
                'severity' => Str::limit($severity, 24, ''),
                'required_permission' => Str::limit($requiredPermission, 128, ''),
                'module_key' => Str::limit($module, 64, ''),
                'fingerprint' => $fingerprint,
                'title' => Str::limit((string) ($envelope['title'] ?? $det['title'] ?? 'Operational Change Alert'), 255, '…'),
                'summary' => (string) ($envelope['summary'] ?? $det['summary'] ?? ''),
                'title_i18n_key' => null,
                'summary_i18n_key' => null,
                'i18n_params' => [
                    'module' => $module,
                    'table_name' => $tableName,
                    'operation' => $operation,
                    'record_count' => $recordCount,
                    'rule_code' => $reasonCode,
                ],
                'entity_type' => $entityType !== null ? Str::limit((string) $entityType, 64, '') : null,
                'entity_id' => is_numeric($entityId) ? (int) $entityId : null,
                'route_path' => Str::limit($targetRoute, 255, ''),
                'metrics' => $alertMetrics,
                'recommended_action' => is_array($envelope['recommended_action'] ?? null)
                    ? $envelope['recommended_action']
                    : (is_array($det['recommended_action'] ?? null) ? $det['recommended_action'] : null),
                'status' => AiProactiveAlert::STATUS_ACTIVE,
                'occurrence_count' => 1,
                'first_detected_at' => $now,
                'last_detected_at' => $now,
                'cooldown_until' => $cooldownUntil,
            ]);

            $evaluation = AiChangeEvaluation::create([
                'evaluation_uuid' => $evaluationUuid,
                'batch_key' => Str::limit($batchKey, 128, ''),
                'correlation_id' => $resolvedCorrelationId !== null ? Str::limit($resolvedCorrelationId, 64, '') : null,
                'actor_user_id' => $actorUserId,
                'module' => Str::limit($module, 64, ''),
                'table_name' => Str::limit($tableName, 80, ''),
                'operation' => Str::limit($operation, 32, ''),
                'record_count' => $recordCount,
                'deterministic_decision' => Str::limit($detDecision, 32, ''),
                'ai_invoked' => !empty($envelope['ai_invoked']),
                'ai_model' => is_string($envelope['ai_model'] ?? null) ? Str::limit($envelope['ai_model'], 120, '') : null,
                'ai_verdict' => is_array($envelope['ai_verdict'] ?? null) ? $envelope['ai_verdict'] : null,
                'ai_error' => is_string($envelope['ai_error'] ?? null) ? Str::limit($envelope['ai_error'], 500, '…') : null,
                'final_decision' => AiChangeEvaluation::FINAL_ALERT,
                'severity' => Str::limit($severity, 16, ''),
                'latency_ms' => $this->elapsedMs($startedAt),
                'sanitized_payload' => $auditPayload,
                'ai_proactive_alert_id' => $alert->id,
                'evaluated_at' => $now,
            ]);

            return ['alert' => $alert, 'evaluation' => $evaluation];
        });

        $alert = $persisted['alert'];
        $evaluation = $persisted['evaluation'];

        if ($dedupKey !== '' && $cooldownSeconds > 0) {
            Cache::put(self::cooldownCacheKey($dedupKey), $alert->id, now()->addSeconds($cooldownSeconds));
        }

        $this->recordObservabilityCache($now, AiChangeEvaluation::FINAL_ALERT, createdAlert: true);

        // Step 6: Dispatch TWO independent delivery jobs AFTER commit.
        $alertId = (int) $alert->id;
        TransactionAfterCommit::run($alert->getConnectionName(), static function () use ($alertId): void {
            try {
                DeliverAiAlertReverbJob::dispatch($alertId);
                if ((bool) config('ai_proactive.web_push.enabled', false)) {
                    DeliverAiAlertWebPushJob::dispatch($alertId);
                }
            } catch (Throwable $e) {
                Log::warning("[AiChangeEvaluationService] Delivery job dispatch failed for alert #{$alertId}: " . $e->getMessage());
            }
        });

        return $evaluation;
    }

    /**
     * @param array<string, mixed> $sanitizedPayload
     */
    private function persistEvaluationOnly(
        string $evaluationUuid,
        string $batchKey,
        ?string $correlationId,
        ?int $actorUserId,
        string $module,
        string $tableName,
        string $operation,
        int $recordCount,
        string $deterministicDecision,
        bool $aiInvoked,
        ?string $aiModel,
        ?array $aiVerdict,
        ?string $aiError,
        string $finalDecision,
        string $severity,
        float $startedAt,
        array $sanitizedPayload,
        \Illuminate\Support\Carbon $evaluatedAt
    ): AiChangeEvaluation {
        $evaluation = AiChangeEvaluation::create([
            'evaluation_uuid' => $evaluationUuid,
            'batch_key' => Str::limit($batchKey, 128, ''),
            'correlation_id' => $correlationId !== null ? Str::limit($correlationId, 64, '') : null,
            'actor_user_id' => $actorUserId,
            'module' => Str::limit($module, 64, ''),
            'table_name' => Str::limit($tableName, 80, ''),
            'operation' => Str::limit($operation, 32, ''),
            'record_count' => $recordCount,
            'deterministic_decision' => Str::limit($deterministicDecision, 32, ''),
            'ai_invoked' => $aiInvoked,
            'ai_model' => $aiModel !== null ? Str::limit($aiModel, 120, '') : null,
            'ai_verdict' => $aiVerdict,
            'ai_error' => $aiError !== null ? Str::limit($aiError, 500, '…') : null,
            'final_decision' => Str::limit($finalDecision, 32, ''),
            'severity' => Str::limit($severity, 16, ''),
            'latency_ms' => $this->elapsedMs($startedAt),
            'sanitized_payload' => $sanitizedPayload,
            'ai_proactive_alert_id' => null,
            'evaluated_at' => $evaluatedAt,
        ]);

        $this->recordObservabilityCache($evaluatedAt, $finalDecision, createdAlert: false);

        return $evaluation;
    }

    /**
     * @param array<int, array<string, mixed>> $sanitizedEvents
     * @param array<string, mixed> $det
     * @return array<string, mixed>
     */
    private function buildAuditPayload(
        array $sanitizedEvents,
        array $det,
        ?string $correlationId,
        bool $isBulk
    ): array {
        $summaries = [];
        foreach (array_slice($sanitizedEvents, 0, 25) as $ev) {
            $summaries[] = $ev['sanitized_summary'] ?? [
                'table' => $ev['table'] ?? null,
                'record_id' => $ev['record_id'] ?? null,
                'operation' => $ev['operation'] ?? null,
                'changed_fields' => $ev['changed_fields'] ?? [],
                'deltas' => $ev['deltas'] ?? [],
                'pre_delete_snapshot' => $ev['pre_delete_snapshot'] ?? [],
                'scope_context' => $ev['scope_context'] ?? [],
            ];
        }

        return [
            'rule_version' => $det['rule_version'] ?? AiChangeSignificanceEngine::RULE_VERSION,
            'rule_code' => $det['rule_code'] ?? '',
            'reason' => $det['reason'] ?? '',
            'dedup_key' => $det['dedup_key'] ?? '',
            'correlation_id' => $correlationId,
            'is_bulk' => $isBulk,
            'permission_codes' => $det['permission_codes'] ?? [],
            'scope_context' => $det['scope_context'] ?? [],
            'target_route' => $det['target_route'] ?? '/main-dashboard',
            'metric_snapshot' => $det['metric_snapshot'] ?? [],
            'events_sampled' => count($summaries),
            'events_total' => (int) ($det['record_count'] ?? count($sanitizedEvents)),
            'events' => $summaries,
        ];
    }

    /**
     * @param array<string, mixed> $det
     * @param array<string, mixed> $envelope
     * @param array<int, array<string, mixed>> $sanitizedEvents
     * @return array<string, mixed>
     */
    private function buildAlertMetrics(
        array $det,
        array $envelope,
        array $sanitizedEvents,
        ?int $actorUserId,
        string $evaluationUuid,
        ?string $correlationId,
        string $batchKey,
        bool $isBulk,
        bool $isMandatory
    ): array {
        $anchor = $sanitizedEvents[0] ?? [];
        $detTable = (string) ($det['table_name'] ?? '');
        $detId = $det['entity_id'] ?? null;
        foreach ($sanitizedEvents as $ev) {
            if (($ev['table'] ?? '') === $detTable && ($detId === null || ($ev['record_id'] ?? null) === $detId)) {
                $anchor = $ev;
                break;
            }
        }
        $changedFields = is_array($anchor['changed_fields'] ?? null) ? $anchor['changed_fields'] : [];
        if (count($changedFields) > 20) {
            $changedFields = array_slice($changedFields, 0, 20, true);
        }

        return [
            'module' => (string) ($envelope['module'] ?? $det['module'] ?? 'system'),
            'permission_codes' => array_values((array) ($envelope['permission_codes'] ?? $det['permission_codes'] ?? [])),
            'scope_context' => is_array($envelope['scope_context'] ?? null) ? $envelope['scope_context'] : (array) ($det['scope_context'] ?? []),
            'table_name' => (string) ($envelope['table_name'] ?? $det['table_name'] ?? ''),
            'operation' => (string) ($envelope['operation'] ?? $det['operation'] ?? 'updated'),
            'record_id' => $envelope['entity_id'] ?? $det['entity_id'] ?? ($anchor['record_id'] ?? null),
            'record_count' => (int) ($envelope['record_count'] ?? $det['record_count'] ?? count($sanitizedEvents)),
            'actor_user_id' => $actorUserId,
            'evaluation_uuid' => $evaluationUuid,
            'correlation_id' => $correlationId,
            'batch_key' => $batchKey,
            'rule_code' => (string) ($envelope['reason_code'] ?? $det['rule_code'] ?? ''),
            'rule_version' => (string) ($envelope['rule_version'] ?? $det['rule_version'] ?? AiChangeSignificanceEngine::RULE_VERSION),
            'deterministic_decision' => (string) ($det['decision'] ?? ''),
            'mandatory' => $isMandatory,
            'target_route' => (string) ($envelope['target_route'] ?? $det['target_route'] ?? '/main-dashboard'),
            'changed_fields' => $changedFields,
            'pre_delete_snapshot' => is_array($anchor['pre_delete_snapshot'] ?? null) ? $anchor['pre_delete_snapshot'] : [],
            'dedup_key' => (string) ($envelope['dedup_key'] ?? $det['dedup_key'] ?? ''),
            'ai_evaluated' => !empty($envelope['ai_invoked']),
            'ai_model' => $envelope['ai_model'] ?? null,
            'is_bulk' => $isBulk,
            'metric_snapshot' => is_array($envelope['metric_snapshot'] ?? null)
                ? $envelope['metric_snapshot']
                : (is_array($det['metric_snapshot'] ?? null) ? $det['metric_snapshot'] : []),
        ];
    }

    private function recordObservabilityCache(\Illuminate\Support\Carbon $now, string $decision, bool $createdAlert): void
    {
        try {
            $ttl = now()->addDays(7);
            Cache::put(self::CACHE_LAST_EVALUATION_AT, $now->toIso8601String(), $ttl);
            Cache::put(self::CACHE_LAST_DECISION, $decision, $ttl);
            if ($createdAlert) {
                Cache::put(self::CACHE_LAST_ALERT_AT, $now->toIso8601String(), $ttl);
            }
        } catch (Throwable) {
            // Best-effort observability metrics
        }
    }

    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    public static function cooldownCacheKey(string $dedupKey): string
    {
        return "ai_change_cooldown:{$dedupKey}";
    }
}
