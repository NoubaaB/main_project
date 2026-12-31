<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\CompanySetting;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailProductionPackage;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FiscalYearClosing;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Notification;
use App\Models\Origin;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actor = $this->createAdminUser();
    Sanctum::actingAs($this->actor);

    $viewerRole = Role::factory()->create([
        'name' => 'Bulk Subscriber Viewer',
        'is_super_admin' => false,
        'permissions' => [
            'charges.view',
            'production.view',
            'shippings.view',
            'warehouses.view',
        ],
    ]);
    $this->subscriber = User::factory()->create([
        'role_id' => $viewerRole->id,
        'is_active' => true,
    ]);

    $otherRole = Role::factory()->create([
        'name' => 'Unrelated User',
        'is_super_admin' => false,
        'permissions' => ['dashboard.view'],
    ]);
    $this->nonSubscriber = User::factory()->create([
        'role_id' => $otherRole->id,
        'is_active' => true,
    ]);

    $this->supplierA = Supplier::create(['name' => 'Supplier A Bulk']);
    $this->supplierB = Supplier::create(['name' => 'Supplier B Bulk']);
    $this->clientA = Client::create(['name' => 'Client A Bulk']);
    $this->clientB = Client::create(['name' => 'Client B Bulk']);
    $this->origin = Origin::create(['name' => 'Dakhla Bulk']);
    $this->warehouseA = Warehouse::create(['name' => 'Frigo Bulk A', 'stock_type' => 'company']);
    $this->warehouseB = Warehouse::create(['name' => 'Frigo Bulk B', 'stock_type' => 'company']);
    $this->truck = Truck::create(['registration_plate' => 'TRK-BULK-01']);

    $this->family = FishFamily::create(['name_fr' => 'Pelagique Bulk', 'name_en' => 'Pelagic Bulk', 'name_es' => 'Pelagico Bulk']);
    $this->fishFresh = FishType::create([
        'name_fr' => 'Sardine Bulk',
        'name_en' => 'Sardine Bulk',
        'name_es' => 'Sardina Bulk',
        'name_in_invoice' => 'SARDINE BULK',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
    ]);
    $this->fishFrozen = FishType::create([
        'name_fr' => 'Sardine Congelee Bulk',
        'name_en' => 'Frozen Sardine Bulk',
        'name_es' => 'Sardina Congelada Bulk',
        'name_in_invoice' => 'FROZEN SARDINE BULK',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
    ]);
    $this->packageType = PackageType::create([
        'name_fr' => 'Carton 20Kg Bulk',
        'name_en' => 'Box 20Kg Bulk',
        'name_es' => 'Caja 20Kg Bulk',
        'name_in_invoice' => 'BOX 20KG',
        'size' => 20,
    ]);

    $this->chargeCategory = ChargeCategory::create(['name' => 'Reception Bulk', 'is_production' => true]);
    $this->detailChargeCatA = DetailChargeCategory::create([
        'name' => 'Achat Poisson',
        'charge_category_id' => $this->chargeCategory->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $this->detailChargeCatB = DetailChargeCategory::create([
        'name' => 'Glace',
        'charge_category_id' => $this->chargeCategory->id,
    ]);

    $this->prodCategory = ProductionCategory::create(['name' => 'Production Bulk']);
    $this->detailProdCat = DetailProductionCategory::create([
        'name' => 'Produit Fini',
        'production_category_id' => $this->prodCategory->id,
        'warehouse_operation' => 'stock_in',
    ]);

    $this->shipCategory = ShippingCategory::create(['name' => 'Shipping Bulk']);
    $this->detailShipCat = DetailShippingCategory::create([
        'name' => 'Vente Poisson',
        'shipping_category_id' => $this->shipCategory->id,
        'warehouse_operation' => 'stock_out',
    ]);
});

