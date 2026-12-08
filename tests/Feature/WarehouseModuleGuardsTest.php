<?php

use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailInventory;
use App\Models\DetailInventoryCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\DetailWarehouseTransfer;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Inventory;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseStockReset;
use App\Models\WarehouseTransfer;
use App\Models\WarehouseTransferCategory;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();

    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);

    $this->supplier = Supplier::create(['name' => 'Fournisseur Guard Test']);
    $this->client = Client::create(['name' => 'Client Guard Test']);

    $this->companyWh = Warehouse::create([
        'name' => 'Chambre Societe Guard',
        'stock_type' => 'company',
        'warehouse_type' => 'FishType',
    ]);

    $this->thirdPartyWh = Warehouse::create([
        'name' => 'Chambre Client Guard',
        'stock_type' => 'third_party',
        'warehouse_type' => 'FishType',
        'client_id' => $this->client->id,
    ]);

    $this->spareWh = Warehouse::create([
        'name' => 'Magasin Pieces Rechange Guard',
        'stock_type' => 'spare_parts',
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique Guard',
        'name_en' => 'Pelagic Guard',
        'name_es' => 'Pelagico Guard',
    ]);

    $this->fish = FishType::create([
        'name_fr' => 'Sardine Guard',
        'name_en' => 'Sardine Guard',
        'name_es' => 'Sardina Guard',
        'name_in_invoice' => 'SARDINE GUARD',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
    ]);

    $this->packageType = PackageType::create([
        'name_fr' => 'Carton Guard 20Kg',
        'name_en' => 'Box Guard 20Kg',
        'name_es' => 'Caja Guard 20Kg',
        'name_in_invoice' => 'BOX GUARD',
        'size' => 20,
    ]);

    $this->chargeCat = ChargeCategory::create(['name' => 'Charge Cat Guard']);
    $this->detailChargeCat = DetailChargeCategory::create([
        'name' => 'Detail Charge Cat Guard',
        'charge_category_id' => $this->chargeCat->id,
        'warehouse_operation' => 'stock_in',
    ]);

    $this->prodCat = ProductionCategory::create(['name' => 'Prod Cat Guard']);
    $this->detailProdCat = DetailProductionCategory::create([
        'name' => 'Detail Prod Cat Guard',
        'production_category_id' => $this->prodCat->id,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
    ]);

    $this->shipCat = ShippingCategory::create(['name' => 'Ship Cat Guard']);
    $this->detailShipCat = DetailShippingCategory::create([
        'name' => 'Detail Ship Cat Guard',
        'shipping_category_id' => $this->shipCat->id,
    ]);

    $this->detailInvCat = DetailInventoryCategory::create(['name' => 'Inv Cat Guard']);
    $this->transferCat = WarehouseTransferCategory::create(['name' => 'Transfer Cat Guard']);
    $this->spareCat = SparePartCategory::create([
        'name_fr' => 'Roulements Guard',
        'name_en' => 'Bearings Guard',
        'name_es' => 'Rodamientos Guard',
        'code' => 'GRD-01',
    ]);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

