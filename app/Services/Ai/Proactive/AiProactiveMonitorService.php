<?php

namespace App\Services\Ai\Proactive;

use App\Events\ModelChanged;
use App\Jobs\RunProactiveMonitorJob;
use App\Models\AiAlertDelivery;
use App\Models\AiChangeEvaluation;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiProactiveRun;
use App\Models\AuditLog;
use App\Models\ClientInvoice;
use App\Models\Inventory;
use App\Models\PushSubscription;
use App\Models\SparePart;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeUnslothEvaluator;
use App\Services\InvoiceSettlementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Read-only proactive ERP monitoring engine.
 *
 * Strictly never writes to ERP business tables; only persists monitor run logs,
 * deduplicated alerts, per-user alert states, and audit log entries.
 */
class AiProactiveMonitorService
{
    public const VALID_MONITORS = [
        'low_spare_parts',
        'overdue_invoices',
        'inventory_discrepancies',
    ];

    private const EVENT_TABLE_ALIASES = [
        'client_invoices' => 'invoices',
        'supplier_payments' => 'payments',
        'client_payments' => 'payments',
    ];

    public function __construct(
        private AiProactivePermissionGuard $permissionGuard,
        private InvoiceSettlementService $settlementService,
        private AiToolExecutionLogger $logger
    ) {}

    /**
     * Fail-closed runtime kill switch & production environment gate.
     *
     * @return array{allowed: bool, code: string, reason: string}
     */
    public function isRuntimeAllowed(): array
    {
        if (!(bool) config('ai_proactive.enabled', false)) {
            return [
                'allowed' => false,
                'code' => 'proactive_disabled',
                'reason' => 'Proactive AI monitoring is disabled by configuration (AI_PROACTIVE_ENABLED=false).',
            ];
        }

        if (app()->environment('production') && !(bool) config('ai_proactive.allow_in_production', false)) {
            return [
                'allowed' => false,
                'code' => 'proactive_disabled',
                'reason' => 'Proactive AI monitoring is blocked in production unless AI_PROACTIVE_ALLOW_IN_PRODUCTION=true.',
            ];
        }

        return [
            'allowed' => true,
            'code' => 'ok',
            'reason' => 'ok',
        ];
    }

    /**
     * Fail-closed gate for daily summary report generation.
     *
     * @return array{allowed: bool, code: string, reason: string}
     */
    public function isDailyReportAllowed(): array
    {
        $runtime = $this->isRuntimeAllowed();
        if (!$runtime['allowed']) {
            return $runtime;
        }

        if (!(bool) config('ai_proactive.daily_report_enabled', false)) {
            return [
                'allowed' => false,
                'code' => 'proactive_disabled',
                'reason' => 'Proactive daily summary reports are disabled (AI_PROACTIVE_DAILY_REPORT_ENABLED=false).',
            ];
        }

        return [
            'allowed' => true,
            'code' => 'ok',
            'reason' => 'ok',
        ];
    }

    /**
     * Fail-closed gate for event-driven observer monitor scheduling.
     *
     * @return array{allowed: bool, code: string, reason: string}
     */
    public function isEventDrivenAllowed(): array
    {
        $runtime = $this->isRuntimeAllowed();
        if (!$runtime['allowed']) {
            return $runtime;
        }

        if (!(bool) config('ai_proactive.event_driven_enabled', false)) {
            return [
                'allowed' => false,
                'code' => 'proactive_disabled',
                'reason' => 'Event-driven proactive monitoring is disabled (AI_PROACTIVE_EVENT_DRIVEN_ENABLED=false).',
            ];
        }

        return [
            'allowed' => true,
            'code' => 'ok',
            'reason' => 'ok',
        ];
    }

    /**
     * Return current proactive guardrails, flags, and monitor configuration snapshot.
     *
     * @return array<string, mixed>
     */
    public function statusSnapshot(?User $user = null): array
    {
        $runtime = $this->isRuntimeAllowed();
        $monitors = [];

        foreach (self::VALID_MONITORS as $key) {
            $cfg = (array) config("ai_proactive.monitors.{$key}", []);
            $monitors[$key] = [
                'enabled' => (bool) ($cfg['enabled'] ?? true),
                'cooldown_minutes' => (int) ($cfg['cooldown_minutes'] ?? config('ai_proactive.cooldown_minutes', 240)),
                'limit' => (int) ($cfg['limit'] ?? 50),
                'permitted' => $user ? $this->permissionGuard->canRunMonitor($user, $key) : null,
            ];
        }

        $stage6 = $this->buildStage6ObservabilitySnapshot($user);

        return [
            'enabled' => (bool) config('ai_proactive.enabled', false),
            'runtime_allowed' => $runtime['allowed'],
            'reason' => $runtime['reason'],
            'allow_in_production' => (bool) config('ai_proactive.allow_in_production', false),
            'event_driven_enabled' => (bool) config('ai_proactive.event_driven_enabled', false),
            'daily_report_enabled' => (bool) config('ai_proactive.daily_report_enabled', false),
            'daily_report_email_enabled' => (bool) config('ai_proactive.daily_report_email_enabled', false),
            'ai_narrative_enabled' => (bool) config('ai_proactive.unsloth_narrative_enabled', false),
            'mutations_enabled' => (bool) config('ai_mutations.enabled', false),
            'execution_allowed' => (bool) config('ai_mutations.execution_allowed', false) && !app()->environment('production'),
            'cooldown_minutes' => (int) config('ai_proactive.cooldown_minutes', 240),
            'daily_report_time' => (string) config('ai_proactive.daily_report_time', '07:30'),
            'supported_categories' => AiProactiveAlert::categories(),
            'monitors' => $monitors,
            'change_intelligence_enabled' => $stage6['change_intelligence_enabled'],
            'change_ai_enabled' => $stage6['change_ai_enabled'],
            'web_push_enabled' => $stage6['web_push_enabled'],
            'push_subscribers_count' => $stage6['push_subscribers_count'],
            'users_with_push_count' => $stage6['users_with_push_count'],
            'last_change_evaluation' => $stage6['last_change_evaluation'],
            'circuit_breaker' => $stage6['circuit_breaker'],
            'recent_evaluations_summary' => $stage6['recent_evaluations_summary'],
            'delivery_stats_24h' => $stage6['delivery_stats_24h'],
        ];
    }

