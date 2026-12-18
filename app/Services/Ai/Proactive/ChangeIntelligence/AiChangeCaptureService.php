<?php

namespace App\Services\Ai\Proactive\ChangeIntelligence;

use App\Jobs\EvaluateAiChangeBatchJob;
use App\Observers\ModelChangeObserver;
use App\Support\TransactionAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * After-commit ERP change capture & debounced batch accumulator (Stage 6).
 *
 * Responsibilities:
 *  - Capture pre-delete snapshots on `deleting` so `deleted` distinguishes soft vs hard vs reference delete
 *    and retains pre-delete weights/amounts/quantities/statuses/warehouse_id.
 *  - Detect semantic operations (`created`, `updated`, `soft_deleted`, `hard_deleted`,
 *    `reference_deleted`, `cancelled`, `status_removed`).
 *  - Defer Cache batching and job dispatch strictly inside TransactionAfterCommit::run()
 *    so rolled-back transactions NEVER emit evaluations or alerts.
 *  - Correlate bulk/burst mutations into a single batch_key + correlation_id so bulk imports
 *    produce ONE consolidated evaluation/alert rather than N alert storms.
 *  - Never propagate exceptions back into originating ERP CRUD transactions.
 */
class AiChangeCaptureService
{
    private const MAX_PRE_DELETE_BUFFER = 200;
    private const BATCH_TTL_SECONDS = 600;

    private const REFERENCE_LINK_FIELDS = [
        'invoice_id',
        'client_invoice_id',
        'supplier_invoice_id',
        'payment_id',
        'client_payment_id',
        'supplier_payment_id',
    ];

    private const REFERENCE_ONLY_TABLES = [
        'supplier_payment_order_invoices',
        'order_transfer_beneficiaries',
        'package_type_components',
    ];

    private const CANCELLED_STATUS_VALUES = [
        'cancelled',
        'canceled',
        'annule',
        'annulé',
        'annulee',
        'annulée',
        'void',
        'voided',
        'annulled',
    ];

    /**
     * In-memory pre-delete snapshots keyed by object id and table:pk fallback.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $preDeleteSnapshots = [];

    /**
     * Active bulk batch keys awaiting flush when ModelChangeObserver::endBulkMute() drops to 0.
     *
     * @var array<string, string>
     */
    private static array $pendingBulkBatches = [];

    /**
     * Active bulk correlation token shared across mutations inside a single bulk-mute window.
     */
    private static ?string $activeBulkCorrelationId = null;

    /**
     * Optional explicit correlation context for programmatic batching.
     */
    private static ?string $explicitCorrelationId = null;
    private static bool $explicitIsBulk = false;

    public function __construct(
        private AiChangeModuleRegistry $registry,
        private AiChangeSanitizer $sanitizer
    ) {}

    public static function resetState(): void
    {
        self::$preDeleteSnapshots = [];
        self::$pendingBulkBatches = [];
        self::$activeBulkCorrelationId = null;
        self::$explicitCorrelationId = null;
        self::$explicitIsBulk = false;
    }

    /**
     * Run a callback under an explicit correlation ID (optional bulk flag).
     */
    public static function withCorrelation(string $correlationId, callable $fn, bool $isBulk = false): mixed
    {
        $prevCorr = self::$explicitCorrelationId;
        $prevBulk = self::$explicitIsBulk;

        self::$explicitCorrelationId = trim($correlationId) !== '' ? trim($correlationId) : null;
        self::$explicitIsBulk = $isBulk;

        try {
            return $fn();
        } finally {
            self::$explicitCorrelationId = $prevCorr;
            self::$explicitIsBulk = $prevBulk;
        }
    }

    public function isEnabled(): bool
    {
        if (app()->environment('production') && !(bool) config('ai_proactive.allow_in_production', false)) {
            return false;
        }

        return (bool) config('ai_proactive.enabled', false)
            && (bool) config('ai_proactive.change_intelligence.enabled', false);
    }

