<?php

namespace App\Http\Controllers;

use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailProductionPackage;
use App\Models\Charge;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\FiscalYearClosing;
use App\Models\Fishery;
use App\Models\Origin;
use App\Models\Supplier;
use App\Models\FishProcessType;
use App\Models\StockLotMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\PackageSecondaryConfig;
use App\Rules\WarehouseStockScopeRule;
use App\Services\PlafondService;
use App\Services\Stock\StockLotLedgerService;
use App\Support\DetailTotalsSummaryHelper;
use App\Support\DetailStockRegimeValidator;
use App\Support\FishProcessTypeFilterHelper;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ProductionController extends Controller
{
    use BroadcastsModelChanges;
    /**
     * Production analytics: 4 stacked bar series + yield line series per fish_process_type.
     */
    public function analytics(Request $request)
    {
        $dateStart = $request->input('date_start');
        $dateEnd = $request->input('date_end');
        $mode = $request->input('mode', 'daily'); // daily | monthly | yearly

        // ── Serie 1: Fresh Reception (Kg) from charges with is_production=true ──
        $freshQuery = DB::table('detail_charges')
            ->join('charges', 'detail_charges.charge_id', '=', 'charges.id')
            ->join('charge_categories', 'charges.charge_category_id', '=', 'charge_categories.id')
            ->join('fish_types', function ($join) {
                $join->on('detail_charges.stockable_id', '=', 'fish_types.id')
                    ->whereIn('detail_charges.stockable_type', ['FishType', 'App\\Models\\FishType']);
            })
            ->whereNull('detail_charges.deleted_at')
            ->whereNull('charges.deleted_at')
            ->whereNull('charge_categories.deleted_at')
            ->where('charge_categories.is_production', true)
            ->where('fish_types.type', 'fresh');

        if ($dateStart && $dateEnd) {
            $freshQuery->whereBetween('charges.date', [$dateStart, $dateEnd]);
        }

        $freshDateExpr = $this->dateGroupExpr('charges.date', $mode);
        $freshData = $freshQuery->select(DB::raw("$freshDateExpr as date_key"), DB::raw('COALESCE(SUM(detail_charges.weight), 0) as total_weight'))
            ->groupBy('date_key')
            ->pluck('total_weight', 'date_key')
            ->toArray();

        // ── Serie 2: Frozen Production (Kg) from productions ──
        $frozenQuery = DB::table('detail_productions')
            ->join('productions', 'detail_productions.production_id', '=', 'productions.id')
            ->join('fish_types', function ($join) {
                $join->on('detail_productions.stockable_id', '=', 'fish_types.id')
                    ->whereIn('detail_productions.stockable_type', ['FishType', 'App\\Models\\FishType']);
            })
            ->whereNull('detail_productions.deleted_at')
            ->whereNull('productions.deleted_at')
            ->where('fish_types.type', 'frozen');

        if ($dateStart && $dateEnd) {
            $frozenQuery->whereBetween('productions.date', [$dateStart, $dateEnd]);
        }

        $frozenDateExpr = $this->dateGroupExpr('productions.date', $mode);
        $frozenData = $frozenQuery->select(DB::raw("$frozenDateExpr as date_key"), DB::raw('COALESCE(SUM(detail_productions.weight), 0) as total_weight'))
            ->groupBy('date_key')
            ->pluck('total_weight', 'date_key')
            ->toArray();

        // ── Serie 3: Guano Production (Kg) from productions ──
        $guanoQuery = DB::table('detail_productions')
            ->join('productions', 'detail_productions.production_id', '=', 'productions.id')
            ->whereNull('detail_productions.deleted_at')
            ->whereNull('productions.deleted_at')
            ->whereIn('detail_productions.stockable_type', ['GuanoType', 'App\\Models\\GuanoType']);

        if ($dateStart && $dateEnd) {
            $guanoQuery->whereBetween('productions.date', [$dateStart, $dateEnd]);
        }

        $guanoDateExpr = $this->dateGroupExpr('productions.date', $mode);
        $guanoData = $guanoQuery->select(DB::raw("$guanoDateExpr as date_key"), DB::raw('COALESCE(SUM(detail_productions.weight), 0) as total_weight'))
            ->groupBy('date_key')
            ->pluck('total_weight', 'date_key')
            ->toArray();

        // ── Merge all date keys and compute Equilibrium ──
        $allKeys = collect(array_merge(
            array_keys($freshData),
            array_keys($frozenData),
            array_keys($guanoData)
        ))->unique()->sort()->values();

        $series = [
            'fresh_reception' => [],
            'frozen_production' => [],
            'guano_production' => [],
            'equilibrium' => [],
        ];

        foreach ($allKeys as $key) {
            $fresh = round((float) ($freshData[$key] ?? 0), 2);
            $frozen = round((float) ($frozenData[$key] ?? 0), 2);
            $guano = round((float) ($guanoData[$key] ?? 0), 2);
            $equilibrium = round(($frozen + $guano) - $fresh, 2);

            $series['fresh_reception'][] = ['x' => $key, 'y' => $fresh];
            $series['frozen_production'][] = ['x' => $key, 'y' => $frozen];
            $series['guano_production'][] = ['x' => $key, 'y' => $guano];
            $series['equilibrium'][] = ['x' => $key, 'y' => $equilibrium, 'label' => $equilibrium >= 0 ? 'surplus' : 'shortage'];
        }

        // ── Yield series per fish_process_type (line chart, %) ──
        $processTypes = FishProcessType::select('id', 'name', 'productivity_color')->get();
        $yieldSeries = [];

        foreach ($processTypes as $pt) {
            // Frozen production weight by date, filtered by fish_process_type
            $prodByPt = DB::table('detail_productions')
                ->join('productions', 'detail_productions.production_id', '=', 'productions.id')
                ->join('fish_types', function ($join) use ($pt) {
                    $join->on('detail_productions.stockable_id', '=', 'fish_types.id')
                        ->whereIn('detail_productions.stockable_type', ['FishType', 'App\\Models\\FishType'])
                        ->where('fish_types.fish_process_type_id', '=', $pt->id);
                })
                ->whereNull('detail_productions.deleted_at')
                ->whereNull('productions.deleted_at')
                ->where('fish_types.type', 'frozen');

            if ($dateStart && $dateEnd) {
                $prodByPt->whereBetween('productions.date', [$dateStart, $dateEnd]);
            }

            $prodPtData = $prodByPt->select(
                DB::raw("{$frozenDateExpr} as date_key"),
                DB::raw('COALESCE(SUM(detail_productions.weight), 0) as total_weight')
            )->groupBy('date_key')->pluck('total_weight', 'date_key')->toArray();

            // Fresh charge weight by date, filtered by fish_process_type
            $chargByPt = DB::table('detail_charges')
                ->join('charges', 'detail_charges.charge_id', '=', 'charges.id')
                ->join('charge_categories', 'charges.charge_category_id', '=', 'charge_categories.id')
                ->join('fish_types', function ($join) use ($pt) {
                    $join->on('detail_charges.stockable_id', '=', 'fish_types.id')
                        ->whereIn('detail_charges.stockable_type', ['FishType', 'App\\Models\\FishType'])
                        ->where('fish_types.fish_process_type_id', '=', $pt->id);
                })
                ->whereNull('detail_charges.deleted_at')
                ->whereNull('charges.deleted_at')
                ->whereNull('charge_categories.deleted_at')
                ->where('charge_categories.is_production', true)
                ->where('fish_types.type', 'fresh');

            if ($dateStart && $dateEnd) {
                $chargByPt->whereBetween('charges.date', [$dateStart, $dateEnd]);
            }

            $chargPtData = $chargByPt->select(
                DB::raw("{$freshDateExpr} as date_key"),
                DB::raw('COALESCE(SUM(detail_charges.weight), 0) as total_weight')
            )->groupBy('date_key')->pluck('total_weight', 'date_key')->toArray();

            // Calculate yield per date point: (production / charge) * 100
            $ptKeys = collect(array_merge(array_keys($prodPtData), array_keys($chargPtData)))->unique()->sort()->values();
            $data = [];
            $hasData = false;

            foreach ($allKeys as $key) {
                $chargeW = (float) ($chargPtData[$key] ?? 0);
                $prodW = (float) ($prodPtData[$key] ?? 0);
                $yield = $chargeW > 0 ? round(($prodW / $chargeW) * 100, 2) : 0;
                $data[] = ['x' => $key, 'y' => $yield];
                if ($prodW > 0 || $chargeW > 0)
                    $hasData = true;
            }

            // Only include process types that have data
            if ($hasData) {
                $yieldSeries[] = [
                    'name' => $pt->name,
                    'color' => $pt->productivity_color ?: '#FF9800',
                    'data' => $data,
                ];
            }
        }

        $series['yield_series'] = $yieldSeries;

        return response()->json($series);
    }

    /**
     * Helper: get the SQL expression to group dates by mode.
     */
    private function dateGroupExpr(string $column, string $mode): string
    {
        return match ($mode) {
            'monthly' => "DATE_FORMAT($column, '%Y-%m')",
            'yearly' => "YEAR($column)",
            default => "DATE($column)",
        };
    }

    public function index(Request $request)
    {
        $query = Production::with([
            'productionCategory',
            'supplier',
            'client',
            'fishery',
            'ship',
            'origin',
            'charge',
            'supplierInvoice',
            'clientInvoice',
            'qualityControls:id,production_id,charge_id,shipping_id,reference_code,overall_grade,decision,approval_status,conformity_status,conformity_score,inspection_date',
            'detailProductions.detailProductionCategory',
            'detailProductions.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailProductions.warehouse',
            'detailProductions.packageType',
            'detailProductions.truck',
            'detailProductionPackages.packageType',
            'detailProductionPackages.warehouse',
        ]);

        $fishProcessTypeIds = FishProcessTypeFilterHelper::parseProcessTypeIds($request);
        $isDetailFiltered = !empty($fishProcessTypeIds);

        FishProcessTypeFilterHelper::applyFishProcessTypeFilter(
            $query,
            'detailProductions',
            'detail_productions',
            $fishProcessTypeIds
        );

        if ($request->filled('date_start') && $request->filled('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        } elseif ($request->filled('per_page') || $request->filled('page')) {
            $perPage = max(1, (int) $request->input('per_page', 50));
            $page = max(1, (int) $request->input('page', 1));
            $productions = $query->orderBy('date', 'desc')->paginate($perPage, ['*'], 'page', $page)->items();
            return response()->json([
                'productions' => $productions,
                'summary' => DetailTotalsSummaryHelper::summarize($productions, 'detail_productions', 'production', $isDetailFiltered),
            ]);
        } elseif (!$request->has('all')) {
            $query->where('date', '>=', now()->startOfYear()->toDateString());
        }

        $productions = $query->orderBy('date', 'desc')->get();
        return response()->json([
            'productions' => $productions,
            'summary' => DetailTotalsSummaryHelper::summarize($productions, 'detail_productions', 'production', $isDetailFiltered),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'production_category_id' => 'required|exists:production_categories,id',
            'reception_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'production_tracking_number' => 'nullable|array',
            'production_type' => 'nullable|string|in:intern,extern,standard,sous_traitance,guano',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'charge_id' => 'nullable|exists:charges,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'client_id' => 'nullable|exists:clients,id',
            'details' => 'required|array|min:1',
            'details.*.detail_production_category_id' => 'required|exists:detail_production_categories,id',
            'details.*.article_description' => 'nullable|string',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.unit_price' => 'nullable|numeric|min:0',
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'package_details' => 'nullable|array',
            'package_details.*.package_type_id' => 'required|integer|exists:package_types,id',
            'package_details.*.nbr_box' => 'required|numeric|gt:0',
            'package_details.*.multiplier' => 'nullable|numeric|gt:0',
            'package_details.*.warehouse_id' => [
                'nullable',
                'integer',
                'exists:warehouses,id',
                new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE),
                DetailStockRegimeValidator::packagingWarehouseRule(),
            ],
            'package_details.*.notes' => 'nullable|string|max:500',
        ]);

        DetailStockRegimeValidator::validateDetails(
            $data['details'],
            DetailProductionCategory::class,
            'detail_production_category_id'
        );

        $productionCategory = ProductionCategory::find($data['production_category_id']);
        $enableDetailPackage = (bool) ($productionCategory?->enable_detail_package ?? false);
        $incomingPackages = $enableDetailPackage ? ($data['package_details'] ?? []) : [];

        $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
        $totalWeight = collect($data['details'])->sum('weight') ?? 0;

        if (!empty($data['supplier_id'])) {
            $supplier = Supplier::find($data['supplier_id']);
            if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                $plafondCheck = app(PlafondService::class)->checkSupplierPlafond($supplier, $data['date'], (float)$totalPrice);
                if ($plafondCheck['is_blocked']) {
                    return response()->json([
                        'message' => $plafondCheck['message'] ?: "Le plafond fournisseur a été atteint. Création bloquée.",
                        'plafond_details' => $plafondCheck,
                    ], 422);
                }
            }
        }

        $production = $this->withoutObserverBroadcast(['Production', 'DetailProductionPackage', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $totalPrice, $totalWeight, $enableDetailPackage, $incomingPackages) {
            return DB::transaction(function () use ($data, $totalPrice, $totalWeight, $enableDetailPackage, $incomingPackages) {
                $production = Production::create([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_secondary_packaging_cost' => 0,
                    'total_packaging_consumed' => 0,
                    'production_category_id' => $data['production_category_id'],
                    'reception_tracking_number' => $data['reception_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'production_tracking_number' => $data['production_tracking_number'] ?? null,
                    'production_type' => $data['production_type'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'charge_id' => $data['charge_id'] ?? null,
                    'supplier_id' => $data['supplier_id'] ?? null,
                    'client_id' => $data['client_id'] ?? null,
                ]);

                $totalSecondaryPackagingCost = 0;
                $createdDetails = [];

                foreach ($data['details'] as $detail) {
                    $detail = $this->enrichDetailWithSecondaryPackaging($detail, $data['date']);
                    $totalSecondaryPackagingCost += (float) ($detail['secondary_packaging_cost'] ?? 0);
                    $createdDetails[] = $production->detailProductions()->create($detail);
                }

                $createdPackages = [];
                $totalPackagingConsumed = 0.0;
                if ($enableDetailPackage && !empty($incomingPackages)) {
                    foreach ($incomingPackages as $pkg) {
                        $nbrBox = round((float) $pkg['nbr_box'], 2);
                        $multiplier = isset($pkg['multiplier']) && $pkg['multiplier'] !== null && $pkg['multiplier'] !== ''
                            ? round((float) $pkg['multiplier'], 4)
                            : 1.0;
                        $consumedQty = round($nbrBox * $multiplier, 2);

                        $createdPackages[] = $production->detailProductionPackages()->create([
                            'package_type_id' => (int) $pkg['package_type_id'],
                            'nbr_box' => $nbrBox,
                            'multiplier' => $multiplier,
                            'consumed_quantity' => $consumedQty,
                            'warehouse_id' => !empty($pkg['warehouse_id']) ? (int) $pkg['warehouse_id'] : null,
                            'notes' => isset($pkg['notes']) && trim((string) $pkg['notes']) !== '' ? trim((string) $pkg['notes']) : null,
                        ]);
                        $totalPackagingConsumed = round($totalPackagingConsumed + $consumedQty, 2);
                    }
                }

                $skipImplicitPackagingDeduction = $enableDetailPackage && !empty($createdPackages);

                // Process stock_out (input consumption) first so stock_in outputs receive full input_lot_links
                $consumedInputLots = [];
                foreach ($createdDetails as $dp) {
                    if ($dp->warehouse_operation === 'stock_out') {
                        $this->processWarehouseOperation($dp, $production, $consumedInputLots, $skipImplicitPackagingDeduction);
                    }
                }
                foreach ($createdDetails as $dp) {
                    if ($dp->warehouse_operation !== 'stock_out') {
                        $this->processWarehouseOperation($dp, $production, $consumedInputLots, $skipImplicitPackagingDeduction);
                    }
                }

                foreach ($createdPackages as $pkg) {
                    $this->processPackageWarehouseOperation($pkg, $production);
                }

                $production->update([
                    'total_secondary_packaging_cost' => round($totalSecondaryPackagingCost, 2),
                    'total_packaging_consumed' => round($totalPackagingConsumed, 2),
                ]);
                $this->computeEquilibrium($production);

                return $production;
            });
        });

        $production->load($this->productionBroadcastRelations());
        $this->broadcastChange('Production', 'created', $production->id, $production->toArray());
        $this->broadcastChange('WarehouseBalance', 'updated', $production->id);

        return response()->json(['production' => $production], 201);
    }

    public function show(Production $production)
    {
        $production->load([
            'detailProductions.detailProductionCategory',
            'detailProductions.packageType',
            'detailProductions.warehouse',
            'detailProductions.selectedBalance',
            'detailProductions.truck',
            'detailProductions.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailProductionPackages.packageType',
            'detailProductionPackages.warehouse',
            'supplier',
            'client',
            'productionCategory',
            'charge.detailCharges.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'qualityControls.creator',
            'qualityControls.approver',
            'qualityControls.template:id,code,name_fr,name_en,name_es',
            'qualityControls.items.parameter',
        ]);
        return response()->json(['production' => $production]);
    }

    public function update(Request $request, Production $production)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'production_category_id' => 'required|exists:production_categories,id',
            'reception_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'production_tracking_number' => 'nullable|array',
            'production_type' => 'nullable|string|in:intern,extern,standard,sous_traitance,guano',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'charge_id' => 'nullable|exists:charges,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'client_id' => 'nullable|exists:clients,id',
            'details' => 'required|array|min:1',
            'details.*.detail_production_category_id' => 'required|exists:detail_production_categories,id',
            'details.*.article_description' => 'nullable|string',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.unit_price' => 'nullable|numeric|min:0',
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'package_details' => 'nullable|array',
            'package_details.*.package_type_id' => 'required|integer|exists:package_types,id',
            'package_details.*.nbr_box' => 'required|numeric|gt:0',
            'package_details.*.multiplier' => 'nullable|numeric|gt:0',
            'package_details.*.warehouse_id' => [
                'nullable',
                'integer',
                'exists:warehouses,id',
                new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE),
                DetailStockRegimeValidator::packagingWarehouseRule(),
            ],
            'package_details.*.notes' => 'nullable|string|max:500',
        ]);

        $grandfatheredPairs = DetailStockRegimeValidator::buildGrandfatheredPairs(
            $production->detailProductions()->get(['detail_production_category_id', 'warehouse_id']),
            'detail_production_category_id'
        );
        DetailStockRegimeValidator::validateDetails(
            $data['details'],
            DetailProductionCategory::class,
            'detail_production_category_id',
            $grandfatheredPairs
        );

        $productionCategory = ProductionCategory::find($data['production_category_id']);
        $enableDetailPackage = (bool) ($productionCategory?->enable_detail_package ?? false);
        $incomingPackages = $enableDetailPackage ? ($data['package_details'] ?? []) : [];

        // Capture old state for audit trail
        $oldData = $production->toArray();

        $production = $this->withoutObserverBroadcast(['Production', 'DetailProductionPackage', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $production, $enableDetailPackage, $incomingPackages) {
            return DB::transaction(function () use ($data, $production, $enableDetailPackage, $incomingPackages) {
                $this->reverseWarehouseOperations($production, true);
                $production->detailProductions()->delete();
                $production->detailProductionPackages()->delete();

                $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;

                $production->update([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_secondary_packaging_cost' => 0,
                    'total_packaging_consumed' => 0,
                    'production_category_id' => $data['production_category_id'],
                    'reception_tracking_number' => $data['reception_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'production_tracking_number' => $data['production_tracking_number'] ?? null,
                    'production_type' => $data['production_type'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'charge_id' => $data['charge_id'] ?? null,
                    'supplier_id' => $data['supplier_id'] ?? null,
                    'client_id' => $data['client_id'] ?? null,
                ]);

                $totalSecondaryPackagingCost = 0;
                $createdDetails = [];

                foreach ($data['details'] as $detail) {
                    $detail = $this->enrichDetailWithSecondaryPackaging($detail, $data['date']);
                    $totalSecondaryPackagingCost += (float) ($detail['secondary_packaging_cost'] ?? 0);
                    $createdDetails[] = $production->detailProductions()->create($detail);
                }

                $createdPackages = [];
                $totalPackagingConsumed = 0.0;
                if ($enableDetailPackage && !empty($incomingPackages)) {
                    foreach ($incomingPackages as $pkg) {
                        $nbrBox = round((float) $pkg['nbr_box'], 2);
                        $multiplier = isset($pkg['multiplier']) && $pkg['multiplier'] !== null && $pkg['multiplier'] !== ''
                            ? round((float) $pkg['multiplier'], 4)
                            : 1.0;
                        $consumedQty = round($nbrBox * $multiplier, 2);

                        $createdPackages[] = $production->detailProductionPackages()->create([
                            'package_type_id' => (int) $pkg['package_type_id'],
                            'nbr_box' => $nbrBox,
                            'multiplier' => $multiplier,
                            'consumed_quantity' => $consumedQty,
                            'warehouse_id' => !empty($pkg['warehouse_id']) ? (int) $pkg['warehouse_id'] : null,
                            'notes' => isset($pkg['notes']) && trim((string) $pkg['notes']) !== '' ? trim((string) $pkg['notes']) : null,
                        ]);
                        $totalPackagingConsumed = round($totalPackagingConsumed + $consumedQty, 2);
                    }
                }

                $skipImplicitPackagingDeduction = $enableDetailPackage && !empty($createdPackages);

                // Process stock_out (input consumption) first so stock_in outputs receive full input_lot_links
                $consumedInputLots = [];
                foreach ($createdDetails as $dp) {
                    if ($dp->warehouse_operation === 'stock_out') {
                        $this->processWarehouseOperation($dp, $production, $consumedInputLots, $skipImplicitPackagingDeduction);
                    }
                }
                foreach ($createdDetails as $dp) {
                    if ($dp->warehouse_operation !== 'stock_out') {
                        $this->processWarehouseOperation($dp, $production, $consumedInputLots, $skipImplicitPackagingDeduction);
                    }
                }

                foreach ($createdPackages as $pkg) {
                    $this->processPackageWarehouseOperation($pkg, $production);
                }

                $production->update([
                    'total_secondary_packaging_cost' => round($totalSecondaryPackagingCost, 2),
                    'total_packaging_consumed' => round($totalPackagingConsumed, 2),
                ]);
                $this->computeEquilibrium($production);

                return $production;
            });
        });

        $production->load($this->productionBroadcastRelations());
        $this->broadcastChange('Production', 'updated', $production->id, $production->toArray(), $oldData);
        $this->broadcastChange('WarehouseBalance', 'updated', $production->id);

        return response()->json(['production' => $production]);
    }

    /**
     * Bulk update allowed fields across multiple productions.
     */
    public function bulkUpdate(Request $request)
    {
        return app(\App\Services\BulkRecordUpdateService::class)->handle('Production', $request, [
            'reverseWarehouse' => fn (Production $production) => $this->reverseWarehouseOperations($production, false),
            'processWarehouse' => fn (DetailProduction $dp, Production $production) => $this->processWarehouseOperation($dp, $production),
            'broadcastRelations' => fn () => $this->productionBroadcastRelations(),
            'computeEquilibrium' => fn (Production $production) => $this->computeEquilibrium($production),
        ]);
    }

    public function destroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids))
            return response()->json(['message' => 'No IDs provided'], 400);

        $this->withoutObserverBroadcast(['Production', 'DetailProductionPackage', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($ids) {
            DB::transaction(function () use ($ids) {
                $productions = Production::whereIn('id', $ids)->get();
                foreach ($productions as $production) {
                    $this->reverseWarehouseOperations($production, true);
                    $production->detailProductionPackages()->delete();
                    $production->delete();
                }
            });
        });

        foreach ($ids as $id) {
            $this->broadcastChange('Production', 'deleted', (int) $id);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json(['message' => 'Deleted', 'count' => count($ids)]);
    }

    private function productionBroadcastRelations(): array
    {
        return [
            'productionCategory',
            'supplier',
            'client',
            'fishery',
            'ship',
            'origin',
            'charge.detailCharges.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'supplierInvoice',
            'clientInvoice',
            'qualityControls.creator',
            'qualityControls.approver',
            'detailProductions.detailProductionCategory',
            'detailProductions.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailProductions.warehouse',
            'detailProductions.packageType',
            'detailProductions.truck',
            'detailProductionPackages.packageType',
            'detailProductionPackages.warehouse',
        ];
    }

    public function checkProductionTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
            'production_category_id' => 'required|exists:production_categories,id',
        ]);

        $exists = Production::where('production_category_id', $data['production_category_id'])
            ->whereJsonContains('production_tracking_number', $data['tracking_number'])
            ->first();

        if ($exists) {
            $supplierName = $exists->supplier?->name ?? '—';
            return response()->json([
                'exists' => true,
                'production' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'suppliers' => $supplierName,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    public function checkReceptionTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
            'production_category_id' => 'required|exists:production_categories,id',
        ]);

        $exists = Production::where('production_category_id', $data['production_category_id'])
            ->whereJsonContains('reception_tracking_number', $data['tracking_number'])
            ->first();

        if ($exists) {
            $supplierName = $exists->supplier?->name ?? '—';
            return response()->json([
                'exists' => true,
                'production' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'suppliers' => $supplierName,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    public function checkOnpTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
            'production_category_id' => 'required|exists:production_categories,id',
        ]);

        $exists = Production::where('production_category_id', $data['production_category_id'])
            ->whereJsonContains('tracking_onp_numbers', $data['tracking_number'])
            ->first();

        if ($exists) {
            $supplierName = $exists->supplier?->name ?? '—';
            return response()->json([
                'exists' => true,
                'production' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'suppliers' => $supplierName,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    private function normalizeMorphShort(?string $type): string
    {
        $raw = (string) ($type ?? '');
        if (str_contains($raw, 'FishType')) return 'FishType';
        if (str_contains($raw, 'GuanoType')) return 'GuanoType';
        if (str_contains($raw, 'PackageType')) return 'PackageType';
        return ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $raw), '\\/');
    }

    private function morphTypeVariants(string $type): array
    {
        $short = $this->normalizeMorphShort($type);
        if ($short === '') return [$type];
        return array_values(array_unique([$type, $short, 'App\\Models\\' . $short]));
    }

    private function processWarehouseOperation(
        DetailProduction $dp,
        Production $production,
        array &$consumedInputLots = [],
        ?bool $skipImplicitPackagingDeduction = null
    ): void
    {
        $dp->loadMissing(['detailProductionCategory', 'warehouse']);
        if ($dp->warehouse_id) {
            $assignedWh = $dp->warehouse ?: Warehouse::withTrashed()->find($dp->warehouse_id);
            if (!$assignedWh || $assignedWh->isSparePartsStock()) {
                return;
            }
        }
        $production->loadMissing(['client', 'supplier', 'origin', 'fishery', 'charge.supplier', 'charge.origin', 'charge.fishery']);

        $weight = round((float) ($dp->weight ?? 0), 2);
        $totalPrice = round((float) ($dp->total_price ?? 0), 2);
        $packages = round((float) ($dp->nbr_box ?? 0), 2);
        $supplierName = $production->supplier?->name ?? '';
        $clientName = $production->client?->name ?? '';

        $receptionTracking = $production->reception_tracking_number[0] ?? null;
        if (!$receptionTracking && $production->charge) {
            $receptionTracking = $production->charge->reception_tracking_number[0] ?? null;
        }
        $productionTracking = $production->production_tracking_number[0] ?? null;

        $balanceDate = $production->date;
        if ($production->charge) {
            $balanceDate = $production->charge->date;
        }

        $originName = $production->origin?->name;
        $fisheryName = $production->fishery?->name;
        if ($production->charge) {
            if (!$originName) {
                $originName = $production->charge->origin?->name;
            }
            if (!$fisheryName) {
                $fisheryName = $production->charge->fishery?->name;
            }
            if (!$supplierName && $production->charge && $production->charge->supplier) {
                $supplierName = $production->charge->supplier->name;
            }
        }

        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        // 1. Primary Stock Operation (if warehouse_id is present on $dp)
        if ($dp->warehouse_id && $dp->warehouse_operation && $dp->stockable_type && $dp->stockable_id && ($weight > 0 || $packages > 0)) {
            if ($dp->warehouse_operation === 'stock_in') {
                $hasExplicitDetailBon = WarehouseBalance::normalizeBon($dp->entry_bon !== null ? (string) $dp->entry_bon : null) !== null;
                $rawOutputBon = $dp->entry_bon ?: ($productionTracking ?: $receptionTracking);
                $outputBon = WarehouseBalance::normalizeBon($rawOutputBon !== null ? (string) $rawOutputBon : null);

                if ($outputBon !== null && !$hasExplicitDetailBon) {
                    $cleanType = WarehouseBalance::normalizeStockableType((string) $dp->stockable_type);
                    $siblingIds = $production->detailProductions()
                        ->where('id', '!=', $dp->id)
                        ->pluck('id')
                        ->all();

                    if (!empty($siblingIds)) {
                        $baseBon = $outputBon;
                        $candidateBon = $baseBon;
                        $suffix = 2;
                        while (WarehouseBalance::query()
                            ->where('source_type', 'DetailProduction')
                            ->whereIn('source_id', $siblingIds)
                            ->where('warehouse_id', $dp->warehouse_id)
                            ->where('stockable_id', $dp->stockable_id)
                            ->whereIn('stockable_type', [$cleanType, 'App\\Models\\' . $cleanType])
                            ->where('entry_bon', $candidateBon)
                            ->whereNull('deleted_at')
                            ->exists()) {
                            $candidateBon = "{$baseBon}-{$suffix}";
                            $suffix++;
                        }
                        $outputBon = $candidateBon;
                    }
                }

                $result = $ledger->recordEntry([
                    'warehouse_id' => $dp->warehouse_id,
                    'stockable_type' => $dp->stockable_type,
                    'stockable_id' => $dp->stockable_id,
                    'entry_bon' => $outputBon,
                    'movement_date' => $balanceDate,
                    'weight' => $weight,
                    'package_count' => $packages,
                    'unit_price' => $dp->unit_price ?? 0,
                    'total_price' => $totalPrice,
                    'package_type_id' => $dp->package_type_id,
                    'supplier_name' => $supplierName ?: null,
                    'origin_name' => $originName,
                    'fishery_name' => $fisheryName,
                    'client_name' => $clientName ?: null,
                    'reference_code' => $outputBon ?? "PROD-{$production->id}",
                    'source_type' => 'DetailProduction',
                    'source_id' => $dp->id,
                    'input_lot_links' => !empty($consumedInputLots) ? $consumedInputLots : null,
                ], $actor, [
                    'allow_legacy_blank_bon' => $outputBon === null,
                    'skip_wap_override' => true,
                ]);

                if ($dp->entry_bon !== $result['lot']->entry_bon) {
                    $dp->forceFill(['entry_bon' => $result['lot']->entry_bon])->saveQuietly();
                }
            } else {
                // Production input consumption: explicit lot/bon selection ONLY — never silent FIFO or over-exit
                $rawInputBon = $dp->entry_bon ?: $receptionTracking;
                $inputBon = WarehouseBalance::normalizeBon($rawInputBon !== null ? (string) $rawInputBon : null);

                $result = $ledger->recordExit([
                    'selected_balance_id' => $dp->selected_balance_id,
                    'entry_bon' => $inputBon,
                    'warehouse_id' => $dp->warehouse_id,
                    'stockable_type' => $dp->stockable_type,
                    'stockable_id' => $dp->stockable_id,
                    'weight' => $weight,
                    'package_count' => $packages,
                    'unit_price' => $dp->unit_price ?? 0,
                    'total_price' => $totalPrice,
                    'movement_type' => StockLotMovement::TYPE_PRODUCTION_CONSUMPTION,
                    'movement_date' => $production->date,
                    'reference_code' => $productionTracking ?? "PROD-{$production->id}",
                    'source_type' => 'DetailProduction',
                    'source_id' => $dp->id,
                    'client_name' => $clientName ?: null,
                ], $actor);

                $dp->forceFill([
                    'selected_balance_id' => $result['lot']->id,
                    'entry_bon' => $result['lot']->entry_bon,
                ])->saveQuietly();

                $consumedInputLots[] = [
                    'lot_id' => (int) $result['lot']->id,
                    'entry_bon' => $result['lot']->entry_bon,
                    'stockable_type' => WarehouseBalance::normalizeStockableType((string) $result['lot']->stockable_type),
                    'stockable_id' => (int) $result['lot']->stockable_id,
                    'weight' => $weight,
                    'package_count' => $packages,
                ];
            }
        }

        // 2. Secondary Packaging Stock-out from Warehouse when category & warehouse toggles are enabled
        // Skip implicit carton auto-deduction when explicit DetailProductionPackage rows handle packaging consumption.
        if ($skipImplicitPackagingDeduction === null) {
            $production->loadMissing('productionCategory');
            $skipImplicitPackagingDeduction = (bool) ($production->productionCategory?->enable_detail_package ?? false)
                && $production->detailProductionPackages()->whereNull('deleted_at')->exists();
        }

        $category = $dp->detailProductionCategory;
        if (!$skipImplicitPackagingDeduction && (!$category || $category->allow_secondary_packaging || $category->allow_package_type || $category->allow_nbr_box)) {
            $targetWarehouseId = null;
            if ($dp->warehouse_id && $dp->warehouse && !$dp->warehouse->isSparePartsStock()) {
                $targetWarehouseId = $dp->warehouse_id;
            }
            if (!$targetWarehouseId) {
                $effWarehouse = Warehouse::merchandise()->where('allow_production_effect', true)->first();
                if ($effWarehouse) {
                    $targetWarehouseId = $effWarehouse->id;
                }
            }

            $packageTypeId = $dp->package_type_id;
            $nbrBox = (float) ($dp->nbr_box ?? 0);
            if ($packageTypeId && $nbrBox > 0) {
                $rawDeductions = [];

                // a) Direct component links where package_type_id = $packageTypeId
                $directLinks = \App\Models\PackageTypeComponent::where('package_type_id', $packageTypeId)->get();
                foreach ($directLinks as $link) {
                    $rawDeductions[] = [
                        'package_type_id' => $link->target_package_type_id,
                        'count' => $nbrBox * (float) ($link->multiplier ?? 1.0),
                    ];
                }

                // b) Parent component links where target_package_type_id = $packageTypeId
                $parentLinks = \App\Models\PackageTypeComponent::where('target_package_type_id', $packageTypeId)->get();
                foreach ($parentLinks as $link) {
                    $rawDeductions[] = [
                        'package_type_id' => $link->package_type_id,
                        'count' => $nbrBox * (float) ($link->multiplier ?? 1.0),
                    ];
                }

                // c) Secondary Packaging Config components (e.g. caisses, cellophane, plastique, etc.)
                $secConfig = \App\Models\PackageSecondaryConfig::getConfigForPackageAndDate($packageTypeId, $production->date);
                if ($secConfig) {
                    foreach ($secConfig->resolved_components as $comp) {
                        $cQte = (float) ($comp['qte'] ?? 0);
                        if ($cQte > 0) {
                            $cName = trim($comp['name'] ?? '');
                            $cKey = trim($comp['key'] ?? '');

                            $matchedPkg = null;
                            if ($cName !== '') {
                                $matchedPkg = \App\Models\PackageType::where('name_fr', 'LIKE', '%' . $cName . '%')
                                    ->orWhere('name_en', 'LIKE', '%' . $cName . '%')
                                    ->orWhere('name_es', 'LIKE', '%' . $cName . '%')
                                    ->first();
                            }
                            if (!$matchedPkg && $cKey !== '') {
                                $matchedPkg = \App\Models\PackageType::where('name_fr', 'LIKE', '%' . $cKey . '%')
                                    ->orWhere('name_en', 'LIKE', '%' . $cKey . '%')
                                    ->orWhere('name_es', 'LIKE', '%' . $cKey . '%')
                                    ->first();
                            }
                            if ($matchedPkg && $matchedPkg->id !== $packageTypeId) {
                                $rawDeductions[] = [
                                    'package_type_id' => $matchedPkg->id,
                                    'count' => $nbrBox * $cQte,
                                ];
                            }
                        }
                    }
                }

                // Fallback to deducting $packageTypeId itself if no component rules matched
                if (empty($rawDeductions)) {
                    $rawDeductions[] = [
                        'package_type_id' => $packageTypeId,
                        'count' => $nbrBox,
                    ];
                }

                // Deduplicate by package_type_id
                $groupedDeductions = [];
                foreach ($rawDeductions as $item) {
                    $pid = $item['package_type_id'];
                    if (!isset($groupedDeductions[$pid])) {
                        $groupedDeductions[$pid] = 0;
                    }
                    $groupedDeductions[$pid] += $item['count'];
                }

                foreach ($groupedDeductions as $pTypeId => $remainingToDeduct) {
                    // FIFO query: Order chronologically by date asc, id asc
                    $query = WarehouseBalance::where(function ($q) use ($pTypeId) {
                            $q->where(function ($q2) use ($pTypeId) {
                                $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                                   ->where('stockable_id', $pTypeId);
                            })->orWhere('package_type_id', $pTypeId);
                        })
                        ->whereHas('warehouse', fn ($w) => $w->merchandise())
                        ->where('warehouse_operation', 'stock_in')
                        ->where('is_finished', false);

                    if ($targetWarehouseId) {
                        $query->where('warehouse_id', $targetWarehouseId);
                    }

                    $packageBalances = $query->orderBy('date', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    // If stock is insufficient in targetWarehouseId, fetch remaining open balances across all merchandise warehouses FIFO
                    if ($packageBalances->isEmpty() && $targetWarehouseId) {
                        $packageBalances = WarehouseBalance::where(function ($q) use ($pTypeId) {
                                $q->where(function ($q2) use ($pTypeId) {
                                    $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                                       ->where('stockable_id', $pTypeId);
                                })->orWhere('package_type_id', $pTypeId);
                            })
                            ->whereHas('warehouse', fn ($w) => $w->merchandise())
                            ->where('warehouse_operation', 'stock_in')
                            ->where('is_finished', false)
                            ->orderBy('date', 'asc')
                            ->orderBy('id', 'asc')
                            ->get();
                    }

                    foreach ($packageBalances as $packageBalance) {
                        if ($remainingToDeduct <= 0) break;
                        $alreadyOut = (float) $packageBalance->operations()->sum('package_count');
                        $avail = max(0, (float)($packageBalance->package_count ?? 0) - $alreadyOut);
                        if ($avail <= 0) continue;

                        $deductCount = min($remainingToDeduct, $avail);
                        if (WarehouseBalance::normalizeStockableType((string) $packageBalance->stockable_type) === 'PackageType') {
                            $ledger->recordExit([
                                'warehouse_balance_id' => $packageBalance->id,
                                'weight' => 0,
                                'package_count' => $deductCount,
                                'unit_price' => $packageBalance->unit_price ?? 0,
                                'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                                'movement_type' => StockLotMovement::TYPE_PRODUCTION_CONSUMPTION,
                                'movement_date' => $production->date,
                                'reference_code' => $productionTracking ?? "PROD-{$production->id}",
                                'source_type' => 'DetailProduction',
                                'source_id' => $dp->id,
                                'client_name' => $clientName ?: null,
                            ], $actor);
                        } else {
                            WarehouseBalanceOperation::create([
                                'warehouse_balance_id' => $packageBalance->id,
                                'date' => $production->date,
                                'weight' => 0,
                                'unit_price' => $packageBalance->unit_price ?? 0,
                                'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                                'package_count' => $deductCount,
                                'source_type' => 'DetailProduction',
                                'source_id' => $dp->id,
                                'client_name' => $clientName ?: null,
                            ]);
                            $packageBalance->recalculateRemaining();
                        }
                        $remainingToDeduct -= $deductCount;
                    }
                }
            }
        }
    }

    private function processPackageWarehouseOperation(DetailProductionPackage $pkg, Production $production): void
    {
        if (!$pkg->warehouse_id || (float) $pkg->consumed_quantity <= 0) {
            return;
        }

        $warehouse = Warehouse::whereNull('deleted_at')->find($pkg->warehouse_id);
        if (!$warehouse || !$warehouse->isMerchandiseStock()) {
            return;
        }

        $production->loadMissing(['client']);
        $productionTracking = $production->production_tracking_number[0] ?? null;
        $clientName = $production->client?->name ?? '';
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        $pTypeId = (int) $pkg->package_type_id;
        $remainingToDeduct = round((float) $pkg->consumed_quantity, 2);

        $packageBalances = WarehouseBalance::where(function ($q) use ($pTypeId) {
                $q->where(function ($q2) use ($pTypeId) {
                    $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                       ->where('stockable_id', $pTypeId);
                })->orWhere('package_type_id', $pTypeId);
            })
            ->where('warehouse_id', $pkg->warehouse_id)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($packageBalances as $packageBalance) {
            if ($remainingToDeduct <= 0.001) {
                break;
            }
            $alreadyOut = (float) $packageBalance->operations()->whereNull('deleted_at')->sum('package_count');
            $avail = max(0.0, round((float) ($packageBalance->package_count ?? 0) - $alreadyOut, 2));
            if ($avail <= 0.001) {
                continue;
            }

            $deductCount = round(min($remainingToDeduct, $avail), 2);
            if (WarehouseBalance::normalizeStockableType((string) $packageBalance->stockable_type) === 'PackageType') {
                $ledger->recordExit([
                    'warehouse_balance_id' => $packageBalance->id,
                    'weight' => 0,
                    'package_count' => $deductCount,
                    'unit_price' => $packageBalance->unit_price ?? 0,
                    'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                    'movement_type' => StockLotMovement::TYPE_PRODUCTION_CONSUMPTION,
                    'movement_date' => $production->date,
                    'reference_code' => $productionTracking ?? "PROD-{$production->id}",
                    'source_type' => 'DetailProductionPackage',
                    'source_id' => $pkg->id,
                    'client_name' => $clientName ?: null,
                ], $actor);
            } else {
                WarehouseBalanceOperation::create([
                    'warehouse_balance_id' => $packageBalance->id,
                    'date' => $production->date,
                    'weight' => 0,
                    'unit_price' => $packageBalance->unit_price ?? 0,
                    'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                    'package_count' => $deductCount,
                    'source_type' => 'DetailProductionPackage',
                    'source_id' => $pkg->id,
                    'client_name' => $clientName ?: null,
                ]);
                $packageBalance->recalculateRemaining();
            }
            $remainingToDeduct = round($remainingToDeduct - $deductCount, 2);
        }
    }

    private function reverseWarehouseOperations(Production $production, bool $includePackages = true): void
    {
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        foreach ($production->detailProductions as $dp) {
            $reversals = $ledger->reverseBySource(
                'DetailProduction',
                (int) $dp->id,
                "Production #{$production->id} reversed",
                $actor
            );

            // Legacy fallback if a pre-ledger detail had no stock_lot_movements rows
            if (empty($reversals)) {
                WarehouseBalance::where('source_type', 'DetailProduction')
                    ->where('source_id', $dp->id)
                    ->delete();

                $ops = WarehouseBalanceOperation::where('source_type', 'DetailProduction')
                    ->where('source_id', $dp->id)
                    ->get();
                foreach ($ops as $op) {
                    $balance = $op->warehouseBalance;
                    $op->delete();
                    if ($balance) {
                        $balance->recalculateRemaining();
                    }
                }
            }
        }

        if ($includePackages) {
            $pkgRows = $production->detailProductionPackages()->whereNull('deleted_at')->get();
            foreach ($pkgRows as $pkg) {
                $reversals = $ledger->reverseBySource(
                    'DetailProductionPackage',
                    (int) $pkg->id,
                    "Production #{$production->id} reversed",
                    $actor
                );

                if (empty($reversals)) {
                    $ops = WarehouseBalanceOperation::where('source_type', 'DetailProductionPackage')
                        ->where('source_id', $pkg->id)
                        ->get();
                    foreach ($ops as $op) {
                        $balance = $op->warehouseBalance;
                        $op->delete();
                        if ($balance) {
                            $balance->recalculateRemaining();
                        }
                    }
                }
            }
        }
    }

    /**
     * Compute and persist equilibrium fields on a production.
     * fresh_reception = SUM(weight) of charge detail_charges where stockable is FishType with type=fresh
     * frozen_production = SUM(weight) of detail_productions where stockable is FishType with type=frozen
     * guano_production = SUM(weight) of detail_productions where stockable_type=GuanoType
     * equilibrium = (frozen + guano) - fresh
     */
    private function computeEquilibrium(Production $production): void
    {
        $production->loadMissing(['charge.detailCharges.stockable', 'detailProductions.stockable']);

        // Fresh reception from linked charge
        $freshWeight = 0;
        if ($production->charge && $production->charge->detailCharges) {
            foreach ($production->charge->detailCharges as $dc) {
                if ($this->normalizeMorphShort($dc->stockable_type) === 'FishType' && $dc->stockable && $dc->stockable->type === 'fresh') {
                    $freshWeight += (float) $dc->weight;
                }
            }
        }

        // Frozen production from detail_productions
        $frozenWeight = 0;
        foreach ($production->detailProductions as $dp) {
            if ($this->normalizeMorphShort($dp->stockable_type) === 'FishType' && $dp->stockable && $dp->stockable->type === 'frozen') {
                $frozenWeight += (float) $dp->weight;
            }
        }

        // Guano production from detail_productions
        $guanoWeight = 0;
        foreach ($production->detailProductions as $dp) {
            if ($this->normalizeMorphShort($dp->stockable_type) === 'GuanoType') {
                $guanoWeight += (float) $dp->weight;
            }
        }

        $equilibrium = round(($frozenWeight + $guanoWeight) - $freshWeight, 2);
        $status = $equilibrium > 0 ? 'surplus' : ($equilibrium < 0 ? 'shortage' : 'balanced');

        $production->update([
            'fresh_reception_weight' => round($freshWeight, 2),
            'frozen_production_weight' => round($frozenWeight, 2),
            'guano_production_weight' => round($guanoWeight, 2),
            'equilibrium' => $equilibrium,
            'equilibrium_status' => $status,
        ]);
    }

    /**
     * Enrich detail production input with secondary packaging cost calculation if enabled for category.
     */
    private function enrichDetailWithSecondaryPackaging(array $detail, string $date): array
    {
        return app(\App\Services\SecondaryPackagingService::class)->enrichDetail($detail, $date);
    }

    /**
     * Manually recalculate secondary packaging for a given date range or specific productions.
     */
    public function recalculateSecondaryPackaging(Request $request)
    {
        $data = $request->validate([
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date',
            'package_type_id' => 'nullable|exists:package_types,id',
            'production_ids' => 'nullable|array',
            'production_ids.*' => 'integer|exists:productions,id',
        ]);

        $service = app(\App\Services\SecondaryPackagingService::class);
        $result = $service->recalculateForDateRange(
            $data['date_start'] ?? null,
            $data['date_end'] ?? null,
            $data['package_type_id'] ?? null,
            $data['production_ids'] ?? null
        );

        return response()->json([
            'message' => 'Secondary packaging recalculated successfully',
            'result' => $result,
        ]);
    }
}
