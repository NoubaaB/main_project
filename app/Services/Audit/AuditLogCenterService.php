<?php

namespace App\Services\Audit;

use App\Models\AccountingEntry;
use App\Models\AccountingJournal;
use App\Models\AiMutationAuditLog;
use App\Models\AiToolCall;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only query, normalization, scoping, and redaction service for Stage 9C Audit Log Center.
 *
 * Security & performance invariants:
 * - Zero DB writes on any method.
 * - Strict zero-bypass permission checks via AuditPermissionGuard.
 * - Bounded date windows (MAX_DATE_RANGE_DAYS = 366) on every list query.
 * - Deterministic indexed ordering (`ORDER BY id DESC`) with zero filesorts.
 * - Header-only search (`max:80`); never scans JSON blobs or `error_message`.
 * - Eager-loads user relations with `->withTrashed()->select('id', 'name')` + stored-name fallback.
 */
class AuditLogCenterService
{
    public const MAX_DATE_RANGE_DAYS = 366;
    public const DEFAULT_PER_PAGE = 25;
    public const MAX_PER_PAGE = 100;
    public const MAX_FILTER_OPTIONS = 100;
    public const MAX_SEARCH_LENGTH = 80;

    public function __construct(
        private readonly AuditPermissionGuard $guard,
        private readonly AuditRedactionService $redaction,
    ) {
    }

    /**
     * Build permitted sources, verbatim capability map, and strictly scoped filter options.
     *
     * @return array<string, mixed>
     */
    public function getSourcesPayload(User $user): array
    {
        $freshUser = $this->guard->assertAnyAuditPermission($user);
        $permittedSources = $this->guard->permittedSources($freshUser);
        $canViewAllToolCalls = $this->guard->canViewAllAiToolCalls($freshUser);
        $canViewSql = $this->guard->canViewAiSql($freshUser);

        $sources = [];
        foreach ($permittedSources as $sourceKey) {
            $sources[] = match ($sourceKey) {
                AuditPermissionGuard::SOURCE_GENERAL_AUDIT => [
                    'key' => AuditPermissionGuard::SOURCE_GENERAL_AUDIT,
                    'can_view_all_actors' => true,
                    'can_view_sql' => $canViewSql,
                    'tamper_evident' => false,
                    'immutable' => false,
                ],
                AuditPermissionGuard::SOURCE_AI_MUTATIONS => [
                    'key' => AuditPermissionGuard::SOURCE_AI_MUTATIONS,
                    'can_view_all_actors' => true,
                    'can_view_sql' => $canViewSql,
                    'tamper_evident' => true,
                    'immutable' => true,
                ],
                AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL => [
                    'key' => AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL,
                    'can_view_all_actors' => true,
                    'can_view_sql' => $canViewSql,
                    'tamper_evident' => true,
                    'immutable' => true,
                ],
                AuditPermissionGuard::SOURCE_AI_TOOL_CALLS => [
                    'key' => AuditPermissionGuard::SOURCE_AI_TOOL_CALLS,
                    'can_view_all_actors' => $canViewAllToolCalls,
                    'can_view_sql' => $canViewSql,
                    'tamper_evident' => false,
                    'immutable' => false,
                ],
            };
        }

        $filterOptions = [
            'actors_by_source' => [],
        ];

        if (in_array(AuditPermissionGuard::SOURCE_GENERAL_AUDIT, $permittedSources, true)) {
            $generalBase = $this->baseGeneralAuditQuery($freshUser);

            $actions = (clone $generalBase)
                ->select('action')
                ->whereNotNull('action')
                ->distinct()
                ->orderBy('action')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->pluck('action')
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->values()
                ->all();

            $rawTypes = (clone $generalBase)
                ->select('auditable_type')
                ->whereNotNull('auditable_type')
                ->distinct()
                ->limit(self::MAX_FILTER_OPTIONS * 2)
                ->pluck('auditable_type')
                ->all();

            $entityTypes = [];
            foreach ($rawTypes as $rawType) {
                $norm = $this->guard->normalizeEntityType((string) $rawType);
                if ($norm !== '' && $this->guard->canAccessGeneralAuditEntityType($freshUser, $norm)) {
                    $entityTypes[$norm] = $norm;
                }
            }
            $entityTypes = array_values($entityTypes);
            sort($entityTypes, SORT_STRING);
            $entityTypes = array_slice($entityTypes, 0, self::MAX_FILTER_OPTIONS);

            $filterOptions['actions'] = $actions;
            $filterOptions['entity_types'] = $entityTypes;
            $filterOptions['actors_by_source'][AuditPermissionGuard::SOURCE_GENERAL_AUDIT] =
                $this->resolveGeneralAuditActors($freshUser);
        }

        if (in_array(AuditPermissionGuard::SOURCE_AI_MUTATIONS, $permittedSources, true)) {
            $filterOptions['event_types'] = AiMutationAuditLog::query()
                ->select('event_type')
                ->whereNotNull('event_type')
                ->distinct()
                ->orderBy('event_type')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->pluck('event_type')
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->values()
                ->all();

            $filterOptions['module_keys'] = AiMutationAuditLog::query()
                ->select('module_key')
                ->whereNotNull('module_key')
                ->distinct()
                ->orderBy('module_key')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->pluck('module_key')
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->values()
                ->all();

            $filterOptions['result_statuses'] = AiMutationAuditLog::query()
                ->select('result_status')
                ->whereNotNull('result_status')
                ->distinct()
                ->orderBy('result_status')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->pluck('result_status')
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->values()
                ->all();

            $filterOptions['actors_by_source'][AuditPermissionGuard::SOURCE_AI_MUTATIONS] =
                $this->resolveAiMutationActors();
        }

        if (in_array(AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL, $permittedSources, true)) {
            $filterOptions['journals'] = AccountingJournal::query()
                ->select(['code', 'label'])
                ->orderBy('code')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->get()
                ->map(fn (AccountingJournal $j) => [
                    'code' => (string) $j->code,
                    'label' => (string) $j->label,
                ])
                ->values()
                ->all();

            $filterOptions['fiscal_years'] = AccountingEntry::query()
                ->select('fiscal_year')
                ->distinct()
                ->orderByDesc('fiscal_year')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->pluck('fiscal_year')
                ->map(fn ($y) => (int) $y)
                ->values()
                ->all();

            $filterOptions['entry_statuses'] = [
                AccountingEntry::STATUS_DRAFT,
                AccountingEntry::STATUS_VALIDATED,
            ];

            $filterOptions['actors_by_source'][AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL] =
                $this->resolveAccountingActors();
        }

        if (in_array(AuditPermissionGuard::SOURCE_AI_TOOL_CALLS, $permittedSources, true)) {
            $toolQuery = AiToolCall::query();
            if (!$canViewAllToolCalls) {
                $toolQuery->where('user_id', (int) $freshUser->id);
            }

            $filterOptions['tool_names'] = (clone $toolQuery)
                ->select('tool_name')
                ->whereNotNull('tool_name')
                ->distinct()
                ->orderBy('tool_name')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->pluck('tool_name')
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->values()
                ->all();

            $filterOptions['tool_statuses'] = (clone $toolQuery)
                ->select('status')
                ->whereNotNull('status')
                ->distinct()
                ->orderBy('status')
                ->limit(self::MAX_FILTER_OPTIONS)
                ->pluck('status')
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->values()
                ->all();

            $filterOptions['actors_by_source'][AuditPermissionGuard::SOURCE_AI_TOOL_CALLS] =
                $this->resolveAiToolCallActors($freshUser, $canViewAllToolCalls);
        }

        return [
            'ok' => true,
            'sources' => $sources,
            'permissions' => $this->guard->permissionsMapForUser($freshUser),
            'filter_options' => $filterOptions,
        ];
    }

