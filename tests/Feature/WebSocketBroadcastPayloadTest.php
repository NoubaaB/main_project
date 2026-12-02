<?php

use App\Events\ModelChanged;
use App\Http\Controllers\ChargeController;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\DetailChargeCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailShippingCategory;
use App\Models\FiscalYearClosing;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPaymentOrder;
use App\Models\Truck;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Observers\ModelChangeObserver;
use App\Services\WarehouseCacheService;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    ModelChangeObserver::resetMutes();
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);

    $this->supplier = Supplier::create(['name' => 'Test Supplier WS', 'payment_delay_days' => 15]);
    $this->client = Client::create(['name' => 'Test Client WS', 'payment_delay_days' => 30]);
    $this->warehouse = Warehouse::create(['name' => 'Chambre WS', 'stock_type' => 'company']);
    $this->truck = Truck::create(['registration_plate' => 'AA-123-WS']);

    $this->chargeCategory = ChargeCategory::create(['name' => 'Cat Charge WS', 'is_production' => true]);
    $this->detailChargeCategory = DetailChargeCategory::create(['name' => 'Detail Charge WS', 'charge_category_id' => $this->chargeCategory->id]);

    $this->prodCategory = ProductionCategory::create(['name' => 'Cat Prod WS']);
    $this->detailProdCategory = DetailProductionCategory::create(['name' => 'Detail Prod WS', 'production_category_id' => $this->prodCategory->id]);

    $this->shipCategory = ShippingCategory::create(['name' => 'Cat Ship WS']);
    $this->detailShipCategory = DetailShippingCategory::create(['name' => 'Detail Ship WS', 'shipping_category_id' => $this->shipCategory->id]);

    $this->family = FishFamily::create(['name_fr' => 'Pelagique', 'name_en' => 'Pelagic', 'name_es' => 'Pelagico']);
    $this->fish = FishType::create([
        'name_fr' => 'Sardine',
        'name_en' => 'Sardine',
        'name_es' => 'Sardina',
        'name_in_invoice' => 'SARDINE',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
    ]);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

test('compactBroadcastPayload keeps normal records full, normalizes ISO dates, and trims 60-detail Charge under 8500 bytes', function () {
    $smallCharge = [
        'id' => 10,
        'date' => '2026-12-02T00:00:00.000000Z',
        'due_date' => '2026-12-17T00:00:00.000000Z',
        'total_weight' => 500,
        'total_price' => 5000,
        'supplier' => ['id' => 1, 'name' => 'Supplier A'],
        'detail_charges' => [
            ['id' => 1, 'weight' => 250, 'unit_price' => 10, 'total_price' => 2500],
            ['id' => 2, 'weight' => 250, 'unit_price' => 10, 'total_price' => 2500],
        ],
    ];

    $compactedSmall = ChargeController::compactBroadcastPayload('Charge', $smallCharge);
    expect($compactedSmall['date'])->toBe('2026-12-02');
    expect($compactedSmall['due_date'])->toBe('2026-12-17');
    expect($compactedSmall['detail_charges'])->toHaveCount(2);
    expect($compactedSmall)->not->toHaveKey('_ws_details_omitted');

    // Build a huge 60-detail Charge payload (> 20KB)
    $details = [];
    for ($i = 1; $i <= 60; $i++) {
        $details[] = [
            'id' => $i,
            'charge_id' => 99,
            'detail_charge_category_id' => 1,
            'article_description' => str_repeat("Article Line {$i} Description ", 3),
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fish->id,
            'weight' => 100.5,
            'weight_invoice' => 100.5,
            'unit_price' => 12.25,
            'total_price' => 1231.13,
            'created_at' => '2026-12-02T10:00:00.000000Z',
            'updated_at' => '2026-12-02T10:00:00.000000Z',
            'stockable' => ['id' => 1, 'name_fr' => 'Sardine', 'name_en' => 'Sardine', 'name_es' => 'Sardina'],
            'warehouse' => ['id' => 1, 'name' => 'Chambre WS'],
        ];
    }

    $hugeCharge = [
        'id' => 99,
        'date' => '2026-12-02T00:00:00.000000Z',
        'total_weight' => 6030,
        'total_price' => 73867.8,
        'charge_category_id' => 1,
        'charge_category' => ['id' => 1, 'name' => 'Reception', 'name_fr' => 'Reception'],
        'supplier_id' => 1,
        'supplier' => ['id' => 1, 'name' => 'Supplier A'],
        'detail_charges' => $details,
    ];

    $compactedHuge = ChargeController::compactBroadcastPayload('Charge', $hugeCharge);
    $event = new ModelChanged('Charge', 'created', 99, 'Admin', $compactedHuge, 1, 'charges.view');

    expect($compactedHuge['_ws_details_omitted'] ?? false)->toBeTrue();
    expect($compactedHuge)->not->toHaveKey('detail_charges');
    expect($compactedHuge['date'])->toBe('2026-12-02');
    expect((float) $compactedHuge['total_price'])->toBe(73867.8);
    expect(strlen(json_encode($compactedHuge)))->toBeLessThan(8500);
    expect(strlen(json_encode($event->broadcastWith())))->toBeLessThan(8500);
});

