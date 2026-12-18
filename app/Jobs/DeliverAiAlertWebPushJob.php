<?php

namespace App\Jobs;

use App\Models\AiAlertDelivery;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiUserAlertPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Ai\Proactive\AiProactivePermissionGuard;
use App\Services\WebPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Independent Web Push delivery job for Change Intelligence alerts (Stage 6).
 *
 * Enforces:
 *  - Runtime & production gates
 *  - Per-user push preferences (enabled, min severity, quiet hours, muted module/table)
 *  - Alert read/dismiss/snooze suppression
 *  - Domain-service push deduplication (prevents double push with legacy callers)
 *  - Strictly generic lock-screen-safe payloads (zero PII/amounts/diffs)
 *  - Per-subscription idempotency & automatic cleanup of expired endpoints (404/410)
 */
class DeliverAiAlertWebPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public int $timeout = 60;

    public function __construct(
        public int $alertId
    ) {}

    public function handle(
        AiProactivePermissionGuard $permissionGuard,
        WebPushService $webPushService
    ): void {
        if (!$this->isRuntimeAllowed()) {
            return;
        }

        $alert = AiProactiveAlert::find($this->alertId);
        if ($alert === null || $alert->status !== AiProactiveAlert::STATUS_ACTIVE) {
            return;
        }

        $metrics = is_array($alert->metrics) ? $alert->metrics : [];
        $actorUserId = isset($metrics['actor_user_id']) && is_numeric($metrics['actor_user_id'])
            ? (int) $metrics['actor_user_id']
            : null;

        $recipients = $this->resolveRecipients($permissionGuard, $alert, $actorUserId);
        if ($recipients->isEmpty()) {
            return;
        }

        $recipientIds = $recipients->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $prefsByUser = AiUserAlertPreference::query()
            ->whereIn('user_id', $recipientIds)
            ->get()
            ->keyBy('user_id');

        $statesByUser = AiProactiveAlertState::query()
            ->where('alert_id', $alert->id)
            ->whereIn('user_id', $recipientIds)
            ->get()
            ->keyBy('user_id');

        $subsByUser = PushSubscription::query()
            ->whereIn('user_id', $recipientIds)
            ->get()
            ->groupBy('user_id');

        $module = (string) ($metrics['module'] ?? $alert->module_key);
        $tableName = (string) ($metrics['table_name'] ?? '');
        $dedupKey = (string) ($metrics['dedup_key'] ?? $alert->fingerprint);
        $dedupWindow = max(0, (int) config('ai_proactive.web_push.domain_dedup_window_seconds', 45));

        foreach ($recipients as $user) {
            /** @var User $user */
            if ($actorUserId !== null && (int) $user->id === $actorUserId) {
                continue;
            }
            if (!$permissionGuard->canAccessAlert($user, $alert)) {
                continue;
            }

            /** @var AiUserAlertPreference $pref */
            $pref = $prefsByUser->get($user->id) ?? AiUserAlertPreference::defaultsForUser((int) $user->id);

            if (!$pref->push_enabled) {
                $this->recordUserSkip($alert->id, $user->id, AiAlertDelivery::STATUS_SKIPPED_PREF, 'push_disabled');
                continue;
            }

            if (!$pref->isSeverityAllowedForPush((string) $alert->severity)) {
                $this->recordUserSkip($alert->id, $user->id, AiAlertDelivery::STATUS_SKIPPED_PREF, 'below_min_severity');
                continue;
            }

            if ($pref->isModuleMuted($module) || ($tableName !== '' && $pref->isTableMuted($tableName))) {
                $this->recordUserSkip($alert->id, $user->id, AiAlertDelivery::STATUS_SKIPPED_PREF, 'muted_scope');
                continue;
            }

            if ($pref->isInQuietHours()) {
                $this->recordUserSkip($alert->id, $user->id, AiAlertDelivery::STATUS_SKIPPED_QUIET, 'quiet_hours');
                continue;
            }

            /** @var AiProactiveAlertState|null $state */
            $state = $statesByUser->get($user->id);
            if ($state !== null && ($state->isRead() || $state->isDismissed() || $state->isSnoozed())) {
                $this->recordUserSkip($alert->id, $user->id, AiAlertDelivery::STATUS_SKIPPED_READ, 'alert_state_suppressed');
                continue;
            }

            if ($dedupWindow > 0 && $this->wasRecentlyPushedByDomain($webPushService, (int) $user->id, $alert, $dedupKey, $dedupWindow)) {
                $this->recordUserSkip($alert->id, $user->id, AiAlertDelivery::STATUS_SKIPPED_DEDUP, 'recent_domain_push');
                continue;
            }

            /** @var Collection<int, PushSubscription> $userSubs */
            $userSubs = $subsByUser->get($user->id, collect());
            if ($userSubs->isEmpty()) {
                $hasPriorPushDelivery = AiAlertDelivery::query()
                    ->where('ai_proactive_alert_id', $alert->id)
                    ->where('user_id', $user->id)
                    ->where('channel', AiAlertDelivery::CHANNEL_WEB_PUSH)
                    ->exists();
                if (!$hasPriorPushDelivery) {
                    $this->recordUserSkip($alert->id, $user->id, AiAlertDelivery::STATUS_SKIPPED_PREF, 'no_subscriptions');
                }
                continue;
            }

            $pendingSubs = collect();
            $deliveriesBySubId = [];

            foreach ($userSubs as $sub) {
                $idempotencyKey = "web_push:{$alert->id}:sub:{$sub->id}";
                $delivery = AiAlertDelivery::firstOrCreate(
                    ['idempotency_key' => $idempotencyKey],
                    [
                        'ai_proactive_alert_id' => $alert->id,
                        'user_id' => $user->id,
                        'push_subscription_id' => $sub->id,
                        'channel' => AiAlertDelivery::CHANNEL_WEB_PUSH,
                        'status' => AiAlertDelivery::STATUS_QUEUED,
                        'attempt_count' => 0,
                        'dispatched_at' => now(),
                    ]
                );

                if (in_array($delivery->status, [AiAlertDelivery::STATUS_SENT, AiAlertDelivery::STATUS_EXPIRED], true)
                    || str_starts_with((string) $delivery->status, 'skipped_')) {
                    continue;
                }

                $pendingSubs->push($sub);
                $deliveriesBySubId[(int) $sub->id] = $delivery;
            }

            if ($pendingSubs->isEmpty()) {
                continue;
            }

            // Re-check actor exclusion + fresh explicit permissions/scope immediately before Web Push dispatch
            if (($actorUserId !== null && (int) $user->id === $actorUserId)
                || !$permissionGuard->canAccessAlert($user, $alert)) {
                foreach ($deliveriesBySubId as $delivery) {
                    $delivery->update([
                        'status' => AiAlertDelivery::STATUS_SKIPPED_PREF,
                        'skip_reason' => 'permission_revoked',
                    ]);
                }
                continue;
            }

            $locale = is_string($user->locale ?? null) && $user->locale !== '' ? (string) $user->locale : 'en';
            $payload = $this->buildGenericPayload($webPushService, $alert, $locale);

            try {
                $report = $this->sendWithReport($webPushService, $pendingSubs, $payload);
            } catch (Throwable $e) {
                foreach ($deliveriesBySubId as $delivery) {
                    $delivery->update([
                        'status' => AiAlertDelivery::STATUS_FAILED,
                        'attempt_count' => (int) $delivery->attempt_count + 1,
                        'error_message' => Str::limit($e->getMessage(), 480, '…'),
                    ]);
                }
                Log::warning("[DeliverAiAlertWebPushJob] WebPush send failed for alert #{$alert->id}, user #{$user->id}: " . $e->getMessage());
                continue;
            }

            $sentIds = array_map('intval', (array) ($report['sent_ids'] ?? []));
            $expiredIds = array_map('intval', (array) ($report['expired_ids'] ?? []));
            $failedEntries = (array) ($report['failed'] ?? []);
            $failedMap = $this->normalizeFailedMap($failedEntries);

            foreach ($sentIds as $subId) {
                if (isset($deliveriesBySubId[$subId])) {
                    $d = $deliveriesBySubId[$subId];
                    $d->update([
                        'status' => AiAlertDelivery::STATUS_SENT,
                        'attempt_count' => (int) $d->attempt_count + 1,
                        'error_message' => null,
                        'delivered_at' => now(),
                    ]);
                }
            }

            foreach ($expiredIds as $subId) {
                if (isset($deliveriesBySubId[$subId])) {
                    $d = $deliveriesBySubId[$subId];
                    $d->update([
                        'status' => AiAlertDelivery::STATUS_EXPIRED,
                        'attempt_count' => (int) $d->attempt_count + 1,
                        'error_message' => 'Push subscription expired (404/410).',
                    ]);
                }
            }

            if (!empty($expiredIds)) {
                PushSubscription::whereIn('id', $expiredIds)->delete();
            }

            foreach ($deliveriesBySubId as $subId => $d) {
                if (in_array($subId, $sentIds, true) || in_array($subId, $expiredIds, true)) {
                    continue;
                }
                if (isset($failedMap[$subId]) || count($failedEntries) > 0) {
                    $errMsg = $failedMap[$subId] ?? 'Web Push delivery failed.';
                    $d->update([
                        'status' => AiAlertDelivery::STATUS_FAILED,
                        'attempt_count' => (int) $d->attempt_count + 1,
                        'error_message' => Str::limit((string) $errMsg, 480, '…'),
                    ]);
                }
            }
        }
    }

    private function isRuntimeAllowed(): bool
    {
        if (app()->environment('production') && !(bool) config('ai_proactive.allow_in_production', false)) {
            return false;
        }

        return (bool) config('ai_proactive.enabled', false)
            && (bool) config('ai_proactive.web_push.enabled', false);
    }

    private function resolveRecipients(
        AiProactivePermissionGuard $permissionGuard,
        AiProactiveAlert $alert,
        ?int $actorUserId
    ): Collection {
        if (method_exists($permissionGuard, 'resolveEligibleRecipientsForAlert')) {
            return $permissionGuard->resolveEligibleRecipientsForAlert($alert, $actorUserId);
        }

        $query = User::with('role')->where('is_active', true);
        if ($actorUserId !== null) {
            $query->where('id', '!=', $actorUserId);
        }

        return $query->get()
            ->filter(static fn (User $u): bool => $permissionGuard->canAccessAlert($u, $alert))
            ->values();
    }

    private function recordUserSkip(int $alertId, int $userId, string $status, string $reason): void
    {
        $idempotencyKey = "web_push:{$alertId}:user:{$userId}";

        $delivery = AiAlertDelivery::firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'ai_proactive_alert_id' => $alertId,
                'user_id' => $userId,
                'push_subscription_id' => null,
                'channel' => AiAlertDelivery::CHANNEL_WEB_PUSH,
                'status' => $status,
                'skip_reason' => Str::limit($reason, 120, ''),
                'attempt_count' => 0,
                'dispatched_at' => now(),
            ]
        );

        if ($delivery->status !== $status || $delivery->skip_reason !== $reason) {
            $delivery->update([
                'status' => $status,
                'skip_reason' => Str::limit($reason, 120, ''),
            ]);
        }
    }

    private function wasRecentlyPushedByDomain(
        WebPushService $webPushService,
        int $userId,
        AiProactiveAlert $alert,
        string $dedupKey,
        int $windowSeconds
    ): bool {
        if (method_exists($webPushService, 'wasAlertRecentlyPushedByDomain')) {
            return (bool) $webPushService->wasAlertRecentlyPushedByDomain($userId, $alert, $windowSeconds);
        }

        if (method_exists($webPushService, 'wasRecentlyPushedByDomain') && $dedupKey !== '') {
            return (bool) $webPushService->wasRecentlyPushedByDomain($userId, $dedupKey, $windowSeconds);
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGenericPayload(WebPushService $webPushService, AiProactiveAlert $alert, string $locale): array
    {
        if (method_exists($webPushService, 'buildGenericAiAlertPayload')) {
            return $webPushService->buildGenericAiAlertPayload($alert, $locale);
        }

        // Strict lock-screen-safe fallback (zero sensitive amounts/names/diffs)
        $isCritical = $alert->severity === AiProactiveAlert::SEVERITY_CRITICAL;
        $isWarning = in_array($alert->severity, [AiProactiveAlert::SEVERITY_WARNING, AiProactiveAlert::SEVERITY_HIGH, AiProactiveAlert::SEVERITY_MEDIUM], true);

        $title = $isCritical
            ? 'Jupiter Critical Alert'
            : ($isWarning ? 'Jupiter Operations Alert' : 'Jupiter Activity Update');
        $body = $isCritical
            ? 'A critical operational change requires your immediate review. Open Jupiter ERP to inspect details.'
            : ($isWarning
                ? 'A high-priority operational update requires your attention. Open Jupiter ERP to review details.'
                : 'A new operational update is available in your Alert Center. Open Jupiter ERP to view.');

        $param = (string) config('ai_proactive.web_push.click_through_param', 'ai_alert');

        return [
            'title' => $title,
            'body' => $body,
            'icon' => '/pwa-192x192.png',
            'badge' => '/favicon.ico',
            'tag' => "ai-alert-{$alert->alert_uuid}",
            'renotify' => true,
            'requireInteraction' => $isCritical,
            'data' => [
                'type' => 'ai_change_alert',
                'alert_uuid' => (string) $alert->alert_uuid,
                'severity' => (string) $alert->severity,
                'url' => "/?{$param}={$alert->alert_uuid}",
            ],
        ];
    }

    /**
     * @param Collection<int, PushSubscription> $subscriptions
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sendWithReport(WebPushService $webPushService, Collection $subscriptions, array $payload): array
    {
        if (method_exists($webPushService, 'sendToSubscriptionsWithReport')) {
            return $webPushService->sendToSubscriptionsWithReport($subscriptions, $payload);
        }

        // Fallback if WebPushService helper is not yet available
        $sentIds = [];
        $failed = [];
        foreach ($subscriptions as $sub) {
            $count = $webPushService->sendToUser((int) $sub->user_id, $payload);
            if ($count > 0) {
                $sentIds[] = (int) $sub->id;
            } else {
                $failed[] = ['id' => (int) $sub->id, 'reason' => 'WebPush fallback send returned 0'];
            }
            break;
        }

        return [
            'sent_ids' => $sentIds,
            'failed' => $failed,
            'expired_ids' => [],
            'sent_count' => count($sentIds),
            'failed_count' => count($failed),
        ];
    }

    /**
     * @param array<int|string, mixed> $failedEntries
     * @return array<int, string>
     */
    private function normalizeFailedMap(array $failedEntries): array
    {
        $map = [];
        foreach ($failedEntries as $key => $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $map[(int) $entry['id']] = (string) ($entry['reason'] ?? $entry['error'] ?? 'Push failed');
            } elseif (is_int($key)) {
                $map[$key] = is_string($entry) ? $entry : 'Push failed';
            }
        }

        return $map;
    }
}