    /**
     * Resolve paginated, authorized, redacted logs for a source.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getLogs(User $user, string $source, array $filters): array
    {
        $freshUser = $this->guard->assertSourcePermission($user, $source);

        // Prober-safe checks BEFORE running bounded queries
        if ($source === AuditPermissionGuard::SOURCE_GENERAL_AUDIT && !empty($filters['entity_type'])) {
            $requestedEntityType = $this->guard->normalizeEntityType((string) $filters['entity_type']);
            if (!$this->guard->canAccessGeneralAuditEntityType($freshUser, $requestedEntityType)) {
                throw new AuthorizationException(
                    "Forbidden: unauthorized entity_type '{$requestedEntityType}'."
                );
            }
        }

        if ($source === AuditPermissionGuard::SOURCE_AI_TOOL_CALLS && !empty($filters['actor_id'])) {
            $requestedActorId = (int) $filters['actor_id'];
            if (!$this->guard->canViewAllAiToolCalls($freshUser) && $requestedActorId !== (int) $freshUser->id) {
                throw new AuthorizationException(
                    'Forbidden: cannot inspect another user\'s AI tool calls.'
                );
            }
        }

        $rawDateFrom = $filters['date_from'] ?? null;
        if ($rawDateFrom !== null && !is_string($rawDateFrom)) {
            throw ValidationException::withMessages([
                'date_from' => ['Invalid date format.'],
            ]);
        }

        $rawDateTo = $filters['date_to'] ?? null;
        if ($rawDateTo !== null && !is_string($rawDateTo)) {
            throw ValidationException::withMessages([
                'date_to' => ['Invalid date format.'],
            ]);
        }

        [$dateFrom, $dateTo] = $this->resolveDateWindow($rawDateFrom, $rawDateTo);

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $search = $this->normalizeSearch($filters['search'] ?? null);

        $paginator = match ($source) {
            AuditPermissionGuard::SOURCE_GENERAL_AUDIT => $this->queryGeneralAudit($freshUser, $dateFrom, $dateTo, $filters, $search, $page, $perPage),
            AuditPermissionGuard::SOURCE_AI_MUTATIONS => $this->queryAiMutations($freshUser, $dateFrom, $dateTo, $filters, $search, $page, $perPage),
            AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL => $this->queryAccountingJournal($freshUser, $dateFrom, $dateTo, $filters, $search, $page, $perPage),
            AuditPermissionGuard::SOURCE_AI_TOOL_CALLS => $this->queryAiToolCalls($freshUser, $dateFrom, $dateTo, $filters, $search, $page, $perPage),
            default => throw new AuthorizationException("Unknown audit source '{$source}'."),
        };

        $items = [];
        foreach ($paginator->items() as $row) {
            $items[] = match ($source) {
                AuditPermissionGuard::SOURCE_GENERAL_AUDIT => $this->formatGeneralAuditListRow($row),
                AuditPermissionGuard::SOURCE_AI_MUTATIONS => $this->formatAiMutationListRow($row),
                AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL => $this->formatAccountingJournalListRow($row),
                AuditPermissionGuard::SOURCE_AI_TOOL_CALLS => $this->formatAiToolCallListRow($row),
            };
        }

        return [
            'ok' => true,
            'source' => $source,
            'logs' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'last_updated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Fetch a single authorized, redacted detail record (returns null if record ID does not exist).
     *
     * @return array<string, mixed>|null
     */
    public function getLogDetail(User $user, string $source, int $id): ?array
    {
        $freshUser = $this->guard->assertSourcePermission($user, $source);

        if ($id < 1) {
            return null;
        }

        return match ($source) {
            AuditPermissionGuard::SOURCE_GENERAL_AUDIT => $this->findGeneralAuditDetail($freshUser, $id),
            AuditPermissionGuard::SOURCE_AI_MUTATIONS => $this->findAiMutationDetail($freshUser, $id),
            AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL => $this->findAccountingJournalDetail($freshUser, $id),
            AuditPermissionGuard::SOURCE_AI_TOOL_CALLS => $this->findAiToolCallDetail($freshUser, $id),
            default => throw new AuthorizationException("Unknown audit source '{$source}'."),
        };
    }

