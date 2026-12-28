<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiAlertDelivery;
use App\Models\AiChangeEvaluation;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiProactiveReport;
use App\Models\AiProactiveRun;
use App\Models\AiUserAlertPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Ai\Proactive\AiProactiveMonitorService;
use App\Services\Ai\Proactive\AiProactivePermissionGuard;
use App\Services\Ai\Proactive\AiProactiveProposalHandoffService;
use App\Services\Ai\Proactive\AiProactiveReportService;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeUnslothEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class AiProactiveController extends Controller
{
    public function __construct(
        private AiProactivePermissionGuard $permissionGuard,
        private AiProactiveMonitorService $monitorService,
        private AiProactiveReportService $reportService,
        private AiProactiveProposalHandoffService $handoffService
    ) {}

    /**
     * List permission-filtered proactive alerts, counts, guardrail status, and latest runs.
     */
    public function alerts(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'required_permission' => 'ai.proactive.view',
                'message' => 'You do not have permission to access the Proactive AI Center.',
            ], 403);
        }

        $validated = $request->validate([
            'severity' => 'nullable|string|in:all,critical,warning,info,high,medium,low',
            'category' => 'nullable|string|max:64',
            'module' => 'nullable|string|max:64',
            'operation' => 'nullable|string|max:32',
            'unread_only' => 'nullable',
            'include_dismissed' => 'nullable',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        $severity = strtolower(trim((string) ($validated['severity'] ?? 'all')));
        $category = strtolower(trim((string) ($validated['category'] ?? 'all')));
        $moduleFilter = strtolower(trim((string) ($validated['module'] ?? 'all')));
        $operationFilter = strtolower(trim((string) ($validated['operation'] ?? 'all')));
        $unreadOnly = $request->boolean('unread_only', false);
        $includeDismissed = $request->boolean('include_dismissed', false);
        $limit = (int) ($validated['limit'] ?? 50);

        $baseQuery = AiProactiveAlert::query()
            ->active()
            ->with([
                'proposal',
                'states' => static fn ($q) => $q->where('user_id', $user->id),
            ]);

        $this->permissionGuard->filterAlertsQueryForUser($baseQuery, $user);

        $allAuthorizedAlerts = $baseQuery
            ->orderByDesc('last_detected_at')
            ->orderByDesc('id')
            ->get();

        $counts = [
            'total' => 0,
            'unread' => 0,
            'critical' => 0,
            'warning' => 0,
            'info' => 0,
        ];

        $visible = [];
        foreach ($allAuthorizedAlerts as $alert) {
            /** @var AiProactiveAlert $alert */
            if (!$this->permissionGuard->canAccessAlert($user, $alert)) {
                continue;
            }

            $state = $alert->states->first();
            $isDismissed = $state?->isDismissed() ?? false;
            $isSnoozed = $state?->isSnoozed() ?? false;
            $isRead = $state?->isRead() ?? false;

            if (!$isDismissed && !$isSnoozed) {
                $counts['total']++;
                if (!$isRead) {
                    $counts['unread']++;
                }
                if (in_array($alert->severity, ['critical', 'high'], true)) {
                    $counts['critical']++;
                } elseif (in_array($alert->severity, ['warning', 'medium'], true)) {
                    $counts['warning']++;
                } else {
                    $counts['info']++;
                }
            }

            if (!$includeDismissed && ($isDismissed || $isSnoozed)) {
                continue;
            }
            if ($unreadOnly && $isRead) {
                continue;
            }
            if ($severity !== '' && $severity !== 'all' && $alert->severity !== $severity) {
                continue;
            }
            if ($category !== '' && $category !== 'all' && !$this->matchesCategoryFilter($alert, $category)) {
                continue;
            }
            if ($moduleFilter !== '' && $moduleFilter !== 'all' && strtolower((string) $alert->module_key) !== $moduleFilter) {
                continue;
            }
            if ($operationFilter !== '' && $operationFilter !== 'all') {
                $alertOp = strtolower((string) ($alert->metrics['operation'] ?? ''));
                if ($alertOp !== $operationFilter) {
                    continue;
                }
            }

            $visible[] = $this->monitorService->formatAlertForUser($alert, $user, $state);
        }

        usort($visible, static function (array $a, array $b): int {
            $rank = static fn (string $sev): int => match ($sev) {
                'critical', 'high' => 3,
                'warning', 'medium' => 2,
                default => 1,
            };
            $cmp = $rank((string) $b['severity']) <=> $rank((string) $a['severity']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) ($b['last_detected_at'] ?? ''), (string) ($a['last_detected_at'] ?? ''));
        });

        $visible = array_slice($visible, 0, $limit);

        $latestRuns = AiProactiveRun::query()
            ->orderByDesc('id')
            ->limit(10)
            ->get([
                'id',
                'run_uuid',
                'monitor_key',
                'trigger_mode',
                'status',
                'alerts_detected',
                'alerts_created',
                'alerts_deduplicated',
                'duration_ms',
                'started_at',
                'finished_at',
            ]);

        return response()->json([
            'success' => true,
            'ok' => true,
            'status' => $this->monitorService->statusSnapshot($user),
            'counts' => $counts,
            'alerts' => $visible,
            'latest_runs' => $latestRuns,
        ]);
    }

    /**
     * Deep-link alert detail endpoint: rechecks RBAC + record/warehouse scope at read time.
     * Returns 403 with zero leaked details when unauthorized/revoked.
     */
    public function showAlert(Request $request, string $alertUuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'access_denied' => true,
                'message' => 'Access denied for this operational alert.',
            ], 403);
        }

        $cleanUuid = trim($alertUuid);
        if ($cleanUuid === '') {
            return response()->json([
                'success' => false,
                'ok' => false,
                'message' => 'Proactive alert not found.',
            ], 404);
        }

        /** @var AiProactiveAlert|null $alert */
        $alert = AiProactiveAlert::query()
            ->with([
                'proposal',
                'evaluation',
                'states' => static fn ($q) => $q->where('user_id', $user->id),
                'deliveries' => static fn ($q) => $q->where('user_id', $user->id)->orderByDesc('id'),
            ])
            ->where('alert_uuid', $cleanUuid)
            ->first();

        if ($alert === null) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'message' => 'Proactive alert not found.',
            ], 404);
        }

        if (
            !$this->permissionGuard->canAccessAlert($user, $alert)
            || !$this->permissionGuard->canAccessAlertRecordScope($user, $alert)
        ) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'access_denied' => true,
                'message' => 'Access denied for this operational alert.',
            ], 403);
        }

        $formatted = $this->monitorService->formatAlertForUser($alert, $user, $alert->states->first());
        $targetRoute = $this->permissionGuard->resolveAuthorizedTargetRoute($user, $alert);
        $formatted['route_path'] = $targetRoute;
        $formatted['target_route'] = $targetRoute;

        $evaluation = null;
        if ($alert->evaluation !== null) {
            $ev = $alert->evaluation;
            $evaluation = [
                'evaluation_uuid' => (string) $ev->evaluation_uuid,
                'batch_key' => (string) $ev->batch_key,
                'module' => (string) $ev->module,
                'table_name' => (string) $ev->table_name,
                'operation' => (string) $ev->operation,
                'record_count' => (int) $ev->record_count,
                'deterministic_decision' => (string) $ev->deterministic_decision,
                'ai_invoked' => (bool) $ev->ai_invoked,
                'ai_model' => $ev->ai_model,
                'ai_verdict' => is_array($ev->ai_verdict) ? $ev->ai_verdict : null,
                'final_decision' => (string) $ev->final_decision,
                'severity' => $ev->severity,
                'latency_ms' => $ev->latency_ms !== null ? (int) $ev->latency_ms : null,
                'sanitized_payload' => is_array($ev->sanitized_payload) ? $ev->sanitized_payload : null,
                'evaluated_at' => $ev->evaluated_at?->toIso8601String(),
            ];
        }

        $deliveries = $alert->deliveries->map(static function (AiAlertDelivery $d): array {
            return [
                'id' => (int) $d->id,
                'channel' => (string) $d->channel,
                'status' => (string) $d->status,
                'skip_reason' => $d->skip_reason,
                'attempt_count' => (int) $d->attempt_count,
                'dispatched_at' => $d->dispatched_at?->toIso8601String(),
                'delivered_at' => $d->delivered_at?->toIso8601String(),
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'ok' => true,
            'alert' => $formatted,
            'target_route' => $targetRoute,
            'evaluation' => $evaluation,
            'deliveries' => $deliveries,
        ]);
    }

    /**
     * Get the authenticated user's proactive alert & Web Push delivery preferences.
     */
    public function preferences(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to access proactive alert preferences.',
            ], 403);
        }

        $pref = AiUserAlertPreference::query()->where('user_id', $user->id)->first()
            ?? AiUserAlertPreference::defaultsForUser((int) $user->id);

        return response()->json([
            'success' => true,
            'ok' => true,
            'preferences' => $this->serializePreferences($pref),
            'available_modules' => $this->availableModuleKeysForUser($user),
        ]);
    }

    /**
     * Update the authenticated user's proactive alert & Web Push delivery preferences.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to update proactive alert preferences.',
            ], 403);
        }

        $validated = $request->validate([
            'in_app_enabled' => 'sometimes|boolean',
            'push_enabled' => 'sometimes|boolean',
            'min_push_severity' => 'sometimes|string|in:info,warning,critical',
            'quiet_hours_enabled' => 'sometimes|boolean',
            'quiet_hours_start' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'quiet_hours_end' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'quiet_hours_timezone' => 'sometimes|string|timezone:all',
            'muted_modules' => 'sometimes|array',
            'muted_modules.*' => 'string|max:64',
            'muted_tables' => 'sometimes|array',
            'muted_tables.*' => 'string|max:80',
        ]);

        $existing = AiUserAlertPreference::query()->where('user_id', $user->id)->first()
            ?? AiUserAlertPreference::defaultsForUser((int) $user->id);

        $mutedModules = array_key_exists('muted_modules', $validated)
            ? array_values(array_unique(array_filter(array_map(
                static fn ($m): string => strtolower(trim((string) $m)),
                (array) $validated['muted_modules']
            ))))
            : (is_array($existing->muted_modules) ? $existing->muted_modules : []);

        $mutedTables = array_key_exists('muted_tables', $validated)
            ? array_values(array_unique(array_filter(array_map(
                static fn ($t): string => strtolower(trim((string) $t)),
                (array) $validated['muted_tables']
            ))))
            : (is_array($existing->muted_tables) ? $existing->muted_tables : []);

        $pref = AiUserAlertPreference::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'in_app_enabled' => array_key_exists('in_app_enabled', $validated)
                    ? (bool) $validated['in_app_enabled']
                    : (bool) $existing->in_app_enabled,
                'push_enabled' => array_key_exists('push_enabled', $validated)
                    ? (bool) $validated['push_enabled']
                    : (bool) $existing->push_enabled,
                'min_push_severity' => $validated['min_push_severity'] ?? ($existing->min_push_severity ?: AiUserAlertPreference::SEVERITY_WARNING),
                'quiet_hours_enabled' => array_key_exists('quiet_hours_enabled', $validated)
                    ? (bool) $validated['quiet_hours_enabled']
                    : (bool) $existing->quiet_hours_enabled,
                'quiet_hours_start' => array_key_exists('quiet_hours_start', $validated)
                    ? $validated['quiet_hours_start']
                    : $existing->quiet_hours_start,
                'quiet_hours_end' => array_key_exists('quiet_hours_end', $validated)
                    ? $validated['quiet_hours_end']
                    : $existing->quiet_hours_end,
                'quiet_hours_timezone' => $validated['quiet_hours_timezone'] ?? ($existing->quiet_hours_timezone ?: 'Africa/Casablanca'),
                'muted_modules' => $mutedModules,
                'muted_tables' => $mutedTables,
            ]
        );

        return response()->json([
            'success' => true,
            'ok' => true,
            'message' => 'Alert and push preferences saved.',
            'preferences' => $this->serializePreferences($pref),
            'available_modules' => $this->availableModuleKeysForUser($user),
            'snackbar' => [
                'show' => true,
                'title' => 'Alert Preferences Updated',
                'subtitle' => 'Notification & Web Push rules saved.',
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-bell-cog-outline',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Stage 6 observability endpoint: circuit breaker, push subscription counts,
     * 24h delivery summary, and permission-filtered recent change evaluations.
     */
    public function observability(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to view proactive observability.',
            ], 403);
        }

        $hasDiagnosticAccess = $this->permissionGuard->hasExplicitPermissionOrAny($user, [
            'settings.manage',
            'users.manage',
            'ai.mutations.view_audit',
        ]);
        $snapshot = $this->monitorService->buildStage6ObservabilitySnapshot($user);

        $registry = app(AiChangeModuleRegistry::class);
        $recentEvaluations = [];

        try {
            if (Schema::hasTable('ai_change_evaluations')) {
                $rows = AiChangeEvaluation::query()
                    ->orderByDesc('evaluated_at')
                    ->orderByDesc('id')
                    ->limit(100)
                    ->get();

                foreach ($rows as $ev) {
                    if (!$this->canUserViewEvaluation($user, $ev, $registry)) {
                        continue;
                    }

                    $recentEvaluations[] = [
                        'id' => (int) $ev->id,
                        'evaluation_uuid' => (string) $ev->evaluation_uuid,
                        'batch_key' => (string) $ev->batch_key,
                        'module' => (string) $ev->module,
                        'table_name' => (string) $ev->table_name,
                        'operation' => (string) $ev->operation,
                        'record_count' => (int) $ev->record_count,
                        'deterministic_decision' => (string) $ev->deterministic_decision,
                        'ai_invoked' => (bool) $ev->ai_invoked,
                        'ai_model' => $ev->ai_model,
                        'final_decision' => (string) $ev->final_decision,
                        'severity' => $ev->severity,
                        'latency_ms' => $ev->latency_ms !== null ? (int) $ev->latency_ms : null,
                        'ai_proactive_alert_id' => $ev->ai_proactive_alert_id !== null ? (int) $ev->ai_proactive_alert_id : null,
                        'evaluated_at' => ($ev->evaluated_at ?? $ev->created_at)?->toIso8601String(),
                    ];

                    if (count($recentEvaluations) >= 25) {
                        break;
                    }
                }
            }
        } catch (Throwable) {
            $recentEvaluations = [];
        }

        $userPushDevicesCount = 0;
        $userRecentDeliveries = [];
        $emptyDeliverySummary = [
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
        $userDeliverySummary24h = $hasDiagnosticAccess ? $snapshot['delivery_stats_24h'] : $emptyDeliverySummary;

        try {
            if (Schema::hasTable('push_subscriptions')) {
                $userPushDevicesCount = (int) PushSubscription::query()
                    ->where('user_id', $user->id)
                    ->count();
            }

            if (Schema::hasTable('ai_alert_deliveries')) {
                $userDeliveries = AiAlertDelivery::query()
                    ->with('alert:id,alert_uuid,module_key,severity')
                    ->where('user_id', $user->id)
                    ->orderByDesc('id')
                    ->limit(15)
                    ->get();

                $userRecentDeliveries = $userDeliveries->map(static function (AiAlertDelivery $d): array {
                    return [
                        'id' => (int) $d->id,
                        'alert_uuid' => $d->alert?->alert_uuid,
                        'module_key' => $d->alert?->module_key,
                        'severity' => $d->alert?->severity,
                        'channel' => (string) $d->channel,
                        'status' => (string) $d->status,
                        'skip_reason' => $d->skip_reason,
                        'attempt_count' => (int) $d->attempt_count,
                        'dispatched_at' => $d->dispatched_at?->toIso8601String(),
                        'delivered_at' => $d->delivered_at?->toIso8601String(),
                    ];
                })->values()->all();

                if (!$hasDiagnosticAccess) {
                    $userDeliverySummary24h = [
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
                    $rows = AiAlertDelivery::query()
                        ->where('user_id', $user->id)
                        ->where('created_at', '>=', now()->subHours(24))
                        ->selectRaw('channel, status, COUNT(*) as cnt')
                        ->groupBy('channel', 'status')
                        ->get();

                    foreach ($rows as $row) {
                        $channel = (string) $row->channel;
                        $status = (string) $row->status;
                        $cnt = (int) $row->cnt;
                        $userDeliverySummary24h['total'] += $cnt;
                        if ($channel === AiAlertDelivery::CHANNEL_REVERB && $status === AiAlertDelivery::STATUS_SENT) {
                            $userDeliverySummary24h['reverb_sent'] += $cnt;
                        } elseif ($channel === AiAlertDelivery::CHANNEL_WEB_PUSH && $status === AiAlertDelivery::STATUS_SENT) {
                            $userDeliverySummary24h['web_push_sent'] += $cnt;
                        } elseif ($channel === AiAlertDelivery::CHANNEL_WEB_PUSH && $status === AiAlertDelivery::STATUS_FAILED) {
                            $userDeliverySummary24h['web_push_failed'] += $cnt;
                        } elseif ($channel === AiAlertDelivery::CHANNEL_WEB_PUSH && $status === AiAlertDelivery::STATUS_EXPIRED) {
                            $userDeliverySummary24h['web_push_expired'] += $cnt;
                        } elseif (array_key_exists($status, $userDeliverySummary24h)) {
                            $userDeliverySummary24h[$status] += $cnt;
                        }
                    }
                }
            }
        } catch (Throwable) {
            // Keep safe defaults
        }

        $lastEvaluation = $recentEvaluations[0] ?? null;
        $lastEvaluationAt = $lastEvaluation['evaluated_at'] ?? null;

        $circuitBreaker = $snapshot['circuit_breaker'];
        if (!$hasDiagnosticAccess) {
            $circuitBreaker['last_error'] = null;
        }

        return response()->json([
            'success' => true,
            'ok' => true,
            'change_intelligence_enabled' => $snapshot['change_intelligence_enabled'],
            'change_ai_enabled' => $snapshot['change_ai_enabled'],
            'web_push_enabled' => $snapshot['web_push_enabled'],
            'circuit_breaker' => $circuitBreaker,
            'active_push_devices_count' => $snapshot['push_subscribers_count'],
            'users_with_push_count' => $snapshot['users_with_push_count'],
            'user_push_devices_count' => $userPushDevicesCount,
            'last_evaluation_at' => $lastEvaluationAt,
            'last_change_evaluation' => $lastEvaluation,
            'delivery_summary_24h' => $userDeliverySummary24h,
            'recent_evaluations_summary' => $hasDiagnosticAccess ? $snapshot['recent_evaluations_summary'] : [
                'total' => count($recentEvaluations),
            ],
            'user_recent_deliveries' => $userRecentDeliveries,
            'recent_evaluations' => $recentEvaluations,
        ]);
    }

    /**
     * Trigger a manual read-only monitor scan (fail-closed when proactive monitoring is disabled).
     */
    public function runMonitors(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canRunProactive($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'required_permission' => 'ai.proactive.run',
                'message' => 'You do not have explicit permission (ai.proactive.view and ai.proactive.run) to run proactive monitors.',
            ], 403);
        }

        $validated = $request->validate([
            'monitor_key' => 'nullable|string|in:all,low_spare_parts,overdue_invoices,inventory_discrepancies',
            'monitor' => 'nullable|string|in:all,low_spare_parts,overdue_invoices,inventory_discrepancies',
            'force' => 'nullable|boolean',
        ]);

        $monitorKey = (string) ($validated['monitor_key'] ?? $validated['monitor'] ?? 'all');
        $force = (bool) ($validated['force'] ?? false);

        $gate = $this->monitorService->isRuntimeAllowed();
        $run = $this->monitorService->run(
            $monitorKey,
            AiProactiveRun::TRIGGER_MANUAL,
            $user,
            $force
        );

        if (!$gate['allowed'] || $run->status === 'skipped_disabled') {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'proactive_disabled',
                'message' => $gate['reason'],
                'status' => $this->monitorService->statusSnapshot($user),
                'run' => $run,
            ], 403);
        }

        return response()->json([
            'success' => true,
            'ok' => true,
            'run' => $run,
            'alerts_detected' => (int) $run->alerts_detected,
            'alerts_created' => (int) $run->alerts_created,
            'alerts_deduplicated' => (int) $run->alerts_deduplicated,
            'snackbar' => [
                'show' => true,
                'title' => 'Proactive Monitor Scan Complete',
                'subtitle' => "{$run->alerts_detected} detected · {$run->alerts_created} new · {$run->alerts_deduplicated} deduplicated",
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-radar',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Mark a proactive alert as read (or unread) for the current user and audit the state change.
     */
    public function markRead(Request $request, AiProactiveAlert $alert): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canAccessAlert($user, $alert)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to access this alert.',
            ], 403);
        }

        $validated = $request->validate([
            'unread' => 'nullable|boolean',
            'read' => 'nullable|boolean',
        ]);

        $markUnread = !empty($validated['unread'])
            || (array_key_exists('read', $validated) && $validated['read'] === false);

        $readAt = $markUnread ? null : now();

        $state = AiProactiveAlertState::query()->updateOrCreate(
            [
                'alert_id' => $alert->id,
                'user_id' => $user->id,
            ],
            [
                'read_at' => $readAt,
            ]
        );

        $auditAction = $markUnread ? 'alert_marked_unread' : 'alert_marked_read';
        $this->monitorService->createStateAudit($user, $alert, $auditAction, [
            'read_at' => $readAt?->toIso8601String(),
        ]);

        $this->monitorService->broadcastAlertStateToUser($user, $alert, $markUnread ? 'unread' : 'read', [
            'read_at' => $readAt?->toIso8601String(),
        ]);

        return response()->json([
            'success' => true,
            'ok' => true,
            'alert' => $this->monitorService->formatAlertForUser($alert, $user, $state),
            'state' => $state,
            'snackbar' => [
                'show' => true,
                'title' => $markUnread ? 'Alert Marked Unread' : 'Alert Marked Read',
                'subtitle' => $alert->title,
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-check-circle-outline',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Dismiss or snooze a proactive alert for the current user and audit the action.
     */
    public function dismiss(Request $request, AiProactiveAlert $alert): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canAccessAlert($user, $alert)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to access this alert.',
            ], 403);
        }

        $validated = $request->validate([
            'snooze_hours' => 'nullable|integer|min:1|max:168',
            'note' => 'nullable|string|max:255',
        ]);

        $snoozeHours = isset($validated['snooze_hours']) ? (int) $validated['snooze_hours'] : null;
        $note = isset($validated['note']) && trim((string) $validated['note']) !== ''
            ? trim((string) $validated['note'])
            : null;

        $existingState = AiProactiveAlertState::query()
            ->where('alert_id', $alert->id)
            ->where('user_id', $user->id)
            ->first();

        $now = now();
        $updates = [
            'read_at' => $existingState?->read_at ?? $now,
        ];

        if ($snoozeHours !== null && $snoozeHours > 0) {
            $updates['snoozed_until'] = $now->copy()->addHours($snoozeHours);
            if ($note !== null) {
                $updates['action_note'] = $note;
            }
        } else {
            $updates['dismissed_at'] = $now;
            if ($note !== null) {
                $updates['action_note'] = $note;
            }
        }

        $state = AiProactiveAlertState::query()->updateOrCreate(
            [
                'alert_id' => $alert->id,
                'user_id' => $user->id,
            ],
            $updates
        );

        $isSnooze = $snoozeHours !== null && $snoozeHours > 0;
        $this->monitorService->createStateAudit(
            $user,
            $alert,
            $isSnooze ? 'alert_snoozed' : 'alert_dismissed',
            [
                'snooze_hours' => $snoozeHours,
                'snoozed_until' => $state->snoozed_until?->toIso8601String(),
                'dismissed_at' => $state->dismissed_at?->toIso8601String(),
            ]
        );

        $this->monitorService->broadcastAlertStateToUser($user, $alert, $isSnooze ? 'snoozed' : 'dismissed', [
            'snoozed_until' => $state->snoozed_until?->toIso8601String(),
            'dismissed_at' => $state->dismissed_at?->toIso8601String(),
        ]);

        return response()->json([
            'success' => true,
            'ok' => true,
            'alert' => $this->monitorService->formatAlertForUser($alert, $user, $state),
            'state' => $state,
            'snackbar' => [
                'show' => true,
                'title' => $isSnooze ? "Alert Snoozed ({$snoozeHours}h)" : 'Alert Dismissed',
                'subtitle' => $alert->title,
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => $isSnooze ? 'mdi-bell-sleep-outline' : 'mdi-bell-off-outline',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Stage a mutation proposal (never confirming/executing) in the existing Stage 4A-4C workflow.
     */
    public function prepareProposal(Request $request, AiProactiveAlert $alert): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canAccessAlert($user, $alert)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to access this alert.',
            ], 403);
        }

        $validated = $request->validate([
            'quantity' => 'nullable|numeric|gt:0',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        $result = $this->handoffService->prepareForAlert($user, $alert, $request, $validated);
        $ok = !empty($result['ok']);
        $statusCode = (int) ($result['status'] ?? ($ok ? 201 : 403));

        $payload = array_merge(['success' => $ok], $result);
        if ($ok && !empty($result['proposal'])) {
            $payload['snackbar'] = [
                'show' => true,
                'title' => !empty($result['proposal']['executable'])
                    ? 'Mutation Proposal Staged (Confirmation Required)'
                    : 'Advisory Draft Staged (Non-Executable)',
                'subtitle' => $alert->title,
                'proposal_uuid' => $result['proposal']['uuid'] ?? null,
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-shield-check-outline',
                'timestamp' => now()->toIso8601String(),
            ];
        }

        return response()->json($payload, $statusCode);
    }

    /**
     * List daily proactive summary reports strictly filtered to the user's module permissions.
     */
    public function reports(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to view proactive reports.',
            ], 403);
        }

        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:60',
        ]);
        $limit = (int) ($validated['limit'] ?? 15);

        $rows = AiProactiveReport::query()
            ->orderByDesc('report_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $filtered = $rows
            ->map(fn (AiProactiveReport $report): array => $this->permissionGuard->filterReportForUser($report, $user))
            ->values();

        return response()->json([
            'success' => true,
            'ok' => true,
            'status' => $this->monitorService->statusSnapshot($user),
            'reports' => $filtered,
        ]);
    }

    /**
     * Generate (or refresh) the read-only daily ERP summary report.
     */
    public function generateDailyReport(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canRunProactive($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'required_permission' => 'ai.proactive.run',
                'message' => 'You do not have explicit permission (ai.proactive.view and ai.proactive.run) to generate proactive reports.',
            ], 403);
        }

        $validated = $request->validate([
            'date' => 'nullable|date',
            'force' => 'nullable|boolean',
        ]);

        try {
            $report = $this->reportService->generateDailySummary(
                $user,
                $validated['date'] ?? null,
                (bool) ($validated['force'] ?? false)
            );
        } catch (HttpException $e) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'proactive_disabled',
                'message' => $e->getMessage(),
                'status' => $this->monitorService->statusSnapshot($user),
            ], 403);
        }

        $filtered = $this->permissionGuard->filterReportForUser($report, $user);

        return response()->json([
            'success' => true,
            'ok' => true,
            'report' => $filtered,
            'snackbar' => [
                'show' => true,
                'title' => 'Daily Operations Digest Ready',
                'subtitle' => $filtered['title'] ?? '',
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-file-chart-outline',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Export a permission-filtered daily report in JSON, Markdown, or CSV.
     */
    public function exportReport(Request $request, AiProactiveReport $report): Response|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to export proactive reports.',
            ], 403);
        }

        $validated = $request->validate([
            'format' => 'nullable|string|in:json,markdown,md,csv',
        ]);

        $format = (string) ($validated['format'] ?? 'json');
        $exported = $this->reportService->exportReport($report, $user, $format);

        return response($exported['content'], 200, [
            'Content-Type' => $exported['mime'],
            'Content-Disposition' => 'attachment; filename="' . $exported['filename'] . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function matchesCategoryFilter(AiProactiveAlert $alert, string $filter): bool
    {
        $cat = strtolower((string) $alert->category);
        $mod = strtolower((string) $alert->module_key);

        return match ($filter) {
            'spare_parts', 'low_spare_parts' => $cat === AiProactiveAlert::CATEGORY_LOW_SPARE_PARTS || $mod === 'spare_parts',
            'invoices', 'overdue_invoices' => $cat === AiProactiveAlert::CATEGORY_OVERDUE_INVOICES || $mod === 'invoices',
            'inventory', 'inventory_discrepancies' => $cat === AiProactiveAlert::CATEGORY_INVENTORY_DISCREPANCIES || $mod === 'inventory',
            'change_intelligence' => $cat === AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
            default => $cat === $filter || $mod === $filter,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePreferences(AiUserAlertPreference $pref): array
    {
        return [
            'user_id' => (int) $pref->user_id,
            'in_app_enabled' => (bool) $pref->in_app_enabled,
            'push_enabled' => (bool) $pref->push_enabled,
            'min_push_severity' => (string) ($pref->min_push_severity ?: AiUserAlertPreference::SEVERITY_WARNING),
            'quiet_hours_enabled' => (bool) $pref->quiet_hours_enabled,
            'quiet_hours_start' => $pref->quiet_hours_start,
            'quiet_hours_end' => $pref->quiet_hours_end,
            'quiet_hours_timezone' => (string) ($pref->quiet_hours_timezone ?: 'Africa/Casablanca'),
            'muted_modules' => is_array($pref->muted_modules) ? array_values($pref->muted_modules) : [],
            'muted_tables' => is_array($pref->muted_tables) ? array_values($pref->muted_tables) : [],
            'updated_at' => $pref->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function availableModuleKeysForUser(User $user): array
    {
        $registry = app(AiChangeModuleRegistry::class);
        $modules = [];

        foreach ($registry->all() as $meta) {
            $mod = (string) ($meta['module'] ?? '');
            if ($mod === '') {
                continue;
            }
            $perms = array_values((array) ($meta['permissions'] ?? []));
            if (!empty($perms) && $this->permissionGuard->hasExplicitPermissionOrAny($user, $perms)) {
                $modules[$mod] = true;
            }
        }

        $keys = array_keys($modules);
        sort($keys);

        return $keys;
    }

    private function canUserViewEvaluation(User $user, AiChangeEvaluation $ev, AiChangeModuleRegistry $registry): bool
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
}
