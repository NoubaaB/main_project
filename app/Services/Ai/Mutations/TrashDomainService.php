<?php

namespace App\Services\Ai\Mutations;

use App\Events\ModelChanged;
use App\Models\AiMutationProposal;
use App\Models\AuditLog;
use App\Models\FortnightActivity;
use App\Models\User;
use App\Models\WorkforceFortnightPayment;
use App\Observers\ModelChangeObserver;
use App\Services\WarehouseCacheService;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Authoritative domain execution & rollback service for governed Soft Delete & Trash Restore (`trash`).
 *
 * Security & Real-Time invariants:
 * - Strictly SoftDelete (`$record->delete()`) and Restore (`$record->restore()`) — NEVER `forceDelete()`.
 * - All mutations run inside an atomic DB transaction with ModelChangeObserver bulk-muted so a single
 *   clean domain `ModelChanged` broadcast (`$toOthers = false`) + HTTP `realtime_sync` payload drives
 *   instant positional cell updates (e.g., FortnightManagement cell 20) without full-page refresh.
 * - Full rollback support reverses executed soft_delete <-> restore with audit logging and real-time sync.
 */
class TrashDomainService
{
    public function __construct(
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService
    ) {}

    /**
     * Execute a confirmed `trash.soft_delete` or `trash.restore` proposal inside the caller's DB transaction.
     *
     * @return array{
     *   target_type: string,
     *   target_id: ?int,
     *   affected_count: int,
     *   before_snapshot: array<int, array<string, mixed>>,
     *   after_snapshot: array<int, array<string, mixed>>,
     *   execution_result: array<string, mixed>,
     *   realtime_sync: array<string, mixed>,
     *   entity_meta: array<string, mixed>,
     *   single_broadcasts: array<int, array<string, mixed>>,
     *   bulk_summary: ?array<string, mixed>,
     *   message: string
     * }
     */
    public function executeAction(User $actor, AiMutationProposal $proposal): array
    {
        $payload = is_array($proposal->normalized_payload) ? $proposal->normalized_payload : [];
        $operation = strtolower(trim((string) ($payload['operation'] ?? $proposal->operation_type)));
        if (!in_array($operation, ['soft_delete', 'restore'], true)) {
            throw new HttpException(403, "Unsupported or prohibited trash operation '{$operation}'.", null, [], 403);
        }

        $entityKey = (string) ($payload['entity'] ?? '');
        $entityMeta = TrashMutationCatalog::resolveEntity($entityKey);
        if ($entityMeta === null) {
            throw new InvalidArgumentException("Unsupported trash entity '{$entityKey}'.");
        }

        $recordIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($payload['record_ids'] ?? $proposal->target_identifiers ?? [])),
            static fn (int $id): bool => $id > 0
        )));

        if (empty($recordIds)) {
            throw new InvalidArgumentException('No target record IDs were specified in this proposal.');
        }

        $targetVersions = is_array($proposal->target_versions) ? $proposal->target_versions : [];

        /** @var class-string<Model> $modelClass */
        $modelClass = $entityMeta['model_class'];
        $query = $operation === 'restore'
            ? $modelClass::onlyTrashed()->whereIn('id', $recordIds)
            : $modelClass::query()->whereIn('id', $recordIds);

        if (!empty($entityMeta['relations'])) {
            $query->with($entityMeta['relations']);
        }

        $records = $query->lockForUpdate()->orderBy('id')->get();
        if ($records->count() !== count($recordIds)) {
            $foundIds = $records->map(static fn (Model $m): int => (int) $m->getKey())->all();
            $missingIds = array_values(array_diff($recordIds, $foundIds));
            $stateDesc = $operation === 'restore' ? 'in trash' : 'active';
            throw new HttpException(
                409,
                'Concurrency conflict: record(s) #' . implode(', #', $missingIds) . " are no longer {$stateDesc}. Re-stage the proposal.",
                null,
                ['X-Mutation-Code' => 'concurrency_conflict'],
                409
            );
        }

        // Optimistic concurrency check on updated_at
        foreach ($records as $rec) {
            $idKey = (string) $rec->getKey();
            $expectedVer = $targetVersions[$idKey] ?? null;
            if (is_string($expectedVer) && $expectedVer !== '') {
                $actualVer = $rec->updated_at instanceof \DateTimeInterface
                    ? $rec->updated_at->format(DATE_ATOM)
                    : (string) ($rec->updated_at ?? '');
                if ($actualVer !== '' && $actualVer !== $expectedVer) {
                    throw new HttpException(
                        409,
                        "Concurrency conflict: {$entityMeta['model_name']} #{$idKey} was modified after the proposal was staged.",
                        null,
                        ['X-Mutation-Code' => 'concurrency_conflict'],
                        409
                    );
                }
            }
        }

        // Re-verify paid-fortnight lock inside transaction
        if ($entityMeta['entity'] === 'fortnight_activities') {
            $this->assertFortnightsNotPaid($records->all(), $operation);
        }

        $beforeSnapshots = [];
        $afterSnapshots = [];
        $affectedIds = [];
        $affectedDatesSet = [];
        $affectedMonthsSet = [];
        $workforceIdsSet = [];

        ModelChangeObserver::beginBulkMute();
        try {
            foreach ($records as $rec) {
                /** @var Model $rec */
                $beforeRow = TrashMutationCatalog::formatRecordSummary($entityMeta, $rec);
                $beforeSnapshots[] = $beforeRow;

                if ($operation === 'soft_delete') {
                    // Strictly soft delete — NEVER forceDelete()!
                    $rec->delete();
                } else {
                    $rec->restore();
                }

                $freshRec = $modelClass::withTrashed()->with($entityMeta['relations'] ?? [])->find($rec->getKey()) ?? $rec;
                $afterRow = TrashMutationCatalog::formatRecordSummary($entityMeta, $freshRec);
                $afterSnapshots[] = $afterRow;

                $affectedIds[] = (int) $rec->getKey();
                $rowDate = $beforeRow['date'] ?? $afterRow['date'] ?? null;
                if (is_string($rowDate) && $rowDate !== '') {
                    $affectedDatesSet[$rowDate] = true;
                    $affectedMonthsSet[substr($rowDate, 0, 7)] = true;
                }
                if (!empty($beforeRow['workforce_id'])) {
                    $workforceIdsSet[(int) $beforeRow['workforce_id']] = true;
                }
            }
        } finally {
            ModelChangeObserver::endBulkMute();
        }

        $affectedDates = array_keys($affectedDatesSet);
        sort($affectedDates);
        $datesTruncated = count($affectedDates) > 31;
        $cappedDates = $datesTruncated ? array_slice($affectedDates, 0, 31) : $affectedDates;

        $affectedMonths = array_keys($affectedMonthsSet);
        sort($affectedMonths);
        $affectedMonths = array_slice($affectedMonths, 0, 12);

        $workforceIds = array_slice(array_values(array_map('intval', array_keys($workforceIdsSet))), 0, 50);

        $affectedCount = count($affectedIds);
        $isRestore = $operation === 'restore';

        $realtimeSync = [
            'model_name' => (string) $entityMeta['model_name'],
            'action' => $isRestore ? 'created' : 'deleted',
            'record_id' => $affectedCount === 1 ? $affectedIds[0] : 0,
            'is_bulk_summary' => true,
            'requires_refresh' => true,
            'source' => 'ai_mutation',
            'ai_mutation' => true,
            'proposal_uuid' => (string) $proposal->uuid,
            'operation_type' => $operation,
            'entity' => (string) $entityMeta['entity'],
            'entity_label' => (string) $entityMeta['label'],
            'affected_ids' => array_slice($affectedIds, 0, 50),
            'affected_count' => $affectedCount,
            'affected_dates' => $cappedDates,
            'affected_dates_truncated' => $datesTruncated,
            'affected_months' => $affectedMonths,
            'workforce_ids' => $workforceIds,
            'deleted_count' => $isRestore ? 0 : $affectedCount,
            'restored_count' => $isRestore ? $affectedCount : 0,
            'inserted_count' => $isRestore ? $affectedCount : 0,
            'restored' => $isRestore,
        ];

        $dateNote = count($cappedDates) === 1
            ? " on {$cappedDates[0]}"
            : (count($cappedDates) > 1 ? ' across ' . count($cappedDates) . ' date(s)' : '');

        $message = $isRestore
            ? "Restored {$affectedCount} {$entityMeta['label']} record(s){$dateNote} from trash."
            : "Moved {$affectedCount} {$entityMeta['label']} record(s){$dateNote} to trash (recoverable).";

        return [
            'target_type' => (string) $entityMeta['model_name'],
            'target_id' => $affectedCount === 1 ? $affectedIds[0] : null,
            'affected_count' => $affectedCount,
            'before_snapshot' => array_slice($beforeSnapshots, 0, 50),
            'after_snapshot' => array_slice($afterSnapshots, 0, 50),
            'execution_result' => [
                'operation' => $operation,
                'entity' => $entityMeta['entity'],
                'entity_label' => $entityMeta['label'],
                'model_name' => $entityMeta['model_name'],
                'affected_count' => $affectedCount,
                'affected_ids' => $affectedIds,
                'affected_dates' => $cappedDates,
                'affected_months' => $affectedMonths,
                'workforce_ids' => $workforceIds,
                'deleted_count' => $isRestore ? 0 : $affectedCount,
                'restored_count' => $isRestore ? $affectedCount : 0,
                'recoverable' => true,
                'realtime_sync' => $realtimeSync,
            ],
            'realtime_sync' => $realtimeSync,
            'entity_meta' => $entityMeta,
            'single_broadcasts' => [],
            'bulk_summary' => null,
            'message' => $message,
        ];
    }

    /**
     * Dispatch post-commit cache invalidation, AuditLog entry, and real-time `ModelChanged` broadcast
     * (`$toOthers = false` so the active SPA tab receives positional sync immediately).
     *
     * @param array<string, mixed> $realtimeSync
     * @param array<string, mixed> $entityMeta
     * @param array<int, array<string, mixed>> $beforeSnapshot
     * @param array<int, array<string, mixed>> $afterSnapshot
     */
    public function dispatchPostCommitEffects(
        User $actor,
        array $realtimeSync,
        array $entityMeta,
        array $beforeSnapshot = [],
        array $afterSnapshot = []
    ): void {
        $this->clearModuleCaches((string) ($entityMeta['entity'] ?? ''));

        $modelName = (string) ($realtimeSync['model_name'] ?? $entityMeta['model_name'] ?? 'Record');
        $action = (string) ($realtimeSync['action'] ?? 'deleted');
        $recordId = (int) ($realtimeSync['record_id'] ?? 0);
        $permissionKey = (string) ($entityMeta['permission_key'] ?? 'ai_prompt.view');

        try {
            AuditLog::create([
                'user_id' => $actor->id,
                'user_name' => $actor->name,
                'action' => ($realtimeSync['operation_type'] ?? 'soft_delete') === 'restore' ? 'restored' : 'deleted',
                'model_type' => $modelName,
                'model_id' => $recordId > 0 ? $recordId : null,
                'old_values' => !empty($beforeSnapshot) ? array_slice($beforeSnapshot, 0, 20) : null,
                'new_values' => !empty($afterSnapshot) ? array_slice($afterSnapshot, 0, 20) : null,
                'ip_address' => request()?->ip(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[TrashDomainService] AuditLog write failed: ' . $e->getMessage());
        }

        try {
            $wirePayload = BroadcastPayloadHelper::compact($modelName, $realtimeSync);
            broadcast(new ModelChanged(
                $modelName,
                $action,
                $recordId,
                (string) ($actor->name ?? 'AI Assistant'),
                $wirePayload,
                (int) $actor->id,
                $permissionKey
            ));
        } catch (Throwable $e) {
            Log::warning('[TrashDomainService] Domain ModelChanged broadcast failed: ' . $e->getMessage());
        }
    }

    /**
     * Roll back an executed `trash` proposal (`soft_delete` -> restore, `restore` -> re-soft-delete).
     *
     * @return array<string, mixed>
     */
    public function rollbackProposal(User $actor, AiMutationProposal $proposal, ?Request $request = null): array
    {
        $proposal = $proposal->fresh() ?? $proposal;

        if ((string) $proposal->module_key !== TrashMutationCatalog::MODULE_KEY) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'rollback_not_supported',
                'message' => 'Proposal rollback is supported for executed trash proposals.',
            ];
        }

        if ((int) $proposal->user_id !== (int) $actor->id) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'message' => 'You do not own this proposal.',
            ];
        }

        if (!$this->guard->isKillSwitchEnabled() || !$this->guard->isExecutionAllowedInCurrentStage(TrashMutationCatalog::MODULE_KEY)) {
            return [
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'message' => 'AI mutation execution is currently disabled.',
            ];
        }

        $freshActor = $this->guard->resolveActiveUser($actor);
        if (!$freshActor || !$this->guard->hasMutationPermission($freshActor, 'ai.mutations.execute') || !$this->guard->hasMutationPermission($freshActor, 'ai.mutations.delete')) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'execution_denied',
                'message' => 'Missing required permissions (ai.mutations.execute, ai.mutations.delete) to rollback this proposal.',
            ];
        }

        if ($proposal->status !== AiMutationProposal::STATUS_EXECUTED) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => 'invalid_status',
                'message' => "Only executed proposals can be rolled back (current status: '{$proposal->status}').",
            ];
        }

        $previewSummary = is_array($proposal->preview_summary) ? $proposal->preview_summary : [];
        if (!empty($previewSummary['rollback_result']['rolled_back'])) {
            $prevRollback = $previewSummary['rollback_result'];
            return [
                'ok' => true,
                'status' => 200,
                'rolled_back' => true,
                'idempotent_replay' => true,
                'rollback_result' => $prevRollback,
                'realtime_sync' => $prevRollback['realtime_sync'] ?? null,
                'proposal' => $proposal->toClientPayload(true),
                'message' => 'Proposal was already rolled back.',
            ];
        }

        $payload = is_array($proposal->normalized_payload) ? $proposal->normalized_payload : [];
        $originalOp = strtolower(trim((string) ($payload['operation'] ?? $proposal->operation_type)));
        $reverseOp = $originalOp === 'soft_delete' ? 'restore' : 'soft_delete';
        $entityMeta = TrashMutationCatalog::resolveEntity((string) ($payload['entity'] ?? ''));

        if ($entityMeta === null) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'unsupported_entity',
                'message' => 'Proposal entity is not supported for rollback.',
            ];
        }

        if (TrashMutationCatalog::resolveSatisfiedDeletePermission($freshActor, $entityMeta) === null) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'execution_denied',
                'message' => "Missing required module permission to rollback {$entityMeta['label']}.",
            ];
        }

        $execResult = is_array($previewSummary['execution_result'] ?? null) ? $previewSummary['execution_result'] : [];
        $recordIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($execResult['affected_ids'] ?? $payload['record_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        )));

        if (empty($recordIds)) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'no_records_to_rollback',
                'message' => 'No affected record IDs were recorded for rollback.',
            ];
        }

        try {
            $txOut = DB::transaction(function () use ($freshActor, $proposal, $entityMeta, $reverseOp, $recordIds, $request): array {
                /** @var class-string<Model> $modelClass */
                $modelClass = $entityMeta['model_class'];
                $query = $reverseOp === 'restore'
                    ? $modelClass::onlyTrashed()->whereIn('id', $recordIds)
                    : $modelClass::query()->whereIn('id', $recordIds);

                if (!empty($entityMeta['relations'])) {
                    $query->with($entityMeta['relations']);
                }

                $records = $query->lockForUpdate()->orderBy('id')->get();
                if ($records->isEmpty()) {
                    throw new HttpException(409, 'No eligible records remain to roll back.', null, [], 409);
                }

                if ($entityMeta['entity'] === 'fortnight_activities') {
                    $this->assertFortnightsNotPaid($records->all(), $reverseOp);
                }

                $before = [];
                $after = [];
                $revertedIds = [];
                $datesSet = [];
                $monthsSet = [];
                $wfSet = [];

                ModelChangeObserver::beginBulkMute();
                try {
                    foreach ($records as $rec) {
                        $bRow = TrashMutationCatalog::formatRecordSummary($entityMeta, $rec);
                        $before[] = $bRow;

                        if ($reverseOp === 'restore') {
                            $rec->restore();
                        } else {
                            $rec->delete();
                        }

                        $freshRec = $modelClass::withTrashed()->with($entityMeta['relations'] ?? [])->find($rec->getKey()) ?? $rec;
                        $aRow = TrashMutationCatalog::formatRecordSummary($entityMeta, $freshRec);
                        $after[] = $aRow;

                        $revertedIds[] = (int) $rec->getKey();
                        $rowDate = $bRow['date'] ?? $aRow['date'] ?? null;
                        if (is_string($rowDate) && $rowDate !== '') {
                            $datesSet[$rowDate] = true;
                            $monthsSet[substr($rowDate, 0, 7)] = true;
                        }
                        if (!empty($bRow['workforce_id'])) {
                            $wfSet[(int) $bRow['workforce_id']] = true;
                        }
                    }
                } finally {
                    ModelChangeObserver::endBulkMute();
                }

                $affectedDates = array_keys($datesSet);
                sort($affectedDates);
                $datesTruncated = count($affectedDates) > 31;
                $cappedDates = $datesTruncated ? array_slice($affectedDates, 0, 31) : $affectedDates;
                $affectedMonths = array_slice(array_keys($monthsSet), 0, 12);
                $workforceIds = array_slice(array_values(array_map('intval', array_keys($wfSet))), 0, 50);

                $count = count($revertedIds);
                $isRestore = $reverseOp === 'restore';

                $realtimeSync = [
                    'model_name' => (string) $entityMeta['model_name'],
                    'action' => $isRestore ? 'created' : 'deleted',
                    'record_id' => $count === 1 ? $revertedIds[0] : 0,
                    'is_bulk_summary' => true,
                    'requires_refresh' => true,
                    'source' => 'ai_mutation',
                    'ai_mutation' => true,
                    'proposal_uuid' => (string) $proposal->uuid,
                    'operation_type' => $reverseOp,
                    'is_rollback' => true,
                    'entity' => (string) $entityMeta['entity'],
                    'entity_label' => (string) $entityMeta['label'],
                    'affected_ids' => array_slice($revertedIds, 0, 50),
                    'affected_count' => $count,
                    'affected_dates' => $cappedDates,
                    'affected_dates_truncated' => $datesTruncated,
                    'affected_months' => $affectedMonths,
                    'workforce_ids' => $workforceIds,
                    'deleted_count' => $isRestore ? 0 : $count,
                    'restored_count' => $isRestore ? $count : 0,
                    'inserted_count' => $isRestore ? $count : 0,
                    'restored' => $isRestore,
                ];

                $rollbackResult = [
                    'ok' => true,
                    'rolled_back' => true,
                    'reverse_operation' => $reverseOp,
                    'reverted_count' => $count,
                    'reverted_ids' => $revertedIds,
                    'affected_dates' => $cappedDates,
                    'affected_months' => $affectedMonths,
                    'workforce_ids' => $workforceIds,
                    'realtime_sync' => $realtimeSync,
                    'rolled_back_at' => now()->utc()->setMicrosecond(0)->toIso8601String(),
                ];

                $audit = $this->auditService->record('mutation_rolled_back', $freshActor, [
                    'proposal_id' => $proposal->id,
                    'proposal_uuid' => $proposal->uuid,
                    'proposal_hash' => $proposal->proposal_hash,
                    'agent_run_id' => $proposal->agent_run_id,
                    'permission_granted' => true,
                    'module_key' => $proposal->module_key,
                    'action_name' => $proposal->action_name . '.rollback',
                    'domain_service' => $proposal->domain_service,
                    'target_type' => $entityMeta['model_name'],
                    'target_count' => $count,
                    'before_snapshot' => array_slice($before, 0, 50),
                    'after_snapshot' => array_slice($after, 0, 50),
                    'result_status' => 'rolled_back',
                    'result_summary' => $rollbackResult,
                    'request' => $request,
                ]);

                $rollbackResult['audit_ref'] = $audit->audit_ref;

                $lockedProposal = AiMutationProposal::query()->whereKey($proposal->id)->lockForUpdate()->first();
                if ($lockedProposal) {
                    $ps = is_array($lockedProposal->preview_summary) ? $lockedProposal->preview_summary : [];
                    $ps['rollback_result'] = $rollbackResult;
                    $lockedProposal->preview_summary = $ps;
                    $lockedProposal->save();
                }

                return [
                    'proposal' => ($lockedProposal ?? $proposal)->fresh(),
                    'rollback_result' => $rollbackResult,
                    'realtime_sync' => $realtimeSync,
                    'before' => $before,
                    'after' => $after,
                    'audit_ref' => $audit->audit_ref,
                    'is_restore' => $isRestore,
                    'count' => $count,
                    'dates' => $cappedDates,
                ];
            });
        } catch (HttpException $e) {
            return [
                'ok' => false,
                'status' => $e->getStatusCode(),
                'code' => 'rollback_conflict',
                'message' => $e->getMessage(),
            ];
        } catch (ValidationException $e) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'validation_failed',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ];
        }

        $this->dispatchPostCommitEffects(
            $freshActor,
            $txOut['realtime_sync'],
            $entityMeta,
            $txOut['before'],
            $txOut['after']
        );

        $dateNote = count($txOut['dates']) === 1
            ? " on {$txOut['dates'][0]}"
            : (count($txOut['dates']) > 1 ? ' across ' . count($txOut['dates']) . ' date(s)' : '');

        $message = $txOut['is_restore']
            ? "Rollback complete: restored {$txOut['count']} {$entityMeta['label']} record(s){$dateNote}."
            : "Rollback complete: moved {$txOut['count']} {$entityMeta['label']} record(s){$dateNote} back to trash.";

        return [
            'ok' => true,
            'status' => 200,
            'rolled_back' => true,
            'idempotent_replay' => false,
            'audit_ref' => $txOut['audit_ref'],
            'rollback_result' => $txOut['rollback_result'],
            'realtime_sync' => $txOut['realtime_sync'],
            'proposal' => $txOut['proposal']->toClientPayload(true),
            'message' => $message,
            'snackbar' => [
                'show' => true,
                'title' => $txOut['is_restore'] ? 'Restored from Trash (Rollback)' : 'Moved to Trash (Rollback)',
                'subtitle' => $message,
                'proposal_uuid' => $proposal->uuid,
                'audit_ref' => $txOut['audit_ref'],
                'actor_name' => $freshActor->name,
                'color' => $txOut['is_restore'] ? '#10B981' : '#F59E0B',
                'icon' => $txOut['is_restore'] ? 'mdi-restore' : 'mdi-delete-restore',
                'timestamp' => now()->toIso8601String(),
            ],
        ];
    }

    /**
     * Invalidate module-specific caches cleanly after commit.
     */
    private function clearModuleCaches(string $entity): void
    {
        try {
            if (in_array($entity, ['charges', 'production', 'shippings', 'warehouses', 'fish_types', 'fish_families', 'package_types', 'guano_types'], true)) {
                if (class_exists(WarehouseCacheService::class)) {
                    WarehouseCacheService::bumpVersion();
                }
            }
            if (in_array($entity, ['fortnight_activities', 'workforces', 'sections', 'corporals', 'teams'], true)) {
                Cache::forget('workforce_dashboard_summary');
            }
        } catch (Throwable $e) {
            Log::warning("[TrashDomainService] Cache invalidation warning for {$entity}: " . $e->getMessage());
        }
    }

    /**
     * @param array<int, Model> $records
     */
    private function assertFortnightsNotPaid(array $records, string $operation): void
    {
        $checkedPeriods = [];
        foreach ($records as $act) {
            if (!$act instanceof FortnightActivity || empty($act->workforce_id) || empty($act->date)) {
                continue;
            }
            $ymd = TrashMutationCatalog::normalizeDate(
                $act->date instanceof \DateTimeInterface ? $act->date->format('Y-m-d') : (string) $act->date
            );
            if ($ymd === null) {
                continue;
            }
            $ts = strtotime($ymd);
            $year = (int) date('Y', $ts);
            $month = (int) date('n', $ts);
            $day = (int) date('d', $ts);
            $period = $day <= 15 ? 'Q1' : 'Q2';
            $key = "{$act->workforce_id}:{$year}:{$month}:{$period}";

            if (isset($checkedPeriods[$key])) {
                continue;
            }
            $checkedPeriods[$key] = true;

            $isPaid = WorkforceFortnightPayment::query()
                ->where('workforce_id', (int) $act->workforce_id)
                ->where('year', $year)
                ->where('month', $month)
                ->where('fortnight_period', $period)
                ->value('is_paid');

            if ($isPaid) {
                $verb = $operation === 'restore' ? 'restore' : 'soft-delete';
                throw ValidationException::withMessages([
                    'date' => ["Cannot {$verb} FortnightActivity #{$act->id} ({$ymd}): the fortnight period ({$period}) has already been marked as paid."],
                ]);
            }
        }
    }
}