test('compactBroadcastPayload slims SupplierInvoice nested detail_charges while preserving header and settlement fields', function () {
    $nestedCharges = [];
    for ($c = 1; $c <= 5; $c++) {
        $nestedDetails = [];
        for ($d = 1; $d <= 15; $d++) {
            $nestedDetails[] = ['id' => $d, 'article_description' => str_repeat('Heavy detail ', 8), 'weight' => 100];
        }
        $nestedCharges[] = [
            'id' => 100 + $c,
            'date' => '2026-12-01T00:00:00.000000Z',
            'charge_category_id' => 1,
            'total_weight' => 1500,
            'total_price' => 15000,
            'reception_tracking_number' => ["REC-{$c}"],
            'detail_charges' => $nestedDetails,
        ];
    }

    $invoicePayload = [
        'id' => 50,
        'date' => '2026-12-02T00:00:00.000000Z',
        'due_date' => '2026-12-17T00:00:00.000000Z',
        'effective_due_date' => '2026-12-17',
        'tracking_numbers' => ['26-0001'],
        'type_invoice' => 'local',
        'tax_percentage' => 20,
        'tva_amount' => 15000,
        'total_ttc' => 90000,
        'total_price' => 75000,
        'total_weight' => 7500,
        'paid_amount' => 10000,
        'remaining_amount' => 80000,
        'settlement_status' => 'partial',
        'supplier_id' => 1,
        'supplier' => ['id' => 1, 'name' => 'Maroc Sea', 'rib' => '123456', 'description' => 'Extra noise'],
        'charges' => $nestedCharges,
    ];

    $compacted = BroadcastPayloadHelper::compact('SupplierInvoice', $invoicePayload);
    expect($compacted['date'])->toBe('2026-12-02');
    expect($compacted['due_date'])->toBe('2026-12-17');
    expect($compacted['charge_ids'])->toBe([101, 102, 103, 104, 105]);
    expect($compacted['settlement_status'])->toBe('partial');
    expect((float) $compacted['remaining_amount'])->toBe(80000.0);
    expect($compacted['charges'][0])->not->toHaveKey('detail_charges');
    expect(strlen(json_encode($compacted)))->toBeLessThan(8500);
});

