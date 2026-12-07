<?php

namespace App\Observers;

use App\Events\ModelChanged;
use App\Services\WarehouseCacheService;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Database\Eloquent\Model;

class ModelChangeObserver
{
    /**
     * Reference-counted mute depths keyed by model class basename.
     *
     * @var array<string, int>
     */
    private static array $mutedCounts = [];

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

    public static function resetMutes(): void
    {
        self::$mutedCounts = [];
    }

    private function broadcast(Model $model, string $action): void
    {
        $modelName = class_basename($model);
        WarehouseCacheService::bumpIfRelevant($modelName);

        // Non-blocking AI trigger evaluation for live ERP mutations
        try {
            $table = $model->getTable();
            if ($table !== '' && !in_array($table, ['ai_triggers', 'ai_trigger_logs', 'notifications', 'audit_logs'], true)) {
                app(\App\Services\Ai\AiTriggerEvaluatorService::class)->evaluateForTable($table);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        if (self::isMuted($modelName)) {
            return;
        }

        $userName = 'System';
        $userId = null;
        $user = auth()->user();
        if ($user) {
            $userName = $user->name;
            $userId = $user->id;
        }

        // Compact ONLY the wire payload so Reverb frames stay <8.5KB
        $recordData = BroadcastPayloadHelper::compact($modelName, $model->toArray());

        try {
            broadcast(new ModelChanged($modelName, $action, $model->id ?? 0, $userName, $recordData, $userId))
                ->toOthers();
        } catch (\Throwable $e) {
            // Don't break the main operation if broadcasting fails
            report($e);
        }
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
