<?php

namespace App\Http\Controllers;

use App\Models\Charge;
use App\Models\DetailChargeCategory;
use App\Models\FiscalYearClosing;
use App\Models\Fishery;
use App\Models\Origin;
use App\Models\Supplier;
use App\Models\DetailCharge;
use App\Models\StockLotMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Rules\WarehouseStockScopeRule;
use App\Services\FishPriceService;
use App\Services\GuanoPriceService;
use App\Services\MoroccanTaxService;
use App\Services\PackagePriceService;
use App\Services\PlafondService;
use App\Services\Stock\StockLotLedgerService;
use App\Support\DetailTotalsSummaryHelper;
use App\Support\DetailStockRegimeValidator;
use App\Support\FishProcessTypeFilterHelper;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ChargeController extends Controller
{
    use BroadcastsModelChanges;
    /**
     * Store a new charge with detail charges and warehouse operations.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'charge_category_id' => 'required|exists:charge_categories,id',
            'reception_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'description' => 'nullable|string|max:1000',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'truck_ids' => 'nullable|array',
            'truck_ids.*' => 'exists:trucks,id',
            'total_price' => 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'total_weight_invoice' => 'nullable|numeric|min:0',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'details' => 'required|array|min:1',
            'details.*.detail_charge_category_id' => 'required|exists:detail_charge_categories,id',
            'details.*.article_description' => 'nullable|string',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.unit_price' => 'nullable|numeric|min:0',
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.weight_invoice' => 'nullable|numeric|min:0',
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'details.*.supplier_id' => 'nullable|exists:suppliers,id',
        ]);

        DetailStockRegimeValidator::validateDetails(
            $data['details'],
            DetailChargeCategory::class,
            'detail_charge_category_id'
        );

        $chargeDateYmd = \Carbon\Carbon::parse((string) $data['date'])->toDateString();
        FishPriceService::assertReadonlyFishPrices(
            $data['details'],
            'charge',
            (int) $data['charge_category_id'],
            $chargeDateYmd
        );
        GuanoPriceService::assertReadonlyGuanoPrices(
            $data['details'],
            'charge',
            (int) $data['charge_category_id'],
            $chargeDateYmd
        );
        PackagePriceService::assertReadonlyPackagePrices(
            $data['details'],
            'purchase_unit_price',
            $chargeDateYmd
        );

        // Auto-calculate missing line item prices and defaults
        foreach ($data['details'] as &$detail) {
            $w = isset($detail['weight']) ? (float) $detail['weight'] : 0;
            $up = isset($detail['unit_price']) ? (float) $detail['unit_price'] : 0;
            $nbr = isset($detail['nbr_box']) ? (float) $detail['nbr_box'] : 0;

            if (empty($detail['total_price']) || (float) $detail['total_price'] == 0) {
                if ($w > 0 && $up > 0) {
                    $detail['total_price'] = round($w * $up, 2);
                } elseif ($nbr > 0 && $up > 0) {
                    $detail['total_price'] = round($nbr * $up, 2);
                }
            }
            if (!isset($detail['weight_invoice']) || $detail['weight_invoice'] === null || $detail['weight_invoice'] === '') {
                $detail['weight_invoice'] = $w > 0 ? $w : null;
            }
        }
        unset($detail);

        // Calculate totals
        $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
        $totalWeight = collect($data['details'])->sum('weight') ?? 0;
        $totalWeightInvoice = collect($data['details'])->sum(function ($d) {
            return isset($d['weight_invoice']) && $d['weight_invoice'] !== null ? (float) $d['weight_invoice'] : (float) ($d['weight'] ?? 0);
        }) ?? 0;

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

        $charge = $this->withoutObserverBroadcast(['Charge', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $totalPrice, $totalWeight, $totalWeightInvoice) {
            return DB::transaction(function () use ($data, $totalPrice, $totalWeight, $totalWeightInvoice) {
                // Create charge
                $charge = Charge::create([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_weight_invoice' => $totalWeightInvoice,
                    'charge_category_id' => $data['charge_category_id'],
                    'reception_tracking_number' => $data['reception_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'description' => $data['description'] ?? null,
                    'supplier_id' => $data['supplier_id'] ?? null,
                ]);

                $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
                    (float) $totalPrice,
                    'charge',
                    'local',
                    isset($data['tva_rate']) ? (float) $data['tva_rate'] : null
                );
                $charge->forceFill([
                    'tva_rate' => $tax['tva_rate'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                ])->save();

                // Attach trucks
                if (!empty($data['truck_ids'])) {
                    $charge->trucks()->sync($data['truck_ids']);
                }

                // Create detail charges + warehouse operations
                foreach ($data['details'] as $detail) {
                    $dc = $charge->detailCharges()->create($detail);
                    $this->processWarehouseOperation($dc, $charge);
                }

                return $charge;
            });
        });

        $charge->load($this->chargeBroadcastRelations($charge));
        PackagePriceService::attachChargeMismatches($charge);
        $this->broadcastChange('Charge', 'created', $charge->id, $charge->toArray());
        $this->broadcastChange('WarehouseBalance', 'updated', $charge->id);

        return response()->json(['charge' => $charge], 201);
    }

    public function show(Charge $charge)
    {
        $charge->load([
            'detailCharges.detailChargeCategory',
            'detailCharges.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailCharges.packageType',
            'detailCharges.warehouse',
            'detailCharges.selectedBalance',
            'detailCharges.truck',
            'supplier',
            'trucks',
            'chargeCategory',
            'fishery',
            'ship',
            'origin',
            'production.qualityControls:id,production_id,charge_id,shipping_id,reference_code,overall_grade,decision,approval_status,conformity_status,conformity_score,inspection_date',
            'qualityControls.items.parameter',
            'qualityControls.creator:id,name',
            'qualityControls.approver:id,name',
            'qualityControls.template:id,code,name_fr,name_en,name_es',
            'supplierInvoice',
        ]);
        PackagePriceService::attachChargeMismatches($charge);
        return response()->json(['charge' => $charge]);
    }

    public function update(Request $request, Charge $charge)
    {
        // Block modification if charge is linked to a supplier invoice
        if ($charge->invoice_id) {
            return response()->json([
                'message' => 'This charge is linked to a supplier invoice and cannot be modified.'
            ], 403);
        }

        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'charge_category_id' => 'required|exists:charge_categories,id',
            'reception_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'description' => 'nullable|string|max:1000',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'truck_ids' => 'nullable|array',
            'total_price' => 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'total_weight_invoice' => 'nullable|numeric|min:0',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'details' => 'required|array|min:1',
            'details.*.detail_charge_category_id' => 'required|exists:detail_charge_categories,id',
            'details.*.article_description' => 'nullable|string',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.unit_price' => 'nullable|numeric|min:0',
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.weight_invoice' => 'nullable|numeric|min:0',
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'details.*.supplier_id' => 'nullable|exists:suppliers,id',
        ]);

        $grandfatheredPairs = DetailStockRegimeValidator::buildGrandfatheredPairs(
            $charge->detailCharges()->get(['detail_charge_category_id', 'warehouse_id']),
            'detail_charge_category_id'
        );
        DetailStockRegimeValidator::validateDetails(
            $data['details'],
            DetailChargeCategory::class,
            'detail_charge_category_id',
            $grandfatheredPairs
        );

        $newDateYmd = \Carbon\Carbon::parse((string) $data['date'])->toDateString();
        $oldDateYmd = $charge->date instanceof \DateTimeInterface
            ? $charge->date->format('Y-m-d')
            : ($charge->date !== null ? substr((string) $charge->date, 0, 10) : null);
        $existingDetails = $charge->detailCharges()->get(['stockable_type', 'stockable_id', 'unit_price']);
        $grandfatheredFishPrices = FishPriceService::buildGrandfatheredFishPriceMultiset(
            $existingDetails,
            'charge',
            $charge->charge_category_id !== null ? (int) $charge->charge_category_id : null,
            $oldDateYmd,
            (int) $data['charge_category_id'],
            $newDateYmd
        );
        FishPriceService::assertReadonlyFishPrices(
            $data['details'],
            'charge',
            (int) $data['charge_category_id'],
            $newDateYmd,
            $grandfatheredFishPrices
        );
        $grandfatheredGuanoPrices = GuanoPriceService::buildGrandfatheredGuanoPriceMultiset(
            $existingDetails,
            'charge',
            $charge->charge_category_id !== null ? (int) $charge->charge_category_id : null,
            $oldDateYmd,
            (int) $data['charge_category_id'],
            $newDateYmd
        );
        GuanoPriceService::assertReadonlyGuanoPrices(
            $data['details'],
            'charge',
            (int) $data['charge_category_id'],
            $newDateYmd,
            $grandfatheredGuanoPrices
        );
        $grandfatheredPackagePrices = PackagePriceService::buildGrandfatheredPackagePriceMultiset(
            $existingDetails,
            'purchase_unit_price',
            $oldDateYmd,
            $newDateYmd
        );
        PackagePriceService::assertReadonlyPackagePrices(
            $data['details'],
            'purchase_unit_price',
            $newDateYmd,
            $grandfatheredPackagePrices
        );

        // Auto-calculate missing line item prices and defaults
        foreach ($data['details'] as &$detail) {
            $w = isset($detail['weight']) ? (float) $detail['weight'] : 0;
            $up = isset($detail['unit_price']) ? (float) $detail['unit_price'] : 0;
            $nbr = isset($detail['nbr_box']) ? (float) $detail['nbr_box'] : 0;

            if (empty($detail['total_price']) || (float) $detail['total_price'] == 0) {
                if ($w > 0 && $up > 0) {
                    $detail['total_price'] = round($w * $up, 2);
                } elseif ($nbr > 0 && $up > 0) {
                    $detail['total_price'] = round($nbr * $up, 2);
                }
            }
            if (!isset($detail['weight_invoice']) || $detail['weight_invoice'] === null || $detail['weight_invoice'] === '') {
                $detail['weight_invoice'] = $w > 0 ? $w : null;
            }
        }
        unset($detail);

        // Capture old state for audit trail
        $oldData = $charge->toArray();

        $charge = $this->withoutObserverBroadcast(['Charge', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $charge) {
            return DB::transaction(function () use ($data, $charge) {
                // Reverse existing warehouse operations
                $this->reverseWarehouseOperations($charge);

                // Delete old detail charges
                $charge->detailCharges()->delete();

                // Recalculate totals
                $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;
                $totalWeightInvoice = collect($data['details'])->sum(function ($d) {
                    return isset($d['weight_invoice']) && $d['weight_invoice'] !== null ? (float) $d['weight_invoice'] : (float) ($d['weight'] ?? 0);
                }) ?? 0;

                $charge->update([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_weight_invoice' => $totalWeightInvoice,
                    'charge_category_id' => $data['charge_category_id'],
                    'reception_tracking_number' => $data['reception_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'description' => $data['description'] ?? null,
                    'supplier_id' => $data['supplier_id'] ?? null,
                ]);

                $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
                    (float) $totalPrice,
                    'charge',
                    'local',
                    isset($data['tva_rate']) ? (float) $data['tva_rate'] : null
                );
                $charge->forceFill([
                    'tva_rate' => $tax['tva_rate'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                ])->save();

                $charge->trucks()->sync($data['truck_ids'] ?? []);

                foreach ($data['details'] as $detail) {
                    $dc = $charge->detailCharges()->create($detail);
                    $this->processWarehouseOperation($dc, $charge);
                }

                return $charge;
            });
        });

        $charge->load($this->chargeBroadcastRelations($charge));
        PackagePriceService::attachChargeMismatches($charge);
        $this->broadcastChange('Charge', 'updated', $charge->id, $charge->toArray(), $oldData);
        $this->broadcastChange('WarehouseBalance', 'updated', $charge->id);

        return response()->json(['charge' => $charge]);
    }

    /**
     * Bulk update allowed fields across multiple un-invoiced charges.
     */
    public function bulkUpdate(Request $request)
    {
        return app(\App\Services\BulkRecordUpdateService::class)->handle('Charge', $request, [
            'reverseWarehouse' => fn (Charge $charge) => $this->reverseWarehouseOperations($charge),
            'processWarehouse' => fn (DetailCharge $dc, Charge $charge) => $this->processWarehouseOperation($dc, $charge),
            'broadcastRelations' => fn (Charge $charge) => $this->chargeBroadcastRelations($charge),
        ]);
    }

    public function destroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids))
            return response()->json(['message' => 'No IDs provided'], 400);

        // Filter out charges that are linked to invoices
        $invoicedCount = Charge::whereIn('id', $ids)->whereNotNull('invoice_id')->count();
        if ($invoicedCount > 0) {
            return response()->json([
                'message' => 'Some charges are linked to supplier invoices and cannot be deleted.',
                'invoiced_count' => $invoicedCount,
            ], 403);
        }

        $this->withoutObserverBroadcast(['Charge', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($ids) {
            DB::transaction(function () use ($ids) {
                $charges = Charge::whereIn('id', $ids)->get();
                foreach ($charges as $charge) {
                    $this->reverseWarehouseOperations($charge);
                    $charge->delete();
                }
            });
        });

        foreach ($ids as $id) {
            $this->broadcastChange('Charge', 'deleted', (int) $id);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json(['message' => 'Deleted', 'count' => count($ids)]);
    }

    private function chargeBroadcastRelations(Charge $charge): array
    {
        $relations = [
            'chargeCategory',
            'supplier',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'production.qualityControls',
            'supplierInvoice',
            'detailCharges.detailChargeCategory',
            'detailCharges.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailCharges.warehouse',
            'detailCharges.packageType',
            'detailCharges.truck',
            'detailCharges.supplier',
        ];
        if (method_exists($charge, 'qualityControl')) {
            $relations[] = 'qualityControl';
        }
        if (method_exists($charge, 'qualityControls')) {
            $relations[] = 'qualityControls:id,production_id,charge_id,shipping_id,reference_code,overall_grade,decision,approval_status,conformity_status,conformity_score,inspection_date';
        }
        return $relations;
    }

    public function get_charges(Request $request)
    {
        $query = Charge::with([
            'chargeCategory',
            'supplier',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'production.qualityControls:id,production_id,charge_id,shipping_id,reference_code,overall_grade,decision,approval_status,conformity_status,conformity_score,inspection_date',
            'qualityControls:id,production_id,charge_id,shipping_id,reference_code,overall_grade,decision,approval_status,conformity_status,conformity_score,inspection_date',
            'qualityControl',
            'supplierInvoice',
            'detailCharges.detailChargeCategory',
            'detailCharges.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailCharges.warehouse',
            'detailCharges.packageType',
            'detailCharges.truck',
            'detailCharges.supplier',
        ]);

        $fishProcessTypeIds = FishProcessTypeFilterHelper::parseProcessTypeIds($request);
        $isDetailFiltered = !empty($fishProcessTypeIds);

        FishProcessTypeFilterHelper::applyFishProcessTypeFilter(
            $query,
            'detailCharges',
            'detail_charges',
            $fishProcessTypeIds
        );

        if ($request->filled('date_start') && $request->filled('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        } elseif ($request->filled('per_page') || $request->filled('page')) {
            $perPage = max(1, (int) $request->input('per_page', 50));
            $page = max(1, (int) $request->input('page', 1));
            $charges = $query->orderBy('date', 'desc')->paginate($perPage, ['*'], 'page', $page)->items();
            PackagePriceService::attachChargeMismatches($charges);
            return response()->json([
                'charges' => $charges,
                'summary' => DetailTotalsSummaryHelper::summarize($charges, 'detail_charges', 'charge', $isDetailFiltered),
            ]);
        } elseif (!$request->has('all')) {
            $query->where('date', '>=', now()->startOfYear()->toDateString());
        }

        $charges = $query->orderBy('date', 'desc')->get();
        PackagePriceService::attachChargeMismatches($charges);
        return response()->json([
            'charges' => $charges,
            'summary' => DetailTotalsSummaryHelper::summarize($charges, 'detail_charges', 'charge', $isDetailFiltered),
        ]);
    }

    /**
     * Get charges with is_production=true that have NO production linked yet.
     * Used by the Charge-Production Management page.
     */
    public function get_production_charges(Request $request)
    {
        $charges = Charge::with([
            'chargeCategory',
            'supplier',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'detailCharges.detailChargeCategory',
            'detailCharges.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailCharges.warehouse',
            'detailCharges.packageType',
        ])
            ->whereHas('chargeCategory', function ($q) {
                $q->where('is_production', true);
            })
            ->whereDoesntHave('production')
            ->orderBy('date', 'desc')
            ->get();

        PackagePriceService::attachChargeMismatches($charges);

        return response()->json(['charges' => $charges]);
    }

    public function checkTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
            'charge_category_id' => 'required|exists:charge_categories,id',
        ]);

        $exists = Charge::where('charge_category_id', $data['charge_category_id'])
            ->whereJsonContains('reception_tracking_number', $data['tracking_number'])
            ->first();

        if ($exists) {
            $supplierName = $exists->supplier?->name ?? '—';
            return response()->json([
                'exists' => true,
                'charge' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'provider' => $supplierName,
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
            'charge_category_id' => 'required|exists:charge_categories,id',
        ]);

        $exists = Charge::where('charge_category_id', $data['charge_category_id'])
            ->whereJsonContains('tracking_onp_numbers', $data['tracking_number'])
            ->first();

        if ($exists) {
            $supplierName = $exists->supplier?->name ?? '—';
            return response()->json([
                'exists' => true,
                'charge' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'provider' => $supplierName,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    /**
     * Process warehouse balance for a detail charge via StockLotLedgerService.
     *
     * stock_in  → creates a WarehouseBalance lot + opening StockLotMovement
     * stock_out → records an explicit-bon exit via StockLotLedgerService
     */
    private function processWarehouseOperation(DetailCharge $dc, Charge $charge): void
    {
        if (!$dc->warehouse_id || !$dc->warehouse_operation || !$dc->stockable_type || !$dc->stockable_id) {
            return;
        }

        $warehouse = $dc->relationLoaded('warehouse')
            ? $dc->warehouse
            : Warehouse::withTrashed()->find($dc->warehouse_id);
        if (!$warehouse || $warehouse->isSparePartsStock()) {
            return;
        }

        $weight = round((float) ($dc->weight ?? 0), 2);
        $totalPrice = round((float) ($dc->total_price ?? 0), 2);
        $packages = round((float) ($dc->nbr_box ?? 0), 2);
        if ($weight <= 0 && $packages <= 0) {
            return;
        }

        $supplierName = $charge->supplier?->name ?? '';
        $hasExplicitDetailBon = WarehouseBalance::normalizeBon($dc->entry_bon !== null ? (string) $dc->entry_bon : null) !== null;
        $rawBon = $dc->entry_bon ?: ($charge->reception_tracking_number[0] ?? null);
        $entryBon = WarehouseBalance::normalizeBon($rawBon !== null ? (string) $rawBon : null);
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        if ($dc->warehouse_operation === 'stock_in') {
            // If multiple lines within THIS SAME charge inherit the header tracking number for the
            // same (warehouse, stockable) without an explicit per-line entry_bon, assign a deterministic
            // sub-bon (e.g. BON-2) while still strictly rejecting cross-document or explicit duplicate bons.
            if ($entryBon !== null && !$hasExplicitDetailBon) {
                $cleanType = WarehouseBalance::normalizeStockableType((string) $dc->stockable_type);
                $siblingIds = $charge->detailCharges()
                    ->where('id', '!=', $dc->id)
                    ->pluck('id')
                    ->all();

                if (!empty($siblingIds)) {
                    $baseBon = $entryBon;
                    $candidateBon = $baseBon;
                    $suffix = 2;
                    while (WarehouseBalance::query()
                        ->where('source_type', 'DetailCharge')
                        ->whereIn('source_id', $siblingIds)
                        ->where('warehouse_id', $dc->warehouse_id)
                        ->where('stockable_id', $dc->stockable_id)
                        ->whereIn('stockable_type', [$cleanType, 'App\\Models\\' . $cleanType])
                        ->where('entry_bon', $candidateBon)
                        ->whereNull('deleted_at')
                        ->exists()) {
                        $candidateBon = "{$baseBon}-{$suffix}";
                        $suffix++;
                    }
                    $entryBon = $candidateBon;
                }
            }

            $result = $ledger->recordEntry([
                'warehouse_id' => $dc->warehouse_id,
                'stockable_type' => $dc->stockable_type,
                'stockable_id' => $dc->stockable_id,
                'entry_bon' => $entryBon,
                'movement_date' => $charge->date,
                'weight' => $weight,
                'package_count' => $packages,
                'unit_price' => $dc->unit_price ?? 0,
                'total_price' => $totalPrice,
                'package_type_id' => $dc->package_type_id,
                'supplier_name' => $supplierName ?: null,
                'origin_name' => $charge->origin?->name,
                'fishery_name' => $charge->fishery?->name,
                'reference_code' => $entryBon ?? "CHG-{$charge->id}",
                'source_type' => 'DetailCharge',
                'source_id' => $dc->id,
            ], $actor, [
                'allow_legacy_blank_bon' => $entryBon === null,
            ]);

            if ($dc->entry_bon !== $result['lot']->entry_bon) {
                $dc->forceFill(['entry_bon' => $result['lot']->entry_bon])->saveQuietly();
            }
        } else {
            $result = $ledger->recordExit([
                'selected_balance_id' => $dc->selected_balance_id,
                'entry_bon' => $entryBon,
                'warehouse_id' => $dc->warehouse_id,
                'stockable_type' => $dc->stockable_type,
                'stockable_id' => $dc->stockable_id,
                'weight' => $weight,
                'package_count' => $packages,
                'unit_price' => $dc->unit_price ?? 0,
                'total_price' => $totalPrice,
                'movement_type' => StockLotMovement::TYPE_ADJUSTMENT,
                'movement_date' => $charge->date,
                'reference_code' => $entryBon ?? "CHG-{$charge->id}",
                'source_type' => 'DetailCharge',
                'source_id' => $dc->id,
            ], $actor);

            $dc->forceFill([
                'selected_balance_id' => $result['lot']->id,
                'entry_bon' => $result['lot']->entry_bon,
            ])->saveQuietly();
        }
    }

    /**
     * Reverse all warehouse operations for a charge's detail charges via StockLotLedgerService.
     */
    private function reverseWarehouseOperations(Charge $charge): void
    {
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        foreach ($charge->detailCharges as $dc) {
            if (!$dc->warehouse_id || !$dc->stockable_type || !$dc->stockable_id) {
                continue;
            }

            $reversals = $ledger->reverseBySource(
                'DetailCharge',
                (int) $dc->id,
                "Charge #{$charge->id} reversed",
                $actor
            );

            // Legacy fallback if a pre-ledger detail had no stock_lot_movements rows
            if (empty($reversals)) {
                if ($dc->warehouse_operation === 'stock_in') {
                    WarehouseBalance::where('source_type', 'DetailCharge')
                        ->where('source_id', $dc->id)
                        ->delete();
                } else {
                    $ops = WarehouseBalanceOperation::where('source_type', 'DetailCharge')
                        ->where('source_id', $dc->id)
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
}
