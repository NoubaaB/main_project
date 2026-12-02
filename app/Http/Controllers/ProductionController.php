<?php

namespace App\Http\Controllers;

use App\Models\Production;
use App\Models\DetailProduction;
use App\Models\Charge;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\FiscalYearClosing;
use App\Models\Fishery;
use App\Models\Origin;
use App\Models\Supplier;
use App\Models\FishProcessType;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\PackageSecondaryConfig;
use App\Services\PlafondService;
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
            'charge',
            'supplierInvoice',
            'clientInvoice',
            'detailProductions.detailProductionCategory',
            'detailProductions.stockable',
            'detailProductions.warehouse',
            'detailProductions.packageType',
        ]);

        if ($request->has('date_start') && $request->has('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        } elseif ($request->has('per_page') || $request->has('page')) {
            $perPage = (int) $request->input('per_page', 50);
            return response()->json(['productions' => $query->orderBy('date', 'desc')->paginate($perPage)->items()]);
        } elseif (!$request->has('all')) {
            $query->where('date', '>=', now()->startOfYear()->toDateString());
        }

        return response()->json(['productions' => $query->orderBy('date', 'desc')->get()]);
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
            'details.*.warehouse_id' => 'nullable|exists:warehouses,id',
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
        ]);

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

        $production = $this->withoutObserverBroadcast(['Production', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $totalPrice, $totalWeight) {
            return DB::transaction(function () use ($data, $totalPrice, $totalWeight) {
                $production = Production::create([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_secondary_packaging_cost' => 0,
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

                foreach ($data['details'] as $detail) {
                    $detail = $this->enrichDetailWithSecondaryPackaging($detail, $data['date']);
                    $totalSecondaryPackagingCost += (float) ($detail['secondary_packaging_cost'] ?? 0);
                    $dp = $production->detailProductions()->create($detail);
                    $this->processWarehouseOperation($dp, $production);
                }

                $production->update(['total_secondary_packaging_cost' => round($totalSecondaryPackagingCost, 2)]);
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
        $production->load(
            'detailProductions.detailProductionCategory',
            'detailProductions.packageType',
            'detailProductions.warehouse',
            'detailProductions.truck',
            'detailProductions.stockable',
            'supplier',
            'client',
            'productionCategory',
            'charge.detailCharges.stockable',
            'qualityControls.creator',
            'qualityControls.approver'
        );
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
            'details.*.warehouse_id' => 'nullable|exists:warehouses,id',
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
        ]);

        // Capture old state for audit trail
        $oldData = $production->toArray();

        $production = $this->withoutObserverBroadcast(['Production', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $production) {
            return DB::transaction(function () use ($data, $production) {
                $this->reverseWarehouseOperations($production);
                $production->detailProductions()->delete();

                $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;

                $production->update([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_secondary_packaging_cost' => 0,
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

                foreach ($data['details'] as $detail) {
                    $detail = $this->enrichDetailWithSecondaryPackaging($detail, $data['date']);
                    $totalSecondaryPackagingCost += (float) ($detail['secondary_packaging_cost'] ?? 0);
                    $dp = $production->detailProductions()->create($detail);
                    $this->processWarehouseOperation($dp, $production);
                }

                $production->update(['total_secondary_packaging_cost' => round($totalSecondaryPackagingCost, 2)]);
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
        $base = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:productions,id',
            'field' => 'nullable|string',
            'fields' => 'nullable|array',
        ]);

        $rawFields = is_array($request->input('fields'))
            ? $request->input('fields')
            : ($request->filled('field') ? [$request->input('field') => $request->input('value')] : []);

        if (empty($rawFields)) {
            return response()->json(['message' => 'No fields provided for bulk update.'], 422);
        }

        $allowedFields = [
            'date',
            'production_category_id',
            'production_type',
            'supplier_id',
            'client_id',
            'fishery_id',
            'ship_id',
            'origin_id',
            'charge_id',
            'observation',
            'description',
            'allow_invoice',
        ];

        $unknownFields = array_diff(array_keys($rawFields), $allowedFields);
        if (!empty($unknownFields)) {
            return response()->json([
                'message' => 'Unsupported field(s) for bulk update: ' . implode(', ', $unknownFields),
            ], 422);
        }

        $validatedFields = Validator::make($rawFields, [
            'date' => 'sometimes|required|date|before_or_equal:today',
            'production_category_id' => 'sometimes|required|exists:production_categories,id',
            'production_type' => 'sometimes|nullable|string|in:intern,extern,standard,sous_traitance,guano',
            'supplier_id' => 'sometimes|nullable|exists:suppliers,id',
            'client_id' => 'sometimes|nullable|exists:clients,id',
            'fishery_id' => 'sometimes|nullable|exists:fisheries,id',
            'ship_id' => 'sometimes|nullable|exists:ships,id',
            'origin_id' => 'sometimes|nullable|exists:origins,id',
            'charge_id' => 'sometimes|nullable|exists:charges,id',
            'observation' => 'sometimes|nullable|string|max:1000',
            'description' => 'sometimes|nullable|string|max:1000',
            'allow_invoice' => 'sometimes|boolean',
        ])->validate();

        if (array_key_exists('date', $validatedFields)) {
            $targetYear = (int) date('Y', strtotime($validatedFields['date']));
            $supplierClosed = FiscalYearClosing::where('year', $targetYear)->where('is_closed', true)->exists();
            $clientClosed = ClientFiscalYearClosing::where('year', $targetYear)->where('is_closed', true)->exists();
            if ($supplierClosed || $clientClosed) {
                return response()->json([
                    'message' => "Fiscal year {$targetYear} is closed. Cannot update production date.",
                ], 403);
            }
        }

        $ids = array_values(array_unique(array_map('intval', $base['ids'])));
        $productions = Production::with(['detailProductions'])->whereIn('id', $ids)->get();

        $onlyNoteUpdate = empty(array_diff(array_keys($validatedFields), ['observation', 'description']));
        $skippedInvoicedIds = [];
        $updatable = collect();
        foreach ($productions as $prod) {
            if (($prod->supplier_invoice_id || $prod->client_invoice_id) && !$onlyNoteUpdate) {
                $skippedInvoicedIds[] = (int) $prod->id;
                continue;
            }
            $updatable->push($prod);
        }

        if ($updatable->isEmpty()) {
            return response()->json([
                'message' => 'Selected productions are linked to invoices and cannot be modified.',
                'skipped_invoiced_ids' => $skippedInvoicedIds,
                'updated_count' => 0,
            ], 422);
        }

        $oldDataById = [];
        $supplierNameOverride = array_key_exists('supplier_id', $validatedFields)
            ? ($validatedFields['supplier_id'] ? (Supplier::find($validatedFields['supplier_id'])?->name ?: null) : null)
            : null;
        $clientNameOverride = array_key_exists('client_id', $validatedFields)
            ? ($validatedFields['client_id'] ? (Client::find($validatedFields['client_id'])?->name ?: null) : null)
            : null;
        $originNameOverride = array_key_exists('origin_id', $validatedFields)
            ? ($validatedFields['origin_id'] ? (Origin::find($validatedFields['origin_id'])?->name ?: null) : null)
            : null;
        $fisheryNameOverride = array_key_exists('fishery_id', $validatedFields)
            ? ($validatedFields['fishery_id'] ? (Fishery::find($validatedFields['fishery_id'])?->name ?: null) : null)
            : null;

        $this->withoutObserverBroadcast(['Production', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use (
            $updatable,
            $validatedFields,
            &$oldDataById,
            $supplierNameOverride,
            $clientNameOverride,
            $originNameOverride,
            $fisheryNameOverride
        ) {
            DB::transaction(function () use (
                $updatable,
                $validatedFields,
                &$oldDataById,
                $supplierNameOverride,
                $clientNameOverride,
                $originNameOverride,
                $fisheryNameOverride
            ) {
                $descriptionVal = array_key_exists('description', $validatedFields)
                    ? $validatedFields['description']
                    : (array_key_exists('observation', $validatedFields) ? $validatedFields['observation'] : null);
                $hasDescription = array_key_exists('description', $validatedFields) || array_key_exists('observation', $validatedFields);
                $scalarUpdates = array_diff_key($validatedFields, array_flip(['observation', 'description']));

                foreach ($updatable as $prod) {
                    $oldDataById[$prod->id] = $prod->toArray();

                    if (!empty($scalarUpdates)) {
                        $prod->fill($scalarUpdates);
                    }
                    if ($hasDescription) {
                        $prod->forceFill(['description' => $descriptionVal]);
                    }
                    $prod->save();

                    if (array_key_exists('charge_id', $validatedFields)) {
                        $this->computeEquilibrium($prod);
                    }

                    $detailIds = $prod->detailProductions->pluck('id')->all();
                    if (!empty($detailIds)) {
                        $balanceUpdates = [];
                        $opUpdates = [];
                        if (array_key_exists('date', $validatedFields) && !$prod->charge_id) {
                            $balanceUpdates['date'] = $validatedFields['date'];
                        }
                        if (array_key_exists('date', $validatedFields)) {
                            $opUpdates['date'] = $validatedFields['date'];
                        }
                        if (array_key_exists('supplier_id', $validatedFields)) {
                            $balanceUpdates['supplier_name'] = $supplierNameOverride;
                        }
                        if (array_key_exists('client_id', $validatedFields)) {
                            $balanceUpdates['client_name'] = $clientNameOverride;
                            $opUpdates['client_name'] = $clientNameOverride;
                        }
                        if (array_key_exists('origin_id', $validatedFields)) {
                            $balanceUpdates['origin_name'] = $originNameOverride;
                        }
                        if (array_key_exists('fishery_id', $validatedFields)) {
                            $balanceUpdates['fishery_name'] = $fisheryNameOverride;
                        }
                        if (!empty($balanceUpdates)) {
                            WarehouseBalance::where('source_type', 'DetailProduction')
                                ->whereIn('source_id', $detailIds)
                                ->update($balanceUpdates);
                        }
                        if (!empty($opUpdates)) {
                            WarehouseBalanceOperation::where('source_type', 'DetailProduction')
                                ->whereIn('source_id', $detailIds)
                                ->update($opUpdates);
                        }
                    }
                }
            });
        });

        foreach ($updatable as $prod) {
            $prod->load($this->productionBroadcastRelations());
            $this->broadcastChange('Production', 'updated', $prod->id, $prod->toArray(), $oldDataById[$prod->id] ?? []);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json([
            'updated_count' => $updatable->count(),
            'skipped_invoiced_ids' => $skippedInvoicedIds,
            'productions' => $updatable->values(),
        ]);
    }

    public function destroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids))
            return response()->json(['message' => 'No IDs provided'], 400);

        $this->withoutObserverBroadcast(['Production', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($ids) {
            DB::transaction(function () use ($ids) {
                $productions = Production::whereIn('id', $ids)->get();
                foreach ($productions as $production) {
                    $this->reverseWarehouseOperations($production);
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
            'charge.detailCharges.stockable',
            'supplierInvoice',
            'clientInvoice',
            'qualityControls.creator',
            'qualityControls.approver',
            'detailProductions.detailProductionCategory',
            'detailProductions.stockable',
            'detailProductions.warehouse',
            'detailProductions.packageType',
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

    private function processWarehouseOperation(DetailProduction $dp, Production $production): void
    {
        $dp->loadMissing(['detailProductionCategory', 'warehouse']);
        $production->loadMissing(['client', 'supplier', 'origin', 'fishery', 'charge.supplier', 'charge.origin', 'charge.fishery']);

        $weight = $dp->weight ?? 0;
        $totalPrice = $dp->total_price ?? 0;
        $packages = $dp->nbr_box ?? 0;
        $supplierName = $production->supplier?->name ?? '';
        $clientName = $production->client?->name ?? '';

        $trackingNumber = $production->reception_tracking_number[0] ?? null;
        if (!$trackingNumber && $production->charge) {
            $trackingNumber = $production->charge->reception_tracking_number[0] ?? null;
        }

        $balanceDate = $production->date;
        if ($production->charge) {
            $balanceDate = $production->charge->date;
        }

        $originName = $production->origin?->name;
        $fisheryName = $production->fishery?->name;
        if ($production->charge) {
            if (!$originName)
                $originName = $production->charge->origin?->name;
            if (!$fisheryName)
                $fisheryName = $production->charge->fishery?->name;
            if (!$supplierName && $production->charge && $production->charge->supplier) {
                $supplierName = $production->charge->supplier->name;
            }
        }

        // 1. Primary Stock Operation (if warehouse_id is present on $dp)
        if ($dp->warehouse_id && $dp->warehouse_operation && $dp->stockable_type && $dp->stockable_id) {
            if ($dp->warehouse_operation === 'stock_in') {
                WarehouseBalance::create([
                    'warehouse_id' => $dp->warehouse_id,
                    'stockable_type' => $dp->stockable_type,
                    'stockable_id' => $dp->stockable_id,
                    'reception_tracking_number' => $trackingNumber,
                    'warehouse_operation' => 'stock_in',
                    'date' => $balanceDate,
                    'total_weight' => $weight,
                    'remaining_weight' => $weight,
                    'total_price' => $totalPrice,
                    'unit_price' => $dp->unit_price ?? 0,
                    'package_count' => $packages,
                    'package_type_id' => $dp->package_type_id,
                    'supplier_name' => $supplierName ?: null,
                    'origin_name' => $originName,
                    'fishery_name' => $fisheryName,
                    'client_name' => $clientName ?: null,
                    'source_type' => 'DetailProduction',
                    'source_id' => $dp->id,
                    'is_finished' => false,
                ]);
            } else {
                $typeVariants = $this->morphTypeVariants($dp->stockable_type);
                $balances = WarehouseBalance::where('warehouse_id', $dp->warehouse_id)
                    ->whereIn('stockable_type', $typeVariants)
                    ->where('stockable_id', $dp->stockable_id)
                    ->where('warehouse_operation', 'stock_in')
                    ->where('is_finished', false)
                    ->when($trackingNumber, fn($q) => $q->where('reception_tracking_number', $trackingNumber))
                    ->orderBy('date', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                $remainingOutWeight = (float) $weight;
                $remainingOutPkgs = (float) $packages;
                foreach ($balances as $balance) {
                    if ($remainingOutWeight <= 0 && $remainingOutPkgs <= 0) break;
                    $availWeight = max(0.0, (float) $balance->remaining_weight);
                    if ($remainingOutWeight > 0 && $availWeight <= 0) continue;

                    $deductWeight = $remainingOutWeight > 0 ? min($remainingOutWeight, $availWeight) : 0.0;
                    $deductPkgs = 0.0;
                    if ($remainingOutPkgs > 0) {
                        $deductPkgs = ($remainingOutWeight > 0 && $deductWeight < $remainingOutWeight)
                            ? round($remainingOutPkgs * ($deductWeight / $remainingOutWeight), 2)
                            : $remainingOutPkgs;
                    }
                    $unitPrice = (float) ($dp->unit_price ?? $balance->unit_price ?? 0);
                    $splitTotal = $remainingOutWeight > 0
                        ? round($unitPrice * $deductWeight, 2)
                        : (float) $totalPrice;

                    WarehouseBalanceOperation::create([
                        'warehouse_balance_id' => $balance->id,
                        'date' => $production->date,
                        'weight' => $deductWeight,
                        'unit_price' => $unitPrice,
                        'total_price' => $splitTotal,
                        'package_count' => $deductPkgs,
                        'source_type' => 'DetailProduction',
                        'source_id' => $dp->id,
                        'client_name' => $clientName ?: null,
                    ]);
                    $balance->recalculateRemaining();

                    $remainingOutWeight = round($remainingOutWeight - $deductWeight, 2);
                    $remainingOutPkgs = round($remainingOutPkgs - $deductPkgs, 2);
                }
            }
        }

        // 2. Secondary Packaging Stock-out from Warehouse when category & warehouse toggles are enabled
        $category = $dp->detailProductionCategory;
        if (!$category || $category->allow_secondary_packaging || $category->allow_package_type || $category->allow_nbr_box) {
            $targetWarehouseId = $dp->warehouse_id;
            if (!$targetWarehouseId && $dp->warehouse && $dp->warehouse->allow_production_effect) {
                $targetWarehouseId = $dp->warehouse_id;
            }
            if (!$targetWarehouseId) {
                $effWarehouse = Warehouse::where('allow_production_effect', true)->first();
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
                        ->where('warehouse_operation', 'stock_in')
                        ->where('is_finished', false);

                    if ($targetWarehouseId) {
                        $query->where('warehouse_id', $targetWarehouseId);
                    }

                    $packageBalances = $query->orderBy('date', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    // If stock is insufficient in targetWarehouseId, fetch remaining open balances across all warehouses FIFO
                    if ($packageBalances->isEmpty() && $targetWarehouseId) {
                        $packageBalances = WarehouseBalance::where(function ($q) use ($pTypeId) {
                                $q->where(function ($q2) use ($pTypeId) {
                                    $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                                       ->where('stockable_id', $pTypeId);
                                })->orWhere('package_type_id', $pTypeId);
                            })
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
                        $remainingToDeduct -= $deductCount;
                    }
                }
            }
        }
    }

    private function reverseWarehouseOperations(Production $production): void
    {
        foreach ($production->detailProductions as $dp) {
            WarehouseBalance::where('source_type', 'DetailProduction')
                ->where('source_id', $dp->id)
                ->delete();

            $ops = WarehouseBalanceOperation::where('source_type', 'DetailProduction')
                ->where('source_id', $dp->id)
                ->get();
            foreach ($ops as $op) {
                $balance = $op->warehouseBalance;
                $op->delete();
                if ($balance)
                    $balance->recalculateRemaining();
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
