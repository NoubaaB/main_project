<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\FortnightActivity;
use App\Models\User;
use App\Models\Workforce;
use App\Models\WorkforceFortnightPayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Server-validated proposal builder for governed Soft Delete & Trash Restore (`trash` module).
 *
 * Strictly read-only on ERP business tables: validates target records, checks paid-fortnight locks
 * & RBAC permissions, captures before/after snapshots, and stages an `AiMutationProposal` awaiting
 * explicit user confirmation. NEVER executes writes or hard deletes.
 */
class TrashProposalBuilder
{
    public function __construct(
        private AiMutationPermissionGuard $guard,
        private AiMutationProposalService $proposalService,
        private AiMutationAuditService $auditService
    ) {}

    /**
     * Validate and stage a `soft_delete` or `restore` proposal in `awaiting_confirmation` state.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $context
     */
    public function propose(
        User $user,
        array $input,
        ?Request $request = null,
        array $context = []
    ): AiMutationProposal {
        if (!$this->guard->isKillSwitchEnabled()) {
            throw new HttpException(423, 'AI mutations are disabled by the global kill switch.', null, [], 423);
        }

        $rawOp = strtolower(trim((string) ($input['operation'] ?? $input['operation_type'] ?? '')));
        if (in_array($rawOp, ['hard_delete', 'force_delete', 'permanent_delete', 'purge', 'truncate', 'drop'], true)) {
            $this->auditService->record('prohibited_operation_blocked', $user, [
                'module_key' => TrashMutationCatalog::MODULE_KEY,
                'action_name' => $rawOp,
                'domain_service' => TrashMutationCatalog::DOMAIN_SERVICE,
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => "Permanent/hard delete ('{$rawOp}') is strictly prohibited. Only governed soft delete (move to trash) is allowed.",
                'request' => $request,
            ]);
            throw new HttpException(403, "Permanent/hard delete ('{$rawOp}') is strictly prohibited. Only governed soft delete (move to trash) is allowed.", null, [], 403);
        }

        $operation = match ($rawOp) {
            'soft_delete', 'delete', 'trash', 'move_to_trash', 'remove' => 'soft_delete',
            'restore', 'undelete', 'recover', 'untrash' => 'restore',
            default => '',
        };

        if ($operation === '') {
            throw ValidationException::withMessages([
                'operation' => ['operation must be "soft_delete" or "restore". Hard delete is strictly prohibited.'],
            ]);
        }

        $rawEntity = trim((string) ($input['entity'] ?? $input['table'] ?? $input['target_table'] ?? ''));
        $entityMeta = TrashMutationCatalog::resolveEntity($rawEntity);
        if ($entityMeta === null) {
            $supported = implode(', ', array_keys(TrashMutationCatalog::entities()));
            throw ValidationException::withMessages([
                'entity' => ["Unsupported or non-soft-deletable entity '{$rawEntity}'. Allowlisted entities: {$supported}."],
            ]);
        }

        // Strict RBAC check: explicit opt-in ai.mutations.propose + ai.mutations.delete + target entity delete/manage permission
        $freshUser = $this->guard->resolveActiveUser($user);
        if ($freshUser === null) {
            throw new HttpException(403, 'User account is inactive.', null, [], 403);
        }

        $missingOptIn = [];
        if (!$this->guard->hasMutationPermission($freshUser, 'ai.mutations.propose')) {
            $missingOptIn[] = 'ai.mutations.propose';
        }
        if (!$this->guard->hasMutationPermission($freshUser, 'ai.mutations.delete')) {
            $missingOptIn[] = 'ai.mutations.delete';
        }
        if (!empty($missingOptIn)) {
            throw new HttpException(
                403,
                'Missing required explicit opt-in permission(s): ' . implode(', ', $missingOptIn) . '.',
                null,
                [],
                403
            );
        }

        $satisfiedModulePerm = TrashMutationCatalog::resolveSatisfiedDeletePermission($freshUser, $entityMeta);
        if ($satisfiedModulePerm === null) {
            $needed = implode(' or ', (array) ($entityMeta['delete_permissions'] ?? []));
            throw new HttpException(
                403,
                "Missing required module permission ({$needed}) for {$entityMeta['label']}.",
                null,
                [],
                403
            );
        }

        // Parse and validate targeting criteria (must specify at least one narrow filter)
        $recordIds = [];
        if (isset($input['record_ids']) && is_array($input['record_ids'])) {
            $recordIds = array_values(array_unique(array_filter(
                array_map('intval', $input['record_ids']),
                static fn (int $id): bool => $id > 0
            )));
        } elseif (!empty($input['record_id']) && is_numeric($input['record_id']) && (int) $input['record_id'] > 0) {
            $recordIds = [(int) $input['record_id']];
        }

        $date = TrashMutationCatalog::normalizeDate(isset($input['date']) ? (string) $input['date'] : null);
        $dateFrom = TrashMutationCatalog::normalizeDate(isset($input['date_from']) ? (string) $input['date_from'] : null);
        $dateTo = TrashMutationCatalog::normalizeDate(isset($input['date_to']) ? (string) $input['date_to'] : null);
        $workforceId = (isset($input['workforce_id']) && is_numeric($input['workforce_id']) && (int) $input['workforce_id'] > 0)
            ? (int) $input['workforce_id']
            : null;
        $workforceName = isset($input['workforce_name']) ? trim((string) $input['workforce_name']) : '';
        $search = isset($input['search']) ? trim((string) $input['search']) : '';
        $reason = isset($input['reason']) && trim((string) $input['reason']) !== ''
            ? Str::limit(trim((string) $input['reason']), 240, '')
            : null;

        if (
            empty($recordIds)
            && $date === null
            && $dateFrom === null
            && $dateTo === null
            && $workforceId === null
            && $workforceName === ''
            && $search === ''
        ) {
            throw ValidationException::withMessages([
                'filters' => ['Specify at least one target filter (record_ids, date, date_from/date_to, workforce_id/workforce_name, or search) to avoid accidental whole-table actions.'],
            ]);
        }

        if (($date !== null || $dateFrom !== null || $dateTo !== null) && empty($entityMeta['date_column'])) {
            throw ValidationException::withMessages([
                'date' => ["Entity '{$entityMeta['entity']}' does not have a business date column. Filter by record_ids or search instead."],
            ]);
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $entityMeta['model_class'];
        /** @var Builder $query */
        $query = $operation === 'restore'
            ? $modelClass::onlyTrashed()
            : $modelClass::query();

        if (!empty($entityMeta['relations'])) {
            $query->with($entityMeta['relations']);
        }

        if (!empty($recordIds)) {
            $query->whereIn('id', $recordIds);
        }

        $dateCol = $entityMeta['date_column'] ?? null;
        if (is_string($dateCol) && $dateCol !== '') {
            if ($date !== null) {
                $query->whereDate($dateCol, $date);
            } else {
                if ($dateFrom !== null) {
                    $query->whereDate($dateCol, '>=', $dateFrom);
                }
                if ($dateTo !== null) {
                    $query->whereDate($dateCol, '<=', $dateTo);
                }
            }
        }

        if ($entityMeta['entity'] === 'fortnight_activities') {
            if ($workforceId !== null) {
                $query->where('workforce_id', $workforceId);
            } elseif ($workforceName !== '') {
                $matchedWfIds = Workforce::withTrashed()
                    ->where('full_name', 'like', '%' . $workforceName . '%')
                    ->pluck('id')
                    ->map(static fn ($v): int => (int) $v)
                    ->all();
                if (empty($matchedWfIds)) {
                    throw new InvalidArgumentException("No workforce found matching '{$workforceName}'.");
                }
                $query->whereIn('workforce_id', $matchedWfIds);
            }
        }

        if ($search !== '') {
            $table = (string) $entityMeta['table'];
            $searchCols = array_values(array_filter(
                (array) ($entityMeta['search_columns'] ?? []),
                static fn (string $col): bool => Schema::hasColumn($table, $col)
            ));
            if ($entityMeta['entity'] === 'fortnight_activities') {
                $wfSearchIds = Workforce::withTrashed()
                    ->where('full_name', 'like', '%' . $search . '%')
                    ->pluck('id')
                    ->all();
                $query->where(function (Builder $sub) use ($searchCols, $search, $wfSearchIds): void {
                    if (!empty($wfSearchIds)) {
                        $sub->whereIn('workforce_id', $wfSearchIds);
                    }
                    foreach ($searchCols as $col) {
                        $sub->orWhere($col, 'like', '%' . $search . '%');
                    }
                });
            } elseif (!empty($searchCols)) {
                $query->where(function (Builder $sub) use ($searchCols, $search): void {
                    foreach ($searchCols as $idx => $col) {
                        if ($idx === 0) {
                            $sub->where($col, 'like', '%' . $search . '%');
                        } else {
                            $sub->orWhere($col, 'like', '%' . $search . '%');
                        }
                    }
                });
            }
        }

        $maxItems = max(1, (int) config('ai_mutations.trash.max_bulk_items', 500));
        $totalMatched = (clone $query)->count();

        if ($totalMatched === 0) {
            $stateWord = $operation === 'restore' ? 'soft-deleted (trashed)' : 'active';
            $dateNote = $date !== null ? " on date {$date}" : '';
            throw new InvalidArgumentException("No {$stateWord} {$entityMeta['label']} record(s) found{$dateNote} matching your criteria.");
        }

        if ($totalMatched > $maxItems) {
            throw ValidationException::withMessages([
                'target_count' => ["Matched {$totalMatched} records which exceeds the maximum governed trash batch limit ({$maxItems}). Narrow your date or ID filters."],
            ]);
        }

        $records = $query->orderBy('id')->get();

        // Paid-fortnight safety guard for fortnight_activities (matches FortnightActivityController)
        if ($entityMeta['entity'] === 'fortnight_activities') {
            $this->assertFortnightsNotPaid($records->all(), $operation);
        }

        $targetIds = [];
        $targetVersions = [];
        $previewRows = [];
        $beforeSnapshots = [];
        $afterSnapshots = [];
        $affectedDatesSet = [];
        $affectedMonthsSet = [];
        $workforceIdsSet = [];
        $totalAmount = 0.0;
        $hasAmount = false;

        foreach ($records as $rec) {
            /** @var Model $rec */
            $id = (int) $rec->getKey();
            $targetIds[] = $id;
            $targetVersions[(string) $id] = $rec->updated_at instanceof \DateTimeInterface
                ? $rec->updated_at->format(DATE_ATOM)
                : (string) ($rec->updated_at ?? '');

            $row = TrashMutationCatalog::formatRecordSummary($entityMeta, $rec);
            $previewRows[] = $row;

            if (!empty($row['date'])) {
                $affectedDatesSet[(string) $row['date']] = true;
                $affectedMonthsSet[substr((string) $row['date'], 0, 7)] = true;
            }
            if (!empty($row['workforce_id'])) {
                $workforceIdsSet[(int) $row['workforce_id']] = true;
            }
            if ($row['amount'] !== null && is_numeric($row['amount'])) {
                $totalAmount += (float) $row['amount'];
                $hasAmount = true;
            }

            $beforeSnapshots[] = $row;
            $afterRow = $row;
            $afterRow['status'] = $operation === 'soft_delete' ? 'trashed' : 'active';
            $afterRow['deleted_at'] = $operation === 'soft_delete' ? 'pending_soft_delete' : null;
            $afterSnapshots[] = $afterRow;
        }

        $affectedDates = array_keys($affectedDatesSet);
        sort($affectedDates);
        $affectedMonths = array_keys($affectedMonthsSet);
        sort($affectedMonths);
        $workforceIds = array_values(array_map('intval', array_keys($workforceIdsSet)));

        $targetCount = count($targetIds);
        $isBulk = $targetCount > 1;
        $highImpactThreshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
        $riskLevel = $targetCount > $highImpactThreshold
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        $actionName = $operation === 'soft_delete'
            ? TrashMutationCatalog::ACTION_SOFT_DELETE
            : TrashMutationCatalog::ACTION_RESTORE;

        $dateDescriptor = count($affectedDates) === 1
            ? " on {$affectedDates[0]}"
            : (count($affectedDates) > 1 ? ' across ' . count($affectedDates) . ' date(s)' : '');

        $summaryText = $operation === 'soft_delete'
            ? "Move {$targetCount} {$entityMeta['label']} record(s){$dateDescriptor} to trash (recoverable)."
            : "Restore {$targetCount} {$entityMeta['label']} record(s){$dateDescriptor} from trash.";

        $normalizedPayload = [
            'operation' => $operation,
            'entity' => $entityMeta['entity'],
            'entity_label' => $entityMeta['label'],
            'model_name' => $entityMeta['model_name'],
            'module_permission' => $satisfiedModulePerm,
            'record_ids' => $targetIds,
            'affected_dates' => array_slice($affectedDates, 0, 31),
            'affected_dates_truncated' => count($affectedDates) > 31,
            'affected_months' => array_slice($affectedMonths, 0, 12),
            'workforce_ids' => array_slice($workforceIds, 0, 50),
            'reason' => $reason,
            'filters' => array_filter([
                'record_ids' => $recordIds ?: null,
                'date' => $date,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'workforce_id' => $workforceId,
                'workforce_name' => $workforceName !== '' ? $workforceName : null,
                'search' => $search !== '' ? $search : null,
            ], static fn ($v) => $v !== null),
        ];

        $previewData = [
            'entity' => $entityMeta['entity'],
            'entity_label' => $entityMeta['label'],
            'model_name' => $entityMeta['model_name'],
            'operation_type' => $operation,
            'recoverable' => true,
            'target_count' => $targetCount,
            'affected_dates' => array_slice($affectedDates, 0, 31),
            'affected_dates_truncated' => count($affectedDates) > 31,
            'affected_months' => array_slice($affectedMonths, 0, 12),
            'workforce_ids' => array_slice($workforceIds, 0, 50),
            'total_amount' => $hasAmount ? round($totalAmount, 2) : null,
            'currency' => $entityMeta['currency'] ?? null,
            'reason' => $reason,
            'summary' => $summaryText,
            'rows' => array_slice($previewRows, 0, 50),
            'rows_truncated' => count($previewRows) > 50,
            'before_snapshot' => array_slice($beforeSnapshots, 0, 50),
            'after_snapshot' => array_slice($afterSnapshots, 0, 50),
        ];

        return $this->proposalService->proposeAndStage(
            $freshUser,
            [
                'module_key' => TrashMutationCatalog::MODULE_KEY,
                'action_name' => $actionName,
                'operation_type' => $operation,
                'domain_service' => TrashMutationCatalog::DOMAIN_SERVICE,
                'risk_level' => $riskLevel,
                'is_bulk' => $isBulk,
                'atomicity_mode' => 'all_or_nothing',
                'duplicate_policy' => 'reject',
                'executable' => true,
                'target_count' => $targetCount,
                'target_identifiers' => $targetIds,
                'target_versions' => $targetVersions,
                'normalized_payload' => $normalizedPayload,
                'required_permissions' => ['ai.mutations.delete', $satisfiedModulePerm],
                'conversation_id' => $context['conversation_id'] ?? ($input['conversation_id'] ?? null),
                'ai_message_id' => $context['ai_message_id'] ?? ($input['ai_message_id'] ?? null),
                'agent_run_id' => $context['agent_run_id'] ?? ($input['agent_run_id'] ?? null),
                'idempotency_key' => $input['idempotency_key'] ?? null,
            ],
            $previewData,
            $request
        );
    }

    /**
     * Prevent soft-deleting or restoring FortnightActivity rows belonging to an already-paid fortnight period.
     *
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