    /**
     * Enforce bounded date window (`MAX_DATE_RANGE_DAYS = 366`) including omitted and single-sided bounds.
     *
     * @return array{0: string, 1: string}
     */
    public function resolveDateWindow(?string $rawDateFrom, ?string $rawDateTo): array
    {
        $hasFrom = is_string($rawDateFrom) && trim($rawDateFrom) !== '';
        $hasTo = is_string($rawDateTo) && trim($rawDateTo) !== '';

        $today = now()->startOfDay();

        if (!$hasFrom && !$hasTo) {
            return [
                $today->copy()->subDays(self::MAX_DATE_RANGE_DAYS)->toDateString(),
                $today->toDateString(),
            ];
        }

        if ($hasFrom && !$hasTo) {
            $from = $this->parseDateOrFail((string) $rawDateFrom, 'date_from');
            $maxTo = $from->copy()->addDays(self::MAX_DATE_RANGE_DAYS);
            $to = $from->gt($today) ? $from->copy() : ($maxTo->lt($today) ? $maxTo : $today->copy());

            return [$from->toDateString(), $to->toDateString()];
        }

        if (!$hasFrom && $hasTo) {
            $to = $this->parseDateOrFail((string) $rawDateTo, 'date_to');
            $from = $to->copy()->subDays(self::MAX_DATE_RANGE_DAYS);

            return [$from->toDateString(), $to->toDateString()];
        }

        $from = $this->parseDateOrFail((string) $rawDateFrom, 'date_from');
        $to = $this->parseDateOrFail((string) $rawDateTo, 'date_to');

        if ($to->lt($from)) {
            throw ValidationException::withMessages([
                'date_to' => ['date_to must be greater than or equal to date_from.'],
            ]);
        }

        if ($from->diffInDays($to) > self::MAX_DATE_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'date_to' => ['Date range cannot exceed ' . self::MAX_DATE_RANGE_DAYS . ' days.'],
            ]);
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    private function parseDateOrFail(string $rawDate, string $field): Carbon
    {
        try {
            return Carbon::parse(trim($rawDate))->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $field => ['Invalid date format.'],
            ]);
        }
    }

    private function baseGeneralAuditQuery(User $user): Builder
    {
        $permittedTypes = $this->guard->permittedGeneralAuditTypes($user);
        $query = AuditLog::query();

        if (empty($permittedTypes)) {
            return $query->whereRaw('1 = 0');
        }

        $query->whereIn('auditable_type', $permittedTypes);

        $proactiveVariants = $this->guard->expandTypeVariants(AuditPermissionGuard::SELF_SCOPED_GENERAL_AUDIT_TYPES);
        if (!empty($proactiveVariants)) {
            $query->where(function (Builder $q) use ($proactiveVariants, $user): void {
                $q->whereNotIn('auditable_type', $proactiveVariants)
                    ->orWhere('user_id', (int) $user->id);
            });
        }

        return $query;
    }

    private function queryGeneralAudit(
        User $user,
        string $dateFrom,
        string $dateTo,
        array $filters,
        string $search,
        int $page,
        int $perPage
    ) {
        $query = $this->baseGeneralAuditQuery($user)
            ->with(['user' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name')])
            ->whereBetween('created_at', [
                Carbon::parse($dateFrom)->startOfDay(),
                Carbon::parse($dateTo)->endOfDay(),
            ]);

        if (!empty($filters['entity_type'])) {
            $variants = $this->guard->expandTypeVariants([(string) $filters['entity_type']]);
            $query->whereIn('auditable_type', $variants);
        }

        if (!empty($filters['action'])) {
            $query->where('action', trim((string) $filters['action']));
        }

        if (!empty($filters['actor_id'])) {
            $query->where('user_id', (int) $filters['actor_id']);
        }

        if ($search !== '') {
            $like = '%' . $this->escapeLike($search) . '%';
            $query->where(function (Builder $q) use ($like, $search): void {
                $q->where('user_name', 'like', $like)
                    ->orWhere('auditable_type', 'like', $like)
                    ->orWhere('action', 'like', $like);
                if (ctype_digit($search)) {
                    $num = (int) $search;
                    $q->orWhere('id', $num)->orWhere('auditable_id', $num);
                }
            });
        }

        return $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
    }

    private function queryAiMutations(
        User $user,
        string $dateFrom,
        string $dateTo,
        array $filters,
        string $search,
        int $page,
        int $perPage
    ) {
        $query = AiMutationAuditLog::query()
            ->with(['actor' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name')])
            ->whereBetween('created_at', [
                Carbon::parse($dateFrom)->startOfDay(),
                Carbon::parse($dateTo)->endOfDay(),
            ]);

        if (!empty($filters['event_type'])) {
            $query->where('event_type', trim((string) $filters['event_type']));
        }

        if (!empty($filters['module_key'])) {
            $query->where('module_key', trim((string) $filters['module_key']));
        }

        if (!empty($filters['result_status'])) {
            $query->where('result_status', trim((string) $filters['result_status']));
        }

        if (!empty($filters['actor_id'])) {
            $query->where('actor_user_id', (int) $filters['actor_id']);
        }

        if ($search !== '') {
            $like = '%' . $this->escapeLike($search) . '%';
            $query->where(function (Builder $q) use ($like, $search): void {
                $q->where('audit_ref', 'like', $like)
                    ->orWhere('proposal_uuid', 'like', $like)
                    ->orWhere('event_type', 'like', $like)
                    ->orWhere('actor_name', 'like', $like)
                    ->orWhere('module_key', 'like', $like)
                    ->orWhere('action_name', 'like', $like)
                    ->orWhere('target_type', 'like', $like)
                    ->orWhere('target_id', 'like', $like)
                    ->orWhere('result_status', 'like', $like);
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        return $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
    }

    private function queryAccountingJournal(
        User $user,
        string $dateFrom,
        string $dateTo,
        array $filters,
        string $search,
        int $page,
        int $perPage
    ) {
        $query = AccountingEntry::query()
            ->with([
                'journal:id,code,label',
                'validatedBy' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name'),
                'createdBy' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name'),
            ])
            ->whereBetween('entry_date', [$dateFrom, $dateTo]);

        if (!empty($filters['fiscal_year'])) {
            $query->where('fiscal_year', (int) $filters['fiscal_year']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', trim((string) $filters['status']));
        }

        if (!empty($filters['journal_code'])) {
            $code = trim((string) $filters['journal_code']);
            $query->whereHas('journal', fn (Builder $jq) => $jq->where('code', $code));
        }

        if (!empty($filters['actor_id'])) {
            $actorId = (int) $filters['actor_id'];
            $query->where(function (Builder $q) use ($actorId): void {
                $q->where('validated_by', $actorId)->orWhere('created_by', $actorId);
            });
        }

        if ($search !== '') {
            if ($this->redaction->scrubString($search) !== $search) {
                $query->whereRaw('1 = 0');
            } else {
                $like = '%' . $this->escapeLike($search) . '%';
                $query->where(function (Builder $q) use ($like, $search): void {
                    $q->where('general_account_code', 'like', $like)
                        ->orWhere('general_account_label', 'like', $like)
                        ->orWhere('auxiliary_account_code', 'like', $like)
                        ->orWhere('auxiliary_account_label', 'like', $like)
                        ->orWhere('source_type', 'like', $like);
                    if (ctype_digit($search)) {
                        $num = (int) $search;
                        $q->orWhere('entry_number', $num)->orWhere('id', $num);
                    }
                });
            }
        }

        return $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
    }

    private function queryAiToolCalls(
        User $user,
        string $dateFrom,
        string $dateTo,
        array $filters,
        string $search,
        int $page,
        int $perPage
    ) {
        $canViewAll = $this->guard->canViewAllAiToolCalls($user);

        $query = AiToolCall::query()
            ->with(['user' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name')])
            ->whereBetween('created_at', [
                Carbon::parse($dateFrom)->startOfDay(),
                Carbon::parse($dateTo)->endOfDay(),
            ]);

        if (!$canViewAll) {
            $query->where('user_id', (int) $user->id);
        } elseif (!empty($filters['actor_id'])) {
            $query->where('user_id', (int) $filters['actor_id']);
        }

        if (!empty($filters['tool_name'])) {
            $query->where('tool_name', trim((string) $filters['tool_name']));
        }

        if (!empty($filters['status'])) {
            $query->where('status', trim((string) $filters['status']));
        }

        if ($search !== '') {
            $like = '%' . $this->escapeLike($search) . '%';
            $query->where(function (Builder $q) use ($like, $search): void {
                $q->where('tool_name', 'like', $like)
                    ->orWhere('status', 'like', $like)
                    ->orWhere('agent_run_id', 'like', $like)
                    ->orWhere('model_id', 'like', $like);
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        return $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
    }

    private function findGeneralAuditDetail(User $user, int $id): ?array
    {
        /** @var AuditLog|null $row */
        $row = AuditLog::query()
            ->with(['user' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name')])
            ->find($id);

        if ($row === null) {
            return null;
        }

        if (!$this->guard->canAccessGeneralAuditEntityType($user, (string) $row->auditable_type)) {
            throw new AuthorizationException('Forbidden: unauthorized audit entity type.');
        }

        if (
            $this->guard->isSelfScopedGeneralAuditType((string) $row->auditable_type)
            && (int) $row->user_id !== (int) $user->id
        ) {
            throw new AuthorizationException('Forbidden: cannot inspect another user\'s proactive alert audit.');
        }

        $oldValues = is_array($row->old_values) ? $this->redaction->redactArray($row->old_values) : null;
        $newValues = is_array($row->new_values) ? $this->redaction->redactArray($row->new_values) : null;
        $changedKeys = $this->extractChangedKeys($row->old_values, $row->new_values);

        return array_merge($this->formatGeneralAuditListRow($row), [
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'changed_keys' => $changedKeys,
        ]);
    }

    private function findAiMutationDetail(User $user, int $id): ?array
    {
        /** @var AiMutationAuditLog|null $row */
        $row = AiMutationAuditLog::query()
            ->with(['actor' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name')])
            ->find($id);

        if ($row === null) {
            return null;
        }

        $canViewSql = $this->guard->canViewAiSql($user);

        $beforeSnapshot = null;
        if (is_array($row->before_snapshot)) {
            $snap = $canViewSql ? $row->before_snapshot : $this->redaction->stripSqlMetadata($row->before_snapshot);
            $beforeSnapshot = $this->redaction->redactArray($snap);
        }

        $afterSnapshot = null;
        if (is_array($row->after_snapshot)) {
            $snap = $canViewSql ? $row->after_snapshot : $this->redaction->stripSqlMetadata($row->after_snapshot);
            $afterSnapshot = $this->redaction->redactArray($snap);
        }

        $resultSummary = null;
        if (is_array($row->result_summary)) {
            $summary = $canViewSql ? $row->result_summary : $this->redaction->stripSqlMetadata($row->result_summary);
            $resultSummary = $this->redaction->redactArray($summary);
        }

        $errorMessage = null;
        if (is_string($row->error_message) && $row->error_message !== '') {
            $errorMessage = $canViewSql
                ? $this->redaction->scrubString($row->error_message)
                : $this->redaction->sanitizeSqlError($row->error_message);
        }

        return array_merge($this->formatAiMutationListRow($row), [
            'domain_service' => $row->domain_service,
            'client_ip' => AuditRedactionService::REDACTED_VALUE,
            'user_agent_hash' => AuditRedactionService::REDACTED_VALUE,
            'permission_fingerprint' => AuditRedactionService::REDACTED_VALUE,
            'idempotency_key' => AuditRedactionService::REDACTED_VALUE,
            'before_snapshot' => $beforeSnapshot,
            'after_snapshot' => $afterSnapshot,
            'result_summary' => $resultSummary,
            'error_message' => $errorMessage,
        ]);
    }

    private function findAccountingJournalDetail(User $user, int $id): ?array
    {
        /** @var AccountingEntry|null $row */
        $row = AccountingEntry::query()
            ->with([
                'journal:id,code,label',
                'validatedBy' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name'),
                'createdBy' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name'),
            ])
            ->find($id);

        if ($row === null) {
            return null;
        }

        return array_merge($this->formatAccountingJournalListRow($row), [
            'justification' => $row->justification !== null
                ? $this->redaction->scrubString((string) $row->justification)
                : null,
            'lettrage_code' => $row->lettrage_code,
            'lettrage_date' => $row->lettrage_date?->format('Y-m-d'),
            'currency_code' => $row->currency_code,
            'currency_amount' => $row->currency_amount !== null ? (string) $row->currency_amount : null,
        ]);
    }

    private function findAiToolCallDetail(User $user, int $id): ?array
    {
        /** @var AiToolCall|null $row */
        $row = AiToolCall::query()
            ->with(['user' => fn ($q) => $q->withTrashed()->without('role')->select('id', 'name')])
            ->find($id);

        if ($row === null) {
            return null;
        }

        $canViewAll = $this->guard->canViewAllAiToolCalls($user);
        if (!$canViewAll && (int) $row->user_id !== (int) $user->id) {
            throw new AuthorizationException('Forbidden: cannot inspect another user\'s AI tool call.');
        }

        $canViewSql = $this->guard->canViewAiSql($user);
        $hasUsersManage = $this->guard->hasExplicitPermission($user, AuditPermissionGuard::PERM_USERS_MANAGE);
        $isCrossUserIncognito = (bool) $row->incognito && (int) $row->user_id !== (int) $user->id;

        $requiredToolPerms = is_array($row->required_permissions)
            ? array_values(array_filter(array_map('strval', $row->required_permissions), fn (string $p) => trim($p) !== ''))
            : [];

        $lacksToolPermissions = !$hasUsersManage
            && !empty($requiredToolPerms)
            && !$this->guard->hasExplicitPermission($user, $requiredToolPerms);

        if ($isCrossUserIncognito) {
            $arguments = AuditRedactionService::REDACTED_VALUE;
            $resultSummary = AuditRedactionService::REDACTED_VALUE;
            $errorMessage = AuditRedactionService::REDACTED_VALUE;
        } else {
            if ($lacksToolPermissions) {
                $arguments = AuditRedactionService::REDACTED_VALUE;
                $resultSummary = AuditRedactionService::REDACTED_VALUE;
            } else {
                $arguments = null;
                if (is_array($row->arguments)) {
                    $cleanArgs = $canViewSql
                        ? $row->arguments
                        : $this->redaction->stripSqlAndSchemaFromArguments($row->arguments);
                    $arguments = $this->redaction->redactArray($cleanArgs);
                }

                $resultSummary = null;
                if (is_array($row->result_summary)) {
                    $cleanSummary = $canViewSql
                        ? $row->result_summary
                        : $this->redaction->stripSqlMetadata($row->result_summary);
                    $resultSummary = $this->redaction->redactArray($cleanSummary);
                }
            }

            $errorMessage = null;
            if (is_string($row->error_message) && $row->error_message !== '') {
                $errorMessage = $canViewSql
                    ? $this->redaction->scrubString($row->error_message)
                    : $this->redaction->sanitizeSqlError($row->error_message);
            }
        }

        return array_merge($this->formatAiToolCallListRow($row), [
            'arguments' => $arguments,
            'result_summary' => $resultSummary,
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatGeneralAuditListRow(AuditLog $row): array
    {
        $changedKeys = $this->extractChangedKeys($row->old_values, $row->new_values);

        return [
            'id' => (int) $row->id,
            'source' => AuditPermissionGuard::SOURCE_GENERAL_AUDIT,
            'actor_id' => $row->user_id !== null ? (int) $row->user_id : null,
            'actor_name' => $this->resolveUserName($row->user, $row->user_name),
            'action' => (string) $row->action,
            'entity_type' => $this->guard->normalizeEntityType((string) $row->auditable_type),
            'entity_id' => $row->auditable_id !== null ? (int) $row->auditable_id : null,
            'summary' => [
                'changed_count' => count($changedKeys),
                'changed_keys' => array_slice($changedKeys, 0, 10),
            ],
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAiMutationListRow(AiMutationAuditLog $row): array
    {
        return [
            'id' => (int) $row->id,
            'source' => AuditPermissionGuard::SOURCE_AI_MUTATIONS,
            'audit_ref' => (string) $row->audit_ref,
            'proposal_uuid' => $row->proposal_uuid,
            'proposal_hash' => $row->proposal_hash,
            'agent_run_id' => $row->agent_run_id,
            'event_type' => (string) $row->event_type,
            'actor_id' => $row->actor_user_id !== null ? (int) $row->actor_user_id : null,
            'actor_name' => $this->resolveUserName($row->actor, $row->actor_name),
            'actor_role' => $row->actor_role,
            'permission_granted' => (bool) $row->permission_granted,
            'permissions_checked' => is_array($row->permissions_checked) ? $row->permissions_checked : [],
            'module_key' => $row->module_key,
            'action_name' => $row->action_name,
            'target_type' => $row->target_type,
            'target_id' => $row->target_id,
            'target_count' => (int) $row->target_count,
            'result_status' => (string) $row->result_status,
            'prev_hash' => $row->prev_hash,
            'entry_hash' => $row->entry_hash,
            'retention_until' => $row->retention_until?->toIso8601String(),
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAccountingJournalListRow(AccountingEntry $row): array
    {
        $actorModel = $row->validatedBy ?? $row->createdBy;
        $actorId = $row->validated_by ?? $row->created_by;

        return [
            'id' => (int) $row->id,
            'source' => AuditPermissionGuard::SOURCE_ACCOUNTING_JOURNAL,
            'fiscal_year' => (int) $row->fiscal_year,
            'entry_number' => (int) $row->entry_number,
            'line_number' => (int) $row->line_number,
            'journal_code' => $row->journal?->code,
            'journal_label' => $row->journal?->label,
            'entry_date' => $row->entry_date?->format('Y-m-d'),
            'document_ref' => $row->document_ref !== null
                ? $this->redaction->scrubString((string) $row->document_ref)
                : null,
            'document_date' => $row->document_date?->format('Y-m-d'),
            'general_account_code' => $row->general_account_code,
            'general_account_label' => $row->general_account_label,
            'auxiliary_account_code' => $row->auxiliary_account_code,
            'auxiliary_account_label' => $row->auxiliary_account_label,
            'label' => $this->redaction->scrubString((string) $row->label),
            'debit' => (string) $row->debit,
            'credit' => (string) $row->credit,
            'source_type' => $row->source_type,
            'source_id' => $row->source_id !== null ? (int) $row->source_id : null,
            'reversed_fiscal_year' => $row->reversed_fiscal_year !== null ? (int) $row->reversed_fiscal_year : null,
            'reversed_entry_number' => $row->reversed_entry_number !== null ? (int) $row->reversed_entry_number : null,
            'status' => (string) $row->status,
            'is_immutable' => $row->status === AccountingEntry::STATUS_VALIDATED,
            'validated_at' => $row->validated_at?->toIso8601String(),
            'actor_id' => $actorId !== null ? (int) $actorId : null,
            'actor_name' => $actorModel?->name,
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAiToolCallListRow(AiToolCall $row): array
    {
        return [
            'id' => (int) $row->id,
            'source' => AuditPermissionGuard::SOURCE_AI_TOOL_CALLS,
            'agent_run_id' => (string) $row->agent_run_id,
            'tool_call_id' => $row->tool_call_id,
            'tool_name' => (string) $row->tool_name,
            'round_number' => (int) $row->round_number,
            'status' => (string) $row->status,
            'permission_granted' => (bool) $row->permission_granted,
            'required_permissions' => is_array($row->required_permissions) ? $row->required_permissions : [],
            'row_count' => $row->row_count !== null ? (int) $row->row_count : null,
            'duration_ms' => $row->duration_ms !== null ? (int) $row->duration_ms : null,
            'model_id' => $row->model_id,
            'incognito' => (bool) $row->incognito,
            'actor_id' => $row->user_id !== null ? (int) $row->user_id : null,
            'actor_name' => $row->user?->name,
            'actor_role' => $row->actor_role,
            'started_at' => $row->started_at?->toIso8601String(),
            'finished_at' => $row->finished_at?->toIso8601String(),
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function resolveGeneralAuditActors(User $user): array
    {
        $rows = $this->baseGeneralAuditQuery($user)
            ->select(['user_id', DB::raw('MAX(user_name) as fallback_name')])
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->limit(self::MAX_FILTER_OPTIONS)
            ->get();

        $ids = $rows->pluck('user_id')->filter()->map(fn ($id) => (int) $id)->all();
        $userNames = !empty($ids)
            ? User::withTrashed()->without('role')->whereIn('id', $ids)->pluck('name', 'id')->all()
            : [];

        $actors = [];
        foreach ($rows as $row) {
            $id = (int) $row->user_id;
            $name = $userNames[$id] ?? ($row->fallback_name ?: "User #{$id}");
            $actors[] = ['id' => $id, 'name' => (string) $name];
        }

        usort($actors, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return array_slice($actors, 0, self::MAX_FILTER_OPTIONS);
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function resolveAiMutationActors(): array
    {
        $rows = AiMutationAuditLog::query()
            ->select(['actor_user_id', DB::raw('MAX(actor_name) as fallback_name')])
            ->whereNotNull('actor_user_id')
            ->groupBy('actor_user_id')
            ->limit(self::MAX_FILTER_OPTIONS)
            ->get();

        $ids = $rows->pluck('actor_user_id')->filter()->map(fn ($id) => (int) $id)->all();
        $userNames = !empty($ids)
            ? User::withTrashed()->without('role')->whereIn('id', $ids)->pluck('name', 'id')->all()
            : [];

        $actors = [];
        foreach ($rows as $row) {
            $id = (int) $row->actor_user_id;
            $name = $userNames[$id] ?? ($row->fallback_name ?: "User #{$id}");
            $actors[] = ['id' => $id, 'name' => (string) $name];
        }

        usort($actors, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return array_slice($actors, 0, self::MAX_FILTER_OPTIONS);
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function resolveAccountingActors(): array
    {
        $validatedIds = AccountingEntry::query()
            ->whereNotNull('validated_by')
            ->distinct()
            ->limit(self::MAX_FILTER_OPTIONS)
            ->pluck('validated_by')
            ->map(fn ($id) => (int) $id)
            ->all();

        $createdIds = AccountingEntry::query()
            ->whereNotNull('created_by')
            ->distinct()
            ->limit(self::MAX_FILTER_OPTIONS)
            ->pluck('created_by')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = array_slice(array_values(array_unique(array_merge($validatedIds, $createdIds))), 0, self::MAX_FILTER_OPTIONS);
        if (empty($ids)) {
            return [];
        }

        return User::withTrashed()
            ->without('role')
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->limit(self::MAX_FILTER_OPTIONS)
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function resolveAiToolCallActors(User $user, bool $canViewAll): array
    {
        if (!$canViewAll) {
            return [
                ['id' => (int) $user->id, 'name' => (string) $user->name],
            ];
        }

        $ids = AiToolCall::query()
            ->whereNotNull('user_id')
            ->distinct()
            ->limit(self::MAX_FILTER_OPTIONS)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($ids)) {
            return [];
        }

        return User::withTrashed()
            ->without('role')
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->limit(self::MAX_FILTER_OPTIONS)
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function extractChangedKeys(mixed $oldValues, mixed $newValues): array
    {
        $oldKeys = is_array($oldValues) ? array_keys($oldValues) : [];
        $newKeys = is_array($newValues) ? array_keys($newValues) : [];

        $merged = array_values(array_unique(array_merge(
            array_map('strval', $oldKeys),
            array_map('strval', $newKeys)
        )));

        return array_values(array_filter($merged, fn (string $k) => trim($k) !== ''));
    }

    private function resolveUserName(?User $user, ?string $fallback): ?string
    {
        if ($user !== null && trim((string) $user->name) !== '') {
            return (string) $user->name;
        }

        if ($fallback !== null && trim($fallback) !== '') {
            return $fallback;
        }

        return null;
    }

    private function normalizeSearch(mixed $raw): string
    {
        if (!is_string($raw)) {
            return '';
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        return mb_substr($trimmed, 0, self::MAX_SEARCH_LENGTH, 'UTF-8');
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