    /**
     * Capture pre-delete attributes during Eloquent `deleting` event.
     */
    public function captureDeleting(Model $model): void
    {
        try {
            if (!$this->isEnabled()) {
                return;
            }

            $table = $this->registry->normalizeTableName((string) $model->getTable());
            if ($table === '' || $this->registry->isExcluded($table) || !$this->registry->has($table)) {
                return;
            }

            $attributes = array_merge($model->getAttributes(), $model->getOriginal());
            $snapshot = [
                'table' => $table,
                'attributes' => $attributes,
                'uses_soft_deletes' => method_exists($model, 'trashed') || array_key_exists('deleted_at', $attributes),
                'is_force_deleting' => method_exists($model, 'isForceDeleting') ? (bool) $model->isForceDeleting() : false,
                'captured_at' => microtime(true),
            ];

            if (count(self::$preDeleteSnapshots) >= self::MAX_PRE_DELETE_BUFFER) {
                self::$preDeleteSnapshots = array_slice(self::$preDeleteSnapshots, -100, null, true);
            }

            self::$preDeleteSnapshots[$this->objectKey($model)] = $snapshot;
            $recordKey = $this->recordKey($table, $model->getKey());
            if ($recordKey !== null) {
                self::$preDeleteSnapshots[$recordKey] = $snapshot;
            }
        } catch (Throwable $e) {
            Log::warning('[AiChangeCaptureService] captureDeleting failed: ' . $e->getMessage());
        }
    }

    /**
     * Capture an Eloquent lifecycle event (`deleting`, `created`, `updated`, `deleted`, `restored`)
     * synchronously for diff accuracy, then buffer and dispatch inside TransactionAfterCommit.
     */
    public function captureLifecycleEvent(Model $model, string $lifecycle, ?int $actorUserId = null): void
    {
        try {
            $normLifecycle = strtolower(trim($lifecycle));
            if ($normLifecycle === 'deleting') {
                $this->captureDeleting($model);
                return;
            }

            if (!$this->isEnabled()) {
                return;
            }

            $rawTable = (string) $model->getTable();
            $table = $this->registry->normalizeTableName($rawTable !== '' ? $rawTable : get_class($model));
            if ($table === '' || $this->registry->isExcluded($table)) {
                return;
            }

            $moduleMeta = $this->registry->resolve($table);
            if ($moduleMeta === null) {
                return;
            }

            $module = (string) $moduleMeta['module'];
            $connectionName = $model->getConnectionName();
            $recordId = $model->getKey();
            $actorId = $actorUserId ?? $this->resolveCurrentUserId();
            $actorName = $this->resolveCurrentUserName();

            [$operation, $before, $after, $dirtyKeys, $extraMeta] = $this->extractLifecycleSnapshot(
                $model,
                $table,
                $normLifecycle
            );

            $isBulkMuted = ModelChangeObserver::bulkMuteDepth() > 0 || self::$explicitIsBulk;
            $correlationId = $this->resolveCorrelationId($connectionName, $isBulkMuted);
            $batchKey = $this->resolveBatchKey($module, $table, $actorId, $correlationId, $isBulkMuted);

            $rawEvent = [
                'table' => $table,
                'model_class' => get_class($model),
                'record_id' => $recordId,
                'operation' => $operation,
                'dirty_keys' => $dirtyKeys,
                'before' => $before,
                'after' => $after,
                'meta' => array_merge($extraMeta, [
                    'actor_user_id' => $actorId,
                    'actor_name' => $actorName,
                    'correlation_id' => $correlationId,
                    'batch_key' => $batchKey,
                    'is_bulk' => $isBulkMuted,
                    'source' => 'model_observer',
                    'occurred_at' => now()->toIso8601String(),
                ]),
            ];

            $sanitizedEvent = $this->sanitizer->sanitize($rawEvent);
            if (empty($sanitizedEvent['mapped']) || !empty($sanitizedEvent['excluded'])) {
                return;
            }

            $deferImmediateDispatch = ModelChangeObserver::bulkMuteDepth() > 0;

            TransactionAfterCommit::run($connectionName, function () use (
                $batchKey,
                $correlationId,
                $actorId,
                $module,
                $table,
                $isBulkMuted,
                $sanitizedEvent,
                $deferImmediateDispatch
            ): void {
                try {
                    $this->appendAndScheduleBatch(
                        batchKey: $batchKey,
                        correlationId: $correlationId,
                        actorId: $actorId,
                        module: $module,
                        table: $table,
                        isBulk: $isBulkMuted,
                        sanitizedEvent: $sanitizedEvent,
                        deferImmediateDispatch: $deferImmediateDispatch
                    );
                } catch (Throwable $e) {
                    Log::warning('[AiChangeCaptureService] After-commit batch enqueue failed: ' . $e->getMessage());
                }
            });
        } catch (Throwable $e) {
            Log::warning('[AiChangeCaptureService] captureLifecycleEvent failed: ' . $e->getMessage());
        }
    }

