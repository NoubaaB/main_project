<?php

namespace App\Observers;

use App\Events\ModelChanged;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeCaptureService;
use App\Services\Kpi\KpiCacheService;
use App\Services\WarehouseCacheService;
use App\Support\BroadcastPayloadHelper;
use App\Support\TransactionAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class ModelChangeObserver
{
    private const TRIGGER_ONLY_MODELS = [
        'SupplierInvoice',
        'ClientInvoice',
        'Inventory',
        'DetailInventory',
        'AiDataEntryChunk',
    ];

    private const TRIGGER_EXCLUDED_TABLES = [
        'ai_triggers',
        'ai_trigger_logs',
        'notifications',
        'audit_logs',
        'ai_mutation_proposals',
        'ai_mutation_audit_logs',
        'ai_data_entry_batches',
        'ai_data_entry_chunks',
        'ai_tool_calls',
        'ai_attachments',
        'ai_exports',
        'ai_proactive_runs',
        'ai_proactive_alerts',
        'ai_proactive_alert_states',
        'ai_proactive_reports',
        'ai_change_evaluations',
        'ai_alert_deliveries',
        'ai_user_alert_preferences',
        'push_subscriptions',
        'charge_reminders',
        'accounting_accounts',
        'accounting_journals',
        'accounting_account_mappings',
        'accounting_entry_sequences',
        'accounting_entries',
        'accounting_fec_settings',
        'accounting_fec_exports',
    ];

    /**
     * Models explicitly allowed to broadcast on the legacy ModelChanged channel.
     * Newly observed security, payment, and detail models remain capture-only for Stage 6
     * so sensitive rows never leak onto general broadcast channels.
     *
     * @var array<int, string>
     */
    private const LEGACY_BROADCAST_MODELS = [
        'Charge',
        'Shipping',
        'Production',
        'Supplier',
        'Client',
        'Ship',
        'Truck',
        'Workforce',
        'Section',
        'Corporal',
        'FortnightActivity',
        'Warehouse',
        'WarehouseCategory',
        'Origin',
        'Fishery',
        'FishFamily',
        'FishType',
        'FishProcessType',
        'PackageType',
        'GuanoType',
        'Formula',
        'ShippingCategory',
        'ChargeCategory',
        'ProductionCategory',
        'WarehouseBalance',
        'WarehouseBalanceOperation',
        'WarehouseTransfer',
        'WarehouseTransferCategory',
        'QualityControl',
        'QualityParameter',
        'QualityTemplate',
        'QualitySetting',
        'SparePartCategory',
        'SparePart',
        'SparePartMovement',
    ];

    /**
     * Reference-counted mute depths keyed by model class basename.
     *
     * @var array<string, int>
     */
    private static array $mutedCounts = [];

    /**
     * Reference-counted global mute depth for high-volume bulk/data-entry operations.
     */
    private static int $bulkMuteDepth = 0;

    /**
     * Pending tables awaiting deduplicated AI trigger evaluation per active root transaction token.
     *
     * @var array<string, array<string, bool>>
     */
    private static array $pendingTriggerTables = [];

    /**
     * Pending Charge IDs awaiting deduplicated Stage 8A reminder evaluation per active root transaction token.
     *
     * @var array<string, array<int, bool>>
     */
    private static array $pendingChargeReminderIds = [];

    public static function muteFor(array $models): void
    {
        foreach ($models as $model) {
            $name = class_basename((string) $model);
            if ($name === '') {
                continue;
            }
            self::$mutedCounts[$name] = (self::$mutedCounts[$name] ?? 0) + 1;
        }
    }

    public static function unmuteFor(array $models): void
    {
        foreach ($models as $model) {
            $name = class_basename((string) $model);
            if ($name === '' || !isset(self::$mutedCounts[$name])) {
                continue;
            }
            self::$mutedCounts[$name]--;
            if (self::$mutedCounts[$name] <= 0) {
                unset(self::$mutedCounts[$name]);
            }
        }
    }

    public static function isMuted(string $model): bool
    {
        $name = class_basename($model);
        return ($name !== '') && ((self::$mutedCounts[$name] ?? 0) > 0);
    }

    public static function withoutBroadcast(array $models, callable $fn): mixed
    {
        self::muteFor($models);
        try {
            return $fn();
        } finally {
            self::unmuteFor($models);
        }
    }

    public static function beginBulkMute(): void
    {
        self::$bulkMuteDepth++;
    }

    public static function bulkMuteDepth(): int
    {
        return self::$bulkMuteDepth;
    }

    public static function endBulkMute(): void
    {
        if (self::$bulkMuteDepth > 0) {
            self::$bulkMuteDepth--;
            if (self::$bulkMuteDepth === 0) {
                try {
                    app(AiChangeCaptureService::class)->flushBulkBatches();
                } catch (\Throwable $e) {
                    Log::warning('[ModelChangeObserver] flushBulkBatches failed: ' . $e->getMessage());
                }
            }
        }
    }

    public static function isBulkMuted(): bool
    {
        return self::$bulkMuteDepth > 0;
    }

    public static function withoutAllBroadcasts(callable $fn): mixed
    {
        self::beginBulkMute();
        try {
            return $fn();
        } finally {
            self::endBulkMute();
        }
    }

    public static function resetMutes(): void
    {
        self::$mutedCounts = [];
        self::$bulkMuteDepth = 0;
        self::$pendingTriggerTables = [];
        self::$pendingChargeReminderIds = [];
        TransactionAfterCommit::reset();
        AiChangeCaptureService::resetState();
    }

    private function broadcast(Model $model, string $action): void
    {
        $modelName = class_basename($model);
        $table = (string) $model->getTable();
        $modelId = $model->id ?? 0;
        $isTriggerOnly = in_array($modelName, self::TRIGGER_ONLY_MODELS, true);
        $isLegacyBroadcastAllowed = !$isTriggerOnly && in_array($modelName, self::LEGACY_BROADCAST_MODELS, true);
        $isMuted = !$isLegacyBroadcastAllowed || self::isBulkMuted() || self::isMuted($modelName);
        $connectionName = $model->getConnectionName();

        $userName = 'System';
        $userId = null;
        $recordData = [];

        if (!$isMuted) {
            $user = auth()->user();
            if ($user) {
                $userName = $user->name;
                $userId = $user->id;
            }

            // Compact ONLY the wire payload so Reverb frames stay <8.5KB
            $recordData = BroadcastPayloadHelper::compact($modelName, $model->toArray());
        }

        $shouldEvaluateTriggers = $table !== '' && !in_array($table, self::TRIGGER_EXCLUDED_TABLES, true);
        $shouldScheduleTrigger = false;
        $txToken = ($shouldEvaluateTriggers || $model instanceof \App\Models\Charge || $model instanceof \App\Models\DetailCharge)
            ? TransactionAfterCommit::currentRootTransactionToken($connectionName)
            : null;

        if ($shouldEvaluateTriggers) {
            if ($txToken === null) {
                $shouldScheduleTrigger = true;
            } elseif (empty(self::$pendingTriggerTables[$txToken][$table])) {
                if (count(self::$pendingTriggerTables) > 100) {
                    self::$pendingTriggerTables = array_slice(self::$pendingTriggerTables, -50, null, true);
                }
                self::$pendingTriggerTables[$txToken][$table] = true;
                $shouldScheduleTrigger = true;
            }
        }

        $chargeReminderId = 0;
        if ($model instanceof \App\Models\Charge && $action !== 'deleted') {
            $chargeReminderId = (int) ($model->id ?? 0);
        } elseif ($model instanceof \App\Models\DetailCharge) {
            $chargeReminderId = (int) ($model->charge_id ?? 0);
        }

        $shouldEvaluateChargeReminder = false;
        if ($chargeReminderId > 0) {
            if ($txToken === null) {
                $shouldEvaluateChargeReminder = true;
            } elseif (empty(self::$pendingChargeReminderIds[$txToken][$chargeReminderId])) {
                if (count(self::$pendingChargeReminderIds) > 100) {
                    self::$pendingChargeReminderIds = array_slice(self::$pendingChargeReminderIds, -50, null, true);
                }
                self::$pendingChargeReminderIds[$txToken][$chargeReminderId] = true;
                $shouldEvaluateChargeReminder = true;
            }
        }

        TransactionAfterCommit::run($connectionName, function () use (
            $modelName,
            $action,
            $modelId,
            $isTriggerOnly,
            $isMuted,
            $userName,
            $userId,
            $recordData,
            $table,
            $shouldScheduleTrigger,
            $chargeReminderId,
            $shouldEvaluateChargeReminder,
            $txToken
        ): void {
            if (!$isTriggerOnly) {
                WarehouseCacheService::bumpIfRelevant($modelName);
            }
            KpiCacheService::bumpIfRelevant($modelName);

            if ($shouldScheduleTrigger) {
                if ($txToken !== null) {
                    unset(self::$pendingTriggerTables[$txToken][$table]);
                    if (empty(self::$pendingTriggerTables[$txToken])) {
                        unset(self::$pendingTriggerTables[$txToken]);
                    }
                }

                // Non-blocking AI trigger evaluation for live ERP mutations
                try {
                    app(\App\Services\Ai\AiTriggerEvaluatorService::class)->evaluateForTable($table);
                } catch (\Throwable $e) {
                    report($e);
                }

                // Non-blocking Proactive AI event-driven monitor scheduling (throttled & kill-switch gated)
                try {
                    app(\App\Services\Ai\Proactive\AiProactiveMonitorService::class)->scheduleEventMonitorsForTable($table);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            if ($shouldEvaluateChargeReminder && $chargeReminderId > 0) {
                if ($txToken !== null) {
                    unset(self::$pendingChargeReminderIds[$txToken][$chargeReminderId]);
                    if (empty(self::$pendingChargeReminderIds[$txToken])) {
                        unset(self::$pendingChargeReminderIds[$txToken]);
                    }
                }

                try {
                    app(\App\Services\Charges\ChargeReminderEvaluatorService::class)->evaluateForCharge($chargeReminderId);
                } catch (\Throwable $e) {
                    Log::warning("[ModelChangeObserver] ChargeReminder evaluation failed for charge #{$chargeReminderId}: " . $e->getMessage());
                }
            }

            if ($isMuted) {
                return;
            }

            try {
                broadcast(new ModelChanged($modelName, $action, $modelId, $userName, $recordData, $userId))
                    ->toOthers();
            } catch (\Throwable $e) {
                // Don't break the main operation if broadcasting fails
                report($e);
            }
        });
    }

    private function captureAiChange(Model $model, string $lifecycle): void
    {
        try {
            $actorId = auth()->check() ? (int) auth()->id() : null;
            app(AiChangeCaptureService::class)->captureLifecycleEvent($model, $lifecycle, $actorId);
        } catch (\Throwable $e) {
            Log::warning("[ModelChangeObserver] AiChangeCaptureService({$lifecycle}) failed: " . $e->getMessage());
        }
    }

    public function deleting(Model $model): void
    {
        try {
            app(AiChangeCaptureService::class)->captureDeleting($model);
        } catch (\Throwable $e) {
            Log::warning('[ModelChangeObserver] AiChangeCaptureService(deleting) failed: ' . $e->getMessage());
        }
    }

    public function created(Model $model): void
    {
        $this->captureAiChange($model, 'created');
        $this->broadcast($model, 'created');
    }

    public function updated(Model $model): void
    {
        $this->captureAiChange($model, 'updated');
        $this->broadcast($model, 'updated');
    }

    public function deleted(Model $model): void
    {
        $this->captureAiChange($model, 'deleted');
        $this->broadcast($model, 'deleted');
    }

    public function restored(Model $model): void
    {
        $this->captureAiChange($model, 'restored');
        $this->broadcast($model, 'updated');
    }
}