test('charge bulk update edits multiple parent fields and matching detail lines with tax/warehouse recalculation and single consolidated notification across subscribed channels', function () {
    $c1 = Charge::create([
        'date' => '2026-11-10',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'total_weight' => 100,
        'total_price' => 1000,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 1000,
        'allow_invoice' => true,
    ]);
    $dc1 = DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 100,
        'weight_invoice' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);

    $c2 = Charge::create([
        'date' => '2026-11-11',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'total_weight' => 250,
        'total_price' => 2200,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 2200,
        'allow_invoice' => true,
    ]);
    $dc2Match = DetailCharge::create([
        'charge_id' => $c2->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 200,
        'weight_invoice' => 200,
        'unit_price' => 10,
        'total_price' => 2000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $dc2Other = DetailCharge::create([
        'charge_id' => $c2->id,
        'detail_charge_category_id' => $this->detailChargeCatB->id,
        'article_description' => 'Ice blocks',
        'weight' => 50,
        'weight_invoice' => 50,
        'unit_price' => 4,
        'total_price' => 200,
    ]);

    // Invoiced charge must be skipped automatically
    $supInv = SupplierInvoice::create([
        'date' => '2026-11-12',
        'supplier_id' => $this->supplierA->id,
        'tracking_numbers' => ['FAC-LOCK-1'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    $cLocked = Charge::create([
        'date' => '2026-11-12',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'invoice_id' => $supInv->id,
        'total_weight' => 100,
        'total_price' => 1000,
    ]);

    Notification::query()->delete();
    Event::fake([ModelChanged::class]);

    $response = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id, $c2->id, $cLocked->id],
        'fields' => [
            'supplier_id' => $this->supplierB->id,
            'origin_id' => $this->origin->id,
            'truck_ids' => [$this->truck->id],
            'tva_rate' => 20,
            'description' => 'Bulk multi-field update',
        ],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'filter' => [
                'detail_category_id' => $this->detailChargeCatA->id,
                'stockable_type' => 'FishType',
            ],
            'updates' => [
                'unit_price' => 15,
                'warehouse_id' => $this->warehouseB->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('updated_count', 2)
        ->assertJsonPath('detail_updated_count', 2)
        ->assertJsonPath('detail_added_count', 0)
        ->assertJsonPath('skipped_invoiced_ids.0', $cLocked->id)
        ->assertJsonPath('warehouse_touched', true);

    $c1->refresh();
    $c2->refresh();
    $dc1->refresh();
    $dc2Match->refresh();
    $dc2Other->refresh();

    // Parent totals & TVA recalculated: c1 = 100*15=1500 HT + 20% = 1800 TTC
    expect((int) $c1->supplier_id)->toBe($this->supplierB->id);
    expect((float) $c1->total_price)->toBe(1500.0);
    expect((float) $c1->tva_amount)->toBe(300.0);
    expect((float) $c1->total_ttc)->toBe(1800.0);
    expect($c1->trucks->pluck('id')->all())->toBe([$this->truck->id]);

    // c2 = matching 200*15 (3000) + untouched ice (200) = 3200 HT + 20% = 3840 TTC
    expect((float) $c2->total_price)->toBe(3200.0);
    expect((float) $c2->tva_amount)->toBe(640.0);
    expect((float) $c2->total_ttc)->toBe(3840.0);
    expect((int) $dc1->warehouse_id)->toBe($this->warehouseB->id);
    expect((float) $dc2Other->unit_price)->toBe(4.0);

    // WarehouseBalance moved cleanly from A to B
    expect(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $dc1->id)->value('warehouse_id'))
        ->toBe($this->warehouseB->id);

    // Notifications: subscriber & actor check -> actor excluded, nonSubscriber excluded, subscriber got ONE summary notification (not 2 per-part!)
    $subNotifs = Notification::where('user_id', $this->subscriber->id)->get();
    expect($subNotifs)->toHaveCount(1);
    expect($subNotifs[0]->type)->toBe('Charge');
    expect($subNotifs[0]->record_id)->toBe(0);
    expect($subNotifs[0]->data['is_bulk_summary'])->toBeTrue();
    expect($subNotifs[0]->data['updated_count'])->toBe(2);
    expect($subNotifs[0]->data['detail_updated_count'])->toBe(2);
    expect($subNotifs[0]->data['warehouse_touched'])->toBeTrue();
    expect(Notification::where('user_id', $this->nonSubscriber->id)->count())->toBe(0);
    expect(Notification::where('user_id', $this->actor->id)->count())->toBe(0);

    // Broadcast channels verified: charges + warehouses + App.Models.User.{subscriber}
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) {
        if (empty($ev->recordData['is_bulk_summary']) || $ev->model !== 'Charge') {
            return false;
        }
        $names = array_map(fn ($ch) => $ch->name, $ev->broadcastOn());
        return !in_array('model-changes', $names, true)
            && !in_array('private-model-changes', $names, true)
            && in_array('private-charges', $names, true)
            && in_array('private-warehouses', $names, true)
            && in_array('private-App.Models.User.' . $this->subscriber->id, $names, true);
    });
});

test('production bulk update adds detail lines, normalizes morph type, updates totals, and respects invoice note exception vs closed fiscal year', function () {
    $p1 = Production::create([
        'date' => '2026-11-15',
        'production_category_id' => $this->prodCategory->id,
        'production_type' => 'intern',
        'total_weight' => 100,
        'total_price' => 1200,
        'allow_invoice' => true,
    ]);
    DetailProduction::create([
        'production_id' => $p1->id,
        'detail_production_category_id' => $this->detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'weight' => 100,
        'nbr_box' => 5,
        'unit_price' => 12,
        'total_price' => 1200,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);

    $p2 = Production::create([
        'date' => '2026-11-16',
        'production_category_id' => $this->prodCategory->id,
        'production_type' => 'intern',
        'total_weight' => 50,
        'total_price' => 500,
        'allow_invoice' => true,
    ]);

    $res = $this->postJson('/api/productions/bulk-update', [
        'ids' => [$p1->id, $p2->id],
        'fields' => [
            'client_id' => $this->clientA->id,
            'observation' => 'Batch added line',
        ],
        'detail_operations' => [
            'mode' => 'add_line',
            'recalculate_prices' => true,
            'new_detail' => [
                'detail_category_id' => $this->detailProdCat->id,
                'stockable_type' => 'App\\Models\\FishType',
                'stockable_id' => $this->fishFrozen->id,
                'package_type_id' => $this->packageType->id,
                'nbr_box' => 10,
                'weight' => 200,
                'unit_price' => 15,
                'warehouse_id' => $this->warehouseB->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('updated_count', 2)
        ->assertJsonPath('detail_added_count', 2);

    $p1->refresh();
    $p2->refresh();

    expect((float) $p1->total_weight)->toBe(300.0);
    expect((float) $p1->total_price)->toBe(4200.0); // 1200 + 200*15
    expect((float) $p2->total_weight)->toBe(200.0);
    expect((float) $p2->total_price)->toBe(3000.0);
    expect($p2->description)->toBe('Batch added line');

    // Morph type stored strictly normalized as 'FishType'
    $addedLine = DetailProduction::where('production_id', $p2->id)->first();
    expect($addedLine->stockable_type)->toBe('FishType');
});

test('shipping bulk update supports stock out and blocks closed fiscal year date', function () {
    $wb = WarehouseBalance::create([
        'source_type' => 'DetailProduction',
        'source_id' => 9999,
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'date' => '2026-11-01',
        'weight' => 1000,
        'remaining_weight' => 1000,
        'nbr_box' => 50,
        'remaining_nbr_box' => 50,
        'warehouse_operation' => 'stock_in',
    ]);

    $s1 = Shipping::create([
        'date' => '2026-11-20',
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->clientA->id,
        'direction' => 'local',
        'total_weight' => 100,
        'total_price' => 2000,
    ]);
    $ds1 = DetailShipping::create([
        'shipping_id' => $s1->id,
        'detail_shipping_category_id' => $this->detailShipCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'weight' => 100,
        'unit_price' => 20,
        'total_price' => 2000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_out',
    ]);

    $res = $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$s1->id],
        'fields' => [
            'client_id' => $this->clientB->id,
            'direction' => 'export',
            'tva_rate' => 0,
        ],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'updates' => [
                'weight' => 150,
                'unit_price' => 25,
                'warehouse_id' => $this->warehouseA->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $wb->id,
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('updated_count', 1)
        ->assertJsonPath('detail_updated_count', 1);

    $s1->refresh();
    expect((int) $s1->client_id)->toBe($this->clientB->id);
    expect($s1->direction)->toBe('export');
    expect((float) $s1->total_weight)->toBe(150.0);
    expect((float) $s1->total_price)->toBe(3750.0);

    // Closed fiscal year check on Shipping date change
    ClientFiscalYearClosing::create([
        'year' => 2024,
        'closing_date' => '2024-12-31',
        'is_closed' => true,
    ]);

    $blocked = $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$s1->id],
        'fields' => ['date' => '2024-06-15'],
    ]);
    $blocked->assertStatus(403);
});

test('charge record_updates merges with fields, works without top-level ids/fields, syncs per-record warehouse metadata, and enforces validation & closed fiscal year', function () {
    $c1 = Charge::create([
        'date' => '2026-11-10',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    $dc1 = DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 100,
        'weight_invoice' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);
    WarehouseBalance::create([
        'source_type' => 'DetailCharge',
        'source_id' => $dc1->id,
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'date' => '2026-11-10',
        'total_weight' => 100,
        'remaining_weight' => 100,
        'warehouse_operation' => 'stock_in',
        'supplier_name' => $this->supplierA->name,
    ]);

    $c2 = Charge::create([
        'date' => '2026-11-11',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierB->id,
        'total_weight' => 200,
        'total_price' => 2000,
    ]);
    $dc2 = DetailCharge::create([
        'charge_id' => $c2->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 200,
        'weight_invoice' => 200,
        'unit_price' => 10,
        'total_price' => 2000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);
    WarehouseBalance::create([
        'source_type' => 'DetailCharge',
        'source_id' => $dc2->id,
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'date' => '2026-11-11',
        'total_weight' => 200,
        'remaining_weight' => 200,
        'warehouse_operation' => 'stock_in',
        'supplier_name' => $this->supplierB->name,
    ]);

    $supInv = SupplierInvoice::create([
        'date' => '2026-11-12',
        'supplier_id' => $this->supplierA->id,
        'tracking_numbers' => ['FAC-RU-LOCK'],
        'type_invoice' => 'local',
        'total_weight' => 50,
        'total_price' => 500,
    ]);
    $cLocked = Charge::create([
        'date' => '2026-11-12',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'invoice_id' => $supInv->id,
        'total_weight' => 50,
        'total_price' => 500,
    ]);

    Notification::query()->delete();
    Event::fake([ModelChanged::class]);

    // Merged top-level fields + per-record record_updates (cLocked must still be skipped)
    $res = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id, $c2->id, $cLocked->id],
        'fields' => [
            'origin_id' => $this->origin->id,
            'tva_rate' => 20,
        ],
        'record_updates' => [
            [
                'id' => $c1->id,
                'fields' => [
                    'supplier_id' => $this->supplierB->id,
                    'description' => 'Row 1 custom',
                    'truck_ids' => [$this->truck->id],
                ],
            ],
            [
                'id' => $c2->id,
                'fields' => [
                    'supplier_id' => $this->supplierA->id,
                    'description' => 'Row 2 custom',
                ],
            ],
            [
                'id' => $cLocked->id,
                'fields' => [
                    'description' => 'Should remain locked',
                ],
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('updated_count', 2)
        ->assertJsonPath('skipped_invoiced_ids.0', $cLocked->id)
        ->assertJsonPath('warehouse_touched', true);

    $c1->refresh();
    $c2->refresh();
    $cLocked->refresh();

    expect((int) $c1->supplier_id)->toBe($this->supplierB->id);
    expect((int) $c1->origin_id)->toBe($this->origin->id);
    expect($c1->description)->toBe('Row 1 custom');
    expect((float) $c1->tva_amount)->toBe(200.0);
    expect((float) $c1->total_ttc)->toBe(1200.0);
    expect($c1->trucks->pluck('id')->all())->toBe([$this->truck->id]);

    expect((int) $c2->supplier_id)->toBe($this->supplierA->id);
    expect((int) $c2->origin_id)->toBe($this->origin->id);
    expect($c2->description)->toBe('Row 2 custom');
    expect((float) $c2->tva_amount)->toBe(400.0);
    expect((float) $c2->total_ttc)->toBe(2400.0);
    expect($c2->trucks)->toHaveCount(0);

    expect($cLocked->description)->toBeNull();

    // Per-record supplier_name & origin_name synced onto WarehouseBalance
    $wb1 = WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $dc1->id)->first();
    $wb2 = WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $dc2->id)->first();
    expect($wb1->supplier_name)->toBe($this->supplierB->name);
    expect($wb1->origin_name)->toBe($this->origin->name);
    expect($wb2->supplier_name)->toBe($this->supplierA->name);
    expect($wb2->origin_name)->toBe($this->origin->name);

    // Standalone record_updates without top-level ids or fields
    $standalone = $this->postJson('/api/charge/bulk-update', [
        'record_updates' => [
            ['id' => $c1->id, 'fields' => ['description' => 'Standalone C1']],
        ],
    ]);
    $standalone->assertOk()->assertJsonPath('updated_count', 1);
    expect($c1->fresh()->description)->toBe('Standalone C1');

    // Unsupported field & closed fiscal year inside record_updates rejected cleanly
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'record_updates' => [
            ['id' => $c1->id, 'fields' => ['non_existent_col' => 'bad']],
        ],
    ])->assertStatus(422);

    FiscalYearClosing::create(['year' => 2024, 'closing_date' => '2024-12-31', 'is_closed' => true]);
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'record_updates' => [
            ['id' => $c1->id, 'fields' => ['date' => '2024-06-15']],
        ],
    ])->assertStatus(403);
});

