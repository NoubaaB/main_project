<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\DetailCharge;
use App\Models\DetailProduction;
use App\Models\DetailInventory;
use App\Models\DetailWarehouseTransfer;
use App\Models\Charge;
use App\Models\Production;
use App\Models\FishType;
use App\Models\PackageType;
use App\Models\FishTypeWap;
use App\Rules\WarehouseStockScopeRule;
use App\Services\SecondaryPackagingService;
use App\Services\WarehouseCacheService;
use App\Services\WarehouseHubService;
use App\Services\WarehouseValuationService;
use App\Support\DetailStockRegimeValidator;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class WarehouseController extends Controller
{
    use BroadcastsModelChanges;

    public function __construct(
        protected ?WarehouseValuationService $valuationService = null,
        protected ?WarehouseHubService $hubService = null
    ) {
        $this->valuationService ??= app(WarehouseValuationService::class);
        $this->hubService ??= app(WarehouseHubService::class);
    }

    protected function valuation(): WarehouseValuationService
    {
        return $this->valuationService ??= app(WarehouseValuationService::class);
    }

    protected function hub(): WarehouseHubService
    {
        return $this->hubService ??= app(WarehouseHubService::class);
    }

    /**
     * Expand short morph types (e.g. 'FishType') into exact DB variants ('FishType', 'App\\Models\\FishType').
     *
     * @param  array<int, string> $types
     * @return array<int, string>
     */
    protected function expandMorphVariants(array $types): array
    {
        $variants = [];
        foreach ($types as $t) {
            foreach ($this->morphTypeVariants($t) as $v) {
                $variants[$v] = true;
            }
        }
        return array_keys($variants);
    }

    /**
     * Apply sargable IN filter for stockable_type variants on a Query\Builder or Eloquent\Builder.
     */
    protected function applyArticleTypesFilter($query, array $articleTypes, string $column = 'stockable_type'): void
    {
        if (empty($articleTypes)) {
            return;
        }
        $variants = $this->expandMorphVariants($articleTypes);
        if (!empty($variants)) {
            $query->whereIn($column, $variants);
        }
    }

    /**
     * Resolve effective warehouse IDs from parsed filter params and warehouse metadata map.
     * Returns null when no warehouse/regime/partner filter restricts the set; returns [-1] when filter matches zero chambers.
     *
     * @return array<int, int>|null
     */
    protected function resolveEffectiveWarehouseIds(array $filters, array $warehousesMeta): ?array
    {
        $allowedIds = array_keys($warehousesMeta);
        $hasOwnershipFilter = ($filters['stock_regime'] !== 'all')
            || !empty($filters['client_id'])
            || !empty($filters['supplier_id']);

        if (!$hasOwnershipFilter) {
            if (!empty($filters['warehouse_ids'])) {
                $intersected = array_values(array_intersect($filters['warehouse_ids'], $allowedIds));
                return !empty($intersected) ? $intersected : [-1];
            }
            return !empty($allowedIds) ? $allowedIds : [-1];
        }

        $filtered = $this->valuation()->filterWarehouseMeta($warehousesMeta, $filters);
        $ids = array_keys($filtered);
        return !empty($ids) ? $ids : [-1];
    }

    /**
     * Shared 2D floorplan / thermal metadata map for chambers.
     */
    protected function getChamberFloorplanMetadata(int $whId): array
    {
        static $defaults = [
            1 => ['temp' => -22, 'type' => 'deep_freeze', 'max_weight' => 2500000, 'x' => 30, 'y' => 30, 'width' => 170, 'height' => 110, 'num' => 'CH 1'],
            2 => ['temp' => -24, 'type' => 'deep_freeze', 'max_weight' => 1500000, 'x' => 220, 'y' => 30, 'width' => 170, 'height' => 110, 'num' => 'CH 2'],
            3 => ['temp' => -20, 'type' => 'deep_freeze', 'max_weight' => 1200000, 'x' => 410, 'y' => 30, 'width' => 170, 'height' => 110, 'num' => 'CH 3'],
            4 => ['temp' => -28, 'type' => 'blast_freeze', 'max_weight' => 800000, 'x' => 600, 'y' => 30, 'width' => 170, 'height' => 110, 'num' => 'CH 4 (Tunnel)'],
            5 => ['temp' => -22, 'type' => 'deep_freeze', 'max_weight' => 1000000, 'x' => 30, 'y' => 160, 'width' => 170, 'height' => 110, 'num' => 'CH 5'],
            6 => ['temp' => -22, 'type' => 'deep_freeze', 'max_weight' => 1000000, 'x' => 220, 'y' => 160, 'width' => 170, 'height' => 110, 'num' => 'CH 6'],
            7 => ['temp' => -22, 'type' => 'deep_freeze', 'max_weight' => 1200000, 'x' => 410, 'y' => 160, 'width' => 170, 'height' => 110, 'num' => 'CH 7'],
            8 => ['temp' => -20, 'type' => 'deep_freeze', 'max_weight' => 1000000, 'x' => 600, 'y' => 160, 'width' => 170, 'height' => 110, 'num' => 'CH 8'],
            993 => ['temp' => 18, 'type' => 'packaging', 'max_weight' => 5000000, 'x' => 30, 'y' => 290, 'width' => 360, 'height' => 90, 'num' => 'EMB 993'],
        ];

        return $defaults[$whId] ?? [
            'temp' => -22,
            'type' => 'deep_freeze',
            'max_weight' => 1000000,
            'x' => 30 + (($whId % 4) * 190),
            'y' => 30 + (floor($whId / 4) * 130),
            'width' => 170,
            'height' => 110,
            'num' => "CH {$whId}",
        ];
    }

    /**
     * Format a single balance lot row consistently for hierarchicalStock & chamberLots.
     */
    protected function formatEvaluatedLotRow(
        object $row,
        array $whMeta,
        array $eval,
        array $artInfo,
        ?array $pkgInfo,
        float $boxes,
        string $trackingNum
    ): array {
        $ageDays = $eval['storage_age_days'];
        $ageCategory = $ageDays < 30 ? 'fresh' : ($ageDays < 90 ? 'medium' : ($ageDays < 180 ? 'mature' : 'aged'));
        $remWeight = (float) $row->remaining_weight;
        $initWeight = (float) $row->total_weight;
        $pkgId = $row->package_type_id ? (int) $row->package_type_id : 1;
        $pkgName = $pkgInfo ? ($pkgInfo['name'] ?? "Caisse {$pkgId}") : "Caisse {$pkgId}";
        $pkgSize = $pkgInfo ? (float) ($pkgInfo['size'] ?? 20.0) : 20.0;

        $lotStatus = 'in_stock';
        if ($remWeight <= 0) {
            $lotStatus = 'depleted';
        } elseif ($remWeight < $initWeight) {
            $lotStatus = 'partially_out';
        }

        return [
            'id' => (int) $row->id,
            'warehouse_id' => (int) $row->warehouse_id,
            'stockable_id' => (int) $row->stockable_id,
            'stockable_type' => $artInfo['clean_type'],
            'article_name' => $artInfo['name'],
            'date' => $row->date ? substr((string) $row->date, 0, 10) : null,
            'storage_age_days' => $ageDays,
            'sejour_days' => $eval['sejour_days'],
            'age_category' => $ageCategory,
            'reception_tracking_number' => $trackingNum,
            'lot_number' => $trackingNum,
            'supplier_name' => $row->supplier_name ?: 'DIVERS',
            'origin_name' => $row->origin_name ?: 'DAKHLA',
            'fishery_name' => $row->fishery_name ?: '-',
            'package_type_id' => $row->package_type_id ? (int) $row->package_type_id : null,
            'package_type_name' => $pkgName,
            'package_size' => $pkgSize,
            'package_count' => $boxes,
            'initial_weight' => $initWeight,
            'remaining_weight' => $remWeight,
            'exited_weight' => max(0.0, round($initWeight - $remWeight, 2)),
            'unit_price' => $eval['unit_price'],
            'historical_unit_price' => $eval['historical_unit_price'],
            'historical_valuation' => $eval['historical_valuation'],
            'valuation_delta' => $eval['valuation_delta'],
            'configured_wap' => $eval['configured_wap'],
            'wap_source' => $eval['wap_source'],
            'wap_scope' => $eval['wap_scope'],
            'wap_date_start' => $eval['wap_date_start'],
            'wap_date_end' => $eval['wap_date_end'],
            'is_wap_configured' => $eval['is_wap_configured'],
            'total_price' => $eval['total_price'],
            'stock_type' => $eval['stock_type'],
            'stock_regime' => $eval['stock_regime'],
            'client_id' => $whMeta['client_id'],
            'supplier_id' => $whMeta['supplier_id'],
            'supplier_owner_id' => $whMeta['supplier_id'],
            'client_name' => $whMeta['client_name'],
            'partner_name' => $whMeta['partner_name'],
            'has_sejour' => $eval['has_sejour'],
            'sejour_status' => $eval['sejour_status'],
            'sejour_daily_rate' => $eval['sejour_daily_rate'],
            'sejour_service_fee' => $eval['sejour_service_fee'],
            'sejour_weight_unit' => $eval['sejour_weight_unit'],
            'sejour_amount' => $eval['sejour_amount'],
            'sejour_manipulation_fee' => $eval['sejour_manipulation_fee'],
            'status' => $lotStatus,
        ];
    }

    public static function groupConcat(string $column, string $separator = ', '): string
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($isSqlite) {
            return "GROUP_CONCAT(DISTINCT {$column})";
        }
        return "GROUP_CONCAT(DISTINCT {$column} SEPARATOR '{$separator}')";
    }

    public static function dateDiffDays(string $dateCol): string
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($isSqlite) {
            return "ROUND(julianday('now') - julianday({$dateCol}))";
        }
        return "DATEDIFF(NOW(), {$dateCol})";
    }

    public function index(Request $request)
    {
        $rawStockType = strtolower(trim((string) $request->input('stock_type', '')));
        $stockType = match (true) {
            $rawStockType === '' || $rawStockType === 'all' => 'all',
            $rawStockType === 'merchandise' => 'merchandise',
            default => Warehouse::normalizeStockType($rawStockType),
        };
        $clientId = $request->filled('client_id') ? (int) $request->client_id : null;
        $supplierId = $request->filled('supplier_id') ? (int) $request->supplier_id : null;

        $payload = WarehouseCacheService::remember('index', [
            'stock_type' => $stockType,
            'client_id' => $clientId,
            'supplier_id' => $supplierId,
        ], function () use ($stockType, $clientId, $supplierId) {
            $query = Warehouse::with(['category', 'client:id,name', 'supplier:id,name', 'sejourRates']);
            if ($stockType === 'merchandise') {
                $query->merchandise();
            } elseif ($stockType !== 'all') {
                $query->where('stock_type', $stockType);
            }
            if ($clientId !== null) {
                $query->where('client_id', $clientId);
            }
            if ($supplierId !== null) {
                $query->where('supplier_id', $supplierId);
            }
            return ['warehouses' => $query->get()->toArray()];
        });

        return response()->json($payload);
    }

    protected function validateWarehouseRequest(Request $request, ?Warehouse $warehouse = null): array
    {
        if ($request->has('stock_type') && $request->input('stock_type') !== null && $request->input('stock_type') !== '') {
            $rawStockType = (string) $request->input('stock_type');
            if (Warehouse::isKnownStockTypeInput($rawStockType)) {
                $request->merge(['stock_type' => Warehouse::normalizeStockType($rawStockType)]);
            }
        }

        $targetStockType = $request->input('stock_type') ?? $warehouse?->stock_type;
        $isTargetSpare = $targetStockType === Warehouse::STOCK_TYPE_SPARE_PARTS;

        return $request->validate([
            'name' => $warehouse
                ? 'required|string|max:255|unique:warehouses,name,' . $warehouse->id
                : 'required|string|max:255|unique:warehouses,name',
            'description' => 'nullable|string',
            'warehouse_category_id' => 'nullable|exists:warehouse_categories,id',
            'warehouse_type' => $isTargetSpare
                ? 'nullable|string|max:60'
                : 'nullable|string|in:FishType,GuanoType,PackageType',
            'stock_type' => 'nullable|string|in:company,third_party,spare_parts',
            'client_id' => 'nullable|integer|exists:clients,id',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'has_sejour' => 'boolean',
            'operation_service_fee' => 'nullable|numeric|min:0',
            'is_allow_price' => 'nullable|boolean',
            'allow_production_effect' => 'nullable|boolean',
            'is_carton_source' => 'nullable|boolean',
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateWarehouseRequest($request);

        if (!isset($data['stock_type'])) {
            $data['stock_type'] = (!empty($data['client_id']) || !empty($data['supplier_id']))
                ? Warehouse::STOCK_TYPE_THIRD_PARTY
                : Warehouse::STOCK_TYPE_COMPANY;
        }
        $data = Warehouse::normalizePayloadForStockType($data, $data['stock_type']);

        $warehouse = Warehouse::create($data);
        $warehouse->load(['category', 'client:id,name', 'supplier:id,name', 'sejourRates']);
        $this->broadcastChange('Warehouse', 'created', $warehouse->id, $warehouse->toArray());
        return response()->json([
            'warehouse' => $warehouse,
            'summary_snackbar' => [
                'model' => 'Warehouse',
                'action' => 'created',
                'title' => $warehouse->name,
                'stock_type' => $warehouse->stock_type,
                'partner_name' => $warehouse->client?->name ?? $warehouse->supplier?->name,
            ],
        ], 201);
    }

    public function update(Request $request, Warehouse $warehouse)
    {
        $data = $this->validateWarehouseRequest($request, $warehouse);

        $targetStockType = $data['stock_type'] ?? $warehouse->stock_type;
        if (!isset($data['stock_type']) && (!empty($data['client_id']) || !empty($data['supplier_id'])) && $warehouse->isCompanyStock()) {
            $targetStockType = Warehouse::STOCK_TYPE_THIRD_PARTY;
        }

        $warehouse->validateStockTypeTransition($targetStockType);
        $data = Warehouse::normalizePayloadForStockType($data, $targetStockType, $warehouse);

        $oldData = $warehouse->toArray();
        $warehouse->update($data);
        $warehouse->load(['category', 'client:id,name', 'supplier:id,name', 'sejourRates']);
        $this->broadcastChange('Warehouse', 'updated', $warehouse->id, $warehouse->toArray(), $oldData);
        return response()->json([
            'warehouse' => $warehouse,
            'summary_snackbar' => [
                'model' => 'Warehouse',
                'action' => 'updated',
                'title' => $warehouse->name,
                'stock_type' => $warehouse->stock_type,
                'partner_name' => $warehouse->client?->name ?? $warehouse->supplier?->name,
            ],
        ]);
    }

    public function destroy(Warehouse $warehouse)
    {
        $id = $warehouse->id;
        $name = $warehouse->name;
        $warehouse->delete();
        $this->broadcastChange('Warehouse', 'deleted', $id);
        return response()->json([
            'message' => 'Deleted',
            'summary_snackbar' => [
                'model' => 'Warehouse',
                'action' => 'deleted',
                'title' => $name,
            ],
        ]);
    }

    /**
     * Dashboard data: returns warehouse balances grouped for multi-level drill-down.
     * Supports warehouse_ids[], active_only (default true), include_operations (default true), and optional page/per_page.
     */
    public function dashboardData(Request $request)
    {
        $warehouseIds = $request->input('warehouse_ids', []);
        if (is_string($warehouseIds)) {
            $warehouseIds = array_filter(explode(',', $warehouseIds));
        }
        $warehouseIds = array_values(array_filter(array_map('intval', (array) $warehouseIds)));

        if (empty($warehouseIds)) {
            return response()->json(['balances' => [], 'warehouses' => [], 'meta' => ['total' => 0, 'active_only' => true, 'page' => 1, 'per_page' => 0, 'last_page' => 1]]);
        }

        $activeOnly = $request->has('active_only') ? $request->boolean('active_only') : true;
        $includeOperations = $request->has('include_operations') ? $request->boolean('include_operations') : true;
        $page = $request->filled('page') ? max(1, (int) $request->input('page')) : null;
        $perPage = $request->filled('per_page') ? min(500, max(5, (int) $request->input('per_page'))) : ($page !== null ? 50 : null);

        $payload = WarehouseCacheService::remember('dashboard_data', [
            'warehouse_ids' => $warehouseIds,
            'active_only' => $activeOnly,
            'include_operations' => $includeOperations,
            'page' => $page,
            'per_page' => $perPage,
        ], function () use ($warehouseIds, $activeOnly, $includeOperations, $page, $perPage) {
            $valService = $this->valuation();
            $warehousesMeta = $valService->loadWarehousesMeta();
            $catalog = $valService->loadStockableCatalog();
            $refDateStr = date('Y-m-d');
            $ctx = $valService->prepareValuationContext($refDateStr, 'auto', $warehousesMeta);

            $warehouses = [];
            $effectiveWhIds = [];
            foreach ($warehouseIds as $wid) {
                if (isset($warehousesMeta[$wid])) {
                    $effectiveWhIds[] = $wid;
                    $wm = $warehousesMeta[$wid];
                    $warehouses[] = [
                        'id' => $wm['id'],
                        'name' => $wm['name'],
                        'warehouse_category_id' => $wm['category_id'],
                        'warehouse_type' => $wm['warehouse_type'],
                        'stock_type' => $wm['stock_type'],
                        'has_sejour' => $wm['has_sejour'],
                        'total_weight' => $wm['total_weight'],
                        'category' => $wm['category_id'] ? ['id' => $wm['category_id'], 'name' => $wm['category_name']] : null,
                    ];
                }
            }

            $query = DB::table('warehouse_balances')
                ->whereIn('warehouse_id', !empty($effectiveWhIds) ? $effectiveWhIds : [-1])
                ->where('warehouse_operation', 'stock_in')
                ->whereNull('deleted_at');

            if ($activeOnly) {
                $query->where('is_finished', false)
                    ->where(function ($q) {
                        $q->where('remaining_weight', '>', 0)
                          ->orWhere('package_count', '>', 0);
                    });
            }

            $total = $page !== null || $perPage !== null ? (clone $query)->count() : null;

            $query->orderBy('date', 'desc')->orderBy('id', 'desc');
            if ($perPage !== null) {
                $p = $page ?? 1;
                $query->skip(($p - 1) * $perPage)->take($perPage);
            }

            $rows = $query->get([
                'id', 'warehouse_id', 'stockable_type', 'stockable_id', 'reception_tracking_number',
                'warehouse_operation', 'date', 'total_weight', 'remaining_weight', 'total_price',
                'unit_price', 'package_count', 'package_type_id', 'supplier_name', 'origin_name',
                'fishery_name', 'client_name', 'source_type', 'source_id', 'is_finished',
            ]);

            $total ??= $rows->count();

            $opsByBalance = [];
            if ($includeOperations && $rows->isNotEmpty()) {
                $balIds = $rows->pluck('id')->all();
                $opRows = DB::table('warehouse_balance_operations')
                    ->whereIn('warehouse_balance_id', $balIds)
                    ->whereNull('deleted_at')
                    ->orderBy('date', 'desc')
                    ->get(['id', 'warehouse_balance_id', 'date', 'weight', 'unit_price', 'total_price', 'package_count', 'source_type', 'source_id', 'client_name']);

                foreach ($opRows as $op) {
                    $opsByBalance[(int) $op->warehouse_balance_id][] = [
                        'id' => (int) $op->id,
                        'warehouse_balance_id' => (int) $op->warehouse_balance_id,
                        'date' => $op->date ? substr((string) $op->date, 0, 10) : null,
                        'weight' => (float) $op->weight,
                        'unit_price' => (float) $op->unit_price,
                        'total_price' => (float) $op->total_price,
                        'package_count' => (float) $op->package_count,
                        'source_type' => $op->source_type,
                        'source_id' => $op->source_id ? (int) $op->source_id : null,
                        'client_name' => $op->client_name,
                    ];
                }
            }

            $balances = [];
            foreach ($rows as $row) {
                $whMeta = $warehousesMeta[(int) $row->warehouse_id] ?? null;
                $artInfo = $valService->resolveStockableInfo((string) $row->stockable_type, (int) $row->stockable_id, $catalog);
                $cleanType = $artInfo['clean_type'];
                $pkgInfo = $row->package_type_id ? ($catalog['package'][(int) $row->package_type_id] ?? null) : null;
                $ops = $opsByBalance[(int) $row->id] ?? [];

                $wap = 0.0;
                $effTotal = 0.0;
                if ($cleanType === 'FishType' && $whMeta) {
                    $eval = $valService->evaluateRowWithContext($row, $whMeta, $ctx);
                    $wap = $eval['is_wap_configured'] ? (float) $eval['configured_wap'] : 0.0;
                    $effTotal = $wap > 0 && (float) $row->remaining_weight > 0
                        ? round($wap * (float) $row->remaining_weight, 2)
                        : 0.0;
                } elseif (in_array($cleanType, ['GuanoType', 'PackageType'], true)) {
                    $uPrice = (float) ($row->unit_price ?? 0);
                    $tPrice = (float) ($row->total_price ?? 0);
                    $denom = (float) $row->total_weight > 0 ? (float) $row->total_weight : (float) $row->package_count;
                    $wap = $uPrice > 0 ? round($uPrice, 2) : ($tPrice > 0 && $denom > 0 ? round($tPrice / $denom, 2) : 0.0);

                    $remUnits = (float) $row->remaining_weight;
                    $initUnits = (float) $row->total_weight;
                    if ($cleanType === 'PackageType' && $remUnits <= 0 && (float) $row->package_count > 0) {
                        $outPkgs = array_sum(array_column($ops, 'package_count'));
                        $remUnits = max(0.0, (float) $row->package_count - $outPkgs);
                        $initUnits = (float) $row->package_count;
                    }
                    if ($remUnits > 0) {
                        $effTotal = $uPrice > 0
                            ? round($uPrice * $remUnits, 2)
                            : ($tPrice > 0 && $initUnits > 0 ? round(($tPrice / $initUnits) * $remUnits, 2) : 0.0);
                    }
                }

                $srcStr = (string) ($row->source_type ?? '');
                $cleanSource = match (true) {
                    str_contains($srcStr, 'Production') => 'Production',
                    str_contains($srcStr, 'Charge') => 'Charge',
                    str_contains($srcStr, 'Transfer') => 'WarehouseTransfer',
                    str_contains($srcStr, 'Inventory') => 'Inventory',
                    str_contains($srcStr, 'Shipping') => 'Shipping',
                    default => class_basename($srcStr) ?: 'Manual',
                };

                $balances[] = [
                    'id' => (int) $row->id,
                    'warehouse_id' => (int) $row->warehouse_id,
                    'stockable_type' => $row->stockable_type,
                    'stockable_id' => (int) $row->stockable_id,
                    'reception_tracking_number' => $row->reception_tracking_number,
                    'warehouse_operation' => $row->warehouse_operation,
                    'date' => $row->date ? substr((string) $row->date, 0, 10) : null,
                    'total_weight' => (float) $row->total_weight,
                    'remaining_weight' => (float) $row->remaining_weight,
                    'total_price' => (float) $row->total_price,
                    'unit_price' => (float) $row->unit_price,
                    'package_count' => (float) $row->package_count,
                    'package_type_id' => $row->package_type_id ? (int) $row->package_type_id : null,
                    'supplier_name' => $row->supplier_name,
                    'origin_name' => $row->origin_name,
                    'fishery_name' => $row->fishery_name,
                    'client_name' => $row->client_name,
                    'source_type' => $row->source_type,
                    'source_id' => $row->source_id ? (int) $row->source_id : null,
                    'is_finished' => (bool) $row->is_finished,
                    'wap' => $wap,
                    'effective_total_price' => $effTotal,
                    'clean_stockable_type' => $cleanType,
                    'clean_source_type' => $cleanSource,
                    'article_name' => $artInfo['name'],
                    'lot_number' => self::cleanLotNumber($row->reception_tracking_number),
                    'stockable' => [
                        'id' => (int) $row->stockable_id,
                        'name' => $artInfo['name'],
                        'name_fr' => $artInfo['name_fr'],
                        'fish_family' => $artInfo['family_name'] !== '-' ? ['name' => $artInfo['family_name'], 'name_fr' => $artInfo['family_name_fr']] : null,
                        'fish_process_type' => $artInfo['process'] !== '-' ? ['name' => $artInfo['process']] : null,
                    ],
                    'package_type' => $pkgInfo ? ['id' => $pkgInfo['id'], 'name' => $pkgInfo['name'], 'size' => $pkgInfo['size']] : null,
                    'operations' => $ops,
                ];
            }

            $effPerPage = $perPage ?? max(1, $total);
            return [
                'warehouses' => $warehouses,
                'balances' => $balances,
                'meta' => [
                    'total' => $total,
                    'active_only' => $activeOnly,
                    'page' => $page ?? 1,
                    'per_page' => $perPage ?? $total,
                    'last_page' => $perPage ? max(1, (int) ceil($total / $effPerPage)) : 1,
                ],
            ];
        });

        return response()->json($payload);
    }

    protected function morphTypeVariants(?string $type): array
    {
        $raw = trim((string) ($type ?? ''));
        if ($raw === '') {
            return [];
        }
        $short = ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $raw), '\\/');
        return array_values(array_unique([$raw, $short, 'App\\Models\\' . $short]));
    }

    protected function isEmballageSourceWarehouse(?Warehouse $wh): bool
    {
        if (!$wh) {
            return false;
        }
        return (bool) $wh->is_carton_source
            || strcasecmp((string) $wh->warehouse_type, 'PackageType') === 0;
    }

    /**
     * Get available warehouse balances for a given warehouse.
     * Returns all non-finished stock_in balances with stockable relationship loaded.
     * Optionally filtered by stockable_type and stockable_id.
     */
    public function availableBalances(Request $request)
    {
        $request->validate([
            'warehouse_id' => ['required', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'stockable_type' => 'nullable|string',
            'stockable_id' => 'nullable|integer',
        ]);

        $query = WarehouseBalance::with(['stockable', 'operations'])
            ->where('warehouse_id', $request->warehouse_id)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false);

        if ($request->stockable_type) {
            $query->whereIn('stockable_type', $this->morphTypeVariants($request->stockable_type));
        }
        if ($request->stockable_id) {
            $query->where('stockable_id', $request->stockable_id);
        }

        $balances = $query->orderBy('date', 'asc')->get();

        return response()->json(['balances' => $balances]);
    }

    /**
     * Returns warehouses that have stock > 0.
     * Supports optional max_date, stock_type / stock_regime, client_id, and supplier_id filters.
     */
    public function warehousesWithStock(Request $request)
    {
        $maxDate = $request->input('max_date') ? substr((string) $request->input('max_date'), 0, 10) : null;
        $rawStockType = strtolower(trim((string) ($request->input('stock_type') ?? $request->input('stock_regime') ?? $request->input('ownership_type') ?? '')));
        $normalizedRegime = match (true) {
            $rawStockType === '' || $rawStockType === 'all' || $rawStockType === 'merchandise' => 'all',
            default => Warehouse::normalizeStockType($rawStockType),
        };
        if ($normalizedRegime === Warehouse::STOCK_TYPE_SPARE_PARTS) {
            return response()->json(['warehouses' => []]);
        }

        $clientId = $request->filled('client_id') ? (int) $request->input('client_id') : null;
        $supplierId = $request->filled('supplier_id') ? (int) $request->input('supplier_id') : null;

        $payload = WarehouseCacheService::remember('warehouses_with_stock', [
            'max_date' => $maxDate,
            'stock_regime' => $normalizedRegime,
            'client_id' => $clientId,
            'supplier_id' => $supplierId,
        ], function () use ($maxDate, $normalizedRegime, $clientId, $supplierId) {
            $applyFilters = function ($query) use ($normalizedRegime, $clientId, $supplierId) {
                $query->merchandise();
                if ($normalizedRegime !== 'all') {
                    $query->where('stock_type', $normalizedRegime);
                }
                if ($clientId !== null) {
                    $query->where('client_id', $clientId);
                }
                if ($supplierId !== null) {
                    $query->where('supplier_id', $supplierId);
                }
                return $query;
            };

            if ($maxDate) {
                $maxDateUpper = $this->valuation()->dateUpperBound($maxDate);
                $stockByWarehouse = DB::table('warehouse_balances')
                    ->where('warehouse_operation', 'stock_in')
                    ->where('is_finished', false)
                    ->whereNull('deleted_at')
                    ->where(function ($q) {
                        $q->where('remaining_weight', '>', 0)
                          ->orWhere('package_count', '>', 0);
                    })
                    ->where('date', '<=', $maxDateUpper)
                    ->groupBy('warehouse_id')
                    ->selectRaw('warehouse_id, ROUND(SUM(remaining_weight), 2) as total_stock')
                    ->pluck('total_stock', 'warehouse_id');

                $whIds = $stockByWarehouse->keys()->all();
                if (empty($whIds)) {
                    return ['warehouses' => []];
                }

                $whQuery = Warehouse::with(['client:id,name', 'supplier:id,name'])
                    ->whereIn('id', $whIds);
                $applyFilters($whQuery);

                $warehouses = $whQuery->get()
                    ->map(function ($w) use ($stockByWarehouse) {
                        $w->total_stock = (float) ($stockByWarehouse[$w->id] ?? 0);
                        return $w;
                    })
                    ->values()
                    ->toArray();
            } else {
                $pkgWhIds = DB::table('warehouse_balances')
                    ->where('warehouse_operation', 'stock_in')
                    ->where('is_finished', false)
                    ->whereNull('deleted_at')
                    ->where('package_count', '>', 0)
                    ->distinct()
                    ->pluck('warehouse_id')
                    ->all();

                $whQuery = Warehouse::with(['client:id,name', 'supplier:id,name'])
                    ->where(function ($q) use ($pkgWhIds) {
                        $q->where('total_weight', '>', 0);
                        if (!empty($pkgWhIds)) {
                            $q->orWhereIn('id', $pkgWhIds);
                        }
                    });
                $applyFilters($whQuery);

                $warehouses = $whQuery->get()
                    ->map(function ($w) {
                        $w->total_stock = (float) $w->total_weight;
                        return $w;
                    })
                    ->values()
                    ->toArray();
            }

            return ['warehouses' => $warehouses];
        });

        return response()->json($payload);
    }

    /**
     * Lazy per-chamber / per-species lots endpoint (< 20ms).
     * GET /api/warehouses/{warehouse}/lots
     */
    public function chamberLots(Request $request, $warehouse)
    {
        $warehouseId = $warehouse instanceof Warehouse ? (int) $warehouse->id : (int) $warehouse;
        $valService = $this->valuation();
        $warehousesMeta = $valService->loadWarehousesMeta();

        if (!isset($warehousesMeta[$warehouseId])) {
            abort(404, 'Warehouse not found');
        }

        $dateInfo = $valService->normalizeReferenceDate($request->input('date'));
        $refDateStr = $dateInfo['date'];
        $valuationMode = $valService->normalizeValuationMode($request->input('valuation_mode', 'auto'));

        $rawStockableType = trim((string) $request->input('stockable_type', ''));
        $mappedType = $rawStockableType !== '' ? $valService->mapArticleTypeToken($rawStockableType) : null;
        $stockableId = $request->filled('stockable_id') ? (int) $request->input('stockable_id') : null;
        $packageTypeId = $request->filled('package_type_id') ? (int) $request->input('package_type_id') : null;
        $search = trim((string) $request->input('search', ''));
        $status = strtolower(trim((string) $request->input('status', 'active')));
        if (!in_array($status, ['active', 'in_stock', 'partially_out', 'depleted', 'all'], true)) {
            $status = 'active';
        }
        $page = max(1, (int) $request->input('page', 1));
        $rawPerPage = (int) $request->input('per_page', 50);
        $noPag = $rawPerPage === -1 || $request->boolean('all');
        $perPage = $noPag ? 500 : min(500, max(1, $rawPerPage));

        $payload = WarehouseCacheService::remember('chamber_lots', [
            'warehouse_id' => $warehouseId,
            'stockable_type' => $mappedType ?: $rawStockableType,
            'stockable_id' => $stockableId,
            'package_type_id' => $packageTypeId,
            'date' => $refDateStr,
            'valuation_mode' => $valuationMode,
            'search' => $search,
            'status' => $status,
            'page' => $page,
            'per_page' => $noPag ? -1 : $perPage,
        ], function () use (
            $warehouseId, $warehousesMeta, $valService, $refDateStr, $valuationMode,
            $mappedType, $rawStockableType, $stockableId, $packageTypeId, $search, $status, $page, $perPage, $noPag
        ) {
            $whMeta = $warehousesMeta[$warehouseId];
            $catalog = $valService->loadStockableCatalog();
            $ctx = $valService->prepareValuationContext($refDateStr, $valuationMode, [$warehouseId => $whMeta]);
            $sejourMeta = $ctx['sejour_meta_by_wh'][$warehouseId] ?? [];

            $query = DB::table('warehouse_balances')
                ->where('warehouse_id', $warehouseId)
                ->where('warehouse_operation', 'stock_in')
                ->whereNull('deleted_at')
                ->where('date', '<=', $valService->dateUpperBound($refDateStr));

            if ($status === 'active' || $status === 'in_stock') {
                $query->where('remaining_weight', '>', 0);
            } elseif ($status === 'partially_out') {
                $query->where('remaining_weight', '>', 0)
                      ->whereColumn('remaining_weight', '<', 'total_weight');
            } elseif ($status === 'depleted') {
                $query->where('remaining_weight', '<=', 0);
            }

            if ($mappedType !== null) {
                $this->applyArticleTypesFilter($query, [$mappedType]);
            } elseif ($rawStockableType !== '') {
                $this->applyArticleTypesFilter($query, [$rawStockableType]);
            }

            if ($stockableId !== null) {
                $query->where('stockable_id', $stockableId);
            }
            if ($packageTypeId !== null) {
                $query->where('package_type_id', $packageTypeId);
            }

            if ($search !== '') {
                $needle = mb_strtolower($search);
                $matchingFishIds = [];
                foreach ($catalog['fish'] as $fid => $f) {
                    if (str_contains(mb_strtolower($f['name']), $needle)) {
                        $matchingFishIds[] = $fid;
                    }
                }
                $matchingGuanoIds = [];
                foreach ($catalog['guano'] as $gid => $g) {
                    if (str_contains(mb_strtolower($g['name']), $needle)) {
                        $matchingGuanoIds[] = $gid;
                    }
                }
                $matchingPkgIds = [];
                foreach ($catalog['package'] as $pid => $p) {
                    if (str_contains(mb_strtolower($p['name']), $needle)) {
                        $matchingPkgIds[] = $pid;
                    }
                }

                $query->where(function ($q) use ($search, $matchingFishIds, $matchingGuanoIds, $matchingPkgIds) {
                    $q->where('reception_tracking_number', 'like', "%{$search}%")
                      ->orWhere('supplier_name', 'like', "%{$search}%")
                      ->orWhere('origin_name', 'like', "%{$search}%")
                      ->orWhere('fishery_name', 'like', "%{$search}%");
                    if (!empty($matchingFishIds)) {
                        $q->orWhere(function ($sq) use ($matchingFishIds) {
                            $sq->whereIn('stockable_type', $this->morphTypeVariants('FishType'))
                               ->whereIn('stockable_id', $matchingFishIds);
                        });
                    }
                    if (!empty($matchingGuanoIds)) {
                        $q->orWhere(function ($sq) use ($matchingGuanoIds) {
                            $sq->whereIn('stockable_type', $this->morphTypeVariants('GuanoType'))
                               ->whereIn('stockable_id', $matchingGuanoIds);
                        });
                    }
                    if (!empty($matchingPkgIds)) {
                        $q->orWhere(function ($sq) use ($matchingPkgIds) {
                            $sq->whereIn('stockable_type', $this->morphTypeVariants('PackageType'))
                               ->whereIn('stockable_id', $matchingPkgIds);
                        });
                    }
                });
            }

            $total = (clone $query)->count();
            $rowsQuery = (clone $query)
                ->orderBy('date', 'desc')
                ->orderBy('id', 'desc');

            if (!$noPag) {
                $rowsQuery->skip(($page - 1) * $perPage)->take($perPage);
            }

            $rows = $rowsQuery->get([
                'id', 'warehouse_id', 'stockable_type', 'stockable_id', 'package_type_id',
                'reception_tracking_number', 'date', 'total_weight', 'remaining_weight',
                'package_count', 'unit_price', 'total_price', 'supplier_name',
                'origin_name', 'fishery_name',
            ]);

            $lots = [];
            foreach ($rows as $row) {
                $artInfo = $valService->resolveStockableInfo((string) $row->stockable_type, (int) $row->stockable_id, $catalog);
                $pkgId = $row->package_type_id ? (int) $row->package_type_id : 1;
                $pkgInfo = $catalog['package'][$pkgId] ?? null;
                $pkgSize = $pkgInfo ? (float) ($pkgInfo['size'] ?? 20.0) : 20.0;
                $remWeight = (float) $row->remaining_weight;
                $boxes = (float) $row->package_count;
                if ($boxes <= 0 && $pkgSize > 0) {
                    $boxes = round($remWeight / $pkgSize, 2);
                }

                $eval = $valService->evaluateRowWithContext($row, $whMeta, $ctx);
                $trackingNum = self::cleanLotNumber($row->reception_tracking_number);
                $lots[] = $this->formatEvaluatedLotRow($row, $whMeta, $eval, $artInfo, $pkgInfo, $boxes, $trackingNum);
            }

            $effectivePerPage = $noPag ? max(1, $total) : $perPage;
            return [
                'date' => $refDateStr,
                'valuation_mode' => $valuationMode,
                'lots' => $lots,
                'meta' => [
                    'total' => $total,
                    'page' => $noPag ? 1 : $page,
                    'per_page' => $noPag ? $total : $perPage,
                    'last_page' => $noPag ? 1 : max(1, (int) ceil($total / max(1, $effectivePerPage))),
                ],
                'chamber' => array_merge([
                    'id' => $whMeta['id'],
                    'name' => $whMeta['name'],
                    'category_id' => $whMeta['category_id'],
                    'category_name' => $whMeta['category_name'],
                    'warehouse_type' => $whMeta['warehouse_type'],
                    'stock_type' => $whMeta['stock_type'],
                    'stock_regime' => $whMeta['stock_regime'],
                    'client_id' => $whMeta['client_id'],
                    'supplier_id' => $whMeta['supplier_id'],
                    'client_name' => $whMeta['client_name'],
                    'supplier_name' => $whMeta['supplier_name'],
                    'partner_name' => $whMeta['partner_name'],
                    'partner_type' => $whMeta['partner_type'],
                    'client' => $whMeta['client'],
                    'supplier' => $whMeta['supplier'],
                ], $sejourMeta),
            ];
        });

        return response()->json($payload);
    }

    /**
     * Partner-First Client Chambers Summary Directory (< 60ms).
     * GET /api/warehouses/partner-chambers-summary
     */
    public function partnerChambersSummary(Request $request)
    {
        $valService = $this->valuation();
        $dateInfo = $valService->normalizeReferenceDate($request->input('date'));
        $refDateStr = $dateInfo['date'];
        $valuationMode = $valService->normalizeValuationMode($request->input('valuation_mode', 'auto'));
        $search = trim((string) $request->input('search', ''));
        $status = strtolower(trim((string) $request->input('status', 'all')));
        if (!in_array($status, ['all', 'occupied', 'sejour_active'], true)) {
            $status = 'all';
        }
        $partnerId = $request->filled('partner_id') ? (int) $request->input('partner_id') : null;
        $partnerTypeFilter = strtolower(trim((string) $request->input('partner_type', 'all')));
        $clientId = $request->filled('client_id') ? (int) $request->input('client_id') : null;
        $supplierId = $request->filled('supplier_id') ? (int) $request->input('supplier_id') : null;
        $sortBy = strtolower(trim((string) $request->input('sort_by', 'weight')));
        $sortDir = strtolower(trim((string) $request->input('sort_dir', 'desc'))) === 'asc' ? 'asc' : 'desc';
        $page = max(1, (int) $request->input('page', 1));
        $rawPerPage = (int) $request->input('per_page', 20);
        $noPag = $rawPerPage === -1 || $request->boolean('all');
        $perPage = $noPag ? 500 : min(200, max(1, $rawPerPage));

        $payload = WarehouseCacheService::remember('partner_chambers_summary', [
            'date' => $refDateStr,
            'valuation_mode' => $valuationMode,
            'search' => $search,
            'status' => $status,
            'partner_id' => $partnerId,
            'partner_type' => $partnerTypeFilter,
            'client_id' => $clientId,
            'supplier_id' => $supplierId,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
            'page' => $page,
            'per_page' => $noPag ? -1 : $perPage,
        ], function () use (
            $valService, $refDateStr, $valuationMode, $search, $status,
            $partnerId, $partnerTypeFilter, $clientId, $supplierId, $sortBy, $sortDir, $page, $perPage, $noPag
        ) {
            $allWhMeta = $valService->loadWarehousesMeta();
            $thirdPartyWh = [];
            foreach ($allWhMeta as $whId => $wh) {
                if ($wh['stock_type'] !== 'third_party' || $wh['is_carton_source']) {
                    continue;
                }
                if ($clientId !== null && (int) ($wh['client_id'] ?? 0) !== $clientId) {
                    continue;
                }
                if ($supplierId !== null && (int) ($wh['supplier_id'] ?? 0) !== $supplierId) {
                    continue;
                }
                if ($partnerId !== null && (int) ($wh['client_id'] ?? 0) !== $partnerId && (int) ($wh['supplier_id'] ?? 0) !== $partnerId) {
                    continue;
                }
                if ($partnerTypeFilter === 'client' && $wh['partner_type'] !== 'client') {
                    continue;
                }
                if ($partnerTypeFilter === 'supplier' && $wh['partner_type'] !== 'supplier') {
                    continue;
                }
                if ($partnerTypeFilter === 'unassigned' && $wh['partner_type'] !== null) {
                    continue;
                }
                $thirdPartyWh[$whId] = $wh;
            }

            $ctx = $valService->prepareValuationContext($refDateStr, $valuationMode, $thirdPartyWh);
            $catalog = $search !== '' ? $valService->loadStockableCatalog() : ['fish' => [], 'guano' => [], 'package' => []];
            $pkgSizes = [];
            if ($search === '') {
                foreach (DB::table('package_types')->whereNull('deleted_at')->get(['id', 'size']) as $p) {
                    $pkgSizes[(int) $p->id] = (float) ($p->size ?? 20.0);
                }
            } else {
                foreach ($catalog['package'] as $pid => $p) {
                    $pkgSizes[$pid] = (float) ($p['size'] ?? 20.0);
                }
            }

            $chStats = [];
            foreach ($thirdPartyWh as $whId => $wh) {
                $sejourMeta = $ctx['sejour_meta_by_wh'][$whId] ?? [
                    'has_sejour' => false,
                    'sejour_status' => 'none',
                    'sejour_daily_rate' => 0.0,
                    'sejour_service_fee' => 0.0,
                ];
                $chStats[$whId] = [
                    'id' => $wh['id'],
                    'name' => $wh['name'],
                    'category_id' => $wh['category_id'],
                    'category_name' => $wh['category_name'],
                    'stock_type' => $wh['stock_type'],
                    'stock_regime' => $wh['stock_regime'],
                    'client_id' => $wh['client_id'],
                    'supplier_id' => $wh['supplier_id'],
                    'client_name' => $wh['client_name'],
                    'supplier_name' => $wh['supplier_name'],
                    'partner_name' => $wh['partner_name'],
                    'partner_type' => $wh['partner_type'],
                    'has_sejour' => $sejourMeta['has_sejour'],
                    'sejour_status' => $sejourMeta['sejour_status'],
                    'sejour_daily_rate' => $sejourMeta['sejour_daily_rate'],
                    'sejour_service_fee' => $sejourMeta['sejour_service_fee'],
                    'total_weight' => 0.0,
                    'total_boxes' => 0.0,
                    'species_count' => 0,
                    'lots_count' => 0,
                    'total_valuation' => 0.0,
                    'historical_valuation' => 0.0,
                    'valuation_delta' => 0.0,
                    'sejour_amount' => 0.0,
                    'manipulation_fee' => 0.0,
                    'sejour_manipulation_fee' => 0.0,
                    'avg_stay_days' => 0.0,
                    '_species_keys' => [],
                    '_stay_days_sum' => 0.0,
                    '_search_tokens' => '',
                ];
            }

            if (!empty($thirdPartyWh)) {
                $whIds = array_keys($thirdPartyWh);
                $rows = DB::table('warehouse_balances')
                    ->whereIn('warehouse_id', $whIds)
                    ->where('warehouse_operation', 'stock_in')
                    ->whereNull('deleted_at')
                    ->where('remaining_weight', '>', 0)
                    ->where('date', '<=', $valService->dateUpperBound($refDateStr))
                    ->get([
                        'id', 'warehouse_id', 'stockable_type', 'stockable_id', 'package_type_id',
                        'date', 'total_weight', 'remaining_weight', 'package_count', 'unit_price',
                        'total_price', 'reception_tracking_number',
                    ]);

                foreach ($rows as $row) {
                    $whId = (int) $row->warehouse_id;
                    $whMeta = $thirdPartyWh[$whId];
                    $eval = $valService->evaluateRowWithContext($row, $whMeta, $ctx);
                    $remW = (float) $row->remaining_weight;
                    $pkgId = $row->package_type_id ? (int) $row->package_type_id : 1;
                    $pkgSize = $pkgSizes[$pkgId] ?? 20.0;
                    $boxes = (float) $row->package_count;
                    if ($boxes <= 0 && $pkgSize > 0) {
                        $boxes = round($remW / $pkgSize, 2);
                    }

                    $chStats[$whId]['total_weight'] += $remW;
                    $chStats[$whId]['total_boxes'] += $boxes;
                    $chStats[$whId]['total_valuation'] += $eval['total_price'];
                    $chStats[$whId]['historical_valuation'] += $eval['historical_valuation'];
                    $chStats[$whId]['sejour_amount'] += $eval['sejour_amount'];
                    $chStats[$whId]['manipulation_fee'] += $eval['sejour_manipulation_fee'];
                    $chStats[$whId]['lots_count']++;
                    $chStats[$whId]['_stay_days_sum'] += $eval['storage_age_days'];
                    $chStats[$whId]['_species_keys']["{$row->stockable_type}:{$row->stockable_id}:{$pkgId}"] = true;

                    if ($search !== '') {
                        $art = $valService->resolveStockableInfo((string) $row->stockable_type, (int) $row->stockable_id, $catalog);
                        $chStats[$whId]['_search_tokens'] .= ' ' . $art['name'] . ' ' . self::cleanLotNumber($row->reception_tracking_number);
                    }
                }
            }

            // Group into partners
            $partnersMap = [];
            foreach ($chStats as $ch) {
                if ($ch['client_id']) {
                    $pKey = 'client:' . $ch['client_id'];
                    $pType = 'client';
                    $pId = (int) $ch['client_id'];
                    $pName = $ch['client_name'] ?: ('Client #' . $pId);
                } elseif ($ch['supplier_id']) {
                    $pKey = 'supplier:' . $ch['supplier_id'];
                    $pType = 'supplier';
                    $pId = (int) $ch['supplier_id'];
                    $pName = $ch['supplier_name'] ?: ('Supplier #' . $pId);
                } else {
                    $pKey = 'unassigned:0';
                    $pType = 'unassigned';
                    $pId = null;
                    $pName = 'Non assigné';
                }

                $lotsCount = $ch['lots_count'];
                $chAvgStay = $lotsCount > 0 ? round($ch['_stay_days_sum'] / $lotsCount, 1) : 0.0;
                $chManipFee = round($ch['manipulation_fee'], 2);

                $formattedChamber = [
                    'id' => $ch['id'],
                    'name' => $ch['name'],
                    'category_id' => $ch['category_id'],
                    'category_name' => $ch['category_name'],
                    'stock_type' => $ch['stock_type'],
                    'stock_regime' => $ch['stock_regime'],
                    'client_id' => $ch['client_id'],
                    'supplier_id' => $ch['supplier_id'],
                    'client_name' => $ch['client_name'],
                    'supplier_name' => $ch['supplier_name'],
                    'partner_name' => $pName,
                    'partner_type' => $pType,
                    'has_sejour' => $ch['has_sejour'],
                    'sejour_status' => $ch['sejour_status'],
                    'sejour_daily_rate' => $ch['sejour_daily_rate'],
                    'sejour_service_fee' => $ch['sejour_service_fee'],
                    'total_weight' => round($ch['total_weight'], 2),
                    'total_boxes' => round($ch['total_boxes'], 2),
                    'species_count' => count($ch['_species_keys']),
                    'lots_count' => $lotsCount,
                    'total_valuation' => round($ch['total_valuation'], 2),
                    'historical_valuation' => round($ch['historical_valuation'], 2),
                    'valuation_delta' => round($ch['total_valuation'] - $ch['historical_valuation'], 2),
                    'sejour_amount' => round($ch['sejour_amount'], 2),
                    'manipulation_fee' => $chManipFee,
                    'sejour_manipulation_fee' => $chManipFee,
                    'avg_stay_days' => $chAvgStay,
                    '_stay_days_sum' => $ch['_stay_days_sum'],
                    '_search_tokens' => $ch['_search_tokens'],
                ];

                if (!isset($partnersMap[$pKey])) {
                    $partnersMap[$pKey] = [
                        'partner_key' => $pKey,
                        'partner_type' => $pType,
                        'partner_id' => $pId,
                        'partner_name' => $pName,
                        'chambers_count' => 0,
                        'occupied_chambers_count' => 0,
                        'total_weight' => 0.0,
                        'total_boxes' => 0.0,
                        'total_valuation' => 0.0,
                        'total_sejour_amount' => 0.0,
                        'total_manipulation_fee' => 0.0,
                        'avg_stay_days' => 0.0,
                        'has_sejour' => false,
                        'chambers' => [],
                        '_stay_days_sum' => 0.0,
                        '_lots_count' => 0,
                        '_search_tokens' => $pName,
                    ];
                }

                $partnersMap[$pKey]['chambers_count']++;
                if ($formattedChamber['total_weight'] > 0) {
                    $partnersMap[$pKey]['occupied_chambers_count']++;
                }
                $partnersMap[$pKey]['total_weight'] += $formattedChamber['total_weight'];
                $partnersMap[$pKey]['total_boxes'] += $formattedChamber['total_boxes'];
                $partnersMap[$pKey]['total_valuation'] += $formattedChamber['total_valuation'];
                $partnersMap[$pKey]['total_sejour_amount'] += $formattedChamber['sejour_amount'];
                $partnersMap[$pKey]['total_manipulation_fee'] += $formattedChamber['manipulation_fee'];
                if ($formattedChamber['has_sejour']) {
                    $partnersMap[$pKey]['has_sejour'] = true;
                }
                $partnersMap[$pKey]['_stay_days_sum'] += $formattedChamber['_stay_days_sum'];
                $partnersMap[$pKey]['_lots_count'] += $formattedChamber['lots_count'];
                $partnersMap[$pKey]['_search_tokens'] .= ' ' . $formattedChamber['name'] . ' ' . ($formattedChamber['category_name'] ?? '') . ' ' . $formattedChamber['_search_tokens'];
                unset($formattedChamber['_stay_days_sum'], $formattedChamber['_search_tokens']);
                $partnersMap[$pKey]['chambers'][] = $formattedChamber;
            }

            $searchNeedle = $search !== '' ? mb_strtolower($search) : null;
            $matchedPartners = [];
            $sumPartners = 0;
            $sumActivePartners = 0;
            $sumChambers = 0;
            $sumOccupiedChambers = 0;
            $sumWeight = 0.0;
            $sumBoxes = 0.0;
            $sumValuation = 0.0;
            $sumSejour = 0.0;
            $sumManipFee = 0.0;
            $sumStayDays = 0.0;
            $sumLotsCount = 0;

            foreach ($partnersMap as $partner) {
                if ($searchNeedle !== null && !str_contains(mb_strtolower($partner['_search_tokens']), $searchNeedle)) {
                    continue;
                }

                $partner['total_weight'] = round($partner['total_weight'], 2);
                $partner['total_boxes'] = round($partner['total_boxes'], 2);
                $partner['total_valuation'] = round($partner['total_valuation'], 2);
                $partner['total_sejour_amount'] = round($partner['total_sejour_amount'], 2);
                $partner['total_manipulation_fee'] = round($partner['total_manipulation_fee'], 2);
                $partner['avg_stay_days'] = $partner['_lots_count'] > 0
                    ? round($partner['_stay_days_sum'] / $partner['_lots_count'], 1)
                    : 0.0;

                // Sort partner chambers with occupied heaviest first
                usort($partner['chambers'], fn ($a, $b) => $b['total_weight'] <=> $a['total_weight'] ?: strcmp($a['name'], $b['name']));

                $sumPartners++;
                if ($partner['total_weight'] > 0) {
                    $sumActivePartners++;
                }
                $sumChambers += $partner['chambers_count'];
                $sumOccupiedChambers += $partner['occupied_chambers_count'];
                $sumWeight += $partner['total_weight'];
                $sumBoxes += $partner['total_boxes'];
                $sumValuation += $partner['total_valuation'];
                $sumSejour += $partner['total_sejour_amount'];
                $sumManipFee += $partner['total_manipulation_fee'];
                $sumStayDays += $partner['_stay_days_sum'];
                $sumLotsCount += $partner['_lots_count'];

                unset($partner['_stay_days_sum'], $partner['_lots_count'], $partner['_search_tokens']);

                if ($status === 'occupied' && $partner['total_weight'] <= 0) {
                    continue;
                }
                if ($status === 'sejour_active' && !$partner['has_sejour'] && $partner['total_sejour_amount'] <= 0) {
                    continue;
                }

                $matchedPartners[] = $partner;
            }

            usort($matchedPartners, function ($a, $b) use ($sortBy, $sortDir) {
                $cmp = match ($sortBy) {
                    'sejour' => $a['total_sejour_amount'] <=> $b['total_sejour_amount'],
                    'name' => strcasecmp($a['partner_name'], $b['partner_name']),
                    'chambers' => $a['chambers_count'] <=> $b['chambers_count'],
                    default => $a['total_weight'] <=> $b['total_weight'],
                };
                if ($cmp === 0) {
                    $cmp = strcasecmp($a['partner_name'], $b['partner_name']);
                    return $cmp;
                }
                return $sortDir === 'asc' ? $cmp : -$cmp;
            });

            $totalFiltered = count($matchedPartners);
            $slicedPartners = $noPag
                ? $matchedPartners
                : array_slice($matchedPartners, ($page - 1) * $perPage, $perPage);
            $effPerPage = $noPag ? max(1, $totalFiltered) : $perPage;

            return [
                'date' => $refDateStr,
                'valuation_mode' => $valuationMode,
                'summary' => [
                    'partners_count' => $sumPartners,
                    'active_partners_count' => $sumActivePartners,
                    'chambers_count' => $sumChambers,
                    'occupied_chambers_count' => $sumOccupiedChambers,
                    'total_weight' => round($sumWeight, 2),
                    'total_boxes' => round($sumBoxes, 2),
                    'total_valuation' => round($sumValuation, 2),
                    'total_sejour_amount' => round($sumSejour, 2),
                    'total_manipulation_fee' => round($sumManipFee, 2),
                    'avg_stay_days' => $sumLotsCount > 0 ? round($sumStayDays / $sumLotsCount, 1) : 0.0,
                ],
                'partners' => array_values($slicedPartners),
                'meta' => [
                    'total' => $totalFiltered,
                    'page' => $noPag ? 1 : $page,
                    'per_page' => $noPag ? $totalFiltered : $perPage,
                    'last_page' => $noPag ? 1 : max(1, (int) ceil($totalFiltered / max(1, $effPerPage))),
                ],
            ];
        });

        return response()->json($payload);
    }

    /**
     * Lazy operations history for one StockParLot balance article (< 10ms).
     * GET /api/warehouses/lot-articles/{balance}/operations
     */
    public function lotArticleOperations(Request $request, $balance)
    {
        $balanceId = $balance instanceof WarehouseBalance ? (int) $balance->id : (int) $balance;
        $exists = DB::table('warehouse_balances')
            ->where('id', $balanceId)
            ->whereNull('deleted_at')
            ->exists();

        if (!$exists) {
            abort(404, 'Warehouse balance not found');
        }

        $payload = WarehouseCacheService::remember('lot_article_operations', [
            'balance_id' => $balanceId,
        ], function () use ($balanceId) {
            $ops = DB::table('warehouse_balance_operations')
                ->where('warehouse_balance_id', $balanceId)
                ->whereNull('deleted_at')
                ->orderBy('date', 'desc')
                ->orderBy('id', 'desc')
                ->get(['id', 'date', 'source_type', 'source_id', 'weight', 'package_count', 'client_name', 'unit_price', 'total_price'])
                ->map(fn ($op) => [
                    'id' => (int) $op->id,
                    'date' => $op->date ? substr((string) $op->date, 0, 10) : null,
                    'source_type' => class_basename((string) $op->source_type),
                    'source_id' => $op->source_id ? (int) $op->source_id : null,
                    'weight' => (float) $op->weight,
                    'package_count' => (float) $op->package_count,
                    'client_name' => $op->client_name,
                    'unit_price' => (float) $op->unit_price,
                    'total_price' => (float) $op->total_price,
                ])
                ->values()
                ->all();

            return [
                'balance_id' => $balanceId,
                'operations' => $ops,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Returns articles (stockable items) for a given warehouse that have remaining stock.
     * Optionally filtered by max date.
     */
    public function warehouseArticles(Request $request)
    {
        $request->validate([
            'warehouse_id' => ['required', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
        ]);

        $maxDate = $request->input('max_date');

        $balances = WarehouseBalance::with(['stockable'])
            ->where('warehouse_id', $request->warehouse_id)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->where(function ($q) {
                $q->where('remaining_weight', '>', 0)
                  ->orWhere('package_count', '>', 0);
            })
            ->when($maxDate, fn($q) => $q->where('date', '<=', $maxDate))
            ->get();

        // Group by clean stockable_type + stockable_id to get unique articles
        $articles = $balances->groupBy(fn($b) => $b->clean_stockable_type . '_' . $b->stockable_id)
            ->map(function ($group) {
                $first = $group->first();
                return [
                    'stockable_type' => $first->clean_stockable_type,
                    'stockable_id' => $first->stockable_id,
                    'stockable' => $first->stockable,
                    'total_remaining' => round($group->sum('remaining_weight'), 2),
                    'total_packages' => round($group->sum('package_count'), 2),
                    'balance_count' => $group->count(),
                ];
            })
            ->values();

        return response()->json(['articles' => $articles]);
    }

    /**
     * Returns warehouse balances for a given warehouse + article, filtered by date.
     */
    public function warehouseBalancesForTransfer(Request $request)
    {
        $request->validate([
            'warehouse_id' => ['required', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'stockable_type' => 'required|string',
            'stockable_id' => 'required|integer',
        ]);

        $maxDate = $request->input('max_date');

        $balances = WarehouseBalance::with(['stockable', 'packageType'])
            ->where('warehouse_id', $request->warehouse_id)
            ->whereIn('stockable_type', $this->morphTypeVariants($request->stockable_type))
            ->where('stockable_id', $request->stockable_id)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->where(function ($q) {
                $q->where('remaining_weight', '>', 0)
                  ->orWhere('package_count', '>', 0);
            })
            ->when($maxDate, fn($q) => $q->where('date', '<=', $maxDate))
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return response()->json(['balances' => $balances]);
    }

    /**
     * Clean helper to extract clean lot number from raw reception_tracking_number.
     */
    public static function cleanLotNumber(?string $raw): string
    {
        if (empty($raw)) {
            return '-';
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $filtered = array_filter(array_map('trim', $decoded));
            return !empty($filtered) ? implode(', ', $filtered) : '-';
        }
        return trim(str_replace(['[', ']', '"', "'", '\\'], '', (string) $raw)) ?: '-';
    }

    /**
     * Stock Par Lot: Returns lots (reception_tracking_number) with aggregated stock,
     * status, valuation, séjour accruals, age, and individual article details.
     */
    public function stockParLot(Request $request)
    {
        $valService = $this->valuation();
        $filters = $valService->parseFilterParams($request);
        $warehouseIds = $filters['warehouse_ids'];
        $search = $filters['search'];
        $status = $request->input('status', 'in_stock'); // 'all', 'in_stock', 'partially_out', 'depleted'
        $stockableTypes = $filters['article_types'];

        $dateFrom = $request->input('date_from') ? substr((string) $request->input('date_from'), 0, 10) : null;
        $dateTo = $request->input('date_to') ? substr((string) $request->input('date_to'), 0, 10) : null;
        $page = max(1, (int) $request->input('page', 1));
        $perPage = min(100, max(5, (int) $request->input('per_page', 20)));
        $sortBy = $request->input('sort_by', 'date');
        $sortDir = strtolower($request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $includeOperations = $request->has('include_operations') ? $request->boolean('include_operations') : true;

        $payload = WarehouseCacheService::remember('stock_par_lot', [
            'filters' => $filters,
            'status' => $status,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'page' => $page,
            'per_page' => $perPage,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
            'include_operations' => $includeOperations,
        ], function () use (
            $valService, $filters, $warehouseIds, $search, $status, $stockableTypes,
            $dateFrom, $dateTo, $page, $perPage, $sortBy, $sortDir, $includeOperations
        ) {
            $warehousesMeta = $valService->loadWarehousesMeta();
            $effectiveWarehouseIds = $this->resolveEffectiveWarehouseIds($filters, $warehousesMeta) ?? [];
            $catalog = $valService->loadStockableCatalog();
            $refDateStr = $filters['date'];
            $valuationMode = $filters['valuation_mode'];
            $ctx = $valService->prepareValuationContext($refDateStr, $valuationMode, $warehousesMeta);

            // 1. Single-pass slim lot aggregation without GROUP_CONCAT temp tables
            $query = DB::table('warehouse_balances')
                ->where('warehouse_operation', 'stock_in')
                ->whereNull('deleted_at')
                ->whereNotNull('reception_tracking_number')
                ->where('reception_tracking_number', '!=', '')
                ->where('reception_tracking_number', '!=', '[]')
                ->where('reception_tracking_number', '!=', '[""]');

            if (!empty($effectiveWarehouseIds)) {
                $query->whereIn('warehouse_id', $effectiveWarehouseIds);
            }
            if (!empty($stockableTypes)) {
                $this->applyArticleTypesFilter($query, $stockableTypes);
            }
            $dateToUpper = !empty($dateTo) ? $valService->dateUpperBound($dateTo) : null;
            if (!empty($dateFrom)) {
                $query->where('date', '>=', $dateFrom);
            }
            if ($dateToUpper !== null) {
                $query->where('date', '<=', $dateToUpper);
            }
            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('reception_tracking_number', 'like', "%{$search}%")
                      ->orWhere('supplier_name', 'like', "%{$search}%")
                      ->orWhere('fishery_name', 'like', "%{$search}%")
                      ->orWhere('origin_name', 'like', "%{$search}%");
                });
            }

            $allLotGroups = $query->selectRaw('
                reception_tracking_number,
                COUNT(*) as articles_count,
                MIN(date) as first_date,
                MAX(date) as last_date,
                ROUND(SUM(total_weight), 2) as initial_weight,
                ROUND(SUM(remaining_weight), 2) as remaining_weight,
                ROUND(SUM(package_count), 2) as initial_boxes,
                ROUND(SUM(CASE WHEN total_price > 0 AND total_weight > 0 THEN (total_price / total_weight) * remaining_weight ELSE unit_price * remaining_weight END), 2) as estimated_valuation,
                MIN(supplier_name) as min_supplier_name,
                SUM(CASE WHEN remaining_weight > 0 THEN 1 ELSE 0 END) as active_sub_count
            ')->groupBy('reception_tracking_number')->get();

            $filteredLotGroups = [];
            foreach ($allLotGroups as $g) {
                $remW = (float) $g->remaining_weight;
                $initW = (float) $g->initial_weight;
                $initBoxes = (float) $g->initial_boxes;
                $actSub = (int) $g->active_sub_count;

                if ($status === 'in_stock' && !($remW > 0 || ($initBoxes > 0 && $actSub > 0))) {
                    continue;
                } elseif ($status === 'depleted' && !($remW <= 0 && $actSub === 0)) {
                    continue;
                } elseif ($status === 'partially_out' && !($remW > 0 && $remW < $initW)) {
                    continue;
                }
                $filteredLotGroups[] = $g;
            }

            $totalLots = count($filteredLotGroups);

            usort($filteredLotGroups, function ($a, $b) use ($sortBy, $sortDir) {
                if ($sortBy === 'status') {
                    $rank = static fn ($r) => ((float) $r->remaining_weight <= 0)
                        ? 3
                        : (((float) $r->remaining_weight < (float) $r->initial_weight) ? 2 : 1);
                    $cmp = $rank($a) <=> $rank($b);
                } elseif ($sortBy === 'age') {
                    // Ascending age means newest first_date first
                    $cmp = strcmp((string) $b->first_date, (string) $a->first_date);
                } else {
                    $cmp = match ($sortBy) {
                        'lot' => strcmp((string) $a->reception_tracking_number, (string) $b->reception_tracking_number),
                        'status', 'rem_weight' => (float) $a->remaining_weight <=> (float) $b->remaining_weight,
                        'init_weight' => (float) $a->initial_weight <=> (float) $b->initial_weight,
                        'boxes' => (float) $a->initial_boxes <=> (float) $b->initial_boxes,
                        'valuation' => (float) $a->estimated_valuation <=> (float) $b->estimated_valuation,
                        'supplier' => strcmp((string) ($a->min_supplier_name ?? ''), (string) ($b->min_supplier_name ?? '')),
                        default => strcmp((string) $a->first_date, (string) $b->first_date),
                    };
                }
                return $sortDir === 'asc' ? $cmp : -$cmp;
            });

            $paginatedLots = collect(array_slice($filteredLotGroups, ($page - 1) * $perPage, $perPage));
            $rawLotKeys = $paginatedLots->pluck('reception_tracking_number')->all();

            // 2. Slim DB::table hydration for paginated lot rows + batch operations stats
            $lotBalances = [];
            $opsAggByBalId = [];
            $opsRowsByBalId = [];

            if (!empty($rawLotKeys)) {
                $balancesQuery = DB::table('warehouse_balances')
                    ->whereIn('reception_tracking_number', $rawLotKeys)
                    ->where('warehouse_operation', 'stock_in')
                    ->whereNull('deleted_at');

                if (!empty($effectiveWarehouseIds)) {
                    $balancesQuery->whereIn('warehouse_id', $effectiveWarehouseIds);
                }

                $balRows = $balancesQuery->orderBy('date', 'desc')->get([
                    'id', 'warehouse_id', 'stockable_type', 'stockable_id', 'package_type_id',
                    'reception_tracking_number', 'date', 'total_weight', 'remaining_weight',
                    'package_count', 'unit_price', 'total_price', 'source_type', 'source_id',
                    'supplier_name', 'fishery_name', 'origin_name',
                ]);

                $balIds = $balRows->pluck('id')->all();
                if (!empty($balIds)) {
                    $aggRows = DB::table('warehouse_balance_operations')
                        ->whereIn('warehouse_balance_id', $balIds)
                        ->whereNull('deleted_at')
                        ->groupBy('warehouse_balance_id')
                        ->selectRaw('warehouse_balance_id, COUNT(*) as ops_count, COALESCE(SUM(package_count), 0) as out_pkgs')
                        ->get();
                    foreach ($aggRows as $ar) {
                        $opsAggByBalId[(int) $ar->warehouse_balance_id] = [
                            'ops_count' => (int) $ar->ops_count,
                            'out_pkgs' => (float) $ar->out_pkgs,
                        ];
                    }

                    if ($includeOperations) {
                        $opList = DB::table('warehouse_balance_operations')
                            ->whereIn('warehouse_balance_id', $balIds)
                            ->whereNull('deleted_at')
                            ->orderBy('date', 'desc')
                            ->get(['id', 'warehouse_balance_id', 'date', 'source_type', 'source_id', 'weight', 'package_count', 'client_name', 'unit_price', 'total_price']);
                        foreach ($opList as $op) {
                            $opsRowsByBalId[(int) $op->warehouse_balance_id][] = [
                                'id' => (int) $op->id,
                                'date' => $op->date ? substr((string) $op->date, 0, 10) : null,
                                'source_type' => class_basename((string) $op->source_type),
                                'source_id' => $op->source_id ? (int) $op->source_id : null,
                                'weight' => (float) $op->weight,
                                'package_count' => (float) $op->package_count,
                                'client_name' => $op->client_name,
                                'unit_price' => (float) $op->unit_price,
                                'total_price' => (float) $op->total_price,
                            ];
                        }
                    }
                }

                foreach ($balRows as $br) {
                    $lotBalances[$br->reception_tracking_number][] = $br;
                }
            }

            // 3. Transform lots with O(1) valuation context
            $refTs = $ctx['ref_ts'];
            $transformedLots = [];
            foreach ($paginatedLots as $row) {
                $raw = $row->reception_tracking_number;
                $cleanLot = self::cleanLotNumber($raw);
                $balances = $lotBalances[$raw] ?? [];

                $whIdsSet = [];
                $supplierSet = [];
                $fisherySet = [];
                $originSet = [];
                foreach ($balances as $bItem) {
                    $whIdsSet[(int) $bItem->warehouse_id] = true;
                    if (!empty($bItem->supplier_name)) {
                        $supplierSet[$bItem->supplier_name] = true;
                    }
                    if (!empty($bItem->fishery_name)) {
                        $fisherySet[$bItem->fishery_name] = true;
                    }
                    if (!empty($bItem->origin_name)) {
                        $originSet[$bItem->origin_name] = true;
                    }
                }

                $warehouses = [];
                foreach (array_keys($whIdsSet) as $whIdInt) {
                    $wm = $warehousesMeta[$whIdInt] ?? null;
                    $warehouses[] = [
                        'id' => $whIdInt,
                        'name' => $wm['name'] ?? ('Chambre #' . $whIdInt),
                        'stock_type' => $wm['stock_type'] ?? 'company',
                        'client_id' => $wm['client_id'] ?? null,
                        'supplier_id' => $wm['supplier_id'] ?? null,
                        'client_name' => $wm['client_name'] ?? null,
                        'supplier_name' => $wm['supplier_name'] ?? null,
                    ];
                }
                $suppliersStr = implode(', ', array_keys($supplierSet));
                $fisheriesStr = implode(', ', array_keys($fisherySet));
                $originsStr = implode(', ', array_keys($originSet));

                $initialW = (float) $row->initial_weight;
                $remainingW = (float) $row->remaining_weight;
                $exitedW = max(0.0, round($initialW - $remainingW, 2));
                $pctConsumed = $initialW > 0 ? round(($exitedW / $initialW) * 100, 1) : 0;

                $firstDateStr = $row->first_date ? substr((string) $row->first_date, 0, 10) : '';
                $firstTs = $firstDateStr !== '' ? (strtotime($firstDateStr . ' 00:00:00 UTC') ?: $refTs) : $refTs;
                $ageDays = $firstDateStr !== '' ? max(0, (int) (abs($refTs - $firstTs) / 86400)) : 0;

                $totalValuation = 0.0;
                $lotHistoricalValuation = 0.0;
                $totalSejour = 0.0;
                $maxSejourDays = 0;
                $remainingBoxes = 0.0;
                $exitedBoxes = 0.0;
                $speciesNames = [];
                $stockTypes = [];
                $partners = [];
                $articles = [];
                $opsCountSum = 0;

                foreach ($balances as $b) {
                    $whIdInt = (int) $b->warehouse_id;
                    $wm = $warehousesMeta[$whIdInt] ?? null;
                    $artInfo = $valService->resolveStockableInfo((string) $b->stockable_type, (int) $b->stockable_id, $catalog);
                    $artName = $artInfo['name'];
                    $speciesNames[] = $artName;

                    $eval = $wm
                        ? $valService->evaluateRowWithContext($b, $wm, $ctx)
                        : [
                            'stock_type' => 'company',
                            'stock_regime' => 'company',
                            'historical_unit_price' => (float) $b->unit_price,
                            'historical_valuation' => round((float) $b->unit_price * (float) $b->remaining_weight, 2),
                            'valuation_delta' => 0.0,
                            'unit_price' => (float) $b->unit_price,
                            'total_price' => round((float) $b->unit_price * (float) $b->remaining_weight, 2),
                            'configured_wap' => null,
                            'wap_source' => 'historical',
                            'wap_scope' => 'historical',
                            'wap_date_start' => null,
                            'wap_date_end' => null,
                            'has_sejour' => false,
                            'sejour_status' => 'none',
                            'sejour_daily_rate' => 0.0,
                            'sejour_service_fee' => 0.0,
                            'sejour_weight_unit' => 1000,
                            'sejour_days' => 0,
                            'sejour_amount' => 0.0,
                        ];

                    $remW = (float) $b->remaining_weight;
                    $totalValuation += $eval['total_price'];
                    $lotHistoricalValuation += $eval['historical_valuation'];
                    $totalSejour += $eval['sejour_amount'];
                    $maxSejourDays = max($maxSejourDays, $eval['sejour_days']);
                    $stockTypes[] = $eval['stock_type'];
                    if (!empty($wm['client_name'])) {
                        $partners[] = $wm['client_name'];
                    } elseif (!empty($wm['supplier_name'])) {
                        $partners[] = $wm['supplier_name'];
                    }

                    $bId = (int) $b->id;
                    $bInitPkgs = (float) $b->package_count;
                    $bOutPkgs = (float) ($opsAggByBalId[$bId]['out_pkgs'] ?? 0.0);
                    $bOpsCount = (int) ($opsAggByBalId[$bId]['ops_count'] ?? 0);
                    $opsCountSum += $bOpsCount;
                    $bRemPkgs = max(0.0, $bInitPkgs - $bOutPkgs);
                    $remainingBoxes += $bRemPkgs;
                    $exitedBoxes += $bOutPkgs;

                    $pkgInfo = $b->package_type_id ? ($catalog['package'][(int) $b->package_type_id] ?? null) : null;
                    $srcStr = (string) ($b->source_type ?? '');
                    $cleanSource = match (true) {
                        str_contains($srcStr, 'Production') => 'Production',
                        str_contains($srcStr, 'Charge') => 'Charge',
                        str_contains($srcStr, 'Transfer') => 'WarehouseTransfer',
                        str_contains($srcStr, 'Inventory') => 'Inventory',
                        str_contains($srcStr, 'Shipping') => 'Shipping',
                        default => class_basename($srcStr) ?: 'Manual',
                    };

                    $articles[] = [
                        'id' => $bId,
                        'warehouse_id' => $whIdInt,
                        'warehouse_name' => $wm['name'] ?? ('Chambre #' . $whIdInt),
                        'stockable_id' => $b->stockable_id ? (int) $b->stockable_id : null,
                        'stockable_type' => $artInfo['clean_type'],
                        'package_type_id' => $b->package_type_id ? (int) $b->package_type_id : null,
                        'stock_type' => $eval['stock_type'],
                        'stock_regime' => $eval['stock_regime'],
                        'client_id' => $wm['client_id'] ?? null,
                        'supplier_id' => $wm['supplier_id'] ?? null,
                        'client_name' => $wm['client_name'] ?? null,
                        'article_name' => $artName,
                        'clean_type' => $artInfo['clean_type'],
                        'clean_source' => $cleanSource,
                        'fish_family' => $artInfo['family_name'] !== '-' ? $artInfo['family_name'] : null,
                        'process' => $artInfo['process'] !== '-' ? $artInfo['process'] : null,
                        'date' => $b->date ? substr((string) $b->date, 0, 10) : null,
                        'initial_weight' => (float) $b->total_weight,
                        'remaining_weight' => $remW,
                        'exited_weight' => max(0.0, round((float) $b->total_weight - $remW, 2)),
                        'initial_boxes' => $bInitPkgs,
                        'remaining_boxes' => $bRemPkgs,
                        'package_type_name' => $pkgInfo['name'] ?? null,
                        'unit_price' => $eval['unit_price'],
                        'historical_unit_price' => $eval['historical_unit_price'],
                        'historical_valuation' => $eval['historical_valuation'],
                        'valuation_delta' => $eval['valuation_delta'],
                        'wap' => $eval['configured_wap'] ?? 0.0,
                        'configured_wap' => $eval['configured_wap'],
                        'wap_source' => $eval['wap_source'],
                        'wap_scope' => $eval['wap_scope'],
                        'wap_date_start' => $eval['wap_date_start'],
                        'wap_date_end' => $eval['wap_date_end'],
                        'total_price' => $eval['total_price'],
                        'has_sejour' => $eval['has_sejour'],
                        'sejour_status' => $eval['sejour_status'],
                        'sejour_daily_rate' => $eval['sejour_daily_rate'],
                        'sejour_service_fee' => $eval['sejour_service_fee'],
                        'sejour_weight_unit' => $eval['sejour_weight_unit'],
                        'sejour_days' => $eval['sejour_days'],
                        'sejour_amount' => $eval['sejour_amount'],
                        'is_depleted' => $remW <= 0 && $bRemPkgs <= 0,
                        'operations_count' => $bOpsCount,
                        'operations' => $includeOperations ? ($opsRowsByBalId[$bId] ?? []) : [],
                    ];
                }

                $speciesUnique = array_values(array_unique(array_filter($speciesNames)));
                $lotStatus = 'in_stock';
                if ($remainingW <= 0 && $remainingBoxes <= 0) {
                    $lotStatus = 'depleted';
                } elseif ($remainingW < $initialW || $exitedBoxes > 0) {
                    $lotStatus = 'partially_out';
                }

                $transformedLots[] = [
                    'lot_number' => $cleanLot,
                    'raw_lot' => $raw,
                    'first_date' => $row->first_date,
                    'last_date' => $row->last_date,
                    'age_days' => $ageDays,
                    'sejour_days' => $maxSejourDays,
                    'sejour_amount' => round($totalSejour, 2),
                    'stock_types' => array_values(array_unique($stockTypes)),
                    'partners' => array_values(array_unique($partners)),
                    'supplier_name' => $suppliersStr ?: '-',
                    'fishery_name' => $fisheriesStr ?: '-',
                    'origin_name' => $originsStr ?: '-',
                    'contained_types' => array_values(array_unique(array_filter(array_column($articles, 'clean_type')))),
                    'warehouses' => $warehouses,
                    'primary_warehouse' => $warehouses[0]['name'] ?? '-',
                    'initial_weight' => $initialW,
                    'remaining_weight' => $remainingW,
                    'exited_weight' => $exitedW,
                    'consumption_pct' => $pctConsumed,
                    'initial_boxes' => (float) $row->initial_boxes,
                    'remaining_boxes' => round($remainingBoxes, 2),
                    'exited_boxes' => round($exitedBoxes, 2),
                    'total_valuation' => round($totalValuation, 2),
                    'historical_valuation' => round($lotHistoricalValuation, 2),
                    'valuation_delta' => round($totalValuation - $lotHistoricalValuation, 2),
                    'avg_unit_price' => $remainingW > 0 ? round($totalValuation / $remainingW, 2) : 0,
                    'status' => $lotStatus,
                    'articles_count' => (int) $row->articles_count,
                    'species_list' => $speciesUnique,
                    'articles' => $articles,
                    'operations_count' => $opsCountSum,
                ];
            }

            // 4. Live Global KPIs summary (derived from single-pass lot groups + slim active balances)
            if ($search === '') {
                $summaryGroups = $allLotGroups;
            } else {
                $summaryGroups = DB::table('warehouse_balances')
                    ->where('warehouse_operation', 'stock_in')
                    ->whereNull('deleted_at')
                    ->whereNotNull('reception_tracking_number')
                    ->where('reception_tracking_number', '!=', '')
                    ->where('reception_tracking_number', '!=', '[]')
                    ->where('reception_tracking_number', '!=', '[""]')
                    ->when(!empty($effectiveWarehouseIds), fn ($q) => $q->whereIn('warehouse_id', $effectiveWarehouseIds))
                    ->when(!empty($stockableTypes), fn ($q) => $this->applyArticleTypesFilter($q, $stockableTypes))
                    ->when(!empty($dateFrom), fn ($q) => $q->where('date', '>=', $dateFrom))
                    ->when($dateToUpper !== null, fn ($q) => $q->where('date', '<=', $dateToUpper))
                    ->selectRaw('
                        reception_tracking_number,
                        ROUND(SUM(total_weight), 2) as initial_weight,
                        ROUND(SUM(remaining_weight), 2) as remaining_weight,
                        ROUND(SUM(package_count), 2) as initial_boxes
                    ')
                    ->groupBy('reception_tracking_number')
                    ->get();
            }

            $sumTotalLots = count($summaryGroups);
            $sumInStockLots = 0;
            $sumDepletedLots = 0;
            $sumInitWeight = 0.0;
            $sumRemWeight = 0.0;
            $sumInitBoxes = 0.0;
            foreach ($summaryGroups as $sg) {
                $sgRem = (float) $sg->remaining_weight;
                if ($sgRem > 0) {
                    $sumInStockLots++;
                } else {
                    $sumDepletedLots++;
                }
                $sumInitWeight += (float) $sg->initial_weight;
                $sumRemWeight += $sgRem;
                $sumInitBoxes += (float) $sg->initial_boxes;
            }

            $occupiedChambersCount = (int) DB::table('warehouse_balances')
                ->where('warehouse_operation', 'stock_in')
                ->whereNull('deleted_at')
                ->whereNotNull('reception_tracking_number')
                ->when(!empty($effectiveWarehouseIds), fn ($q) => $q->whereIn('warehouse_id', $effectiveWarehouseIds))
                ->when(!empty($stockableTypes), fn ($q) => $this->applyArticleTypesFilter($q, $stockableTypes))
                ->when(!empty($dateFrom), fn ($q) => $q->where('date', '>=', $dateFrom))
                ->when($dateToUpper !== null, fn ($q) => $q->where('date', '<=', $dateToUpper))
                ->distinct()
                ->count('warehouse_id');

            $summaryStats = (object) [
                'total_lots' => $sumTotalLots,
                'in_stock_lots' => $sumInStockLots,
                'depleted_lots' => $sumDepletedLots,
                'total_initial_weight' => round($sumInitWeight, 2),
                'total_remaining_weight' => round($sumRemWeight, 2),
                'total_initial_boxes' => round($sumInitBoxes, 2),
                'occupied_chambers' => $occupiedChambersCount,
            ];

            $activeSummaryBalances = DB::table('warehouse_balances')
                ->where('warehouse_operation', 'stock_in')
                ->whereNull('deleted_at')
                ->whereNotNull('reception_tracking_number')
                ->where('reception_tracking_number', '!=', '')
                ->where('reception_tracking_number', '!=', '[]')
                ->where('reception_tracking_number', '!=', '[""]')
                ->where('remaining_weight', '>', 0)
                ->when(!empty($effectiveWarehouseIds), fn ($q) => $q->whereIn('warehouse_id', $effectiveWarehouseIds))
                ->when(!empty($stockableTypes), fn ($q) => $this->applyArticleTypesFilter($q, $stockableTypes))
                ->when(!empty($dateFrom), fn ($q) => $q->where('date', '>=', $dateFrom))
                ->when($dateToUpper !== null, fn ($q) => $q->where('date', '<=', $dateToUpper))
                ->get(['id', 'warehouse_id', 'stockable_type', 'stockable_id', 'date', 'total_weight', 'remaining_weight', 'package_count', 'unit_price', 'total_price']);

            $activeOutBoxesByBalId = [];
            $activeBalIds = $activeSummaryBalances->pluck('id')->all();
            if (!empty($activeBalIds)) {
                $chunkSize = DB::connection()->getDriverName() === 'sqlite' ? 500 : 5000;
                foreach (array_chunk($activeBalIds, $chunkSize) as $balIdChunk) {
                    $outBoxRows = DB::table('warehouse_balance_operations')
                        ->whereIn('warehouse_balance_id', $balIdChunk)
                        ->whereNull('deleted_at')
                        ->groupBy('warehouse_balance_id')
                        ->selectRaw('warehouse_balance_id, COALESCE(SUM(package_count), 0) as out_pkgs')
                        ->get();
                    foreach ($outBoxRows as $obr) {
                        $activeOutBoxesByBalId[(int) $obr->warehouse_balance_id] = (float) $obr->out_pkgs;
                    }
                }
            }

            $companyWeight = 0.0;
            $thirdPartyWeight = 0.0;
            $companyValuation = 0.0;
            $thirdPartyValuation = 0.0;
            $companyHistValuation = 0.0;
            $thirdPartyHistValuation = 0.0;
            $companySejour = 0.0;
            $clientSejour = 0.0;
            $wapConfiguredWeight = 0.0;
            $totalRemainingBoxes = 0.0;
            $stayDaysSum = 0.0;
            $stayCount = 0;

            foreach ($activeSummaryBalances as $ab) {
                $abId = (int) $ab->id;
                $totalRemainingBoxes += max(0.0, (float) ($ab->package_count ?? 0) - ($activeOutBoxesByBalId[$abId] ?? 0.0));

                $wm = $warehousesMeta[(int) $ab->warehouse_id] ?? null;
                if (!$wm) {
                    continue;
                }
                $eval = $valService->evaluateRowWithContext($ab, $wm, $ctx);
                $remW = (float) $ab->remaining_weight;
                $stayDaysSum += $eval['storage_age_days'];
                $stayCount++;

                if ($eval['is_company_stock']) {
                    $companyWeight += $remW;
                    $companyValuation += $eval['total_price'];
                    $companyHistValuation += $eval['historical_valuation'];
                    $companySejour += $eval['sejour_amount'];
                    if ($eval['is_wap_configured']) {
                        $wapConfiguredWeight += $remW;
                    }
                } elseif ($eval['stock_type'] === Warehouse::STOCK_TYPE_THIRD_PARTY) {
                    $thirdPartyWeight += $remW;
                    $thirdPartyValuation += $eval['total_price'];
                    $thirdPartyHistValuation += $eval['historical_valuation'];
                    $clientSejour += $eval['sejour_amount'];
                }
            }

            $totalValuationSum = $companyValuation + $thirdPartyValuation;
            $totalHistValuationSum = $companyHistValuation + $thirdPartyHistValuation;
            $wapConfiguredPct = $companyWeight > 0 ? round(($wapConfiguredWeight / $companyWeight) * 100, 1) : 0.0;
            $historicalFallbackPct = $companyWeight > 0 ? round(100 - $wapConfiguredPct, 1) : 0.0;

            return [
                'date' => $refDateStr,
                'valuation_mode' => $valuationMode,
                'summary' => [
                    'total_lots' => (int) ($summaryStats->total_lots ?? 0),
                    'in_stock_lots' => (int) ($summaryStats->in_stock_lots ?? 0),
                    'depleted_lots' => (int) ($summaryStats->depleted_lots ?? 0),
                    'total_initial_weight' => (float) ($summaryStats->total_initial_weight ?? 0),
                    'total_remaining_weight' => (float) ($summaryStats->total_remaining_weight ?? 0),
                    'total_exited_weight' => max(0, round(((float) ($summaryStats->total_initial_weight ?? 0)) - ((float) ($summaryStats->total_remaining_weight ?? 0)), 2)),
                    'total_initial_boxes' => (float) ($summaryStats->total_initial_boxes ?? 0),
                    'total_remaining_boxes' => round($totalRemainingBoxes, 2),
                    'total_valuation' => round($totalValuationSum, 2),
                    'historical_valuation' => round($totalHistValuationSum, 2),
                    'valuation_delta' => round($totalValuationSum - $totalHistValuationSum, 2),
                    'occupied_chambers' => (int) ($summaryStats->occupied_chambers ?? 0),
                    'company_weight' => round($companyWeight, 2),
                    'third_party_weight' => round($thirdPartyWeight, 2),
                    'company_valuation' => round($companyValuation, 2),
                    'company_historical_valuation' => round($companyHistValuation, 2),
                    'third_party_valuation' => round($thirdPartyValuation, 2),
                    'client_valuation' => round($thirdPartyValuation, 2),
                    'company_sejour_amount' => round($companySejour, 2),
                    'client_sejour_amount' => round($clientSejour, 2),
                    'total_sejour_amount' => round($companySejour + $clientSejour, 2),
                    'avg_stay_days' => $stayCount > 0 ? round($stayDaysSum / $stayCount, 1) : 0.0,
                    'wap_configured_pct' => $wapConfiguredPct,
                    'historical_fallback_pct' => $historicalFallbackPct,
                ],
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalLots,
                    'last_page' => (int) ceil($totalLots / max(1, $perPage)),
                ],
                'lots' => $transformedLots,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Complete Pedigree & Chronological Traceability Timeline for a specific Lot.
     */
    public function lotTraceability(Request $request, $lotNumber)
    {
        $decodedParam = urldecode($lotNumber);
        $cleanParam = self::cleanLotNumber($decodedParam);

        // Break down any comma-separated tokens
        $tokens = array_filter(array_map('trim', explode(',', str_replace(['[', ']', '"', "'"], '', $decodedParam))));
        if (empty($tokens)) {
            $tokens = [$cleanParam];
        }

        $balances = WarehouseBalance::with([
                'stockable' => function ($morphTo) {
                    $morphTo->morphWith([
                        \App\Models\FishType::class => ['fish_family', 'fish_process_type'],
                    ]);
                },
                'warehouse.category',
                'packageType',
                'operations' => fn($q) => $q->orderBy('date', 'asc'),
            ])
            ->where(function ($q) use ($decodedParam, $tokens) {
                $q->where('reception_tracking_number', $decodedParam);
                foreach ($tokens as $tok) {
                    $q->orWhere('reception_tracking_number', 'like', '%"' . $tok . '"%')
                      ->orWhere('reception_tracking_number', 'like', '%' . $tok . '%');
                }
            })
            ->whereHas('warehouse', fn ($q) => $q->merchandise())
            ->where('warehouse_operation', 'stock_in')
            ->whereNull('deleted_at')
            ->orderBy('date', 'asc')
            ->get();

        if ($balances->isEmpty()) {
            return response()->json([
                'message' => 'Numéro de suivi de réception non trouvé',
                'lot_number' => $cleanParam,
                'timeline' => [],
                'articles' => [],
            ], 404);
        }

        $firstBalance = $balances->first();
        $totalInitWeight = (float) $balances->sum('total_weight');
        $totalRemWeight = (float) $balances->sum('remaining_weight');
        $totalExitedWeight = max(0, round($totalInitWeight - $totalRemWeight, 2));
        $totalInitBoxes = (float) $balances->sum('package_count');

        $suppliers = $balances->pluck('supplier_name')->filter()->unique()->values()->all();
        $fisheries = $balances->pluck('fishery_name')->filter()->unique()->values()->all();
        $origins = $balances->pluck('origin_name')->filter()->unique()->values()->all();
        $chambers = $balances->map(fn($b) => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id))->unique()->values()->all();

        $firstDate = $balances->min('date');
        $ageDays = $firstDate ? (int) round(Carbon::parse($firstDate)->diffInDays(now())) : 0;

        $timeline = [];

        // 1. INFLOW EVENTS
        foreach ($balances as $b) {
            $sourceType = class_basename($b->source_type);
            $eventAction = match ($sourceType) {
                'DetailCharge' => 'inflow_charge',
                'DetailProduction' => 'inflow_production',
                'WarehouseTransfer', 'DetailWarehouseTransfer' => 'inflow_transfer',
                'DetailInventory', 'Inventory' => 'inflow_inventory',
                default => 'inflow_default',
            };
            $eventTitle = match ($sourceType) {
                'DetailCharge' => 'Entrée Réception / Charge #' . $b->source_id,
                'DetailProduction' => 'Entrée Production #' . $b->source_id,
                'WarehouseTransfer', 'DetailWarehouseTransfer' => 'Entrée Transfert Inter-Chambres #' . $b->source_id,
                'DetailInventory', 'Inventory' => 'Entrée Calibrage Inventaire #' . $b->source_id,
                default => 'Entrée en Stock #' . $b->id,
            };

            $timeline[] = [
                'type' => 'inflow',
                'event_action' => $eventAction,
                'icon' => 'mdi-arrow-down-bold-circle',
                'color' => '#00897B',
                'date' => $b->date ? $b->date->format('Y-m-d') : null,
                'title' => $eventTitle,
                'source_type' => $sourceType,
                'source_id' => $b->source_id ?: $b->id,
                'warehouse' => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id),
                'partner' => implode(' • ', array_filter([$b->supplier_name, $b->fishery_name, $b->origin_name])) ?: (($sourceType === 'DetailInventory' || $sourceType === 'Inventory') ? 'Inventaire' : 'Usine'),
                'article' => $b->article_name,
                'clean_type' => $b->clean_stockable_type,
                'stockable_id' => $b->stockable_id,
                'weight' => (float) $b->total_weight,
                'boxes' => (float) $b->package_count,
                'unit_price' => (float) $b->unit_price,
                'total_price' => (float) $b->total_price,
                'is_inflow' => true,
            ];
        }

        // 2. OUTFLOW EVENTS
        foreach ($balances as $b) {
            foreach ($b->operations as $op) {
                $opSrc = class_basename($op->source_type);
                $isTransfer = str_contains($opSrc, 'Transfer');
                $isProduction = str_contains($opSrc, 'Production');
                $isShipping = str_contains($opSrc, 'Shipping');
                $isReset = str_contains($opSrc, 'Reset');

                $opAction = match (true) {
                    $isShipping => 'outflow_shipping',
                    $isProduction => 'outflow_production',
                    $isTransfer => 'outflow_transfer',
                    $isReset => 'outflow_reset',
                    default => 'outflow_default',
                };

                $opTitle = match (true) {
                    $isShipping => 'Expédition / Vente Client #' . $op->source_id,
                    $isProduction => 'Consommation Atelier Production #' . $op->source_id,
                    $isTransfer => 'Transfert Sortant Chambre #' . $op->source_id,
                    $isReset => 'Ajustement Réinitialisation Stock',
                    default => 'Sortie de Stock #' . $op->id,
                };

                $timeline[] = [
                    'type' => $isTransfer ? 'transfer' : ($isReset ? 'calibration' : 'outflow'),
                    'event_action' => $opAction,
                    'icon' => $isTransfer ? 'mdi-swap-horizontal-bold' : ($isReset ? 'mdi-scale-balance' : 'mdi-arrow-up-bold-circle'),
                    'color' => $isTransfer ? '#F9A825' : ($isReset ? '#6D4C41' : '#D32F2F'),
                    'date' => $op->date ? $op->date->format('Y-m-d') : null,
                    'title' => $opTitle,
                    'source_type' => $opSrc,
                    'source_id' => $op->source_id ?: $op->id,
                    'warehouse' => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id),
                    'partner' => $op->client_name ?: ($isProduction ? 'Atelier de Traitement' : 'Sortie'),
                    'article' => $b->article_name,
                    'clean_type' => $b->clean_stockable_type,
                    'stockable_id' => $b->stockable_id,
                    'weight' => (float) $op->weight,
                    'boxes' => (float) $op->package_count,
                    'unit_price' => (float) $op->unit_price,
                    'total_price' => (float) $op->total_price,
                    'is_inflow' => false,
                ];
            }
        }

        usort($timeline, function ($a, $b) {
            return strcmp($a['date'] ?? '', $b['date'] ?? '');
        });

        $status = 'in_stock';
        if ($totalRemWeight <= 0) {
            $status = 'depleted';
        } elseif ($totalRemWeight < $totalInitWeight) {
            $status = 'partially_out';
        }

        $articles = $balances->map(function ($b) {
            $wap = (float) $b->wap;
            $effP = (float) $b->effective_total_price ?: round((float) ($b->unit_price ?? 0) * (float) $b->remaining_weight, 2);
            $outPkgs = (float) $b->operations->sum('package_count');
            return [
                'id' => $b->id,
                'article_name' => $b->article_name,
                'clean_type' => $b->clean_stockable_type,
                'warehouse_name' => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id),
                'initial_weight' => (float) $b->total_weight,
                'remaining_weight' => (float) $b->remaining_weight,
                'exited_weight' => max(0, round((float) $b->total_weight - (float) $b->remaining_weight, 2)),
                'initial_boxes' => (float) $b->package_count,
                'remaining_boxes' => max(0, (float) $b->package_count - $outPkgs),
                'wap' => $wap,
                'total_price' => $effP,
                'unit_price' => (float) $b->unit_price,
            ];
        })->values();

        return response()->json([
            'lot_number' => $cleanParam,
            'raw_lot' => $firstBalance->reception_tracking_number,
            'status' => $status,
            'summary' => [
                'first_date' => $firstDate ? Carbon::parse($firstDate)->format('Y-m-d') : null,
                'age_days' => $ageDays,
                'initial_weight' => $totalInitWeight,
                'remaining_weight' => $totalRemWeight,
                'exited_weight' => $totalExitedWeight,
                'consumption_pct' => $totalInitWeight > 0 ? round(($totalExitedWeight / $totalInitWeight) * 100, 1) : 0,
                'initial_boxes' => $totalInitBoxes,
                'remaining_boxes' => round($articles->sum('remaining_boxes'), 2),
                'total_valuation' => round($articles->sum('total_price'), 2),
                'suppliers' => $suppliers,
                'fisheries' => $fisheries,
                'origins' => $origins,
                'chambers' => $chambers,
            ],
            'timeline' => $timeline,
            'articles' => $articles,
        ]);
    }

    /**
     * Traceability Lots: Returns reception tracking numbers filtered by article types (FishType, GuanoType, PackageType).
     * Used by the Traceability & Chronological Tracking view.
     */
    public function traceabilityLots(Request $request)
    {
        $stockableTypes = $request->input('stockable_types', []);
        if (is_string($stockableTypes)) {
            $stockableTypes = array_filter(explode(',', $stockableTypes));
        }
        $warehouseIds = $request->input('warehouse_ids', []);
        if (is_string($warehouseIds)) {
            $warehouseIds = array_filter(explode(',', $warehouseIds));
        }
        $search = trim($request->input('search', ''));
        $status = $request->input('status', 'all'); // 'all', 'in_stock', 'depleted'

        $merchWhIds = Warehouse::merchandise()->pluck('id')->all();

        $query = DB::table('warehouse_balances')
            ->whereIn('warehouse_id', !empty($merchWhIds) ? $merchWhIds : [-1])
            ->where('warehouse_operation', 'stock_in')
            ->whereNull('deleted_at')
            ->whereNotNull('reception_tracking_number')
            ->where('reception_tracking_number', '!=', '')
            ->where('reception_tracking_number', '!=', '[]')
            ->where('reception_tracking_number', '!=', '[""]');

        if (!empty($warehouseIds)) {
            $query->whereIn('warehouse_id', $warehouseIds);
        }

        if (!empty($stockableTypes)) {
            $query->where(function ($q) use ($stockableTypes) {
                foreach ($stockableTypes as $st) {
                    $q->orWhere('stockable_type', 'like', "%{$st}%");
                }
            });
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('reception_tracking_number', 'like', "%{$search}%")
                  ->orWhere('supplier_name', 'like', "%{$search}%")
                  ->orWhere('fishery_name', 'like', "%{$search}%");
            });
        }

        $gcSuppliers = self::groupConcat('supplier_name', ', ');
        $gcStockTypes = self::groupConcat('stockable_type', ', ');

        $query->selectRaw("
            reception_tracking_number,
            COUNT(*) as articles_count,
            MIN(date) as first_date,
            MAX(date) as last_date,
            ROUND(SUM(total_weight), 2) as initial_weight,
            ROUND(SUM(remaining_weight), 2) as remaining_weight,
            ROUND(SUM(package_count), 2) as initial_boxes,
            {$gcSuppliers} as suppliers,
            {$gcStockTypes} as stockable_types_raw,
            SUM(CASE WHEN remaining_weight > 0 THEN 1 ELSE 0 END) as active_sub_count
        ")->groupBy('reception_tracking_number');

        if ($status === 'in_stock') {
            $query->havingRaw('remaining_weight > 0 OR (initial_boxes > 0 AND active_sub_count > 0)');
        } elseif ($status === 'depleted') {
            $query->havingRaw('remaining_weight <= 0 AND active_sub_count = 0');
        } elseif ($status === 'partially_out') {
            $query->havingRaw('remaining_weight > 0 AND remaining_weight < initial_weight');
        }

        $lots = $query->orderByDesc('first_date')->limit(350)->get();

        $result = $lots->map(function ($l) {
            $cleanLot = self::cleanLotNumber($l->reception_tracking_number);
            $types = [];
            if (str_contains($l->stockable_types_raw, 'FishType')) $types[] = 'FishType';
            if (str_contains($l->stockable_types_raw, 'GuanoType')) $types[] = 'GuanoType';
            if (str_contains($l->stockable_types_raw, 'PackageType')) $types[] = 'PackageType';

            $st = 'in_stock';
            if ($l->remaining_weight <= 0 && $l->active_sub_count == 0) {
                $st = 'depleted';
            } elseif ($l->remaining_weight < $l->initial_weight) {
                $st = 'partially_out';
            }

            return [
                'lot_number' => $cleanLot,
                'raw_lot' => $l->reception_tracking_number,
                'first_date' => $l->first_date,
                'supplier_name' => $l->suppliers ?: '-',
                'initial_weight' => (float) $l->initial_weight,
                'remaining_weight' => (float) $l->remaining_weight,
                'initial_boxes' => (float) $l->initial_boxes,
                'articles_count' => (int) $l->articles_count,
                'types' => $types,
                'status' => $st,
            ];
        });

        return response()->json(['lots' => $result]);
    }

    /**
     * Search Entrance Vouchers (Stage 1 of Chronological Traceability)
     * Finds distinct Stock IN entrance vouchers (Charges, Productions, Inventories)
     * containing the requested reception tracking number(s).
     */
    public function searchTraceabilityVouchers(Request $request)
    {
        $rawInput = $request->input('tracking_numbers', '');
        if (is_array($rawInput)) {
            $tokens = $rawInput;
        } else {
            $tokens = array_filter(array_map('trim', explode(',', str_replace(['[', ']', '"', "'"], '', (string) $rawInput))));
        }
        $tokens = array_values(array_unique(array_filter($tokens)));

        $statusFilter = $request->input('status', 'all'); // 'all', 'in_stock', 'depleted', 'partially_out'
        $dateFrom = $request->input('date_from') ? substr((string) $request->input('date_from'), 0, 10) : null;
        $dateTo = $request->input('date_to') ? substr((string) $request->input('date_to'), 0, 10) : null;

        $payload = WarehouseCacheService::remember('traceability_vouchers', [
            'tokens' => $tokens,
            'status' => $statusFilter,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ], function () use ($tokens, $statusFilter, $dateFrom, $dateTo) {
            $valService = $this->valuation();
            $warehousesMeta = $valService->loadWarehousesMeta();
            $catalog = $valService->loadStockableCatalog();
            $merchWhIds = array_keys($warehousesMeta);

            $query = DB::table('warehouse_balances')
                ->whereIn('warehouse_id', !empty($merchWhIds) ? $merchWhIds : [-1])
                ->where('warehouse_operation', 'stock_in')
                ->whereNull('deleted_at');

            if (!empty($tokens)) {
                $query->where(function ($q) use ($tokens) {
                    foreach ($tokens as $tok) {
                        $cleaned = self::cleanLotNumber($tok);
                        $q->orWhere('reception_tracking_number', $tok)
                          ->orWhere('reception_tracking_number', $cleaned)
                          ->orWhere('reception_tracking_number', 'like', '%"' . $tok . '"%')
                          ->orWhere('reception_tracking_number', 'like', '%"' . $cleaned . '"%')
                          ->orWhere('reception_tracking_number', 'like', '%' . $tok . '%')
                          ->orWhere('reception_tracking_number', 'like', '%' . $cleaned . '%');
                    }
                });
            } else {
                $query->whereNotNull('reception_tracking_number')
                      ->where('reception_tracking_number', '!=', '')
                      ->where('reception_tracking_number', '!=', '[]')
                      ->where('reception_tracking_number', '!=', '[""]');
            }

            $dateToUpper = !empty($dateTo) ? $valService->dateUpperBound($dateTo) : null;
            if (!empty($dateFrom)) {
                $query->where('date', '>=', $dateFrom);
            }
            if ($dateToUpper !== null) {
                $query->where('date', '<=', $dateToUpper);
            }

            $balances = $query->orderBy('date', 'desc')
                ->limit(600)
                ->get([
                    'id', 'warehouse_id', 'stockable_type', 'stockable_id',
                    'reception_tracking_number', 'date', 'total_weight', 'remaining_weight',
                    'package_count', 'supplier_name', 'fishery_name', 'origin_name',
                    'source_type', 'source_id',
                ]);

            if ($balances->isEmpty()) {
                return [
                    'vouchers' => [],
                    'total_vouchers' => 0,
                    'tokens' => $tokens,
                ];
            }

            // Slim parent lookups using single-pass DB::table joins
            $detailChargeIds = [];
            $detailProductionPackageIds = [];
            $detailProductionIds = [];
            $detailInventoryIds = [];
            $detailTransferIds = [];

            foreach ($balances as $b) {
                $src = (string) ($b->source_type ?? '');
                $sid = (int) ($b->source_id ?? 0);
                if (!$sid) {
                    continue;
                }
                if (str_contains($src, 'DetailCharge')) {
                    $detailChargeIds[$sid] = true;
                } elseif (str_contains($src, 'DetailProductionPackage')) {
                    $detailProductionPackageIds[$sid] = true;
                } elseif (str_contains($src, 'DetailProduction')) {
                    $detailProductionIds[$sid] = true;
                } elseif (str_contains($src, 'Inventory')) {
                    $detailInventoryIds[$sid] = true;
                } elseif (str_contains($src, 'Transfer')) {
                    $detailTransferIds[$sid] = true;
                }
            }

            $detailCharges = empty($detailChargeIds) ? [] : DB::table('detail_charges as dc')
                ->leftJoin('charges as c', 'c.id', '=', 'dc.charge_id')
                ->leftJoin('suppliers as s', 's.id', '=', 'c.supplier_id')
                ->whereIn('dc.id', array_keys($detailChargeIds))
                ->get(['dc.id', 'dc.charge_id', 's.name as supplier_name'])
                ->keyBy('id')
                ->all();

            $detailProductionPackages = empty($detailProductionPackageIds) ? [] : DB::table('detail_production_packages as dpp')
                ->whereIn('dpp.id', array_keys($detailProductionPackageIds))
                ->get(['dpp.id', 'dpp.production_id'])
                ->keyBy('id')
                ->all();

            $detailProductions = empty($detailProductionIds) ? [] : DB::table('detail_productions as dp')
                ->whereIn('dp.id', array_keys($detailProductionIds))
                ->get(['dp.id', 'dp.production_id'])
                ->keyBy('id')
                ->all();

            $detailInventories = empty($detailInventoryIds) ? [] : DB::table('detail_inventories as di')
                ->whereIn('di.id', array_keys($detailInventoryIds))
                ->get(['di.id', 'di.inventory_id'])
                ->keyBy('id')
                ->all();

            $detailTransfers = empty($detailTransferIds) ? [] : DB::table('detail_warehouse_transfers as dt')
                ->leftJoin('warehouse_transfers as wt', 'wt.id', '=', 'dt.warehouse_transfer_id')
                ->whereIn('dt.id', array_keys($detailTransferIds))
                ->get(['dt.id', 'dt.warehouse_transfer_id', 'wt.transfer_tracking_number'])
                ->keyBy('id')
                ->all();

            $vouchers = [];

            foreach ($balances as $b) {
                $src = (string) ($b->source_type ?? '');
                $sid = (int) ($b->source_id ?? 0);
                $parentId = $sid;
                $voucherType = 'Stock';
                $voucherNumber = $sid ?: $b->id;
                $dateStr = $b->date ? substr((string) $b->date, 0, 10) : 'Sans date';
                $supplier = $b->supplier_name ?: 'N/A';
                $fishery = $b->fishery_name ?: '';
                $boat = $b->origin_name ?: '';

                if (str_contains($src, 'DetailCharge')) {
                    $dc = $detailCharges[$sid] ?? null;
                    $parentId = $dc ? (int) ($dc->charge_id ?? $sid) : $sid;
                    $voucherType = 'Charge';
                    $voucherNumber = $parentId;
                    if ($dc && !empty($dc->supplier_name)) {
                        $supplier = $dc->supplier_name;
                    }
                    $key = "charge_{$parentId}_{$dateStr}";
                } elseif (str_contains($src, 'DetailProductionPackage')) {
                    $dpp = $detailProductionPackages[$sid] ?? null;
                    $parentId = $dpp ? (int) ($dpp->production_id ?? $sid) : $sid;
                    $voucherType = 'Production';
                    $voucherNumber = $parentId;
                    $key = "production_{$parentId}_{$dateStr}";
                } elseif (str_contains($src, 'DetailProduction')) {
                    $dp = $detailProductions[$sid] ?? null;
                    $parentId = $dp ? (int) ($dp->production_id ?? $sid) : $sid;
                    $voucherType = 'Production';
                    $voucherNumber = $parentId;
                    $key = "production_{$parentId}_{$dateStr}";
                } elseif (str_contains($src, 'Inventory')) {
                    $di = $detailInventories[$sid] ?? null;
                    $parentId = $di ? (int) ($di->inventory_id ?? $sid) : $sid;
                    $voucherType = 'Inventory';
                    $voucherNumber = $parentId;
                    $supplier = 'Inventaire / Calibrage';
                    $key = "inventory_{$parentId}_{$dateStr}";
                } elseif (str_contains($src, 'Transfer')) {
                    $dt = $detailTransfers[$sid] ?? null;
                    $parentId = $dt ? (int) ($dt->warehouse_transfer_id ?? $sid) : $sid;
                    $voucherType = 'Transfer';
                    $voucherNumber = $dt?->transfer_tracking_number ?: $parentId;
                    $supplier = 'Transfert Inter-Chambres';
                    $key = "transfer_{$parentId}_{$dateStr}";
                } else {
                    $srcBase = class_basename($src);
                    $voucherType = $srcBase;
                    $key = "{$srcBase}_{$parentId}_{$dateStr}";
                }

                if (!isset($vouchers[$key])) {
                    $vouchers[$key] = [
                        'key' => $key,
                        'source_type' => $b->source_type,
                        'voucher_type' => $voucherType,
                        'voucher_id' => $parentId,
                        'parent_id' => $parentId,
                        'voucher_number' => (string) $voucherNumber,
                        'date' => $dateStr,
                        'supplier_name' => $supplier,
                        'fishery_name' => $fishery,
                        'boat_name' => $boat,
                        'total_weight' => 0.0,
                        'remaining_weight' => 0.0,
                        'total_boxes' => 0.0,
                        'remaining_boxes' => 0.0,
                        'articles_map' => [],
                        'balance_ids' => [],
                        'tracking_numbers' => [],
                        'chambers' => [],
                    ];
                }

                $vouchers[$key]['total_weight'] += (float) $b->total_weight;
                $vouchers[$key]['remaining_weight'] += (float) $b->remaining_weight;
                $vouchers[$key]['total_boxes'] += (float) $b->package_count;
                $vouchers[$key]['balance_ids'][] = (int) $b->id;

                $lotStr = self::cleanLotNumber($b->reception_tracking_number);
                if ($lotStr && !in_array($lotStr, $vouchers[$key]['tracking_numbers'], true)) {
                    $vouchers[$key]['tracking_numbers'][] = $lotStr;
                }

                $whMeta = $warehousesMeta[(int) $b->warehouse_id] ?? null;
                $chamberName = $whMeta['name'] ?? ('Chambre #' . $b->warehouse_id);
                if ($chamberName && !in_array($chamberName, $vouchers[$key]['chambers'], true)) {
                    $vouchers[$key]['chambers'][] = $chamberName;
                }

                $artInfo = $valService->resolveStockableInfo((string) $b->stockable_type, (int) $b->stockable_id, $catalog);
                $artName = $artInfo['name'] ?: ('Article #' . $b->stockable_id);
                if (!isset($vouchers[$key]['articles_map'][$artName])) {
                    $vouchers[$key]['articles_map'][$artName] = [
                        'name' => $artName,
                        'type' => $artInfo['clean_type'],
                        'count' => 0,
                        'weight' => 0.0,
                        'remaining' => 0.0,
                    ];
                }
                $vouchers[$key]['articles_map'][$artName]['count']++;
                $vouchers[$key]['articles_map'][$artName]['weight'] += (float) $b->total_weight;
                $vouchers[$key]['articles_map'][$artName]['remaining'] += (float) $b->remaining_weight;
            }

            $finalVouchers = [];
            foreach ($vouchers as $v) {
                $tot = round($v['total_weight'], 2);
                $rem = round($v['remaining_weight'], 2);
                $exited = max(0.0, round($tot - $rem, 2));

                $st = 'in_stock';
                if ($rem <= 0) {
                    $st = 'depleted';
                } elseif ($rem < $tot) {
                    $st = 'partially_out';
                }

                if ($statusFilter !== 'all' && $statusFilter !== $st) {
                    continue;
                }

                $v['total_weight'] = $tot;
                $v['remaining_weight'] = $rem;
                $v['exited_weight'] = $exited;
                $v['total_boxes'] = round($v['total_boxes'], 2);
                $v['status'] = $st;
                $v['consumption_pct'] = $tot > 0 ? round(($exited / $tot) * 100, 1) : 0;
                $v['articles_count'] = count($v['articles_map']);
                $v['articles_preview'] = array_values(array_map(fn ($a) => $a['name'], $v['articles_map']));
                $v['article_types'] = array_values(array_unique(array_map(fn ($a) => $a['type'], $v['articles_map'])));
                unset($v['articles_map']);

                $finalVouchers[] = $v;
            }

            usort($finalVouchers, fn ($a, $b) => strcmp($b['date'], $a['date']));

            return [
                'vouchers' => $finalVouchers,
                'total_vouchers' => count($finalVouchers),
                'tokens' => $tokens,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Voucher Articles (Stage 2 of Chronological Traceability)
     * Returns individual article breakdown for a selected voucher's balances.
     */
    public function traceabilityVoucherArticles(Request $request)
    {
        $balanceIds = $request->input('balance_ids', []);
        if (is_string($balanceIds)) {
            $balanceIds = array_filter(explode(',', $balanceIds));
        }

        if (empty($balanceIds)) {
            return response()->json(['articles' => []]);
        }

        $balances = WarehouseBalance::with([
                'stockable' => function ($morphTo) {
                    $morphTo->morphWith([
                        \App\Models\FishType::class => ['fish_family', 'fish_process_type'],
                    ]);
                },
                'warehouse.category',
                'packageType',
                'operations',
            ])
            ->whereIn('id', $balanceIds)
            ->whereHas('warehouse', fn ($q) => $q->merchandise())
            ->where('warehouse_operation', 'stock_in')
            ->whereNull('deleted_at')
            ->orderBy('id', 'asc')
            ->get();

        $articles = $balances->map(function ($b) {
            $outPkgs = (float) $b->operations->sum('package_count');
            $effP = (float) $b->effective_total_price ?: round((float) ($b->unit_price ?? 0) * (float) $b->remaining_weight, 2);
            $totW = (float) $b->total_weight;
            $remW = (float) $b->remaining_weight;
            $exitedW = max(0, round($totW - $remW, 2));

            $st = 'in_stock';
            if ($remW <= 0) {
                $st = 'depleted';
            } elseif ($remW < $totW) {
                $st = 'partially_out';
            }

            return [
                'id' => $b->id,
                'article_name' => $b->article_name,
                'clean_type' => $b->clean_stockable_type,
                'stockable_id' => $b->stockable_id,
                'reception_tracking_number' => self::cleanLotNumber($b->reception_tracking_number),
                'warehouse_id' => $b->warehouse_id,
                'warehouse_name' => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id),
                'date' => $b->date ? $b->date->format('Y-m-d') : null,
                'initial_weight' => $totW,
                'remaining_weight' => $remW,
                'exited_weight' => $exitedW,
                'initial_boxes' => (float) $b->package_count,
                'remaining_boxes' => max(0, round((float) $b->package_count - $outPkgs, 2)),
                'unit_price' => (float) $b->unit_price,
                'wap' => (float) $b->wap,
                'total_price' => $effP,
                'status' => $st,
                'supplier_name' => $b->supplier_name,
            ];
        })->values();

        return response()->json(['articles' => $articles]);
    }

    /**
     * Pedigree & Chronological Timeline for Selected Articles (Stage 3)
     */
    public function traceabilityPedigreeTimeline(Request $request)
    {
        $balanceIds = $request->input('balance_ids', []);
        if (is_string($balanceIds)) {
            $balanceIds = array_filter(explode(',', $balanceIds));
        }

        if (empty($balanceIds)) {
            return response()->json([
                'timeline' => [],
                'summary' => null,
            ], 400);
        }

        $balances = WarehouseBalance::with([
                'stockable' => function ($morphTo) {
                    $morphTo->morphWith([
                        \App\Models\FishType::class => ['fish_family', 'fish_process_type'],
                    ]);
                },
                'warehouse.category',
                'packageType',
                'operations' => fn($q) => $q->orderBy('date', 'asc'),
            ])
            ->whereIn('id', $balanceIds)
            ->whereHas('warehouse', fn ($q) => $q->merchandise())
            ->where('warehouse_operation', 'stock_in')
            ->whereNull('deleted_at')
            ->orderBy('date', 'asc')
            ->get();

        if ($balances->isEmpty()) {
            return response()->json([
                'timeline' => [],
                'summary' => null,
            ], 404);
        }

        $totalInitWeight = (float) $balances->sum('total_weight');
        $totalRemWeight = (float) $balances->sum('remaining_weight');
        $totalExitedWeight = max(0, round($totalInitWeight - $totalRemWeight, 2));
        $totalInitBoxes = (float) $balances->sum('package_count');

        $suppliers = $balances->pluck('supplier_name')->filter()->unique()->values()->all();
        $fisheries = $balances->pluck('fishery_name')->filter()->unique()->values()->all();
        $origins = $balances->pluck('origin_name')->filter()->unique()->values()->all();
        $chambers = $balances->map(fn($b) => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id))->unique()->values()->all();
        $trackingNumbers = $balances->map(fn($b) => self::cleanLotNumber($b->reception_tracking_number))->filter()->unique()->values()->all();

        $firstDate = $balances->min('date');
        $lastDate = $balances->max('date');
        $ageDays = $firstDate ? (int) round(Carbon::parse($firstDate)->diffInDays(now())) : 0;

        $timeline = [];

        // 1. Inflow Events
        foreach ($balances as $b) {
            $sourceType = class_basename($b->source_type);
            $eventAction = match ($sourceType) {
                'DetailCharge' => 'inflow_charge',
                'DetailProduction' => 'inflow_production',
                'WarehouseTransfer', 'DetailWarehouseTransfer' => 'inflow_transfer',
                'DetailInventory', 'Inventory' => 'inflow_inventory',
                default => 'inflow_default',
            };
            $eventTitle = match ($sourceType) {
                'DetailCharge' => 'Entrée Réception / Charge #' . $b->source_id,
                'DetailProduction' => 'Entrée Production #' . $b->source_id,
                'WarehouseTransfer', 'DetailWarehouseTransfer' => 'Entrée Transfert Inter-Chambres #' . $b->source_id,
                'DetailInventory', 'Inventory' => 'Entrée Calibrage Inventaire #' . $b->source_id,
                default => 'Entrée en Stock #' . $b->id,
            };

            $timeline[] = [
                'event_id' => 'in_' . $b->id,
                'type' => 'inflow',
                'event_action' => $eventAction,
                'icon' => 'mdi-arrow-down-bold-circle',
                'color' => '#00897B',
                'date' => $b->date ? $b->date->format('Y-m-d') : null,
                'title' => $eventTitle,
                'source_type' => $sourceType,
                'source_id' => $b->source_id ?: $b->id,
                'warehouse' => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id),
                'partner' => implode(' • ', array_filter([$b->supplier_name, $b->fishery_name, $b->origin_name])) ?: (($sourceType === 'DetailInventory' || $sourceType === 'Inventory') ? 'Inventaire' : 'Usine'),
                'article' => $b->article_name,
                'clean_type' => $b->clean_stockable_type,
                'stockable_id' => $b->stockable_id,
                'lot_number' => self::cleanLotNumber($b->reception_tracking_number),
                'weight' => (float) $b->total_weight,
                'boxes' => (float) $b->package_count,
                'unit_price' => (float) $b->unit_price,
                'total_price' => (float) $b->total_price,
                'is_inflow' => true,
            ];
        }

        // 2. Outflow / Movements
        $allClients = [];
        foreach ($balances as $b) {
            foreach ($b->operations as $op) {
                $opSrc = class_basename($op->source_type);
                $isTransfer = str_contains($opSrc, 'Transfer');
                $isProduction = str_contains($opSrc, 'Production');
                $isShipping = str_contains($opSrc, 'Shipping');
                $isReset = str_contains($opSrc, 'Reset');

                if ($op->client_name) {
                    $allClients[] = $op->client_name;
                }

                $opAction = match (true) {
                    $isShipping => 'outflow_shipping',
                    $isProduction => 'outflow_production',
                    $isTransfer => 'outflow_transfer',
                    $isReset => 'outflow_reset',
                    default => 'outflow_default',
                };

                $opTitle = match (true) {
                    $isShipping => 'Expédition / Vente Client #' . $op->source_id,
                    $isProduction => 'Consommation Atelier Production #' . $op->source_id,
                    $isTransfer => 'Transfert Sortant Chambre #' . $op->source_id,
                    $isReset => 'Ajustement Réinitialisation Stock',
                    default => 'Sortie de Stock #' . $op->id,
                };

                $timeline[] = [
                    'event_id' => 'op_' . $op->id,
                    'type' => $isTransfer ? 'transfer' : ($isReset ? 'calibration' : 'outflow'),
                    'event_action' => $opAction,
                    'icon' => $isTransfer ? 'mdi-swap-horizontal-bold' : ($isReset ? 'mdi-scale-balance' : ($isShipping ? 'mdi-truck-fast' : 'mdi-factory')),
                    'color' => $isTransfer ? '#F9A825' : ($isReset ? '#6D4C41' : ($isShipping ? '#D32F2F' : '#6c66bb')),
                    'date' => $op->date ? $op->date->format('Y-m-d') : null,
                    'title' => $opTitle,
                    'source_type' => $opSrc,
                    'source_id' => $op->source_id ?: $op->id,
                    'warehouse' => $b->warehouse->name ?? ('Chambre #' . $b->warehouse_id),
                    'partner' => $op->client_name ?: ($isProduction ? 'Atelier de Traitement' : ($isTransfer ? 'Transfert Interne' : 'Sortie')),
                    'article' => $b->article_name,
                    'clean_type' => $b->clean_stockable_type,
                    'stockable_id' => $b->stockable_id,
                    'lot_number' => self::cleanLotNumber($b->reception_tracking_number),
                    'weight' => (float) $op->weight,
                    'boxes' => (float) $op->package_count,
                    'unit_price' => (float) $op->unit_price,
                    'total_price' => (float) $op->total_price,
                    'is_inflow' => false,
                ];
            }
        }

        usort($timeline, function ($a, $b) {
            return strcmp($a['date'] ?? '', $b['date'] ?? '');
        });

        $status = 'in_stock';
        if ($totalRemWeight <= 0) {
            $status = 'depleted';
        } elseif ($totalRemWeight < $totalInitWeight) {
            $status = 'partially_out';
        }

        $allClients = array_values(array_unique(array_filter($allClients)));

        return response()->json([
            'status' => $status,
            'summary' => [
                'tracking_numbers' => $trackingNumbers,
                'first_date' => $firstDate ? Carbon::parse($firstDate)->format('Y-m-d') : null,
                'last_date' => $lastDate ? Carbon::parse($lastDate)->format('Y-m-d') : null,
                'age_days' => $ageDays,
                'initial_weight' => $totalInitWeight,
                'remaining_weight' => $totalRemWeight,
                'exited_weight' => $totalExitedWeight,
                'consumption_pct' => $totalInitWeight > 0 ? round(($totalExitedWeight / $totalInitWeight) * 100, 1) : 0,
                'initial_boxes' => $totalInitBoxes,
                'remaining_boxes' => max(0, round($totalInitBoxes - (float) $balances->sum(fn($b) => $b->operations->sum('package_count')), 2)),
                'total_valuation' => round($balances->sum(fn($b) => (float) ($b->effective_total_price ?: ($b->unit_price * $b->remaining_weight))), 2),
                'suppliers' => $suppliers,
                'fisheries' => $fisheries,
                'origins' => $origins,
                'chambers' => $chambers,
                'clients' => $allClients,
                'articles_count' => $balances->count(),
            ],
            'timeline' => $timeline,
        ]);
    }

    /**
     * Stock Movements Journal: Unified chronological stream of stock ins, outs, and transfers.
     * Supports fast server pagination (page, per_page, search, stock_regime, warehouse_id, date_from, date_to, operation_type).
     */
    public function stockMovementsJournal(Request $request)
    {
        $valService = $this->valuation();
        $filters = $valService->parseFilterParams($request);

        $warehouseIds = $filters['warehouse_ids'];
        if ($request->filled('warehouse_id')) {
            $singleWh = (int) $request->input('warehouse_id');
            if ($singleWh > 0 && !in_array($singleWh, $warehouseIds, true)) {
                $warehouseIds[] = $singleWh;
            }
        }
        $filters['warehouse_ids'] = $warehouseIds;

        $dateFrom = $request->input('date_from') ? substr((string) $request->input('date_from'), 0, 10) : null;
        $dateTo = $request->input('date_to') ? substr((string) $request->input('date_to'), 0, 10) : null;
        $search = $filters['search'];

        $rawDir = strtolower(trim((string) ($request->input('movement_type') ?? $request->input('type') ?? 'all')));
        $movementType = in_array($rawDir, ['in', 'out', 'all'], true) ? $rawDir : 'all';
        $operationType = trim((string) $request->input('operation_type', ''));
        if (strtolower($operationType) === 'all') {
            $operationType = '';
        }

        $stockableTypes = $filters['article_types'];

        if ($request->has('no_pagination')) {
            $noPagination = $request->boolean('no_pagination') || (int) $request->input('per_page') === -1;
        } elseif ($request->has('page') || $request->has('per_page')) {
            $noPagination = ((int) $request->input('per_page') === -1);
        } else {
            $noPagination = true;
        }

        $page = max(1, (int) $request->input('page', 1));
        $perPage = min(500, max(1, (int) $request->input('per_page', 50)));
        $limit = max(1, min(1000, (int) ($request->input('limit') ?: ($noPagination ? 200 : $perPage))));

        $payload = WarehouseCacheService::remember('stock_movements_journal', [
            'filters' => $filters,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'movement_type' => $movementType,
            'operation_type' => $operationType,
            'no_pagination' => $noPagination,
            'page' => $page,
            'per_page' => $perPage,
            'limit' => $limit,
        ], function () use (
            $valService, $filters, $dateFrom, $dateTo, $search,
            $movementType, $operationType, $stockableTypes, $noPagination, $page, $perPage, $limit
        ) {
            $warehousesMeta = $valService->loadWarehousesMeta();
            $effectiveWarehouseIds = $this->resolveEffectiveWarehouseIds($filters, $warehousesMeta) ?? [];
            $catalog = $valService->loadStockableCatalog();

            $searchFishIds = [];
            $searchGuanoIds = [];
            $searchPkgIds = [];
            if ($search !== '') {
                $needle = mb_strtolower($search);
                foreach ($catalog['fish'] as $fid => $f) {
                    if (str_contains(mb_strtolower($f['name']), $needle)) {
                        $searchFishIds[] = $fid;
                    }
                }
                foreach ($catalog['guano'] as $gid => $g) {
                    if (str_contains(mb_strtolower($g['name']), $needle)) {
                        $searchGuanoIds[] = $gid;
                    }
                }
                foreach ($catalog['package'] as $pid => $p) {
                    if (str_contains(mb_strtolower($p['name']), $needle)) {
                        $searchPkgIds[] = $pid;
                    }
                }
            }

            $applyCommonWbFilters = function ($q) use ($effectiveWarehouseIds, $stockableTypes) {
                if (!empty($effectiveWarehouseIds)) {
                    $q->whereIn('wb.warehouse_id', $effectiveWarehouseIds);
                }
                if (!empty($stockableTypes)) {
                    $this->applyArticleTypesFilter($q, $stockableTypes, 'wb.stockable_type');
                }
            };

            $applySearchFilter = function ($q, string $partnerCol) use ($search, $searchFishIds, $searchGuanoIds, $searchPkgIds) {
                if ($search === '') {
                    return;
                }
                $q->where(function ($sub) use ($search, $partnerCol, $searchFishIds, $searchGuanoIds, $searchPkgIds) {
                    $sub->where('wb.reception_tracking_number', 'like', "%{$search}%")
                        ->orWhere($partnerCol, 'like', "%{$search}%");
                    if (!empty($searchFishIds)) {
                        $sub->orWhere(fn ($sq) => $sq->whereIn('wb.stockable_type', $this->morphTypeVariants('FishType'))->whereIn('wb.stockable_id', $searchFishIds));
                    }
                    if (!empty($searchGuanoIds)) {
                        $sub->orWhere(fn ($sq) => $sq->whereIn('wb.stockable_type', $this->morphTypeVariants('GuanoType'))->whereIn('wb.stockable_id', $searchGuanoIds));
                    }
                    if (!empty($searchPkgIds)) {
                        $sub->orWhere(fn ($sq) => $sq->whereIn('wb.stockable_type', $this->morphTypeVariants('PackageType'))->whereIn('wb.stockable_id', $searchPkgIds));
                    }
                });
            };

            // Base INFLOWS query (uses idx_wb_op_del_date_wh)
            $dateToUpper = !empty($dateTo) ? $valService->dateUpperBound($dateTo) : null;
            $inflowsBase = DB::table('warehouse_balances as wb')
                ->where('wb.warehouse_operation', 'stock_in')
                ->whereNull('wb.deleted_at');
            $applyCommonWbFilters($inflowsBase);
            if (!empty($dateFrom)) {
                $inflowsBase->where('wb.date', '>=', $dateFrom);
            }
            if ($dateToUpper !== null) {
                $inflowsBase->where('wb.date', '<=', $dateToUpper);
            }
            if ($operationType !== '') {
                $inflowsBase->where('wb.source_type', 'like', "%{$operationType}%");
            }
            $applySearchFilter($inflowsBase, 'wb.supplier_name');

            // Base OUTFLOWS query (uses idx_wbo_del_date_bal + PK join wb)
            $outflowsBase = DB::table('warehouse_balance_operations as wbo')
                ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
                ->whereNull('wbo.deleted_at')
                ->whereNull('wb.deleted_at');
            $applyCommonWbFilters($outflowsBase);
            if (!empty($dateFrom)) {
                $outflowsBase->where('wbo.date', '>=', $dateFrom);
            }
            if ($dateToUpper !== null) {
                $outflowsBase->where('wbo.date', '<=', $dateToUpper);
            }
            if ($operationType !== '') {
                $outflowsBase->where('wbo.source_type', 'like', "%{$operationType}%");
            }
            $applySearchFilter($outflowsBase, 'wbo.client_name');

            $inSelectCols = [
                'wb.id as movement_id',
                'wb.date as movement_date',
                DB::raw('"IN" as direction'),
                'wb.source_type',
                'wb.source_id',
                'wb.reception_tracking_number',
                'wb.stockable_type',
                'wb.stockable_id',
                'wb.warehouse_id',
                'wb.total_weight as weight',
                'wb.package_count as boxes',
                'wb.unit_price',
                'wb.total_price',
                'wb.supplier_name as partner_name',
                'wb.fishery_name',
                'wb.origin_name',
            ];

            $outSelectCols = [
                'wbo.id as movement_id',
                'wbo.date as movement_date',
                DB::raw('"OUT" as direction'),
                'wbo.source_type',
                'wbo.source_id',
                'wb.reception_tracking_number',
                'wb.stockable_type',
                'wb.stockable_id',
                'wb.warehouse_id',
                'wbo.weight',
                'wbo.package_count as boxes',
                'wbo.unit_price',
                'wbo.total_price',
                'wbo.client_name as partner_name',
                'wb.fishery_name',
                'wb.origin_name',
            ];

            // 1. Separate index-backed totals (cached independently of page/per_page)
            $totalsPayload = WarehouseCacheService::remember('journal_totals', [
                'filters' => $filters,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'movement_type' => $movementType,
                'operation_type' => $operationType,
            ], function () use ($movementType, $inflowsBase, $outflowsBase) {
                $inW = 0.0;
                $outW = 0.0;
                $inB = 0.0;
                $outB = 0.0;
                $tot = 0;

                if ($movementType !== 'out') {
                    $inStats = (clone $inflowsBase)
                        ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(wb.total_weight), 0) as total_weight, COALESCE(SUM(wb.package_count), 0) as total_boxes')
                        ->first();
                    $inW = (float) ($inStats->total_weight ?? 0);
                    $inB = (float) ($inStats->total_boxes ?? 0);
                    $tot += (int) ($inStats->total_count ?? 0);
                }
                if ($movementType !== 'in') {
                    $outStats = (clone $outflowsBase)
                        ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(wbo.weight), 0) as total_weight, COALESCE(SUM(wbo.package_count), 0) as total_boxes')
                        ->first();
                    $outW = (float) ($outStats->total_weight ?? 0);
                    $outB = (float) ($outStats->total_boxes ?? 0);
                    $tot += (int) ($outStats->total_count ?? 0);
                }

                return [
                    'in_weight' => $inW,
                    'out_weight' => $outW,
                    'in_boxes' => $inB,
                    'out_boxes' => $outB,
                    'total_count' => $tot,
                ];
            });

            $inWeight = $totalsPayload['in_weight'];
            $outWeight = $totalsPayload['out_weight'];
            $inBoxes = $totalsPayload['in_boxes'];
            $outBoxes = $totalsPayload['out_boxes'];
            $totalMovements = $totalsPayload['total_count'];

            // 2. Fetch ordered page using index-ordered LIMIT (no ", id DESC" filesort!)
            $rows = collect();
            if ($noPagination) {
                $inRows = $movementType !== 'out'
                    ? (clone $inflowsBase)->select($inSelectCols)->orderBy('wb.date', 'desc')->limit($limit)->get()
                    : collect();
                $outRows = $movementType !== 'in'
                    ? (clone $outflowsBase)->select($outSelectCols)->orderBy('wbo.date', 'desc')->limit($limit)->get()
                    : collect();
                $rows = $inRows->concat($outRows)
                    ->sort(fn ($a, $b) => strcmp((string) $b->movement_date, (string) $a->movement_date) ?: ((int) $b->movement_id <=> (int) $a->movement_id))
                    ->take($limit)
                    ->values();
            } elseif ($movementType === 'in') {
                $rows = (clone $inflowsBase)
                    ->select($inSelectCols)
                    ->orderBy('wb.date', 'desc')
                    ->skip(($page - 1) * $perPage)
                    ->take($perPage)
                    ->get();
            } elseif ($movementType === 'out') {
                $rows = (clone $outflowsBase)
                    ->select($outSelectCols)
                    ->orderBy('wbo.date', 'desc')
                    ->skip(($page - 1) * $perPage)
                    ->take($perPage)
                    ->get();
            } else {
                $offset = ($page - 1) * $perPage;
                $need = $offset + $perPage;
                if ($need <= 2500) {
                    $inKeys = (clone $inflowsBase)
                        ->orderBy('wb.date', 'desc')
                        ->limit($need)
                        ->get(['wb.id as movement_id', 'wb.date as movement_date']);
                    $outKeys = (clone $outflowsBase)
                        ->orderBy('wbo.date', 'desc')
                        ->limit($need)
                        ->get(['wbo.id as movement_id', 'wbo.date as movement_date']);

                    $mergedKeys = [];
                    foreach ($inKeys as $k) {
                        $mergedKeys[] = ['dir' => 'IN', 'id' => (int) $k->movement_id, 'date' => substr((string) $k->movement_date, 0, 10)];
                    }
                    foreach ($outKeys as $k) {
                        $mergedKeys[] = ['dir' => 'OUT', 'id' => (int) $k->movement_id, 'date' => substr((string) $k->movement_date, 0, 10)];
                    }
                    usort($mergedKeys, fn ($a, $b) => strcmp($b['date'], $a['date']) ?: ($b['id'] <=> $a['id']));
                    $sliced = array_slice($mergedKeys, $offset, $perPage);

                    $needInIds = [];
                    $needOutIds = [];
                    foreach ($sliced as $s) {
                        if ($s['dir'] === 'IN') {
                            $needInIds[] = $s['id'];
                        } else {
                            $needOutIds[] = $s['id'];
                        }
                    }

                    $inMap = empty($needInIds) ? [] : DB::table('warehouse_balances as wb')
                        ->whereIn('wb.id', $needInIds)
                        ->select($inSelectCols)
                        ->get()
                        ->keyBy('movement_id')
                        ->all();

                    $outMap = empty($needOutIds) ? [] : DB::table('warehouse_balance_operations as wbo')
                        ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
                        ->whereIn('wbo.id', $needOutIds)
                        ->select($outSelectCols)
                        ->get()
                        ->keyBy('movement_id')
                        ->all();

                    $ordered = [];
                    foreach ($sliced as $s) {
                        $item = $s['dir'] === 'IN' ? ($inMap[$s['id']] ?? null) : ($outMap[$s['id']] ?? null);
                        if ($item) {
                            $ordered[] = $item;
                        }
                    }
                    $rows = collect($ordered);
                } else {
                    $inForUnion = (clone $inflowsBase)->select($inSelectCols);
                    $outForUnion = (clone $outflowsBase)->select($outSelectCols);
                    $unionQuery = $inForUnion->unionAll($outForUnion);
                    $rows = DB::table(DB::raw("({$unionQuery->toSql()}) as u"))
                        ->mergeBindings($unionQuery)
                        ->orderBy('movement_date', 'desc')
                        ->orderBy('movement_id', 'desc')
                        ->skip($offset)
                        ->take($perPage)
                        ->get();
                }
            }

            $movements = [];
            foreach ($rows as $row) {
                $artInfo = $valService->resolveStockableInfo((string) $row->stockable_type, (int) $row->stockable_id, $catalog);
                $cleanLot = self::cleanLotNumber($row->reception_tracking_number);
                $srcBase = class_basename((string) $row->source_type) ?: 'Manual';
                $whMeta = $warehousesMeta[(int) $row->warehouse_id] ?? null;
                $isIn = $row->direction === 'IN';

                $movements[] = [
                    'id' => (int) $row->movement_id,
                    'date' => $row->movement_date ? substr((string) $row->movement_date, 0, 10) : null,
                    'type' => $isIn ? 'in' : 'out',
                    'action_label' => $isIn ? 'Entrée' : 'Sortie',
                    'direction' => $row->direction,
                    'source_type' => $srcBase,
                    'source_id' => $row->source_id ? (int) $row->source_id : null,
                    'clean_source' => $srcBase,
                    'reference_number' => $row->source_id ? "{$srcBase} #{$row->source_id}" : $cleanLot,
                    'warehouse_id' => (int) $row->warehouse_id,
                    'warehouse_name' => $whMeta['name'] ?? ('Chambre #' . $row->warehouse_id),
                    'stockable_id' => (int) $row->stockable_id,
                    'clean_stockable_type' => $artInfo['clean_type'],
                    'article_name' => $artInfo['name'],
                    'reception_tracking_number' => $cleanLot,
                    'clean_lot_number' => $cleanLot,
                    'lot_number' => $cleanLot,
                    'raw_lot' => $row->reception_tracking_number,
                    'weight' => (float) $row->weight,
                    'boxes' => (float) $row->boxes,
                    'unit_price' => (float) $row->unit_price,
                    'total_price' => (float) $row->total_price,
                    'partner_name' => $row->partner_name ?: '-',
                    'notes' => null,
                ];
            }

            return [
                'totals' => [
                    'total_count' => $totalMovements,
                    'total_in_weight' => round($inWeight, 2),
                    'total_out_weight' => round($outWeight, 2),
                    'net_weight' => round($inWeight - $outWeight, 2),
                    'total_in_boxes' => round($inBoxes, 2),
                    'total_out_boxes' => round($outBoxes, 2),
                ],
                'pagination' => [
                    'current_page' => $noPagination ? 1 : $page,
                    'per_page' => $noPagination ? $totalMovements : $perPage,
                    'total' => $totalMovements,
                    'last_page' => $noPagination ? 1 : max(1, (int) ceil($totalMovements / max(1, $perPage))),
                ],
                'movements' => $movements,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Analytics & Charts: 2 indexed single-pass SQL queries (wb + wbo) bucketed in PHP (< 120ms, never times out).
     */
    public function analytics(Request $request)
    {
        $valService = $this->valuation();
        $filters = $valService->parseFilterParams($request);

        $dateFrom = $request->input('date_from')
            ? substr((string) $request->input('date_from'), 0, 10)
            : Carbon::now()->subDays(30)->toDateString();
        $dateTo = $request->input('date_to')
            ? substr((string) $request->input('date_to'), 0, 10)
            : Carbon::now()->toDateString();

        $rawGranularity = strtolower(trim((string) $request->input('granularity', 'daily')));
        $granularity = match ($rawGranularity) {
            'week', 'weekly' => 'weekly',
            'month', 'monthly' => 'monthly',
            default => 'daily',
        };

        $payload = WarehouseCacheService::remember('analytics', [
            'filters' => $filters,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'granularity' => $granularity,
        ], function () use ($valService, $filters, $dateFrom, $dateTo, $granularity) {
            $warehousesMeta = $valService->loadWarehousesMeta();
            $effectiveWarehouseIds = $this->resolveEffectiveWarehouseIds($filters, $warehousesMeta) ?? [];
            $stockableTypes = $filters['article_types'];
            $catalog = $valService->loadStockableCatalog();

            // Pass 1: Inflows using idx_wb_op_del_date_wh (warehouse_operation, deleted_at, date, warehouse_id)
            $dateToUpper = $valService->dateUpperBound($dateTo);
            $inQuery = DB::table('warehouse_balances as wb')
                ->where('wb.warehouse_operation', 'stock_in')
                ->whereNull('wb.deleted_at')
                ->where('wb.date', '>=', $dateFrom)
                ->where('wb.date', '<=', $dateToUpper);

            if (!empty($effectiveWarehouseIds)) {
                $inQuery->whereIn('wb.warehouse_id', $effectiveWarehouseIds);
            }
            if (!empty($stockableTypes)) {
                $this->applyArticleTypesFilter($inQuery, $stockableTypes, 'wb.stockable_type');
            }

            $inRows = $inQuery->get([
                'wb.date',
                'wb.warehouse_id',
                'wb.stockable_type',
                'wb.stockable_id',
                'wb.reception_tracking_number',
                'wb.total_weight as weight',
                'wb.package_count as boxes',
                'wb.unit_price',
                'wb.total_price',
                'wb.supplier_name as partner_name',
            ]);

            // Pass 2: Outflows using idx_wbo_del_date_bal (deleted_at, date, warehouse_balance_id) + PK join wb
            $outQuery = DB::table('warehouse_balance_operations as wbo')
                ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
                ->whereNull('wbo.deleted_at')
                ->whereNull('wb.deleted_at')
                ->where('wbo.date', '>=', $dateFrom)
                ->where('wbo.date', '<=', $dateToUpper);

            if (!empty($effectiveWarehouseIds)) {
                $outQuery->whereIn('wb.warehouse_id', $effectiveWarehouseIds);
            }
            if (!empty($stockableTypes)) {
                $this->applyArticleTypesFilter($outQuery, $stockableTypes, 'wb.stockable_type');
            }

            $outRows = $outQuery->get([
                'wbo.date',
                'wb.warehouse_id',
                'wb.stockable_type',
                'wb.stockable_id',
                'wb.reception_tracking_number',
                'wbo.weight',
                'wbo.package_count as boxes',
                'wbo.unit_price',
                'wbo.total_price',
                'wbo.client_name as partner_name',
            ]);

            // Single-pass PHP aggregation into all analytics dimensions
            $inCount = 0;
            $outCount = 0;
            $inWeight = 0.0;
            $outWeight = 0.0;
            $inBoxes = 0.0;
            $outBoxes = 0.0;
            $inValuation = 0.0;
            $outValuation = 0.0;
            $activeLotsSet = [];
            $timelineMap = [];
            $speciesMap = [];
            $familyMap = [];
            $chamberMap = [];
            $supplierMap = [];
            $clientMap = [];
            $trackingMap = [];
            $dateBucketCache = [];

            $resolveBucketDate = static function (?string $rawDate) use ($granularity, &$dateBucketCache): string {
                $d = $rawDate ? substr($rawDate, 0, 10) : '';
                if ($d === '') {
                    return '1970-01-01';
                }
                if (isset($dateBucketCache[$d])) {
                    return $dateBucketCache[$d];
                }
                if ($granularity === 'monthly') {
                    return $dateBucketCache[$d] = substr($d, 0, 7) . '-01';
                }
                if ($granularity === 'weekly') {
                    $ts = strtotime($d . ' 00:00:00 UTC');
                    if ($ts !== false) {
                        $dow = (int) gmdate('N', $ts);
                        return $dateBucketCache[$d] = gmdate('Y-m-d', $ts - (($dow - 1) * 86400));
                    }
                }
                return $dateBucketCache[$d] = $d;
            };

            $accumulateRow = static function (object $r, bool $isIn) use (
                &$inCount, &$outCount, &$inWeight, &$outWeight, &$inBoxes, &$outBoxes,
                &$inValuation, &$outValuation, &$activeLotsSet, &$timelineMap,
                &$speciesMap, &$familyMap, &$chamberMap, &$supplierMap, &$clientMap, &$trackingMap,
                $resolveBucketDate, $warehousesMeta
            ): void {
                $w = (float) $r->weight;
                $b = (float) $r->boxes;
                $val = $r->total_price !== null ? (float) $r->total_price : ($w * (float) $r->unit_price);
                $bucket = $resolveBucketDate($r->date);
                $lotRaw = (string) ($r->reception_tracking_number ?? '');

                if ($lotRaw !== '') {
                    $activeLotsSet[$lotRaw] = true;
                }

                if (!isset($timelineMap[$bucket])) {
                    $timelineMap[$bucket] = [
                        'in_weight' => 0.0, 'out_weight' => 0.0,
                        'in_boxes' => 0.0, 'out_boxes' => 0.0,
                        'in_valuation' => 0.0, 'out_valuation' => 0.0,
                        'movements_count' => 0,
                    ];
                }
                $timelineMap[$bucket]['movements_count']++;

                $spKey = $r->stockable_type . '::' . (int) $r->stockable_id;
                if (!isset($speciesMap[$spKey])) {
                    $speciesMap[$spKey] = [
                        'stockable_type' => $r->stockable_type,
                        'stockable_id' => (int) $r->stockable_id,
                        'in_weight' => 0.0, 'out_weight' => 0.0,
                        'total_flow' => 0.0, 'total_boxes' => 0.0, 'total_valuation' => 0.0,
                    ];
                }
                $speciesMap[$spKey]['total_flow'] += $w;
                $speciesMap[$spKey]['total_boxes'] += $b;
                $speciesMap[$spKey]['total_valuation'] += $val;

                $famBase = class_basename((string) $r->stockable_type);
                if (!isset($familyMap[$famBase])) {
                    $familyMap[$famBase] = [
                        'in_weight' => 0.0, 'out_weight' => 0.0,
                        'total_flow' => 0.0, 'total_boxes' => 0.0, 'total_valuation' => 0.0,
                    ];
                }
                $familyMap[$famBase]['total_flow'] += $w;
                $familyMap[$famBase]['total_boxes'] += $b;
                $familyMap[$famBase]['total_valuation'] += $val;

                $whId = (int) $r->warehouse_id;
                if (!isset($chamberMap[$whId])) {
                    $chamberMap[$whId] = [
                        'warehouse_id' => $whId,
                        'name' => $warehousesMeta[$whId]['name'] ?? ('Chambre #' . $whId),
                        'in_weight' => 0.0, 'out_weight' => 0.0,
                        'total_flow' => 0.0, 'total_boxes' => 0.0, 'total_valuation' => 0.0,
                        'movements_count' => 0,
                    ];
                }
                $chamberMap[$whId]['total_flow'] += $w;
                $chamberMap[$whId]['total_boxes'] += $b;
                $chamberMap[$whId]['total_valuation'] += $val;
                $chamberMap[$whId]['movements_count']++;

                if ($lotRaw !== '') {
                    if (!isset($trackingMap[$lotRaw])) {
                        $trackingMap[$lotRaw] = [
                            'raw_lot' => $lotRaw,
                            'in_weight' => 0.0, 'out_weight' => 0.0,
                            'total_weight' => 0.0, 'total_boxes' => 0.0, 'total_valuation' => 0.0,
                            'movements_count' => 0,
                        ];
                    }
                    $trackingMap[$lotRaw]['total_weight'] += $w;
                    $trackingMap[$lotRaw]['total_boxes'] += $b;
                    $trackingMap[$lotRaw]['total_valuation'] += $val;
                    $trackingMap[$lotRaw]['movements_count']++;
                }

                $pName = trim((string) ($r->partner_name ?? ''));
                if ($isIn) {
                    $inCount++;
                    $inWeight += $w;
                    $inBoxes += $b;
                    $inValuation += $val;
                    $timelineMap[$bucket]['in_weight'] += $w;
                    $timelineMap[$bucket]['in_boxes'] += $b;
                    $timelineMap[$bucket]['in_valuation'] += $val;
                    $speciesMap[$spKey]['in_weight'] += $w;
                    $familyMap[$famBase]['in_weight'] += $w;
                    $chamberMap[$whId]['in_weight'] += $w;
                    if ($lotRaw !== '') {
                        $trackingMap[$lotRaw]['in_weight'] += $w;
                    }
                    if ($pName !== '' && $pName !== '-') {
                        if (!isset($supplierMap[$pName])) {
                            $supplierMap[$pName] = ['movements_count' => 0, 'total_weight' => 0.0, 'total_boxes' => 0.0, 'total_valuation' => 0.0];
                        }
                        $supplierMap[$pName]['movements_count']++;
                        $supplierMap[$pName]['total_weight'] += $w;
                        $supplierMap[$pName]['total_boxes'] += $b;
                        $supplierMap[$pName]['total_valuation'] += $val;
                    }
                } else {
                    $outCount++;
                    $outWeight += $w;
                    $outBoxes += $b;
                    $outValuation += $val;
                    $timelineMap[$bucket]['out_weight'] += $w;
                    $timelineMap[$bucket]['out_boxes'] += $b;
                    $timelineMap[$bucket]['out_valuation'] += $val;
                    $speciesMap[$spKey]['out_weight'] += $w;
                    $familyMap[$famBase]['out_weight'] += $w;
                    $chamberMap[$whId]['out_weight'] += $w;
                    if ($lotRaw !== '') {
                        $trackingMap[$lotRaw]['out_weight'] += $w;
                    }
                    if ($pName !== '' && $pName !== '-') {
                        if (!isset($clientMap[$pName])) {
                            $clientMap[$pName] = ['movements_count' => 0, 'total_weight' => 0.0, 'total_boxes' => 0.0, 'total_valuation' => 0.0];
                        }
                        $clientMap[$pName]['movements_count']++;
                        $clientMap[$pName]['total_weight'] += $w;
                        $clientMap[$pName]['total_boxes'] += $b;
                        $clientMap[$pName]['total_valuation'] += $val;
                    }
                }
            };

            foreach ($inRows as $r) {
                $accumulateRow($r, true);
            }
            foreach ($outRows as $r) {
                $accumulateRow($r, false);
            }

            $fromTs = strtotime($dateFrom . ' 00:00:00 UTC');
            $toTs = strtotime($dateTo . ' 00:00:00 UTC');
            $daysCount = ($fromTs !== false && $toTs !== false)
                ? max(1, (int) (abs($toTs - $fromTs) / 86400) + 1)
                : 1;

            ksort($timelineMap);
            $cumulativeNet = 0.0;
            $timeline = [];
            foreach ($timelineMap as $bucketDate => $pt) {
                $netW = $pt['in_weight'] - $pt['out_weight'];
                $cumulativeNet += $netW;
                $timeline[] = [
                    'date' => $bucketDate,
                    'label' => $bucketDate,
                    'in_weight' => round($pt['in_weight'], 2),
                    'out_weight' => round($pt['out_weight'], 2),
                    'net_weight' => round($netW, 2),
                    'in_boxes' => round($pt['in_boxes'], 2),
                    'out_boxes' => round($pt['out_boxes'], 2),
                    'in_valuation' => round($pt['in_valuation'], 2),
                    'out_valuation' => round($pt['out_valuation'], 2),
                    'cumulative_net_weight' => round($cumulativeNet, 2),
                    'movements_count' => $pt['movements_count'],
                ];
            }

            // Current Stock Aging Breakdown (uses idx_wb_op_del_rem_date)
            $agingQuery = DB::table('warehouse_balances')
                ->where('warehouse_operation', 'stock_in')
                ->whereNull('deleted_at')
                ->where('remaining_weight', '>', 0);
            if (!empty($effectiveWarehouseIds)) {
                $agingQuery->whereIn('warehouse_id', $effectiveWarehouseIds);
            }
            if (!empty($stockableTypes)) {
                $this->applyArticleTypesFilter($agingQuery, $stockableTypes);
            }

            $dd = self::dateDiffDays('date');
            $agingRow = $agingQuery->selectRaw("
                COUNT(DISTINCT reception_tracking_number) as total_lots,
                COUNT(*) as total_items,
                ROUND(SUM(remaining_weight), 2) as total_weight,
                ROUND(SUM(CASE WHEN total_price > 0 AND total_weight > 0 THEN (total_price / total_weight) * remaining_weight ELSE unit_price * remaining_weight END), 2) as total_valuation,
                ROUND(AVG({$dd}), 1) as avg_age_days,
                ROUND(SUM(CASE WHEN {$dd} <= 30 THEN remaining_weight ELSE 0 END), 2) as fresh_weight,
                ROUND(SUM(CASE WHEN {$dd} > 30 AND {$dd} <= 60 THEN remaining_weight ELSE 0 END), 2) as optimal_weight,
                ROUND(SUM(CASE WHEN {$dd} > 60 AND {$dd} <= 90 THEN remaining_weight ELSE 0 END), 2) as warning_weight,
                ROUND(SUM(CASE WHEN {$dd} > 90 THEN remaining_weight ELSE 0 END), 2) as alert_weight,
                ROUND(SUM(CASE WHEN {$dd} <= 30 THEN CASE WHEN total_price > 0 AND total_weight > 0 THEN (total_price / total_weight) * remaining_weight ELSE unit_price * remaining_weight END ELSE 0 END), 2) as fresh_val,
                ROUND(SUM(CASE WHEN {$dd} > 30 AND {$dd} <= 60 THEN CASE WHEN total_price > 0 AND total_weight > 0 THEN (total_price / total_weight) * remaining_weight ELSE unit_price * remaining_weight END ELSE 0 END), 2) as optimal_val,
                ROUND(SUM(CASE WHEN {$dd} > 60 AND {$dd} <= 90 THEN CASE WHEN total_price > 0 AND total_weight > 0 THEN (total_price / total_weight) * remaining_weight ELSE unit_price * remaining_weight END ELSE 0 END), 2) as warning_val,
                ROUND(SUM(CASE WHEN {$dd} > 90 THEN CASE WHEN total_price > 0 AND total_weight > 0 THEN (total_price / total_weight) * remaining_weight ELSE unit_price * remaining_weight END ELSE 0 END), 2) as alert_val,
                COUNT(DISTINCT CASE WHEN {$dd} <= 30 THEN reception_tracking_number END) as fresh_lots,
                COUNT(DISTINCT CASE WHEN {$dd} > 30 AND {$dd} <= 60 THEN reception_tracking_number END) as optimal_lots,
                COUNT(DISTINCT CASE WHEN {$dd} > 60 AND {$dd} <= 90 THEN reception_tracking_number END) as warning_lots,
                COUNT(DISTINCT CASE WHEN {$dd} > 90 THEN reception_tracking_number END) as alert_lots
            ")->first();

            $totalActiveW = (float) ($agingRow->total_weight ?? 0) ?: 1.0;
            $aging = [
                'total_lots' => (int) ($agingRow->total_lots ?? 0),
                'total_items' => (int) ($agingRow->total_items ?? 0),
                'total_weight' => round((float) ($agingRow->total_weight ?? 0), 2),
                'total_valuation' => round((float) ($agingRow->total_valuation ?? 0), 2),
                'avg_age_days' => (float) ($agingRow->avg_age_days ?? 0),
                'buckets' => [
                    'fresh' => [
                        'key' => 'fresh',
                        'label' => '0 - 30 jours (Frais / Récent)',
                        'weight' => (float) ($agingRow->fresh_weight ?? 0),
                        'valuation' => (float) ($agingRow->fresh_val ?? 0),
                        'lots' => (int) ($agingRow->fresh_lots ?? 0),
                        'pct' => round(((float) ($agingRow->fresh_weight ?? 0) / $totalActiveW) * 100, 1),
                        'color' => '#00897B',
                    ],
                    'optimal' => [
                        'key' => 'optimal',
                        'label' => '31 - 60 jours (Normal)',
                        'weight' => (float) ($agingRow->optimal_weight ?? 0),
                        'valuation' => (float) ($agingRow->optimal_val ?? 0),
                        'lots' => (int) ($agingRow->optimal_lots ?? 0),
                        'pct' => round(((float) ($agingRow->optimal_weight ?? 0) / $totalActiveW) * 100, 1),
                        'color' => '#1E88E5',
                    ],
                    'warning' => [
                        'key' => 'warning',
                        'label' => '61 - 90 jours (À surveiller)',
                        'weight' => (float) ($agingRow->warning_weight ?? 0),
                        'valuation' => (float) ($agingRow->warning_val ?? 0),
                        'lots' => (int) ($agingRow->warning_lots ?? 0),
                        'pct' => round(((float) ($agingRow->warning_weight ?? 0) / $totalActiveW) * 100, 1),
                        'color' => '#FB8C00',
                    ],
                    'alert' => [
                        'key' => 'alert',
                        'label' => '> 90 jours (Critique / FIFO)',
                        'weight' => (float) ($agingRow->alert_weight ?? 0),
                        'valuation' => (float) ($agingRow->alert_val ?? 0),
                        'lots' => (int) ($agingRow->alert_lots ?? 0),
                        'pct' => round(((float) ($agingRow->alert_weight ?? 0) / $totalActiveW) * 100, 1),
                        'color' => '#E53935',
                    ],
                ],
            ];

            $totalAllFlow = ($inWeight + $outWeight) ?: 1.0;
            $totalAllVal = ($inValuation + $outValuation) ?: 1.0;

            uasort($speciesMap, fn ($a, $b) => $b['total_flow'] <=> $a['total_flow']);
            $species = [];
            foreach (array_slice($speciesMap, 0, 20) as $sp) {
                $artInfo = $valService->resolveStockableInfo((string) $sp['stockable_type'], (int) $sp['stockable_id'], $catalog);
                $flow = round($sp['total_flow'], 2);
                $val = round($sp['total_valuation'], 2);
                $sharePct = round(($sp['total_flow'] / $totalAllFlow) * 100, 1);
                $species[] = [
                    'article_name' => $artInfo['name'],
                    'name' => $artInfo['name'],
                    'stockable_type' => $artInfo['clean_type'],
                    'in_weight' => round($sp['in_weight'], 2),
                    'out_weight' => round($sp['out_weight'], 2),
                    'net_weight' => round($sp['in_weight'] - $sp['out_weight'], 2),
                    'total_flow' => $flow,
                    'weight' => $flow,
                    'total_boxes' => round($sp['total_boxes'], 2),
                    'boxes' => round($sp['total_boxes'], 2),
                    'total_valuation' => $val,
                    'valuation' => $val,
                    'share_pct' => $sharePct,
                    'pct_weight' => $sharePct,
                    'pct_valuation' => round(($sp['total_valuation'] / $totalAllVal) * 100, 1),
                ];
            }

            $families = [];
            foreach ($familyMap as $base => $fm) {
                $label = match ($base) {
                    'FishType' => 'Produits de la Mer / Poissons Congelés',
                    'PackageType' => 'Emballages & Cartons',
                    'GuanoType' => 'Guano',
                    default => $base,
                };
                $color = match ($base) {
                    'FishType' => '#00897B',
                    'PackageType' => '#6D4C41',
                    'GuanoType' => '#FB8C00',
                    default => '#a21ee5',
                };
                $flow = round($fm['total_flow'], 2);
                $sharePct = round(($fm['total_flow'] / $totalAllFlow) * 100, 1);
                $families[] = [
                    'stockable_type' => $base,
                    'label' => $label,
                    'name' => $label,
                    'color' => $color,
                    'in_weight' => round($fm['in_weight'], 2),
                    'out_weight' => round($fm['out_weight'], 2),
                    'net_weight' => round($fm['in_weight'] - $fm['out_weight'], 2),
                    'total_flow' => $flow,
                    'weight' => $flow,
                    'total_boxes' => round($fm['total_boxes'], 2),
                    'boxes' => round($fm['total_boxes'], 2),
                    'total_valuation' => round($fm['total_valuation'], 2),
                    'valuation' => round($fm['total_valuation'], 2),
                    'share_pct' => $sharePct,
                    'pct_weight' => $sharePct,
                ];
            }

            uasort($chamberMap, fn ($a, $b) => $b['total_flow'] <=> $a['total_flow']);
            $chambers = [];
            foreach ($chamberMap as $ch) {
                $whId = $ch['warehouse_id'];
                $inW = round($ch['in_weight'], 2);
                $outW = round($ch['out_weight'], 2);
                $flow = round($ch['total_flow'], 2);
                $actPct = round(($ch['total_flow'] / $totalAllFlow) * 100, 1);
                $chambers[] = [
                    'warehouse_id' => $whId,
                    'name' => $ch['name'],
                    'in_weight' => $inW,
                    'out_weight' => $outW,
                    'net_weight' => round($inW - $outW, 2),
                    'total_flow' => $flow,
                    'weight' => $flow,
                    'boxes' => round($ch['total_boxes'], 2),
                    'valuation' => round($ch['total_valuation'], 2),
                    'current_stock' => round((float) ($warehousesMeta[$whId]['total_weight'] ?? 0), 2),
                    'activity_pct' => $actPct,
                    'pct_weight' => $actPct,
                    'movements_count' => $ch['movements_count'],
                ];
            }

            uasort($supplierMap, fn ($a, $b) => $b['total_weight'] <=> $a['total_weight']);
            $topSuppliers = [];
            foreach (array_slice($supplierMap, 0, 10, true) as $pName => $p) {
                $topSuppliers[] = [
                    'partner_name' => $pName,
                    'name' => $pName,
                    'movements_count' => $p['movements_count'],
                    'total_weight' => round($p['total_weight'], 2),
                    'weight' => round($p['total_weight'], 2),
                    'total_boxes' => round($p['total_boxes'], 2),
                    'boxes' => round($p['total_boxes'], 2),
                    'total_valuation' => round($p['total_valuation'], 2),
                    'valuation' => round($p['total_valuation'], 2),
                ];
            }

            uasort($clientMap, fn ($a, $b) => $b['total_weight'] <=> $a['total_weight']);
            $topClients = [];
            foreach (array_slice($clientMap, 0, 10, true) as $pName => $p) {
                $topClients[] = [
                    'partner_name' => $pName,
                    'name' => $pName,
                    'movements_count' => $p['movements_count'],
                    'total_weight' => round($p['total_weight'], 2),
                    'weight' => round($p['total_weight'], 2),
                    'total_boxes' => round($p['total_boxes'], 2),
                    'boxes' => round($p['total_boxes'], 2),
                    'total_valuation' => round($p['total_valuation'], 2),
                    'valuation' => round($p['total_valuation'], 2),
                ];
            }

            uasort($trackingMap, fn ($a, $b) => $b['total_weight'] <=> $a['total_weight']);
            $activeTracking = [];
            foreach (array_slice($trackingMap, 0, 12) as $t) {
                $clean = self::cleanLotNumber($t['raw_lot']);
                $inW = round($t['in_weight'], 2);
                $outW = round($t['out_weight'], 2);
                $totW = round($t['total_weight'], 2);
                $activeTracking[] = [
                    'lot_number' => $clean,
                    'name' => $clean,
                    'raw_lot' => $t['raw_lot'],
                    'in_weight' => $inW,
                    'out_weight' => $outW,
                    'net_weight' => round($inW - $outW, 2),
                    'weight' => $totW,
                    'boxes' => round($t['total_boxes'], 2),
                    'valuation' => round($t['total_valuation'], 2),
                    'pct_weight' => round(($t['total_weight'] / $totalAllFlow) * 100, 1),
                    'movements_count' => $t['movements_count'],
                ];
            }

            $destockingRate = $inWeight > 0 ? round(($outWeight / $inWeight) * 100, 1) : 0.0;

            return [
                'date_range' => [
                    'from' => $dateFrom,
                    'to' => $dateTo,
                    'days_count' => $daysCount,
                ],
                'granularity' => $granularity,
                'summary' => [
                    'in_weight' => round($inWeight, 2),
                    'out_weight' => round($outWeight, 2),
                    'net_weight' => round($inWeight - $outWeight, 2),
                    'in_boxes' => round($inBoxes, 2),
                    'out_boxes' => round($outBoxes, 2),
                    'net_boxes' => round($inBoxes - $outBoxes, 2),
                    'in_valuation' => round($inValuation, 2),
                    'out_valuation' => round($outValuation, 2),
                    'net_valuation' => round($inValuation - $outValuation, 2),
                    'movements_count' => $inCount + $outCount,
                    'in_count' => $inCount,
                    'out_count' => $outCount,
                    'active_lots_count' => count($activeLotsSet),
                ],
                'ratios' => [
                    'destocking_rate' => $destockingRate,
                    'out_to_in_weight_pct' => $destockingRate,
                    'turnover_ratio_weight' => $inWeight > 0 ? round($outWeight / $inWeight, 3) : 0.0,
                    'turnover_ratio_value' => $inValuation > 0 ? round($outValuation / $inValuation, 3) : 0.0,
                    'daily_avg_in' => round($inWeight / $daysCount, 2),
                    'daily_avg_out' => round($outWeight / $daysCount, 2),
                    'avg_in_price' => $inWeight > 0 ? round($inValuation / $inWeight, 2) : 0.0,
                    'avg_out_price' => $outWeight > 0 ? round($outValuation / $outWeight, 2) : 0.0,
                ],
                'aging' => $aging,
                'timeline' => $timeline,
                'species' => $species,
                'families' => $families,
                'chambers' => $chambers,
                'partners' => [
                    'suppliers' => $topSuppliers,
                    'clients' => $topClients,
                ],
                'tracking_numbers' => $activeTracking,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Chambers Overview: returns list of cold rooms with active stock, partner ownership, dynamic valuation, and séjour accruals.
     */
    public function chambersOverview(Request $request)
    {
        $valService = $this->valuation();
        $filters = $valService->parseFilterParams($request);

        $payload = WarehouseCacheService::remember('chambers_overview', [
            'filters' => $filters,
        ], function () use ($valService, $filters) {
            $refDateStr = $filters['date'];
            $valuationMode = $filters['valuation_mode'];

            $allMeta = $valService->loadWarehousesMeta();
            $chambers = $valService->filterWarehouseMeta($allMeta, $filters);

            if ($filters['search'] !== '') {
                $needle = mb_strtolower($filters['search']);
                $chambers = array_filter($chambers, function (array $ch) use ($needle) {
                    return str_contains(mb_strtolower((string) $ch['name']), $needle)
                        || str_contains(mb_strtolower((string) ($ch['category_name'] ?? '')), $needle)
                        || str_contains(mb_strtolower((string) ($ch['client_name'] ?? '')), $needle)
                        || str_contains(mb_strtolower((string) ($ch['supplier_name'] ?? '')), $needle);
                });
            }

            $chamberIds = array_keys($chambers);
            $ctx = $valService->prepareValuationContext($refDateStr, $valuationMode, $chambers);

            $hasWhRestriction = ($filters['stock_regime'] !== 'all')
                || !empty($filters['warehouse_ids'])
                || !empty($filters['client_id'])
                || !empty($filters['supplier_id'])
                || $filters['search'] !== '';

            $balancesByWh = [];
            if (!empty($chamberIds)) {
                $rowsQuery = DB::table('warehouse_balances')
                    ->where('warehouse_operation', 'stock_in')
                    ->whereNull('deleted_at')
                    ->where('remaining_weight', '>', 0)
                    ->where('date', '<=', $valService->dateUpperBound($refDateStr))
                    ->whereIn('warehouse_id', $chamberIds);

                if (!empty($filters['article_types'])) {
                    $this->applyArticleTypesFilter($rowsQuery, $filters['article_types']);
                }

                $rows = $rowsQuery->get([
                    'id', 'warehouse_id', 'stockable_type', 'stockable_id',
                    'reception_tracking_number', 'date', 'total_weight',
                    'remaining_weight', 'package_count', 'unit_price', 'total_price',
                ]);

                foreach ($rows as $r) {
                    $balancesByWh[(int) $r->warehouse_id][] = $r;
                }
            }

            $result = [];
            foreach ($chambers as $whId => $ch) {
                $balances = $balancesByWh[$whId] ?? [];
                $sejourMeta = $ctx['sejour_meta_by_wh'][$whId] ?? [
                    'has_sejour' => false,
                    'operation_service_fee' => 0.0,
                    'sejour_status' => 'none',
                    'sejour_daily_rate' => 0.0,
                    'sejour_service_fee' => 0.0,
                    'sejour_weight_unit' => 1000,
                    'sejour_rate_start' => null,
                    'sejour_rate_end' => null,
                ];

                $totalWeight = 0.0;
                $totalBoxes = 0.0;
                $totalValuation = 0.0;
                $historicalValuation = 0.0;
                $sejourAmount = 0.0;
                $sejourManipulationFee = 0.0;
                $wapConfiguredWeight = 0.0;
                $stayDaysSum = 0.0;
                $lotKeys = [];

                foreach ($balances as $b) {
                    $eval = $valService->evaluateRowWithContext($b, $ch, $ctx);
                    $remW = (float) $b->remaining_weight;

                    $totalWeight += $remW;
                    $totalBoxes += (float) $b->package_count;
                    $totalValuation += $eval['total_price'];
                    $historicalValuation += $eval['historical_valuation'];
                    $sejourAmount += $eval['sejour_amount'];
                    $sejourManipulationFee += $eval['sejour_manipulation_fee'];
                    if ($eval['is_wap_configured']) {
                        $wapConfiguredWeight += $remW;
                    }
                    $stayDaysSum += $eval['storage_age_days'];

                    $lotKey = $b->reception_tracking_number ?: ('bal_' . $b->id);
                    $lotKeys[$lotKey] = true;
                }

                $activeArticles = count($balances);
                $wapConfiguredPct = $totalWeight > 0 ? round(($wapConfiguredWeight / $totalWeight) * 100, 1) : 0.0;

                $result[] = array_merge([
                    'id' => $ch['id'],
                    'name' => $ch['name'],
                    'category_name' => $ch['category_name'],
                    'warehouse_type' => $ch['warehouse_type'],
                    'stock_type' => $ch['stock_type'],
                    'stock_regime' => $ch['stock_regime'],
                    'allow_production_effect' => $ch['allow_production_effect'],
                    'active_lots' => count($lotKeys),
                    'active_articles' => $activeArticles,
                    'total_weight' => round($totalWeight, 2),
                    'total_boxes' => round($totalBoxes, 2),
                    'valuation' => round($totalValuation, 2),
                    'historical_valuation' => round($historicalValuation, 2),
                    'valuation_delta' => round($totalValuation - $historicalValuation, 2),
                    'sejour_amount' => round($sejourAmount, 2),
                    'sejour_manipulation_fee' => round($sejourManipulationFee, 2),
                    'avg_stay_days' => $activeArticles > 0 ? round($stayDaysSum / $activeArticles, 1) : 0.0,
                    'wap_configured_pct' => $wapConfiguredPct,
                    'is_empty' => $totalWeight <= 0,
                    'client_id' => $ch['client_id'],
                    'supplier_id' => $ch['supplier_id'],
                    'client_name' => $ch['client_name'],
                    'supplier_name' => $ch['supplier_name'],
                    'partner_name' => $ch['partner_name'],
                    'partner_type' => $ch['partner_type'],
                    'client' => $ch['client'],
                    'supplier' => $ch['supplier'],
                ], $sejourMeta);
            }

            return [
                'date' => $refDateStr,
                'valuation_mode' => $valuationMode,
                'chambers' => $result,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Species Overview: returns aggregated stock grouped by fish species / article with dynamic WAP & séjour metrics.
     */
    public function speciesOverview(Request $request)
    {
        $valService = $this->valuation();
        $filters = $valService->parseFilterParams($request);

        $payload = WarehouseCacheService::remember('species_overview', [
            'filters' => $filters,
        ], function () use ($valService, $filters) {
            $refDateStr = $filters['date'];
            $valuationMode = $filters['valuation_mode'];

            $allMeta = $valService->loadWarehousesMeta();
            $filteredChambers = $valService->filterWarehouseMeta($allMeta, $filters);
            $allowedWhIds = array_keys($filteredChambers);

            $hasWhRestriction = ($filters['stock_regime'] !== 'all')
                || !empty($filters['warehouse_ids'])
                || !empty($filters['client_id'])
                || !empty($filters['supplier_id']);

            $rows = empty($allowedWhIds)
                ? collect()
                : DB::table('warehouse_balances')
                    ->where('warehouse_operation', 'stock_in')
                    ->whereNull('deleted_at')
                    ->where('remaining_weight', '>', 0)
                    ->where('date', '<=', $valService->dateUpperBound($refDateStr))
                    ->whereIn('warehouse_id', $allowedWhIds)
                    ->when(!empty($filters['article_types']), fn ($q) => $this->applyArticleTypesFilter($q, $filters['article_types']))
                    ->get([
                        'warehouse_id', 'stockable_type', 'stockable_id',
                        'reception_tracking_number', 'date', 'total_weight',
                        'remaining_weight', 'package_count', 'unit_price', 'total_price',
                    ]);

            $catalog = $valService->loadStockableCatalog();
            $ctx = $valService->prepareValuationContext($refDateStr, $valuationMode, $filteredChambers);

            $grouped = [];
            foreach ($rows as $row) {
                $key = $row->stockable_type . '::' . (int) $row->stockable_id;
                $grouped[$key][] = $row;
            }

            $searchNeedle = $filters['search'] !== '' ? mb_strtolower($filters['search']) : null;
            $result = [];

            foreach ($grouped as $items) {
                $first = $items[0];
                $sid = (int) $first->stockable_id;
                $artInfo = $valService->resolveStockableInfo((string) $first->stockable_type, $sid, $catalog);

                $name = $artInfo['name_fr'] ?: $artInfo['name'];
                $family = $artInfo['family_name'] !== '-' ? $artInfo['family_name'] : '-';
                $process = $artInfo['process'] !== '-' ? $artInfo['process'] : '-';

                if ($searchNeedle !== null) {
                    if (!str_contains(mb_strtolower($name), $searchNeedle)
                        && !str_contains(mb_strtolower($family), $searchNeedle)
                        && !str_contains(mb_strtolower($process), $searchNeedle)) {
                        continue;
                    }
                }

                $totW = 0.0;
                $totBoxes = 0.0;
                $totVal = 0.0;
                $histVal = 0.0;
                $companyW = 0.0;
                $thirdPartyW = 0.0;
                $companyVal = 0.0;
                $thirdPartyVal = 0.0;
                $sejourAmount = 0.0;
                $cleanLots = [];
                $wapSources = [];
                $wapScopes = [];
                $configuredWaps = [];
                $wapStarts = [];
                $wapEnds = [];

                foreach ($items as $b) {
                    $wh = $filteredChambers[(int) $b->warehouse_id] ?? null;
                    if (!$wh) {
                        continue;
                    }
                    $eval = $valService->evaluateRowWithContext($b, $wh, $ctx);
                    $remW = (float) $b->remaining_weight;

                    $totW += $remW;
                    $totBoxes += (float) $b->package_count;
                    $totVal += $eval['total_price'];
                    $histVal += $eval['historical_valuation'];
                    $sejourAmount += $eval['sejour_amount'];

                    if ($eval['is_company_stock']) {
                        $companyW += $remW;
                        $companyVal += $eval['total_price'];
                    } elseif ($eval['stock_type'] === Warehouse::STOCK_TYPE_THIRD_PARTY) {
                        $thirdPartyW += $remW;
                        $thirdPartyVal += $eval['total_price'];
                    }

                    $wapSources[$eval['wap_source']] = true;
                    $wapScopes[$eval['wap_scope']] = true;
                    if ($eval['configured_wap'] !== null) {
                        $configuredWaps[(string) $eval['configured_wap']] = $eval['configured_wap'];
                    }
                    if ($eval['wap_date_start']) {
                        $wapStarts[$eval['wap_date_start']] = true;
                    }
                    if ($eval['wap_date_end']) {
                        $wapEnds[$eval['wap_date_end']] = true;
                    }

                    $cleanLot = self::cleanLotNumber($b->reception_tracking_number);
                    if ($cleanLot !== '-') {
                        $cleanLots[$cleanLot] = true;
                    }
                }

                $uniqueSources = array_keys($wapSources);
                $uniqueScopes = array_keys($wapScopes);
                $uniqueWaps = array_values($configuredWaps);
                $uniqueStarts = array_keys($wapStarts);
                $uniqueEnds = array_keys($wapEnds);

                $wap = $totW > 0 ? round($totVal / $totW, 2) : 0.0;

                $result[] = [
                    'stockable_type' => $artInfo['clean_type'],
                    'stockable_id' => $sid,
                    'article_name' => $name,
                    'family_name' => $family,
                    'process_name' => $process,
                    'total_weight' => round($totW, 2),
                    'total_boxes' => round($totBoxes, 2),
                    'total_valuation' => round($totVal, 2),
                    'historical_valuation' => round($histVal, 2),
                    'valuation_delta' => round($totVal - $histVal, 2),
                    'company_weight' => round($companyW, 2),
                    'third_party_weight' => round($thirdPartyW, 2),
                    'company_valuation' => round($companyVal, 2),
                    'third_party_valuation' => round($thirdPartyVal, 2),
                    'sejour_amount' => round($sejourAmount, 2),
                    'wap' => $wap,
                    'configured_wap' => count($uniqueWaps) === 1 ? $uniqueWaps[0] : (count($uniqueWaps) > 1 ? round(array_sum($uniqueWaps) / count($uniqueWaps), 2) : null),
                    'wap_source' => count($uniqueSources) === 1 ? $uniqueSources[0] : (in_array('ongoing', $uniqueSources, true) || in_array('dated', $uniqueSources, true) ? 'mixed' : 'historical'),
                    'wap_scope' => count($uniqueScopes) === 1 ? $uniqueScopes[0] : 'mixed',
                    'wap_date_start' => count($uniqueStarts) === 1 ? $uniqueStarts[0] : null,
                    'wap_date_end' => count($uniqueEnds) === 1 ? $uniqueEnds[0] : null,
                    'lots_count' => count($cleanLots) ?: count($items),
                    'active_lots_preview' => array_slice(array_keys($cleanLots), 0, 10),
                ];
            }

            usort($result, fn ($a, $b) => $b['total_weight'] <=> $a['total_weight']);

            return [
                'date' => $refDateStr,
                'valuation_mode' => $valuationMode,
                'species' => $result,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Return list of inventory sessions for baseline recalculation selection.
     */
    public function inventoryDays()
    {
        $inventories = DB::table('inventories')
            ->select('id', 'date', 'inventory_tracking_number', 'total_weight')
            ->orderBy('date', 'desc')
            ->get();

        $days = [];
        foreach ($inventories as $inv) {
            $tracking = $inv->inventory_tracking_number;
            if (is_string($tracking) && str_starts_with($tracking, '[')) {
                $arr = json_decode($tracking, true);
                $tracking = !empty($arr) ? implode(', ', $arr) : "INV-{$inv->id}";
            }

            $details = DB::table('detail_inventories')
                ->where('inventory_id', $inv->id)
                ->get();

            $whIds = $details->pluck('warehouse_id')->filter()->unique();
            $whList = DB::table('warehouses')
                ->whereIn('id', $whIds)
                ->whereIn('stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
                ->select('id', 'name')
                ->get();

            $days[] = [
                'id' => $inv->id,
                'date' => (string) $inv->date,
                'tracking_number' => $tracking ?: "INV-{$inv->id}",
                'items_count' => $details->count(),
                'total_weight' => (float) $inv->total_weight,
                'warehouses' => $whList,
            ];
        }

        return response()->json(['inventory_days' => $days]);
    }

    /**
     * Preview recalculation without persisting changes.
     */
    public function previewRecalculation(Request $request)
    {
        return response()->json($this->performStockRecalculation($request, false));
    }

    /**
     * Execute recalculation and persist changes in database.
     */
    public function executeRecalculation(Request $request)
    {
        return response()->json($this->performStockRecalculation($request, true));
    }

    /**
     * Core calculation engine for simulation (preview) and execution.
     */
    protected function performStockRecalculation(Request $request, bool $isExecute): array
    {
        $startTime = microtime(true);

        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to') ?: Carbon::now()->toDateString();
        $warehouseIds = $request->input('warehouse_ids', []);
        if (is_string($warehouseIds)) {
            $warehouseIds = array_filter(explode(',', $warehouseIds));
        }
        $warehouseIds = array_values(array_filter(array_map('intval', (array) $warehouseIds)));

        if (!empty($warehouseIds)) {
            $spareWh = Warehouse::whereIn('id', $warehouseIds)->spareParts()->first();
            if ($spareWh) {
                throw ValidationException::withMessages([
                    'warehouse_ids' => [
                        __('Warehouse ":name" is a Spare Parts warehouse and cannot be recalculated with merchandise stock.', [
                            'name' => $spareWh->name,
                        ]),
                    ],
                ]);
            }
        }

        $whQuery = Warehouse::merchandise();
        if (!empty($warehouseIds)) {
            $whQuery->whereIn('id', $warehouseIds);
        }
        $warehouses = $whQuery->get();
        $effectiveWhIds = $warehouses->pluck('id')->all();

        $whLookup = [];
        $whStats = [];
        foreach ($warehouses as $w) {
            $whLookup[$w->id] = $w->name;
            $openBalances = WarehouseBalance::with('operations')
                ->where('warehouse_id', $w->id)
                ->where('warehouse_operation', 'stock_in')
                ->where('is_finished', 0)
                ->get();

            $wBefore = (float) $openBalances->sum('remaining_weight');
            $boxesBefore = (float) $openBalances->sum(function ($b) {
                return max(0.0, (float) $b->package_count - (float) $b->operations->sum('package_count'));
            });
            $valBefore = (float) $openBalances->sum(function ($b) {
                return (float) $b->remaining_weight * (float) $b->unit_price;
            });

            $whStats[$w->id] = [
                'warehouse_id' => $w->id,
                'warehouse_name' => $w->name,
                'weight_before' => $wBefore,
                'weight_after' => $wBefore,
                'weight_diff' => 0.0,
                'boxes_before' => $boxesBefore,
                'boxes_after' => $boxesBefore,
                'boxes_diff' => 0.0,
                'valuation_before' => $valBefore,
                'valuation_after' => $valBefore,
                'status' => 'synced',
            ];
        }

        // Scan balances in scope (merchandise warehouses only)
        $balQuery = WarehouseBalance::where('warehouse_operation', 'stock_in');
        if (!empty($effectiveWhIds)) {
            $balQuery->whereIn('warehouse_id', $effectiveWhIds);
        } else {
            $balQuery->whereRaw('1 = 0');
        }
        if ($dateFrom) {
            $balQuery->where('date', '>=', substr((string) $dateFrom, 0, 10));
        }
        if ($dateTo) {
            $balQuery->where('date', '<=', $this->valuation()->dateUpperBound((string) $dateTo));
        }

        $allBalances = $balQuery->with(['operations'])->get();
        $balancesScanned = $allBalances->count();
        $operationsScanned = 0;
        $balancesUpdated = 0;
        $discrepancies = [];

        foreach ($allBalances as $bal) {
            $ops = $bal->operations;
            $operationsScanned += $ops->count();
            $totalOut = (float) $ops->sum('weight');
            $expectedRemaining = max(0, round((float) $bal->total_weight - $totalOut, 2));
            $currentRemaining = round((float) $bal->remaining_weight, 2);
            $diff = round($expectedRemaining - $currentRemaining, 2);

            $totalOutPackages = (float) $ops->sum('package_count');
            $expectedRemainingPackages = max(0.0, round((float) $bal->package_count - $totalOutPackages, 2));
            $isPackageLot = $bal->isPackageType()
                || ((float) $bal->total_weight <= 0 && (float) $bal->package_count > 0);
            $expectedFinished = $isPackageLot
                ? ($expectedRemainingPackages <= 0 ? 1 : 0)
                : ($expectedRemaining <= 0 ? 1 : 0);
            $statusMismatch = ((int) $bal->is_finished !== $expectedFinished);

            if (abs($diff) > 0.01 || $statusMismatch) {
                $balancesUpdated++;
                $issueType = abs($diff) > 0.01
                    ? ($diff > 0 ? 'Sur-sortie détectée' : 'Sous-sortie détectée')
                    : ($expectedFinished === 0 ? 'Lot emballage rouvert' : 'Lot épuisé à clôturer');

                $discrepancies[] = [
                    'id' => $bal->id,
                    'warehouse_name' => $whLookup[$bal->warehouse_id] ?? ('Chambre ' . $bal->warehouse_id),
                    'lot_number' => self::cleanLotNumber($bal->reception_tracking_number),
                    'article_name' => $bal->stockable_id ? "Article #{$bal->stockable_id}" : 'Poisson',
                    'issue_type' => $issueType,
                    'diff_weight' => $diff,
                    'current_weight' => $currentRemaining,
                    'expected_weight' => $expectedRemaining,
                    'current_packages' => ((int) $bal->is_finished === 0) ? $expectedRemainingPackages : 0.0,
                    'expected_packages' => ($expectedFinished === 0) ? $expectedRemainingPackages : 0.0,
                    'severity' => (abs($diff) > 100 ? 'high' : 'medium'),
                ];

                if (isset($whStats[$bal->warehouse_id])) {
                    $whStats[$bal->warehouse_id]['weight_after'] += $diff;
                    $whStats[$bal->warehouse_id]['weight_diff'] += $diff;
                    $whStats[$bal->warehouse_id]['valuation_after'] += ($diff * (float) $bal->unit_price);
                    if ($statusMismatch) {
                        $boxDelta = ($expectedFinished === 0 ? $expectedRemainingPackages : -$expectedRemainingPackages);
                        $whStats[$bal->warehouse_id]['boxes_after'] += $boxDelta;
                        $whStats[$bal->warehouse_id]['boxes_diff'] += $boxDelta;
                    }
                    $whStats[$bal->warehouse_id]['status'] = 'updated';
                    $whStats[$bal->warehouse_id]['balances_affected'] = ($whStats[$bal->warehouse_id]['balances_affected'] ?? 0) + 1;
                }

                if ($isExecute) {
                    $bal->remaining_weight = $expectedRemaining;
                    $bal->is_finished = (bool) $expectedFinished;
                    $bal->saveQuietly();
                }
            }
        }

        // If executing, recalculate total_weight on affected warehouses
        if ($isExecute) {
            foreach ($warehouses as $w) {
                $w->recalculateTotalWeight();
                $this->broadcastChange('Warehouse', 'updated', $w->id, $w->toArray());
            }
            WarehouseCacheService::bumpVersion();
        }

        foreach ($whStats as $k => $st) {
            $whStats[$k]['boxes_before'] = round($st['boxes_before'], 2);
            $whStats[$k]['boxes_after'] = round(max(0.0, $st['boxes_after']), 2);
            $whStats[$k]['boxes_diff'] = round($whStats[$k]['boxes_after'] - $whStats[$k]['boxes_before'], 2);
            $whStats[$k]['current_weight'] = round($st['weight_before'], 2);
            $whStats[$k]['recalculated_weight'] = round($st['weight_after'], 2);
            $whStats[$k]['current_valuation'] = round($st['valuation_before'], 2);
            $whStats[$k]['recalculated_valuation'] = round($st['valuation_after'], 2);
            $whStats[$k]['valuation_diff'] = round($st['valuation_after'] - $st['valuation_before'], 2);
            $whStats[$k]['balances_affected'] = $st['balances_affected'] ?? 0;
        }

        $totWeightBefore = array_sum(array_column($whStats, 'weight_before'));
        $totWeightAfter = array_sum(array_column($whStats, 'weight_after'));
        $totValBefore = array_sum(array_column($whStats, 'valuation_before'));
        $totValAfter = array_sum(array_column($whStats, 'valuation_after'));

        $duration = round(microtime(true) - $startTime, 2);

        return [
            'success' => true,
            'mode' => $isExecute ? 'execute' : 'preview',
            'duration_seconds' => $duration,
            'periods' => [
                [
                    'date_from' => $dateFrom ?: '2021-01-01',
                    'date_to' => $dateTo,
                    'description' => "Recalcul du {$dateFrom} au {$dateTo}",
                    'balances_count' => $balancesScanned,
                    'operations_count' => $operationsScanned,
                ]
            ],
            'warehouses' => array_values($whStats),
            'summary' => [
                'balances_scanned' => $balancesScanned,
                'balances_updated' => $balancesUpdated,
                'operations_scanned' => $operationsScanned,
                'weight_before' => round($totWeightBefore, 2),
                'weight_after' => round($totWeightAfter, 2),
                'weight_diff' => round($totWeightAfter - $totWeightBefore, 2),
                'valuation_before' => round($totValBefore, 2),
                'valuation_after' => round($totValAfter, 2),
                'valuation_diff' => round($totValAfter - $totValBefore, 2),
                'discrepancies_count' => count($discrepancies),
            ],
            'discrepancies' => $discrepancies,
        ];
    }

    /**
     * Hierarchical Cold Storage & Traceability Stock Matrix (Modeled on Congélation Villamar stock/list/local)
     * Provides 3-level tree: Chamber -> Species & Caisse Packaging -> Individual Lots & BRs.
     * Supports lazy `include_lots=false` (omits lots[] arrays while preserving 100% accurate chamber/species/KPI summaries).
     * Separates Company Stock (with Article-Type WAP Valuation + optional Séjour) from Client/Partner Stock (with Partner links & Séjour).
     */
    public function hierarchicalStock(Request $request)
    {
        $valService = $this->valuation();
        $filters = $valService->parseFilterParams($request);
        $includeLots = $request->boolean('without_lots')
            ? false
            : ($request->has('include_lots') ? $request->boolean('include_lots') : true);

        $payload = WarehouseCacheService::remember('hierarchical_stock', [
            'filters' => $filters,
            'include_lots' => $includeLots,
        ], function () use ($valService, $filters, $includeLots) {
            $refDateStr = $filters['date'];
            $isHistorical = $filters['is_historical'];
            $valuationMode = $filters['valuation_mode'];
            $search = $filters['search'];

            $allWarehousesMeta = $valService->loadWarehousesMeta();
            $filteredChambers = $valService->filterWarehouseMeta($allWarehousesMeta, $filters);

            $allowedWhIds = [];
            foreach ($filteredChambers as $whId => $whMeta) {
                if (!DetailStockRegimeValidator::isPackagingWarehouse($whMeta)) {
                    $allowedWhIds[] = $whId;
                }
            }

            $catalog = $valService->loadStockableCatalog();
            $ctx = $valService->prepareValuationContext($refDateStr, $valuationMode, $allWarehousesMeta);

            $dateUpper = $valService->dateUpperBound($refDateStr);
            $hasWhRestriction = ($filters['stock_regime'] !== 'all')
                || !empty($filters['warehouse_ids'])
                || !empty($filters['client_id'])
                || !empty($filters['supplier_id']);

            $rows = empty($allowedWhIds)
                ? collect()
                : DB::table('warehouse_balances')
                    ->where('warehouse_operation', 'stock_in')
                    ->whereNull('deleted_at')
                    ->where('remaining_weight', '>', 0)
                    ->where('date', '<=', $dateUpper)
                    ->whereIn('warehouse_id', $allowedWhIds)
                    ->when(!empty($filters['article_types']), fn ($q) => $this->applyArticleTypesFilter($q, $filters['article_types']))
                    ->get([
                        'id', 'warehouse_id', 'stockable_type', 'stockable_id', 'package_type_id',
                        'reception_tracking_number', 'date', 'total_weight', 'remaining_weight',
                        'package_count', 'unit_price', 'total_price', 'supplier_name',
                        'origin_name', 'fishery_name',
                    ]);

            $chambersTree = [];
            $grandTotalWeight = 0.0;
            $grandTotalBoxes = 0.0;
            $grandTotalValuation = 0.0;
            $grandHistoricalValuation = 0.0;
            $companyWeight = 0.0;
            $thirdPartyWeight = 0.0;
            $companyBoxes = 0.0;
            $thirdPartyBoxes = 0.0;
            $companyValuation = 0.0;
            $companyHistoricalValuation = 0.0;
            $thirdPartyValuation = 0.0;
            $wapConfiguredWeight = 0.0;
            $wapConfiguredValuation = 0.0;
            $companySejourAmount = 0.0;
            $clientSejourAmount = 0.0;
            $totalManipulationFee = 0.0;
            $stayDaysSum = 0.0;
            $stayCount = 0;
            $allSpeciesSet = [];
            $fefoAlertLots = [];
            $searchNeedle = $search !== '' ? mb_strtolower($search) : null;

            foreach ($rows as $b) {
                $whId = (int) $b->warehouse_id;
                $whMeta = $allWarehousesMeta[$whId] ?? null;
                if (!$whMeta || DetailStockRegimeValidator::isPackagingWarehouse($whMeta) || !in_array($whMeta['stock_type'], Warehouse::MERCHANDISE_STOCK_TYPES, true)) {
                    continue;
                }

                $stockableId = (int) $b->stockable_id;
                $artInfo = $valService->resolveStockableInfo((string) $b->stockable_type, $stockableId, $catalog);
                $stockableType = $artInfo['clean_type'];
                $fishName = $artInfo['name'] ?: ("Article #{$stockableId}");
                $trackingNum = self::cleanLotNumber($b->reception_tracking_number);

                if ($searchNeedle !== null) {
                    $haystack = mb_strtolower(implode(' ', array_filter([
                        $whMeta['name'],
                        $whMeta['client_name'],
                        $whMeta['supplier_name'],
                        $fishName,
                        $trackingNum,
                        $b->supplier_name,
                        $b->origin_name,
                        $b->fishery_name,
                    ])));
                    if (!str_contains($haystack, $searchNeedle)) {
                        continue;
                    }
                }

                $sejourMeta = $ctx['sejour_meta_by_wh'][$whId] ?? [
                    'has_sejour' => false,
                    'operation_service_fee' => 0.0,
                    'sejour_status' => 'none',
                    'sejour_daily_rate' => 0.0,
                    'sejour_service_fee' => 0.0,
                    'sejour_weight_unit' => 1000,
                    'sejour_rate_start' => null,
                    'sejour_rate_end' => null,
                ];

                if (!isset($chambersTree[$whId])) {
                    $meta = $this->getChamberFloorplanMetadata($whId);
                    $chambersTree[$whId] = array_merge([
                        'id' => $whMeta['id'],
                        'name' => $whMeta['name'],
                        'num_chambre' => $meta['num'],
                        'category_name' => $whMeta['category_name'],
                        'warehouse_type' => $whMeta['warehouse_type'],
                        'stock_type' => $whMeta['stock_type'],
                        'stock_regime' => $whMeta['stock_regime'],
                        'client_id' => $whMeta['client_id'],
                        'supplier_id' => $whMeta['supplier_id'],
                        'client_name' => $whMeta['client_name'],
                        'supplier_name' => $whMeta['supplier_name'],
                        'partner_name' => $whMeta['partner_name'],
                        'partner_type' => $whMeta['partner_type'],
                        'client' => $whMeta['client'],
                        'supplier' => $whMeta['supplier'],
                        'target_temperature' => $meta['temp'],
                        'temperature_status' => 'optimal',
                        'zone_type' => $meta['type'],
                        'max_capacity_kg' => $meta['max_weight'],
                        'occupancy_percentage' => 0,
                        'floorplan_x' => $meta['x'],
                        'floorplan_y' => $meta['y'],
                        'floorplan_width' => $meta['width'],
                        'floorplan_height' => $meta['height'],
                        'total_weight' => 0.0,
                        'total_boxes' => 0.0,
                        'total_valuation' => 0.0,
                        'historical_valuation' => 0.0,
                        'valuation_delta' => 0.0,
                        'sejour_amount' => 0.0,
                        'sejour_manipulation_fee' => 0.0,
                        'avg_stay_days' => 0.0,
                        'wap_configured_pct' => 0.0,
                        '_wap_configured_weight' => 0.0,
                        '_stay_days_sum' => 0.0,
                        'species_count' => 0,
                        'lots_count' => 0,
                        '_species_map' => [],
                    ], $sejourMeta);
                }

                $packageId = $b->package_type_id ? (int) $b->package_type_id : 1;
                $pkgKey = "{$stockableId}_{$packageId}";
                $familyName = $artInfo['family_name_fr'] ?: 'Pelagique';
                $familyColor = $artInfo['family_color'] ?: '#00897B';
                $pkgInfo = $catalog['package'][$packageId] ?? null;
                $pkgName = $pkgInfo ? ($pkgInfo['name'] ?? "Caisse {$packageId}") : "Caisse {$packageId}";
                $pkgSize = $pkgInfo ? (float) ($pkgInfo['size'] ?? 20.0) : 20.0;

                $remWeight = (float) $b->remaining_weight;
                $boxes = (float) $b->package_count;
                if ($boxes <= 0 && $pkgSize > 0) {
                    $boxes = round($remWeight / $pkgSize, 2);
                }

                $eval = $valService->evaluateRowWithContext($b, $whMeta, $ctx);
                $price = $eval['total_price'];
                $histPrice = $eval['historical_valuation'];
                $ageDays = $eval['storage_age_days'];

                if (!isset($chambersTree[$whId]['_species_map'][$pkgKey])) {
                    $chambersTree[$whId]['_species_map'][$pkgKey] = [
                        'stockable_id' => $stockableId,
                        'stockable_type' => $stockableType,
                        'name' => $fishName,
                        'family_name' => $familyName,
                        'family_color' => $familyColor,
                        'package_type_id' => $packageId,
                        'package_name' => $pkgName,
                        'package_size' => $pkgSize,
                        'total_weight' => 0.0,
                        'total_boxes' => 0.0,
                        'total_valuation' => 0.0,
                        'historical_valuation' => 0.0,
                        'valuation_delta' => 0.0,
                        'avg_unit_price' => 0.0,
                        'configured_wap' => $eval['configured_wap'],
                        'wap_source' => $eval['wap_source'],
                        'wap_scope' => $eval['wap_scope'],
                        'wap_date_start' => $eval['wap_date_start'],
                        'wap_date_end' => $eval['wap_date_end'],
                        'sejour_amount' => 0.0,
                        'chamber_percentage' => 0.0,
                        'lots_count' => 0,
                        'lots' => [],
                    ];
                    $allSpeciesSet[$stockableId] = true;
                }

                if ($includeLots || $ageDays >= 90) {
                    $lotRow = $this->formatEvaluatedLotRow($b, $whMeta, $eval, $artInfo, $pkgInfo, $boxes, $trackingNum);
                    if ($ageDays >= 90) {
                        $fefoAlertLots[] = array_merge($lotRow, [
                            'chamber_name' => $whMeta['name'],
                            'chamber_id' => $whMeta['id'],
                            'species_name' => $fishName,
                            'is_critical' => $ageDays >= 180,
                        ]);
                    }
                    if ($includeLots) {
                        $chambersTree[$whId]['_species_map'][$pkgKey]['lots'][] = $lotRow;
                    }
                }

                $chambersTree[$whId]['_species_map'][$pkgKey]['total_weight'] += $remWeight;
                $chambersTree[$whId]['_species_map'][$pkgKey]['total_boxes'] += $boxes;
                $chambersTree[$whId]['_species_map'][$pkgKey]['total_valuation'] += $price;
                $chambersTree[$whId]['_species_map'][$pkgKey]['historical_valuation'] += $histPrice;
                $chambersTree[$whId]['_species_map'][$pkgKey]['sejour_amount'] += $eval['sejour_amount'];
                $chambersTree[$whId]['_species_map'][$pkgKey]['lots_count']++;

                $chambersTree[$whId]['total_weight'] += $remWeight;
                $chambersTree[$whId]['total_boxes'] += $boxes;
                $chambersTree[$whId]['total_valuation'] += $price;
                $chambersTree[$whId]['historical_valuation'] += $histPrice;
                $chambersTree[$whId]['sejour_amount'] += $eval['sejour_amount'];
                $chambersTree[$whId]['sejour_manipulation_fee'] += $eval['sejour_manipulation_fee'];
                $chambersTree[$whId]['_stay_days_sum'] += $ageDays;
                if ($eval['is_wap_configured']) {
                    $chambersTree[$whId]['_wap_configured_weight'] += $remWeight;
                }
                $chambersTree[$whId]['lots_count']++;

                $grandTotalWeight += $remWeight;
                $grandTotalBoxes += $boxes;
                $grandTotalValuation += $price;
                $grandHistoricalValuation += $histPrice;
                $totalManipulationFee += $eval['sejour_manipulation_fee'];
                $stayDaysSum += $ageDays;
                $stayCount++;

                if ($eval['is_company_stock']) {
                    $companyWeight += $remWeight;
                    $companyBoxes += $boxes;
                    $companyValuation += $price;
                    $companyHistoricalValuation += $histPrice;
                    $companySejourAmount += $eval['sejour_amount'];
                    if ($eval['is_wap_configured']) {
                        $wapConfiguredWeight += $remWeight;
                        $wapConfiguredValuation += $price;
                    }
                } elseif ($eval['stock_type'] === Warehouse::STOCK_TYPE_THIRD_PARTY) {
                    $thirdPartyWeight += $remWeight;
                    $thirdPartyBoxes += $boxes;
                    $thirdPartyValuation += $price;
                    $clientSejourAmount += $eval['sejour_amount'];
                }
            }

            $formattedChambers = [];
            $companyChambersCount = 0;
            $thirdPartyChambersCount = 0;
            $sejourChambersCount = 0;

            foreach ($chambersTree as $whData) {
                $speciesList = array_values($whData['_species_map']);
                foreach ($speciesList as &$sp) {
                    $sp['total_weight'] = round($sp['total_weight'], 2);
                    $sp['total_boxes'] = round($sp['total_boxes'], 2);
                    $sp['total_valuation'] = round($sp['total_valuation'], 2);
                    $sp['historical_valuation'] = round($sp['historical_valuation'], 2);
                    $sp['valuation_delta'] = round($sp['total_valuation'] - $sp['historical_valuation'], 2);
                    $sp['sejour_amount'] = round($sp['sejour_amount'], 2);
                    $sp['avg_unit_price'] = $sp['total_weight'] > 0 ? round($sp['total_valuation'] / $sp['total_weight'], 2) : 0;
                    $sp['chamber_percentage'] = $whData['total_weight'] > 0 ? round(($sp['total_weight'] / $whData['total_weight']) * 100, 1) : 0;
                    if (!empty($sp['lots'])) {
                        usort($sp['lots'], fn ($a, $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')) ?: ($b['id'] <=> $a['id']));
                    }
                }
                unset($sp);

                usort($speciesList, fn ($a, $b) => $b['total_weight'] <=> $a['total_weight']);

                $whData['total_weight'] = round($whData['total_weight'], 2);
                $whData['total_boxes'] = round($whData['total_boxes'], 2);
                $whData['total_valuation'] = round($whData['total_valuation'], 2);
                $whData['historical_valuation'] = round($whData['historical_valuation'], 2);
                $whData['valuation_delta'] = round($whData['total_valuation'] - $whData['historical_valuation'], 2);
                $whData['sejour_amount'] = round($whData['sejour_amount'], 2);
                $whData['sejour_manipulation_fee'] = round($whData['sejour_manipulation_fee'], 2);
                $whData['avg_stay_days'] = $whData['lots_count'] > 0 ? round($whData['_stay_days_sum'] / $whData['lots_count'], 1) : 0.0;
                $whData['wap_configured_pct'] = $whData['total_weight'] > 0 ? round(($whData['_wap_configured_weight'] / $whData['total_weight']) * 100, 1) : 0.0;
                $whData['species_count'] = count($speciesList);
                $whData['occupancy_percentage'] = $whData['max_capacity_kg'] > 0 ? min(100, round(($whData['total_weight'] / $whData['max_capacity_kg']) * 100, 1)) : 0;
                $whData['species'] = $speciesList;
                unset($whData['_species_map'], $whData['_wap_configured_weight'], $whData['_stay_days_sum']);

                if ($whData['total_weight'] > 0) {
                    $formattedChambers[] = $whData;
                    if ($whData['stock_type'] === Warehouse::STOCK_TYPE_THIRD_PARTY) {
                        $thirdPartyChambersCount++;
                    } elseif ($whData['stock_type'] === Warehouse::STOCK_TYPE_COMPANY) {
                        $companyChambersCount++;
                    }
                    if ($whData['has_sejour']) {
                        $sejourChambersCount++;
                    }
                }
            }

            usort($formattedChambers, fn ($a, $b) => $b['total_weight'] <=> $a['total_weight']);

            usort($fefoAlertLots, fn ($a, $b) => $b['storage_age_days'] <=> $a['storage_age_days']);
            $topFefoAlerts = array_slice($fefoAlertLots, 0, 25);

            // Fetch Emballage Consumables from carton/PackageType source warehouses (slim DB::table + single ops sum)
            $emballages = [];
            $includeEmballages = in_array($filters['stock_regime'], ['all', Warehouse::STOCK_TYPE_COMPANY], true)
                && empty($filters['client_id'])
                && empty($filters['supplier_id']);
            $emballageWhIds = [];
            if ($includeEmballages) {
                $emballageWhIds = SecondaryPackagingService::applyPackagingWarehouseScope(
                    Warehouse::query()->whereNull('deleted_at')
                )->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            if (!empty($emballageWhIds)) {
                $embRows = DB::table('warehouse_balances')
                    ->whereIn('warehouse_id', $emballageWhIds)
                    ->where('warehouse_operation', 'stock_in')
                    ->where('is_finished', false)
                    ->whereNull('deleted_at')
                    ->where(function ($q) {
                        $q->where('remaining_weight', '>', 0)
                          ->orWhere('package_count', '>', 0);
                    })
                    ->where('date', '<=', $dateUpper)
                    ->get(['id', 'stockable_id', 'stockable_type', 'remaining_weight', 'package_count']);

                $embOutPkgs = [];
                if ($embRows->isNotEmpty()) {
                    $embIds = $embRows->pluck('id')->all();
                    $embOutPkgs = DB::table('warehouse_balance_operations')
                        ->whereIn('warehouse_balance_id', $embIds)
                        ->whereNull('deleted_at')
                        ->groupBy('warehouse_balance_id')
                        ->selectRaw('warehouse_balance_id, COALESCE(SUM(package_count), 0) as out_pkgs')
                        ->pluck('out_pkgs', 'warehouse_balance_id')
                        ->all();
                }

                $embMap = [
                    'Cartons' => ['name' => 'Cartons', 'qty' => 0.0, 'unit' => 'Unités'],
                    'Plastiques' => ['name' => 'Plastiques', 'qty' => 0.0, 'unit' => 'Unités'],
                    'Feuillard' => ['name' => 'Feuillard', 'qty' => 0.0, 'unit' => 'Rouleaux'],
                    'Cellophane' => ['name' => 'Cellophane', 'qty' => 0.0, 'unit' => 'Rouleaux'],
                    'Palettes' => ['name' => 'Palettes', 'qty' => 0.0, 'unit' => 'Unités'],
                ];

                foreach ($embRows as $eb) {
                    $pkg = $catalog['package'][(int) $eb->stockable_id] ?? null;
                    $name = $pkg ? ($pkg['name'] ?? 'Autre') : ($valService->resolveStockableInfo((string) $eb->stockable_type, (int) $eb->stockable_id, $catalog)['name'] ?? 'Autre');
                    $matchedKey = null;
                    foreach (array_keys($embMap) as $k) {
                        if (stripos($name, $k) !== false) {
                            $matchedKey = $k;
                            break;
                        }
                    }
                    if ($matchedKey) {
                        $outP = (float) ($embOutPkgs[(int) $eb->id] ?? 0.0);
                        $qty = (float) $eb->remaining_weight > 0
                            ? (float) $eb->remaining_weight
                            : max(0.0, (float) $eb->package_count - $outP);
                        $embMap[$matchedKey]['qty'] += $qty;
                    }
                }

                foreach ($embMap as $type => $data) {
                    $emballages[] = [
                        'type' => $type,
                        'name' => $data['name'],
                        'total_quantity' => round($data['qty'], 2),
                        'unit' => $data['unit'],
                    ];
                }
            }

            $wapConfiguredPct = $companyWeight > 0 ? round(($wapConfiguredWeight / $companyWeight) * 100, 1) : 0.0;
            $historicalFallbackPct = $companyWeight > 0 ? round(100 - $wapConfiguredPct, 1) : 0.0;

            return [
                'date' => $refDateStr,
                'is_historical' => $isHistorical,
                'valuation_mode' => $valuationMode,
                'summary' => [
                    'total_weight' => round($grandTotalWeight, 2),
                    'total_boxes' => round($grandTotalBoxes, 2),
                    'total_valuation' => round($grandTotalValuation, 2),
                    'total_historical_valuation' => round($grandHistoricalValuation, 2),
                    'historical_valuation' => round($grandHistoricalValuation, 2),
                    'valuation_delta' => round($grandTotalValuation - $grandHistoricalValuation, 2),
                    'chambers_count' => count($formattedChambers),
                    'species_count' => count($allSpeciesSet),
                    'aged_lots_count' => count($fefoAlertLots),
                    'company_chambers_count' => $companyChambersCount,
                    'third_party_chambers_count' => $thirdPartyChambersCount,
                    'company_weight' => round($companyWeight, 2),
                    'third_party_weight' => round($thirdPartyWeight, 2),
                    'company_boxes' => round($companyBoxes, 2),
                    'third_party_boxes' => round($thirdPartyBoxes, 2),
                    'company_valuation' => round($companyValuation, 2),
                    'company_historical_valuation' => round($companyHistoricalValuation, 2),
                    'company_valuation_delta' => round($companyValuation - $companyHistoricalValuation, 2),
                    'third_party_valuation' => round($thirdPartyValuation, 2),
                    'client_valuation' => round($thirdPartyValuation, 2),
                    'wap_configured_weight' => round($wapConfiguredWeight, 2),
                    'wap_configured_valuation' => round($wapConfiguredValuation, 2),
                    'wap_configured_pct' => $wapConfiguredPct,
                    'historical_fallback_pct' => $historicalFallbackPct,
                    'sejour_chambers_count' => $sejourChambersCount,
                    'company_sejour_amount' => round($companySejourAmount, 2),
                    'client_sejour_amount' => round($clientSejourAmount, 2),
                    'total_sejour_amount' => round($companySejourAmount + $clientSejourAmount, 2),
                    'total_manipulation_fee' => round($totalManipulationFee, 2),
                    'avg_stay_days' => $stayCount > 0 ? round($stayDaysSum / $stayCount, 1) : 0.0,
                ],
                'fefo_alerts' => $topFefoAlerts,
                'chambers' => $formattedChambers,
                'emballages' => $emballages,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Hub Endpoint 1: Inventory checkpoint markers for VCalendar dots & range presets.
     * GET /api/warehouses/hub/inventory-markers
     */
    public function warehouseHubInventoryMarkers(Request $request)
    {
        $scope = (string) $request->input('scope', 'company');
        $warehouseIds = $this->hub()->parseWarehouseIds($request->input('warehouse_ids', []));

        return response()->json(
            $this->hub()->getInventoryMarkers($scope, $warehouseIds)
        );
    }

    /**
     * Hub Endpoint 2: Hierarchical Overview (Tier 1 Family/Category -> Tier 2 Species/Article + KPIs).
     * GET /api/warehouses/hub/overview
     */
    public function warehouseHubOverview(Request $request)
    {
        return response()->json(
            $this->hub()->getOverview($request->only([
                'scope',
                'warehouse_ids',
                'article_category',
                'client_id',
                'status',
                'valuation_mode',
                'date_start',
                'date_end',
                'search',
            ]))
        );
    }

    /**
     * Hub Endpoint 3: Tier 3 Balance Lots for one Article.
     * GET /api/warehouses/hub/article-balances
     */
    public function warehouseHubArticleBalances(Request $request)
    {
        $validated = $request->validate([
            'stockable_type' => 'required|string|in:FishType,GuanoType,PackageType',
            'stockable_id' => 'required|integer|min:1',
        ]);

        $params = array_merge($request->only([
            'scope',
            'warehouse_ids',
            'client_id',
            'status',
            'valuation_mode',
            'date_start',
            'date_end',
            'search',
        ]), $validated);

        return response()->json(
            $this->hub()->getArticleBalances($params)
        );
    }

    /**
     * Hub Endpoint 4: Tier 4 Chronological Balance Timeline & Running Balance Ledger.
     * GET /api/warehouses/hub/balance-timeline/{balance}
     */
    public function warehouseHubBalanceTimeline(Request $request, $balance)
    {
        $balanceId = $balance instanceof WarehouseBalance ? (int) $balance->id : (int) $balance;
        $payload = $this->hub()->getBalanceTimeline($balanceId, $request->only([
            'date_start',
            'date_end',
            'valuation_mode',
        ]));

        if ($payload === null) {
            abort(404, 'Warehouse balance not found');
        }

        return response()->json($payload);
    }

    /**
     * Hub Endpoint 5: Period Statistics Over Time (Stock In/Out, Live WAP Valuation Series, & Ledger).
     * GET /api/warehouses/hub/statistics
     */
    public function warehouseHubStatistics(Request $request)
    {
        return response()->json(
            $this->hub()->getStatistics($request->only([
                'scope',
                'warehouse_ids',
                'article_category',
                'client_id',
                'valuation_mode',
                'date_start',
                'date_end',
                'granularity',
                'direction',
                'search',
            ]))
        );
    }

    /**
     * Hub Endpoint 6: Article WAP Evolution History & Configured Rules Overlay.
     * GET /api/warehouses/hub/article-wap-history
     */
    public function warehouseHubArticleWapHistory(Request $request)
    {
        $validated = $request->validate([
            'stockable_type' => 'required|string|in:FishType,GuanoType,PackageType,App\\Models\\FishType,App\\Models\\GuanoType,App\\Models\\PackageType',
            'stockable_id' => 'required|integer|min:1',
        ]);

        $params = array_merge($request->only([
            'scope',
            'warehouse_ids',
            'client_id',
            'date_start',
            'date_end',
            'granularity',
        ]), $validated);

        return response()->json(
            $this->hub()->getArticleWapHistory($params)
        );
    }

    /**
     * Hub Endpoint 7: Multi-Article & Multi-Client WAP Analytics Filter Options & Smart Defaults.
     * GET /api/warehouses/hub/wap-analytics/filters
     */
    public function warehouseHubWapAnalyticsFilters()
    {
        return response()->json(
            $this->hub()->getWapAnalyticsFilters()
        );
    }

    /**
     * Hub Endpoint 8: Multi-Article x Multi-Client WAP Analytics Over Time.
     * GET /api/warehouses/hub/wap-analytics
     */
    public function warehouseHubWapAnalytics(Request $request)
    {
        return response()->json(
            $this->hub()->getWapAnalytics($request->only([
                'articles',
                'client_ids',
                'data_source',
                'date_start',
                'date_end',
                'granularity',
            ]))
        );
    }
}
