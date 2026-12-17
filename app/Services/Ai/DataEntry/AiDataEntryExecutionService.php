<?php

namespace App\Services\Ai\DataEntry;

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiDataEntryBatchJob;
use App\Models\AiDataEntryBatch;
use App\Models\AiDataEntryChunk;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\DataEntryMutationCatalog;
use App\Support\TransactionAfterCommit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Chunked, resumable, auditable execution & compensation service for Stage 5A AI Data Entry batches.
 *
 * Guarantees:
 * - Zero arbitrary row-count caps; processes arbitrary batch sizes in bounded-memory chunks.
 * - Per-chunk `DB::transaction` atomicity + per-chunk kill-switch & RBAC re-verification.
 * - Honest `partial_completed` reporting if a later chunk fails (never false all-or-nothing).
 * - Continuation dispatch when time, memory, or chunk-per-job budgets are reached.
 * - Safe SoftDelete + before-snapshot compensation (`rollbackBatch`), never `forceDelete`.
 * - Global observer mute during chunk loops (`ModelChangeObserver::beginBulkMute()` / `endBulkMute()`)
 *   paired with lightweight `ModelChanged('AiDataEntryBatch', ...)` progress & completion events.
 */
class AiDataEntryExecutionService
{
    public function __construct(
        private DataEntryTableRegistry $tableRegistry,
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService,
        private AiToolExecutionLogger $logger
    ) {}

    /**
     * Execute a confirmed `data_entry` proposal (synchronously if <= sync_threshold, otherwise queued).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function executeProposal(
        User $user,
        AiMutationProposal $proposal,
        ?Request $request = null,
        array $options = []
    ): array {
        $proposal = $proposal->fresh(['dataEntryBatch']) ?? $proposal;
        $auditContext = $this->buildAuditContextSnapshot($request, is_array($options['audit_context'] ?? null) ? $options['audit_context'] : []);

        /** @var AiDataEntryBatch|null $batch */
        $batch = $proposal->dataEntryBatch;
        if (!$batch && !empty($proposal->normalized_payload['batch_uuid'])) {
            $batch = AiDataEntryBatch::query()
                ->where('uuid', (string) $proposal->normalized_payload['batch_uuid'])
                ->first();
        }

        if (!$batch) {
            $audit = $this->auditService->record('execution_failed', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'permission_granted' => false,
                'result_status' => 'failed',
                'error_message' => 'Linked AiDataEntryBatch record was not found.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 404,
                'code' => 'batch_not_found',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => 'Staged data-entry batch could not be found.',
            ];
        }

        if ($batch->status === AiDataEntryBatch::STATUS_COMPLETED && $proposal->status === AiMutationProposal::STATUS_EXECUTED) {
            return $this->buildIdempotentReplayResponse($user, $proposal, $batch, $request, $auditContext);
        }

        $gateError = $this->verifyBatchExecutionGuards($user, $batch, $proposal, $request, $auditContext);
        if ($gateError !== null) {
            return $gateError;
        }

        $syncThreshold = max(1, (int) config('ai_mutations.data_entry.sync_threshold', 100));
        $shouldQueue = ((int) $batch->valid_rows > $syncThreshold) || !empty($options['async']);

        if ($shouldQueue) {
            return $this->enqueueBatch($user, $batch, $proposal, $request, $auditContext);
        }