test('ChargeController accepts merchandise warehouses and rejects spare_parts on store and update without corrupting balances', function () {
    $today = now()->format('Y-m-d');

    // Valid store on company warehouse
    $createRes = $this->postJson('/api/charge', [
        'date' => $today,
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplier->id,
        'details' => [[
            'detail_charge_category_id' => $this->detailChargeCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 500,
            'unit_price' => 10,
            'total_price' => 5000,
            'warehouse_id' => $this->companyWh->id,
            'warehouse_operation' => 'stock_in',
            'nbr_box' => 25,
        ]],
    ])->assertStatus(201);

    $chargeId = $createRes->json('charge.id');
    expect(WarehouseBalance::where('warehouse_id', $this->companyWh->id)->count())->toBe(1);

    // Valid update on third_party warehouse
    $this->putJson("/api/charge/{$chargeId}", [
        'date' => $today,
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplier->id,
        'details' => [[
            'detail_charge_category_id' => $this->detailChargeCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 600,
            'unit_price' => 10,
            'total_price' => 6000,
            'warehouse_id' => $this->thirdPartyWh->id,
            'warehouse_operation' => 'stock_in',
            'nbr_box' => 30,
        ]],
    ])->assertOk();

    expect(WarehouseBalance::where('warehouse_id', $this->companyWh->id)->count())->toBe(0)
        ->and(WarehouseBalance::where('warehouse_id', $this->thirdPartyWh->id)->count())->toBe(1);

    // Reject spare_parts warehouse on store
    $this->postJson('/api/charge', [
        'date' => $today,
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplier->id,
        'details' => [[
            'detail_charge_category_id' => $this->detailChargeCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 250,
            'unit_price' => 10,
            'total_price' => 2500,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // Reject spare_parts warehouse on update and preserve existing third_party balance
    $this->putJson("/api/charge/{$chargeId}", [
        'date' => $today,
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplier->id,
        'details' => [[
            'detail_charge_category_id' => $this->detailChargeCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 250,
            'unit_price' => 10,
            'total_price' => 2500,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    expect(Charge::count())->toBe(1)
        ->and(WarehouseBalance::where('warehouse_id', $this->spareWh->id)->count())->toBe(0)
        ->and((float) WarehouseBalance::where('warehouse_id', $this->thirdPartyWh->id)->sum('remaining_weight'))->toBe(600.0);
});

test('ProductionController rejects spare_parts warehouses on store and update and isolates secondary packaging stock from spare_parts', function () {
    $today = now()->format('Y-m-d');

    // Seed packaging stock in a merchandise warehouse with allow_production_effect=true
    $pkgWh = Warehouse::create([
        'name' => 'Depot Cartons Merch',
        'stock_type' => 'company',
        'warehouse_type' => 'PackageType',
        'allow_production_effect' => true,
    ]);

    $pkgBalMerch = WarehouseBalance::create([
        'warehouse_id' => $pkgWh->id,
        'stockable_type' => PackageType::class,
        'stockable_id' => $this->packageType->id,
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->format('Y-m-d'),
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 100,
        'package_type_id' => $this->packageType->id,
        'unit_price' => 5,
        'total_price' => 500,
        'source_type' => 'DetailCharge',
        'source_id' => 9901,
        'is_finished' => false,
    ]);

    // Simulate stray package balance + allow_production_effect flag directly in DB on spare_parts warehouse
    $this->spareWh->forceFill(['allow_production_effect' => true])->saveQuietly();
    $straySparePkgBal = WarehouseBalance::create([
        'warehouse_id' => $this->spareWh->id,
        'stockable_type' => PackageType::class,
        'stockable_id' => $this->packageType->id,
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(5)->format('Y-m-d'),
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 50,
        'package_type_id' => $this->packageType->id,
        'unit_price' => 5,
        'total_price' => 250,
        'source_type' => 'DetailCharge',
        'source_id' => 9902,
        'is_finished' => false,
    ]);

    // Store production using merchandise warehouse (primary fish stock_in)
    $createRes = $this->postJson('/api/productions', [
        'date' => $today,
        'production_category_id' => $this->prodCat->id,
        'details' => [[
            'detail_production_category_id' => $this->detailProdCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 400,
            'unit_price' => 14,
            'total_price' => 5600,
            'warehouse_id' => $this->companyWh->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(201);

    $prodId = $createRes->json('production.id');

    // Production without warehouse_id falling back to allow_production_effect must select pkgWh (never spareWh)
    $this->postJson('/api/productions', [
        'date' => $today,
        'production_category_id' => $this->prodCat->id,
        'details' => [[
            'detail_production_category_id' => $this->detailProdCat->id,
            'article_description' => 'Packaging only line',
            'package_type_id' => $this->packageType->id,
            'nbr_box' => 10,
        ]],
    ])->assertStatus(201);

    expect((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalMerch->id)->sum('package_count'))->toBe(10.0)
        ->and(WarehouseBalanceOperation::where('warehouse_balance_id', $straySparePkgBal->id)->count())->toBe(0);

    // Reject spare_parts on store & update
    $this->postJson('/api/productions', [
        'date' => $today,
        'production_category_id' => $this->prodCat->id,
        'details' => [[
            'detail_production_category_id' => $this->detailProdCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 100,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    $this->putJson("/api/productions/{$prodId}", [
        'date' => $today,
        'production_category_id' => $this->prodCat->id,
        'details' => [[
            'detail_production_category_id' => $this->detailProdCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 400,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    expect((float) WarehouseBalance::where('warehouse_id', $this->companyWh->id)->sum('remaining_weight'))->toBe(400.0)
        ->and(WarehouseBalance::where('warehouse_id', $this->spareWh->id)->where('source_type', 'DetailProduction')->count())->toBe(0);
});

test('ShippingController accepts merchandise warehouses and rejects spare_parts on store and update without corrupting balances', function () {
    $today = now()->format('Y-m-d');

    $merchBal = WarehouseBalance::create([
        'warehouse_id' => $this->thirdPartyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->format('Y-m-d'),
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 15,
        'total_price' => 15000,
        'source_type' => 'DetailCharge',
        'source_id' => 9910,
        'is_finished' => false,
    ]);

    $createRes = $this->postJson('/api/shipping', [
        'date' => $today,
        'shipping_category_id' => $this->shipCat->id,
        'client_id' => $this->client->id,
        'direction' => 'local',
        'details' => [[
            'detail_shipping_category_id' => $this->detailShipCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 300,
            'unit_price' => 20,
            'total_price' => 6000,
            'nbr_box' => 15,
            'warehouse_id' => $this->thirdPartyWh->id,
            'warehouse_operation' => 'stock_out',
            'selected_balance_id' => $merchBal->id,
        ]],
    ])->assertStatus(201);

    $shippingId = $createRes->json('shipping.id');
    expect((float) $merchBal->fresh()->remaining_weight)->toBe(700.0);

    // Reject spare_parts on store
    $this->postJson('/api/shipping', [
        'date' => $today,
        'shipping_category_id' => $this->shipCat->id,
        'client_id' => $this->client->id,
        'details' => [[
            'detail_shipping_category_id' => $this->detailShipCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 100,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_out',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // Reject spare_parts on update and keep original 700kg balance intact
    $this->putJson("/api/shipping/{$shippingId}", [
        'date' => $today,
        'shipping_category_id' => $this->shipCat->id,
        'client_id' => $this->client->id,
        'details' => [[
            'detail_shipping_category_id' => $this->detailShipCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 300,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_out',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    expect((float) $merchBal->fresh()->remaining_weight)->toBe(700.0)
        ->and(Shipping::count())->toBe(1);
});

test('InventoryController guards store, update, previewReset, and resetWarehouseStock against spare_parts warehouses', function () {
    $today = now()->format('Y-m-d');

    // Valid inventory store on company warehouse
    $createRes = $this->postJson('/api/inventory', [
        'date' => $today,
        'details' => [[
            'detail_inventory_category_id' => $this->detailInvCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 350,
            'unit_price' => 10,
            'total_price' => 3500,
            'warehouse_id' => $this->companyWh->id,
            'warehouse_operation' => 'stock_in',
            'nbr_box' => 18,
        ]],
    ])->assertStatus(201);

    $invId = $createRes->json('inventory.id');
    expect((float) WarehouseBalance::where('warehouse_id', $this->companyWh->id)->sum('remaining_weight'))->toBe(350.0);

    // Reject spare_parts on inventory store & update
    $this->postJson('/api/inventory', [
        'date' => $today,
        'details' => [[
            'detail_inventory_category_id' => $this->detailInvCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 100,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    $this->putJson("/api/inventory/{$invId}", [
        'date' => $today,
        'details' => [[
            'detail_inventory_category_id' => $this->detailInvCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 350,
            'warehouse_id' => $this->spareWh->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // previewReset: rejects spare_parts with 422, accepts merchandise
    $this->getJson("/api/inventory/preview-reset?warehouse_ids[]={$this->spareWh->id}&date={$today}")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['warehouse_ids.0']);

    $this->getJson("/api/inventory/preview-reset?warehouse_ids[]={$this->companyWh->id}&date={$today}")
        ->assertOk()
        ->assertJsonPath('warehouses.0.warehouse_id', $this->companyWh->id);

    // resetWarehouseStock: rejects spare_parts with 422 without creating WarehouseStockReset
    $this->postJson('/api/inventory/reset-stock', [
        'warehouse_ids' => [$this->spareWh->id],
        'date' => $today,
        'reason' => 'Should be blocked',
    ])->assertStatus(422)->assertJsonValidationErrors(['warehouse_ids.0']);

    expect(WarehouseStockReset::count())->toBe(0);

    // resetWarehouseStock: succeeds for merchandise warehouse
    $this->postJson('/api/inventory/reset-stock', [
        'warehouse_ids' => [$this->companyWh->id],
        'date' => $today,
        'reason' => 'Valid merchandise checkpoint',
    ])->assertStatus(201)
        ->assertJsonPath('warehouses_count', 1);

    expect(WarehouseStockReset::where('warehouse_id', $this->companyWh->id)->count())->toBe(1)
        ->and((float) WarehouseBalance::where('warehouse_id', $this->companyWh->id)->sum('remaining_weight'))->toBe(0.0);
});

test('WarehouseTransferController accepts merchandise transfers and rejects spare_parts as source or destination on store and update', function () {
    $today = now()->format('Y-m-d');

    $srcBal = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'reception_tracking_number' => 'LOT-TR-1',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->format('Y-m-d'),
        'total_weight' => 800,
        'remaining_weight' => 800,
        'package_count' => 40,
        'unit_price' => 12,
        'total_price' => 9600,
        'source_type' => 'DetailCharge',
        'source_id' => 9920,
        'is_finished' => false,
    ]);

    // Valid transfer between companyWh and thirdPartyWh
    $createRes = $this->postJson('/api/warehouse-transfer', [
        'date' => $today,
        'details' => [[
            'warehouse_transfer_category_id' => $this->transferCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 200,
            'source_warehouse_id' => $this->companyWh->id,
            'source_tracking_number' => 'LOT-TR-1',
            'destination_warehouse_id' => $this->thirdPartyWh->id,
            'nbr_box' => 10,
        ]],
    ])->assertStatus(201);

    $transferId = $createRes->json('warehouse_transfer.id');
    expect((float) $srcBal->fresh()->remaining_weight)->toBe(600.0)
        ->and((float) WarehouseBalance::where('warehouse_id', $this->thirdPartyWh->id)->sum('remaining_weight'))->toBe(200.0);

    // Reject spare_parts as destination on store
    $this->postJson('/api/warehouse-transfer', [
        'date' => $today,
        'details' => [[
            'warehouse_transfer_category_id' => $this->transferCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 100,
            'source_warehouse_id' => $this->companyWh->id,
            'destination_warehouse_id' => $this->spareWh->id,
            'nbr_box' => 5,
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.destination_warehouse_id']);

    // Reject spare_parts as source on store
    $this->postJson('/api/warehouse-transfer', [
        'date' => $today,
        'details' => [[
            'warehouse_transfer_category_id' => $this->transferCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 100,
            'source_warehouse_id' => $this->spareWh->id,
            'destination_warehouse_id' => $this->thirdPartyWh->id,
            'nbr_box' => 5,
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.source_warehouse_id']);

    // Reject spare_parts on update and verify existing transfer balances untouched
    $this->putJson("/api/warehouse-transfer/{$transferId}", [
        'date' => $today,
        'details' => [[
            'warehouse_transfer_category_id' => $this->transferCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fish->id,
            'weight' => 200,
            'source_warehouse_id' => $this->companyWh->id,
            'destination_warehouse_id' => $this->spareWh->id,
            'nbr_box' => 10,
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.destination_warehouse_id']);

    expect((float) $srcBal->fresh()->remaining_weight)->toBe(600.0)
        ->and(WarehouseBalance::where('warehouse_id', $this->spareWh->id)->count())->toBe(0);
});

test('BulkRecordUpdateService accepts merchandise warehouses and rejects spare_parts on update_matching, detail_updates, add_line, and selected_balance_id', function () {
    $today = now()->format('Y-m-d');

    $charge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 300,
        'total_price' => 3000,
    ]);
    $dc = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 300,
        'unit_price' => 10,
        'total_price' => 3000,
        'warehouse_id' => $this->companyWh->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $chargeBal = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'warehouse_operation' => 'stock_in',
        'date' => $today,
        'total_weight' => 300,
        'remaining_weight' => 300,
        'unit_price' => 10,
        'total_price' => 3000,
        'source_type' => 'DetailCharge',
        'source_id' => $dc->id,
        'is_finished' => false,
    ]);

    $prod = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCat->id,
        'total_weight' => 200,
        'total_price' => 2400,
    ]);
    $dp = DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $this->detailProdCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 200,
        'unit_price' => 12,
        'total_price' => 2400,
        'warehouse_id' => $this->companyWh->id,
        'warehouse_operation' => 'stock_in',
    ]);

    $ship = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCat->id,
        'client_id' => $this->client->id,
        'total_weight' => 100,
        'total_price' => 1500,
    ]);
    $ds = DetailShipping::create([
        'shipping_id' => $ship->id,
        'detail_shipping_category_id' => $this->detailShipCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 100,
        'unit_price' => 15,
        'total_price' => 1500,
        'warehouse_id' => $this->companyWh->id,
        'warehouse_operation' => 'stock_out',
    ]);

    $straySpareBal = WarehouseBalance::create([
        'warehouse_id' => $this->spareWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'warehouse_operation' => 'stock_in',
        'date' => $today,
        'total_weight' => 100,
        'remaining_weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'source_type' => 'DetailCharge',
        'source_id' => 9998,
        'is_finished' => false,
    ]);

    // 1. Reject spare_parts in Charge update_matching
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'updates' => ['warehouse_id' => $this->spareWh->id],
        ],
    ])->assertStatus(422);

    // 2. Reject spare_parts in Production detail_updates.*.updates
    $this->postJson('/api/productions/bulk-update', [
        'ids' => [$prod->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_updates' => [[
                'id' => $dp->id,
                'updates' => ['warehouse_id' => $this->spareWh->id],
            ]],
        ],
    ])->assertStatus(422);

    // 3. Reject spare_parts in Shipping add_line
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$ship->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_shipping_category_id' => $this->detailShipCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fish->id,
                'weight' => 50,
                'unit_price' => 15,
                'warehouse_id' => $this->spareWh->id,
                'warehouse_operation' => 'stock_out',
            ],
        ],
    ])->assertStatus(422);

    // 4. Reject selected_balance_id pointing to spare_parts warehouse balance
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$ship->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_updates' => [[
                'id' => $ds->id,
                'updates' => ['selected_balance_id' => $straySpareBal->id],
            ]],
        ],
    ])->assertStatus(422);

    expect((int) $dc->fresh()->warehouse_id)->toBe($this->companyWh->id)
        ->and((int) $dp->fresh()->warehouse_id)->toBe($this->companyWh->id)
        ->and((int) $ds->fresh()->warehouse_id)->toBe($this->companyWh->id)
        ->and((float) $chargeBal->fresh()->remaining_weight)->toBe(300.0);

    // 5. Valid merchandise bulk update succeeds
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'updates' => ['warehouse_id' => $this->thirdPartyWh->id],
        ],
    ])->assertOk();

    expect((int) $dc->fresh()->warehouse_id)->toBe($this->thirdPartyWh->id)
        ->and(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $dc->id)->value('warehouse_id'))
        ->toBe($this->thirdPartyWh->id);
});

test('SparePartController accepts spare_parts warehouse and rejects company or third_party warehouses on store and update', function () {
    // Reject company & third_party on store
    $this->postJson('/api/spare-parts', [
        'name' => 'Joint Blocked Company',
        'spare_part_category_id' => $this->spareCat->id,
        'warehouse_id' => $this->companyWh->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['warehouse_id']);

    $this->postJson('/api/spare-parts', [
        'name' => 'Joint Blocked Client',
        'spare_part_category_id' => $this->spareCat->id,
        'warehouse_id' => $this->thirdPartyWh->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['warehouse_id']);

    // Accept spare_parts warehouse on store
    $createRes = $this->postJson('/api/spare-parts', [
        'name' => 'Filtre Valide Magasin',
        'spare_part_category_id' => $this->spareCat->id,
        'warehouse_id' => $this->spareWh->id,
        'current_stock' => 5,
        'unit_price' => 120,
    ])->assertStatus(201);

    $partId = $createRes->json('spare_part.id');
    expect((int) $createRes->json('spare_part.warehouse_id'))->toBe($this->spareWh->id);

    // Reject switching to company or third_party on update
    $this->putJson("/api/spare-parts/{$partId}", [
        'warehouse_id' => $this->companyWh->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['warehouse_id']);

    $this->putJson("/api/spare-parts/{$partId}", [
        'warehouse_id' => $this->thirdPartyWh->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['warehouse_id']);

    expect((int) SparePart::findOrFail($partId)->warehouse_id)->toBe($this->spareWh->id);
});

test('AiCrudExecutorService enforces warehouse scopes on details and spare_parts, supports 3-type warehouses CRUD, and AI prompts document all 3 stock types', function () {
    // 1. Insert spare_parts warehouse via AI CRUD (including alias normalization & clearing merchandise fields)
    $whInsertRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'warehouses',
        'data' => [
            'name' => 'Magasin AI MRO',
            'stock_type' => 'mro',
            'client_id' => $this->client->id,
            'has_sejour' => true,
            'allow_production_effect' => true,
            'operation_service_fee' => 99,
        ],
    ])->assertOk();

    $aiSpareWh = Warehouse::findOrFail($whInsertRes->json('affected_ids.0'));
    expect($aiSpareWh->stock_type)->toBe('spare_parts')
        ->and($aiSpareWh->client_id)->toBeNull()
        ->and($aiSpareWh->warehouse_type)->toBeNull()
        ->and($aiSpareWh->has_sejour)->toBeFalse()
        ->and($aiSpareWh->allow_production_effect)->toBeFalse()
        ->and((float) $aiSpareWh->operation_service_fee)->toBe(0.0);

    // Invalid stock_type on warehouses rejected with 422
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'warehouses',
        'data' => ['name' => 'Bad Type Wh', 'stock_type' => 'unknown_scope'],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    // 2. AI CRUD spare_parts.warehouse_id rejects merchandise warehouse and accepts spare_parts warehouse
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_parts',
        'data' => [
            'name' => 'AI Blocked Spare',
            'spare_part_category_id' => $this->spareCat->id,
            'warehouse_id' => $this->companyWh->id,
        ],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    $aiPartRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_parts',
        'data' => [
            'name' => 'AI Valid Spare',
            'spare_part_category_id' => $this->spareCat->id,
            'warehouse_id' => $aiSpareWh->id,
            'current_stock' => 3,
            'unit_price' => 50,
        ],
    ])->assertOk();

    $aiPartId = $aiPartRes->json('affected_ids.0');

    // Update spare_parts.warehouse_id to merchandise rejected with 422
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'spare_parts',
        'where' => ['id' => $aiPartId],
        'set' => ['warehouse_id' => $this->thirdPartyWh->id],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    // Updating warehouse with linked spare_parts SKU to company rejected with 422
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'warehouses',
        'where' => ['id' => $aiSpareWh->id],
        'set' => ['stock_type' => 'company'],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    // Empty company warehouse can cleanly switch to spare_parts via AI CRUD update
    $switchableWh = Warehouse::create([
        'name' => 'Convertible Empty Wh',
        'stock_type' => 'company',
        'has_sejour' => true,
        'allow_production_effect' => true,
    ]);
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'warehouses',
        'where' => ['id' => $switchableWh->id],
        'set' => ['stock_type' => 'spare_parts'],
    ])->assertOk()->assertJsonPath('affected_count', 1);
    $switchableWh->refresh();
    expect($switchableWh->stock_type)->toBe('spare_parts')
        ->and($switchableWh->has_sejour)->toBeFalse()
        ->and($switchableWh->allow_production_effect)->toBeFalse();

    // 3. AI CRUD rejects spare_parts warehouse across all 5 operational detail tables (insert & update)
    $charge = Charge::create(['date' => now()->format('Y-m-d'), 'charge_category_id' => $this->chargeCat->id]);
    $prod = Production::create(['date' => now()->format('Y-m-d'), 'production_category_id' => $this->prodCat->id]);
    $ship = Shipping::create(['date' => now()->format('Y-m-d'), 'shipping_category_id' => $this->shipCat->id]);
    $inv = Inventory::create(['date' => now()->format('Y-m-d')]);
    $tr = WarehouseTransfer::create(['date' => now()->format('Y-m-d')]);

    $detailCases = [
        'detail_charges' => [
            'fk' => 'charge_id',
            'parent_id' => $charge->id,
            'cat_fk' => 'detail_charge_category_id',
            'cat_id' => $this->detailChargeCat->id,
            'col' => 'warehouse_id',
        ],
        'detail_productions' => [
            'fk' => 'production_id',
            'parent_id' => $prod->id,
            'cat_fk' => 'detail_production_category_id',
            'cat_id' => $this->detailProdCat->id,
            'col' => 'warehouse_id',
        ],
        'detail_shippings' => [
            'fk' => 'shipping_id',
            'parent_id' => $ship->id,
            'cat_fk' => 'detail_shipping_category_id',
            'cat_id' => $this->detailShipCat->id,
            'col' => 'warehouse_id',
        ],
        'detail_inventories' => [
            'fk' => 'inventory_id',
            'parent_id' => $inv->id,
            'cat_fk' => 'detail_inventory_category_id',
            'cat_id' => $this->detailInvCat->id,
            'col' => 'warehouse_id',
        ],
    ];

    foreach ($detailCases as $tbl => $cfg) {
        $this->postJson('/api/ai/actions/execute', [
            'operation' => 'insert',
            'table' => $tbl,
            'data' => [
                $cfg['fk'] => $cfg['parent_id'],
                $cfg['cat_fk'] => $cfg['cat_id'],
                $cfg['col'] => $this->spareWh->id,
            ],
        ])->assertStatus(422)->assertJsonPath('ok', false);

        $okInsert = $this->postJson('/api/ai/actions/execute', [
            'operation' => 'insert',
            'table' => $tbl,
            'data' => [
                $cfg['fk'] => $cfg['parent_id'],
                $cfg['cat_fk'] => $cfg['cat_id'],
                $cfg['col'] => $this->companyWh->id,
            ],
        ])->assertOk();

        $rowId = $okInsert->json('affected_ids.0');

        $this->postJson('/api/ai/actions/execute', [
            'operation' => 'update',
            'table' => $tbl,
            'where' => ['id' => $rowId],
            'set' => [$cfg['col'] => $this->spareWh->id],
        ])->assertStatus(422)->assertJsonPath('ok', false);
    }

    // detail_warehouse_transfers: both source_warehouse_id and destination_warehouse_id guarded on insert & update
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'detail_warehouse_transfers',
        'data' => [
            'warehouse_transfer_id' => $tr->id,
            'warehouse_transfer_category_id' => $this->transferCat->id,
            'source_warehouse_id' => $this->spareWh->id,
            'destination_warehouse_id' => $this->thirdPartyWh->id,
        ],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'detail_warehouse_transfers',
        'data' => [
            'warehouse_transfer_id' => $tr->id,
            'warehouse_transfer_category_id' => $this->transferCat->id,
            'source_warehouse_id' => $this->companyWh->id,
            'destination_warehouse_id' => $this->spareWh->id,
        ],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    $okTrRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'detail_warehouse_transfers',
        'data' => [
            'warehouse_transfer_id' => $tr->id,
            'warehouse_transfer_category_id' => $this->transferCat->id,
            'source_warehouse_id' => $this->companyWh->id,
            'destination_warehouse_id' => $this->thirdPartyWh->id,
        ],
    ])->assertOk();

    $dwtId = $okTrRes->json('affected_ids.0');

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'detail_warehouse_transfers',
        'where' => ['id' => $dwtId],
        'set' => ['destination_warehouse_id' => $this->spareWh->id],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    // Converting companyWh (which now has operational details) to spare_parts via AI CRUD update is blocked with 422
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'warehouses',
        'where' => ['id' => $this->companyWh->id],
        'set' => ['stock_type' => 'spare_parts'],
    ])->assertStatus(422)->assertJsonPath('ok', false);

    // 4. SchemaInspector & PromptBuilder accurately document all 3 stock_type values for authorized users
    $inspector = app(ErpSchemaInspector::class);
    $promptBuilder = app(DakhlaFiscalPromptBuilder::class);

    $schemaPrompt = $inspector->buildSchemaPrompt($this->admin, ['warehouses']);
    expect($schemaPrompt)->toContain('company')
        ->and($schemaPrompt)->toContain('third_party')
        ->and($schemaPrompt)->toContain('spare_parts');

    $sysHeader = $promptBuilder->buildSystemContextHeader($this->admin);
    expect($sysHeader)->toContain('company')
        ->and($sysHeader)->toContain('third_party')
        ->and($sysHeader)->toContain('spare_parts');

    $crudPrompt = $promptBuilder->buildCrudExtractionPrompt($this->admin, 'Create a spare parts warehouse');
    expect($crudPrompt['system'])->toContain('company')
        ->and($crudPrompt['system'])->toContain('third_party')
        ->and($crudPrompt['system'])->toContain('spare_parts');

    // RBAC isolation preserved: role without warehouses.view or spare_parts.view does not leak spare_parts docs
    $restrictedRole = Role::create([
        'name' => 'ChargesOnlyGuard-' . uniqid(),
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view'],
    ]);
    $restrictedUser = User::factory()->create([
        'role_id' => $restrictedRole->id,
        'is_active' => true,
    ]);

    expect($inspector->buildSchemaPrompt($restrictedUser, ['warehouses', 'spare_parts']))->not->toContain('spare_parts')
        ->and($promptBuilder->buildSystemContextHeader($restrictedUser))->not->toContain('spare_parts');
});