    /**
     * Execute one or all read-only monitors, deduplicating alerts within cooldown
     * and notifying authorized users strictly on private per-user channels.
     */
    public function run(
        string $monitorKey = 'all',
        string $triggerMode = 'manual',
        ?User $actor = null,
        bool $force = false,
        ?string $sourceTable = null,
        bool $dryRun = false
    ): AiProactiveRun {
        $startedAt = microtime(true);
        $now = now();
        $cleanKey = strtolower(trim($monitorKey)) ?: 'all';

        $runtime = $triggerMode === AiProactiveRun::TRIGGER_EVENT
            ? $this->isEventDrivenAllowed()
            : $this->isRuntimeAllowed();

        if (!$runtime['allowed']) {
            return AiProactiveRun::create([
                'run_uuid' => (string) Str::uuid(),
                'monitor_key' => $cleanKey,
                'trigger_mode' => $triggerMode,
                'triggered_by_user_id' => $actor?->id,
                'source_table' => $sourceTable,
                'status' => 'skipped_disabled',
                'alerts_detected' => 0,
                'alerts_created' => 0,
                'alerts_deduplicated' => 0,
                'duration_ms' => 0,
                'summary' => [
                    'reason' => $runtime['reason'],
                    'dry_run' => $dryRun,
                ],
                'started_at' => $now,
                'finished_at' => $now,
            ]);
        }

        $targetMonitors = $cleanKey === 'all'
            ? self::VALID_MONITORS
            : (in_array($cleanKey, self::VALID_MONITORS, true) ? [$cleanKey] : []);

        if (empty($targetMonitors)) {
            return AiProactiveRun::create([
                'run_uuid' => (string) Str::uuid(),
                'monitor_key' => $cleanKey,
                'trigger_mode' => $triggerMode,
                'triggered_by_user_id' => $actor?->id,
                'source_table' => $sourceTable,
                'status' => AiProactiveRun::STATUS_FAILED,
                'alerts_detected' => 0,
                'alerts_created' => 0,
                'alerts_deduplicated' => 0,
                'duration_ms' => 0,
                'error_message' => "Unknown proactive monitor '{$cleanKey}'.",
                'started_at' => $now,
                'finished_at' => $now,
            ]);
        }

        $run = null;
        if (!$dryRun) {
            $run = AiProactiveRun::create([
                'run_uuid' => (string) Str::uuid(),
                'monitor_key' => $cleanKey,
                'trigger_mode' => $triggerMode,
                'triggered_by_user_id' => $actor?->id,
                'source_table' => $sourceTable,
                'status' => AiProactiveRun::STATUS_RUNNING,
                'started_at' => $now,
            ]);
        }

        $totalDetected = 0;
        $totalCreated = 0;
        $totalDeduplicated = 0;
        $totalResolved = 0;
        $monitorDetails = [];
        $broadcastQueue = [];

        try {
            foreach ($targetMonitors as $key) {
                if (!(bool) config("ai_proactive.monitors.{$key}.enabled", true)) {
                    $monitorDetails[$key] = ['status' => 'disabled'];
                    continue;
                }

                if ($actor !== null && !$this->permissionGuard->canRunMonitor($actor, $key)) {
                    $monitorDetails[$key] = ['status' => 'skipped_unauthorized'];
                    continue;
                }

                $scan = $this->executeSingleMonitorScan($key, $actor);
                $candidates = $scan['candidates'];
                $scannedEntityTypes = $scan['scanned_entity_types'];
                $truncatedByType = $scan['truncated_by_type'];

                $detectedCount = count($candidates);
                $createdCount = 0;
                $dedupCount = 0;
                $resolvedCount = 0;

                if ($dryRun) {
                    $totalDetected += $detectedCount;
                    $monitorDetails[$key] = [
                        'status' => 'dry_run',
                        'detected' => $detectedCount,
                        'created' => 0,
                        'deduplicated' => 0,
                        'resolved' => 0,
                    ];
                    continue;
                }

                $cooldownMinutes = max(
                    0,
                    (int) config("ai_proactive.monitors.{$key}.cooldown_minutes", config('ai_proactive.cooldown_minutes', 240))
                );
                $cooldownUntil = $cooldownMinutes > 0 ? now()->addMinutes($cooldownMinutes) : null;

                $activeFingerprintsByType = [];
                foreach ($scannedEntityTypes as $eType) {
                    $activeFingerprintsByType[$eType] = [];
                }

                foreach ($candidates as $item) {
                    $entityType = (string) $item['entity_type'];
                    $entityId = (int) $item['entity_id'];
                    $fingerprint = $this->computeFingerprint($key, $entityType, $entityId);
                    $activeFingerprintsByType[$entityType][] = $fingerprint;

                    /** @var AiProactiveAlert|null $existing */
                    $existing = AiProactiveAlert::query()
                        ->where('fingerprint', $fingerprint)
                        ->where('status', AiProactiveAlert::STATUS_ACTIVE)
                        ->first();

                    if ($existing !== null) {
                        $inCooldown = $existing->cooldown_until !== null && $existing->cooldown_until->isFuture();

                        if ($inCooldown && !$force) {
                            $existing->update([
                                'run_id' => $run->id,
                                'severity' => $item['severity'],
                                'title' => $item['title'],
                                'summary' => $item['summary'],
                                'title_i18n_key' => $item['title_i18n_key'],
                                'summary_i18n_key' => $item['summary_i18n_key'],
                                'i18n_params' => $item['i18n_params'],
                                'route_path' => $item['route_path'],
                                'metrics' => $item['metrics'],
                                'recommended_action' => $item['recommended_action'],
                                'occurrence_count' => (int) $existing->occurrence_count + 1,
                                'last_detected_at' => now(),
                            ]);
                            $dedupCount++;
                            continue;
                        }

                        $existing->update([
                            'run_id' => $run->id,
                            'severity' => $item['severity'],
                            'title' => $item['title'],
                            'summary' => $item['summary'],
                            'title_i18n_key' => $item['title_i18n_key'],
                            'summary_i18n_key' => $item['summary_i18n_key'],
                            'i18n_params' => $item['i18n_params'],
                            'route_path' => $item['route_path'],
                            'metrics' => $item['metrics'],
                            'recommended_action' => $item['recommended_action'],
                            'occurrence_count' => (int) $existing->occurrence_count + 1,
                            'last_detected_at' => now(),
                            'cooldown_until' => $cooldownUntil,
                        ]);

                        $broadcastQueue[] = ['alert' => $existing->fresh(), 'action' => 'updated'];
                        continue;
                    }

                    $alert = AiProactiveAlert::create([
                        'alert_uuid' => (string) Str::uuid(),
                        'run_id' => $run->id,
                        'monitor_key' => $key,
                        'category' => $item['category'],
                        'severity' => $item['severity'],
                        'required_permission' => $item['required_permission'],
                        'module_key' => $item['module_key'],
                        'fingerprint' => $fingerprint,
                        'title' => $item['title'],
                        'summary' => $item['summary'],
                        'title_i18n_key' => $item['title_i18n_key'],
                        'summary_i18n_key' => $item['summary_i18n_key'],
                        'i18n_params' => $item['i18n_params'],
                        'entity_type' => $entityType,
                        'entity_id' => $entityId,
                        'route_path' => $item['route_path'],
                        'metrics' => $item['metrics'],
                        'recommended_action' => $item['recommended_action'],
                        'status' => AiProactiveAlert::STATUS_ACTIVE,
                        'occurrence_count' => 1,
                        'first_detected_at' => now(),
                        'last_detected_at' => now(),
                        'cooldown_until' => $cooldownUntil,
                    ]);

                    $createdCount++;
                    $broadcastQueue[] = ['alert' => $alert, 'action' => 'created'];
                }

                // Resolve stale alerts whose underlying condition cleared (only if query was not truncated by limit)
                foreach ($scannedEntityTypes as $eType) {
                    if (!empty($truncatedByType[$eType])) {
                        continue;
                    }

                    $activeFps = $activeFingerprintsByType[$eType] ?? [];
                    $staleQuery = AiProactiveAlert::query()
                        ->where('monitor_key', $key)
                        ->where('entity_type', $eType)
                        ->where('status', AiProactiveAlert::STATUS_ACTIVE);

                    if (!empty($activeFps)) {
                        $staleQuery->whereNotIn('fingerprint', $activeFps);
                    }

                    $staleAlerts = $staleQuery->get();
                    foreach ($staleAlerts as $staleAlert) {
                        $staleAlert->update([
                            'status' => AiProactiveAlert::STATUS_RESOLVED,
                            'resolved_at' => now(),
                        ]);
                        $resolvedCount++;
                        $broadcastQueue[] = ['alert' => $staleAlert->fresh(), 'action' => 'resolved'];
                    }
                }

                $totalDetected += $detectedCount;
                $totalCreated += $createdCount;
                $totalDeduplicated += $dedupCount;
                $totalResolved += $resolvedCount;

                $monitorDetails[$key] = [
                    'status' => 'completed',
                    'detected' => $detectedCount,
                    'created' => $createdCount,
                    'deduplicated' => $dedupCount,
                    'resolved' => $resolvedCount,
                ];
            }

            $durationMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));

