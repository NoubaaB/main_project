<?php

namespace App\Services\Ai\DataEntry;

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiDataEntryBatchJob;
use App\Models\AiDataEntryBatch;
use App\Models\AiDataEntryChunk;
use App\Models\AiMutationProposal;
use App\Models\FortnightActivity;
use App\Models\Notification;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\DataEntryMutationCatalog;
use App\Services\WarehouseCacheService;
use App\Services\WebPushService;
use App\Support\BroadcastPayloadHelper;
use App\Support\TransactionAfterCommit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
            $replayPreCheck = $this->verifyKillSwitchEnvActorAndOwnership($user, $batch, $proposal, $request, $auditContext);
            if ($replayPreCheck !== null) {
                return $replayPreCheck;
            }

            return $this->buildIdempotentReplayResponse($user, $proposal, $batch, $request, $auditContext);
        }

        $gateError = $this->verifyBatchExecutionGuards($user, $batch, $proposal, $request, $auditContext, 'execute', false);
        if ($gateError !== null) {
            return $gateError;
        }

        $freshActor = $this->guard->resolveActiveUser($user) ?? $user;
        $syncThreshold = max(1, (int) config('ai_mutations.data_entry.sync_threshold', 100));
        $forceSync = !empty($options['force_sync'])
            && !in_array($batch->status, [AiDataEntryBatch::STATUS_QUEUED, AiDataEntryBatch::STATUS_RUNNING], true);
        $shouldQueue = !$forceSync && (((int) $batch->valid_rows > $syncThreshold) || !empty($options['async']));

        if ($shouldQueue) {
            return $this->enqueueBatch($freshActor, $batch, $proposal, $request, $auditContext);
        }

        return $this->processPendingChunks($freshActor, $batch, $proposal, $auditContext, $request, false, false);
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
        array $auditContext = [],
        bool $isResume = false
    ): array {
        $batch = $batch->fresh() ?? $batch;
        $proposal = $proposal ? ($proposal->fresh() ?? $proposal) : $batch->proposal;

        $freshActor = $this->guard->resolveActiveUser($user);
        if (!$freshActor) {
            $audit = $this->recordBatchAudit('execution_denied', $user, $batch, $proposal, null, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => 'Actor account is inactive, deleted, or unavailable before queued data-entry batch execution.',
            ]);
            $this->markBatchBlockedOrFailed($user, $batch, $proposal, 'actor_unavailable', 'Actor account is inactive, deleted, or unavailable.', $auditContext);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'actor_unavailable',
                'executable' => (bool) ($proposal?->executable ?? false),
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'Actor account is inactive, deleted, or unavailable.',
            ];
        }

        if (
            $batch->status === AiDataEntryBatch::STATUS_COMPLETED
            && $proposal !== null
            && ($proposal->status === AiMutationProposal::STATUS_EXECUTED || ($isResume && $proposal->status === AiMutationProposal::STATUS_FAILED))
        ) {
            $replayPreCheck = $this->verifyKillSwitchEnvActorAndOwnership($freshActor, $batch, $proposal, null, $auditContext);
            if ($replayPreCheck !== null) {
                return $replayPreCheck;
            }

            return $this->buildBatchSuccessResponse($batch, $proposal, null, true, $freshActor);
        }

        $gateError = $this->verifyBatchExecutionGuards($freshActor, $batch, $proposal, null, $auditContext, 'queued', $isResume);
        if ($gateError !== null) {
            if (!in_array((string) ($gateError['code'] ?? ''), ['proposal_cancelled', 'execution_expired'], true)) {
                $this->markBatchBlockedOrFailed(
                    $freshActor,
                    $batch,
                    $proposal,
                    (string) ($gateError['code'] ?? 'execution_denied'),
                    (string) ($gateError['message'] ?? 'Execution blocked.'),
                    $auditContext
                );
            }

            return $gateError;
        }

        return $this->processPendingChunks($freshActor, $batch, $proposal, $auditContext, null, true, $isResume);
    }

    /**
     * Resume a `partial_completed` or `failed` batch from its remaining pending/failed chunks.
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

        $gateError = $this->verifyBatchExecutionGuards($user, $batch, $proposal, $request, $auditContext, 'resume', true);
        if ($gateError !== null) {
            return $gateError;
        }

        $freshActor = $this->guard->resolveActiveUser($user) ?? $user;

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

        $this->auditService->record('data_entry_batch_resumed', $freshActor, array_merge($auditContext, [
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
            $actorId = (int) $freshActor->id;

            TransactionAfterCommit::run(null, static function () use ($batchId, $proposalId, $actorId, $auditContext): void {
                ExecuteAiDataEntryBatchJob::dispatch($batchId, $proposalId, $actorId, $auditContext, true)
                    ->onConnection((string) config('ai_mutations.queue_connection', 'database'))
                    ->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
            });

            $batch = $batch->fresh() ?? $batch;
            $proposal = $proposal?->fresh();
            if ($batch->status === AiDataEntryBatch::STATUS_COMPLETED) {
                return $this->buildBatchSuccessResponse($batch, $proposal, null, false, $freshActor);
            }
            if (in_array($batch->status, [AiDataEntryBatch::STATUS_FAILED, AiDataEntryBatch::STATUS_PARTIAL_COMPLETED], true)) {
                $batchPayload = $this->buildBatchStatusPayload($batch);

                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => $batch->status === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED ? 'partial_completed' : 'chunk_execution_failed',
                    'executable' => true,
                    'executed' => false,
                    'partial_completed' => $batch->status === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
                    'batch' => $batchPayload,
                    'data_entry_batch' => $batchPayload,
                    'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
                    'message' => (string) ($batch->error_summary ?: "Resumed batch '{$batch->target_table}' failed during execution."),
                ];
            }

            $batchPayload = $this->buildBatchStatusPayload($batch);
            $this->broadcastBatchChange($freshActor, 'queued', $batch, $batchPayload);

            return [
                'ok' => true,
                'status' => 202,
                'queued' => true,
                'resumed' => true,
                'batch' => $batchPayload,
                'data_entry_batch' => $batchPayload,
                'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
                'message' => "Resumed data entry batch '{$batch->target_table}' in background queue.",
                'snackbar' => $this->buildSnackbar($freshActor, $batch, 'Data Entry Batch Resumed', "Resumed {$batch->target_table} ({$remainingRows} pending rows)", 'mdi-play-circle-outline'),
            ];
        }

        return $this->processPendingChunks($freshActor, $batch, $proposal, $auditContext, $request, false, true);
    }

    /**
     * Compensate a completed, partial_completed, or failed batch via SoftDeletes + before-snapshot restoration.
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

        $freshUser = $this->guard->resolveActiveUser($user);
        if (!$freshUser) {
            $audit = $this->recordBatchAudit('execution_denied', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => 'Actor account is inactive, deleted, or unavailable for batch rollback.',
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'actor_unavailable',
                'audit_ref' => $audit->audit_ref,
                'message' => 'Actor account is inactive, deleted, or unavailable.',
            ];
        }

        if ((int) $batch->user_id !== (int) $freshUser->id) {
            $audit = $this->recordBatchAudit('execution_denied', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => 'Cross-user batch rollback denied.',
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'audit_ref' => $audit->audit_ref,
                'message' => 'You do not own this data entry batch.',
            ];
        }

        if (!$this->guard->isKillSwitchEnabled()) {
            $audit = $this->recordBatchAudit('kill_switch_blocked', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => 'AI mutations are disabled by the global kill switch; rollback blocked.',
            ]);

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'kill_switch_blocked',
                'audit_ref' => $audit->audit_ref,
                'message' => 'AI mutations are disabled by the global kill switch; rollback cannot run.',
            ];
        }

        if (!$this->guard->isExecutionGloballyAllowed()) {
            $reason = app()->environment('production')
                ? 'AI mutation execution is blocked in production environment; rollback cannot run.'
                : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false); rollback cannot run.';

            $audit = $this->recordBatchAudit('execution_disabled_blocked', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        if (!$this->guard->isExecutionAllowedInCurrentStage(DataEntryMutationCatalog::MODULE_KEY)) {
            $audit = $this->recordBatchAudit('scope_violation_blocked', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => 'Data entry module is not allowlisted in the current stage.',
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'scope_violation_blocked',
                'audit_ref' => $audit->audit_ref,
                'message' => 'Data entry module is not allowlisted in the current stage.',
            ];
        }

        $permCheck = $this->tableRegistry->canUserMutateTable(
            $freshUser,
            (string) $batch->target_table,
            (string) $batch->operation_type,
            max(1, (int) $batch->inserted_count + (int) $batch->updated_count)
        );
        if (empty($permCheck['allowed'])) {
            $audit = $this->recordBatchAudit('execution_denied', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permissions_checked' => array_values(array_unique(array_merge(
                    $permCheck['required_mutation_permissions'] ?? [],
                    $permCheck['required_table_permissions'] ?? []
                ))),
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => (string) ($permCheck['reason'] ?? 'Missing permission to roll back this batch.'),
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'execution_denied',
                'audit_ref' => $audit->audit_ref,
                'missing_permissions' => $permCheck['missing_permissions'] ?? [],
                'message' => (string) ($permCheck['reason'] ?? 'Missing permission to roll back this batch.'),
            ];
        }

        if ($batch->status === AiDataEntryBatch::STATUS_ROLLED_BACK) {
            $audit = $this->recordBatchAudit('data_entry_rollback_idempotent_replay', $freshUser, $batch, $proposal, $request, $auditContext, [
                'target_count' => (int) $batch->rolled_back_count,
                'permission_granted' => true,
                'result_status' => 'replayed',
                'result_summary' => [
                    'idempotent_replay' => true,
                    'batch_uuid' => $batch->uuid,
                    'rolled_back_count' => (int) $batch->rolled_back_count,
                ],
            ]);

            $batchPayload = $this->buildBatchStatusPayload($batch);

            return [
                'ok' => true,
                'status' => 200,
                'rolled_back' => true,
                'idempotent_replay' => true,
                'audit_ref' => $audit->audit_ref,
                'batch' => $batchPayload,
                'data_entry_batch' => $batchPayload,
                'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
                'message' => 'Batch has already been rolled back (idempotent replay).',
            ];
        }

        if (!$batch->canRollback()) {
            $audit = $this->recordBatchAudit('data_entry_rollback_rejected', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => true,
                'result_status' => 'rejected',
                'error_message' => "Batch cannot be rolled back from status '{$batch->status}'.",
            ]);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'rollback_not_available',
                'audit_ref' => $audit->audit_ref,
                'batch' => $this->buildBatchStatusPayload($batch),
                'data_entry_batch' => $this->buildBatchStatusPayload($batch),
                'message' => 'Batch has no committed inserts or updates to compensate or is in an ineligible status.',
            ];
        }

        $adapter = $this->tableRegistry->resolve((string) $batch->target_table);

        $revertedInserted = 0;
        $revertedUpdated = 0;
        $skippedIds = [];
        $conflicts = [];
        $records = [];
        $errors = [];
        $snapshotExtraDates = [];

        ModelChangeObserver::beginBulkMute();
        try {
            $chunks = AiDataEntryChunk::query()
                ->where('batch_id', $batch->id)
                ->where('status', AiDataEntryChunk::STATUS_COMPLETED)
                ->orderByDesc('chunk_index')
                ->get();

            $compContext = [
                'actor' => $freshUser,
                'user_id' => (int) $freshUser->id,
                'batch_uuid' => (string) $batch->uuid,
            ];

            foreach ($chunks as $chunk) {
                DB::transaction(function () use (
                    $chunk,
                    $adapter,
                    $compContext,
                    &$revertedInserted,
                    &$revertedUpdated,
                    &$skippedIds,
                    &$conflicts,
                    &$records,
                    &$errors,
                    &$snapshotExtraDates
                ): void {
                    /** @var AiDataEntryChunk|null $lockedChunk */
                    $lockedChunk = AiDataEntryChunk::query()
                        ->whereKey($chunk->id)
                        ->lockForUpdate()
                        ->first();

                    if (!$lockedChunk || $lockedChunk->status !== AiDataEntryChunk::STATUS_COMPLETED) {
                        return;
                    }

                    $chunkConflicts = [];
                    $snapshots = is_array($lockedChunk->before_snapshots_json) ? $lockedChunk->before_snapshots_json : [];

                    $insertedMetaById = [];
                    foreach ($snapshots as $entry) {
                        if (is_array($entry) && ($entry['kind'] ?? null) === 'inserted' && !empty($entry['id'])) {
                            $insertedMetaById[(int) $entry['id']] = $entry;
                        }
                    }

                    if (!empty($snapshots)) {
                        $updRes = $adapter->compensateUpdatedSnapshots($snapshots, $compContext);
                        $revertedUpdated += (int) ($updRes['reverted_count'] ?? 0);
                        $skippedIds = array_merge($skippedIds, (array) ($updRes['skipped_ids'] ?? []));
                        $updConflicts = (array) ($updRes['conflicts'] ?? []);
                        $chunkConflicts = array_merge($chunkConflicts, $updConflicts);
                        $conflicts = array_merge($conflicts, $updConflicts);
                        $updRecords = (array) ($updRes['records'] ?? []);
                        $records = array_merge($records, $updRecords);
                        $errors = array_merge($errors, (array) ($updRes['errors'] ?? []));

                        if ($adapter->tableName() === 'fortnight_activities') {
                            $revertedUpdIds = [];
                            foreach ($updRecords as $ur) {
                                if (is_array($ur) && ($ur['status'] ?? null) === 'reverted' && !empty($ur['id'])) {
                                    $revertedUpdIds[(int) $ur['id']] = true;
                                }
                            }
                            foreach ($snapshots as $entry) {
                                if (!is_array($entry) || (($entry['kind'] ?? 'updated') !== 'updated')) {
                                    continue;
                                }
                                $eid = (int) ($entry['id'] ?? 0);
                                if ($eid <= 0 || !isset($revertedUpdIds[$eid])) {
                                    continue;
                                }
                                foreach ([(string) ($entry['before']['date'] ?? ''), (string) ($entry['after_values']['date'] ?? '')] as $rawD) {
                                    $ymd = substr(trim($rawD), 0, 10);
                                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) === 1) {
                                        $snapshotExtraDates[$ymd] = true;
                                    }
                                }
                            }
                        }
                    }

                    $insertedIds = is_array($lockedChunk->inserted_ids_json) ? $lockedChunk->inserted_ids_json : [];
                    if (!empty($insertedIds)) {
                        $insRes = $adapter->compensateInsertedIds($insertedIds, $insertedMetaById, $compContext);
                        $revertedInserted += (int) ($insRes['reverted_count'] ?? 0);
                        $skippedIds = array_merge($skippedIds, (array) ($insRes['skipped_ids'] ?? []));
                        $insConflicts = (array) ($insRes['conflicts'] ?? []);
                        $chunkConflicts = array_merge($chunkConflicts, $insConflicts);
                        $conflicts = array_merge($conflicts, $insConflicts);
                        $records = array_merge($records, (array) ($insRes['records'] ?? []));
                        $errors = array_merge($errors, (array) ($insRes['errors'] ?? []));
                    }

                    if (empty($chunkConflicts)) {
                        $lockedChunk->status = AiDataEntryChunk::STATUS_ROLLED_BACK;
                        $lockedChunk->rolled_back_at = now()->utc()->setMicrosecond(0);
                        $lockedChunk->save();
                    }
                });
            }
        } finally {
            ModelChangeObserver::endBulkMute();
        }

        $totalReverted = $revertedInserted + $revertedUpdated;
        $cumulativeReverted = (int) $batch->rolled_back_count + $totalReverted;
        $compensationLog = [
            'batch_uuid' => (string) $batch->uuid,
            'reverted_inserted' => $revertedInserted,
            'reverted_updated' => $revertedUpdated,
            'total_reverted' => $totalReverted,
            'cumulative_reverted' => $cumulativeReverted,
            'skipped_ids' => array_values(array_unique($skippedIds)),
            'conflicts' => array_slice($conflicts, 0, 50),
            'conflict_count' => count($conflicts),
            'records' => array_slice($records, 0, 100),
            'errors' => array_slice($errors, 0, 50),
            'rolled_back_by' => (int) $freshUser->id,
            'rolled_back_at' => now()->utc()->setMicrosecond(0)->toIso8601String(),
        ];

        $revertedIds = [];
        foreach ($records as $rec) {
            if (is_array($rec) && ($rec['status'] ?? null) === 'reverted' && !empty($rec['id'])) {
                $revertedIds[] = (int) $rec['id'];
            }
        }
        $allRevertedIds = array_values(array_unique($revertedIds));
        $revertedIds = array_slice($allRevertedIds, 0, 30);

        $revertedAffectedDates = [];
        $revertedDatesTruncated = false;
        $revertedAffectedMonths = [];
        $revertedWorkforceIds = [];
        if ($adapter->tableName() === 'fortnight_activities' && !empty($allRevertedIds)) {
            $faMeta = $this->collectFortnightPositionalMetaByIds($allRevertedIds, array_keys($snapshotExtraDates));
            $revertedAffectedDates = $faMeta['affected_dates'];
            $revertedDatesTruncated = $faMeta['affected_dates_truncated'];
            $revertedAffectedMonths = $faMeta['affected_months'];
            $revertedWorkforceIds = $faMeta['workforce_ids'];
        }

        if (!empty($conflicts)) {
            $batch->rolled_back_count = $cumulativeReverted;
            $batch->compensation_log_json = $compensationLog;
            $batch->save();
            $batch = $batch->fresh() ?? $batch;

            $audit = $this->recordBatchAudit('data_entry_rollback_conflict', $freshUser, $batch, $proposal, $request, $auditContext, [
                'target_count' => $totalReverted,
                'permission_granted' => true,
                'result_status' => 'conflict',
                'result_summary' => $compensationLog,
                'error_message' => $errors[0] ?? 'Rollback refused due to concurrent modification or domain conflict.',
            ]);

            $batchPayload = $this->buildBatchStatusPayload($batch);
            $this->syncProposalPreviewWithBatch($proposal, $batchPayload, [
                'rolled_back' => false,
                'partial_rollback' => $totalReverted > 0,
                'reverted_count' => $totalReverted,
                'conflicts' => array_slice($conflicts, 0, 20),
                'rollback_audit_ref' => $audit->audit_ref,
            ]);

            if ($totalReverted > 0) {
                $this->dispatchDomainBatchSync($freshUser, $batch, $proposal, $adapter, 'rollback', [
                    'inserted_count' => 0,
                    'updated_count' => $revertedUpdated,
                    'deleted_count' => $revertedInserted,
                    'rolled_back_count' => $cumulativeReverted,
                    'delta_reverted' => $totalReverted,
                    'affected_ids' => $revertedIds,
                    'affected_dates' => $revertedAffectedDates,
                    'affected_dates_truncated' => $revertedDatesTruncated,
                    'affected_months' => $revertedAffectedMonths,
                    'workforce_ids' => $revertedWorkforceIds,
                    'had_opening_stock_movements' => $adapter->modelName() === 'SparePart' && $revertedInserted > 0,
                ], true);
            }

            $partialResp = [
                'ok' => false,
                'status' => 409,
                'code' => $totalReverted > 0 ? 'rollback_partial_conflict' : 'rollback_conflict',
                'rolled_back' => false,
                'partial_rollback' => $totalReverted > 0,
                'reverted_count' => $totalReverted,
                'conflicts' => $conflicts,
                'errors' => array_slice($errors, 0, 50),
                'audit_ref' => $audit->audit_ref,
                'batch' => $batchPayload,
                'data_entry_batch' => $batchPayload,
                'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal->fresh() ?? $proposal, $batch) : null,
                'message' => $totalReverted > 0
                    ? "Partial rollback: compensated {$totalReverted} record(s), but " . count($conflicts) . " record(s) were left untouched due to concurrent modification or domain conflicts."
                    : 'Rollback refused: ' . count($conflicts) . ' record(s) were modified or locked after batch execution and were left untouched.',
            ];
            if ($adapter->tableName() === 'fortnight_activities' && (!empty($revertedAffectedDates) || $revertedDatesTruncated)) {
                $partialResp['affected_dates'] = $revertedAffectedDates;
                $partialResp['affected_dates_truncated'] = $revertedDatesTruncated;
                $partialResp['affected_months'] = $revertedAffectedMonths;
                $partialResp['workforce_ids'] = $revertedWorkforceIds;
            }

            return $partialResp;
        }

        $batch->status = AiDataEntryBatch::STATUS_ROLLED_BACK;
        $batch->rolled_back_count = $cumulativeReverted;
        $batch->rolled_back_at = now()->utc()->setMicrosecond(0);
        $batch->compensation_log_json = $compensationLog;
        $batch->save();
        $batch = $batch->fresh() ?? $batch;

        $audit = $this->recordBatchAudit('data_entry_batch_rolled_back', $freshUser, $batch, $proposal, $request, $auditContext, [
            'target_count' => $totalReverted,
            'permission_granted' => true,
            'result_status' => 'rolled_back',
            'result_summary' => $compensationLog,
        ]);

        $batchPayload = $this->buildBatchStatusPayload($batch);
        $this->syncProposalPreviewWithBatch($proposal, $batchPayload, [
            'rolled_back' => true,
            'rolled_back_count' => $cumulativeReverted,
            'rollback_audit_ref' => $audit->audit_ref,
        ]);

        $this->broadcastBatchChange($freshUser, 'rolled_back', $batch, $batchPayload);

        if ($totalReverted > 0) {
            $this->dispatchDomainBatchSync($freshUser, $batch, $proposal, $adapter, 'rollback', [
                'inserted_count' => 0,
                'updated_count' => $revertedUpdated,
                'deleted_count' => $revertedInserted,
                'rolled_back_count' => $cumulativeReverted,
                'delta_reverted' => $totalReverted,
                'affected_ids' => $revertedIds,
                'affected_dates' => $revertedAffectedDates,
                'affected_dates_truncated' => $revertedDatesTruncated,
                'affected_months' => $revertedAffectedMonths,
                'workforce_ids' => $revertedWorkforceIds,
                'had_opening_stock_movements' => $adapter->modelName() === 'SparePart' && $revertedInserted > 0,
            ], true);
        }

        $rollbackResp = [
            'ok' => true,
            'status' => 200,
            'rolled_back' => true,
            'audit_ref' => $audit->audit_ref,
            'batch' => $batchPayload,
            'data_entry_batch' => $batchPayload,
            'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal->fresh() ?? $proposal, $batch) : null,
            'message' => "Rolled back {$totalReverted} record(s) in '{$batch->target_table}' via soft-delete/snapshot compensation.",
            'snackbar' => $this->buildSnackbar(
                $freshUser,
                $batch,
                'Data Entry Batch Rolled Back',
                "{$batch->target_table}: {$totalReverted} record(s) compensated",
                'mdi-backup-restore',
                '#ef4444'
            ),
        ];
        if ($adapter->tableName() === 'fortnight_activities' && (!empty($revertedAffectedDates) || $revertedDatesTruncated)) {
            $rollbackResp['affected_dates'] = $revertedAffectedDates;
            $rollbackResp['affected_dates_truncated'] = $revertedDatesTruncated;
            $rollbackResp['affected_months'] = $revertedAffectedMonths;
            $rollbackResp['workforce_ids'] = $revertedWorkforceIds;
        }

        return $rollbackResp;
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

        $submittedRows = (int) $batch->total_rows;
        $validRows = (int) $batch->valid_rows;
        $invalidRows = (int) $batch->invalid_rows;
        $insertedCount = (int) $batch->inserted_count;
        $updatedCount = (int) $batch->updated_count;
        $skippedCount = (int) $batch->skipped_count;
        $failedCount = (int) $batch->failed_count;
        $rolledBackCount = (int) $batch->rolled_back_count;
        $accountedValid = $insertedCount + $updatedCount + $skippedCount + $failedCount;
        $pendingRows = max(0, $validRows - $accountedValid);

        $payload['reconciliation'] = [
            'submitted_rows' => $submittedRows,
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidRows,
            'inserted_count' => $insertedCount,
            'updated_count' => $updatedCount,
            'skipped_count' => $skippedCount,
            'failed_count' => $failedCount,
            'rolled_back_count' => $rolledBackCount,
            'pending_rows' => $pendingRows,
            'is_reconciled' => ($submittedRows === ($validRows + $invalidRows)) && ($validRows === $accountedValid),
        ];

        $payload['chunks'] = AiDataEntryChunk::query()
            ->where('batch_id', $batch->id)
            ->orderBy('chunk_index')
            ->limit(250)
            ->get(['id', 'batch_id', 'chunk_index', 'start_row', 'end_row', 'row_count', 'status', 'checksum', 'attempts'])
            ->map(static fn (AiDataEntryChunk $chunk): array => [
                'chunk_index' => (int) $chunk->chunk_index,
                'start_row' => (int) $chunk->start_row,
                'end_row' => (int) $chunk->end_row,
                'row_count' => (int) $chunk->row_count,
                'status' => (string) $chunk->status,
                'attempts' => (int) $chunk->attempts,
                'checksum' => (string) $chunk->checksum,
                'idempotency_key' => $chunk->idempotencyKey((string) $batch->uuid),
            ])
            ->values()
            ->all();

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
        bool $isQueuedWorker,
        bool $isResume = false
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
        $runInserted = 0;
        $runUpdated = 0;
        $runAffectedIds = [];
        $runAffectedDates = [];
        $runAffectedDatesTruncated = false;
        $runAffectedMonths = [];
        $runWorkforceIds = [];
        $runHadOpeningStockMovements = false;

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

                    TransactionAfterCommit::run(null, static function () use ($batchId, $proposalId, $actorId, $auditContext, $isResume): void {
                        ExecuteAiDataEntryBatchJob::dispatch($batchId, $proposalId, $actorId, $auditContext, $isResume)
                            ->onConnection((string) config('ai_mutations.queue_connection', 'database'))
                            ->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
                    });

                    $batch = $batch->fresh() ?? $batch;
                    $proposal = $proposal?->fresh();
                    if ($batch->status === AiDataEntryBatch::STATUS_COMPLETED) {
                        return $this->buildBatchSuccessResponse($batch, $proposal, null, false, $user);
                    }
                    if (in_array($batch->status, [AiDataEntryBatch::STATUS_FAILED, AiDataEntryBatch::STATUS_PARTIAL_COMPLETED], true)) {
                        $batchPayload = $this->buildBatchStatusPayload($batch);

                        return [
                            'ok' => false,
                            'status' => 422,
                            'code' => $batch->status === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED ? 'partial_completed' : 'chunk_execution_failed',
                            'executable' => true,
                            'executed' => false,
                            'partial_completed' => $batch->status === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
                            'batch' => $batchPayload,
                            'data_entry_batch' => $batchPayload,
                            'proposal' => $proposal ? $this->attachBatchToProposalPayload($proposal, $batch) : null,
                            'message' => (string) ($batch->error_summary ?: "Batch '{$batch->target_table}' failed during continuation."),
                        ];
                    }

                    $batchPayload = $this->buildBatchStatusPayload($batch);
                    $this->broadcastBatchChange($user, 'progress', $batch, $batchPayload);
                    if (($runInserted + $runUpdated) > 0) {
                        $sortedRunDates = array_values(array_unique($runAffectedDates));
                        sort($sortedRunDates);
                        $sliceDatesTruncated = $runAffectedDatesTruncated || count($sortedRunDates) > 31;
                        $cappedSliceDates = $sliceDatesTruncated ? array_slice($sortedRunDates, 0, 31) : $sortedRunDates;

                        $this->dispatchDomainBatchSync($user, $batch, $proposal, $adapter, 'slice', [
                            'inserted_count' => $runInserted,
                            'updated_count' => $runUpdated,
                            'deleted_count' => 0,
                            'rolled_back_count' => 0,
                            'affected_ids' => $runAffectedIds,
                            'affected_dates' => $cappedSliceDates,
                            'affected_dates_truncated' => $sliceDatesTruncated,
                            'affected_months' => $runAffectedMonths,
                            'workforce_ids' => $runWorkforceIds,
                            'had_opening_stock_movements' => $runHadOpeningStockMovements,
                        ], false);
                    }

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

                // Refresh batch + proposal so out-of-band cancellation, expiry, actor deactivation, or kill switch take effect between chunks
                $batch = $batch->fresh() ?? $batch;
                $proposal = $proposal?->fresh();

                // Per-chunk security guard re-check (kill switch, actor, confirmation, integrity, permissions)
                $chunkGuard = $this->verifyBatchExecutionGuards($user, $batch, $proposal, $request, $auditContext, 'chunk', $isResume);
                if ($chunkGuard !== null) {
                    if (!in_array((string) ($chunkGuard['code'] ?? ''), ['proposal_cancelled', 'execution_expired'], true)) {
                        $this->markBatchBlockedOrFailed(
                            $user,
                            $batch,
                            $proposal,
                            (string) ($chunkGuard['code'] ?? 'execution_denied'),
                            (string) ($chunkGuard['message'] ?? 'Execution blocked during chunk execution.'),
                            $auditContext
                        );
                    }

                    return $chunkGuard;
                }

                $freshActor = $this->guard->resolveActiveUser($user) ?? $user;
                $adapterContext['actor'] = $freshActor;
                $adapterContext['user_id'] = (int) $freshActor->id;

                try {
                    $chunkOutcome = $this->executeSingleChunk($batch, $chunk, $adapter, $adapterContext, $stagingDisk);
                    $batch = $chunkOutcome['batch'];
                    $chunksThisRun++;

                    $syncMeta = is_array($chunkOutcome['sync_meta'] ?? null) ? $chunkOutcome['sync_meta'] : [];
                    $runInserted += (int) ($syncMeta['inserted'] ?? 0);
                    $runUpdated += (int) ($syncMeta['updated'] ?? 0);
                    if (count($runAffectedIds) < 30 && !empty($syncMeta['affected_ids'])) {
                        $runAffectedIds = array_slice(array_values(array_unique(array_merge($runAffectedIds, $syncMeta['affected_ids']))), 0, 30);
                    }
                    if (!empty($syncMeta['affected_dates_truncated'])) {
                        $runAffectedDatesTruncated = true;
                    }
                    if (!empty($syncMeta['affected_dates'])) {
                        $mergedDates = array_values(array_unique(array_merge($runAffectedDates, $syncMeta['affected_dates'])));
                        sort($mergedDates);
                        if (count($mergedDates) > 31) {
                            $runAffectedDatesTruncated = true;
                            $runAffectedDates = array_slice($mergedDates, 0, 31);
                        } else {
                            $runAffectedDates = $mergedDates;
                        }
                    }
                    if (count($runAffectedMonths) < 12 && !empty($syncMeta['affected_months'])) {
                        $runAffectedMonths = array_slice(array_values(array_unique(array_merge($runAffectedMonths, $syncMeta['affected_months']))), 0, 12);
                    }
                    if (count($runWorkforceIds) < 30 && !empty($syncMeta['workforce_ids'])) {
                        $runWorkforceIds = array_slice(array_values(array_unique(array_merge($runWorkforceIds, $syncMeta['workforce_ids']))), 0, 30);
                    }
                    if (!empty($syncMeta['had_opening_stock_movements'])) {
                        $runHadOpeningStockMovements = true;
                    }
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
                    if ($batchStatus === AiDataEntryBatch::STATUS_PARTIAL_COMPLETED && (((int) $batch->inserted_count + (int) $batch->updated_count) > 0)) {
                        $sortedPartialDates = array_values(array_unique($runAffectedDates));
                        sort($sortedPartialDates);
                        $partialTruncated = $runAffectedDatesTruncated || count($sortedPartialDates) > 31;
                        $cappedPartialDates = $partialTruncated ? array_slice($sortedPartialDates, 0, 31) : $sortedPartialDates;

                        $this->dispatchDomainBatchSync($user, $batch, $proposal, $adapter, 'execute', [
                            'inserted_count' => (int) $batch->inserted_count,
                            'updated_count' => (int) $batch->updated_count,
                            'deleted_count' => 0,
                            'rolled_back_count' => 0,
                            'affected_ids' => $runAffectedIds,
                            'affected_dates' => $cappedPartialDates,
                            'affected_dates_truncated' => $partialTruncated,
                            'affected_months' => $runAffectedMonths,
                            'workforce_ids' => $runWorkforceIds,
                            'had_opening_stock_movements' => $runHadOpeningStockMovements,
                        ], true);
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

        $finalDates = array_values(array_unique($runAffectedDates));
        sort($finalDates);
        $finalDatesTruncated = $runAffectedDatesTruncated || count($finalDates) > 31;
        $cappedFinalDates = $finalDatesTruncated ? array_slice($finalDates, 0, 31) : $finalDates;

        if (((int) $batch->inserted_count + (int) $batch->updated_count) > 0) {
            $this->dispatchDomainBatchSync($user, $batch, $proposal?->fresh() ?? $proposal, $adapter, 'execute', [
                'inserted_count' => (int) $batch->inserted_count,
                'updated_count' => (int) $batch->updated_count,
                'deleted_count' => 0,
                'rolled_back_count' => 0,
                'affected_ids' => $runAffectedIds,
                'affected_dates' => $cappedFinalDates,
                'affected_dates_truncated' => $finalDatesTruncated,
                'affected_months' => $runAffectedMonths,
                'workforce_ids' => $runWorkforceIds,
                'had_opening_stock_movements' => $runHadOpeningStockMovements,
            ], true);
        }

        $extraSyncMeta = $adapter->tableName() === 'fortnight_activities'
            ? [
                'affected_dates' => $cappedFinalDates,
                'affected_dates_truncated' => $finalDatesTruncated,
                'affected_months' => $runAffectedMonths,
                'workforce_ids' => $runWorkforceIds,
            ]
            : [];

        return $this->buildBatchSuccessResponse($batch, $proposal?->fresh() ?? $proposal, $audit->audit_ref, false, $user, $extraSyncMeta);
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

            if (in_array($lockedChunk->status, [
                AiDataEntryChunk::STATUS_COMPLETED,
                AiDataEntryChunk::STATUS_ROLLED_BACK,
                AiDataEntryChunk::STATUS_RUNNING,
            ], true)) {
                return ['batch' => $lockedBatch, 'chunk' => $lockedChunk];
            }

            $lockedChunk->status = AiDataEntryChunk::STATUS_RUNNING;
            $lockedChunk->attempts = (int) $lockedChunk->attempts + 1;
            $lockedChunk->started_at = now()->utc()->setMicrosecond(0);
            $lockedChunk->save();

            $insertedIds = [];
            $beforeSnapshots = [];
            $insertedVersionEntries = [];
            $inserted = 0;
            $updated = 0;
            $skipped = 0;
            $syncAffectedIds = [];
            $syncAffectedDates = [];
            $syncAffectedDatesTruncated = false;
            $syncAffectedMonths = [];
            $syncWorkforceIds = [];
            $hadOpeningStockMovements = false;
            $isFortnightTable = $adapter->tableName() === 'fortnight_activities';
            $isSparePartsTable = $adapter->tableName() === 'spare_parts';

            $operation = (string) $lockedBatch->operation_type;
            $policy = (string) $lockedBatch->duplicate_policy;
            $batchUuid = (string) $lockedBatch->uuid;

            foreach ($items as $entry) {
                $rowNumber = (int) ($entry['row_number'] ?? 0);
                $normalized = is_array($entry['data'] ?? null) ? $entry['data'] : $entry;

                // Re-enforce domain invariants (paid fortnight locks, archived FKs, warehouse stock_type) at write time
                $revalidation = $adapter->validateAndNormalizeRow($normalized, $rowNumber, $adapterContext);
                if (empty($revalidation['valid'])) {
                    $errors = is_array($revalidation['errors'] ?? null) && !empty($revalidation['errors'])
                        ? $revalidation['errors']
                        : ['row' => ["Row {$rowNumber} failed execution-time domain validation."]];

                    throw ValidationException::withMessages($errors);
                }
                if (is_array($revalidation['normalized'] ?? null) && !empty($revalidation['normalized'])) {
                    $normalized = $revalidation['normalized'];
                }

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
                    $beforeSnap = $adapter->captureBeforeSnapshot($existing);
                    $updatedModel = $adapter->updateRow($existing, $normalized, $adapterContext);
                    $beforeSnapshots[] = $adapter->captureUpdateCompensation($beforeSnap, $updatedModel, $batchUuid);
                    $updated++;
                    if (count($syncAffectedIds) < 30) {
                        $syncAffectedIds[] = (int) $updatedModel->getKey();
                    }
                    if ($isFortnightTable) {
                        foreach ([(string) ($beforeSnap['before']['date'] ?? ''), (string) ($normalized['date'] ?? '')] as $rawDate) {
                            $ymd = substr(trim($rawDate), 0, 10);
                            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) === 1) {
                                if (!isset($syncAffectedDates[$ymd])) {
                                    if (count($syncAffectedDates) < 31) {
                                        $syncAffectedDates[$ymd] = true;
                                    } else {
                                        $syncAffectedDatesTruncated = true;
                                    }
                                }
                                $ym = substr($ymd, 0, 7);
                                if (count($syncAffectedMonths) < 12) {
                                    $syncAffectedMonths[$ym] = true;
                                }
                            }
                        }
                        $wfId = (int) ($normalized['workforce_id'] ?? 0);
                        if ($wfId > 0 && count($syncWorkforceIds) < 30) {
                            $syncWorkforceIds[$wfId] = true;
                        }
                    }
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
                $createdId = (int) $created->getKey();
                $insertedIds[] = $createdId;
                $insertedVersionEntries[] = $adapter->captureInsertedVersion($created, $batchUuid);
                $inserted++;
                if (count($syncAffectedIds) < 30) {
                    $syncAffectedIds[] = $createdId;
                }
                if ($isFortnightTable) {
                    $ymd = substr(trim((string) ($normalized['date'] ?? '')), 0, 10);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) === 1) {
                        if (!isset($syncAffectedDates[$ymd])) {
                            if (count($syncAffectedDates) < 31) {
                                $syncAffectedDates[$ymd] = true;
                            } else {
                                $syncAffectedDatesTruncated = true;
                            }
                        }
                        $ym = substr($ymd, 0, 7);
                        if (count($syncAffectedMonths) < 12) {
                            $syncAffectedMonths[$ym] = true;
                        }
                    }
                    $wfId = (int) ($normalized['workforce_id'] ?? 0);
                    if ($wfId > 0 && count($syncWorkforceIds) < 30) {
                        $syncWorkforceIds[$wfId] = true;
                    }
                }
                if ($isSparePartsTable && (float) ($normalized['current_stock'] ?? 0) > 0) {
                    $hadOpeningStockMovements = true;
                }
            }

            $lockedChunk->status = AiDataEntryChunk::STATUS_COMPLETED;
            $lockedChunk->inserted_ids_json = $insertedIds;
            $lockedChunk->before_snapshots_json = array_merge($beforeSnapshots, $insertedVersionEntries);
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

            $chunkSortedDates = array_keys($syncAffectedDates);
            sort($chunkSortedDates);

            return [
                'batch' => $lockedBatch->fresh() ?? $lockedBatch,
                'chunk' => $lockedChunk,
                'sync_meta' => [
                    'inserted' => $inserted,
                    'updated' => $updated,
                    'affected_ids' => array_values(array_unique($syncAffectedIds)),
                    'affected_dates' => $chunkSortedDates,
                    'affected_dates_truncated' => $syncAffectedDatesTruncated,
                    'affected_months' => array_keys($syncAffectedMonths),
                    'workforce_ids' => array_keys($syncWorkforceIds),
                    'had_opening_stock_movements' => $hadOpeningStockMovements,
                ],
            ];
        });
    }

    /**
     * Comprehensive execution-time guard verification invoked on initial execute, resume,
     * queued job start, and immediately before EVERY chunk.
     *
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>|null
     */
    private function verifyBatchExecutionGuards(
        User $user,
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        ?Request $request,
        array $auditContext,
        string $mode = 'execute',
        bool $isResume = false
    ): ?array {
        // 1. Kill switch, global execution allowed / production guard, synthetic-in-production lock
        if (!$this->guard->isKillSwitchEnabled()) {
            $audit = $this->recordBatchAudit('kill_switch_blocked', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => 'AI mutations are disabled by the global kill switch.',
            ]);

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'kill_switch_blocked',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'AI mutations are disabled by the global kill switch.',
            ];
        }

        if (!$this->guard->isExecutionGloballyAllowed()) {
            $reason = app()->environment('production')
                ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

            $audit = $this->recordBatchAudit('execution_disabled_blocked', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        if ($batch->is_synthetic && app()->environment('production') && !config('ai_mutations.data_entry.allow_synthetic_in_production', false)) {
            $reason = 'Synthetic test batches are strictly blocked in production environments.';
            $audit = $this->recordBatchAudit('scope_violation_blocked', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'synthetic_blocked_in_production',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        // 2. Fresh active non-deleted DB actor check
        $freshUser = $this->guard->resolveActiveUser($user);
        if (!$freshUser) {
            $reason = 'Actor account is inactive, deleted, or unavailable.';
            $audit = $this->recordBatchAudit('execution_denied', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'actor_unavailable',
                'executable' => (bool) ($proposal?->executable ?? false),
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        // 3. Linked proposal existence, ownership, and symmetric batch<->proposal link
        if (!$proposal) {
            $reason = 'Explicitly confirmed mutation proposal is required before data-entry batch execution.';
            $audit = $this->recordBatchAudit('execution_rejected', $freshUser, $batch, null, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'rejected',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'confirmation_required',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        if ((int) $proposal->user_id !== (int) $freshUser->id || (int) $batch->user_id !== (int) $freshUser->id) {
            $reason = 'You do not own this data entry proposal or batch.';
            $audit = $this->recordBatchAudit('execution_denied', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => 'Cross-user data-entry batch execution attempt blocked.',
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        $payloadBatchUuid = (string) (($proposal->normalized_payload ?? [])['batch_uuid'] ?? '');
        if ((int) $batch->proposal_id !== (int) $proposal->id || $payloadBatchUuid !== (string) $batch->uuid) {
            $reason = 'Proposal-to-batch binding mismatch detected; execution refused.';
            $audit = $this->recordBatchAudit('hash_mismatch', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'conflict',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'hash_mismatch',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => $reason,
            ];
        }

        // 4. Explicit confirmation proof check
        $hasProof = $proposal->confirmed_at !== null && $proposal->acknowledged_at !== null;
        if ($proposal->requires_challenge) {
            $hasProof = $hasProof && $proposal->challenge_phrase === null && !empty($proposal->challenge_phrase_hash);
        }
        if (!$hasProof) {
            $reason = 'Proposal explicit confirmation proof is missing or incomplete.';
            $audit = $this->recordBatchAudit('execution_rejected', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'rejected',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'confirmation_required',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => $reason,
            ];
        }

        // 5. Cancellation check BEFORE execution / chunk
        $cacheCancelled = (bool) Cache::get("ai_mutation_cancelled:{$proposal->uuid}");
        if (
            $batch->status === AiDataEntryBatch::STATUS_CANCELLED
            || $proposal->status === AiMutationProposal::STATUS_CANCELLED
            || $cacheCancelled
        ) {
            if (!in_array($batch->status, [
                AiDataEntryBatch::STATUS_COMPLETED,
                AiDataEntryBatch::STATUS_ROLLED_BACK,
                AiDataEntryBatch::STATUS_CANCELLED,
            ], true)) {
                $batch->status = AiDataEntryBatch::STATUS_CANCELLED;
                $batch->finished_at ??= now()->utc()->setMicrosecond(0);
                $batch->save();
                $batch = $batch->fresh() ?? $batch;
            }

            $reason = 'Data entry batch was cancelled before execution.';
            $audit = $this->recordBatchAudit('execution_cancelled', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'cancelled',
                'error_message' => $reason,
            ]);

            $batchPayload = $this->buildBatchStatusPayload($batch);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'proposal_cancelled',
                'no_broadcast' => true,
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'batch' => $batchPayload,
                'data_entry_batch' => $batchPayload,
                'proposal' => $this->attachBatchToProposalPayload($proposal, $batch),
                'message' => $reason,
            ];
        }

        // 6. Expiry check
        if ($proposal->status === AiMutationProposal::STATUS_EXPIRED || $proposal->isExpired()) {
            if (in_array($proposal->status, [
                AiMutationProposal::STATUS_CONFIRMED,
                AiMutationProposal::STATUS_QUEUED,
                AiMutationProposal::STATUS_EXECUTING,
            ], true)) {
                $proposal->status = AiMutationProposal::STATUS_EXPIRED;
                $proposal->challenge_phrase = null;
                $proposal->save();
                $proposal = $proposal->fresh() ?? $proposal;
            }

            if (!in_array($batch->status, [
                AiDataEntryBatch::STATUS_COMPLETED,
                AiDataEntryBatch::STATUS_ROLLED_BACK,
                AiDataEntryBatch::STATUS_CANCELLED,
                AiDataEntryBatch::STATUS_FAILED,
                AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
            ], true)) {
                $batch->status = AiDataEntryBatch::STATUS_FAILED;
                $batch->error_summary = 'Proposal confirmation window expired before completion.';
                $batch->finished_at ??= now()->utc()->setMicrosecond(0);
                $batch->save();
                $batch = $batch->fresh() ?? $batch;
            }

            $reason = 'Proposal confirmation window has expired and can no longer be executed.';
            $audit = $this->recordBatchAudit('execution_expired', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'expired',
                'error_message' => $reason,
            ]);

            $batchPayload = $this->buildBatchStatusPayload($batch);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'execution_expired',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'batch' => $batchPayload,
                'data_entry_batch' => $batchPayload,
                'proposal' => $this->attachBatchToProposalPayload($proposal, $batch),
                'message' => $reason,
            ];
        }

        // 7. Status gate
        if ($mode === 'execute') {
            if ($proposal->status !== AiMutationProposal::STATUS_CONFIRMED) {
                $reason = "Proposal must be confirmed before execution (current status: '{$proposal->status}').";
                $audit = $this->recordBatchAudit('execution_rejected', $freshUser, $batch, $proposal, $request, $auditContext, [
                    'permission_granted' => false,
                    'result_status' => 'rejected',
                    'error_message' => $reason,
                ]);

                return [
                    'ok' => false,
                    'status' => 409,
                    'code' => 'invalid_status',
                    'executable' => (bool) $proposal->executable,
                    'executed' => false,
                    'audit_ref' => $audit->audit_ref,
                    'proposal' => $proposal->toClientPayload(true),
                    'message' => $reason,
                ];
            }
        } elseif ($mode === 'resume') {
            $allowedResumeStatuses = [
                AiMutationProposal::STATUS_CONFIRMED,
                AiMutationProposal::STATUS_QUEUED,
                AiMutationProposal::STATUS_EXECUTING,
                AiMutationProposal::STATUS_FAILED,
            ];
            if (!$batch->isResumable()) {
                $reason = "Batch cannot be resumed from status '{$batch->status}'.";
                $audit = $this->recordBatchAudit('execution_rejected', $freshUser, $batch, $proposal, $request, $auditContext, [
                    'permission_granted' => false,
                    'result_status' => 'rejected',
                    'error_message' => $reason,
                ]);

                return [
                    'ok' => false,
                    'status' => 409,
                    'code' => 'batch_not_resumable',
                    'audit_ref' => $audit->audit_ref,
                    'batch' => $this->buildBatchStatusPayload($batch),
                    'data_entry_batch' => $this->buildBatchStatusPayload($batch),
                    'message' => $reason,
                ];
            }
            if (!in_array($proposal->status, $allowedResumeStatuses, true)) {
                $reason = "Proposal status '{$proposal->status}' cannot be resumed.";
                $audit = $this->recordBatchAudit('execution_rejected', $freshUser, $batch, $proposal, $request, $auditContext, [
                    'permission_granted' => false,
                    'result_status' => 'rejected',
                    'error_message' => $reason,
                ]);

                return [
                    'ok' => false,
                    'status' => 409,
                    'code' => 'invalid_status',
                    'audit_ref' => $audit->audit_ref,
                    'proposal' => $proposal->toClientPayload(true),
                    'message' => $reason,
                ];
            }
        } else {
            // 'queued' or 'chunk'
            $allowedActiveStatuses = [
                AiMutationProposal::STATUS_CONFIRMED,
                AiMutationProposal::STATUS_QUEUED,
                AiMutationProposal::STATUS_EXECUTING,
            ];
            if ($isResume) {
                $allowedActiveStatuses[] = AiMutationProposal::STATUS_FAILED;
            }
            if (!in_array($proposal->status, $allowedActiveStatuses, true)) {
                $reason = "Proposal status '{$proposal->status}' is not eligible for batch chunk execution.";
                $audit = $this->recordBatchAudit('execution_rejected', $freshUser, $batch, $proposal, $request, $auditContext, [
                    'permission_granted' => false,
                    'result_status' => 'rejected',
                    'error_message' => $reason,
                ]);

                return [
                    'ok' => false,
                    'status' => 409,
                    'code' => 'invalid_status',
                    'executable' => (bool) $proposal->executable,
                    'executed' => false,
                    'audit_ref' => $audit->audit_ref,
                    'proposal' => $proposal->toClientPayload(true),
                    'message' => $reason,
                ];
            }
        }

        // 8. Immutable binding & integrity check
        $bindingFailureReason = $this->verifyImmutableBatchBinding($batch, $proposal);
        if ($bindingFailureReason !== null) {
            $audit = $this->recordBatchAudit('hash_mismatch', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'conflict',
                'error_message' => $bindingFailureReason,
            ]);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'hash_mismatch',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => $bindingFailureReason,
            ];
        }

        // 9. Fresh allowlist + DataEntryTableRegistry + AiMutationPermissionGuard::canExecute
        $permCheck = $this->tableRegistry->canUserMutateTable(
            $freshUser,
            (string) $batch->target_table,
            (string) $batch->operation_type,
            max(1, (int) $batch->valid_rows)
        );

        if (empty($permCheck['allowed'])) {
            $audit = $this->recordBatchAudit('execution_denied', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permissions_checked' => array_values(array_unique(array_merge(
                    $permCheck['required_mutation_permissions'] ?? [],
                    $permCheck['required_table_permissions'] ?? []
                ))),
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => (string) ($permCheck['reason'] ?? 'Execution denied.'),
            ]);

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

        $execCheck = $this->guard->canExecute($freshUser, $proposal);
        if (empty($execCheck['allowed'])) {
            $status = (int) ($execCheck['status'] ?? 403);
            $code = (string) ($execCheck['code'] ?? 'execution_denied');
            $reason = (string) ($execCheck['reason'] ?? 'Execution denied.');
            $eventType = match ($code) {
                'kill_switch_blocked' => 'kill_switch_blocked',
                'execution_disabled' => 'execution_disabled_blocked',
                'scope_violation_blocked' => 'scope_violation_blocked',
                'execution_expired' => 'execution_expired',
                'hash_mismatch' => 'hash_mismatch',
                default => 'execution_denied',
            };

            $audit = $this->recordBatchAudit($eventType, $freshUser, $batch, $proposal, $request, $auditContext, [
                'permissions_checked' => $execCheck['checked_permissions'] ?? [],
                'permission_granted' => false,
                'result_status' => $status === 423 ? 'blocked' : ($status === 409 ? 'conflict' : 'denied'),
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => $status,
                'code' => $code,
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'missing_permissions' => $execCheck['missing_permissions'] ?? [],
                'proposal' => $proposal->toClientPayload(true),
                'message' => $reason,
            ];
        }

        return null;
    }

    /**
     * Quick pre-check for idempotent replay paths (kill switch, prod/env guard, active actor, ownership).
     *
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>|null
     */
    private function verifyKillSwitchEnvActorAndOwnership(
        User $user,
        AiDataEntryBatch $batch,
        AiMutationProposal $proposal,
        ?Request $request,
        array $auditContext
    ): ?array {
        if (!$this->guard->isKillSwitchEnabled()) {
            $audit = $this->recordBatchAudit('kill_switch_blocked', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => 'AI mutations are disabled by the global kill switch.',
            ]);

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'kill_switch_blocked',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'AI mutations are disabled by the global kill switch.',
            ];
        }

        if (!$this->guard->isExecutionGloballyAllowed()) {
            $reason = app()->environment('production')
                ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

            $audit = $this->recordBatchAudit('execution_disabled_blocked', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        $freshUser = $this->guard->resolveActiveUser($user);
        if (!$freshUser) {
            $audit = $this->recordBatchAudit('execution_denied', $user, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => 'Actor account is inactive, deleted, or unavailable.',
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'actor_unavailable',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'Actor account is inactive, deleted, or unavailable.',
            ];
        }

        if ((int) $proposal->user_id !== (int) $freshUser->id || (int) $batch->user_id !== (int) $freshUser->id) {
            $audit = $this->recordBatchAudit('execution_denied', $freshUser, $batch, $proposal, $request, $auditContext, [
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => 'Cross-user execution replay denied.',
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'You do not own this data entry proposal or batch.',
            ];
        }

        return null;
    }

    /**
     * Verify proposal integrity, batch<->proposal column parity, environment binding,
     * live staged chunk digest, canonical binding hash, and manifest.json parity.
     */
    private function verifyImmutableBatchBinding(AiDataEntryBatch $batch, AiMutationProposal $proposal): ?string
    {
        if (!$proposal->verifyIntegrity()) {
            return 'Proposal integrity verification failed (proposal_hash mismatch).';
        }

        $np = is_array($proposal->normalized_payload) ? $proposal->normalized_payload : [];

        if (
            (string) ($np['target_table'] ?? '') !== (string) $batch->target_table
            || (string) ($np['module'] ?? '') !== (string) $batch->module
            || (string) ($np['operation_type'] ?? '') !== (string) $batch->operation_type
            || (string) $proposal->operation_type !== (string) $batch->operation_type
            || (string) ($np['duplicate_policy'] ?? '') !== (string) $batch->duplicate_policy
            || (string) $proposal->duplicate_policy !== (string) $batch->duplicate_policy
            || (string) ($np['source_type'] ?? '') !== (string) $batch->source_type
            || (bool) ($np['is_synthetic'] ?? false) !== (bool) $batch->is_synthetic
            || (int) ($np['total_rows'] ?? -1) !== (int) $batch->total_rows
            || (int) ($np['valid_rows'] ?? -1) !== (int) $batch->valid_rows
            || (int) $proposal->target_count !== (int) $batch->valid_rows
            || (int) ($np['invalid_rows'] ?? -1) !== (int) $batch->invalid_rows
            || (int) ($np['total_chunks'] ?? -1) !== (int) $batch->total_chunks
        ) {
            return 'Batch metadata no longer matches confirmed proposal payload.';
        }

        if (
            !is_string($batch->canonical_hash)
            || $batch->canonical_hash === ''
            || !is_string($np['canonical_hash'] ?? null)
            || !hash_equals((string) $np['canonical_hash'], (string) $batch->canonical_hash)
        ) {
            return 'Batch canonical hash mismatch detected.';
        }

        $boundEnv = (string) ($np['environment'] ?? app()->environment());
        if ($boundEnv !== app()->environment()) {
            return "Proposal environment '{$boundEnv}' does not match current environment '" . app()->environment() . "'.";
        }

        if ((string) ($np['risk_level'] ?? $proposal->risk_level) !== (string) $proposal->risk_level) {
            return 'Proposal risk_level mismatch detected.';
        }

        $chunkChecksums = AiDataEntryChunk::query()
            ->where('batch_id', $batch->id)
            ->orderBy('chunk_index')
            ->pluck('checksum')
            ->map(static fn ($c): string => (string) $c)
            ->all();

        if (count($chunkChecksums) !== (int) $batch->total_chunks) {
            return 'Staged chunk count does not match confirmed batch total_chunks.';
        }

        $stagedDigest = hash('sha256', implode('|', $chunkChecksums));
        if (!is_string($np['staged_digest'] ?? null) || !hash_equals((string) $np['staged_digest'], $stagedDigest)) {
            return 'Staged chunk digest mismatch detected.';
        }

        $previewDigest = AiDataEntryBatch::computeBindingHash($batch->preview_sample_json ?? []);
        $validationErrorsDigest = AiDataEntryBatch::computeBindingHash($batch->validation_summary_json ?? []);
        $warningsDigest = AiDataEntryBatch::computeBindingHash(array_values($batch->warnings_json ?? []));

        if (
            (array_key_exists('preview_digest', $np) && !hash_equals((string) $np['preview_digest'], $previewDigest))
            || (array_key_exists('validation_errors_digest', $np) && !hash_equals((string) $np['validation_errors_digest'], $validationErrorsDigest))
            || (array_key_exists('warnings_digest', $np) && !hash_equals((string) $np['warnings_digest'], $warningsDigest))
        ) {
            return 'Preview or validation digest mismatch detected.';
        }

        $expectedCanonicalPayload = [
            'batch_uuid' => (string) $batch->uuid,
            'user_id' => (int) $batch->user_id,
            'target_table' => (string) $batch->target_table,
            'module' => (string) $batch->module,
            'operation_type' => (string) $batch->operation_type,
            'duplicate_policy' => (string) $batch->duplicate_policy,
            'source_type' => (string) $batch->source_type,
            'is_synthetic' => (bool) $batch->is_synthetic,
            'total_rows' => (int) $batch->total_rows,
            'valid_rows' => (int) $batch->valid_rows,
            'invalid_rows' => (int) $batch->invalid_rows,
            'estimated_inserts' => (int) ($np['estimated_inserts'] ?? 0),
            'estimated_updates' => (int) ($np['estimated_updates'] ?? 0),
            'estimated_skips' => (int) ($np['estimated_skips'] ?? 0),
            'total_chunks' => (int) $batch->total_chunks,
            'staged_digest' => $stagedDigest,
            'environment' => $boundEnv,
            'risk_level' => (string) ($np['risk_level'] ?? $proposal->risk_level),
            'preview_digest' => $previewDigest,
            'validation_errors_digest' => $validationErrorsDigest,
            'warnings_digest' => $warningsDigest,
        ];

        $recomputedCanonicalHash = AiDataEntryBatch::computeBindingHash($expectedCanonicalPayload);
        if (!hash_equals((string) $batch->canonical_hash, $recomputedCanonicalHash)) {
            return 'Batch canonical binding hash verification failed.';
        }

        $stagingDisk = (string) config('ai_mutations.data_entry.staging_disk', 'local');
        $manifestPath = (string) ($batch->storage_path ?? '');
        if ($manifestPath !== '' && Storage::disk($stagingDisk)->exists($manifestPath)) {
            $manifest = json_decode((string) Storage::disk($stagingDisk)->get($manifestPath), true);
            if (
                !is_array($manifest)
                || !hash_equals((string) ($manifest['canonical_hash'] ?? ''), (string) $batch->canonical_hash)
                || (string) ($manifest['batch_uuid'] ?? '') !== (string) $batch->uuid
                || !hash_equals((string) ($manifest['staged_digest'] ?? ''), $stagedDigest)
            ) {
                return 'Staged manifest.json binding verification failed.';
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $auditContext
     * @param array<string, mixed> $extra
     */
    private function recordBatchAudit(
        string $eventType,
        User $actor,
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        ?Request $request,
        array $auditContext,
        array $extra = []
    ) {
        return $this->auditService->record($eventType, $actor, array_merge($auditContext, [
            'proposal_id' => $proposal?->id,
            'proposal_uuid' => $proposal?->uuid,
            'proposal_hash' => $proposal?->proposal_hash,
            'agent_run_id' => $proposal?->agent_run_id,
            'idempotency_key' => $proposal?->idempotency_key,
            'module_key' => DataEntryMutationCatalog::MODULE_KEY,
            'action_name' => $proposal?->action_name ?? 'data_entry.batch',
            'domain_service' => $proposal?->domain_service ?? DataEntryMutationCatalog::DOMAIN_SERVICE,
            'target_type' => $batch->target_table,
            'target_id' => $batch->uuid,
            'target_count' => (int) $batch->valid_rows,
            'request' => $request,
        ], $extra));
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
     * @param array<string, mixed> $extraSyncMeta
     * @return array<string, mixed>
     */
    private function buildBatchSuccessResponse(
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        ?string $auditRef = null,
        bool $idempotentReplay = false,
        ?User $actor = null,
        array $extraSyncMeta = []
    ): array {
        $batchPayload = $this->buildBatchStatusPayload($batch);
        $message = "Data entry batch completed for '{$batch->target_table}': {$batch->inserted_count} inserted, {$batch->updated_count} updated, {$batch->skipped_count} skipped.";

        $execResult = [
            'ok' => true,
            'executed' => true,
            'batch_uuid' => $batch->uuid,
            'target_table' => $batch->target_table,
            'inserted_count' => (int) $batch->inserted_count,
            'updated_count' => (int) $batch->updated_count,
            'skipped_count' => (int) $batch->skipped_count,
            'audit_ref' => $auditRef,
        ];
        foreach (['affected_dates', 'affected_dates_truncated', 'affected_months', 'workforce_ids'] as $metaKey) {
            if (array_key_exists($metaKey, $extraSyncMeta)) {
                $execResult[$metaKey] = $extraSyncMeta[$metaKey];
            }
        }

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
            'execution_result' => $execResult,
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
     * Broadcast a consolidated domain ModelChanged event + invalidate caches + notify eligible peer users
     * after a bulk-muted AI Data Entry batch commits or compensates records.
     *
     * @param array<string, mixed> $stats
     */
    private function dispatchDomainBatchSync(
        User $actor,
        AiDataEntryBatch $batch,
        ?AiMutationProposal $proposal,
        DataEntryAdapterInterface $adapter,
        string $phase,
        array $stats,
        bool $notifyPeers = true
    ): void {
        $modelName = $adapter->modelName();
        if ($modelName === '') {
            return;
        }

        $insertedCount = max(0, (int) ($stats['inserted_count'] ?? 0));
        $updatedCount = max(0, (int) ($stats['updated_count'] ?? 0));
        $deletedCount = max(0, (int) ($stats['deleted_count'] ?? 0));
        $rolledBackCount = max(0, (int) ($stats['rolled_back_count'] ?? 0));
        $deltaReverted = max(0, (int) ($stats['delta_reverted'] ?? ($deletedCount + $updatedCount)));
        $affectedCount = $phase === 'rollback'
            ? max($deltaReverted, $deletedCount + $updatedCount)
            : ($insertedCount + $updatedCount);

        if ($affectedCount <= 0) {
            return;
        }

        $domainAction = match ($phase) {
            'rollback' => ($deletedCount > 0 && $updatedCount === 0) ? 'deleted' : 'updated',
            default => ($insertedCount > 0 && $updatedCount === 0) ? 'created' : 'updated',
        };

        $warehouseTouched = WarehouseCacheService::isInvalidatingModel($modelName);
        WarehouseCacheService::bumpIfRelevant($modelName);
        if ($modelName === 'Warehouse' || $modelName === 'WarehouseCategory') {
            WarehouseCacheService::bumpIfRelevant('WarehouseBalance');
        }
        $this->invalidateBootstrapCache();

        try {
            $actorName = trim((string) $actor->name) !== '' ? (string) $actor->name : 'System';
            $actorId = (int) $actor->id;

            $permissionMap = Notification::permissionMap();
            $permissionKey = $permissionMap[$modelName] ?? $this->resolveDomainPermissionKey($adapter);

            $summaryPayload = [
                'is_bulk_summary' => true,
                'requires_refresh' => true,
                'source' => 'ai_data_entry',
                'ai_mutation' => true,
                'batch_uuid' => (string) $batch->uuid,
                'proposal_uuid' => $proposal?->uuid,
                'target_table' => (string) $batch->target_table,
                'operation' => $phase === 'rollback' ? 'rollback' : (string) $batch->operation_type,
                'inserted_count' => $insertedCount,
                'updated_count' => $updatedCount,
                'deleted_count' => $deletedCount,
                'rolled_back_count' => $rolledBackCount,
                'delta_reverted' => $deltaReverted,
                'affected_count' => $affectedCount,
                'affected_ids' => array_slice(array_values(array_unique(array_map('intval', (array) ($stats['affected_ids'] ?? [])))), 0, 30),
                'warehouse_touched' => $warehouseTouched,
            ];

            if ($modelName === 'FortnightActivity') {
                $rawDates = array_values(array_unique(array_filter(
                    array_map(static fn ($d): string => substr(trim((string) $d), 0, 10), (array) ($stats['affected_dates'] ?? [])),
                    static fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1
                )));
                sort($rawDates);
                $datesTruncated = !empty($stats['affected_dates_truncated']) || count($rawDates) > 31;
                $cappedDates = $datesTruncated ? array_slice($rawDates, 0, 31) : $rawDates;
                if (!empty($cappedDates) || $datesTruncated) {
                    $summaryPayload['affected_dates'] = $cappedDates;
                    $summaryPayload['affected_dates_truncated'] = $datesTruncated;
                }
                if (!empty($stats['affected_months'])) {
                    $summaryPayload['affected_months'] = array_slice(array_values(array_unique(array_map('strval', (array) $stats['affected_months']))), 0, 12);
                }
                if (!empty($stats['workforce_ids'])) {
                    $summaryPayload['workforce_ids'] = array_slice(array_values(array_unique(array_map('intval', (array) $stats['workforce_ids']))), 0, 30);
                }
            }

            $extraChannels = $warehouseTouched ? ['warehouses'] : [];

            if ($notifyPeers) {
                $users = User::query()
                    ->where('is_active', true)
                    ->where('id', '!=', $actorId)
                    ->with('role')
                    ->get();

                $notifications = [];
                $eligibleUserIds = [];
                $now = now();

                foreach ($users as $recipient) {
                    $hasModulePerm = $permissionKey === '' || $recipient->hasPermission($permissionKey);
                    $hasWarehousePerm = $warehouseTouched && $recipient->hasPermission('warehouses.view');
                    if (!$hasModulePerm && !$hasWarehousePerm) {
                        continue;
                    }

                    $eligibleUserIds[] = (int) $recipient->id;
                    $extraChannels[] = 'App.Models.User.' . (int) $recipient->id;

                    $notifications[] = [
                        'user_id' => $recipient->id,
                        'type' => $modelName,
                        'action' => $domainAction,
                        'record_id' => 0,
                        'data' => json_encode($summaryPayload),
                        'actor_name' => $actorName,
                        'actor_id' => $actorId,
                        'permission_key' => $hasModulePerm ? $permissionKey : 'warehouses.view',
                        'read_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if (!empty($notifications)) {
                    Notification::insert($notifications);

                    try {
                        $webPush = app(WebPushService::class);
                        $pushPayload = $webPush->buildModelPayload($modelName, $domainAction, 0, $actorName, $summaryPayload);
                        $webPush->sendToUsers($eligibleUserIds, $pushPayload);
                        $webPush->recordDomainPushDispatch($eligibleUserIds, "{$modelName}:{$domainAction}:0");
                    } catch (Throwable $pe) {
                        Log::warning('[AiDataEntryExecutionService] Domain WebPush dispatch failed: ' . $pe->getMessage());
                    }
                }
            }

            // Broadcast WITHOUT ->toOthers() so both the actor's open SPA tab AND all other users sync live.
            broadcast(new ModelChanged(
                $modelName,
                $domainAction,
                0,
                $actorName,
                BroadcastPayloadHelper::compact($modelName, $summaryPayload),
                $actorId,
                $permissionKey,
                array_values(array_unique($extraChannels))
            ));

            // When SparePart bulk insert/rollback also created or soft-deleted opening stock movements,
            // emit a companion consolidated SparePartMovement refresh event on private-spare-parts.
            if ($modelName === 'SparePart' && !empty($stats['had_opening_stock_movements'])) {
                $movementAction = $phase === 'rollback' ? 'deleted' : 'created';
                $movementPayload = array_merge($summaryPayload, [
                    'target_table' => 'spare_part_movements',
                ]);
                broadcast(new ModelChanged(
                    'SparePartMovement',
                    $movementAction,
                    0,
                    $actorName,
                    BroadcastPayloadHelper::compact('SparePartMovement', $movementPayload),
                    $actorId,
                    'spare_parts.view',
                    []
                ));
            }
        } catch (Throwable $e) {
            Log::warning('[AiDataEntryExecutionService] Domain sync broadcast failed: ' . $e->getMessage());
        }
    }

    private function resolveDomainPermissionKey(DataEntryAdapterInterface $adapter): string
    {
        return match ($adapter->moduleKey()) {
            'workforce' => 'workforce.view',
            'spare_parts' => 'spare_parts.view',
            'warehouses' => 'warehouses.view',
            'charges' => 'charges.view',
            default => '',
        };
    }

    /**
     * Collect sorted unique affected_dates (capped at 31 + truncated flag), affected_months,
     * and workforce_ids from FortnightActivity records (including soft-deleted rows after rollback).
     *
     * @param array<int, int> $ids
     * @param array<int, string> $extraDates
     * @return array{affected_dates: array<int, string>, affected_dates_truncated: bool, affected_months: array<int, string>, workforce_ids: array<int, int>}
     */
    private function collectFortnightPositionalMetaByIds(array $ids, array $extraDates = []): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if (empty($cleanIds) && empty($extraDates)) {
            return [
                'affected_dates' => [],
                'affected_dates_truncated' => false,
                'affected_months' => [],
                'workforce_ids' => [],
            ];
        }

        $dateSet = [];
        $monthSet = [];
        $wfSet = [];
        $truncated = false;

        foreach ($extraDates as $rawExtra) {
            $ymd = substr(trim((string) $rawExtra), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) === 1) {
                if (!isset($dateSet[$ymd])) {
                    if (count($dateSet) < 31) {
                        $dateSet[$ymd] = true;
                    } else {
                        $truncated = true;
                    }
                }
                $ym = substr($ymd, 0, 7);
                if (count($monthSet) < 12) {
                    $monthSet[$ym] = true;
                }
            }
        }

        foreach (array_chunk($cleanIds, 500) as $idChunk) {
            $rows = FortnightActivity::withTrashed()
                ->whereIn('id', $idChunk)
                ->get(['date', 'workforce_id']);

            foreach ($rows as $row) {
                $ymd = $row->date instanceof \DateTimeInterface
                    ? $row->date->format('Y-m-d')
                    : substr(trim((string) $row->date), 0, 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) === 1) {
                    if (!isset($dateSet[$ymd])) {
                        if (count($dateSet) < 31) {
                            $dateSet[$ymd] = true;
                        } else {
                            $truncated = true;
                        }
                    }
                    $ym = substr($ymd, 0, 7);
                    if (count($monthSet) < 12) {
                        $monthSet[$ym] = true;
                    }
                }
                $wfId = (int) ($row->workforce_id ?? 0);
                if ($wfId > 0 && count($wfSet) < 30) {
                    $wfSet[$wfId] = true;
                }
            }
        }

        $sortedDates = array_keys($dateSet);
        sort($sortedDates);

        return [
            'affected_dates' => $sortedDates,
            'affected_dates_truncated' => $truncated,
            'affected_months' => array_keys($monthSet),
            'workforce_ids' => array_keys($wfSet),
        ];
    }

    private function invalidateBootstrapCache(): void
    {
        try {
            Cache::forget('auth_bootstrap_data');
        } catch (Throwable) {
            // Ignore cache store errors
        }

        try {
            Cache::store('file')->forget('auth_bootstrap_data');
        } catch (Throwable) {
            // Ignore if file cache store is unavailable
        }
    }

    /**
     * @param array<string, mixed> $batchPayload
     */
    private function broadcastBatchChange(User $user, string $action, AiDataEntryBatch $batch, array $batchPayload): void
    {
        try {
            $wirePayload = BroadcastPayloadHelper::compact('AiDataEntryBatch', $batchPayload);
            broadcast(new ModelChanged(
                'AiDataEntryBatch',
                $action,
                (int) $batch->id,
                $user->name,
                $wirePayload,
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
            $wirePayload = BroadcastPayloadHelper::compact(
                'AiMutationProposal',
                $this->attachBatchToProposalPayload($proposal, $batch)
            );
            broadcast(new ModelChanged(
                'AiMutationProposal',
                $action,
                (int) $proposal->id,
                $user->name,
                $wirePayload,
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
