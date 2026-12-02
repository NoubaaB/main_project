<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Warehouse;
use App\Services\InvoiceSettlementService;
use App\Services\PlafondService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClientController extends Controller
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
     * Display a listing of clients.
     */
    public function index()
    {
        $clients = Client::with(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->withCount(['shippings', 'productions'])
            ->orderBy('name')
            ->get()
            ->map(function ($client) {
                $client->usage_count = $client->shippings_count + $client->productions_count;
                return $client;
            });

        return response()->json(['clients' => $clients]);
    }

    /**
     * Store a newly created client.
     */
    public function store(Request $request)
    {
        $validated = $request->validate(array_merge([
            'name' => 'required|string|max:100|min:2|unique:clients,name',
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

        [$client, $chamberResult] = $this->withoutObserverBroadcast(['Client', 'Warehouse'], function () use ($partnerData, $validated, &$chamberEvents) {
            return DB::transaction(function () use ($partnerData, $validated, &$chamberEvents) {
                $client = Client::create($partnerData);
                $chamberResult = Warehouse::syncPartnerChambers(
                    $client,
                    'client',
                    $validated,
                    function (string $model, string $action, int $id, array $newData, array $oldData) use (&$chamberEvents) {
                        $chamberEvents[] = [$model, $action, $id, $newData, $oldData];
                    }
                );
                return [$client, $chamberResult];
            });
        });

        $client->load(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->loadCount(['shippings', 'productions']);
        $client->usage_count = $client->shippings_count + $client->productions_count;

        foreach ($chamberEvents as [$model, $action, $id, $newData, $oldData]) {
            $this->broadcastChange($model, $action, $id, $newData, $oldData);
        }
        $this->broadcastChange('Client', 'created', $client->id, $client->toArray());

        $payload = [
            'client' => $client,
            'summary_snackbar' => [
                'model' => 'Client',
                'action' => 'created',
                'title' => $client->name,
                'chambers_count' => $client->warehouses->count(),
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
     * Display the specified client.
     */
    public function show(Client $client)
    {
        $client->load(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->loadCount(['shippings', 'productions']);
        $client->usage_count = $client->shippings_count + $client->productions_count;
        return response()->json(['client' => $client]);
    }

    /**
     * Update the specified client.
     */
    public function update(Request $request, Client $client)
    {
        $validated = $request->validate(array_merge([
            'name' => 'required|string|max:100|min:2|unique:clients,name,' . $client->id,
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
        $oldData = $client->toArray();
        $oldDelay = $client->payment_delay_days !== null ? (int) $client->payment_delay_days : null;
        $chamberEvents = [];

        $chamberResult = $this->withoutObserverBroadcast(['Client', 'Warehouse'], function () use ($client, $partnerData, $validated, &$chamberEvents) {
            return DB::transaction(function () use ($client, $partnerData, $validated, &$chamberEvents) {
                $client->update($partnerData);
                return Warehouse::syncPartnerChambers(
                    $client,
                    'client',
                    $validated,
                    function (string $model, string $action, int $id, array $newData, array $oldData) use (&$chamberEvents) {
                        $chamberEvents[] = [$model, $action, $id, $newData, $oldData];
                    }
                );
            });
        });

        $newDelay = $client->payment_delay_days !== null ? (int) $client->payment_delay_days : null;
        if (array_key_exists('payment_delay_days', $partnerData) && $oldDelay !== $newDelay) {
            app(InvoiceSettlementService::class)->syncDueDatesForPartner('client', $client);
        }

        $client->load(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])
            ->loadCount(['shippings', 'productions']);
        $client->usage_count = $client->shippings_count + $client->productions_count;

        foreach ($chamberEvents as [$model, $action, $id, $newData, $oldWhData]) {
            $this->broadcastChange($model, $action, $id, $newData, $oldWhData);
        }
        $this->broadcastChange('Client', 'updated', $client->id, $client->toArray(), $oldData);

        $payload = [
            'client' => $client,
            'summary_snackbar' => [
                'model' => 'Client',
                'action' => 'updated',
                'title' => $client->name,
                'chambers_count' => $client->warehouses->count(),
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
     * Remove the specified client.
     */
    public function destroy(Client $client)
    {
        $clientId = $client->id;
        $name = $client->name;
        $this->withoutObserverBroadcast(['Client'], function () use ($client) {
            $client->delete();
        });
        $this->broadcastChange('Client', 'deleted', $clientId);

        return response()->json([
            'message' => 'Client deleted successfully',
            'summary_snackbar' => [
                'model' => 'Client',
                'action' => 'deleted',
                'title' => $name,
            ],
        ]);
    }

    /**
     * Check client plafond status for a given date and new amount.
     */
    public function checkPlafond(Request $request, Client $client, PlafondService $service)
    {
        $date = $request->input('date');
        $amount = (float) $request->input('amount', 0);

        $result = $service->checkClientPlafond($client, $date, $amount);

        return response()->json($result);
    }
}
