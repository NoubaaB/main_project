<?php

namespace App\Http\Controllers;

use App\Models\StockLotMovement;
use App\Models\WarehouseBalance;
use App\Services\Stock\StockLotLedgerService;
use App\Services\Stock\StockLotPermissionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockLotController extends Controller
{
    public function __construct(
        protected StockLotLedgerService $ledger,
        protected StockLotPermissionGuard $permissionGuard
    ) {}

    /**
     * GET /api/stock-lots
     * Current stock or historical "stock on any day" lot ledger view.
     */
    public function index(Request $request): JsonResponse
    {
        $this->permissionGuard->assertPermission($request->user(), 'warehouses.view');

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
            'scope' => ['nullable', 'string', 'in:company,client,packaging,all'],
            'warehouse_id' => ['nullable', 'integer'],
            'warehouse_ids' => ['nullable'],
            'stockable_type' => ['nullable', 'string'],
            'stockable_id' => ['nullable', 'integer'],
            'fish_type_id' => ['nullable', 'integer'],
            'bon' => ['nullable', 'string', 'max:120'],
            'entry_bon' => ['nullable', 'string', 'max:120'],
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:all,in_stock,partially_out,depleted'],
            'bon_resolution_status' => ['nullable', 'string', 'in:resolved,legacy_duplicate,unresolved_missing'],
            'include_zero' => ['nullable'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->ledger->getLotsAsOf($validated));
    }

    /**
     * GET /api/stock-lots/selectable
     * Open lots with positive remaining quantity for Fish-Type-first -> Entry Bon selection.
     */
    public function selectable(Request $request): JsonResponse
    {
        $this->permissionGuard->assertPermission($request->user(), [
            'warehouses.view',
            'shippings.create',
            'shippings.edit',
            'production.create',
            'production.edit',
            'warehouse_transfers.create',
            'warehouse_transfers.edit',
        ]);

        $validated = $request->validate([
            'stockable_type' => ['nullable', 'string'],
            'stockable_id' => ['nullable', 'integer', 'required_without:fish_type_id'],
            'fish_type_id' => ['nullable', 'integer', 'required_without:stockable_id'],
            'warehouse_id' => ['nullable', 'integer'],
            'warehouse_ids' => ['nullable'],
            'stock_regimes' => ['nullable'],
            'as_of_date' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json($this->ledger->getSelectableLots($validated));
    }

    /**
     * GET /api/stock-lots/daily-report
     * Reconciled daily stock report: opening + entries - exits + adjustments + reversals = closing.
     */
    public function dailyReport(Request $request): JsonResponse
    {
        $this->permissionGuard->assertPermission($request->user(), 'warehouses.view');

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'as_of_date' => ['nullable', 'date'],
            'scope' => ['nullable', 'string', 'in:company,client,packaging,all'],
            'warehouse_id' => ['nullable', 'integer'],
            'warehouse_ids' => ['nullable'],
            'stockable_type' => ['nullable', 'string'],
            'stockable_id' => ['nullable', 'integer'],
            'fish_type_id' => ['nullable', 'integer'],
        ]);

        $date = (string) ($validated['date'] ?? $validated['as_of_date'] ?? date('Y-m-d'));

        return response()->json($this->ledger->getDailyReport($date, $validated));
    }

    /**
     * GET /api/stock-lots/reconciliation
     * Legacy vs append-only ledger reconciliation and bon resolution diagnostics.
     */
    public function reconciliation(Request $request): JsonResponse
    {
        $this->permissionGuard->assertPermission($request->user(), 'warehouses.view');

        return response()->json($this->ledger->getReconciliationSummary());
    }

    /**
     * GET /api/stock-lots/{balance}/movements
     * Chronological append-only movement ledger for one lot.
     */
    public function movements(Request $request, int $balance): JsonResponse
    {
        $this->permissionGuard->assertPermission($request->user(), 'warehouses.view');

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date'],
        ]);

        $exists = WarehouseBalance::withTrashed()->whereKey($balance)->exists();
        if (!$exists) {
            return response()->json([
                'message' => "Stock lot #{$balance} not found.",
            ], 404);
        }

        return response()->json(
            $this->ledger->getLotMovements($balance, $validated['as_of_date'] ?? null)
        );
    }

    /**
     * POST /api/stock-lots/entry
     * Record a direct stock entry lot + opening ledger movement.
     */
    public function storeEntry(Request $request): JsonResponse
    {
        $actor = $this->permissionGuard->assertPermission($request->user(), [
            'warehouses.create',
            'warehouses.edit',
        ]);

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'stockable_type' => ['nullable', 'string'],
            'stockable_id' => ['nullable', 'integer', 'required_without:fish_type_id'],
            'fish_type_id' => ['nullable', 'integer', 'required_without:stockable_id'],
            'entry_bon' => ['required', 'string', 'max:120'],
            'movement_date' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'package_count' => ['nullable', 'numeric', 'min:0'],
            'quantity' => ['nullable', 'numeric', 'min:0'],
            'package_type_id' => ['nullable', 'integer'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'total_price' => ['nullable', 'numeric', 'min:0'],
            'reference_code' => ['nullable', 'string', 'max:150'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'client_name' => ['nullable', 'string', 'max:255'],
            'origin_name' => ['nullable', 'string', 'max:255'],
            'fishery_name' => ['nullable', 'string', 'max:255'],
            'input_lot_links' => ['nullable', 'array'],
        ]);

        if (empty($validated['stockable_type'])) {
            $validated['stockable_type'] = 'FishType';
        }

        $result = $this->ledger->recordEntry($validated, $actor);

        return response()->json([
            'message' => 'Stock lot entry recorded successfully.',
            'lot' => $result['lot'],
            'movement' => $result['movement'],
        ], 201);
    }

    /**
     * POST /api/stock-lots/exit
     * Record an explicit-bon stock exit (never auto-FIFO; rejects over-exit with 422).
     */
    public function storeExit(Request $request): JsonResponse
    {
        $actor = $this->permissionGuard->assertPermission($request->user(), [
            'warehouses.edit',
            'shippings.create',
            'production.create',
        ]);

        $validated = $request->validate([
            'warehouse_balance_id' => ['nullable', 'integer'],
            'lot_id' => ['nullable', 'integer'],
            'selected_balance_id' => ['nullable', 'integer'],
            'entry_bon' => ['nullable', 'string', 'max:120'],
            'warehouse_id' => ['nullable', 'integer'],
            'stockable_type' => ['nullable', 'string'],
            'stockable_id' => ['nullable', 'integer'],
            'fish_type_id' => ['nullable', 'integer'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'package_count' => ['nullable', 'numeric', 'min:0'],
            'quantity' => ['nullable', 'numeric', 'min:0'],
            'movement_type' => ['nullable', 'string', 'in:sale_exit,production_consumption,transfer_out,adjustment'],
            'movement_date' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
            'reference_code' => ['nullable', 'string', 'max:150'],
            'client_name' => ['nullable', 'string', 'max:255'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'total_price' => ['nullable', 'numeric', 'min:0'],
            'expected_lock_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->ledger->recordExit($validated, $actor);

        return response()->json([
            'message' => 'Stock lot exit recorded successfully.',
            'lot' => $result['lot'],
            'movement' => $result['movement'],
        ], 201);
    }

    /**
     * POST /api/stock-lots/adjustment
     * Record a signed positive or negative adjustment on a lot.
     */
    public function storeAdjustment(Request $request): JsonResponse
    {
        $actor = $this->permissionGuard->assertPermission($request->user(), [
            'warehouses.edit',
            'inventory.create',
            'inventory.edit',
        ]);

        $validated = $request->validate([
            'warehouse_balance_id' => ['nullable', 'integer', 'required_without:lot_id'],
            'lot_id' => ['nullable', 'integer', 'required_without:warehouse_balance_id'],
            'signed_weight' => ['nullable', 'numeric'],
            'signed_packages' => ['nullable', 'numeric'],
            'weight_delta' => ['nullable', 'numeric'],
            'package_delta' => ['nullable', 'numeric'],
            'quantity_delta' => ['nullable', 'numeric'],
            'movement_date' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'max:500'],
            'reference_code' => ['nullable', 'string', 'max:150'],
            'expected_lock_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->ledger->recordAdjustment($validated, $actor);

        return response()->json([
            'message' => 'Stock lot adjustment recorded successfully.',
            'lot' => $result['lot'],
            'movement' => $result['movement'],
        ], 201);
    }

    /**
     * POST /api/stock-lots/movements/{movement}/reverse
     * Append-only reversal of a previously recorded stock lot movement.
     */
    public function reverseMovement(Request $request, int $movement): JsonResponse
    {
        $actor = $this->permissionGuard->assertPermission($request->user(), [
            'warehouses.edit',
            'warehouses.delete',
        ]);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'movement_date' => ['nullable', 'date'],
        ]);

        $exists = StockLotMovement::query()->whereKey($movement)->exists();
        if (!$exists) {
            return response()->json([
                'message' => "Stock movement #{$movement} not found.",
            ], 404);
        }

        $result = $this->ledger->reverseMovement(
            $movement,
            $validated['reason'],
            $actor,
            $validated['movement_date'] ?? null
        );

        return response()->json([
            'message' => 'Stock movement reversed successfully.',
            'lot' => $result['lot'],
            'reversal_movement' => $result['movement'],
            'reversed_movement' => $result['reversed_movement'],
        ], 201);
    }
}