            if ($dryRun) {
                return new AiProactiveRun([
                    'run_uuid' => (string) Str::uuid(),
                    'monitor_key' => $cleanKey,
                    'trigger_mode' => $triggerMode,
                    'triggered_by_user_id' => $actor?->id,
                    'source_table' => $sourceTable,
                    'status' => 'dry_run',
                    'alerts_detected' => $totalDetected,
                    'alerts_created' => 0,
                    'alerts_deduplicated' => 0,
                    'duration_ms' => $durationMs,
                    'summary' => [
                        'dry_run' => true,
                        'monitors' => $monitorDetails,
                    ],
                    'started_at' => $now,
                    'finished_at' => now(),
                ]);
            }

            $run->update([
                'status' => AiProactiveRun::STATUS_COMPLETED,
                'alerts_detected' => $totalDetected,
                'alerts_created' => $totalCreated,
                'alerts_deduplicated' => $totalDeduplicated,
                'duration_ms' => $durationMs,
                'summary' => [
                    'resolved' => $totalResolved,
                    'monitors' => $monitorDetails,
                ],
                'finished_at' => now(),
            ]);

            if (!empty($broadcastQueue)) {
                $this->broadcastAlertsBatch($broadcastQueue);
            }

            return $run->fresh() ?? $run;
        } catch (Throwable $e) {
            $durationMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));
            $safeError = $this->logger->sanitizeError($e->getMessage());

            if ($run !== null) {
                $run->update([
                    'status' => AiProactiveRun::STATUS_FAILED,
                    'alerts_detected' => $totalDetected,
                    'alerts_created' => $totalCreated,
                    'alerts_deduplicated' => $totalDeduplicated,
                    'duration_ms' => $durationMs,
                    'error_message' => $safeError,
                    'summary' => ['monitors' => $monitorDetails],
                    'finished_at' => now(),
                ]);

                return $run->fresh() ?? $run;
            }

            return new AiProactiveRun([
                'run_uuid' => (string) Str::uuid(),
                'monitor_key' => $cleanKey,
                'trigger_mode' => $triggerMode,
                'triggered_by_user_id' => $actor?->id,
                'source_table' => $sourceTable,
                'status' => AiProactiveRun::STATUS_FAILED,
                'duration_ms' => $durationMs,
                'error_message' => $safeError,
                'started_at' => $now,
                'finished_at' => now(),
            ]);
        }
    }

    /**
     * Schedule throttled event-driven monitors after an observed ERP table commits.
     */
    public function scheduleEventMonitorsForTable(string $table): void
    {
        if (!$this->isEventDrivenAllowed()['allowed']) {
            return;
        }

        $cleanTable = strtolower(trim($table));
        if ($cleanTable === '') {
            return;
        }

        $mapped = config("ai_proactive.event_source_map.{$cleanTable}");
        if (empty($mapped) && isset(self::EVENT_TABLE_ALIASES[$cleanTable])) {
            $alias = self::EVENT_TABLE_ALIASES[$cleanTable];
            $mapped = config("ai_proactive.event_source_map.{$alias}");
        }

        $monitors = array_values(array_filter(array_map('strval', (array) $mapped)));
        if (empty($monitors)) {
            return;
        }

        $throttleSeconds = max(1, (int) config('ai_proactive.event_throttle_seconds', 120));
        if (!Cache::add("ai_proactive:throttle:{$cleanTable}", 1, $throttleSeconds)) {
            return;
        }

        foreach (array_unique($monitors) as $monitorKey) {
            if (in_array($monitorKey, self::VALID_MONITORS, true)) {
                RunProactiveMonitorJob::dispatch($monitorKey, AiProactiveRun::TRIGGER_EVENT, null, false, $cleanTable);
            }
        }
    }

    /**
     * Record a sanitized audit log entry for user actions on a proactive alert.
     *
     * @param array<string, mixed> $extra
     */
    public function createStateAudit(User $user, AiProactiveAlert $alert, string $action, array $extra = []): void
    {
        try {
            $sanitized = $this->logger->sanitizeArguments(array_merge([
                'alert_uuid' => $alert->alert_uuid,
                'monitor_key' => $alert->monitor_key,
                'module_key' => $alert->module_key,
                'severity' => $alert->severity,
            ], $extra));

            AuditLog::create([
                'user_id' => $user->id,
                'user_name' => $user->name,
                'auditable_type' => AiProactiveAlert::class,
                'auditable_id' => $alert->id,
                'action' => Str::limit(trim($action), 64, ''),
                'old_values' => null,
                'new_values' => $sanitized,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[AiProactiveMonitorService] AuditLog write failed: ' . $e->getMessage());
        }
    }

    /**
     * Broadcast an alert-state change strictly to the owning user's private channel.
     */
    public function broadcastAlertStateToUser(User $user, AiProactiveAlert $alert, string $action, array $statePayload = []): void
    {
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return;
        }

        try {
            broadcast(new ModelChanged(
                'AiProactiveAlertState',
                $action,
                (int) $alert->id,
                $user->name,
                array_merge([
                    'alert_id' => (int) $alert->id,
                    'alert_uuid' => $alert->alert_uuid,
                    'user_id' => (int) $user->id,
                ], $statePayload),
                $user->id,
                'ai.proactive.view',
                ['App.Models.User.' . $user->id]
            ))->toOthers();
        } catch (Throwable $e) {
            Log::warning('[AiProactiveMonitorService] AlertState broadcast failed: ' . $e->getMessage());
        }
    }

    /**
     * Format a proactive alert with user-specific read/dismiss/snooze and proposal readiness metadata.
     *
     * @return array<string, mixed>
     */
    public function formatAlertForUser(AiProactiveAlert $alert, User $user, ?AiProactiveAlertState $state = null): array
    {
        $state = $state ?? ($alert->relationLoaded('states')
            ? $alert->states->firstWhere('user_id', $user->id)
            : $alert->userState($user)->first());

        $proposalCheck = $this->permissionGuard->canPrepareProposalForAlert($user, $alert);

        $proposalSummary = null;
        if ($alert->proposal_id !== null) {
            $proposal = $alert->relationLoaded('proposal') ? $alert->proposal : $alert->proposal()->first();
            if ($proposal && (int) $proposal->user_id === (int) $user->id) {
                $proposalSummary = [
                    'id' => (int) $proposal->id,
                    'uuid' => (string) $proposal->uuid,
                    'status' => (string) $proposal->status,
                    'executable' => (bool) $proposal->executable,
                    'expires_at' => $proposal->expires_at?->toIso8601String(),
                ];
            }
        }

        $metrics = is_array($alert->metrics) ? $alert->metrics : [];
        $recordCount = (int) ($metrics['record_count'] ?? 1);
        $isMandatory = !empty($metrics['mandatory']);
        $isAiEvaluated = !empty($metrics['ai_evaluated']) || !empty($metrics['ai_invoked']);
        $sourceBadge = $isMandatory ? 'mandatory' : ($isAiEvaluated ? 'aiEvaluated' : 'deterministic');
        $verifiedRoute = $this->permissionGuard->resolveAuthorizedTargetRoute($user, $alert);
        $metrics['target_route'] = $verifiedRoute;

        return [
            'id' => (int) $alert->id,
            'alert_uuid' => (string) $alert->alert_uuid,
            'run_id' => $alert->run_id !== null ? (int) $alert->run_id : null,
            'monitor_key' => (string) $alert->monitor_key,
            'category' => (string) $alert->category,
            'is_change_intelligence' => $alert->isChangeIntelligence(),
            'severity' => (string) $alert->severity,
            'required_permission' => (string) $alert->required_permission,
            'module_key' => (string) $alert->module_key,
            'fingerprint' => (string) $alert->fingerprint,
            'title' => (string) $alert->title,
            'summary' => (string) $alert->summary,
            'title_i18n_key' => $alert->title_i18n_key,
            'summary_i18n_key' => $alert->summary_i18n_key,
            'i18n_params' => is_array($alert->i18n_params) ? $alert->i18n_params : [],
            'entity_type' => $alert->entity_type,
            'entity_id' => $alert->entity_id !== null ? (int) $alert->entity_id : null,
            'route_path' => $verifiedRoute,
            'target_route' => $verifiedRoute,
            'operation' => $metrics['operation'] ?? null,
            'table_name' => $metrics['table_name'] ?? null,
            'record_count' => $recordCount,
            'is_bulk_grouped' => $recordCount > 1 || !empty($metrics['is_bulk_grouped']),
            'source_badge' => $sourceBadge,
            'changed_fields' => is_array($metrics['changed_fields'] ?? null) ? $metrics['changed_fields'] : [],
            'pre_delete_snapshot' => is_array($metrics['pre_delete_snapshot'] ?? null) ? $metrics['pre_delete_snapshot'] : [],
            'evaluation_uuid' => $metrics['evaluation_uuid'] ?? null,
            'rule_code' => $metrics['rule_code'] ?? null,
            'metrics' => $metrics,
            'recommended_action' => is_array($alert->recommended_action) ? $alert->recommended_action : null,
            'proposal_id' => $alert->proposal_id !== null ? (int) $alert->proposal_id : null,
            'proposal' => $proposalSummary,
            'status' => (string) $alert->status,
            'occurrence_count' => (int) $alert->occurrence_count,
            'first_detected_at' => $alert->first_detected_at?->toIso8601String(),
            'last_detected_at' => $alert->last_detected_at?->toIso8601String(),
            'cooldown_until' => $alert->cooldown_until?->toIso8601String(),
            'resolved_at' => $alert->resolved_at?->toIso8601String(),
            'in_cooldown' => $alert->isInCooldown(),
            'is_read' => $state?->isRead() ?? false,
            'read_at' => $state?->read_at?->toIso8601String(),
            'is_dismissed' => $state?->isDismissed() ?? false,
            'dismissed_at' => $state?->dismissed_at?->toIso8601String(),
            'is_snoozed' => $state?->isSnoozed() ?? false,
            'snoozed_until' => $state?->snoozed_until?->toIso8601String(),
            'action_taken_at' => $state?->action_taken_at?->toIso8601String(),
            'action_note' => $state?->action_note,
            'can_prepare_proposal' => $proposalCheck['allowed'],
            'proposal_prepare_reason' => $proposalCheck['reason'],
            'proposal_executable' => $proposalCheck['executable'],
        ];
    }

    /**
     * Build Stage 6 Change Intelligence & Web Push runtime/observability snapshot.
     *
     * When `$user` is provided (API context), raw diagnostics (`last_error`, global counts)
     * require explicit permissions and `last_change_evaluation` is strictly filtered to
     * evaluations the user is authorized to view (zero Super Admin / Admin bypass).
     *
     * @return array<string, mixed>
     */
    public function buildStage6ObservabilitySnapshot(?User $user = null): array
    {
        $changeIntelEnabled = (bool) config('ai_proactive.change_intelligence.enabled', false);
        $changeAiEnabled = (bool) config('ai_proactive.change_intelligence.ai_enabled', false);
        $webPushEnabled = (bool) config('ai_proactive.web_push.enabled', false);

        $hasDiagnosticAccess = $user === null
            || $this->permissionGuard->hasExplicitPermissionOrAny($user, [
                'settings.manage',
                'users.manage',
                'ai.mutations.view_audit',
            ]);

        $pushSubscribersCount = 0;
        $usersWithPushCount = 0;
        try {
            if (Schema::hasTable('push_subscriptions')) {
                $pushSubscribersCount = (int) PushSubscription::query()->count();
                $usersWithPushCount = (int) PushSubscription::query()->distinct('user_id')->count('user_id');
            }
        } catch (Throwable) {
            $pushSubscribersCount = 0;
            $usersWithPushCount = 0;
        }

        $circuitBreaker = [
            'open' => false,
            'failures' => 0,
            'threshold' => max(1, (int) config('ai_proactive.change_intelligence.circuit_breaker_failure_threshold', 3)),
            'cooldown_seconds' => max(10, (int) config('ai_proactive.change_intelligence.circuit_breaker_cooldown_seconds', 300)),
            'opened_until' => null,
            'last_error' => null,
        ];
        try {
            $circuitBreaker = app(AiChangeUnslothEvaluator::class)->circuitState();
        } catch (Throwable) {
            // Keep safe defaults
        }

        if ($user !== null && !$hasDiagnosticAccess) {
            $circuitBreaker['last_error'] = null;
        }

        $lastEvaluation = null;
        $recentEvaluationsSummary = [
            'total' => 0,
            'alert' => 0,
            'ignored' => 0,
            'deduped' => 0,
            'circuit_open' => 0,
            'error_fail_closed' => 0,
            'ai_invoked_count' => 0,
        ];

        try {
            if (Schema::hasTable('ai_change_evaluations')) {
                $latest = null;
                if ($user === null) {
                    $latest = AiChangeEvaluation::query()
                        ->orderByDesc('evaluated_at')
                        ->orderByDesc('id')
                        ->first();
                } else {
                    $registry = app(AiChangeModuleRegistry::class);
                    $recentRows = AiChangeEvaluation::query()
                        ->orderByDesc('evaluated_at')
                        ->orderByDesc('id')
                        ->limit(50)
                        ->get();

                    foreach ($recentRows as $candidateEv) {
                        if ($this->canUserViewEvaluationForSnapshot($user, $candidateEv, $registry)) {
                            $latest = $candidateEv;
                            break;
                        }
                    }
                }

                if ($latest !== null) {
                    $lastEvaluation = [
                        'evaluation_uuid' => (string) $latest->evaluation_uuid,
                        'module' => (string) $latest->module,
                        'table_name' => (string) $latest->table_name,
                        'operation' => (string) $latest->operation,
                        'final_decision' => (string) $latest->final_decision,
                        'severity' => $latest->severity,
                        'ai_invoked' => (bool) $latest->ai_invoked,
                        'evaluated_at' => ($latest->evaluated_at ?? $latest->created_at)?->toIso8601String(),
                    ];
                } elseif ($hasDiagnosticAccess && is_string(Cache::get('ai_change_last_evaluation_at'))) {
                    $lastEvaluation = [
                        'evaluated_at' => (string) Cache::get('ai_change_last_evaluation_at'),
                    ];
                }

                $since = now()->subHours(24);
                if ($user === null || $hasDiagnosticAccess) {
                    $evalCounts = AiChangeEvaluation::query()
                        ->where('created_at', '>=', $since)
                        ->selectRaw('final_decision, COUNT(*) as cnt, SUM(CASE WHEN ai_invoked = 1 THEN 1 ELSE 0 END) as ai_cnt')
                        ->groupBy('final_decision')
                        ->get();

                    foreach ($evalCounts as $row) {
                        $dec = (string) $row->final_decision;
                        $cnt = (int) $row->cnt;
                        $recentEvaluationsSummary['total'] += $cnt;
                        $recentEvaluationsSummary['ai_invoked_count'] += (int) ($row->ai_cnt ?? 0);
                        if (array_key_exists($dec, $recentEvaluationsSummary)) {
                            $recentEvaluationsSummary[$dec] = $cnt;
                        }
                    }
                } else {
                    $registry = app(AiChangeModuleRegistry::class);
                    $recentScoped = AiChangeEvaluation::query()
                        ->where('created_at', '>=', $since)
                        ->orderByDesc('id')
                        ->limit(100)
                        ->get();

                    foreach ($recentScoped as $evRow) {
                        if (!$this->canUserViewEvaluationForSnapshot($user, $evRow, $registry)) {
                            continue;
                        }
                        $recentEvaluationsSummary['total']++;
                        if ($evRow->ai_invoked) {
                            $recentEvaluationsSummary['ai_invoked_count']++;
                        }
                        $dec = (string) $evRow->final_decision;
                        if (array_key_exists($dec, $recentEvaluationsSummary)) {
                            $recentEvaluationsSummary[$dec]++;
                        }
                    }
                }
            }
        } catch (Throwable) {
            // Keep safe defaults
        }

        $deliveryStats24h = [
            'total' => 0,
            'reverb_sent' => 0,
            'web_push_sent' => 0,
            'web_push_failed' => 0,
            'web_push_expired' => 0,
            'skipped_pref' => 0,
            'skipped_quiet' => 0,
            'skipped_dedup' => 0,
            'skipped_read' => 0,
        ];

        try {
            if (Schema::hasTable('ai_alert_deliveries')) {
                $since = now()->subHours(24);
                $deliveryQuery = AiAlertDelivery::query()
                    ->where('created_at', '>=', $since);

                if ($user !== null && !$hasDiagnosticAccess) {
                    $deliveryQuery->where('user_id', $user->id);
                }

                $rows = $deliveryQuery
                    ->selectRaw('channel, status, COUNT(*) as cnt')
                    ->groupBy('channel', 'status')
                    ->get();

                foreach ($rows as $row) {
                    $channel = (string) $row->channel;
                    $status = (string) $row->status;
                    $cnt = (int) $row->cnt;
                    $deliveryStats24h['total'] += $cnt;

                    if ($channel === AiAlertDelivery::CHANNEL_REVERB && $status === AiAlertDelivery::STATUS_SENT) {
                        $deliveryStats24h['reverb_sent'] += $cnt;
                    } elseif ($channel === AiAlertDelivery::CHANNEL_WEB_PUSH && $status === AiAlertDelivery::STATUS_SENT) {
                        $deliveryStats24h['web_push_sent'] += $cnt;
                    } elseif ($channel === AiAlertDelivery::CHANNEL_WEB_PUSH && $status === AiAlertDelivery::STATUS_FAILED) {
                        $deliveryStats24h['web_push_failed'] += $cnt;
                    } elseif ($channel === AiAlertDelivery::CHANNEL_WEB_PUSH && $status === AiAlertDelivery::STATUS_EXPIRED) {
                        $deliveryStats24h['web_push_expired'] += $cnt;
                    } elseif (array_key_exists($status, $deliveryStats24h)) {
                        $deliveryStats24h[$status] += $cnt;
                    }
                }
            }
        } catch (Throwable) {
            // Keep safe defaults
        }

        return [
            'change_intelligence_enabled' => $changeIntelEnabled,
            'change_ai_enabled' => $changeAiEnabled,
            'web_push_enabled' => $webPushEnabled,
            'push_subscribers_count' => $pushSubscribersCount,
            'users_with_push_count' => $usersWithPushCount,
            'last_change_evaluation' => $lastEvaluation,
            'circuit_breaker' => $circuitBreaker,
            'recent_evaluations_summary' => $recentEvaluationsSummary,
            'delivery_stats_24h' => $deliveryStats24h,
        ];
    }

    private function canUserViewEvaluationForSnapshot(User $user, AiChangeEvaluation $ev, AiChangeModuleRegistry $registry): bool
    {
        $perms = $registry->permissionsFor((string) $ev->table_name);
        if (empty($perms)) {
            $module = strtolower(trim((string) $ev->module));
            $perms = match ($module) {
                'charges' => ['charges.view'],
                'productions' => ['production.view'],
                'quality_control' => ['quality_control.view', 'production.view'],
                'shippings' => ['shippings.view'],
                'warehouses' => ['warehouses.view'],
                'warehouse_transfers' => ['warehouse_transfers.view'],
                'inventory' => ['inventory.view'],
                'spare_parts' => ['spare_parts.view'],
                'client_invoices' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
                'supplier_invoices' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
                'accounting' => ['accounting.chef', 'supplier_invoices.view', 'client_invoices.view'],
                'order_transfers' => ['order_transfers.view'],
                'workforce' => ['workforce.view'],
                'users' => ['users.manage'],
                'settings' => ['settings.manage'],
                default => [],
            };
        }

        if (empty($perms) || !$this->permissionGuard->hasExplicitPermissionOrAny($user, $perms)) {
            return false;
        }

        $payload = is_array($ev->sanitized_payload) ? $ev->sanitized_payload : [];
        $scope = is_array($payload['scope_context'] ?? null) ? $payload['scope_context'] : [];

        return $this->permissionGuard->canAccessScopeContext(
            $user,
            (string) $ev->module,
            (string) $ev->table_name,
            $scope,
            null,
            null
        );
    }

    public function computeFingerprint(string $monitorKey, string $entityType, int|string $entityId): string
    {
        return hash('sha256', "{$monitorKey}:{$entityType}:{$entityId}");
    }

    /**
     * Dispatch the appropriate read-only scanner for a single monitor key.
     *
     * @return array{
     *   candidates: array<int, array<string, mixed>>,
     *   scanned_entity_types: array<int, string>,
     *   truncated_by_type: array<string, bool>
     * }
     */
    private function executeSingleMonitorScan(string $monitorKey, ?User $actor): array
    {
        return match ($monitorKey) {
            'low_spare_parts' => $this->scanLowSpareParts(),
            'overdue_invoices' => $this->scanOverdueInvoices($actor),
            'inventory_discrepancies' => $this->scanInventoryDiscrepancies(),
            default => ['candidates' => [], 'scanned_entity_types' => [], 'truncated_by_type' => []],
        };
    }

    /**
     * Monitor 1 (Read-Only): Spare parts at or below minimum stock threshold.
     *
     * @return array{candidates: array<int, array<string, mixed>>, scanned_entity_types: array<int, string>, truncated_by_type: array<string, bool>}
     */
    private function scanLowSpareParts(): array
    {
        $limit = max(1, min(200, (int) config('ai_proactive.monitors.low_spare_parts.limit', 50)));

        $query = SparePart::query()
            ->with('warehouse:id,name')
            ->where('min_stock', '>', 0)
            ->whereColumn('current_stock', '<=', 'min_stock')
            ->orderBy('current_stock')
            ->orderBy('id');

        if (Schema::hasColumn('spare_parts', 'is_active')) {
            $query->where('is_active', true);
        }

        $parts = $query->limit($limit + 1)->get();
        $truncated = $parts->count() > $limit;
        if ($truncated) {
            $parts = $parts->slice(0, $limit)->values();
        }

        $candidates = [];
        foreach ($parts as $part) {
            $currentStock = round((float) ($part->current_stock ?? 0), 2);
            $minStock = round((float) ($part->min_stock ?? 0), 2);
            $unit = trim((string) ($part->unit ?: 'pcs'));
            $isOut = $currentStock <= 0;
            $suggestedQty = max(1, (int) ceil(($minStock * 2) - $currentStock));

            $candidates[] = [
                'category' => AiProactiveAlert::CATEGORY_LOW_SPARE_PARTS,
                'severity' => $isOut ? AiProactiveAlert::SEVERITY_CRITICAL : 'warning',
                'required_permission' => 'spare_parts.view',
                'module_key' => 'spare_parts',
                'entity_type' => 'spare_part',
                'entity_id' => (int) $part->id,
                'route_path' => '/spare-parts',
                'title' => "Low spare part stock: {$part->name}",
                'summary' => "{$part->reference} ({$part->name}) has {$currentStock} {$unit} remaining (minimum {$minStock} {$unit}).",
                'title_i18n_key' => 'ai_proactive_alert_low_part_title',
                'summary_i18n_key' => 'ai_proactive_alert_low_part_summary',
                'i18n_params' => [
                    'name' => (string) $part->name,
                    'code' => (string) $part->reference,
                    'stock' => "{$currentStock} {$unit}",
                    'min' => "{$minStock} {$unit}",
                ],
                'metrics' => [
                    'spare_part_id' => (int) $part->id,
                    'reference' => (string) $part->reference,
                    'current_stock' => $currentStock,
                    'min_stock' => $minStock,
                    'max_stock' => $part->max_stock !== null ? (float) $part->max_stock : null,
                    'unit' => $unit,
                    'unit_price' => round((float) ($part->unit_price ?? 0), 2),
                    'warehouse_name' => $part->warehouse?->name,
                    'stock_status' => $isOut ? 'out_of_stock' : 'low_stock',
                ],
                'recommended_action' => [
                    'kind' => 'spare_parts_adjust',
                    'module' => 'spare_parts',
                    'action_type' => 'spare_parts.stock_in',
                    'executable' => true,
                    'prefill' => [
                        'spare_part_id' => (int) $part->id,
                        'reference' => (string) $part->reference,
                        'name' => (string) $part->name,
                        'current_stock' => $currentStock,
                        'min_stock' => $minStock,
                        'unit' => $unit,
                        'suggested_quantity' => $suggestedQty,
                    ],
                ],
            ];
        }

        return [
            'candidates' => $candidates,
            'scanned_entity_types' => ['spare_part'],
            'truncated_by_type' => ['spare_part' => $truncated],
        ];
    }

    /**
     * Monitor 2 (Read-Only): Overdue and due-soon supplier & client invoices via InvoiceSettlementService.
     *
     * @return array{candidates: array<int, array<string, mixed>>, scanned_entity_types: array<int, string>, truncated_by_type: array<string, bool>}
     */
    private function scanOverdueInvoices(?User $actor): array
    {
        $limit = max(1, min(200, (int) config('ai_proactive.monitors.overdue_invoices.limit', 50)));
        $dueSoonDays = max(0, (int) config('ai_proactive.monitors.overdue_invoices.due_soon_days', 7));

        $scanSupplier = $actor === null
            || $this->permissionGuard->hasExplicitPermissionOrAny($actor, ['supplier_invoices.view', 'supplier_invoices.settlement']);
        $scanClient = $actor === null
            || $this->permissionGuard->hasExplicitPermissionOrAny($actor, ['client_invoices.view', 'client_invoices.settlement', 'invoices.view']);

        $dueSummary = $this->settlementService->getDueAlertsSummary(null);
        $candidates = [];
        $scannedTypes = [];
        $truncatedByType = [];

        if ($scanSupplier) {
            $scannedTypes[] = 'supplier_invoice';
            $byId = [];
            foreach ((array) ($dueSummary['supplier_invoices'] ?? []) as $item) {
                $byId[(int) $item['id']] = $item;
            }

            if ($dueSoonDays > 0) {
                $upcoming = SupplierInvoice::with('supplier')
                    ->get([
                        'id', 'date', 'due_date', 'payment_delay_days', 'tracking_numbers',
                        'type_invoice', 'total_price', 'total_ttc', 'supplier_id',
                    ]);
                $this->settlementService->enrichSupplierInvoices($upcoming);
                foreach ($upcoming as $inv) {
                    if (isset($byId[$inv->id])) {
                        continue;
                    }
                    $remaining = (float) ($inv->remaining_amount ?? 0);
                    $daysUntil = $inv->days_until_due;
                    if ($remaining > 0.005 && $daysUntil !== null && $daysUntil >= 0 && $daysUntil <= $dueSoonDays) {
                        $tracking = is_array($inv->tracking_numbers) ? $inv->tracking_numbers : [];
                        $byId[$inv->id] = [
                            'id' => (int) $inv->id,
                            'type' => 'supplier',
                            'invoice_number' => !empty($tracking) ? implode(', ', $tracking) : ('#' . $inv->id),
                            'partner_id' => $inv->supplier_id ? (int) $inv->supplier_id : null,
                            'partner_name' => $inv->supplier?->name ?? '—',
                            'effective_due_date' => $inv->effective_due_date,
                            'effective_total_amount' => (float) $inv->effective_total_amount,
                            'paid_amount' => (float) $inv->paid_amount,
                            'remaining_amount' => $remaining,
                            'settlement_status' => $inv->settlement_status,
                            'days_overdue' => 0,
                            'days_until_due' => (int) $daysUntil,
                        ];
                    }
                }
            }

            $items = array_values($byId);
            $truncatedByType['supplier_invoice'] = count($items) > $limit;
            foreach (array_slice($items, 0, $limit) as $item) {
                $candidates[] = $this->buildInvoiceAlertCandidate($item, 'supplier');
            }
        }

        if ($scanClient) {
            $scannedTypes[] = 'client_invoice';
            $byId = [];
            foreach ((array) ($dueSummary['client_invoices'] ?? []) as $item) {
                $byId[(int) $item['id']] = $item;
            }

            if ($dueSoonDays > 0) {
                $upcoming = ClientInvoice::with('client')
                    ->get([
                        'id', 'date', 'due_date', 'payment_delay_days', 'tracking_numbers',
                        'type_invoice', 'total_price', 'total_ttc', 'client_id',
                    ]);
                $this->settlementService->enrichClientInvoices($upcoming);
                foreach ($upcoming as $inv) {
                    if (isset($byId[$inv->id])) {
                        continue;
                    }
                    $remaining = (float) ($inv->remaining_amount ?? 0);
                    $daysUntil = $inv->days_until_due;
                    if ($remaining > 0.005 && $daysUntil !== null && $daysUntil >= 0 && $daysUntil <= $dueSoonDays) {
                        $tracking = is_array($inv->tracking_numbers) ? $inv->tracking_numbers : [];
                        $byId[$inv->id] = [
                            'id' => (int) $inv->id,
                            'type' => 'client',
                            'invoice_number' => !empty($tracking) ? implode(', ', $tracking) : ('#' . $inv->id),
                            'partner_id' => $inv->client_id ? (int) $inv->client_id : null,
                            'partner_name' => $inv->client?->name ?? '—',
                            'effective_due_date' => $inv->effective_due_date,
                            'effective_total_amount' => (float) $inv->effective_total_amount,
                            'paid_amount' => (float) $inv->paid_amount,
                            'remaining_amount' => $remaining,
                            'settlement_status' => $inv->settlement_status,
                            'days_overdue' => 0,
                            'days_until_due' => (int) $daysUntil,
                        ];
                    }
                }
            }

            $items = array_values($byId);
            $truncatedByType['client_invoice'] = count($items) > $limit;
            foreach (array_slice($items, 0, $limit) as $item) {
                $candidates[] = $this->buildInvoiceAlertCandidate($item, 'client');
            }
        }

        return [
            'candidates' => $candidates,
            'scanned_entity_types' => $scannedTypes,
            'truncated_by_type' => $truncatedByType,
        ];
    }

    /**
     * Monitor 3 (Read-Only): Inventory header/detail weight discrepancies within lookback window.
     *
     * @return array{candidates: array<int, array<string, mixed>>, scanned_entity_types: array<int, string>, truncated_by_type: array<string, bool>}
     */
    private function scanInventoryDiscrepancies(): array
    {
        $cfg = (array) config('ai_proactive.monitors.inventory_discrepancies', []);
        $lookbackDays = max(1, (int) ($cfg['lookback_days'] ?? 30));
        $thresholdPct = max(0.01, (float) ($cfg['variance_threshold_pct'] ?? 2.0));
        $thresholdKg = max(0.01, (float) ($cfg['variance_threshold_kg'] ?? 10.0));
        $limit = max(1, min(200, (int) ($cfg['limit'] ?? 50)));

        $cutoff = now()->subDays($lookbackDays)->toDateString();

        $inventories = Inventory::with(['detailInventories.warehouse:id,name'])
            ->whereDate('date', '>=', $cutoff)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $truncated = $inventories->count() > $limit;
        if ($truncated) {
            $inventories = $inventories->slice(0, $limit)->values();
        }

        $hasTheoreticalCols = Schema::hasColumn('detail_inventories', 'quantity_theoretical')
            && Schema::hasColumn('detail_inventories', 'quantity_real');

        $candidates = [];
        foreach ($inventories as $inv) {
            $details = $inv->detailInventories;
            $lineCount = $details->count();
            $headerWeight = round((float) ($inv->total_weight ?? 0), 2);
            $detailsWeightSum = round((float) $details->sum('weight'), 2);
            $headerDiffKg = round(abs($headerWeight - $detailsWeightSum), 2);

            $theoreticalDiffKg = 0.0;
            $theoreticalBase = 0.0;
            if ($hasTheoreticalCols) {
                foreach ($details as $d) {
                    $theo = (float) ($d->quantity_theoretical ?? 0);
                    $real = (float) ($d->quantity_real ?? 0);
                    $theoreticalDiffKg += abs($real - $theo);
                    $theoreticalBase += abs($theo);
                }
                $theoreticalDiffKg = round($theoreticalDiffKg, 2);
            }

            $varianceKg = max($headerDiffKg, $theoreticalDiffKg);
            $baseWeight = max($headerWeight, $detailsWeightSum, $theoreticalBase, 0.0);
            $variancePct = $baseWeight > 0
                ? round(($varianceKg / $baseWeight) * 100, 2)
                : ($varianceKg > 0 ? 100.0 : 0.0);

            if ($varianceKg <= 0 || ($varianceKg < $thresholdKg && $variancePct < $thresholdPct)) {
                continue;
            }

            $warehouseNames = $details
                ->pluck('warehouse.name')
                ->filter(static fn ($n): bool => is_string($n) && trim($n) !== '')
                ->unique()
                ->values()
                ->implode(', ');
            $warehouseLabel = $warehouseNames !== '' ? $warehouseNames : 'N/A';

            $isCritical = ($varianceKg >= ($thresholdKg * 5)) || ($variancePct >= ($thresholdPct * 3));

            $candidates[] = [
                'category' => AiProactiveAlert::CATEGORY_INVENTORY_DISCREPANCIES,
                'severity' => $isCritical ? AiProactiveAlert::SEVERITY_CRITICAL : 'warning',
                'required_permission' => 'inventory.view|inventories.view',
                'module_key' => 'inventory',
                'entity_type' => 'inventory',
                'entity_id' => (int) $inv->id,
                'route_path' => '/inventory/list',
                'title' => "Inventory discrepancy on count #{$inv->id}",
                'summary' => "Variance of {$varianceKg} kg ({$variancePct}%) across {$lineCount} line(s) in {$warehouseLabel}.",
                'title_i18n_key' => 'ai_proactive_alert_inventory_discrepancy_title',
                'summary_i18n_key' => 'ai_proactive_alert_inventory_discrepancy_summary',
                'i18n_params' => [
                    'id' => (int) $inv->id,
                    'variance_kg' => $varianceKg,
                    'variance_pct' => $variancePct,
                    'lines' => $lineCount,
                    'warehouse' => $warehouseLabel,
                ],
                'metrics' => [
                    'inventory_id' => (int) $inv->id,
                    'date' => $inv->date ? Carbon::parse($inv->date)->toDateString() : null,
                    'header_weight' => $headerWeight,
                    'details_weight_sum' => $detailsWeightSum,
                    'variance_kg' => $varianceKg,
                    'variance_pct' => $variancePct,
                    'lines_count' => $lineCount,
                    'warehouse' => $warehouseLabel,
                ],
                'recommended_action' => [
                    'kind' => 'draft_only',
                    'module' => 'inventory',
                    'action_type' => 'inventory.reconcile_draft',
                    'executable' => false,
                    'prefill' => [
                        'inventory_id' => (int) $inv->id,
                        'header_weight' => $headerWeight,
                        'details_weight_sum' => $detailsWeightSum,
                        'variance_kg' => $varianceKg,
                        'variance_pct' => $variancePct,
                        'warehouse' => $warehouseLabel,
                    ],
                ],
            ];
        }

        return [
            'candidates' => $candidates,
            'scanned_entity_types' => ['inventory'],
            'truncated_by_type' => ['inventory' => $truncated],
        ];
    }

    /**
     * Build a normalized invoice alert descriptor for either supplier or client invoices.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function buildInvoiceAlertCandidate(array $item, string $kind): array
    {
        $isSupplier = $kind === 'supplier';
        $isOverdue = ($item['settlement_status'] ?? '') === 'overdue';
        $invoiceNumber = (string) ($item['invoice_number'] ?? ('#' . $item['id']));
        $remaining = round((float) ($item['remaining_amount'] ?? 0), 2);
        $remainingFormatted = number_format($remaining, 2, '.', ' ') . ' MAD';
        $daysOverdue = (int) ($item['days_overdue'] ?? 0);
        $daysUntil = (int) ($item['days_until_due'] ?? 0);

        $title = $isOverdue
            ? "Overdue {$kind} invoice #{$invoiceNumber}"
            : "Invoice due soon ({$kind} #{$invoiceNumber})";
        $summary = $isOverdue
            ? "Outstanding balance {$remainingFormatted} is {$daysOverdue} day(s) overdue."
            : "Outstanding balance {$remainingFormatted} is due in {$daysUntil} day(s).";

        return [
            'category' => AiProactiveAlert::CATEGORY_OVERDUE_INVOICES,
            'severity' => $isOverdue ? AiProactiveAlert::SEVERITY_CRITICAL : 'warning',
            'required_permission' => $isSupplier
                ? 'supplier_invoices.view|supplier_invoices.settlement'
                : 'client_invoices.view|client_invoices.settlement|invoices.view',
            'module_key' => 'invoices',
            'entity_type' => $isSupplier ? 'supplier_invoice' : 'client_invoice',
            'entity_id' => (int) $item['id'],
            'route_path' => $isSupplier
                ? '/supplier_invoice/list_supplier_invoice'
                : '/client_invoice/list_client_invoice',
            'title' => $title,
            'summary' => $summary,
            'title_i18n_key' => $isOverdue
                ? 'ai_proactive_alert_overdue_invoice_title'
                : 'ai_proactive_alert_due_soon_invoice_title',
            'summary_i18n_key' => $isOverdue
                ? 'ai_proactive_alert_overdue_invoice_summary'
                : 'ai_proactive_alert_due_soon_invoice_summary',
            'i18n_params' => [
                'kind' => $kind,
                'tracking' => $invoiceNumber,
                'remaining' => $remainingFormatted,
                'days' => $isOverdue ? $daysOverdue : $daysUntil,
            ],
            'metrics' => [
                'invoice_id' => (int) $item['id'],
                'invoice_kind' => $kind,
                'invoice_number' => $invoiceNumber,
                'partner_id' => $item['partner_id'] ?? null,
                'partner_name' => $item['partner_name'] ?? '—',
                'effective_due_date' => $item['effective_due_date'] ?? null,
                'effective_total_amount' => (float) ($item['effective_total_amount'] ?? 0),
                'paid_amount' => (float) ($item['paid_amount'] ?? 0),
                'remaining_amount' => $remaining,
                'settlement_status' => (string) ($item['settlement_status'] ?? 'overdue'),
                'days_overdue' => $daysOverdue,
                'days_until_due' => $daysUntil,
            ],
            'recommended_action' => [
                'kind' => 'draft_only',
                'module' => 'charges',
                'action_type' => 'charges.review_settlement',
                'executable' => false,
                'prefill' => [
                    'invoice_kind' => $kind,
                    'invoice_id' => (int) $item['id'],
                    'invoice_number' => $invoiceNumber,
                    'partner_name' => $item['partner_name'] ?? '—',
                    'remaining_amount' => $remaining,
                    'due_date' => $item['effective_due_date'] ?? null,
                ],
            ],
        ];
    }

    /**
     * Broadcast alerts strictly on per-user private channels to authorized active users.
     *
     * @param array<int, array{alert: AiProactiveAlert, action: string}> $items
     */
    private function broadcastAlertsBatch(array $items): void
    {
        if (empty($items)) {
            return;
        }

        $activeUsers = User::with('role')
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $u): bool => $this->permissionGuard->canUseProactiveCenter($u))
            ->values();

        if ($activeUsers->isEmpty()) {
            return;
        }

        foreach ($items as $entry) {
            /** @var AiProactiveAlert $alert */
            $alert = $entry['alert'];
            $action = (string) $entry['action'];

            $payload = [
                'id' => (int) $alert->id,
                'alert_uuid' => (string) $alert->alert_uuid,
                'monitor_key' => (string) $alert->monitor_key,
                'category' => (string) $alert->category,
                'severity' => (string) $alert->severity,
                'module_key' => (string) $alert->module_key,
                'title' => (string) $alert->title,
                'summary' => (string) $alert->summary,
                'title_i18n_key' => $alert->title_i18n_key,
                'summary_i18n_key' => $alert->summary_i18n_key,
                'i18n_params' => is_array($alert->i18n_params) ? $alert->i18n_params : [],
                'route_path' => $alert->route_path,
                'status' => (string) $alert->status,
                'occurrence_count' => (int) $alert->occurrence_count,
                'last_detected_at' => $alert->last_detected_at?->toIso8601String(),
            ];

            foreach ($activeUsers as $user) {
                if (!$this->permissionGuard->canAccessAlert($user, $alert)) {
                    continue;
                }

                $verifiedRoute = $this->permissionGuard->resolveAuthorizedTargetRoute($user, $alert);
                $recipientPayload = array_merge($payload, [
                    'route_path' => $verifiedRoute,
                    'target_route' => $verifiedRoute,
                ]);

                try {
                    broadcast(new ModelChanged(
                        'AiProactiveAlert',
                        $action,
                        (int) $alert->id,
                        'Proactive AI Agent',
                        $recipientPayload,
                        null,
                        'ai.proactive.view',
                        ['App.Models.User.' . $user->id]
                    ));
                } catch (Throwable $e) {
                    Log::warning('[AiProactiveMonitorService] Alert broadcast failed: ' . $e->getMessage());
                }
            }
        }
    }
}