test('ChargeController store fires exactly one Charge and one WarehouseBalance ModelChanged event while bumping cache', function () {
    $vBefore = WarehouseCacheService::getVersion();
    Event::fake([ModelChanged::class]);

    $payload = [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'reception_tracking_number' => ['WS-REC-001'],
        'details' => [
            [
                'detail_charge_category_id' => $this->detailChargeCategory->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->fish->id,
                'weight' => 500,
                'unit_price' => 10,
                'total_price' => 5000,
                'warehouse_id' => $this->warehouse->id,
                'warehouse_operation' => 'stock_in',
                'nbr_box' => 25,
            ],
            [
                'detail_charge_category_id' => $this->detailChargeCategory->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->fish->id,
                'weight' => 300,
                'unit_price' => 12,
                'total_price' => 3600,
                'warehouse_id' => $this->warehouse->id,
                'warehouse_operation' => 'stock_in',
                'nbr_box' => 15,
            ],
        ],
    ];

    $res = $this->postJson('/api/charge', $payload);
    $res->assertStatus(201);

    $chargeId = $res->json('charge.id');
    expect(WarehouseCacheService::getVersion())->toBeGreaterThan($vBefore);

    $dispatched = Event::dispatched(ModelChanged::class);
    $chargeEvents = $dispatched->filter(fn ($args) => $args[0]->model === 'Charge');
    $balanceEvents = $dispatched->filter(fn ($args) => $args[0]->model === 'WarehouseBalance');
    $opEvents = $dispatched->filter(fn ($args) => $args[0]->model === 'WarehouseBalanceOperation');

    expect($chargeEvents)->toHaveCount(1);
    expect($chargeEvents->first()[0]->action)->toBe('created');
    expect($chargeEvents->first()[0]->recordId)->toBe($chargeId);
    expect($chargeEvents->first()[0]->recordData['detail_charges'])->toHaveCount(2);
    expect($balanceEvents)->toHaveCount(1);
    expect($opEvents)->toHaveCount(0);

    // Full audit log should still be recorded cleanly
    $audit = AuditLog::where('auditable_type', 'Charge')->where('auditable_id', $chargeId)->first();
    expect($audit)->not->toBeNull();
    expect($audit->action)->toBe('created');
});

test('SupplierInvoice and ClientInvoice create and delete broadcasts include linked charge, shipping, and production IDs', function () {
    $charge = Charge::create([
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 1000,
        'total_price' => 10000,
        'allow_invoice' => true,
    ]);

    $prod = Production::create([
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCategory->id,
        'supplier_id' => $this->supplier->id,
        'client_id' => $this->client->id,
        'total_weight' => 800,
        'total_price' => 12000,
        'allow_invoice' => true,
    ]);

    $shipping = Shipping::create([
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 700,
        'total_price' => 14000,
        'allow_invoice' => true,
    ]);

    Event::fake([ModelChanged::class]);

    // 1. Create SupplierInvoice
    $supInvRes = $this->postJson('/api/supplier_invoice', [
        'date' => now()->format('Y-m-d'),
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['26-WS01'],
        'charge_ids' => [$charge->id],
        'production_ids' => [$prod->id],
        'type_invoice' => 'local',
    ]);
    $supInvRes->assertStatus(200);
    $supInvId = $supInvRes->json('supplier_invoice.id');

    // 2. Delete SupplierInvoice
    $this->deleteJson("/api/supplier_invoice?ids[]={$supInvId}")->assertStatus(200);

    // 3. Create ClientInvoice
    $cliInvRes = $this->postJson('/api/client_invoice', [
        'date' => now()->format('Y-m-d'),
        'client_id' => $this->client->id,
        'tracking_numbers' => ['26-CLI01'],
        'shipping_ids' => [$shipping->id],
        'production_ids' => [$prod->id],
        'type_invoice' => 'local',
    ]);
    $cliInvRes->assertStatus(200);
    $cliInvId = $cliInvRes->json('client_invoice.id');

    // 4. Delete ClientInvoice
    $this->deleteJson('/api/client_invoice', ['ids' => [$cliInvId]])->assertStatus(200);

    $events = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);

    $supCreated = $events->first(fn ($e) => $e->model === 'SupplierInvoice' && $e->action === 'created');
    $supDeleted = $events->first(fn ($e) => $e->model === 'SupplierInvoice' && $e->action === 'deleted');
    $cliCreated = $events->first(fn ($e) => $e->model === 'ClientInvoice' && $e->action === 'created');
    $cliDeleted = $events->first(fn ($e) => $e->model === 'ClientInvoice' && $e->action === 'deleted');

    expect($supCreated)->not->toBeNull();
    expect($supCreated->recordData['charge_ids'])->toBe([$charge->id]);
    expect($supCreated->recordData['production_ids'])->toBe([$prod->id]);

    expect($supDeleted)->not->toBeNull();
    expect($supDeleted->recordData['charge_ids'])->toBe([$charge->id]);
    expect($supDeleted->recordData['production_ids'])->toBe([$prod->id]);

    expect($cliCreated)->not->toBeNull();
    expect($cliCreated->recordData['shipping_ids'])->toBe([$shipping->id]);
    expect($cliCreated->recordData['production_ids'])->toBe([$prod->id]);

    expect($cliDeleted)->not->toBeNull();
    expect($cliDeleted->recordData['shipping_ids'])->toBe([$shipping->id]);
    expect($cliDeleted->recordData['production_ids'])->toBe([$prod->id]);
});