    /**
     * Flush any bulk-muted batches once ModelChangeObserver::endBulkMute() returns depth to 0.
     */
    public function flushBulkBatches(): void
    {
        try {
            $pending = self::$pendingBulkBatches;
            self::$pendingBulkBatches = [];
            self::$activeBulkCorrelationId = null;

            if (empty($pending)) {
                return;
            }

            TransactionAfterCommit::run(null, function () use ($pending): void {
                foreach ($pending as $batchKey => $correlationId) {
                    try {
                        $this->dispatchBatchJobIfNeeded($batchKey, $correlationId, forceImmediate: true);
                    } catch (Throwable $e) {
                        Log::warning("[AiChangeCaptureService] Bulk flush dispatch failed for {$batchKey}: " . $e->getMessage());
                    }
                }
            });
        } catch (Throwable $e) {
            Log::warning('[AiChangeCaptureService] flushBulkBatches failed: ' . $e->getMessage());
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<int, string>, 4: array<string, mixed>}
     */
    private function extractLifecycleSnapshot(Model $model, string $table, string $lifecycle): array
    {
        $extraMeta = [];

        if ($lifecycle === 'created') {
            $after = $model->getAttributes();
            return ['created', [], $after, array_keys($after), $extraMeta];
        }

        if ($lifecycle === 'deleted') {
            $snapshot = $this->popPreDeleteSnapshot($model, $table);
            $before = is_array($snapshot['attributes'] ?? null)
                ? $snapshot['attributes']
                : array_merge($model->getOriginal(), $model->getAttributes());

            $isForceDeleting = method_exists($model, 'isForceDeleting')
                ? (bool) $model->isForceDeleting()
                : (bool) ($snapshot['is_force_deleting'] ?? false);

            $usesSoftDeletes = (bool) ($snapshot['uses_soft_deletes'] ?? (
                method_exists($model, 'trashed') || array_key_exists('deleted_at', $before) || array_key_exists('deleted_at', $model->getAttributes())
            ));

            $isTrashed = (method_exists($model, 'trashed') && $model->trashed())
                || !empty($model->getAttribute('deleted_at'));

            if (in_array($table, self::REFERENCE_ONLY_TABLES, true)) {
                $operation = 'reference_deleted';
                $extraMeta['hard_delete'] = true;
                $after = [];
            } elseif ($isForceDeleting || !$usesSoftDeletes || !$isTrashed) {
                $operation = 'hard_deleted';
                $extraMeta['hard_delete'] = true;
                $after = [];
            } else {
                $operation = 'soft_deleted';
                $extraMeta['soft_delete'] = true;
                $after = $model->getAttributes();
            }

            $dirtyKeys = $operation === 'soft_deleted' ? ['deleted_at'] : array_keys($before);

            return [$operation, $before, $after, $dirtyKeys, $extraMeta];
        }

        // `updated` or `restored`
        $changes = $model->getChanges();
        if (empty($changes)) {
            $changes = $model->getDirty();
        }
        $dirtyKeys = array_keys($changes);

        $attributes = $model->getAttributes();
        $original = $model->getOriginal();
        $before = !empty($original) ? array_merge($attributes, $original) : [];
        $after = $attributes;

        if ($lifecycle === 'restored') {
            if (!in_array('deleted_at', $dirtyKeys, true)) {
                $dirtyKeys[] = 'deleted_at';
            }
            return ['updated', $before, $after, $dirtyKeys, $extraMeta];
        }

        $operation = $this->classifyUpdateOperation($before, $after, $dirtyKeys);

        return [$operation, $before, $after, $dirtyKeys, $extraMeta];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<int, string> $dirtyKeys
     */
    private function classifyUpdateOperation(array $before, array $after, array $dirtyKeys): string
    {
        // 1. Reference unlinking (invoice_id / client_invoice_id / supplier_invoice_id / payment_id set to null/0)
        foreach (self::REFERENCE_LINK_FIELDS as $linkField) {
            if (!in_array($linkField, $dirtyKeys, true) && !array_key_exists($linkField, $before)) {
                continue;
            }
            $prev = $before[$linkField] ?? null;
            $next = $after[$linkField] ?? null;
            $hadLink = $prev !== null && $prev !== '' && (is_numeric($prev) ? (int) $prev > 0 : true);
            $lostLink = $next === null || $next === '' || (is_numeric($next) && (int) $next === 0);
            if ($hadLink && $lostLink) {
                return 'reference_deleted';
            }
        }

        // 2. Status removal or cancellation
        foreach (['status', 'approval_status', 'decision'] as $statusField) {
            if (!in_array($statusField, $dirtyKeys, true)) {
                continue;
            }
            $prevRaw = $before[$statusField] ?? null;
            $nextRaw = $after[$statusField] ?? null;
            $prev = strtolower(trim((string) ($prevRaw ?? '')));
            $next = strtolower(trim((string) ($nextRaw ?? '')));

            if ($prev !== '' && $next === '') {
                return 'status_removed';
            }

            if ($next !== '' && $next !== $prev && in_array($next, self::CANCELLED_STATUS_VALUES, true)) {
                return 'cancelled';
            }
        }

        return 'updated';
    }

    /**
     * @param array<string, mixed> $sanitizedEvent
     */
    private function appendAndScheduleBatch(
        string $batchKey,
        string $correlationId,
        ?int $actorId,
        string $module,
        string $table,
        bool $isBulk,
        array $sanitizedEvent,
        bool $deferImmediateDispatch
    ): void {
        $cacheKey = self::batchCacheKey($batchKey);
        $maxBatchSize = max(1, (int) config('ai_proactive.change_intelligence.max_batch_size', 100));

        $mutate = function () use ($cacheKey, $batchKey, $correlationId, $actorId, $module, $table, $isBulk, $sanitizedEvent, $maxBatchSize): void {
            $existing = Cache::get($cacheKey);
            if (!is_array($existing)) {
                $existing = [
                    'batch_key' => $batchKey,
                    'correlation_id' => $correlationId,
                    'actor_user_id' => $actorId,
                    'module' => $module,
                    'table' => $table,
                    'is_bulk' => $isBulk,
                    'total_count' => 0,
                    'events' => [],
                    'first_event_at' => now()->toIso8601String(),
                    'last_event_at' => now()->toIso8601String(),
                ];
            }

            $existing['total_count'] = (int) ($existing['total_count'] ?? count($existing['events'] ?? [])) + 1;
            $existing['is_bulk'] = !empty($existing['is_bulk']) || $isBulk;
            $existing['last_event_at'] = now()->toIso8601String();

            if (!is_array($existing['events'] ?? null)) {
                $existing['events'] = [];
            }

            if (count($existing['events']) < $maxBatchSize) {
                $existing['events'][] = $sanitizedEvent;
            }

            Cache::put($cacheKey, $existing, now()->addSeconds(self::BATCH_TTL_SECONDS));
        };

        $this->withBatchLock($batchKey, $mutate);

        if ($deferImmediateDispatch) {
            self::$pendingBulkBatches[$batchKey] = $correlationId;
            return;
        }

        $this->dispatchBatchJobIfNeeded($batchKey, $correlationId, forceImmediate: false);
    }

    private function dispatchBatchJobIfNeeded(string $batchKey, string $correlationId, bool $forceImmediate): void
    {
        $markerKey = self::dispatchMarkerKey($batchKey);
        $debounce = max(0, (int) config('ai_proactive.change_intelligence.debounce_seconds', 5));
        $markerTtl = max(15, $debounce + 20);

        if (!Cache::add($markerKey, 1, now()->addSeconds($markerTtl))) {
            return;
        }

        $pending = EvaluateAiChangeBatchJob::dispatch($batchKey, $correlationId);
        if (!$forceImmediate && $debounce > 0) {
            $pending->delay(now()->addSeconds($debounce));
        }
    }

    private function withBatchLock(string $batchKey, callable $fn): void
    {
        $lockKey = self::batchLockKey($batchKey);
        try {
            $lock = Cache::lock($lockKey, 5);
            if (method_exists($lock, 'block')) {
                $lock->block(2, $fn);
                return;
            }
        } catch (Throwable) {
            // Fall through to direct execution if cache store does not support blocking locks
        }

        $fn();
    }

    private function resolveCorrelationId(?string $connectionName, bool $isBulkMuted): string
    {
        if (self::$explicitCorrelationId !== null) {
            return self::$explicitCorrelationId;
        }

        if ($isBulkMuted) {
            if (self::$activeBulkCorrelationId === null) {
                self::$activeBulkCorrelationId = 'bulk-' . (string) Str::uuid();
            }

            return self::$activeBulkCorrelationId;
        }

        $txToken = TransactionAfterCommit::currentRootTransactionToken($connectionName);
        if ($txToken !== null) {
            return 'tx-' . substr(sha1($txToken), 0, 24);
        }

        $debounce = max(1, (int) config('ai_proactive.change_intelligence.debounce_seconds', 5));
        $bucket = (int) floor(time() / $debounce);

        return 'win-' . $bucket;
    }

    private function resolveBatchKey(
        string $module,
        string $table,
        ?int $actorId,
        string $correlationId,
        bool $isBulkMuted
    ): string {
        $actorToken = $actorId !== null ? (string) $actorId : 'system';
        $scope = $isBulkMuted ? "bulk:{$module}:{$actorToken}" : "tbl:{$table}:{$actorToken}";

        return substr(hash('sha256', "{$scope}|{$correlationId}"), 0, 48);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function popPreDeleteSnapshot(Model $model, string $table): ?array
    {
        $objKey = $this->objectKey($model);
        $recKey = $this->recordKey($table, $model->getKey());

        $snapshot = self::$preDeleteSnapshots[$objKey] ?? ($recKey !== null ? (self::$preDeleteSnapshots[$recKey] ?? null) : null);

        unset(self::$preDeleteSnapshots[$objKey]);
        if ($recKey !== null) {
            unset(self::$preDeleteSnapshots[$recKey]);
        }

        return is_array($snapshot) ? $snapshot : null;
    }

    private function objectKey(Model $model): string
    {
        return 'obj:' . spl_object_id($model);
    }

    private function recordKey(string $table, mixed $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        return "rec:{$table}:{$key}";
    }

    private function resolveCurrentUserId(): ?int
    {
        try {
            return auth()->check() ? (int) auth()->id() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveCurrentUserName(): ?string
    {
        try {
            $user = auth()->user();
            return $user ? (string) $user->name : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function batchCacheKey(string $batchKey): string
    {
        return "ai_change_batch:{$batchKey}";
    }

    public static function batchLockKey(string $batchKey): string
    {
        return "ai_change_batch_lock:{$batchKey}";
    }

    public static function dispatchMarkerKey(string $batchKey): string
    {
        return "ai_change_batch_dispatched:{$batchKey}";
    }
}
