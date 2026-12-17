<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiProactiveReport;
use App\Models\AiProactiveRun;
use App\Models\User;
use App\Services\Ai\Proactive\AiProactiveMonitorService;
use App\Services\Ai\Proactive\AiProactivePermissionGuard;
use App\Services\Ai\Proactive\AiProactiveProposalHandoffService;
use App\Services\Ai\Proactive\AiProactiveReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
                'message' => 'You do not have permission to access the Proactive AI Center.',
            ], 403);
        }

        $validated = $request->validate([
            'severity' => 'nullable|string|in:all,critical,warning,info,high,medium,low',
            'category' => 'nullable|string|max:64',
            'unread_only' => 'nullable',
            'include_dismissed' => 'nullable',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        $severity = strtolower(trim((string) ($validated['severity'] ?? 'all')));
        $category = strtolower(trim((string) ($validated['category'] ?? 'all')));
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
     * Trigger a manual read-only monitor scan (fail-closed when proactive monitoring is disabled).
     */
    public function runMonitors(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to run proactive monitors.',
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
        if (!$this->permissionGuard->canUseProactiveCenter($user)) {
            return response()->json([
                'success' => false,
                'ok' => false,
                'code' => 'permission_denied',
                'message' => 'You do not have permission to generate proactive reports.',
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
            default => $cat === $filter || $mod === $filter,
        };
    }
}