test('payment and payment order status broadcasts include invoice_settlement summaries', function () {
    $supInv = SupplierInvoice::create([
        'date' => now()->format('Y-m-d'),
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['26-PAY01'],
        'total_price' => 10000,
        'total_ttc' => 10000,
        'total_weight' => 1000,
    ]);

    Event::fake([ModelChanged::class]);

    $payRes = $this->postJson('/api/supplier_payments', [
        'date' => now()->format('Y-m-d'),
        'supplier_invoice_id' => $supInv->id,
        'supplier_id' => $this->supplier->id,
        'payment_type' => 'bank_transfer',
        'amount' => 4000,
    ]);
    $payRes->assertStatus(201);

    $payEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn ($e) => $e->model === 'SupplierPayment' && $e->action === 'created');

    expect($payEvent)->not->toBeNull();
    expect($payEvent->recordData['invoice_settlement']['id'])->toBe($supInv->id);
    expect((float) $payEvent->recordData['invoice_settlement']['paid_amount'])->toBe(4000.0);
    expect((float) $payEvent->recordData['invoice_settlement']['remaining_amount'])->toBe(6000.0);
    expect($payEvent->recordData['invoice_settlement']['settlement_status'])->toBe('partial');

    // Also test SupplierPaymentOrder execution settlement broadcast
    $orderRes = $this->postJson('/api/supplier-payment-orders', [
        'date' => now()->format('Y-m-d'),
        'supplier_id' => $this->supplier->id,
        'invoices' => [['supplier_invoice_id' => $supInv->id, 'allocated_amount' => 6000]],
    ]);
    $orderRes->assertStatus(201);
    $orderId = $orderRes->json('payment_order.id');

    $execRes = $this->patchJson("/api/supplier-payment-orders/{$orderId}/status", [
        'status' => 'executed',
        'record_supplier_payment' => true,
    ]);
    $execRes->assertStatus(200);

    $orderUpdated = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->last(fn ($e) => $e->model === 'SupplierPaymentOrder' && $e->action === 'updated');

    expect($orderUpdated)->not->toBeNull();
    expect($orderUpdated->recordData['invoice_settlements'][0]['id'])->toBe($supInv->id);
    expect($orderUpdated->recordData['invoice_settlements'][0]['settlement_status'])->toBe('settled');
    expect((float) $orderUpdated->recordData['invoice_settlements'][0]['remaining_amount'])->toBe(0.0);
});