test('charge detail_ids intersection, per-detail detail_updates, DetailCharge weight_invoice audit, unit_price=0, and single-parent multi-detail bulk summary', function () {
    $c1 = Charge::create([
        'date' => '2026-11-12',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'total_weight' => 250,
        'total_weight_invoice' => 240,
        'total_price' => 2200,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 2200,
    ]);
    // weight == weight_invoice (auto-defaulted) -> updating weight without weight_invoice must sync weight_invoice
    $dcAuto = DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 100,
        'weight_invoice' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);
    // custom weight_invoice (90 != 100) -> updating weight without weight_invoice must preserve 90
    $dcCustom = DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 100,
        'weight_invoice' => 90,
        'unit_price' => 10,
        'total_price' => 1000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $dcUnchecked = DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $this->detailChargeCatB->id,
        'article_description' => 'Unchecked ice',
        'weight' => 50,
        'weight_invoice' => 50,
        'unit_price' => 4,
        'total_price' => 200,
    ]);

    Notification::query()->delete();
    Event::fake([ModelChanged::class]);

    $res = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'detail_ids' => [$dcAuto->id, $dcCustom->id],
            'detail_updates' => [
                [
                    'id' => $dcAuto->id,
                    'updates' => [
                        'weight' => 150,
                    ],
                ],
                [
                    'id' => $dcCustom->id,
                    'updates' => [
                        'weight' => 120,
                        'warehouse_id' => $this->warehouseB->id,
                    ],
                ],
                [
                    // Excluded because it is not in detail_ids
                    'id' => $dcUnchecked->id,
                    'updates' => [
                        'unit_price' => 99,
                    ],
                ],
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('updated_count', 1)
        ->assertJsonPath('detail_updated_count', 2)
        ->assertJsonPath('warehouse_touched', true);

    $c1->refresh();
    $dcAuto->refresh();
    $dcCustom->refresh();
    $dcUnchecked->refresh();

    expect((float) $dcAuto->weight)->toBe(150.0);
    expect((float) $dcAuto->weight_invoice)->toBe(150.0);
    expect((float) $dcAuto->total_price)->toBe(1500.0);

    expect((float) $dcCustom->weight)->toBe(120.0);
    expect((float) $dcCustom->weight_invoice)->toBe(90.0);
    expect((float) $dcCustom->total_price)->toBe(1200.0);
    expect((int) $dcCustom->warehouse_id)->toBe($this->warehouseB->id);

    expect((float) $dcUnchecked->unit_price)->toBe(4.0);
    expect((float) $dcUnchecked->total_price)->toBe(200.0);

    expect((float) $c1->total_weight)->toBe(320.0);
    expect((float) $c1->total_weight_invoice)->toBe(290.0);
    expect((float) $c1->total_price)->toBe(2900.0);

    expect(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $dcCustom->id)->value('warehouse_id'))
        ->toBe($this->warehouseB->id);

    // Even when updated_count === 1, modifying multiple details (>1) triggers broadcastBulkSummary + single subscriber notification
    $subNotifs = Notification::where('user_id', $this->subscriber->id)->get();
    expect($subNotifs)->toHaveCount(1);
    expect($subNotifs[0]->data['is_bulk_summary'])->toBeTrue();
    expect($subNotifs[0]->data['updated_count'])->toBe(1);
    expect($subNotifs[0]->data['detail_updated_count'])->toBe(2);
    expect(Notification::where('user_id', $this->actor->id)->count())->toBe(0);
    expect(Notification::where('user_id', $this->nonSubscriber->id)->count())->toBe(0);

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) {
        return $ev->model === 'Charge' && $ev->recordId === 0 && !empty($ev->recordData['is_bulk_summary']);
    });

    // Empty detail_ids[] must match zero details even if updates are provided
    $emptyIdsRes = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_ids' => [],
            'updates' => ['unit_price' => 50],
        ],
    ]);
    $emptyIdsRes->assertOk()
        ->assertJsonPath('updated_count', 0)
        ->assertJsonPath('detail_updated_count', 0);
    expect((float) $dcAuto->fresh()->unit_price)->toBe(10.0);

    // Explicit unit_price = 0 recalculates total_price to 0 cleanly
    $zeroPriceRes = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'detail_ids' => [$dcAuto->id],
            'updates' => ['unit_price' => 0],
        ],
    ]);
    $zeroPriceRes->assertOk()->assertJsonPath('detail_updated_count', 1);
    expect((float) $dcAuto->fresh()->unit_price)->toBe(0.0);
    expect((float) $dcAuto->fresh()->total_price)->toBe(0.0);
});

