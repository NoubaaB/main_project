<?php

namespace App\Services\Charges;

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeReminder;
use App\Models\Notification;
use App\Models\User;
use App\Support\TransactionAfterCommit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Deterministic one-shot evaluator & lifecycle service for Stage 8A Charge Reminders.
 *
 * Security & correctness invariants:
 * - Purely deterministic SQL/PHP math — NEVER calls Unsloth/LLM.
 * - Strictly advisory — NEVER modifies Charge, DetailCharge, Invoice, Payment, or Stock records.
 * - Fires at most ONCE per reminder via DB::transaction() + lockForUpdate() + atomic CAS
 *   (`status = 'active'` -> `'triggered'`). Cancellation wins against concurrent evaluation.
 * - Re-verifies fresh owner activity & explicit `charges.view` permission immediately before delivery;
 *   revoked/inactive owners get `suppressed_reason` recorded with zero Notification created.
 */
class ChargeReminderEvaluatorService
{
    public function __construct(
        private ChargeReminderPermissionGuard $permissionGuard
    ) {}

    /**
     * Evaluate all active reminders applicable to a specific Charge (specific + global).
     *
     * @return array{evaluated: int, triggered: int, suppressed: int, skipped: int}
     */
    public function evaluateForCharge(int $chargeId): array
    {
        $stats = [
            'evaluated' => 0,
            'triggered' => 0,
            'suppressed' => 0,
            'skipped' => 0,
        ];

        if ($chargeId <= 0 || !Schema::hasTable('charge_reminders')) {
            return $stats;
        }

        /** @var Charge|null $charge */
        $charge = Charge::query()->whereNull('deleted_at')->find($chargeId);
        if ($charge === null) {
            return $stats;
        }

        $reminders = ChargeReminder::query()
            ->active()
            ->where(function ($query) use ($charge): void {
                $query->where('charge_id', $charge->id)
                    ->orWhereNull('charge_id');
            })
            ->orderBy('id')
            ->get();

        foreach ($reminders as $reminder) {
            $stats['evaluated']++;

            if (!$reminder->isThresholdReached($charge)) {
                $stats['skipped']++;
                continue;
            }

            $outcome = $this->evaluateSingleCandidate((int) $reminder->id, (int) $charge->id);
            if (isset($stats[$outcome])) {
                $stats[$outcome]++;
            } else {
                $stats['skipped']++;
            }
        }

        return $stats;
    }

    /**
     * Evaluate every active reminder across the database (safety sweep command).
     *
     * @return array{evaluated: int, triggered: int, suppressed: int, skipped: int}
     */
    public function evaluateAllActive(): array
    {
        $stats = [
            'evaluated' => 0,
            'triggered' => 0,
            'suppressed' => 0,
            'skipped' => 0,
        ];

        if (!Schema::hasTable('charge_reminders')) {
            return $stats;
        }

        $reminders = ChargeReminder::query()
            ->active()
            ->orderBy('id')
            ->get();

        foreach ($reminders as $reminder) {
            $stats['evaluated']++;

            if ((float) $reminder->threshold_value <= 0.0) {
                $stats['skipped']++;
                continue;
            }

            if ($reminder->charge_id !== null) {
                /** @var Charge|null $charge */
                $charge = Charge::query()->whereNull('deleted_at')->find((int) $reminder->charge_id);
                if ($charge === null || !$reminder->isThresholdReached($charge)) {
                    $stats['skipped']++;
                    continue;
                }

                $outcome = $this->evaluateSingleCandidate((int) $reminder->id, (int) $charge->id);
                $stats[$outcome] = ($stats[$outcome] ?? 0) + 1;
                continue;
            }

            $metricCol = match ($reminder->metric) {
                ChargeReminder::METRIC_WEIGHT => 'total_weight',
                ChargeReminder::METRIC_PRICE_HT => 'total_price',
                ChargeReminder::METRIC_PRICE_TTC => 'total_ttc',
                default => null,
            };

            if ($metricCol === null) {
                $stats['skipped']++;
                continue;
            }

            $threshold = round((float) $reminder->threshold_value, 2);

            /** @var Charge|null $matchingCharge */
            $matchingCharge = Charge::query()
                ->whereNull('deleted_at')
                ->whereNotNull($metricCol)
                ->where($metricCol, '>=', $threshold)
                ->orderBy('id', 'asc')
                ->first();

            if ($matchingCharge === null || !$reminder->isThresholdReached($matchingCharge)) {
                $stats['skipped']++;
                continue;
            }

            $outcome = $this->evaluateSingleCandidate((int) $reminder->id, (int) $matchingCharge->id);
            $stats[$outcome] = ($stats[$outcome] ?? 0) + 1;
        }

        return $stats;
    }

