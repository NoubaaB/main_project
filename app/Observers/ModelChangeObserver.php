<?php

namespace App\Observers;

use App\Events\ModelChanged;
use App\Services\WarehouseCacheService;
use App\Support\BroadcastPayloadHelper;
use App\Support\TransactionAfterCommit;
use Illuminate\Database\Eloquent\Model;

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
        'ai_proactive_runs',
        'ai_proactive_alerts',
        'ai_proactive_alert_states',
        'ai_proactive_reports',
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

    public static function endBulkMute(): void
    {
        if (self::$bulkMuteDepth > 0) {
            self::$bulkMuteDepth--;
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
        TransactionAfterCommit::reset();
    }

    private function broadcast(Model $model, string $action): void
    {
        $modelName = class_basename($model);
        $table = (string) $model->getTable();
        $modelId = $model->id ?? 0;
        $isTriggerOnly = in_array($modelName, self::TRIGGER_ONLY_MODELS, true);
        $isMuted = $isTriggerOnly || self::isBulkMuted() || self::isMuted($modelName);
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
        $txToken = null;

        if ($shouldEvaluateTriggers) {
            $txToken = TransactionAfterCommit::currentRootTransactionToken($connectionName);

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
            $txToken
        ): void {
            if (!$isTriggerOnly) {
                WarehouseCacheService::bumpIfRelevant($modelName);
            }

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

    public function created(Model $model): void
    {
        $this->broadcast($model, 'created');
    }

    public function updated(Model $model): void
    {
        $this->broadcast($model, 'updated');
    }

    public function deleted(Model $model): void
    {
        $this->broadcast($model, 'deleted');
    }
}
