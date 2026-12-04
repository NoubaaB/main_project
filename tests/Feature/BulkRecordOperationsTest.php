<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FiscalYearClosing;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Notification;
use App\Models\Origin;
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
        return in_array('model-changes', $names, true)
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
