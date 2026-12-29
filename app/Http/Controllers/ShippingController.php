<?php

namespace App\Http\Controllers;

use App\Models\Shipping;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\Origin;
use App\Models\StockLotMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Rules\WarehouseStockScopeRule;
use App\Services\MoroccanTaxService;
use App\Services\PlafondService;
use App\Services\Stock\StockLotLedgerService;
use App\Support\DetailTotalsSummaryHelper;
use App\Support\DetailStockRegimeValidator;
use App\Support\FishProcessTypeFilterHelper;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ShippingController extends Controller
{
    use BroadcastsModelChanges;
    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'shipping_category_id' => 'required|exists:shipping_categories,id',
            'shipping_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'description' => 'nullable|string|max:1000',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'direction' => 'nullable|string|in:local,export',
            'client_id' => 'nullable|exists:clients,id',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'truck_ids' => 'nullable|array',
            'truck_ids.*' => 'exists:trucks,id',
            'details' => 'required|array|min:1',
            'details.*.detail_shipping_category_id' => 'required|exists:detail_shipping_categories,id',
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
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
        ]);

        DetailStockRegimeValidator::validateDetails(
            $data['details'],
            DetailShippingCategory::class,
            'detail_shipping_category_id'
        );

        $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
        $totalWeight = collect($data['details'])->sum('weight') ?? 0;

        if (!empty($data['client_id'])) {
            $client = Client::find($data['client_id']);
            if ($client && $client->enable_plafond && $client->block_on_plafond) {
                $plafondCheck = app(PlafondService::class)->checkClientPlafond($client, $data['date'], (float)$totalPrice);
                if ($plafondCheck['is_blocked']) {
                    return response()->json([
                        'message' => $plafondCheck['message'] ?: "Le client a atteint son plafond de crédit. Création bloquée.",
                        'plafond_details' => $plafondCheck,
                    ], 422);
                }
            }
        }

        $shipping = $this->withoutObserverBroadcast(['Shipping', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $totalPrice, $totalWeight) {
            return DB::transaction(function () use ($data, $totalPrice, $totalWeight) {
                $shipping = Shipping::create([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'shipping_category_id' => $data['shipping_category_id'],
                    'shipping_tracking_number' => $data['shipping_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'description' => $data['description'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'direction' => $data['direction'] ?? null,
                    'client_id' => $data['client_id'] ?? null,
                ]);

                $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
                    (float) $totalPrice,
                    'shipping',
                    $data['direction'] ?? 'local',
                    isset($data['tva_rate']) ? (float) $data['tva_rate'] : null
                );
                $shipping->forceFill([
                    'tva_rate' => $tax['tva_rate'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                ])->save();

                if (!empty($data['truck_ids'])) {
                    $shipping->trucks()->sync($data['truck_ids']);
                }

                foreach ($data['details'] as $detail) {
                    $ds = $shipping->detailShippings()->create($detail);
                    $this->processWarehouseOperation($ds, $shipping, $detail);
                }

                return $shipping;
            });
        });

        $shipping->load($this->shippingBroadcastRelations());
        $this->broadcastChange('Shipping', 'created', $shipping->id, $shipping->toArray());
        $this->broadcastChange('WarehouseBalance', 'updated', $shipping->id);

        return response()->json(['shipping' => $shipping], 201);
    }

    public function show(Shipping $shipping)
    {
        $shipping->load([
            'detailShippings.detailShippingCategory',
            'detailShippings.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailShippings.packageType',
            'detailShippings.warehouse',
            'detailShippings.selectedBalance',
            'detailShippings.truck',
            'client',
            'trucks',
            'shippingCategory',
            'fishery',
            'ship',
            'origin',
            'qualityControls.items.parameter',
            'qualityControls.creator:id,name',
            'qualityControls.approver:id,name',
            'qualityControls.template:id,code,name_fr,name_en,name_es',
        ]);
        return response()->json(['shipping' => $shipping]);
    }

    public function update(Request $request, Shipping $shipping)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'shipping_category_id' => 'required|exists:shipping_categories,id',
            'shipping_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'description' => 'nullable|string|max:1000',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'direction' => 'nullable|string|in:local,export',
            'client_id' => 'nullable|exists:clients,id',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'truck_ids' => 'nullable|array',
            'details' => 'required|array|min:1',
            'details.*.detail_shipping_category_id' => 'required|exists:detail_shipping_categories,id',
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
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
        ]);

        $grandfatheredPairs = DetailStockRegimeValidator::buildGrandfatheredPairs(
            $shipping->detailShippings()->get(['detail_shipping_category_id', 'warehouse_id']),
            'detail_shipping_category_id'
        );
        DetailStockRegimeValidator::validateDetails(
            $data['details'],
            DetailShippingCategory::class,
            'detail_shipping_category_id',
            $grandfatheredPairs
        );

        // Capture old state for audit trail
        $oldData = $shipping->toArray();

        $shipping = $this->withoutObserverBroadcast(['Shipping', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $shipping) {
            return DB::transaction(function () use ($data, $shipping) {
                $this->reverseWarehouseOperations($shipping);
                $shipping->detailShippings()->delete();

                $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;

                $shipping->update([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'shipping_category_id' => $data['shipping_category_id'],
                    'shipping_tracking_number' => $data['shipping_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'description' => $data['description'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'direction' => $data['direction'] ?? null,
                    'client_id' => $data['client_id'] ?? null,
                ]);

                $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
                    (float) $totalPrice,
                    'shipping',
                    $data['direction'] ?? 'local',
                    isset($data['tva_rate']) ? (float) $data['tva_rate'] : null
                );
                $shipping->forceFill([
                    'tva_rate' => $tax['tva_rate'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                ])->save();

                $shipping->trucks()->sync($data['truck_ids'] ?? []);

                foreach ($data['details'] as $detail) {
                    $ds = $shipping->detailShippings()->create($detail);
                    $this->processWarehouseOperation($ds, $shipping, $detail);
                }

                return $shipping;
            });
        });

        $shipping->load($this->shippingBroadcastRelations());
        $this->broadcastChange('Shipping', 'updated', $shipping->id, $shipping->toArray(), $oldData);
        $this->broadcastChange('WarehouseBalance', 'updated', $shipping->id);

        return response()->json(['shipping' => $shipping]);
    }

    /**
     * Bulk update allowed fields across multiple un-invoiced shippings.
     */
    public function bulkUpdate(Request $request)
    {
        return app(\App\Services\BulkRecordUpdateService::class)->handle('Shipping', $request, [
            'reverseWarehouse' => fn (Shipping $shipping) => $this->reverseWarehouseOperations($shipping),
            'processWarehouse' => fn (DetailShipping $ds, Shipping $shipping, array $detailData = []) => $this->processWarehouseOperation($ds, $shipping, $detailData, true),
            'broadcastRelations' => fn () => $this->shippingBroadcastRelations(),
        ]);
    }

    public function destroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids))
            return response()->json(['message' => 'No IDs provided'], 400);

        $this->withoutObserverBroadcast(['Shipping', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($ids) {
            DB::transaction(function () use ($ids) {
                $shippings = Shipping::whereIn('id', $ids)->get();
                foreach ($shippings as $shipping) {
                    $this->reverseWarehouseOperations($shipping);
                    $shipping->delete();
                }
            });
        });

        foreach ($ids as $id) {
            $this->broadcastChange('Shipping', 'deleted', (int) $id);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json(['message' => 'Deleted', 'count' => count($ids)]);
    }

    private function shippingBroadcastRelations(): array
    {
        return [
            'shippingCategory',
            'client',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'clientInvoice',
            'qualityControls:id,production_id,charge_id,shipping_id,reference_code,overall_grade,decision,approval_status,conformity_status,conformity_score,inspection_date',
            'detailShippings.detailShippingCategory',
            'detailShippings.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailShippings.warehouse',
            'detailShippings.packageType',
            'detailShippings.truck',
        ];
    }

    public function get_shippings(Request $request)
    {
        $query = Shipping::with([
            'shippingCategory',
            'client',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'clientInvoice',
            'qualityControls:id,production_id,charge_id,shipping_id,reference_code,overall_grade,decision,approval_status,conformity_status,conformity_score,inspection_date',
            'detailShippings.detailShippingCategory',
            'detailShippings.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
            'detailShippings.warehouse',
            'detailShippings.packageType',
            'detailShippings.truck',
        ]);

        $fishProcessTypeIds = FishProcessTypeFilterHelper::parseProcessTypeIds($request);
        $isDetailFiltered = !empty($fishProcessTypeIds);

        FishProcessTypeFilterHelper::applyFishProcessTypeFilter(
            $query,
            'detailShippings',
            'detail_shippings',
            $fishProcessTypeIds
        );

        if ($request->filled('date_start') && $request->filled('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        } elseif ($request->filled('per_page') || $request->filled('page')) {
            $perPage = max(1, (int) $request->input('per_page', 50));
            $page = max(1, (int) $request->input('page', 1));
            $shippings = $query->orderBy('date', 'desc')->paginate($perPage, ['*'], 'page', $page)->items();
            return response()->json([
                'shippings' => $shippings,
                'summary' => DetailTotalsSummaryHelper::summarize($shippings, 'detail_shippings', 'shipping', $isDetailFiltered),
            ]);
        } elseif (!$request->has('all')) {
            $query->where('date', '>=', now()->startOfYear()->toDateString());
        }

        $shippings = $query->orderBy('date', 'desc')->get();
        return response()->json([
            'shippings' => $shippings,
            'summary' => DetailTotalsSummaryHelper::summarize($shippings, 'detail_shippings', 'shipping', $isDetailFiltered),
        ]);
    }

    public function checkShippingTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'shipping_tracking_number' => 'required|string',
            'shipping_category_id' => 'required|exists:shipping_categories,id',
        ]);

        $exists = Shipping::where('shipping_category_id', $data['shipping_category_id'])
            ->whereJsonContains('shipping_tracking_number', $data['shipping_tracking_number'])
            ->first();

        if ($exists) {
            $clientName = $exists->client?->name ?? '—';
            return response()->json([
                'exists' => true,
                'shipping' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'client' => $clientName,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    private function processWarehouseOperation(DetailShipping $ds, Shipping $shipping, array $detailData = [], bool $allowLegacyBulkLookup = false): void
    {
        $ds->loadMissing(['warehouse']);
        if ($ds->warehouse_id) {
            $assignedWh = $ds->warehouse ?: Warehouse::withTrashed()->find($ds->warehouse_id);
            if (!$assignedWh || $assignedWh->isSparePartsStock()) {
                return;
            }
        }

        $weight = round((float) ($ds->weight ?? 0), 2);
        $totalPrice = round((float) ($ds->total_price ?? 0), 2);
        $packages = round((float) ($ds->nbr_box ?? 0), 2);
        $clientName = $shipping->client?->name ?? '';
        $shippingRef = $shipping->shipping_tracking_number[0] ?? "SHIP-{$shipping->id}";
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        if ($ds->warehouse_id && $ds->warehouse_operation && $ds->stockable_type && $ds->stockable_id && ($weight > 0 || $packages > 0)) {
            if ($ds->warehouse_operation === 'stock_in') {
                $rawBon = $detailData['entry_bon'] ?? $ds->entry_bon ?? ($shipping->shipping_tracking_number[0] ?? null);
                $entryBon = WarehouseBalance::normalizeBon($rawBon !== null ? (string) $rawBon : null);

                $result = $ledger->recordEntry([
                    'warehouse_id' => $ds->warehouse_id,
                    'stockable_type' => $ds->stockable_type,
                    'stockable_id' => $ds->stockable_id,
                    'entry_bon' => $entryBon,
                    'movement_date' => $shipping->date,
                    'weight' => $weight,
                    'package_count' => $packages,
                    'unit_price' => $ds->unit_price ?? 0,
                    'total_price' => $totalPrice,
                    'package_type_id' => $ds->package_type_id ?? (str_contains((string) $ds->stockable_type, 'PackageType') ? $ds->stockable_id : null),
                    'client_name' => $clientName ?: null,
                    'origin_name' => $shipping->origin?->name,
                    'reference_code' => $shippingRef,
                    'source_type' => 'DetailShipping',
                    'source_id' => $ds->id,
                ], $actor, [
                    'allow_legacy_blank_bon' => $entryBon === null,
                    'skip_wap_override' => true,
                ]);

                if ($ds->entry_bon !== $result['lot']->entry_bon) {
                    $ds->forceFill(['entry_bon' => $result['lot']->entry_bon])->saveQuietly();
                }
            } else {
                // stock_out: explicit user-selected lot/bon ONLY — NO silent FIFO fallback, NO silent over-exit clamping
                $selBalId = $detailData['selected_balance_id'] ?? $ds->selected_balance_id ?? null;
                $rawBon = $detailData['entry_bon'] ?? $ds->entry_bon ?? null;
                $entryBon = WarehouseBalance::normalizeBon($rawBon !== null ? (string) $rawBon : null);

                // In bulk-update of pre-Stage-7 legacy rows that had no persisted selected_balance_id,
                // look up an open lot in the same warehouse and still route through StockLotLedgerService.
                if ($allowLegacyBulkLookup && !$selBalId && $entryBon === null) {
                    $shortType = WarehouseBalance::normalizeStockableType((string) $ds->stockable_type);
                    $typeVariants = array_values(array_unique([$ds->stockable_type, $shortType, 'App\\Models\\' . $shortType]));
                    $legacyBal = WarehouseBalance::where('warehouse_id', $ds->warehouse_id)
                        ->whereIn('stockable_type', $typeVariants)
                        ->where('stockable_id', $ds->stockable_id)
                        ->where('warehouse_operation', 'stock_in')
                        ->where('is_finished', false)
                        ->where('remaining_weight', '>=', $weight)
                        ->orderBy('date', 'asc')
                        ->orderBy('id', 'asc')
                        ->first();
                    if ($legacyBal) {
                        $selBalId = $legacyBal->id;
                    }
                }

                $result = $ledger->recordExit([
                    'selected_balance_id' => $selBalId,
                    'entry_bon' => $entryBon,
                    'warehouse_id' => $ds->warehouse_id,
                    'stockable_type' => $ds->stockable_type,
                    'stockable_id' => $ds->stockable_id,
                    'weight' => $weight,
                    'package_count' => $packages,
                    'unit_price' => $ds->unit_price ?? 0,
                    'total_price' => $totalPrice,
                    'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
                    'movement_date' => $shipping->date,
                    'reference_code' => $shippingRef,
                    'source_type' => 'DetailShipping',
                    'source_id' => $ds->id,
                    'client_name' => $clientName ?: null,
                ], $actor);

                $ds->forceFill([
                    'selected_balance_id' => $result['lot']->id,
                    'entry_bon' => $result['lot']->entry_bon,
                ])->saveQuietly();
            }
        }

        // Secondary Packaging / Linked Package Component Stock-out from Emballage Warehouse
        $targetWarehouseId = null;
        if ($ds->warehouse_id && $ds->warehouse && $ds->warehouse->allow_production_effect && !$ds->warehouse->isSparePartsStock()) {
            $targetWarehouseId = $ds->warehouse_id;
        } else {
            $effWarehouse = Warehouse::merchandise()->where('allow_production_effect', true)->first();
            if ($effWarehouse) {
                $targetWarehouseId = $effWarehouse->id;
            }
        }

        if ($targetWarehouseId) {
            $packageTypeId = $ds->package_type_id;
            $nbrBox = (float) ($ds->nbr_box ?? 0);
            if ($packageTypeId && $nbrBox > 0) {
                $packagesToDeduct = [];

                // a) Linked Package Components (e.g. Carton linked to Package 24)
                $parentLinks = \App\Models\PackageTypeComponent::where('target_package_type_id', $packageTypeId)->get();

                if ($parentLinks->count() > 0) {
                    foreach ($parentLinks as $link) {
                        $packagesToDeduct[] = [
                            'package_type_id' => $link->package_type_id,
                            'count' => $nbrBox * (float) ($link->multiplier ?? 1.0),
                        ];
                    }
                } else {
                    $packagesToDeduct[] = [
                        'package_type_id' => $packageTypeId,
                        'count' => $nbrBox,
                    ];
                }

                // b) Secondary Packaging Config Components (e.g. caisses, cellophane, plastik, etc.)
                $secConfig = \App\Models\PackageSecondaryConfig::getConfigForPackageAndDate($packageTypeId, $shipping->date);
                if ($secConfig) {
                    foreach ($secConfig->resolved_components as $comp) {
                        $cQte = (float) ($comp['qte'] ?? 0);
                        if ($cQte > 0 && !empty($comp['name'])) {
                            $cName = trim($comp['name']);
                            $matchedPkg = \App\Models\PackageType::where('name_fr', 'LIKE', $cName)
                                ->orWhere('name_en', 'LIKE', $cName)
                                ->orWhere('name_es', 'LIKE', $cName)
                                ->first();
                            if ($matchedPkg && $matchedPkg->id !== $packageTypeId) {
                                $packagesToDeduct[] = [
                                    'package_type_id' => $matchedPkg->id,
                                    'count' => $nbrBox * $cQte,
                                ];
                            }
                        }
                    }
                }

                foreach ($packagesToDeduct as $pkgItem) {
                    $pTypeId = $pkgItem['package_type_id'];
                    $remainingToDeduct = $pkgItem['count'];

                    $packageBalances = WarehouseBalance::where('warehouse_id', $targetWarehouseId)
                        ->whereHas('warehouse', fn ($w) => $w->merchandise())
                        ->where(function ($q) use ($pTypeId) {
                            $q->where(function ($q2) use ($pTypeId) {
                                $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                                   ->where('stockable_id', $pTypeId);
                            })->orWhere('package_type_id', $pTypeId);
                        })
                        ->where('warehouse_operation', 'stock_in')
                        ->where('is_finished', false)
                        ->orderBy('date', 'asc')
                        ->get();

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
                                'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
                                'movement_date' => $shipping->date,
                                'reference_code' => $shippingRef,
                                'source_type' => 'DetailShipping',
                                'source_id' => $ds->id,
                                'client_name' => $clientName ?: null,
                            ], $actor);
                        } else {
                            WarehouseBalanceOperation::create([
                                'warehouse_balance_id' => $packageBalance->id,
                                'date' => $shipping->date,
                                'weight' => 0,
                                'unit_price' => $packageBalance->unit_price ?? 0,
                                'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                                'package_count' => $deductCount,
                                'source_type' => 'DetailShipping',
                                'source_id' => $ds->id,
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

    private function reverseWarehouseOperations(Shipping $shipping): void
    {
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        foreach ($shipping->detailShippings as $ds) {
            $reversals = $ledger->reverseBySource(
                'DetailShipping',
                (int) $ds->id,
                "Shipping #{$shipping->id} reversed",
                $actor
            );

            // Legacy fallback if a pre-ledger detail had no stock_lot_movements rows
            if (empty($reversals)) {
                WarehouseBalance::where('source_type', 'DetailShipping')
                    ->where('source_id', $ds->id)
                    ->delete();

                $ops = WarehouseBalanceOperation::where('source_type', 'DetailShipping')
                    ->where('source_id', $ds->id)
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



