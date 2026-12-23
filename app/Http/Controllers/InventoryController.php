<?php

namespace App\Http\Controllers;

use App\Models\Inventory;
use App\Models\DetailInventory;
use App\Models\StockLotMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseStockReset;
use App\Rules\WarehouseStockScopeRule;
use App\Services\Stock\StockLotLedgerService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * Store a new inventory with detail inventories and warehouse operations.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'inventory_tracking_number' => 'nullable|array',
            'description' => 'nullable|string|max:1000',
            'details' => 'required|array|min:1',
            'details.*.detail_inventory_category_id' => 'nullable|exists:detail_inventory_categories,id',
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
        ]);

        $inventory = $this->withoutObserverBroadcast(['Inventory', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data) {
            return DB::transaction(function () use ($data) {
                $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;

                $inventory = Inventory::create([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'inventory_tracking_number' => $data['inventory_tracking_number'] ?? null,
                    'description' => $data['description'] ?? null,
                ]);

                foreach ($data['details'] as $detail) {
                    $di = $inventory->detailInventories()->create($detail);
                    $this->processWarehouseOperation($di, $inventory);
                }

                return $inventory;
            });
        });

        $inventory->load([
            'detailInventories.detailInventoryCategory',
            'detailInventories.stockable',
            'detailInventories.warehouse',
            'detailInventories.packageType',
        ]);
        $this->broadcastChange('Inventory', 'created', $inventory->id, $inventory->toArray());
        $this->broadcastChange('WarehouseBalance', 'updated', $inventory->id);

        return response()->json(['inventory' => $inventory], 201);
    }

    public function show(Inventory $inventory)
    {
        $inventory->load(
            'detailInventories.detailInventoryCategory',
            'detailInventories.packageType',
            'detailInventories.warehouse',
            'detailInventories.selectedBalance',
            'detailInventories.stockable'
        );
        return response()->json(['inventory' => $inventory]);
    }

    public function update(Request $request, Inventory $inventory)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'inventory_tracking_number' => 'nullable|array',
            'description' => 'nullable|string|max:1000',
            'details' => 'required|array|min:1',
            'details.*.detail_inventory_category_id' => 'nullable|exists:detail_inventory_categories,id',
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
        ]);

        $oldData = $inventory->toArray();

        $inventory = $this->withoutObserverBroadcast(['Inventory', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $inventory) {
            return DB::transaction(function () use ($data, $inventory) {
                // Reverse existing warehouse operations
                $this->reverseWarehouseOperations($inventory);

                // Delete old detail inventories
                $inventory->detailInventories()->delete();

                $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;

                $inventory->update([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'inventory_tracking_number' => $data['inventory_tracking_number'] ?? null,
                    'description' => $data['description'] ?? null,
                ]);

                foreach ($data['details'] as $detail) {
                    $di = $inventory->detailInventories()->create($detail);
                    $this->processWarehouseOperation($di, $inventory);
                }

                return $inventory;
            });
        });

        $inventory->load([
            'detailInventories.detailInventoryCategory',
            'detailInventories.stockable',
            'detailInventories.warehouse',
            'detailInventories.packageType',
        ]);
        $this->broadcastChange('Inventory', 'updated', $inventory->id, $inventory->toArray(), $oldData);
        $this->broadcastChange('WarehouseBalance', 'updated', $inventory->id);

        return response()->json(['inventory' => $inventory]);
    }

    public function destroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids)) return response()->json(['message' => 'No IDs provided'], 400);

        $this->withoutObserverBroadcast(['Inventory', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($ids) {
            DB::transaction(function () use ($ids) {
                $inventories = Inventory::whereIn('id', $ids)->get();
                foreach ($inventories as $inventory) {
                    $this->reverseWarehouseOperations($inventory);
                    $inventory->delete();
                }
            });
        });

        foreach ($ids as $id) {
            $this->broadcastChange('Inventory', 'deleted', (int) $id);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json(['message' => 'Deleted', 'count' => count($ids)]);
    }

    public function get_inventories(Request $request)
    {
        $query = Inventory::with([
            'detailInventories.detailInventoryCategory',
            'detailInventories.stockable',
            'detailInventories.warehouse',
            'detailInventories.packageType',
        ]);

        if ($request->has('date_start') && $request->has('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        } elseif ($request->has('per_page') || $request->has('page')) {
            $perPage = (int) $request->input('per_page', 50);
            return response()->json(['inventories' => $query->orderBy('date', 'desc')->paginate($perPage)->items()]);
        } elseif (!$request->has('all')) {
            $query->where('date', '>=', now()->startOfYear()->toDateString());
        }

        $inventories = $query->orderBy('date', 'desc')->get();
        return response()->json(['inventories' => $inventories]);
    }

    /**
     * Check if an inventory tracking number already exists.
     */
    public function checkTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
        ]);

        $exists = Inventory::whereJsonContains('inventory_tracking_number', $data['tracking_number'])
            ->first();

        if ($exists) {
            return response()->json([
                'exists' => true,
                'inventory' => [
                    'date' => $exists->date instanceof \Carbon\Carbon ? $exists->date->format('Y-m-d') : (string) $exists->date,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    /**
     * Process warehouse balance for a detail inventory via StockLotLedgerService.
     */
    private function processWarehouseOperation(DetailInventory $di, Inventory $inventory): void
    {
        if (!$di->warehouse_id || !$di->warehouse_operation || !$di->stockable_type || !$di->stockable_id) {
            return;
        }

        $warehouse = $di->relationLoaded('warehouse')
            ? $di->warehouse
            : Warehouse::withTrashed()->find($di->warehouse_id);
        if (!$warehouse || $warehouse->isSparePartsStock()) {
            return;
        }

        $weight = round((float) ($di->weight ?? 0), 2);
        $totalPrice = round((float) ($di->total_price ?? 0), 2);
        $packages = round((float) ($di->nbr_box ?? 0), 2);
        if ($weight <= 0 && $packages <= 0) {
            return;
        }

        $headerTracking = $inventory->inventory_tracking_number[0] ?? null;
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        if ($di->warehouse_operation === 'stock_in') {
            $hasExplicitDetailBon = WarehouseBalance::normalizeBon($di->entry_bon !== null ? (string) $di->entry_bon : null) !== null;
            $rawBon = $di->entry_bon ?: $headerTracking;
            $entryBon = WarehouseBalance::normalizeBon($rawBon !== null ? (string) $rawBon : null);

            if ($entryBon !== null && !$hasExplicitDetailBon) {
                $cleanType = WarehouseBalance::normalizeStockableType((string) $di->stockable_type);
                $siblingIds = $inventory->detailInventories()
                    ->where('id', '!=', $di->id)
                    ->pluck('id')
                    ->all();

                if (!empty($siblingIds)) {
                    $baseBon = $entryBon;
                    $candidateBon = $baseBon;
                    $suffix = 2;
                    while (WarehouseBalance::query()
                        ->where('source_type', 'DetailInventory')
                        ->whereIn('source_id', $siblingIds)
                        ->where('warehouse_id', $di->warehouse_id)
                        ->where('stockable_id', $di->stockable_id)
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
                'warehouse_id' => $di->warehouse_id,
                'stockable_type' => $di->stockable_type,
                'stockable_id' => $di->stockable_id,
                'entry_bon' => $entryBon,
                'movement_date' => $inventory->date,
                'weight' => $weight,
                'package_count' => $packages,
                'unit_price' => $di->unit_price ?? 0,
                'total_price' => $totalPrice,
                'package_type_id' => $di->package_type_id,
                'reference_code' => $entryBon ?? "INV-{$inventory->id}",
                'source_type' => 'DetailInventory',
                'source_id' => $di->id,
            ], $actor, [
                'allow_legacy_blank_bon' => $entryBon === null,
                'skip_wap_override' => true,
            ]);

            if ($di->entry_bon !== $result['lot']->entry_bon) {
                $di->forceFill(['entry_bon' => $result['lot']->entry_bon])->saveQuietly();
            }
        } else {
            // stock_out
            $explicitBalId = $di->selected_balance_id ? (int) $di->selected_balance_id : null;
            $explicitBon = WarehouseBalance::normalizeBon($di->entry_bon !== null ? (string) $di->entry_bon : null);

            if ($explicitBalId !== null || $explicitBon !== null) {
                $result = $ledger->recordExit([
                    'selected_balance_id' => $explicitBalId,
                    'entry_bon' => $explicitBon,
                    'warehouse_id' => $di->warehouse_id,
                    'stockable_type' => $di->stockable_type,
                    'stockable_id' => $di->stockable_id,
                    'weight' => $weight,
                    'package_count' => $packages,
                    'unit_price' => $di->unit_price ?? 0,
                    'total_price' => $totalPrice,
                    'movement_type' => StockLotMovement::TYPE_ADJUSTMENT,
                    'movement_date' => $inventory->date,
                    'reference_code' => $headerTracking ?? "INV-{$inventory->id}",
                    'source_type' => 'DetailInventory',
                    'source_id' => $di->id,
                ], $actor);

                $di->forceFill([
                    'selected_balance_id' => $result['lot']->id,
                    'entry_bon' => $result['lot']->entry_bon,
                ])->saveQuietly();
            } else {
                // Legacy stock_out matched by inventory tracking number if present
                $shortType = ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', (string) $di->stockable_type), '\\/');
                $typeVariants = array_values(array_unique([$di->stockable_type, $shortType, 'App\\Models\\' . $shortType]));
                $balance = WarehouseBalance::where('warehouse_id', $di->warehouse_id)
                    ->whereIn('stockable_type', $typeVariants)
                    ->where('stockable_id', $di->stockable_id)
                    ->where('warehouse_operation', 'stock_in')
                    ->where('is_finished', false)
                    ->when($headerTracking, fn ($q) => $q->where('reception_tracking_number', $headerTracking))
                    ->orderBy('date', 'asc')
                    ->first();

                if ($balance) {
                    $result = $ledger->recordExit([
                        'warehouse_balance_id' => $balance->id,
                        'warehouse_id' => $di->warehouse_id,
                        'stockable_type' => $di->stockable_type,
                        'stockable_id' => $di->stockable_id,
                        'weight' => $weight,
                        'package_count' => $packages,
                        'unit_price' => $di->unit_price ?? 0,
                        'total_price' => $totalPrice,
                        'movement_type' => StockLotMovement::TYPE_ADJUSTMENT,
                        'movement_date' => $inventory->date,
                        'reference_code' => $headerTracking ?? "INV-{$inventory->id}",
                        'source_type' => 'DetailInventory',
                        'source_id' => $di->id,
                    ], $actor);

                    $di->forceFill([
                        'selected_balance_id' => $result['lot']->id,
                        'entry_bon' => $result['lot']->entry_bon,
                    ])->saveQuietly();
                }
            }
        }
    }

    /**
     * Reverse all warehouse operations for an inventory's detail inventories via StockLotLedgerService.
     */
    private function reverseWarehouseOperations(Inventory $inventory): void
    {
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        foreach ($inventory->detailInventories as $di) {
            if (!$di->warehouse_id || !$di->stockable_type || !$di->stockable_id) {
                continue;
            }

            $reversals = $ledger->reverseBySource(
                'DetailInventory',
                (int) $di->id,
                "Inventory #{$inventory->id} reversed",
                $actor
            );

            // Legacy fallback if a pre-ledger detail had no stock_lot_movements rows
            if (empty($reversals)) {
                if ($di->warehouse_operation === 'stock_in') {
                    WarehouseBalance::where('source_type', 'DetailInventory')
                        ->where('source_id', $di->id)
                        ->delete();
                } else {
                    $ops = WarehouseBalanceOperation::where('source_type', 'DetailInventory')
                        ->where('source_id', $di->id)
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
     * Preview which articles and balances will be zeroed out for given warehouses and date.
     */
    public function previewReset(Request $request)
    {
        $rawWarehouseIds = $request->input('warehouse_ids', []);
        if (is_string($rawWarehouseIds)) {
            $rawWarehouseIds = array_values(array_filter(array_map('trim', explode(',', $rawWarehouseIds)), fn ($v) => $v !== ''));
            $request->merge(['warehouse_ids' => $rawWarehouseIds]);
        }

        $data = $request->validate([
            'warehouse_ids' => 'nullable|array',
            'warehouse_ids.*' => ['integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'date' => 'nullable|date',
        ]);

        $warehouseIds = array_values(array_unique(array_map('intval', $data['warehouse_ids'] ?? [])));
        $date = $data['date'] ?? now()->toDateString();

        if (empty($warehouseIds)) {
            return response()->json([
                'warehouses' => [],
                'grand_total_weight' => 0,
                'grand_total_price' => 0,
                'grand_articles_count' => 0,
            ]);
        }

        $warehouses = Warehouse::merchandise()->whereIn('id', $warehouseIds)->get();
        $previewData = [];
        $grandTotalWeight = 0;
        $grandTotalPrice = 0;
        $grandArticlesCount = 0;

        foreach ($warehouses as $wh) {
            $balances = WarehouseBalance::with(['stockable', 'packageType'])
                ->where('warehouse_id', $wh->id)
                ->where('warehouse_operation', 'stock_in')
                ->whereDate('date', '<=', $date)
                ->where('is_finished', false)
                ->where(function ($q) {
                    $q->where('remaining_weight', '>', 0)
                      ->orWhere('package_count', '>', 0);
                })
                ->get();

            $whWeight = (float) $balances->sum('remaining_weight');
            $whPrice = (float) $balances->sum(fn($b) => (float) $b->effective_total_price);
            $distinctArticles = $balances->unique(fn($b) => $b->stockable_type . '_' . $b->stockable_id);

            $articlesList = $distinctArticles->map(function ($b) use ($balances) {
                $group = $balances->where('stockable_type', $b->stockable_type)->where('stockable_id', $b->stockable_id);
                return [
                    'stockable_type' => $b->clean_stockable_type,
                    'stockable_id' => $b->stockable_id,
                    'article_name' => $b->article_name,
                    'remaining_weight' => round($group->sum('remaining_weight'), 2),
                    'package_count' => round($group->sum('package_count'), 2),
                    'total_price' => round($group->sum(fn($item) => (float) $item->effective_total_price), 2),
                    'balance_count' => $group->count(),
                ];
            })->values();

            $grandTotalWeight += $whWeight;
            $grandTotalPrice += $whPrice;
            $grandArticlesCount += $distinctArticles->count();

            $previewData[] = [
                'warehouse_id' => $wh->id,
                'warehouse_name' => $wh->name,
                'total_weight' => round($whWeight, 2),
                'total_price' => round($whPrice, 2),
                'articles_count' => $distinctArticles->count(),
                'balances_count' => $balances->count(),
                'articles' => $articlesList,
            ];
        }

        return response()->json([
            'warehouses' => $previewData,
            'grand_total_weight' => round($grandTotalWeight, 2),
            'grand_total_price' => round($grandTotalPrice, 2),
            'grand_articles_count' => $grandArticlesCount,
        ]);
    }

    /**
     * Reset / initialize all articles in selected warehouses to 0 at the given date.
     */
    public function resetWarehouseStock(Request $request)
    {
        $data = $request->validate([
            'warehouse_ids' => 'required|array|min:1',
            'warehouse_ids.*' => ['integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'date' => 'required|date',
            'reason' => 'nullable|string|max:1000',
        ]);

        $result = $this->withoutObserverBroadcast(['Inventory', 'WarehouseBalance', 'WarehouseBalanceOperation', 'Warehouse'], function () use ($data) {
            return DB::transaction(function () use ($data) {
                $createdResets = [];
                $totalClearedWeightAll = 0;
                $totalClearedPriceAll = 0;
                $totalBalancesAffectedAll = 0;

                $merchandiseWarehouses = Warehouse::merchandise()
                    ->whereIn('id', array_values(array_unique(array_map('intval', $data['warehouse_ids']))))
                    ->get()
                    ->keyBy('id');

                foreach ($data['warehouse_ids'] as $whId) {
                    $warehouse = $merchandiseWarehouses->get((int) $whId);
                    if (!$warehouse || $warehouse->isSparePartsStock()) {
                        continue;
                    }
                    $balances = WarehouseBalance::where('warehouse_id', $whId)
                        ->where('warehouse_operation', 'stock_in')
                        ->whereDate('date', '<=', $data['date'])
                        ->where('is_finished', false)
                        ->where(function ($q) {
                            $q->where('remaining_weight', '>', 0)
                              ->orWhere('package_count', '>', 0);
                        })
                        ->get();

                    $totalWeight = 0;
                    $totalPrice = 0;
                    $distinctArticles = [];

                    $resetRecord = WarehouseStockReset::create([
                        'warehouse_id' => $whId,
                        'reset_date' => $data['date'],
                        'reason' => $data['reason'] ?? null,
                        'created_by' => auth()->id(),
                        'total_weight_cleared' => 0,
                        'total_price_cleared' => 0,
                        'articles_count' => 0,
                        'balances_affected_count' => 0,
                    ]);

                    $ledger = app(StockLotLedgerService::class);
                    $actor = auth()->user();
                    $affectedCount = 0;

                    foreach ($balances as $balance) {
                        $isPkg = WarehouseBalance::normalizeStockableType((string) $balance->stockable_type) === 'PackageType';
                        $clearedWeight = max(0.0, round((float) $balance->remaining_weight, 2));
                        $alreadyOutPkgs = (float) $balance->operations()->sum('package_count');
                        $clearedPkgs = max(0.0, round((float) ($balance->package_count ?? 0) - $alreadyOutPkgs, 2));

                        if (($isPkg && $clearedPkgs <= 0.001) || (!$isPkg && $clearedWeight <= 0.001 && $clearedPkgs <= 0.001)) {
                            continue;
                        }

                        $clearedPrice = (float) ($balance->effective_total_price ?: round(($balance->unit_price ?? 0) * ($isPkg ? $clearedPkgs : $clearedWeight), 2));

                        $ledger->recordAdjustment([
                            'warehouse_balance_id' => $balance->id,
                            'signed_weight' => -$clearedWeight,
                            'signed_packages' => -$clearedPkgs,
                            'movement_date' => $data['date'],
                            'reason' => !empty($data['reason']) ? $data['reason'] : 'Stock Reset Checkpoint',
                            'reference_code' => "RESET-{$resetRecord->id}",
                            'source_type' => 'WarehouseStockReset',
                            'source_id' => $resetRecord->id,
                        ], $actor);

                        $totalWeight += $clearedWeight;
                        $totalPrice += $clearedPrice;
                        $distinctArticles[$balance->stockable_type . '_' . $balance->stockable_id] = true;
                        $affectedCount++;
                    }

                    $resetRecord->update([
                        'total_weight_cleared' => round($totalWeight, 2),
                        'total_price_cleared' => round($totalPrice, 2),
                        'articles_count' => count($distinctArticles),
                        'balances_affected_count' => $affectedCount,
                    ]);

                    $warehouse->recalculateTotalWeight();

                    $resetRecord->load(['warehouse', 'creator']);
                    $createdResets[] = $resetRecord;

                    $totalClearedWeightAll += $totalWeight;
                    $totalClearedPriceAll += $totalPrice;
                    $totalBalancesAffectedAll += $affectedCount;
                }

                return [
                    'resets' => $createdResets,
                    'total_weight_cleared' => round($totalClearedWeightAll, 2),
                    'total_price_cleared' => round($totalClearedPriceAll, 2),
                    'balances_affected' => $totalBalancesAffectedAll,
                    'warehouses_count' => count($data['warehouse_ids']),
                ];
            });
        });

        foreach ($result['resets'] as $resetRecord) {
            $this->broadcastChange('WarehouseStockReset', 'created', $resetRecord->id, $resetRecord->toArray());
            $this->broadcastChange('Warehouse', 'updated', (int) $resetRecord->warehouse_id);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json(array_merge(['success' => true], $result), 201);
    }

    /**
     * Get all stock reset history checkpoints.
     */
    public function getStockResets(Request $request)
    {
        $resets = WarehouseStockReset::with(['warehouse', 'creator'])
            ->orderBy('reset_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['resets' => $resets]);
    }

    /**
     * Undo / revert a stock reset checkpoint, restoring balances and warehouse stock.
     */
    public function undoStockReset($id)
    {
        $whId = $this->withoutObserverBroadcast(['Inventory', 'WarehouseBalance', 'WarehouseBalanceOperation', 'Warehouse'], function () use ($id) {
            return DB::transaction(function () use ($id) {
                $reset = WarehouseStockReset::findOrFail($id);
                $whId = (int) $reset->warehouse_id;

                $ledger = app(StockLotLedgerService::class);
                $actor = auth()->user();

                $reversals = $ledger->reverseBySource(
                    'WarehouseStockReset',
                    (int) $reset->id,
                    "Stock reset #{$reset->id} undone",
                    $actor
                );

                // Legacy fallback if pre-ledger stock reset had no stock_lot_movements rows
                if (empty($reversals)) {
                    $ops = WarehouseBalanceOperation::where('source_type', 'WarehouseStockReset')
                        ->where('source_id', $reset->id)
                        ->get();

                    foreach ($ops as $op) {
                        $balance = $op->warehouseBalance;
                        $op->delete();
                        if ($balance) {
                            $balance->recalculateRemaining();
                        }
                    }
                }

                $reset->delete();

                $warehouse = Warehouse::find($whId);
                if ($warehouse) {
                    $warehouse->recalculateTotalWeight();
                }

                return $whId;
            });
        });

        $this->broadcastChange('WarehouseStockReset', 'deleted', (int) $id);
        $this->broadcastChange('WarehouseBalance', 'updated', 0);
        $this->broadcastChange('Warehouse', 'updated', $whId);

        return response()->json(['success' => true, 'message' => 'Stock reset successfully reversed']);
    }
}

