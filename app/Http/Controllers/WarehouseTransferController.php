<?php

namespace App\Http\Controllers;

use App\Models\WarehouseTransfer;
use App\Models\DetailWarehouseTransfer;
use App\Models\StockLotMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Rules\WarehouseStockScopeRule;
use App\Services\Stock\StockLotLedgerService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WarehouseTransferController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * Store a new warehouse transfer with detail lines and warehouse operations.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'transfer_tracking_number' => 'nullable|array',
            'description' => 'nullable|string|max:1000',
            'truck_ids' => 'nullable|array',
            'truck_ids.*' => 'exists:trucks,id',
            'details' => 'required|array|min:1',
            'details.*.warehouse_transfer_category_id' => 'nullable|exists:warehouse_transfer_categories,id',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.source_warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.source_tracking_number' => 'nullable|string',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
            'details.*.destination_warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
        ]);

        $transfer = $this->withoutObserverBroadcast(['WarehouseTransfer', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data) {
            return DB::transaction(function () use ($data) {
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;

                $transfer = WarehouseTransfer::create([
                    'date' => $data['date'],
                    'total_weight' => $totalWeight,
                    'transfer_tracking_number' => $data['transfer_tracking_number'] ?? null,
                    'description' => $data['description'] ?? null,
                ]);

                // Attach trucks
                if (!empty($data['truck_ids'])) {
                    $transfer->trucks()->sync($data['truck_ids']);
                }

                // Create detail lines + warehouse operations
                foreach ($data['details'] as $detail) {
                    if (empty($detail['selected_balance_id']) && !empty($detail['balance_id'])) {
                        $detail['selected_balance_id'] = $detail['balance_id'];
                    }
                    $dwt = $transfer->detailWarehouseTransfers()->create($detail);
                    $this->processWarehouseTransfer($dwt, $transfer);
                }

                return $transfer;
            });
        });

        $transfer->load([
            'trucks',
            'detailWarehouseTransfers.warehouseTransferCategory',
            'detailWarehouseTransfers.sourceWarehouse',
            'detailWarehouseTransfers.destinationWarehouse',
            'detailWarehouseTransfers.stockable',
            'detailWarehouseTransfers.packageType',
            'detailWarehouseTransfers.truck',
        ]);
        $this->broadcastChange('WarehouseTransfer', 'created', $transfer->id, $transfer->toArray());
        $this->broadcastChange('WarehouseBalance', 'updated', $transfer->id);

        return response()->json(['warehouse_transfer' => $transfer], 201);
    }

    /**
     * Update an existing warehouse transfer.
     * Reverses old warehouse operations, deletes old detail lines,
     * then recreates everything from the new payload.
     */
    public function update(Request $request, WarehouseTransfer $warehouseTransfer)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'transfer_tracking_number' => 'nullable|array',
            'description' => 'nullable|string|max:1000',
            'truck_ids' => 'nullable|array',
            'truck_ids.*' => 'exists:trucks,id',
            'details' => 'required|array|min:1',
            'details.*.warehouse_transfer_category_id' => 'nullable|exists:warehouse_transfer_categories,id',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.source_warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.source_tracking_number' => 'nullable|string',
            'details.*.selected_balance_id' => 'nullable|integer',
            'details.*.balance_id' => 'nullable|integer',
            'details.*.entry_bon' => 'nullable|string|max:120',
            'details.*.destination_warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
        ]);

        $oldData = $warehouseTransfer->toArray();

        $warehouseTransfer = $this->withoutObserverBroadcast(['WarehouseTransfer', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $warehouseTransfer) {
            return DB::transaction(function () use ($data, $warehouseTransfer) {
                // 1. Reverse old warehouse operations
                $this->reverseWarehouseOperations($warehouseTransfer);

                // 2. Delete old detail lines
                $warehouseTransfer->detailWarehouseTransfers()->delete();

                // 3. Update transfer header
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;
                $warehouseTransfer->update([
                    'date' => $data['date'],
                    'total_weight' => $totalWeight,
                    'transfer_tracking_number' => $data['transfer_tracking_number'] ?? null,
                    'description' => $data['description'] ?? null,
                ]);

                // 4. Sync trucks
                $warehouseTransfer->trucks()->sync($data['truck_ids'] ?? []);

                // 5. Recreate detail lines + warehouse operations
                foreach ($data['details'] as $detail) {
                    if (empty($detail['selected_balance_id']) && !empty($detail['balance_id'])) {
                        $detail['selected_balance_id'] = $detail['balance_id'];
                    }
                    $dwt = $warehouseTransfer->detailWarehouseTransfers()->create($detail);
                    $this->processWarehouseTransfer($dwt, $warehouseTransfer);
                }

                return $warehouseTransfer;
            });
        });

        $warehouseTransfer->load([
            'trucks',
            'detailWarehouseTransfers.warehouseTransferCategory',
            'detailWarehouseTransfers.sourceWarehouse',
            'detailWarehouseTransfers.destinationWarehouse',
            'detailWarehouseTransfers.stockable',
            'detailWarehouseTransfers.packageType',
            'detailWarehouseTransfers.truck',
        ]);
        $this->broadcastChange('WarehouseTransfer', 'updated', $warehouseTransfer->id, $warehouseTransfer->toArray(), $oldData);
        $this->broadcastChange('WarehouseBalance', 'updated', $warehouseTransfer->id);

        return response()->json(['warehouse_transfer' => $warehouseTransfer]);
    }

    public function show(WarehouseTransfer $warehouseTransfer)
    {
        $warehouseTransfer->load(
            'detailWarehouseTransfers.warehouseTransferCategory',
            'detailWarehouseTransfers.sourceWarehouse',
            'detailWarehouseTransfers.destinationWarehouse',
            'detailWarehouseTransfers.selectedBalance',
            'detailWarehouseTransfers.stockable',
            'detailWarehouseTransfers.packageType',
            'detailWarehouseTransfers.truck',
            'trucks'
        );
        return response()->json(['warehouse_transfer' => $warehouseTransfer]);
    }

    public function destroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids)) return response()->json(['message' => 'No IDs provided'], 400);

        $this->withoutObserverBroadcast(['WarehouseTransfer', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($ids) {
            DB::transaction(function () use ($ids) {
                $transfers = WarehouseTransfer::whereIn('id', $ids)->get();
                foreach ($transfers as $transfer) {
                    $this->reverseWarehouseOperations($transfer);
                    $transfer->delete();
                }
            });
        });

        foreach ($ids as $id) {
            $this->broadcastChange('WarehouseTransfer', 'deleted', (int) $id);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json(['message' => 'Deleted', 'count' => count($ids)]);
    }

    public function get_transfers(Request $request)
    {
        $query = WarehouseTransfer::with([
            'trucks',
            'detailWarehouseTransfers.warehouseTransferCategory',
            'detailWarehouseTransfers.sourceWarehouse',
            'detailWarehouseTransfers.destinationWarehouse',
            'detailWarehouseTransfers.stockable',
            'detailWarehouseTransfers.packageType',
            'detailWarehouseTransfers.truck',
        ]);

        if ($request->has('date_start') && $request->has('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        }

        $transfers = $query->orderBy('date', 'desc')->get();
        return response()->json(['transfers' => $transfers]);
    }

    public function checkTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
        ]);

        $exists = WarehouseTransfer::whereJsonContains('transfer_tracking_number', $data['tracking_number'])
            ->first();

        if ($exists) {
            return response()->json([
                'exists' => true,
                'transfer' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'weight' => $exists->total_weight,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    /**
     * Process warehouse balance for a detail warehouse transfer via StockLotLedgerService.
     *
     * 1. Stock OUT (transfer_out) from source warehouse lot(s)
     * 2. Stock IN (transfer_in) to destination warehouse preserving entry_bon
     */
    private function processWarehouseTransfer(DetailWarehouseTransfer $dwt, WarehouseTransfer $transfer): void
    {
        if (!$dwt->stockable_type || !$dwt->stockable_id || !$dwt->source_warehouse_id || !$dwt->destination_warehouse_id) {
            return;
        }

        $weight = round((float) ($dwt->weight ?? 0), 2);
        $packages = round((float) ($dwt->nbr_box ?? 0), 2);
        if ($weight <= 0 && $packages <= 0) {
            return;
        }

        $sourceWh = Warehouse::with('client:id,name')->find($dwt->source_warehouse_id);
        $destWh = Warehouse::with('client:id,name')->find($dwt->destination_warehouse_id);
        if (!$sourceWh || !$destWh || $sourceWh->isSparePartsStock() || $destWh->isSparePartsStock()) {
            return;
        }

        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();
        $transferRef = $transfer->transfer_tracking_number[0] ?? "TRF-{$transfer->id}";
        $isPackageOnly = ($weight <= 0 && $packages > 0);
        $explicitBalId = $dwt->selected_balance_id ? (int) $dwt->selected_balance_id : null;
        $rawBon = $dwt->entry_bon ?: $dwt->source_tracking_number;
        $explicitBon = WarehouseBalance::normalizeBon($rawBon !== null ? (string) $rawBon : null);

        // Path A: Explicit lot or explicit bon selected
        if ($explicitBalId !== null || $explicitBon !== null) {
            $fallbackClientName = $destWh->client?->name ?? $sourceWh->client?->name ?? null;

            $exitRes = $ledger->recordExit([
                'selected_balance_id' => $explicitBalId,
                'entry_bon' => $explicitBon,
                'warehouse_id' => $dwt->source_warehouse_id,
                'stockable_type' => $dwt->stockable_type,
                'stockable_id' => $dwt->stockable_id,
                'weight' => $weight,
                'package_count' => $packages,
                'movement_type' => StockLotMovement::TYPE_TRANSFER_OUT,
                'movement_date' => $transfer->date,
                'reference_code' => $transferRef,
                'source_type' => 'WarehouseTransfer',
                'source_id' => $transfer->id,
                'client_name' => $fallbackClientName,
            ], $actor);

            $srcLot = $exitRes['lot'];
            $resolvedClientName = $srcLot->client_name ?: $fallbackClientName;
            if ($resolvedClientName !== null && $exitRes['operation']->client_name !== $resolvedClientName) {
                $exitRes['operation']->forceFill(['client_name' => $resolvedClientName])->saveQuietly();
            }

            $destBon = $srcLot->entry_bon ?: WarehouseBalance::normalizeBon($srcLot->reception_tracking_number ?: $explicitBon);
            $dwt->forceFill([
                'selected_balance_id' => $srcLot->id,
                'entry_bon' => $destBon,
                'source_tracking_number' => $dwt->source_tracking_number ?: $destBon,
            ])->saveQuietly();

            $unitPrice = (float) ($srcLot->unit_price ?? 0);
            $splitPrice = round($unitPrice * ($isPackageOnly ? $packages : $weight), 2);

            $ledger->recordEntry([
                'warehouse_id' => $dwt->destination_warehouse_id,
                'stockable_type' => $dwt->stockable_type,
                'stockable_id' => $dwt->stockable_id,
                'entry_bon' => $destBon,
                'movement_type' => StockLotMovement::TYPE_TRANSFER_IN,
                'movement_date' => $transfer->date,
                'weight' => $weight,
                'package_count' => $packages,
                'unit_price' => $unitPrice,
                'total_price' => $splitPrice,
                'package_type_id' => $dwt->package_type_id ?? $srcLot->package_type_id,
                'supplier_name' => $srcLot->supplier_name,
                'origin_name' => $srcLot->origin_name,
                'fishery_name' => $srcLot->fishery_name,
                'client_name' => $resolvedClientName,
                'reference_code' => $transferRef,
                'source_type' => 'WarehouseTransfer',
                'source_id' => $transfer->id,
            ], $actor, [
                'allow_legacy_blank_bon' => $destBon === null,
                'skip_wap_override' => true,
            ]);

            return;
        }

        // Path B: Multi-lot transfer without explicit bon/balance (each split routed through ledger, rejecting over-exit)
        $shortType = ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', (string) $dwt->stockable_type), '\\/');
        $typeVariants = array_values(array_unique([$dwt->stockable_type, $shortType, 'App\\Models\\' . $shortType]));

        $balances = WarehouseBalance::with('operations')
            ->where('warehouse_id', $dwt->source_warehouse_id)
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $dwt->stockable_id)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->when($isPackageOnly, fn ($q) => $q->where('package_count', '>', 0))
            ->when(!$isPackageOnly, fn ($q) => $q->where('remaining_weight', '>', 0))
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $remainingWeightToMove = $weight;
        $remainingPackagesToMove = $packages;
        $firstLotId = null;
        $firstLotBon = null;

        foreach ($balances as $balance) {
            if ($isPackageOnly) {
                if ($remainingPackagesToMove <= 0.001) {
                    break;
                }
                $alreadyOutPkgs = (float) $balance->operations->sum('package_count');
                $availPkgs = max(0.0, round((float) ($balance->package_count ?? 0) - $alreadyOutPkgs, 2));
                if ($availPkgs <= 0.001) {
                    continue;
                }
                $takePkgs = min($remainingPackagesToMove, $availPkgs);
                $takeWeight = 0.0;
            } else {
                if ($remainingWeightToMove <= 0.001) {
                    break;
                }
                $availWeight = max(0.0, round((float) $balance->remaining_weight, 2));
                if ($availWeight <= 0.001) {
                    continue;
                }
                $takeWeight = min($remainingWeightToMove, $availWeight);
                $takePkgs = 0.0;
                if ($remainingPackagesToMove > 0) {
                    if ($takeWeight >= $remainingWeightToMove) {
                        $takePkgs = $remainingPackagesToMove;
                    } else {
                        $alreadyOutPkgs = (float) $balance->operations->sum('package_count');
                        $availPkgs = max(0.0, round((float) ($balance->package_count ?? 0) - $alreadyOutPkgs, 2));
                        $proportional = round($remainingPackagesToMove * ($takeWeight / $remainingWeightToMove), 2);
                        $takePkgs = $availPkgs > 0 ? min($proportional, $availPkgs) : $proportional;
                    }
                }
            }

            $unitPrice = (float) ($balance->unit_price ?? 0);
            $splitPrice = round($unitPrice * ($isPackageOnly ? $takePkgs : $takeWeight), 2);
            $resolvedClientName = $balance->client_name
                ?: ($destWh->client?->name ?? $sourceWh->client?->name ?? null);

            $exitRes = $ledger->recordExit([
                'warehouse_balance_id' => $balance->id,
                'warehouse_id' => $dwt->source_warehouse_id,
                'stockable_type' => $dwt->stockable_type,
                'stockable_id' => $dwt->stockable_id,
                'weight' => $takeWeight,
                'package_count' => $takePkgs,
                'unit_price' => $unitPrice,
                'total_price' => $splitPrice,
                'movement_type' => StockLotMovement::TYPE_TRANSFER_OUT,
                'movement_date' => $transfer->date,
                'reference_code' => $transferRef,
                'source_type' => 'WarehouseTransfer',
                'source_id' => $transfer->id,
                'client_name' => $resolvedClientName,
            ], $actor);

            $srcLot = $exitRes['lot'];
            $destBon = $srcLot->entry_bon ?: WarehouseBalance::normalizeBon($srcLot->reception_tracking_number);

            if ($firstLotId === null) {
                $firstLotId = $srcLot->id;
                $firstLotBon = $destBon;
            }

            $ledger->recordEntry([
                'warehouse_id' => $dwt->destination_warehouse_id,
                'stockable_type' => $dwt->stockable_type,
                'stockable_id' => $dwt->stockable_id,
                'entry_bon' => $destBon,
                'movement_type' => StockLotMovement::TYPE_TRANSFER_IN,
                'movement_date' => $transfer->date,
                'weight' => $takeWeight,
                'package_count' => $takePkgs,
                'unit_price' => $unitPrice,
                'total_price' => $splitPrice,
                'package_type_id' => $dwt->package_type_id ?? $srcLot->package_type_id,
                'supplier_name' => $srcLot->supplier_name,
                'origin_name' => $srcLot->origin_name,
                'fishery_name' => $srcLot->fishery_name,
                'client_name' => $resolvedClientName,
                'reference_code' => $transferRef,
                'source_type' => 'WarehouseTransfer',
                'source_id' => $transfer->id,
            ], $actor, [
                'allow_legacy_blank_bon' => $destBon === null,
                'skip_wap_override' => true,
            ]);

            $remainingWeightToMove = round($remainingWeightToMove - $takeWeight, 2);
            $remainingPackagesToMove = round($remainingPackagesToMove - $takePkgs, 2);
        }

        if (($isPackageOnly && $remainingPackagesToMove > 0.001) || (!$isPackageOnly && $remainingWeightToMove > 0.001)) {
            $unitLabel = $isPackageOnly ? 'units' : 'kg';
            $requested = $isPackageOnly ? $packages : $weight;
            $available = round($requested - ($isPackageOnly ? $remainingPackagesToMove : $remainingWeightToMove), 2);
            throw ValidationException::withMessages([
                'weight' => [
                    sprintf(
                        'Insufficient stock in source warehouse "%s": requested %.2f %s, remaining %.2f %s.',
                        $sourceWh->name,
                        $requested,
                        $unitLabel,
                        max(0.0, $available),
                        $unitLabel
                    ),
                ],
            ]);
        }

        if ($firstLotId !== null) {
            $dwt->forceFill([
                'selected_balance_id' => $firstLotId,
                'entry_bon' => $firstLotBon,
            ])->saveQuietly();
        }
    }

    /**
     * Reverse all warehouse operations for a transfer via StockLotLedgerService.
     */
    private function reverseWarehouseOperations(WarehouseTransfer $transfer): void
    {
        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        $reversals = $ledger->reverseBySource(
            'WarehouseTransfer',
            (int) $transfer->id,
            "WarehouseTransfer #{$transfer->id} reversed",
            $actor
        );

        // Legacy fallback if pre-ledger transfer had no stock_lot_movements rows
        if (empty($reversals)) {
            WarehouseBalance::where('source_type', 'WarehouseTransfer')
                ->where('source_id', $transfer->id)
                ->delete();

            $ops = WarehouseBalanceOperation::where('source_type', 'WarehouseTransfer')
                ->where('source_id', $transfer->id)
                ->get();

            foreach ($ops as $op) {
                $parentBalance = $op->warehouseBalance;
                $op->delete();
                if ($parentBalance) {
                    $parentBalance->recalculateRemaining();
                }
            }
        }
    }
}
