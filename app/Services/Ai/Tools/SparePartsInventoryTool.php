<?php

namespace App\Services\Ai\Tools;

use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\ErpSchemaInspector;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class SparePartsInventoryTool implements AiToolInterface
{
    private const VALID_MODES = [
        'summary',
        'low_stock',
        'out_of_stock',
        'catalog',
        'movements',
        'consumption_by_machine',
    ];

    private ErpSchemaInspector $schemaInspector;

    public function __construct(?ErpSchemaInspector $schemaInspector = null)
    {
        $this->schemaInspector = $schemaInspector ?? app(ErpSchemaInspector::class);
    }

    public function name(): string
    {
        return 'spare_parts_inventory';
    }

    public function description(): string
    {
        return 'Inspect MRO spare parts inventory (strictly separated from fish/merchandise stocks): overall summary & valuation, low-stock and out-of-stock alerts, catalog search, stock movement history (BE/BS/BR/BA), and consumption breakdowns by machine, section, and technician.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'mode' => [
                    'type' => 'string',
                    'enum' => self::VALID_MODES,
                    'description' => 'Inspection mode: summary (default), low_stock, out_of_stock, catalog, movements, or consumption_by_machine.',
                ],
                'category_id' => [
                    'type' => 'integer',
                    'description' => 'Optional spare_part_category_id filter.',
                ],
                'warehouse_id' => [
                    'type' => 'integer',
                    'description' => 'Optional spare parts warehouse_id filter.',
                ],
                'type' => [
                    'type' => 'string',
                    'enum' => SparePartMovement::TYPES,
                    'description' => 'Optional movement type filter when mode is "movements": stock_in, stock_out, return, or adjustment.',
                ],
                'search' => [
                    'type' => 'string',
                    'description' => 'Optional search string matching reference, OEM reference, name, brand, bin_location, machine_name, or recipient.',
                ],
                'date_start' => [
                    'type' => 'string',
                    'description' => 'Optional start date (YYYY-MM-DD) for movement-based modes.',
                ],
                'date_end' => [
                    'type' => 'string',
                    'description' => 'Optional end date (YYYY-MM-DD) for movement-based modes.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 50,
                    'description' => 'Max items to return (1..50, default 25).',
                ],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['spare_parts.view'];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $mode = strtolower(trim((string) ($arguments['mode'] ?? 'summary')));
        if (!in_array($mode, self::VALID_MODES, true)) {
            $errors[] = 'Invalid mode. Allowed: ' . implode(', ', self::VALID_MODES) . '.';
        }

        $categoryId = null;
        if (isset($arguments['category_id']) && $arguments['category_id'] !== null && $arguments['category_id'] !== '') {
            $categoryId = (int) $arguments['category_id'];
            if ($categoryId <= 0) {
                $errors[] = 'category_id must be a positive integer.';
            }
        }

        $warehouseId = null;
        if (isset($arguments['warehouse_id']) && $arguments['warehouse_id'] !== null && $arguments['warehouse_id'] !== '') {
            $warehouseId = (int) $arguments['warehouse_id'];
            if ($warehouseId <= 0) {
                $errors[] = 'warehouse_id must be a positive integer.';
            }
        }

        $type = null;
        if (isset($arguments['type']) && trim((string) $arguments['type']) !== '') {
            $type = strtolower(trim((string) $arguments['type']));
            if (!in_array($type, SparePartMovement::TYPES, true)) {
                $errors[] = 'Invalid movement type. Allowed: stock_in, stock_out, return, adjustment.';
            }
        }

        $search = isset($arguments['search']) ? trim((string) $arguments['search']) : '';
        $dateStart = $this->parseDate($arguments['date_start'] ?? null, 'date_start', $errors);
        $dateEnd = $this->parseDate($arguments['date_end'] ?? null, 'date_end', $errors);
        $limit = max(1, min(50, (int) ($arguments['limit'] ?? 25)));

        return [
            'valid' => empty($errors),
            'arguments' => [
                'mode' => $mode,
                'category_id' => $categoryId,
                'warehouse_id' => $warehouseId,
                'type' => $type,
                'search' => $search,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'limit' => $limit,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $user->loadMissing('role');

        $canViewWorkforce = $user->isSuperAdmin() || $user->hasPermission('workforce.view');
        $canViewSections = $canViewWorkforce || $user->hasPermission('workforce.sections');
        $canViewSuppliers = $this->schemaInspector->canUserViewTable($user, 'suppliers');
        $canViewWarehouses = $this->schemaInspector->canUserViewTable($user, 'warehouses');

        $perms = [
            'workforce' => $canViewWorkforce,
            'sections' => $canViewSections,
            'suppliers' => $canViewSuppliers,
            'warehouses' => $canViewWarehouses,
        ];

        $mode = $validatedArguments['mode'] ?? 'summary';

        return match ($mode) {
            'low_stock' => $this->executePartsList($validatedArguments, 'low_stock', $perms),
            'out_of_stock' => $this->executePartsList($validatedArguments, 'out_of_stock', $perms),
            'catalog' => $this->executePartsList($validatedArguments, 'catalog', $perms),
            'movements' => $this->executeMovements($validatedArguments, $perms),
            'consumption_by_machine' => $this->executeConsumptionByMachine($validatedArguments, $perms),
            default => $this->executeSummary($validatedArguments, $perms),
        };
    }

    private function executeSummary(array $args, array $perms): array
    {
        $now = Carbon::now();
        $start = $args['date_start'] ?? $now->copy()->startOfMonth()->toDateString();
        $end = $args['date_end'] ?? $now->copy()->endOfMonth()->toDateString();
        $limit = (int) ($args['limit'] ?? 25);

        $baseParts = $this->filteredPartsQuery($args);

        $totalSkus = (clone $baseParts)->count();
        $activeSkus = (clone $baseParts)->where('is_active', true)->count();
        $totalUnits = round((float) (clone $baseParts)->sum('current_stock'), 2);
        $totalStockValue = round((float) ((clone $baseParts)
            ->selectRaw('COALESCE(SUM(current_stock * unit_price), 0) as total_val')
            ->value('total_val') ?? 0), 2);

        $lowStockCount = (clone $baseParts)
            ->where('current_stock', '>', 0)
            ->where('min_stock', '>', 0)
            ->whereColumn('current_stock', '<=', 'min_stock')
            ->count();

        $outOfStockCount = (clone $baseParts)
            ->where('current_stock', '<=', 0)
            ->count();

        $criticalCount = (clone $baseParts)
            ->where('condition', 'critical')
            ->count();

        $movIn = $this->filteredMovementsQuery($args, $start, $end)
            ->where('type', 'stock_in')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(quantity), 0) as qty, COALESCE(SUM(total_cost), 0) as val')
            ->first();

        $movOut = $this->filteredMovementsQuery($args, $start, $end)
            ->where('type', 'stock_out')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(quantity), 0) as qty, COALESCE(SUM(total_cost), 0) as val')
            ->first();

        $byCategoryRows = SparePartCategory::query()
            ->leftJoin('spare_parts as sp', function ($join) use ($args) {
                $join->on('sp.spare_part_category_id', '=', 'spare_part_categories.id')
                    ->whereNull('sp.deleted_at');
                if (!empty($args['warehouse_id'])) {
                    $join->where('sp.warehouse_id', '=', (int) $args['warehouse_id']);
                }
            })
            ->groupBy('spare_part_categories.id', 'spare_part_categories.name', 'spare_part_categories.name_fr', 'spare_part_categories.code')
            ->selectRaw('spare_part_categories.id, spare_part_categories.name_fr, spare_part_categories.name, spare_part_categories.code, COUNT(sp.id) as skus_count, COALESCE(SUM(sp.current_stock), 0) as total_units, COALESCE(SUM(sp.current_stock * sp.unit_price), 0) as stock_value')
            ->orderByDesc('stock_value')
            ->limit(25)
            ->get();

        $byCategory = $byCategoryRows->map(fn ($r) => [
            'category_id' => (int) $r->id,
            'name' => (string) ($r->name_fr ?: $r->name ?: "Category #{$r->id}"),
            'code' => $r->code,
            'skus_count' => (int) $r->skus_count,
            'total_units' => round((float) $r->total_units, 2),
            'stock_value' => round((float) $r->stock_value, 2),
        ])->all();

        $alertWith = ['category:id,name,name_fr,name_en'];
        $tablesReferenced = ['spare_parts', 'spare_part_categories', 'spare_part_movements'];
        if (!empty($perms['warehouses'])) {
            $alertWith[] = 'warehouse:id,name';
            $tablesReferenced[] = 'warehouses';
        }
        if (!empty($perms['suppliers'])) {
            $alertWith[] = 'supplier:id,name';
            $tablesReferenced[] = 'suppliers';
        }

        $alertParts = (clone $baseParts)
            ->with($alertWith)
            ->where(function (Builder $q) {
                $q->where('current_stock', '<=', 0)
                    ->orWhere(function (Builder $q2) {
                        $q2->where('min_stock', '>', 0)
                            ->whereColumn('current_stock', '<=', 'min_stock');
                    });
            })
            ->orderBy('current_stock')
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (SparePart $p) => $this->formatPart($p, $perms))
            ->all();

        return [
            'ok' => true,
            'tool_kind' => 'spare_parts_inventory',
            'mode' => 'summary',
            'date_start' => $start,
            'date_end' => $end,
            'kpis' => [
                'total_skus' => (int) $totalSkus,
                'active_skus' => (int) $activeSkus,
                'total_units' => $totalUnits,
                'total_stock_value' => $totalStockValue,
                'low_stock_count' => (int) $lowStockCount,
                'out_of_stock_count' => (int) $outOfStockCount,
                'critical_count' => (int) $criticalCount,
                'period_stock_in_count' => (int) ($movIn->cnt ?? 0),
                'period_stock_in_qty' => round((float) ($movIn->qty ?? 0), 2),
                'period_stock_in_value' => round((float) ($movIn->val ?? 0), 2),
                'period_stock_out_count' => (int) ($movOut->cnt ?? 0),
                'period_stock_out_qty' => round((float) ($movOut->qty ?? 0), 2),
                'period_stock_out_value' => round((float) ($movOut->val ?? 0), 2),
            ],
            'by_category' => $byCategory,
            'alert_parts' => $alertParts,
            'row_count' => count($alertParts),
            'truncated' => ($lowStockCount + $outOfStockCount) > $limit,
            'tables_referenced' => $tablesReferenced,
        ];
    }

    private function executePartsList(array $args, string $mode, array $perms): array
    {
        $limit = (int) ($args['limit'] ?? 25);
        $with = ['category:id,name,name_fr,name_en'];
        $tablesReferenced = ['spare_parts', 'spare_part_categories'];
        if (!empty($perms['warehouses'])) {
            $with[] = 'warehouse:id,name';
            $tablesReferenced[] = 'warehouses';
        }
        if (!empty($perms['suppliers'])) {
            $with[] = 'supplier:id,name';
            $tablesReferenced[] = 'suppliers';
        }

        $query = $this->filteredPartsQuery($args)->with($with);

        if ($mode === 'low_stock') {
            $query->where('current_stock', '>', 0)
                ->where('min_stock', '>', 0)
                ->whereColumn('current_stock', '<=', 'min_stock')
                ->orderBy('current_stock');
        } elseif ($mode === 'out_of_stock') {
            $query->where('current_stock', '<=', 0)
                ->orderBy('name');
        } else {
            $query->orderByDesc('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $truncated = $rows->count() > $limit;
        $parts = $rows->take($limit)->map(fn (SparePart $p) => $this->formatPart($p, $perms))->values()->all();

        $totalValue = round(array_sum(array_column($parts, 'stock_value')), 2);

        return [
            'ok' => true,
            'tool_kind' => 'spare_parts_inventory',
            'mode' => $mode,
            'parts' => $parts,
            'returned_stock_value' => $totalValue,
            'row_count' => count($parts),
            'truncated' => $truncated,
            'tables_referenced' => $tablesReferenced,
        ];
    }

    private function executeMovements(array $args, array $perms): array
    {
        $limit = (int) ($args['limit'] ?? 25);
        $with = [
            'sparePart:id,reference,name,unit,bin_location,spare_part_category_id',
            'sparePart.category:id,name,name_fr,name_en',
        ];
        $tablesReferenced = ['spare_part_movements', 'spare_parts', 'spare_part_categories'];

        if (!empty($perms['sections'])) {
            $with[] = 'section:id,name';
            $tablesReferenced[] = 'sections';
        }
        if (!empty($perms['workforce'])) {
            $with[] = 'workforce:id,full_name,matricule';
            $tablesReferenced[] = 'workforces';
        }
        if (!empty($perms['suppliers'])) {
            $with[] = 'supplier:id,name';
            $tablesReferenced[] = 'suppliers';
        }

        $query = $this->filteredMovementsQuery($args, $args['date_start'] ?? null, $args['date_end'] ?? null)
            ->with($with);

        if (!empty($args['type'])) {
            $query->where('type', $args['type']);
        }

        $rows = $query->orderByDesc('date')->orderByDesc('id')->limit($limit + 1)->get();
        $truncated = $rows->count() > $limit;

        $movements = $rows->take($limit)->map(function (SparePartMovement $m) use ($perms): array {
            $item = [
                'id' => (int) $m->id,
                'reference' => $m->reference,
                'type' => $m->type,
                'date' => $m->date ? $m->date->toDateString() : null,
                'spare_part_id' => (int) $m->spare_part_id,
                'part_reference' => $m->sparePart?->reference,
                'part_name' => $m->sparePart?->name,
                'unit' => $m->sparePart?->unit ?? 'pcs',
                'category_name' => $m->sparePart?->category?->name_fr ?? $m->sparePart?->category?->name,
                'quantity' => round((float) $m->quantity, 2),
                'quantity_delta' => round((float) $m->quantity_delta, 2),
                'stock_before' => round((float) $m->stock_before, 2),
                'stock_after' => round((float) $m->stock_after, 2),
                'unit_cost' => round((float) $m->unit_cost, 2),
                'total_cost' => round((float) $m->total_cost, 2),
                'machine_name' => $m->machine_name,
                'recipient_name' => $m->recipient_name,
                'work_order_ref' => $m->work_order_ref,
                'reason' => $m->reason,
            ];

            if (!empty($perms['sections'])) {
                $item['section_name'] = $m->section?->name;
            }
            if (!empty($perms['workforce'])) {
                $item['workforce_name'] = $m->workforce?->full_name;
            }
            if (!empty($perms['suppliers'])) {
                $item['supplier_name'] = $m->supplier?->name;
            }

            return $item;
        })->values()->all();

        return [
            'ok' => true,
            'tool_kind' => 'spare_parts_inventory',
            'mode' => 'movements',
            'movements' => $movements,
            'row_count' => count($movements),
            'truncated' => $truncated,
            'tables_referenced' => $tablesReferenced,
        ];
    }

    private function executeConsumptionByMachine(array $args, array $perms): array
    {
        $limit = (int) ($args['limit'] ?? 25);
        $now = Carbon::now();
        $start = $args['date_start'] ?? $now->copy()->startOfMonth()->toDateString();
        $end = $args['date_end'] ?? $now->copy()->endOfMonth()->toDateString();

        $tablesReferenced = ['spare_part_movements', 'spare_parts'];

        $baseQuery = DB::table('spare_part_movements as spm')
            ->join('spare_parts as sp', 'sp.id', '=', 'spm.spare_part_id')
            ->whereNull('spm.deleted_at')
            ->whereNull('sp.deleted_at')
            ->where('spm.type', 'stock_out')
            ->whereDate('spm.date', '>=', $start)
            ->whereDate('spm.date', '<=', $end);

        if (!empty($perms['sections'])) {
            $baseQuery->leftJoin('sections as sec', function ($join): void {
                $join->on('sec.id', '=', 'spm.section_id')
                    ->whereNull('sec.deleted_at');
            });
            $tablesReferenced[] = 'sections';
        }
        if (!empty($perms['workforce'])) {
            $baseQuery->leftJoin('workforces as wf', function ($join): void {
                $join->on('wf.id', '=', 'spm.workforce_id')
                    ->whereNull('wf.deleted_at');
            });
            $tablesReferenced[] = 'workforces';
        }

        if (!empty($args['category_id'])) {
            $baseQuery->where('sp.spare_part_category_id', (int) $args['category_id']);
        }
        if (!empty($args['warehouse_id'])) {
            $baseQuery->where('sp.warehouse_id', (int) $args['warehouse_id']);
        }
        if (!empty($args['search'])) {
            $like = '%' . $args['search'] . '%';
            $baseQuery->where(function ($q) use ($like, $perms) {
                $q->where('spm.machine_name', 'like', $like)
                    ->orWhere('spm.recipient_name', 'like', $like)
                    ->orWhere('spm.work_order_ref', 'like', $like)
                    ->orWhere('sp.name', 'like', $like)
                    ->orWhere('sp.reference', 'like', $like);
                if (!empty($perms['sections'])) {
                    $q->orWhere('sec.name', 'like', $like);
                }
            });
        }

        $machineRows = (clone $baseQuery)
            ->groupBy('spm.machine_name')
            ->selectRaw('spm.machine_name, COUNT(spm.id) as movements_count, COUNT(DISTINCT spm.spare_part_id) as distinct_parts_count, COALESCE(SUM(spm.quantity), 0) as total_qty, COALESCE(SUM(spm.total_cost), 0) as total_cost')
            ->orderByDesc('total_cost')
            ->get();

        $machineAgg = [];
        foreach ($machineRows as $r) {
            $name = trim((string) ($r->machine_name ?? ''));
            $key = $name !== '' ? $name : 'Unspecified';
            if (!isset($machineAgg[$key])) {
                $machineAgg[$key] = [
                    'machine_name' => $key,
                    'movements_count' => 0,
                    'distinct_parts_count' => 0,
                    'total_qty' => 0.0,
                    'total_cost' => 0.0,
                ];
            }
            $machineAgg[$key]['movements_count'] += (int) $r->movements_count;
            $machineAgg[$key]['distinct_parts_count'] += (int) $r->distinct_parts_count;
            $machineAgg[$key]['total_qty'] = round($machineAgg[$key]['total_qty'] + (float) $r->total_qty, 2);
            $machineAgg[$key]['total_cost'] = round($machineAgg[$key]['total_cost'] + (float) $r->total_cost, 2);
        }
        $byMachine = array_values($machineAgg);
        usort($byMachine, static fn (array $a, array $b) => $b['total_cost'] <=> $a['total_cost']);
        $totalMachinesCount = count($byMachine);
        $byMachine = array_slice($byMachine, 0, $limit);

        $bySection = [];
        if (!empty($perms['sections'])) {
            $bySection = (clone $baseQuery)
                ->groupBy('spm.section_id', 'sec.name')
                ->selectRaw('spm.section_id, sec.name as section_name, COUNT(spm.id) as movements_count, COALESCE(SUM(spm.quantity), 0) as total_qty, COALESCE(SUM(spm.total_cost), 0) as total_cost')
                ->orderByDesc('total_cost')
                ->limit($limit)
                ->get()
                ->map(fn ($r) => [
                    'section_id' => $r->section_id ? (int) $r->section_id : null,
                    'section_name' => trim((string) ($r->section_name ?? '')) ?: 'Unspecified',
                    'movements_count' => (int) $r->movements_count,
                    'total_qty' => round((float) $r->total_qty, 2),
                    'total_cost' => round((float) $r->total_cost, 2),
                ])
                ->all();
        }

        $byTechnician = [];
        if (!empty($perms['workforce'])) {
            $byTechnician = (clone $baseQuery)
                ->groupBy('spm.workforce_id', 'wf.full_name', 'spm.recipient_name')
                ->selectRaw('spm.workforce_id, wf.full_name, spm.recipient_name, COUNT(spm.id) as movements_count, COALESCE(SUM(spm.quantity), 0) as total_qty, COALESCE(SUM(spm.total_cost), 0) as total_cost')
                ->orderByDesc('total_cost')
                ->limit($limit)
                ->get()
                ->map(function ($r): array {
                    $tech = trim((string) ($r->full_name ?? ''));
                    if ($tech === '') {
                        $tech = trim((string) ($r->recipient_name ?? ''));
                    }
                    return [
                        'workforce_id' => $r->workforce_id ? (int) $r->workforce_id : null,
                        'technician_name' => $tech !== '' ? $tech : 'Unspecified',
                        'movements_count' => (int) $r->movements_count,
                        'total_qty' => round((float) $r->total_qty, 2),
                        'total_cost' => round((float) $r->total_cost, 2),
                    ];
                })
                ->all();
        }

        $totals = (clone $baseQuery)
            ->selectRaw('COUNT(spm.id) as movements_count, COALESCE(SUM(spm.quantity), 0) as total_qty, COALESCE(SUM(spm.total_cost), 0) as total_cost')
            ->first();

        return [
            'ok' => true,
            'tool_kind' => 'spare_parts_inventory',
            'mode' => 'consumption_by_machine',
            'date_start' => $start,
            'date_end' => $end,
            'totals' => [
                'movements_count' => (int) ($totals->movements_count ?? 0),
                'total_qty' => round((float) ($totals->total_qty ?? 0), 2),
                'total_cost' => round((float) ($totals->total_cost ?? 0), 2),
            ],
            'by_machine' => $byMachine,
            'by_section' => $bySection,
            'by_technician' => $byTechnician,
            'row_count' => count($byMachine),
            'truncated' => $totalMachinesCount > $limit,
            'tables_referenced' => $tablesReferenced,
        ];
    }

    private function filteredPartsQuery(array $args): Builder
    {
        $query = SparePart::query();

        if (!empty($args['category_id'])) {
            $query->where('spare_part_category_id', (int) $args['category_id']);
        }
        if (!empty($args['warehouse_id'])) {
            $query->where('warehouse_id', (int) $args['warehouse_id']);
        }
        if (!empty($args['search'])) {
            $like = '%' . $args['search'] . '%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('reference', 'like', $like)
                    ->orWhere('oem_reference', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('brand', 'like', $like)
                    ->orWhere('bin_location', 'like', $like)
                    ->orWhere('machine_compatibility', 'like', $like);
            });
        }

        return $query;
    }

    private function filteredMovementsQuery(array $args, ?string $dateStart, ?string $dateEnd): Builder
    {
        $query = SparePartMovement::query()->whereHas('sparePart', function (Builder $pq) use ($args) {
            if (!empty($args['category_id'])) {
                $pq->where('spare_part_category_id', (int) $args['category_id']);
            }
            if (!empty($args['warehouse_id'])) {
                $pq->where('warehouse_id', (int) $args['warehouse_id']);
            }
        });

        if ($dateStart !== null && $dateEnd !== null) {
            $query->whereBetween('date', [$dateStart, $dateEnd]);
        } elseif ($dateStart !== null) {
            $query->whereDate('date', '>=', $dateStart);
        } elseif ($dateEnd !== null) {
            $query->whereDate('date', '<=', $dateEnd);
        }

        if (!empty($args['search'])) {
            $like = '%' . $args['search'] . '%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('reference', 'like', $like)
                    ->orWhere('machine_name', 'like', $like)
                    ->orWhere('recipient_name', 'like', $like)
                    ->orWhere('work_order_ref', 'like', $like)
                    ->orWhere('reason', 'like', $like)
                    ->orWhereHas('sparePart', function (Builder $pq) use ($like) {
                        $pq->where('reference', 'like', $like)
                            ->orWhere('name', 'like', $like)
                            ->orWhere('oem_reference', 'like', $like);
                    });
            });
        }

        return $query;
    }

    private function formatPart(SparePart $part, array $perms): array
    {
        $current = round((float) ($part->current_stock ?? 0), 2);
        $unitPrice = round((float) ($part->unit_price ?? 0), 2);

        $data = [
            'id' => (int) $part->id,
            'reference' => $part->reference,
            'oem_reference' => $part->oem_reference,
            'name' => $part->name,
            'category_id' => $part->spare_part_category_id,
            'category_name' => $part->category?->name_fr ?? $part->category?->name,
            'warehouse_id' => $part->warehouse_id,
            'bin_location' => $part->bin_location,
            'brand' => $part->brand,
            'machine_compatibility' => $part->machine_compatibility,
            'unit' => $part->unit ?: 'pcs',
            'current_stock' => $current,
            'min_stock' => round((float) ($part->min_stock ?? 0), 2),
            'max_stock' => $part->max_stock !== null ? round((float) $part->max_stock, 2) : null,
            'unit_price' => $unitPrice,
            'stock_value' => round($current * $unitPrice, 2),
            'stock_status' => $part->stock_status,
            'condition' => $part->condition ?: 'new',
            'is_active' => (bool) $part->is_active,
        ];

        if (!empty($perms['warehouses'])) {
            $data['warehouse_name'] = $part->warehouse?->name;
        }
        if (!empty($perms['suppliers'])) {
            $data['supplier_name'] = $part->supplier?->name;
        }

        return $data;
    }

    private function parseDate(mixed $raw, string $field, array &$errors): ?string
    {
        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }
        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (Throwable) {
            $errors[] = "{$field} must be a valid date (YYYY-MM-DD).";
            return null;
        }
    }
}