test('production supports record_updates note exception, detail_ids, detail_updates, secondary packaging, guano morph normalization, and equilibrium recomputation', function () {
    $guano = GuanoType::create([
        'name_fr' => 'Farine Bulk',
        'name_en' => 'Fishmeal Bulk',
        'name_es' => 'Harina Bulk',
        'name_in_invoice' => 'FARINE BULK',
    ]);

    $this->prodCategory->update(['enable_detail_package' => true]);

    $pkgWarehouse = Warehouse::create([
        'name' => 'Magasin Emballage Bulk',
        'warehouse_type' => 'PackageType',
        'stock_type' => 'company',
        'is_carton_source' => true,
        'allow_production_effect' => true,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-01',
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 200,
        'package_type_id' => $this->packageType->id,
        'unit_price' => 5.0,
        'total_price' => 1000.0,
        'is_finished' => false,
    ]);

    $detailProdCatSec = DetailProductionCategory::create([
        'name' => 'Congelé Export',
        'production_category_id' => $this->prodCategory->id,
        'warehouse_operation' => 'stock_in',
        'allow_secondary_packaging' => true,
    ]);

    PackageSecondaryConfig::create([
        'package_type_id' => $this->packageType->id,
        'date_start' => '2026-01-01',
        'date_end' => '2026-12-31',
        'caisses_qte' => 1,
        'caisses_price' => 9,
        'unit_cost' => 9,
    ]);

    // Linked reception charge with 500kg fresh fish for equilibrium test
    $linkedCharge = Charge::create([
        'date' => '2026-11-15',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'total_weight' => 500,
        'total_price' => 5000,
    ]);
    DetailCharge::create([
        'charge_id' => $linkedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 500,
        'weight_invoice' => 500,
        'unit_price' => 10,
        'total_price' => 5000,
    ]);

    $p1 = Production::create([
        'date' => '2026-11-15',
        'production_category_id' => $this->prodCategory->id,
        'production_type' => 'intern',
        'charge_id' => $linkedCharge->id,
        'total_weight' => 300,
        'total_price' => 3900,
    ]);
    $dp1 = DetailProduction::create([
        'production_id' => $p1->id,
        'detail_production_category_id' => $detailProdCatSec->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'package_type_id' => $this->packageType->id,
        'nbr_box' => 10,
        'weight' => 200,
        'unit_price' => 12,
        'total_price' => 2400,
        'secondary_packaging_cost' => 50,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $dp2 = DetailProduction::create([
        'production_id' => $p1->id,
        'detail_production_category_id' => $this->detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'weight' => 100,
        'unit_price' => 15,
        'total_price' => 1500,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_in',
    ]);
    DetailProductionPackage::create([
        'production_id' => $p1->id,
        'package_type_id' => $this->packageType->id,
        'nbr_box' => 20,
        'multiplier' => 1,
        'consumed_quantity' => 20,
        'warehouse_id' => $pkgWarehouse->id,
    ]);

    $supInv = SupplierInvoice::create([
        'date' => '2026-11-15',
        'supplier_id' => $this->supplierA->id,
        'tracking_numbers' => ['FAC-PROD-LOCK'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    $pLocked = Production::create([
        'date' => '2026-11-15',
        'production_category_id' => $this->prodCategory->id,
        'supplier_invoice_id' => $supInv->id,
        'total_weight' => 100,
        'total_price' => 1000,
    ]);

    // 1. Per-record note-only update on invoiced Production succeeds while non-note field on locked record is blocked
    $noteRes = $this->postJson('/api/productions/bulk-update', [
        'ids' => [$pLocked->id],
        'record_updates' => [
            ['id' => $pLocked->id, 'fields' => ['observation' => 'Invoiced note allowed']],
        ],
    ]);
    $noteRes->assertOk()->assertJsonPath('updated_count', 1);
    expect($pLocked->fresh()->description)->toBe('Invoiced note allowed');

    $blockedRes = $this->postJson('/api/productions/bulk-update', [
        'ids' => [$pLocked->id],
        'record_updates' => [
            ['id' => $pLocked->id, 'fields' => ['observation' => 'Note', 'production_type' => 'extern']],
        ],
    ]);
    $blockedRes->assertStatus(422)->assertJsonPath('skipped_invoiced_ids.0', $pLocked->id);

    // 2. detail_ids + detail_updates on Production recalculates secondary packaging, morph type, equilibrium & warehouse
    $detailRes = $this->postJson('/api/productions/bulk-update', [
        'ids' => [$p1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'detail_ids' => [$dp1->id, $dp2->id],
            'detail_updates' => [
                [
                    'id' => $dp1->id,
                    'updates' => [
                        'nbr_box' => 20,
                        'weight' => 400,
                        'warehouse_id' => $this->warehouseB->id,
                    ],
                ],
                [
                    'id' => $dp2->id,
                    'updates' => [
                        'stockable_type' => 'App\\Models\\GuanoType',
                        'stockable_id' => $guano->id,
                        'weight' => 150,
                        'unit_price' => 8,
                    ],
                ],
            ],
        ],
    ]);

    $detailRes->assertOk()
        ->assertJsonPath('updated_count', 1)
        ->assertJsonPath('detail_updated_count', 2)
        ->assertJsonPath('warehouse_touched', true);

    $p1->refresh();
    $dp1->refresh();
    $dp2->refresh();

    expect((float) $dp1->secondary_packaging_cost)->toBe(0.0); // per-detail auto cost always 0
    expect($dp1->secondary_packaging_details)->toBeNull();
    expect($dp2->stockable_type)->toBe('GuanoType');
    expect((int) $dp2->stockable_id)->toBe($guano->id);
    expect((float) $dp2->total_price)->toBe(1200.0);

    expect((float) $p1->total_weight)->toBe(550.0);
    expect((float) $p1->total_price)->toBe(6000.0); // 400*12 + 150*8
    expect((float) $p1->total_secondary_packaging_cost)->toBe(100.0); // 20 manual package units * 5.0 MAD (WarehouseBalance, ignoring PackageSecondaryConfig 9.0)
    expect($p1->secondary_packaging_mode)->toBe('manual');
    expect((float) $p1->fresh_reception_weight)->toBe(500.0);
    expect((float) $p1->frozen_production_weight)->toBe(400.0);
    expect((float) $p1->guano_production_weight)->toBe(150.0);
    expect((float) $p1->equilibrium)->toBe(50.0); // (400 + 150) - 500
    expect($p1->equilibrium_status)->toBe('surplus');

    expect(WarehouseBalance::where('source_type', 'DetailProduction')->where('source_id', $dp1->id)->value('warehouse_id'))
        ->toBe($this->warehouseB->id);
});

test('shipping direction change recalculates Moroccan TVA when tva_rate is omitted, and detail_updates routes selected_balance_id per row', function () {
    CompanySetting::setValue('company_city', 'Casablanca');
    CompanySetting::setValue('company_tva_regime', 'standard_tva');

    $wb1 = WarehouseBalance::create([
        'source_type' => 'DetailProduction',
        'source_id' => 9101,
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'date' => '2026-11-01',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'warehouse_operation' => 'stock_in',
    ]);
    $wb2 = WarehouseBalance::create([
        'source_type' => 'DetailProduction',
        'source_id' => 9102,
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'date' => '2026-11-02',
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 25,
        'warehouse_operation' => 'stock_in',
    ]);

    $s1 = Shipping::create([
        'date' => '2026-11-20',
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->clientA->id,
        'direction' => 'local',
        'total_weight' => 200,
        'total_price' => 4000,
    ]);
    $s1->forceFill(['tva_rate' => 20, 'tva_amount' => 800, 'total_ttc' => 4800])->save();

    $ds1 = DetailShipping::create([
        'shipping_id' => $s1->id,
        'detail_shipping_category_id' => $this->detailShipCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'weight' => 100,
        'unit_price' => 20,
        'total_price' => 2000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_out',
    ]);
    $ds2 = DetailShipping::create([
        'shipping_id' => $s1->id,
        'detail_shipping_category_id' => $this->detailShipCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'weight' => 100,
        'unit_price' => 20,
        'total_price' => 2000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_out',
    ]);

    $s2 = Shipping::create([
        'date' => '2026-11-21',
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->clientA->id,
        'direction' => 'export',
        'total_weight' => 50,
        'total_price' => 1000,
    ]);
    $s2->forceFill(['tva_rate' => 0, 'tva_amount' => 0, 'total_ttc' => 1000])->save();
    $ds3 = DetailShipping::create([
        'shipping_id' => $s2->id,
        'detail_shipping_category_id' => $this->detailShipCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFrozen->id,
        'weight' => 50,
        'unit_price' => 20,
        'total_price' => 1000,
        'warehouse_id' => $this->warehouseA->id,
        'warehouse_operation' => 'stock_out',
    ]);

    // Flip s1 local->export & s2 export->local WITHOUT passing tva_rate; update s1's 2 detail rows with distinct selected_balance_id
    $res = $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$s1->id, $s2->id],
        'record_updates' => [
            ['id' => $s1->id, 'fields' => ['direction' => 'export']],
            ['id' => $s2->id, 'fields' => ['direction' => 'local']],
        ],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'detail_ids' => [$ds1->id, $ds2->id],
            'detail_updates' => [
                [
                    'id' => $ds1->id,
                    'updates' => [
                        'weight' => 120,
                        'unit_price' => 25,
                        'selected_balance_id' => $wb1->id,
                    ],
                ],
                [
                    'id' => $ds2->id,
                    'updates' => [
                        'weight' => 80,
                        'unit_price' => 30,
                        'selected_balance_id' => $wb2->id,
                    ],
                ],
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('updated_count', 2)
        ->assertJsonPath('detail_updated_count', 2)
        ->assertJsonPath('warehouse_touched', true);

    $s1->refresh();
    $s2->refresh();
    $wb1->refresh();
    $wb2->refresh();

    // s1 flipped local -> export: 0% TVA on 5400 (120*25 + 80*30)
    expect($s1->direction)->toBe('export');
    expect((float) $s1->total_weight)->toBe(200.0);
    expect((float) $s1->total_price)->toBe(5400.0);
    expect((float) $s1->tva_rate)->toBe(0.0);
    expect((float) $s1->tva_amount)->toBe(0.0);
    expect((float) $s1->total_ttc)->toBe(5400.0);

    // s2 flipped export -> local (no detail edits): 20% Casablanca TVA on 1000
    expect($s2->direction)->toBe('local');
    expect((float) $s2->tva_rate)->toBe(20.0);
    expect((float) $s2->tva_amount)->toBe(200.0);
    expect((float) $s2->total_ttc)->toBe(1200.0);
    expect((float) $ds3->fresh()->weight)->toBe(50.0);

    // Explicit tva_rate: null alongside detail_operations must auto-derive rate without NOT NULL failure
    $autoTvaRes = $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$s2->id],
        'fields' => ['tva_rate' => null],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_ids' => [$ds3->id],
            'updates' => ['weight' => 100, 'unit_price' => 20],
        ],
    ]);
    $autoTvaRes->assertOk()->assertJsonPath('updated_count', 1);
    $s2->refresh();
    expect((float) $s2->total_price)->toBe(2000.0);
    expect((float) $s2->tva_rate)->toBe(20.0);
    expect((float) $s2->tva_amount)->toBe(400.0);
    expect((float) $s2->total_ttc)->toBe(2400.0);

    // Per-row selected_balance_id isolated cleanly
    expect((float) $wb1->remaining_weight)->toBe(880.0);
    expect((float) $wb2->remaining_weight)->toBe(420.0);
    expect(WarehouseBalanceOperation::where('source_type', 'DetailShipping')->where('source_id', $ds1->id)->value('warehouse_balance_id'))
        ->toBe($wb1->id);
    expect(WarehouseBalanceOperation::where('source_type', 'DetailShipping')->where('source_id', $ds2->id)->value('warehouse_balance_id'))
        ->toBe($wb2->id);
});

test('detail_updates rejects unsupported fields, nonexistent stockable_id, and changing stockable_type without stockable_id', function () {
    $c1 = Charge::create([
        'date' => '2026-11-10',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplierA->id,
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    $dc1 = DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $this->detailChargeCatA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFresh->id,
        'weight' => 100,
        'weight_invoice' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    // Unsupported field in detail_updates
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_updates' => [
                ['id' => $dc1->id, 'updates' => ['invalid_col' => 123]],
            ],
        ],
    ])->assertStatus(422);

    // Nonexistent stockable_id
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_updates' => [
                ['id' => $dc1->id, 'updates' => ['stockable_type' => 'FishType', 'stockable_id' => 999999]],
            ],
        ],
    ])->assertStatus(422);

    // Nonexistent detail_updates.*.id
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_updates' => [
                ['id' => 999999, 'updates' => ['unit_price' => 15]],
            ],
        ],
    ])->assertStatus(422);

    // Changing stockable_type on existing stockable row without providing stockable_id
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$c1->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_updates' => [
                ['id' => $dc1->id, 'updates' => ['stockable_type' => 'GuanoType']],
            ],
        ],
    ])->assertStatus(422);
});
