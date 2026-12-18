<?php

namespace App\Jobs;

use App\Events\ModelChanged;
use App\Models\AiAlertDelivery;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiUserAlertPreference;
use App\Models\User;
use App\Services\Ai\Proactive\AiProactivePermissionGuard;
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
 * Independent Reverb in-app delivery job for Change Intelligence alerts (Stage 6).
 *
 * Broadcasts strictly on each authorized recipient's private channel
 * (`App.Models.User.{id}`) with idempotency tracking in `ai_alert_deliveries`.
 */
class DeliverAiAlertReverbJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 15];

    public int $timeout = 30;

    public function __construct(
        public int $alertId
    ) {}

    public function handle(AiProactivePermissionGuard $permissionGuard): void
    {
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

        $module = (string) ($metrics['module'] ?? $alert->module_key);
        $tableName = (string) ($metrics['table_name'] ?? '');

        $basePayload = [
            'id' => (int) $alert->id,
            'alert_uuid' => (string) $alert->alert_uuid,
            'monitor_key' => (string) $alert->monitor_key,
            'category' => (string) $alert->category,
            'severity' => (string) $alert->severity,
            'module_key' => (string) $alert->module_key,
            'module' => $module,
            'table_name' => $tableName,
            'operation' => (string) ($metrics['operation'] ?? ''),
            'record_count' => (int) ($metrics['record_count'] ?? 1),
            'title' => (string) $alert->title,
            'summary' => (string) $alert->summary,
            'route_path' => null,
            'target_route' => null,
            'status' => (string) $alert->status,
            'occurrence_count' => (int) $alert->occurrence_count,
            'created_at' => $alert->created_at?->toIso8601String() ?? now()->toIso8601String(),
            'last_detected_at' => $alert->last_detected_at?->toIso8601String(),
        ];

        foreach ($recipients as $user) {
            /** @var User $user */
            if ($actorUserId !== null && (int) $user->id === $actorUserId) {
                continue;
            }
            if (!$permissionGuard->canAccessAlert($user, $alert)) {
                continue;
            }

            $idempotencyKey = "reverb:{$alert->id}:user:{$user->id}";

            $delivery = AiAlertDelivery::firstOrCreate(
                ['idempotency_key' => $idempotencyKey],
                [
                    'ai_proactive_alert_id' => $alert->id,
                    'user_id' => $user->id,
                    'channel' => AiAlertDelivery::CHANNEL_REVERB,
                    'status' => AiAlertDelivery::STATUS_QUEUED,
                    'attempt_count' => 0,
                    'dispatched_at' => now(),
                ]
            );

            if ($delivery->status === AiAlertDelivery::STATUS_SENT
                || str_starts_with((string) $delivery->status, 'skipped_')) {
                continue;
            }

            /** @var AiUserAlertPreference $pref */
            $pref = $prefsByUser->get($user->id) ?? AiUserAlertPreference::defaultsForUser((int) $user->id);

            if (!$pref->in_app_enabled) {
                $delivery->update([
                    'status' => AiAlertDelivery::STATUS_SKIPPED_PREF,
                    'skip_reason' => 'in_app_disabled',
                ]);
                continue;
            }

            if ($pref->isModuleMuted($module) || ($tableName !== '' && $pref->isTableMuted($tableName))) {
                $delivery->update([
                    'status' => AiAlertDelivery::STATUS_SKIPPED_PREF,
                    'skip_reason' => 'muted_scope',
                ]);
                continue;
            }

            /** @var AiProactiveAlertState|null $state */
            $state = $statesByUser->get($user->id);
            if ($state !== null && ($state->isRead() || $state->isDismissed() || $state->isSnoozed())) {
                $delivery->update([
                    'status' => AiAlertDelivery::STATUS_SKIPPED_READ,
                    'skip_reason' => 'alert_state_suppressed',
                ]);
                continue;
            }

            // Re-check actor exclusion + fresh explicit permissions/scope immediately before Reverb broadcast
            if (($actorUserId !== null && (int) $user->id === $actorUserId)
                || !$permissionGuard->canAccessAlert($user, $alert)) {
                $delivery->update([
                    'status' => AiAlertDelivery::STATUS_SKIPPED_PREF,
                    'skip_reason' => 'permission_revoked',
                ]);
                continue;
            }

            $recipientRoute = $permissionGuard->resolveAuthorizedTargetRoute($user, $alert);
            $payload = array_merge($basePayload, [
                'route_path' => $recipientRoute,
                'target_route' => $recipientRoute,
            ]);

            try {
                broadcast(new ModelChanged(
                    'AiProactiveAlert',
                    'created',
                    (int) $alert->id,
                    'Proactive AI Agent',
                    $payload,
                    null,
                    (string) $alert->required_permission,
                    ['App.Models.User.' . $user->id]
                ));

                $delivery->update([
                    'status' => AiAlertDelivery::STATUS_SENT,
                    'attempt_count' => (int) $delivery->attempt_count + 1,
                    'error_message' => null,
                    'delivered_at' => now(),
                ]);
            } catch (Throwable $e) {
                $delivery->update([
                    'status' => AiAlertDelivery::STATUS_FAILED,
                    'attempt_count' => (int) $delivery->attempt_count + 1,
                    'error_message' => Str::limit($e->getMessage(), 480, '…'),
                ]);
                Log::warning("[DeliverAiAlertReverbJob] Broadcast failed for alert #{$alert->id}, user #{$user->id}: " . $e->getMessage());
            }
        }
    }

    private function isRuntimeAllowed(): bool
    {
        if (app()->environment('production') && !(bool) config('ai_proactive.allow_in_production', false)) {
            return false;
        }

        return (bool) config('ai_proactive.enabled', false);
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
}