        return $this->processPendingChunks($user, $batch, $proposal, $auditContext, $request, false);
    }

    /**
     * Execute a queued `data_entry` proposal if dispatched via `ExecuteAiMutationProposalJob`.
     *
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    public function executeQueuedProposal(
        User $user,
        AiMutationProposal $proposal,
        array $auditContext = []
    ): array {
        $proposal = $proposal->fresh(['dataEntryBatch']) ?? $proposal;
        $batch = $proposal->dataEntryBatch;
        if (!$batch && !empty($proposal->normalized_payload['batch_uuid'])) {
            $batch = AiDataEntryBatch::query()
                ->where('uuid', (string) $proposal->normalized_payload['batch_uuid'])
                ->first();
        }

        if (!$batch) {
            return [
                'ok' => false,
                'status' => 404,
                'code' => 'batch_not_found',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'proposal' => $proposal->toClientPayload(true),
                'message' => 'Staged data-entry batch could not be found.',
            ];
        }

        return $this->executeQueuedBatch($user, $batch, $proposal, $auditContext);
    }

    /**
     * Execute pending chunks for a queued batch from `ExecuteAiDataEntryBatchJob`.
     *
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    public function executeQueuedBatch(
        User $user,
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal = null,
        array $auditContext = []
    ): array {
        $batch = $batch->fresh() ?? $batch;
        $proposal = $proposal ? ($proposal->fresh() ?? $proposal) : $batch->proposal;

        if ($batch->status === AiDataEntryBatch::STATUS_COMPLETED) {
            return $this->buildBatchSuccessResponse($batch, $proposal, null, true);
        }

        if ($batch->status === AiDataEntryBatch::STATUS_CANCELLED || $proposal?->status === AiMutationProposal::STATUS_CANCELLED) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => 'proposal_cancelled',
                'no_broadcast' => true,
                'executable' => true,
                'executed' => false,
                'batch' => $this->buildBatchStatusPayload($batch),
                'data_entry_batch' => $this->buildBatchStatusPayload($batch),
                'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
                'message' => 'Data entry batch was cancelled before execution.',
            ];
        }

        $gateError = $this->verifyBatchExecutionGuards($user, $batch, $proposal, null, $auditContext);
        if ($gateError !== null) {
            $this->markBatchBlockedOrFailed(
                $user,
                $batch,
                $proposal,
                (string) ($gateError['code'] ?? 'execution_denied'),
                (string) ($gateError['message'] ?? 'Execution blocked.'),
                $auditContext
            );

            return $gateError;
        }

        return $this->processPendingChunks($user, $batch, $proposal, $auditContext, null, true);
    }

    /**
     * Resume a `partial_completed`, `failed`, or paused batch from its remaining pending/failed chunks.
     *
     * @return array<string, mixed>
     */
    public function resumeBatch(
        User $user,
        AiDataEntryBatch $batch,
        ?Request $request = null,
        bool $async = false
    ): array {
        $batch = $batch->fresh() ?? $batch;
        $proposal = $batch->proposal;
        $auditContext = $this->buildAuditContextSnapshot($request);

        if ((int) $batch->user_id !== (int) $user->id) {
            $this->auditService->record('execution_denied', $user, array_merge($auditContext, [
                'proposal_id' => $proposal?->id,
                'proposal_uuid' => $proposal?->uuid,
                'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                'action_name' => 'data_entry.batch',
                'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => 'Cross-user batch resume denied.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'message' => 'You do not own this data entry batch.',
            ];
        }

        if (!$batch->isResumable()) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => 'batch_not_resumable',
                'batch' => $this->buildBatchStatusPayload($batch),
                'data_entry_batch' => $this->buildBatchStatusPayload($batch),
                'message' => "Batch cannot be resumed from status '{$batch->status}'.",
            ];
        }

        $gateError = $this->verifyBatchExecutionGuards($user, $batch, $proposal, $request, $auditContext);
        if ($gateError !== null) {
            return $gateError;
        }

        // Reset failed chunks to pending and clear previous failure tally on retried chunks
        $retriedRows = 0;
        DB::transaction(function () use ($batch, &$retriedRows): void {
            /** @var AiDataEntryBatch $lockedBatch */
            $lockedBatch = AiDataEntryBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            $failedChunks = AiDataEntryChunk::query()
                ->where('batch_id', $lockedBatch->id)
                ->where('status', AiDataEntryChunk::STATUS_FAILED)
                ->get();

            foreach ($failedChunks as $fc) {
                $retriedRows += (int) $fc->failed_count;
                $fc->status = AiDataEntryChunk::STATUS_PENDING;
                $fc->failed_count = 0;
                $fc->row_errors_json = null;
                $fc->save();
            }

            $lockedBatch->failed_count = max(0, (int) $lockedBatch->failed_count - $retriedRows);
            $lockedBatch->error_summary = null;
            $lockedBatch->finished_at = null;
            $lockedBatch->status = AiDataEntryBatch::STATUS_QUEUED;
            $lockedBatch->save();
        });

        $batch = $batch->fresh() ?? $batch;

        $this->auditService->record('data_entry_batch_resumed', $user, array_merge($auditContext, [
            'proposal_id' => $proposal?->id,
            'proposal_uuid' => $proposal?->uuid,
            'proposal_hash' => $proposal?->proposal_hash,
            'module_key' => DataEntryMutationCatalog::MODULE_KEY,
            'action_name' => 'data_entry.batch',
            'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
            'target_type' => $batch->target_table,
            'target_id' => $batch->uuid,
            'target_count' => (int) $batch->valid_rows,
            'permission_granted' => true,
            'result_status' => 'resumed',
            'result_summary' => [
                'batch_uuid' => $batch->uuid,
                'processed_chunks' => (int) $batch->processed_chunks,
                'total_chunks' => (int) $batch->total_chunks,
            ],
            'request' => $request,
        ]));

        $remainingRows = (int) AiDataEntryChunk::query()
            ->where('batch_id', $batch->id)
            ->where('status', AiDataEntryChunk::STATUS_PENDING)
            ->sum('row_count');

        $syncThreshold = max(1, (int) config('ai_mutations.data_entry.sync_threshold', 100));
        if ($async || $remainingRows > $syncThreshold) {
            $batchId = (int) $batch->id;
            $proposalId = $proposal ? (int) $proposal->id : null;
            $actorId = (int) $user->id;

            TransactionAfterCommit::run(null, static function () use ($batchId, $proposalId, $actorId, $auditContext): void {
                ExecuteAiDataEntryBatchJob::dispatch($batchId, $proposalId, $actorId, $auditContext, true)
                    ->onConnection((string) config('ai_mutations.queue_connection', 'database'))
                    ->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
            });

            $batchPayload = $this->buildBatchStatusPayload($batch);
            $this->broadcastBatchChange($user, 'queued', $batch, $batchPayload);

            return [
                'ok' => true,
                'status' => 202,
                'queued' => true,
                'resumed' => true,
                'batch' => $batchPayload,
                'data_entry_batch' => $batchPayload,
                'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
                'message' => "Resumed data entry batch '{$batch->target_table}' in background queue.",
                'snackbar' => $this->buildSnackbar($user, $batch, 'Data Entry Batch Resumed', "Resumed {$batch->target_table} ({$remainingRows} pending rows)", 'mdi-play-circle-outline'),
            ];
        }

        return $this->processPendingChunks($user, $batch, $proposal, $auditContext, $request, false);
    }

    /**
     * Compensate a completed or partial_completed batch via SoftDeletes + before-snapshot restoration.
     * NEVER performs forceDelete / hard delete.
     *
     * @return array<string, mixed>
     */
    public function rollbackBatch(
        User $user,
        AiDataEntryBatch $batch,
        ?Request $request = null
    ): array {
        $batch = $batch->fresh() ?? $batch;
        $proposal = $batch->proposal;
        $auditContext = $this->buildAuditContextSnapshot($request);

        if ((int) $batch->user_id !== (int) $user->id) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'message' => 'You do not own this data entry batch.',
            ];
        }

        if (!$this->guard->isKillSwitchEnabled() || !$this->guard->isExecutionGloballyAllowed()) {
            return [
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'message' => 'AI mutation execution is currently disabled; rollback cannot run.',
            ];
        }

        if (!$batch->canRollback()) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => 'rollback_not_available',
                'batch' => $this->buildBatchStatusPayload($batch),
                'data_entry_batch' => $this->buildBatchStatusPayload($batch),
                'message' => $batch->status === AiDataEntryBatch::STATUS_ROLLED_BACK
                    ? 'Batch has already been rolled back.'
                    : 'Batch has no committed inserts or updates to compensate.',
            ];
        }

        $permCheck = $this->tableRegistry->canUserMutateTable(
            $user,
            (string) $batch->target_table,
            (string) $batch->operation_type,
            max(1, (int) $batch->inserted_count + (int) $batch->updated_count)
        );
        if (empty($permCheck['allowed'])) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'execution_denied',
                'missing_permissions' => $permCheck['missing_permissions'] ?? [],
                'message' => (string) ($permCheck['reason'] ?? 'Missing permission to roll back this batch.'),
            ];
        }

        $adapter = $this->tableRegistry->resolve((string) $batch->target_table);

        $revertedInserted = 0;
        $revertedUpdated = 0;
        $skippedIds = [];
        $errors = [];

        ModelChangeObserver::beginBulkMute();
        try {
            $chunks = AiDataEntryChunk::query()
                ->where('batch_id', $batch->id)
                ->where('status', AiDataEntryChunk::STATUS_COMPLETED)
                ->orderByDesc('chunk_index')
                ->get();

            foreach ($chunks as $chunk) {
                DB::transaction(function () use (
                    $chunk,
                    $adapter,
                    &$revertedInserted,
                    &$revertedUpdated,
                    &$skippedIds,
                    &$errors
                ): void {
                    $snapshots = is_array($chunk->before_snapshots_json) ? $chunk->before_snapshots_json : [];
                    if (!empty($snapshots)) {
                        $updRes = $adapter->compensateUpdatedSnapshots($snapshots);
                        $revertedUpdated += (int) ($updRes['reverted_count'] ?? 0);
                        $skippedIds = array_merge($skippedIds, (array) ($updRes['skipped_ids'] ?? []));
                        $errors = array_merge($errors, (array) ($updRes['errors'] ?? []));
                    }

                    $insertedIds = is_array($chunk->inserted_ids_json) ? $chunk->inserted_ids_json : [];
                    if (!empty($insertedIds)) {
                        $insRes = $adapter->compensateInsertedIds($insertedIds);
                        $revertedInserted += (int) ($insRes['reverted_count'] ?? 0);
                        $skippedIds = array_merge($skippedIds, (array) ($insRes['skipped_ids'] ?? []));
                        $errors = array_merge($errors, (array) ($insRes['errors'] ?? []));
                    }

                    $chunk->status = AiDataEntryChunk::STATUS_ROLLED_BACK;
                    $chunk->rolled_back_at = now()->utc()->setMicrosecond(0);
                    $chunk->save();
                });
            }
        } finally {
            ModelChangeObserver::endBulkMute();
        }

        $totalReverted = $revertedInserted + $revertedUpdated;
        $compensationLog = [
            'reverted_inserted' => $revertedInserted,
            'reverted_updated' => $revertedUpdated,
            'total_reverted' => $totalReverted,
            'skipped_ids' => array_values(array_unique($skippedIds)),
            'errors' => array_slice($errors, 0, 50),
            'rolled_back_by' => (int) $user->id,
            'rolled_back_at' => now()->utc()->setMicrosecond(0)->toIso8601String(),
        ];

        $batch->status = AiDataEntryBatch::STATUS_ROLLED_BACK;
        $batch->rolled_back_count = $totalReverted;
        $batch->rolled_back_at = now()->utc()->setMicrosecond(0);
        $batch->compensation_log_json = $compensationLog;
        $batch->save();
        $batch = $batch->fresh() ?? $batch;

        $audit = $this->auditService->record('data_entry_batch_rolled_back', $user, array_merge($auditContext, [
            'proposal_id' => $proposal?->id,
            'proposal_uuid' => $proposal?->uuid,
            'proposal_hash' => $proposal?->proposal_hash,
            'module_key' => DataEntryMutationCatalog::MODULE_KEY,
            'action_name' => 'data_entry.batch',
            'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
            'target_type' => $batch->target_table,
            'target_id' => $batch->uuid,
            'target_count' => $totalReverted,
            'permission_granted' => true,
            'result_status' => 'rolled_back',
            'result_summary' => $compensationLog,
            'request' => $request,
        ]));

        $batchPayload = $this->buildBatchStatusPayload($batch);
        $this->syncProposalPreviewWithBatch($proposal, $batchPayload, [
            'rolled_back' => true,
            'rolled_back_count' => $totalReverted,
            'rollback_audit_ref' => $audit->audit_ref,
        ]);

        $this->broadcastBatchChange($user, 'rolled_back', $batch, $batchPayload);

        return [
            'ok' => true,
            'status' => 200,
            'rolled_back' => true,
            'audit_ref' => $audit->audit_ref,
            'batch' => $batchPayload,
            'data_entry_batch' => $batchPayload,
            'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal->fresh() ?? $proposal, $batch) : null,
            'message' => "Rolled back {$totalReverted} record(s) in '{$batch->target_table}' via soft-delete/snapshot compensation.",
            'snackbar' => $this->buildSnackbar(
                $user,
                $batch,
                'Data Entry Batch Rolled Back',
                "{$batch->target_table}: {$totalReverted} record(s) compensated",
                'mdi-backup-restore',
                '#ef4444'
            ),
        ];
    }

    /**
     * Handle queued worker failure cleanly without emitting per-row broadcasts.
     *
     * @param array<string, mixed> $auditContext
     */
    public function handleWorkerFailure(
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        ?User $actor,
        string $code,
        string $rawMessage,
        array $auditContext = [],
        string $eventType = 'execution_worker_failed'
    ): void {
        $sanitized = $this->logger->sanitizeError($rawMessage);
        $freshBatch = $batch->fresh() ?? $batch;

        if (in_array($freshBatch->status, [
            AiDataEntryBatch::STATUS_COMPLETED,
            AiDataEntryBatch::STATUS_ROLLED_BACK,
            AiDataEntryBatch::STATUS_CANCELLED,
        ], true)) {
            return;
        }

        $targetBatchStatus = ((int) $freshBatch->processed_chunks > 0 || (int) $freshBatch->inserted_count > 0 || (int) $freshBatch->updated_count > 0)
            ? AiDataEntryBatch::STATUS_PARTIAL_COMPLETED
            : AiDataEntryBatch::STATUS_FAILED;

        $freshBatch->status = $targetBatchStatus;
        $freshBatch->error_summary = $sanitized;
        $freshBatch->finished_at = now()->utc()->setMicrosecond(0);
        $freshBatch->save();

        $batchPayload = $this->buildBatchStatusPayload($freshBatch);
        $this->syncProposalPreviewWithBatch($proposal, $batchPayload, [
            'ok' => false,
            'executed' => false,
            'partial_completed' => $targetBatchStatus === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
            'code' => $code,
            'message' => $sanitized,
        ], AiMutationProposal::STATUS_FAILED);

        if ($actor !== null) {
            try {
                $this->auditService->record($eventType, $actor, array_merge($auditContext, [
                    'proposal_id' => $proposal?->id,
                    'proposal_uuid' => $proposal?->uuid,
                    'proposal_hash' => $proposal?->proposal_hash,
                    'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                    'action_name' => 'data_entry.batch',
                    'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                    'target_type' => $freshBatch->target_table,
                    'target_id' => $freshBatch->uuid,
                    'target_count' => (int) $freshBatch->valid_rows,
                    'permission_granted' => false,
                    'result_status' => 'failed',
                    'error_message' => $sanitized,
                ]));
            } catch (Throwable) {
                // Never crash failed() handler
            }

            $this->broadcastBatchChange($actor, $targetBatchStatus, $freshBatch, $batchPayload);
        }
    }

    /**
     * Build enriched client-safe batch status payload matching Wave 2B UI contract.
     *
     * @return array<string, mixed>
     */
    public function buildBatchStatusPayload(AiDataEntryBatch $batch): array
    {
        $payload = $batch->toStatusPayload();
        $payload['chunk_size'] = max(1, (int) config('ai_mutations.data_entry.chunk_size', 100));
        $payload['estimated_chunks'] = (int) $batch->total_chunks;

        $chunkErrors = [];
        $failedChunks = AiDataEntryChunk::query()
            ->where('batch_id', $batch->id)
            ->where('status', AiDataEntryChunk::STATUS_FAILED)
            ->orderBy('chunk_index')
            ->limit(25)
            ->get(['chunk_index', 'start_row', 'end_row', 'row_errors_json']);

        foreach ($failedChunks as $fc) {
            foreach ((array) ($fc->row_errors_json ?? []) as $err) {
                $chunkErrors[] = is_array($err)
                    ? array_merge(['chunk_index' => (int) $fc->chunk_index, 'start_row' => (int) $fc->start_row, 'end_row' => (int) $fc->end_row], $err)
                    : ['chunk_index' => (int) $fc->chunk_index, 'error' => (string) $err];
                if (count($chunkErrors) >= 50) {
                    break 2;
                }
            }
        }

        $payload['chunk_errors'] = $chunkErrors;

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function attachBatchToProposalPayload(AiMutationProposal $proposal, ?AiDataEntryBatch $batch = null): array
    {
        $payload = $proposal->toClientPayload(true);
        $resolvedBatch = $batch ?? $proposal->dataEntryBatch;
        if ($resolvedBatch) {
            $payload['data_entry_batch'] = $this->buildBatchStatusPayload($resolvedBatch);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    private function enqueueBatch(
        User $user,
        AiDataEntryBatch $batch,
        AiMutationProposal $proposal,
        ?Request $request,
        array $auditContext
    ): array {
        $audit = DB::transaction(function () use ($user, $batch, $proposal, $request, $auditContext) {
            /** @var AiMutationProposal $lockedProposal */
            $lockedProposal = AiMutationProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            /** @var AiDataEntryBatch $lockedBatch */
            $lockedBatch = AiDataEntryBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            if ($lockedProposal->status === AiMutationProposal::STATUS_CONFIRMED) {
                $lockedProposal->status = AiMutationProposal::STATUS_QUEUED;
                $lockedProposal->save();
            }

            $lockedBatch->status = AiDataEntryBatch::STATUS_QUEUED;
            $lockedBatch->started_at ??= now()->utc()->setMicrosecond(0);
            $lockedBatch->save();

            $auditRecord = $this->auditService->record('mutation_queued', $user, array_merge($auditContext, [
                'proposal_id' => $lockedProposal->id,
                'proposal_uuid' => $lockedProposal->uuid,
                'proposal_hash' => $lockedProposal->proposal_hash,
                'agent_run_id' => $lockedProposal->agent_run_id,
                'idempotency_key' => $lockedProposal->idempotency_key,
                'permission_granted' => true,
                'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                'action_name' => $lockedProposal->action_name,
                'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                'target_type' => $lockedBatch->target_table,
                'target_id' => $lockedBatch->uuid,
                'target_count' => (int) $lockedBatch->valid_rows,
                'result_status' => 'queued',
                'result_summary' => [
                    'ok' => true,
                    'status' => AiDataEntryBatch::STATUS_QUEUED,
                    'batch_uuid' => $lockedBatch->uuid,
                    'total_rows' => (int) $lockedBatch->total_rows,
                    'valid_rows' => (int) $lockedBatch->valid_rows,
                    'total_chunks' => (int) $lockedBatch->total_chunks,
                ],
                'request' => $request,
            ]));

            $batchId = (int) $lockedBatch->id;
            $proposalId = (int) $lockedProposal->id;
            $actorId = (int) $user->id;

            TransactionAfterCommit::run(null, static function () use ($batchId, $proposalId, $actorId, $auditContext): void {
                ExecuteAiDataEntryBatchJob::dispatch($batchId, $proposalId, $actorId, $auditContext, false)
                    ->onConnection((string) config('ai_mutations.queue_connection', 'database'))
                    ->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
            });

            return $auditRecord;
        });

        $batch = $batch->fresh() ?? $batch;
        $proposal = $proposal->fresh() ?? $proposal;
        $batchPayload = $this->buildBatchStatusPayload($batch);
        $this->syncProposalPreviewWithBatch($proposal, $batchPayload);

        return [
            'ok' => true,
            'status' => 202,
            'queued' => true,
            'executable' => true,
            'executed' => false,
            'audit_ref' => $audit->audit_ref,
            'batch' => $batchPayload,
            'data_entry_batch' => $batchPayload,
            'proposal' => $this->attachBatchToProposalPayload($proposal->fresh() ?? $proposal, $batch),
            'message' => "Bulk data entry queued for '{$batch->target_table}' ({$batch->valid_rows} row(s) in {$batch->total_chunks} chunk(s)).",
            'snackbar' => $this->buildSnackbar(
                $user,
                $batch,
                'Bulk Data Entry Queued',
                "{$batch->target_table}: {$batch->valid_rows} rows ({$batch->total_chunks} chunks)",
                'mdi-progress-clock'
            ),
        ];
    }

    /**
     * Process pending chunks sequentially within bounded per-job time, memory, and chunk budgets.
     *
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    private function processPendingChunks(
        User $user,
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        array $auditContext,
        ?Request $request,
        bool $isQueuedWorker
    ): array {
        $stagingDisk = (string) config('ai_mutations.data_entry.staging_disk', 'local');
        $maxChunksPerJob = max(1, (int) config('ai_mutations.data_entry.max_chunks_per_job', 50));
        $memoryLimitBytes = max(64, (int) config('ai_mutations.data_entry.chunk_memory_mb', 192)) * 1024 * 1024;
        $timeBudgetSec = max(5, (int) config('ai_mutations.data_entry.chunk_time_budget_seconds', 45));
        $startedAtTs = microtime(true);

        $adapter = $this->tableRegistry->resolve((string) $batch->target_table);
        $adapterContext = [
            'actor' => $user,
            'user_id' => (int) $user->id,
            'operation_type' => (string) $batch->operation_type,
            'duplicate_policy' => (string) $batch->duplicate_policy,
        ];

        $batch->status = AiDataEntryBatch::STATUS_RUNNING;
        $batch->started_at ??= now()->utc()->setMicrosecond(0);
        $batch->save();

        if ($proposal && in_array($proposal->status, [AiMutationProposal::STATUS_CONFIRMED, AiMutationProposal::STATUS_QUEUED], true)) {
            $proposal->status = AiMutationProposal::STATUS_EXECUTING;
            $proposal->save();
        }

        $chunksThisRun = 0;

        ModelChangeObserver::beginBulkMute();
        try {
            $pendingChunks = AiDataEntryChunk::query()
                ->where('batch_id', $batch->id)
                ->where('status', AiDataEntryChunk::STATUS_PENDING)
                ->orderBy('chunk_index')
                ->get();

            foreach ($pendingChunks as $chunk) {
                $elapsed = microtime(true) - $startedAtTs;
                if (
                    $chunksThisRun > 0
                    && ($chunksThisRun >= $maxChunksPerJob || $elapsed >= $timeBudgetSec || memory_get_usage(true) >= $memoryLimitBytes)
                ) {
                    $batch->status = AiDataEntryBatch::STATUS_QUEUED;
                    $batch->save();

                    $batchId = (int) $batch->id;
                    $proposalId = $proposal ? (int) $proposal->id : null;
                    $actorId = (int) $user->id;

                    TransactionAfterCommit::run(null, static function () use ($batchId, $proposalId, $actorId, $auditContext): void {
                        ExecuteAiDataEntryBatchJob::dispatch($batchId, $proposalId, $actorId, $auditContext, true)
                            ->onConnection((string) config('ai_mutations.queue_connection', 'database'))
                            ->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
                    });

                    $batchPayload = $this->buildBatchStatusPayload($batch);
                    $this->broadcastBatchChange($user, 'progress', $batch, $batchPayload);

                    return [
                        'ok' => true,
                        'status' => 202,
                        'queued' => true,
                        'continuing' => true,
                        'executable' => true,
                        'executed' => false,
                        'batch' => $batchPayload,
                        'data_entry_batch' => $batchPayload,
                        'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
                        'message' => "Processed {$batch->processed_chunks}/{$batch->total_chunks} chunks; continuing in next worker slice.",
                    ];
                }

                // Per-chunk security guard re-check (kill switch + execution_allowed + permissions)
                $chunkGuard = $this->verifyBatchExecutionGuards($user, $batch, $proposal, $request, $auditContext);
                if ($chunkGuard !== null) {
                    $this->markBatchBlockedOrFailed(
                        $user,
                        $batch,
                        $proposal,
                        (string) ($chunkGuard['code'] ?? 'execution_denied'),
                        (string) ($chunkGuard['message'] ?? 'Execution blocked during chunk execution.'),
                        $auditContext
                    );

                    return $chunkGuard;
                }

                try {
                    $chunkOutcome = $this->executeSingleChunk($batch, $chunk, $adapter, $adapterContext, $stagingDisk);
                    $batch = $chunkOutcome['batch'];
                    $chunksThisRun++;
                } catch (Throwable $e) {
                    $sanitizedErr = $this->logger->sanitizeError($e->getMessage()) ?: 'Chunk execution failed.';
                    $rowNumErrors = [['chunk_index' => (int) $chunk->chunk_index, 'error' => $sanitizedErr]];

                    $chunk->status = AiDataEntryChunk::STATUS_FAILED;
                    $chunk->failed_count = (int) $chunk->row_count;
                    $chunk->row_errors_json = $rowNumErrors;
                    $chunk->finished_at = now()->utc()->setMicrosecond(0);
                    $chunk->save();

                    $batch = $batch->fresh() ?? $batch;
                    $hasPriorCommits = (int) $batch->processed_chunks > 0
                        || (int) $batch->inserted_count > 0
                        || (int) $batch->updated_count > 0;

                    $batchStatus = $hasPriorCommits
                        ? AiDataEntryBatch::STATUS_PARTIAL_COMPLETED
                        : AiDataEntryBatch::STATUS_FAILED;

                    $batch->status = $batchStatus;
                    $batch->failed_count = (int) $batch->failed_count + (int) $chunk->row_count;
                    $batch->error_summary = $sanitizedErr;
                    $batch->finished_at = now()->utc()->setMicrosecond(0);
                    $batch->save();
                    $batch = $batch->fresh() ?? $batch;

                    $audit = $this->auditService->record('data_entry_chunk_failed', $user, array_merge($auditContext, [
                        'proposal_id' => $proposal?->id,
                        'proposal_uuid' => $proposal?->uuid,
                        'proposal_hash' => $proposal?->proposal_hash,
                        'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                        'action_name' => 'data_entry.batch',
                        'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                        'target_type' => $batch->target_table,
                        'target_id' => $batch->uuid,
                        'target_count' => (int) $chunk->row_count,
                        'permission_granted' => true,
                        'result_status' => $batchStatus,
                        'result_summary' => [
                            'batch_uuid' => $batch->uuid,
                            'chunk_index' => (int) $chunk->chunk_index,
                            'processed_chunks' => (int) $batch->processed_chunks,
                            'total_chunks' => (int) $batch->total_chunks,
                            'inserted_count' => (int) $batch->inserted_count,
                            'updated_count' => (int) $batch->updated_count,
                            'skipped_count' => (int) $batch->skipped_count,
                            'failed_count' => (int) $batch->failed_count,
                        ],
                        'error_message' => $sanitizedErr,
                        'request' => $request,
                    ]));

                    $batchPayload = $this->buildBatchStatusPayload($batch);
                    $this->syncProposalPreviewWithBatch($proposal, $batchPayload, [
                        'ok' => false,
                        'executed' => false,
                        'partial_completed' => $batchStatus === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
                        'code' => 'chunk_execution_failed',
                        'audit_ref' => $audit->audit_ref,
                        'message' => $sanitizedErr,
                    ], AiMutationProposal::STATUS_FAILED);

                    $this->broadcastBatchChange($user, $batchStatus, $batch, $batchPayload);
                    if ($proposal && $isQueuedWorker) {
                        $this->broadcastProposalChange($user, 'failed', $proposal->fresh() ?? $proposal, $batch);
                    }

                    return [
                        'ok' => false,
                        'status' => 422,
                        'code' => $batchStatus === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED ? 'partial_completed' : 'chunk_execution_failed',
                        'executable' => true,
                        'executed' => false,
                        'partial_completed' => $batchStatus === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
                        'audit_ref' => $audit->audit_ref,
                        'batch' => $batchPayload,
                        'data_entry_batch' => $batchPayload,
                        'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal->fresh() ?? $proposal, $batch) : null,
                        'message' => $hasPriorCommits
                            ? "Batch partially completed ({$batch->processed_chunks}/{$batch->total_chunks} chunks committed) before chunk #{$chunk->chunk_index} failed: {$sanitizedErr}"
                            : "Batch execution failed at chunk #{$chunk->chunk_index}: {$sanitizedErr}",
                        'snackbar' => $this->buildSnackbar(
                            $user,
                            $batch,
                            $hasPriorCommits ? 'Data Entry Partial Completion' : 'Data Entry Failed',
                            "{$batch->target_table}: {$batch->inserted_count} inserted, {$batch->updated_count} updated, {$batch->failed_count} failed",
                            'mdi-alert-circle-outline',
                            $hasPriorCommits ? '#f59e0b' : '#ef4444'
                        ),
                    ];
                }

                // Lightweight per-chunk progress WebSocket event (observer is bulk-muted)
                $progressPayload = $this->buildBatchStatusPayload($batch);
                $this->broadcastBatchChange($user, 'progress', $batch, $progressPayload);
            }
        } finally {
            ModelChangeObserver::endBulkMute();
        }

        // All chunks processed cleanly
        $batch = $batch->fresh() ?? $batch;
        $batch->status = AiDataEntryBatch::STATUS_COMPLETED;
        $batch->finished_at = now()->utc()->setMicrosecond(0);
        $batch->error_summary = null;
        $batch->save();
        $batch = $batch->fresh() ?? $batch;

        $audit = $this->auditService->record('mutation_executed', $user, array_merge($auditContext, [
            'proposal_id' => $proposal?->id,
            'proposal_uuid' => $proposal?->uuid,
            'proposal_hash' => $proposal?->proposal_hash,
            'agent_run_id' => $proposal?->agent_run_id,
            'idempotency_key' => $proposal?->idempotency_key,
            'permissions_checked' => ['ai.mutations.execute', 'data_entry:' . $batch->target_table],
            'permission_granted' => true,
            'module_key' => DataEntryMutationCatalog::MODULE_KEY,
            'action_name' => 'data_entry.batch',
            'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
            'target_type' => $batch->target_table,
            'target_id' => $batch->uuid,
            'target_count' => (int) $batch->inserted_count + (int) $batch->updated_count,
            'after_snapshot' => [
                'batch_uuid' => $batch->uuid,
                'target_table' => $batch->target_table,
                'operation_type' => $batch->operation_type,
                'duplicate_policy' => $batch->duplicate_policy,
                'is_synthetic' => (bool) $batch->is_synthetic,
                'inserted_count' => (int) $batch->inserted_count,
                'updated_count' => (int) $batch->updated_count,
                'skipped_count' => (int) $batch->skipped_count,
                'total_chunks' => (int) $batch->total_chunks,
                'canonical_hash' => $batch->canonical_hash,
            ],
            'result_status' => 'executed',
            'result_summary' => [
                'ok' => true,
                'batch_uuid' => $batch->uuid,
                'inserted_count' => (int) $batch->inserted_count,
                'updated_count' => (int) $batch->updated_count,
                'skipped_count' => (int) $batch->skipped_count,
                'processed_chunks' => (int) $batch->processed_chunks,
            ],
            'request' => $request,
        ]));

        $batchPayload = $this->buildBatchStatusPayload($batch);
        $this->syncProposalPreviewWithBatch($proposal, $batchPayload, [
            'ok' => true,
            'executed' => true,
            'audit_ref' => $audit->audit_ref,
            'inserted_count' => (int) $batch->inserted_count,
            'updated_count' => (int) $batch->updated_count,
            'skipped_count' => (int) $batch->skipped_count,
            'executed_at' => now()->utc()->setMicrosecond(0)->toIso8601String(),
        ], AiMutationProposal::STATUS_EXECUTED);

        $this->broadcastBatchChange($user, 'completed', $batch, $batchPayload);
        if ($proposal && $isQueuedWorker) {
            $this->broadcastProposalChange($user, 'executed', $proposal->fresh() ?? $proposal, $batch);
        }

        return $this->buildBatchSuccessResponse($batch, $proposal?->fresh() ?? $proposal, $audit->audit_ref, false, $user);
    }

    /**
     * Execute a single chunk atomically inside `DB::transaction`.
     *
     * @param array<string, mixed> $adapterContext
     * @return array{batch: AiDataEntryBatch, chunk: AiDataEntryChunk}
     */
    private function executeSingleChunk(
        AiDataEntryBatch $batch,
        AiDataEntryChunk $chunk,
        DataEntryAdapterInterface $adapter,
        array $adapterContext,
        string $stagingDisk
    ): array {
        $payloadPath = (string) $chunk->chunk_payload_path;
        if ($payloadPath === '' || !Storage::disk($stagingDisk)->exists($payloadPath)) {
            throw new RuntimeException("Staged chunk payload '{$payloadPath}' is missing from disk.");
        }

        $rawJson = (string) Storage::disk($stagingDisk)->get($payloadPath);
        if (!hash_equals((string) $chunk->checksum, hash('sha256', $rawJson))) {
            throw new RuntimeException("Checksum mismatch for chunk #{$chunk->chunk_index}; staged payload may be corrupted.");
        }

        /** @var array<int, array<string, mixed>> $items */
        $items = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        unset($rawJson);

        return DB::transaction(function () use ($batch, $chunk, $items, $adapter, $adapterContext): array {
            /** @var AiDataEntryBatch $lockedBatch */
            $lockedBatch = AiDataEntryBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            /** @var AiDataEntryChunk $lockedChunk */
            $lockedChunk = AiDataEntryChunk::query()->whereKey($chunk->id)->lockForUpdate()->firstOrFail();

            if ($lockedChunk->status === AiDataEntryChunk::STATUS_COMPLETED) {
                return ['batch' => $lockedBatch, 'chunk' => $lockedChunk];
            }

            $lockedChunk->status = AiDataEntryChunk::STATUS_RUNNING;
            $lockedChunk->attempts = (int) $lockedChunk->attempts + 1;
            $lockedChunk->started_at = now()->utc()->setMicrosecond(0);
            $lockedChunk->save();

            $insertedIds = [];
            $beforeSnapshots = [];
            $inserted = 0;
            $updated = 0;
            $skipped = 0;

            $operation = (string) $lockedBatch->operation_type;
            $policy = (string) $lockedBatch->duplicate_policy;

            foreach ($items as $entry) {
                $rowNumber = (int) ($entry['row_number'] ?? 0);
                $normalized = is_array($entry['data'] ?? null) ? $entry['data'] : $entry;

                $existing = $adapter->findDuplicate($normalized, $adapterContext);

                if ($existing !== null) {
                    if ($operation === AiDataEntryBatch::OP_INSERT && $policy === AiDataEntryBatch::DUPLICATE_REJECT) {
                        throw ValidationException::withMessages([
                            'duplicate' => ["Row {$rowNumber}: Duplicate record exists in '{$adapter->tableName()}' (duplicate_policy=reject)."],
                        ]);
                    }

                    if ($operation === AiDataEntryBatch::OP_INSERT && $policy === AiDataEntryBatch::DUPLICATE_SKIP) {
                        $skipped++;
                        continue;
                    }

                    // policy=update, upsert, or update operation
                    $beforeSnapshots[] = $adapter->captureBeforeSnapshot($existing);
                    $adapter->updateRow($existing, $normalized, $adapterContext);
                    $updated++;
                    continue;
                }

                if ($operation === AiDataEntryBatch::OP_UPDATE) {
                    if ($policy === AiDataEntryBatch::DUPLICATE_SKIP) {
                        $skipped++;
                        continue;
                    }

                    throw ValidationException::withMessages([
                        'record' => ["Row {$rowNumber}: Target record not found in '{$adapter->tableName()}' for update."],
                    ]);
                }

                $created = $adapter->insertRow($normalized, $adapterContext);
                $insertedIds[] = $created->getKey();
                $inserted++;
            }

            $lockedChunk->status = AiDataEntryChunk::STATUS_COMPLETED;
            $lockedChunk->inserted_ids_json = $insertedIds;
            $lockedChunk->before_snapshots_json = $beforeSnapshots;
            $lockedChunk->inserted_count = $inserted;
            $lockedChunk->updated_count = $updated;
            $lockedChunk->skipped_count = $skipped;
            $lockedChunk->failed_count = 0;
            $lockedChunk->row_errors_json = null;
            $lockedChunk->finished_at = now()->utc()->setMicrosecond(0);
            $lockedChunk->save();

            $lockedBatch->processed_chunks = (int) $lockedBatch->processed_chunks + 1;
            $lockedBatch->inserted_count = (int) $lockedBatch->inserted_count + $inserted;
            $lockedBatch->updated_count = (int) $lockedBatch->updated_count + $updated;
            $lockedBatch->skipped_count = (int) $lockedBatch->skipped_count + $skipped;
            $lockedBatch->save();

            return ['batch' => $lockedBatch->fresh() ?? $lockedBatch, 'chunk' => $lockedChunk];
        });
    }

    /**
     * Verify kill switch, execution_allowed, production synthetic lock, and table/mutation permissions.
     *
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>|null
     */
    private function verifyBatchExecutionGuards(
        User $user,
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        ?Request $request,
        array $auditContext
    ): ?array {
        if (!$this->guard->isKillSwitchEnabled()) {
            return [
                'ok' => false,
                'status' => 423,
                'code' => 'kill_switch_blocked',
                'executable' => true,
                'executed' => false,
                'message' => 'AI mutations are disabled by the global kill switch.',
            ];
        }

        if (!$this->guard->isExecutionGloballyAllowed()) {
            $reason = app()->environment('production')
                ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'executable' => true,
                'executed' => false,
                'message' => $reason,
            ];
        }

        if ($batch->is_synthetic && app()->environment('production') && !config('ai_mutations.data_entry.allow_synthetic_in_production', false)) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'synthetic_blocked_in_production',
                'executable' => false,
                'executed' => false,
                'message' => 'Synthetic test batches are strictly blocked in production environments.',
            ];
        }

        $permCheck = $this->tableRegistry->canUserMutateTable(
            $user,
            (string) $batch->target_table,
            (string) $batch->operation_type,
            max(1, (int) $batch->valid_rows)
        );

        if (empty($permCheck['allowed'])) {
            $audit = $this->auditService->record('execution_denied', $user, array_merge($auditContext, [
                'proposal_id' => $proposal?->id,
                'proposal_uuid' => $proposal?->uuid,
                'proposal_hash' => $proposal?->proposal_hash,
                'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                'action_name' => 'data_entry.batch',
                'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                'target_type' => $batch->target_table,
                'target_id' => $batch->uuid,
                'permissions_checked' => array_values(array_unique(array_merge(
                    $permCheck['required_mutation_permissions'] ?? [],
                    $permCheck['required_table_permissions'] ?? []
                ))),
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => (string) ($permCheck['reason'] ?? 'Execution denied.'),
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'execution_denied',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'missing_permissions' => $permCheck['missing_permissions'] ?? [],
                'message' => (string) ($permCheck['reason'] ?? 'Execution denied.'),
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $auditContext
     */
    private function markBatchBlockedOrFailed(
        User $user,
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        string $code,
        string $message,
        array $auditContext
    ): void {
        $batch = $batch->fresh() ?? $batch;
        if (in_array($batch->status, [AiDataEntryBatch::STATUS_COMPLETED, AiDataEntryBatch::STATUS_ROLLED_BACK, AiDataEntryBatch::STATUS_CANCELLED], true)) {
            return;
        }

        $targetStatus = ((int) $batch->processed_chunks > 0 || (int) $batch->inserted_count > 0 || (int) $batch->updated_count > 0)
            ? AiDataEntryBatch::STATUS_PARTIAL_COMPLETED
            : AiDataEntryBatch::STATUS_FAILED;

        $batch->status = $targetStatus;
        $batch->error_summary = $this->logger->sanitizeError($message);
        $batch->finished_at = now()->utc()->setMicrosecond(0);
        $batch->save();

        $batchPayload = $this->buildBatchStatusPayload($batch);
        $this->syncProposalPreviewWithBatch($proposal, $batchPayload, [
            'ok' => false,
            'executed' => false,
            'partial_completed' => $targetStatus === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
            'code' => $code,
            'message' => $batch->error_summary,
        ], AiMutationProposal::STATUS_FAILED);

        $this->broadcastBatchChange($user, $targetStatus, $batch, $batchPayload);
    }

    /**
     * @param array<string, mixed> $batchPayload
     * @param array<string, mixed>|null $executionResult
     */
    private function syncProposalPreviewWithBatch(
        ?AiMutationProposal $proposal,
        array $batchPayload,
        ?array $executionResult = null,
        ?string $targetProposalStatus = null
    ): void {
        if (!$proposal) {
            return;
        }

        try {
            DB::transaction(function () use ($proposal, $batchPayload, $executionResult, $targetProposalStatus): void {
                /** @var AiMutationProposal|null $locked */
                $locked = AiMutationProposal::query()->whereKey($proposal->id)->lockForUpdate()->first();
                if (!$locked) {
                    return;
                }

                $preview = is_array($locked->preview_summary) ? $locked->preview_summary : [];
                $preview['data_entry_batch'] = $batchPayload;
                if ($executionResult !== null) {
                    $preview['execution_result'] = $this->logger->sanitizeArguments($executionResult);
                }
                $locked->preview_summary = $preview;

                if (
                    $targetProposalStatus !== null
                    && $locked->status !== $targetProposalStatus
                    && in_array($locked->status, [
                        AiMutationProposal::STATUS_CONFIRMED,
                        AiMutationProposal::STATUS_QUEUED,
                        AiMutationProposal::STATUS_EXECUTING,
                    ], true)
                ) {
                    $locked->status = $targetProposalStatus;
                }

                $locked->save();
            });
        } catch (Throwable $e) {
            Log::warning('[AiDataEntryExecutionService] Failed to sync proposal preview_summary: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBatchSuccessResponse(
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        ?string $auditRef = null,
        bool $idempotentReplay = false,
        ?User $actor = null
    ): array {
        $batchPayload = $this->buildBatchStatusPayload($batch);
        $message = "Data entry batch completed for '{$batch->target_table}': {$batch->inserted_count} inserted, {$batch->updated_count} updated, {$batch->skipped_count} skipped.";

        $resp = [
            'ok' => true,
            'status' => 200,
            'executable' => true,
            'executed' => true,
            'queued' => false,
            'idempotent_replay' => $idempotentReplay,
            'audit_ref' => $auditRef,
            'batch' => $batchPayload,
            'data_entry_batch' => $batchPayload,
            'execution_result' => [
                'ok' => true,
                'executed' => true,
                'batch_uuid' => $batch->uuid,
                'target_table' => $batch->target_table,
                'inserted_count' => (int) $batch->inserted_count,
                'updated_count' => (int) $batch->updated_count,
                'skipped_count' => (int) $batch->skipped_count,
                'audit_ref' => $auditRef,
            ],
            'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
            'message' => $message,
        ];

        if ($actor !== null) {
            $resp['snackbar'] = $this->buildSnackbar(
                $actor,
                $batch,
                'Data Entry Completed',
                "{$batch->target_table}: {$batch->inserted_count} inserted, {$batch->updated_count} updated, {$batch->skipped_count} skipped",
                'mdi-database-check-outline',
                '#22c55e'
            );
        }

        return $resp;
    }

    /**
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    private function buildIdempotentReplayResponse(
        User $user,
        AiMutationProposal $proposal,
        AiDataEntryBatch $batch,
        ?Request $request,
        array $auditContext
    ): array {
        $audit = $this->auditService->record('execution_idempotent_replay', $user, array_merge($auditContext, [
            'proposal_id' => $proposal->id,
            'proposal_uuid' => $proposal->uuid,
            'proposal_hash' => $proposal->proposal_hash,
            'agent_run_id' => $proposal->agent_run_id,
            'idempotency_key' => $proposal->idempotency_key,
            'permission_granted' => true,
            'module_key' => $proposal->module_key,
            'action_name' => $proposal->action_name,
            'domain_service' => $proposal->domain_service,
            'target_type' => $batch->target_table,
            'target_id' => $batch->uuid,
            'target_count' => (int) $batch->valid_rows,
            'result_status' => 'replayed',
            'result_summary' => ['idempotent_replay' => true, 'batch_uuid' => $batch->uuid],
            'request' => $request,
        ]));

        return $this->buildBatchSuccessResponse($batch, $proposal, $audit->audit_ref, true, $user);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSnackbar(
        User $user,
        AiDataEntryBatch $batch,
        string $title,
        string $subtitle,
        string $icon,
        string $color = '#42A5F5'
    ): array {
        return [
            'show' => true,
            'title' => $title,
            'subtitle' => $subtitle,
            'batch_uuid' => $batch->uuid,
            'proposal_uuid' => $batch->proposal?->uuid,
            'executable' => true,
            'executed' => $batch->status === AiDataEntryBatch::STATUS_COMPLETED,
            'queued' => $batch->status === AiDataEntryBatch::STATUS_QUEUED,
            'actor_name' => $user->name,
            'color' => $color,
            'icon' => $icon,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * @param array<string, mixed> $batchPayload
     */
    private function broadcastBatchChange(User $user, string $action, AiDataEntryBatch $batch, array $batchPayload): void
    {
        try {
            broadcast(new ModelChanged(
                'AiDataEntryBatch',
                $action,
                (int) $batch->id,
                $user->name,
                $batchPayload,
                $user->id,
                'ai.mutations.propose',
                ['App.Models.User.' . $user->id]
            ));
        } catch (Throwable $e) {
            Log::warning('[AiDataEntryExecutionService] Batch broadcast failed: ' . $e->getMessage());
        }
    }

    private function broadcastProposalChange(User $user, string $action, AiMutationProposal $proposal, AiDataEntryBatch $batch): void
    {
        try {
            broadcast(new ModelChanged(
                'AiMutationProposal',
                $action,
                (int) $proposal->id,
                $user->name,
                $this->attachBatchToProposalPayload($proposal, $batch),
                $user->id,
                'ai.mutations.propose',
                ['App.Models.User.' . $user->id]
            ));
        } catch (Throwable $e) {
            Log::warning('[AiDataEntryExecutionService] Proposal broadcast failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function buildAuditContextSnapshot(?Request $request, array $existing = []): array
    {
        $snapshot = $existing;
        if ($request !== null) {
            $snapshot['client_ip'] = $snapshot['client_ip'] ?? $request->ip();
            $ua = (string) ($request->userAgent() ?? '');
            if ($ua !== '' && empty($snapshot['user_agent_hash'])) {
                $snapshot['user_agent_hash'] = hash('sha256', $ua);
            }
        }

        return $snapshot;
    }
}