test('Charge, Production, and Shipping bulkUpdate endpoints update allowed fields, enforce invoice locks, and broadcast single updates', function () {
    $inv = SupplierInvoice::create([
        'date' => now()->format('Y-m-d'),
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['26-LOCK'],
        'total_price' => 1000,
        'total_weight' => 100,
    ]);

    // Charges: 1 editable (with detail + WarehouseBalance) + 1 invoiced
    $c1Res = $this->postJson('/api/charge', [
        'date' => now()->subDays(2)->format('Y-m-d'),
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'details' => [[
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 200,
            'unit_price' => 10,
            'total_price' => 2000,
            'warehouse_id' => $this->warehouse->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(201);
    $c1Id = $c1Res->json('charge.id');

    $cLocked = Charge::create([
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_price' => 1000,
        'total_weight' => 100,
        'invoice_id' => $inv->id,
    ]);

    Event::fake([ModelChanged::class]);

    $newDate = now()->subDay()->format('Y-m-d');
    $bulkChargeRes = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1Id, $cLocked->id],
        'fields' => [
            'date' => $newDate,
            'tva_rate' => 20,
            'truck_ids' => [$this->truck->id],
        ],
    ]);
    $bulkChargeRes->assertStatus(200);
    expect($bulkChargeRes->json('updated_count'))->toBe(1);
    expect($bulkChargeRes->json('skipped_invoiced_ids'))->toBe([$cLocked->id]);

    $c1Fresh = Charge::with('trucks')->find($c1Id);
    expect($c1Fresh->date->format('Y-m-d'))->toBe($newDate);
    expect((float) $c1Fresh->tva_amount)->toBe(400.0);
    expect((float) $c1Fresh->total_ttc)->toBe(2400.0);
    expect($c1Fresh->trucks->pluck('id')->all())->toBe([$this->truck->id]);

    $wb = WarehouseBalance::where('source_type', 'DetailCharge')->first();
    expect($wb->date->format('Y-m-d'))->toBe($newDate);

    $chargeBroadcasts = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn ($e) => $e->model === 'Charge' && $e->action === 'updated');
    expect($chargeBroadcasts)->toHaveCount(1);

    // All-invoiced returns 422
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$cLocked->id],
        'field' => 'description',
        'value' => 'Blocked',
    ])->assertStatus(422);

    // Closed fiscal year returns 403
    FiscalYearClosing::create(['year' => 2024, 'closing_date' => '2024-12-31', 'is_closed' => true]);
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1Id],
        'field' => 'date',
        'value' => '2024-06-15',
    ])->assertStatus(403);

    // Production bulkUpdate
    $p1 = Production::create([
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCategory->id,
        'production_type' => 'intern',
        'total_weight' => 500,
        'total_price' => 5000,
    ]);
    $pLocked = Production::create([
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCategory->id,
        'supplier_invoice_id' => $inv->id,
        'total_weight' => 500,
        'total_price' => 5000,
    ]);

    $bulkProdRes = $this->postJson('/api/productions/bulk-update', [
        'ids' => [$p1->id, $pLocked->id],
        'fields' => [
            'production_type' => 'extern',
            'observation' => 'Bulk updated note',
        ],
    ]);
    $bulkProdRes->assertStatus(200);
    expect($bulkProdRes->json('updated_count'))->toBe(1);
    expect($bulkProdRes->json('skipped_invoiced_ids'))->toBe([$pLocked->id]);
    expect($p1->fresh()->production_type)->toBe('extern');
    expect($p1->fresh()->description)->toBe('Bulk updated note');

    // Shipping bulkUpdate
    $s1 = Shipping::create([
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'direction' => 'local',
        'total_weight' => 400,
        'total_price' => 8000,
    ]);
    $bulkShipRes = $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$s1->id],
        'fields' => [
            'direction' => 'export',
            'tva_rate' => 0,
            'truck_ids' => [$this->truck->id],
        ],
    ]);
    $bulkShipRes->assertStatus(200);
    expect($bulkShipRes->json('updated_count'))->toBe(1);
    $s1Fresh = Shipping::with('trucks')->find($s1->id);
    expect($s1Fresh->direction)->toBe('export');
    expect((float) $s1Fresh->total_ttc)->toBe(8000.0);
    expect($s1Fresh->trucks->pluck('id')->all())->toBe([$this->truck->id]);
});
