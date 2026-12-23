<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Models\Workforce;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Mutations\TrashMutationCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Strictly read-only native AI tool to inspect and retrieve soft-deleted (trashed) ERP records.
 *
 * Registered in `AiToolRegistry` (gated on `ai_prompt.view` + target entity's `*.view` permission).
 * Uses `Model::onlyTrashed()` exclusively and NEVER mutates any database rows.
 */
class ListSoftDeletedRecordsTool implements AiToolInterface
{
    public function name(): string
    {
        return 'list_soft_deleted_records';
    }

    public function description(): string
    {
        return 'Read-only trash inspector: retrieve and inspect soft-deleted (trashed) records for an allowlisted ERP entity (e.g. `fortnight_activities`, `charges`, `production`, `shippings`, `spare_parts`, `clients`, `suppliers`, `warehouses`, `fish_types`, `workforces`, `sections`, `corporals`, categories). Supports filtering by `date` (accepts YYYY/MM/DD or YYYY-MM-DD), `date_from`, `date_to`, `record_ids`, `workforce_name`, or `search`. Call with `entity: "list_entities"` or omit `entity` to list authorized entities and their trashed counts.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'entity' => [
                    'type' => 'string',
                    'description' => 'Allowlisted ERP entity name or alias (e.g. "fortnight_activities", "charges", "production", "shippings", "spare_parts", "clients", "suppliers", "warehouses", "fish_types", "workforces", "sections", "corporals", or "list_entities").',
                ],
                'date' => [
                    'type' => 'string',
                    'description' => 'Optional exact business date filter (accepts YYYY-MM-DD or YYYY/MM/DD, e.g. "2026-12-20" or "2026/12/20").',
                ],
                'date_from' => [
                    'type' => 'string',
                    'description' => 'Optional inclusive start date filter (YYYY-MM-DD or YYYY/MM/DD).',
                ],
                'date_to' => [
                    'type' => 'string',
                    'description' => 'Optional inclusive end date filter (YYYY-MM-DD or YYYY/MM/DD).',
                ],
                'record_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Optional specific trashed record IDs to inspect.',
                ],
                'workforce_id' => [
                    'type' => 'integer',
                    'description' => 'Optional workforce ID filter (for fortnight_activities).',
                ],
                'workforce_name' => [
                    'type' => 'string',
                    'description' => 'Optional partial workforce name filter (for fortnight_activities).',
                ],
                'search' => [
                    'type' => 'string',
                    'description' => 'Optional free-text search across display/name/note columns.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                    'description' => 'Maximum number of trashed records to return (default 25, max 100).',
                ],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai_prompt.view'];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 15;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];
        $entity = trim((string) ($arguments['entity'] ?? $arguments['table'] ?? ''));

        $limit = isset($arguments['limit']) && is_numeric($arguments['limit'])
            ? max(1, min(100, (int) $arguments['limit']))
            : 25;

        $recordIds = [];
        if (isset($arguments['record_ids']) && is_array($arguments['record_ids'])) {
            $recordIds = array_values(array_unique(array_filter(
                array_map('intval', $arguments['record_ids']),
                static fn (int $v): bool => $v > 0
            )));
        }

        $date = TrashMutationCatalog::normalizeDate(isset($arguments['date']) ? (string) $arguments['date'] : null);
        if (!empty($arguments['date']) && $date === null) {
            $errors[] = 'Invalid date format. Use YYYY-MM-DD or YYYY/MM/DD.';
        }

        $dateFrom = TrashMutationCatalog::normalizeDate(isset($arguments['date_from']) ? (string) $arguments['date_from'] : null);
        if (!empty($arguments['date_from']) && $dateFrom === null) {
            $errors[] = 'Invalid date_from format. Use YYYY-MM-DD or YYYY/MM/DD.';
        }

        $dateTo = TrashMutationCatalog::normalizeDate(isset($arguments['date_to']) ? (string) $arguments['date_to'] : null);
        if (!empty($arguments['date_to']) && $dateTo === null) {
            $errors[] = 'Invalid date_to format. Use YYYY-MM-DD or YYYY/MM/DD.';
        }

        return [
            'valid' => empty($errors),
            'arguments' => [
                'entity' => $entity,
                'date' => $date,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'record_ids' => $recordIds,
                'workforce_id' => isset($arguments['workforce_id']) && is_numeric($arguments['workforce_id']) && (int) $arguments['workforce_id'] > 0
                    ? (int) $arguments['workforce_id']
                    : null,
                'workforce_name' => trim((string) ($arguments['workforce_name'] ?? '')),
                'search' => trim((string) ($arguments['search'] ?? '')),
                'limit' => $limit,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $rawEntity = strtolower(trim((string) ($validatedArguments['entity'] ?? '')));

        if ($rawEntity === '' || $rawEntity === 'list_entities' || $rawEntity === 'all') {
            $summary = [];
            foreach (TrashMutationCatalog::entities() as $key => $meta) {
                if (!TrashMutationCatalog::userCanViewEntity($user, $meta)) {
                    continue;
                }
                /** @var class-string<Model> $modelClass */
                $modelClass = $meta['model_class'];
                $trashedCount = $modelClass::onlyTrashed()->count();
                $summary[] = [
                    'entity' => $key,
                    'label' => $meta['label'],
                    'model_name' => $meta['model_name'],
                    'trashed_count' => $trashedCount,
                    'supports_date_filter' => !empty($meta['date_column']),
                ];
            }

            return [
                'ok' => true,
                'mode' => 'list_entities',
                'entities' => $summary,
                'total_trashed_across_entities' => array_sum(array_column($summary, 'trashed_count')),
                'hint' => 'Call list_soft_deleted_records(entity: "<entity>") to view specific trashed rows, or propose_trash_mutation(operation: "restore", entity: "<entity>", ...) to stage a restore.',
            ];
        }

        $entityMeta = TrashMutationCatalog::resolveEntity($rawEntity);
        if ($entityMeta === null) {
            return [
                'ok' => false,
                'error' => "Unsupported entity '{$rawEntity}'. Call list_soft_deleted_records with entity=\"list_entities\" to view available trashable entities.",
            ];
        }

        if (!TrashMutationCatalog::userCanViewEntity($user, $entityMeta)) {
            return [
                'ok' => false,
                'permission_denied' => true,
                'error' => "You do not have permission to view soft-deleted {$entityMeta['label']} records.",
            ];
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $entityMeta['model_class'];
        /** @var Builder $query */
        $query = $modelClass::onlyTrashed();

        if (!empty($entityMeta['relations'])) {
            $query->with($entityMeta['relations']);
        }

        if (!empty($validatedArguments['record_ids'])) {
            $query->whereIn('id', $validatedArguments['record_ids']);
        }

        $dateCol = $entityMeta['date_column'] ?? null;
        if (is_string($dateCol) && $dateCol !== '') {
            if (!empty($validatedArguments['date'])) {
                $query->whereDate($dateCol, (string) $validatedArguments['date']);
            } else {
                if (!empty($validatedArguments['date_from'])) {
                    $query->whereDate($dateCol, '>=', (string) $validatedArguments['date_from']);
                }
                if (!empty($validatedArguments['date_to'])) {
                    $query->whereDate($dateCol, '<=', (string) $validatedArguments['date_to']);
                }
            }
        }

        if ($entityMeta['entity'] === 'fortnight_activities') {
            if (!empty($validatedArguments['workforce_id'])) {
                $query->where('workforce_id', (int) $validatedArguments['workforce_id']);
            } elseif (($validatedArguments['workforce_name'] ?? '') !== '') {
                $wfIds = Workforce::withTrashed()
                    ->where('full_name', 'like', '%' . $validatedArguments['workforce_name'] . '%')
                    ->pluck('id')
                    ->all();
                if (empty($wfIds)) {
                    return [
                        'ok' => true,
                        'entity' => $entityMeta['entity'],
                        'entity_label' => $entityMeta['label'],
                        'model_name' => $entityMeta['model_name'],
                        'total_trashed' => 0,
                        'returned_count' => 0,
                        'affected_dates' => [],
                        'records' => [],
                    ];
                }
                $query->whereIn('workforce_id', $wfIds);
            }
        }

        $search = (string) ($validatedArguments['search'] ?? '');
        if ($search !== '') {
            $table = (string) $entityMeta['table'];
            $searchCols = array_values(array_filter(
                (array) ($entityMeta['search_columns'] ?? []),
                static fn (string $col): bool => Schema::hasColumn($table, $col)
            ));
            if ($entityMeta['entity'] === 'fortnight_activities') {
                $wfIds = Workforce::withTrashed()->where('full_name', 'like', '%' . $search . '%')->pluck('id')->all();
                $query->where(function (Builder $sub) use ($searchCols, $search, $wfIds): void {
                    if (!empty($wfIds)) {
                        $sub->whereIn('workforce_id', $wfIds);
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

        $totalTrashed = (clone $query)->count();
        $limit = (int) ($validatedArguments['limit'] ?? 25);

        $rows = $query->orderByDesc('deleted_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $formatted = [];
        $datesSet = [];
        $totalAmount = 0.0;
        $hasAmount = false;

        foreach ($rows as $row) {
            $item = TrashMutationCatalog::formatRecordSummary($entityMeta, $row);
            $formatted[] = $item;
            if (!empty($item['date'])) {
                $datesSet[(string) $item['date']] = true;
            }
            if ($item['amount'] !== null && is_numeric($item['amount'])) {
                $totalAmount += (float) $item['amount'];
                $hasAmount = true;
            }
        }

        $affectedDates = array_keys($datesSet);
        sort($affectedDates);

        return [
            'ok' => true,
            'entity' => $entityMeta['entity'],
            'entity_label' => $entityMeta['label'],
            'model_name' => $entityMeta['model_name'],
            'total_trashed' => $totalTrashed,
            'returned_count' => count($formatted),
            'affected_dates' => $affectedDates,
            'total_amount' => $hasAmount ? round($totalAmount, 2) : null,
            'currency' => $entityMeta['currency'] ?? null,
            'records' => $formatted,
            'hint' => $totalTrashed > 0
                ? 'To restore any of these trashed records, call propose_trash_mutation with operation="restore" and matching entity + date or record_ids.'
                : 'No soft-deleted records match the given criteria.',
        ];
    }
}