    /**
     * Atomically evaluate one (reminder, charge) pair inside a DB transaction with row lock + CAS.
     *
     * @return 'triggered'|'suppressed'|'skipped'
     */
    public function evaluateSingleCandidate(int $reminderId, int $chargeId): string
    {
        if ($reminderId <= 0 || $chargeId <= 0) {
            return 'skipped';
        }

        return DB::transaction(function () use ($reminderId, $chargeId): string {
            /** @var ChargeReminder|null $locked */
            $locked = ChargeReminder::query()
                ->whereNull('deleted_at')
                ->whereKey($reminderId)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->status !== ChargeReminder::STATUS_ACTIVE) {
                return 'skipped';
            }

            /** @var Charge|null $freshCharge */
            $freshCharge = Charge::query()
                ->whereNull('deleted_at')
                ->find($chargeId);

            if ($freshCharge === null) {
                return 'skipped';
            }

            if ($locked->charge_id !== null && (int) $locked->charge_id !== (int) $freshCharge->id) {
                return 'skipped';
            }

            if (!$locked->isThresholdReached($freshCharge)) {
                return 'skipped';
            }

            $actualVal = $locked->currentValueFor($freshCharge);
            if ($actualVal === null) {
                return 'skipped';
            }

            $actualRounded = round($actualVal, 2);
            $now = now();
            $connectionName = $locked->getConnectionName();

            $eligibility = $this->permissionGuard->checkDeliveryEligibility((int) $locked->user_id, $freshCharge);

            if (empty($eligibility['eligible'])) {
                $affected = ChargeReminder::query()
                    ->whereKey($locked->id)
                    ->where('status', ChargeReminder::STATUS_ACTIVE)
                    ->whereNull('deleted_at')
                    ->update([
                        'status' => ChargeReminder::STATUS_TRIGGERED,
                        'triggered_charge_id' => (int) $freshCharge->id,
                        'triggered_value' => $actualRounded,
                        'triggered_at' => $now,
                        'last_notified_at' => null,
                        'suppressed_reason' => (string) ($eligibility['suppressed_reason'] ?? 'permission_denied'),
                        'updated_at' => $now,
                    ]);

                if ($affected !== 1) {
                    return 'skipped';
                }

                $this->schedulePostCommitBroadcasts(
                    $connectionName,
                    (int) $locked->id,
                    (int) $locked->user_id,
                    (int) $freshCharge->id,
                    null
                );

                return 'suppressed';
            }

            $affected = ChargeReminder::query()
                ->whereKey($locked->id)
                ->where('status', ChargeReminder::STATUS_ACTIVE)
                ->whereNull('deleted_at')
                ->update([
                    'status' => ChargeReminder::STATUS_TRIGGERED,
                    'triggered_charge_id' => (int) $freshCharge->id,
                    'triggered_value' => $actualRounded,
                    'triggered_at' => $now,
                    'last_notified_at' => $now,
                    'suppressed_reason' => null,
                    'updated_at' => $now,
                ]);

            if ($affected !== 1) {
                return 'skipped';
            }

            $notifData = [
                'reminder_id' => (int) $locked->id,
                'charge_id' => (int) $freshCharge->id,
                'charge_number' => $this->formatTrackingLabel($freshCharge),
                'metric' => (string) $locked->metric,
                'unit' => $locked->metricUnit(),
                'threshold_value' => round((float) $locked->threshold_value, 2),
                'actual_value' => $actualRounded,
                'scope' => $locked->charge_id === null ? 'global' : 'specific',
                'triggered_at' => $now->toIso8601String(),
            ];

            $notification = Notification::create([
                'user_id' => (int) $locked->user_id,
                'type' => 'charge_reminder',
                'action' => 'threshold_reached',
                'record_id' => (int) $freshCharge->id,
                'data' => $notifData,
                'actor_name' => 'System',
                'actor_id' => null,
                'permission_key' => 'charges.view',
                'read_at' => null,
            ]);

            $wsPayload = array_merge($notifData, [
                'target_user_id' => (int) $locked->user_id,
                'user_id' => (int) $locked->user_id,
                'notification_id' => (int) $notification->id,
                'triggered_charge_id' => (int) $freshCharge->id,
                'triggered_value' => $actualRounded,
            ]);

            $this->schedulePostCommitBroadcasts(
                $connectionName,
                (int) $locked->id,
                (int) $locked->user_id,
                (int) $freshCharge->id,
                $wsPayload
            );

            return 'triggered';
        });
    }

    /**
     * Cancel an active reminder owned by the actor (never hard-deletes).
     * Idempotent if already cancelled; refuses cancelling already-triggered reminders (HTTP 409).
     */
    public function cancelReminder(ChargeReminder $reminder, User $actor): ChargeReminder
    {
        $freshActor = $this->permissionGuard->assertPermission($actor, 'charges.view');

        return DB::transaction(function () use ($reminder, $freshActor): ChargeReminder {
            /** @var ChargeReminder|null $locked */
            $locked = ChargeReminder::query()
                ->whereNull('deleted_at')
                ->whereKey($reminder->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new HttpException(404, 'Charge reminder not found.');
            }

            if ((int) $locked->user_id !== (int) $freshActor->id) {
                throw new AuthorizationException('You do not have permission to cancel this charge reminder.');
            }

            if ($locked->status === ChargeReminder::STATUS_CANCELLED) {
                return $locked->load(['charge', 'triggeredCharge']);
            }

            if ($locked->status === ChargeReminder::STATUS_TRIGGERED) {
                throw new HttpException(409, 'This charge reminder has already been triggered and cannot be cancelled.');
            }

            $locked->status = ChargeReminder::STATUS_CANCELLED;
            $locked->save();

            $fresh = $locked->fresh(['charge', 'triggeredCharge']) ?? $locked;
            $actorName = trim((string) $freshActor->name) !== '' ? (string) $freshActor->name : 'User';
            $actorId = (int) $freshActor->id;
            $userChannel = 'App.Models.User.' . (int) $fresh->user_id;
            $payload = $fresh->toClientPayload();

            TransactionAfterCommit::run($fresh->getConnectionName(), static function () use (
                $fresh,
                $actorName,
                $actorId,
                $userChannel,
                $payload
            ): void {
                try {
                    broadcast(new ModelChanged(
                        'ChargeReminder',
                        'cancelled',
                        (int) $fresh->id,
                        $actorName,
                        $payload,
                        $actorId,
                        'charges.view',
                        [$userChannel]
                    ));
                } catch (Throwable $e) {
                    Log::warning('[ChargeReminderEvaluatorService] Cancel broadcast failed: ' . $e->getMessage());
                }
            });

            return $fresh;
        });
    }

    /**
     * Dispatch user-scoped real-time WebSocket broadcasts after DB commit without ever failing caller CRUD.
     *
     * @param array<string, mixed>|null $notifData
     */
    private function schedulePostCommitBroadcasts(
        ?string $connectionName,
        int $reminderId,
        int $userId,
        int $chargeId,
        ?array $notifData
    ): void {
        TransactionAfterCommit::run($connectionName, static function () use (
            $reminderId,
            $userId,
            $chargeId,
            $notifData
        ): void {
            $userChannel = 'App.Models.User.' . $userId;

            if ($notifData !== null) {
                try {
                    broadcast(new ModelChanged(
                        'charge_reminder',
                        'threshold_reached',
                        $chargeId,
                        'System',
                        $notifData,
                        null,
                        'charges.view',
                        [$userChannel]
                    ));
                } catch (Throwable $e) {
                    Log::warning("[ChargeReminderEvaluatorService] Notification broadcast failed for reminder #{$reminderId}: " . $e->getMessage());
                }
            }

            try {
                /** @var ChargeReminder|null $freshReminder */
                $freshReminder = ChargeReminder::with(['charge', 'triggeredCharge'])->find($reminderId);
                if ($freshReminder !== null) {
                    $prefetchedCharge = $freshReminder->triggeredCharge ?? $freshReminder->charge;
                    broadcast(new ModelChanged(
                        'ChargeReminder',
                        'updated',
                        (int) $freshReminder->id,
                        'System',
                        $freshReminder->toClientPayload($prefetchedCharge),
                        null,
                        'charges.view',
                        [$userChannel]
                    ));
                }
            } catch (Throwable $e) {
                Log::warning("[ChargeReminderEvaluatorService] ChargeReminder UI broadcast failed for reminder #{$reminderId}: " . $e->getMessage());
            }
        });
    }

    private function formatTrackingLabel(Charge $charge): string
    {
        $raw = $charge->reception_tracking_number;
        if (is_array($raw)) {
            $clean = array_values(array_filter(
                array_map(static fn ($item): string => trim((string) $item), $raw),
                static fn (string $v): bool => $v !== ''
            ));
            if (!empty($clean)) {
                return implode(', ', $clean);
            }
        }

        return '#' . (int) $charge->id;
    }
}
