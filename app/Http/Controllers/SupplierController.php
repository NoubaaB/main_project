<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\InvoiceSettlementService;
use App\Services\PlafondService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    use BroadcastsModelChanges;

    private const CHAMBER_FIELDS = [
        'create_chamber',
        'chamber_name',
        'chamber_category_id',
        'chamber_has_sejour',
        'chamber_type',
        'chambers',
    ];

    /**
     * Display a listing of suppliers.
     */
    public function index()
    {
        $suppliers = Supplier::with(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->withCount(['charges', 'productions'])
            ->orderBy('name')
            ->get()
            ->map(function ($supplier) {
                $supplier->usage_count = $supplier->charges_count + $supplier->productions_count;
                return $supplier;
            });

        return response()->json(['suppliers' => $suppliers]);
    }

    /**
     * Store a newly created supplier.
     */
    public function store(Request $request)
    {
        $validated = $request->validate(array_merge([
            'name' => 'required|string|max:100|min:2|unique:suppliers,name',
            'phone' => 'nullable|string|max:20',
            'ice' => 'nullable|string|max:50',
            'bank_name' => 'nullable|string|max:120',
            'bank_agency' => 'nullable|string|max:120',
            'bank_account_holder' => 'nullable|string|max:150',
            'rib' => 'nullable|string|max:60',
            'iban' => 'nullable|string|max:60',
            'swift_code' => 'nullable|string|max:30',
            'payment_delay_days' => 'nullable|integer|min:0|max:3650',
            'email' => 'nullable|email|max:50',
            'address' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:50',
            'country' => 'nullable|string|max:200',
            'postal_code' => 'nullable|string|max:10',
            'website' => 'nullable|string|max:200',
            'description' => 'nullable|string|max:200',
            'active_status' => 'nullable|boolean',
            'enable_plafond' => 'nullable|boolean',
            'plafond_amount' => 'nullable|numeric|min:0',
            'block_on_plafond' => 'nullable|boolean',
            'plafond_mode' => 'nullable|string|in:monthly,yearly',
            'plafond_blocking_scope' => 'nullable|string|in:past_unpaid,current_month_only',
        ], Warehouse::partnerChamberValidationRules()));

        $partnerData = array_diff_key($validated, array_flip(self::CHAMBER_FIELDS));
        $chamberEvents = [];

        [$supplier, $chamberResult] = $this->withoutObserverBroadcast(['Supplier', 'Warehouse'], function () use ($partnerData, $validated, &$chamberEvents) {
            return DB::transaction(function () use ($partnerData, $validated, &$chamberEvents) {
                $supplier = Supplier::create($partnerData);
                $chamberResult = Warehouse::syncPartnerChambers(
                    $supplier,
                    'supplier',
                    $validated,
                    function (string $model, string $action, int $id, array $newData, array $oldData) use (&$chamberEvents) {
                        $chamberEvents[] = [$model, $action, $id, $newData, $oldData];
                    }
                );
                return [$supplier, $chamberResult];
            });
        });

        $supplier->load(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->loadCount(['charges', 'productions']);
        $supplier->usage_count = $supplier->charges_count + $supplier->productions_count;

        foreach ($chamberEvents as [$model, $action, $id, $newData, $oldData]) {
            $this->broadcastChange($model, $action, $id, $newData, $oldData);
        }
        $this->broadcastChange('Supplier', 'created', $supplier->id, $supplier->toArray());

        $payload = [
            'supplier' => $supplier,
            'summary_snackbar' => [
                'model' => 'Supplier',
                'action' => 'created',
                'title' => $supplier->name,
                'chambers_count' => $supplier->warehouses->count(),
                'created_chamber_name' => $chamberResult['created_warehouse']?->name,
            ],
        ];
        if ($chamberResult['created_warehouse']) {
            $payload['created_warehouse'] = $chamberResult['created_warehouse'];
        }
        if (!empty($chamberResult['synced_warehouses'])) {
            $payload['warehouses'] = $chamberResult['synced_warehouses'];
        }

        return response()->json($payload, 201);
    }

    /**
     * Display the specified supplier.
     */
    public function show(Supplier $supplier)
    {
        $supplier->load(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->loadCount(['charges', 'productions']);
        $supplier->usage_count = $supplier->charges_count + $supplier->productions_count;
        return response()->json(['supplier' => $supplier]);
    }

    /**
     * Update the specified supplier.
     */
    public function update(Request $request, Supplier $supplier)
    {
        $validated = $request->validate(array_merge([
            'name' => 'required|string|max:100|min:2|unique:suppliers,name,' . $supplier->id,
            'phone' => 'nullable|string|max:20',
            'ice' => 'nullable|string|max:50',
            'bank_name' => 'nullable|string|max:120',
            'bank_agency' => 'nullable|string|max:120',
            'bank_account_holder' => 'nullable|string|max:150',
            'rib' => 'nullable|string|max:60',
            'iban' => 'nullable|string|max:60',
            'swift_code' => 'nullable|string|max:30',
            'payment_delay_days' => 'nullable|integer|min:0|max:3650',
            'email' => 'nullable|email|max:50',
            'address' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:50',
            'country' => 'nullable|string|max:200',
            'postal_code' => 'nullable|string|max:10',
            'website' => 'nullable|string|max:200',
            'description' => 'nullable|string|max:200',
            'active_status' => 'nullable|boolean',
            'enable_plafond' => 'nullable|boolean',
            'plafond_amount' => 'nullable|numeric|min:0',
            'block_on_plafond' => 'nullable|boolean',
            'plafond_mode' => 'nullable|string|in:monthly,yearly',
            'plafond_blocking_scope' => 'nullable|string|in:past_unpaid,current_month_only',
        ], Warehouse::partnerChamberValidationRules()));

        $partnerData = array_diff_key($validated, array_flip(self::CHAMBER_FIELDS));
        $oldData = $supplier->toArray();
        $oldDelay = $supplier->payment_delay_days !== null ? (int) $supplier->payment_delay_days : null;
        $chamberEvents = [];

        $chamberResult = $this->withoutObserverBroadcast(['Supplier', 'Warehouse'], function () use ($supplier, $partnerData, $validated, &$chamberEvents) {
            return DB::transaction(function () use ($supplier, $partnerData, $validated, &$chamberEvents) {
                $supplier->update($partnerData);
                return Warehouse::syncPartnerChambers(
                    $supplier,
                    'supplier',
                    $validated,
                    function (string $model, string $action, int $id, array $newData, array $oldData) use (&$chamberEvents) {
                        $chamberEvents[] = [$model, $action, $id, $newData, $oldData];
                    }
                );
            });
        });

        $newDelay = $supplier->payment_delay_days !== null ? (int) $supplier->payment_delay_days : null;
        if (array_key_exists('payment_delay_days', $partnerData) && $oldDelay !== $newDelay) {
            app(InvoiceSettlementService::class)->syncDueDatesForPartner('supplier', $supplier);
        }

        $supplier->load(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->loadCount(['charges', 'productions']);
        $supplier->usage_count = $supplier->charges_count + $supplier->productions_count;

        foreach ($chamberEvents as [$model, $action, $id, $newData, $oldWhData]) {
            $this->broadcastChange($model, $action, $id, $newData, $oldWhData);
        }
        $this->broadcastChange('Supplier', 'updated', $supplier->id, $supplier->toArray(), $oldData);

        $payload = [
            'supplier' => $supplier,
            'summary_snackbar' => [
                'model' => 'Supplier',
                'action' => 'updated',
                'title' => $supplier->name,
                'chambers_count' => $supplier->warehouses->count(),
                'created_chamber_name' => $chamberResult['created_warehouse']?->name,
            ],
        ];
        if ($chamberResult['created_warehouse']) {
            $payload['created_warehouse'] = $chamberResult['created_warehouse'];
        }
        if (!empty($chamberResult['synced_warehouses'])) {
            $payload['warehouses'] = $chamberResult['synced_warehouses'];
        }

        return response()->json($payload);
    }

    /**
     * Remove the specified supplier.
     */
    public function destroy(Supplier $supplier)
    {
        $supplierId = $supplier->id;
        $name = $supplier->name;
        $this->withoutObserverBroadcast(['Supplier'], function () use ($supplier) {
            $supplier->delete();
        });
        $this->broadcastChange('Supplier', 'deleted', $supplierId);

        return response()->json([
            'message' => 'Supplier deleted successfully',
            'summary_snackbar' => [
                'model' => 'Supplier',
                'action' => 'deleted',
                'title' => $name,
            ],
        ]);
    }

    /**
     * Check supplier plafond status for a given date and new amount.
     */
    public function checkPlafond(Request $request, Supplier $supplier, PlafondService $service)
    {
        $date = $request->input('date');
        $amount = (float) $request->input('amount', 0);

        $result = $service->checkSupplierPlafond($supplier, $date, $amount);

        return response()->json($result);
    }
}
