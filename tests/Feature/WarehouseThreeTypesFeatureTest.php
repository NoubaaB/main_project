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
use App\Models\FishTypeWap;
use App\Models\Inventory;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\SejourRate;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\StorageInvoice;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseCategory;
use App\Models\WarehouseTransfer;
use App\Rules\WarehouseStockScopeRule;
use App\Services\WarehouseValuationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);
    FishTypeWap::clearCachedRules();
    Cache::flush();

    $this->category = WarehouseCategory::create(['name' => 'Zone Technique & Froid']);
    $this->client = Client::create(['name' => 'Client Ocean SARL']);
    $this->supplier = Supplier::create(['name' => 'Armement Atlantique']);

    $this->family = FishFamily::create([
        'name_fr' => 'Pélagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $this->fish = FishType::create([
        'name_fr' => 'Sardine Congelée',
        'name_en' => 'Frozen Sardine',
        'name_es' => 'Sardina Congelada',
        'name_in_invoice' => 'SARDINE FROZEN',
        'fish_family_id' => $this->family->id,
    ]);

    $this->package20 = PackageType::create([
        'name_fr' => 'Carton 20kg',
        'name_en' => 'Carton 20kg',
        'name_es' => 'Caja 20kg',
        'size' => 20,
    ]);
});

test('warehouse model helpers, scopes, normalization, active sejour rate, and partner sync guard support 3 stock types', function () {
    expect(Warehouse::STOCK_TYPES)->toBe(['company', 'third_party', 'spare_parts']);
    expect(Warehouse::MERCHANDISE_STOCK_TYPES)->toBe(['company', 'third_party']);

    expect(Warehouse::normalizeStockType('company'))->toBe('company');
    expect(Warehouse::normalizeStockType('third_party'))->toBe('third_party');
    expect(Warehouse::normalizeStockType('client'))->toBe('third_party');
    expect(Warehouse::normalizeStockType('partner'))->toBe('third_party');
    expect(Warehouse::normalizeStockType('spare_parts'))->toBe('spare_parts');
    expect(Warehouse::normalizeStockType('spare_part'))->toBe('spare_parts');
    expect(Warehouse::normalizeStockType('spare'))->toBe('spare_parts');
    expect(Warehouse::normalizeStockType('mro'))->toBe('spare_parts');
    expect(Warehouse::normalizeStockType(null))->toBe('company');

    $companyWh = Warehouse::create([
        'name' => 'Chambre Propre',
        'stock_type' => 'company',
        'warehouse_type' => 'FishType',
        'has_sejour' => true,
    ]);
    $thirdPartyWh = Warehouse::create([
        'name' => 'Chambre Tiers',
        'stock_type' => 'third_party',
        'client_id' => $this->client->id,
        'has_sejour' => true,
    ]);
    $spareWh = Warehouse::create([
        'name' => 'Magasin Pièces MRO',
        'stock_type' => 'mro',
        'client_id' => $this->client->id,
        'supplier_id' => $this->supplier->id,
        'warehouse_type' => 'FishType',
        'has_sejour' => true,
        'operation_service_fee' => 25.50,
        'allow_production_effect' => true,
        'is_carton_source' => true,
    ]);

    expect($companyWh->isCompanyStock())->toBeTrue()
        ->and($companyWh->isMerchandiseStock())->toBeTrue()
        ->and($companyWh->isSparePartsStock())->toBeFalse();

    expect($thirdPartyWh->isThirdPartyStock())->toBeTrue()
        ->and($thirdPartyWh->isMerchandiseStock())->toBeTrue()
        ->and($thirdPartyWh->isSparePartsStock())->toBeFalse();

    expect($spareWh->stock_type)->toBe('spare_parts')
        ->and($spareWh->isSparePartsStock())->toBeTrue()
        ->and($spareWh->isMerchandiseStock())->toBeFalse()
        ->and($spareWh->isCompanyStock())->toBeFalse()
        ->and($spareWh->isThirdPartyStock())->toBeFalse()
        ->and($spareWh->client_id)->toBeNull()
        ->and($spareWh->supplier_id)->toBeNull()
        ->and($spareWh->warehouse_type)->toBeNull()
        ->and($spareWh->has_sejour)->toBeFalse()
        ->and((float) $spareWh->operation_service_fee)->toBe(0.0)
        ->and($spareWh->allow_production_effect)->toBeFalse()
        ->and($spareWh->is_carton_source)->toBeFalse();

    // Even if sejourRates are manually attached & loaded, getActiveSejourRateAttribute returns null for spare_parts
    SejourRate::create([
        'warehouse_id' => $spareWh->id,
        'start_date' => '2026-01-01',
        'end_date' => null,
        'daily_rate_per_kg' => 0.10,
        'service_unit_price' => 0.25,
        'weight_unit' => 1000,
    ]);
    $spareWh->setAttribute('has_sejour', true);
    $spareWh->load('sejourRates');
    expect($spareWh->active_sejour_rate)->toBeNull();

    // Eloquent scopes
    expect(Warehouse::company()->pluck('id')->all())->toBe([$companyWh->id]);
    expect(Warehouse::thirdParty()->pluck('id')->all())->toBe([$thirdPartyWh->id]);
    expect(Warehouse::spareParts()->pluck('id')->all())->toBe([$spareWh->id]);
    expect(Warehouse::merchandise()->orderBy('id')->pluck('id')->all())->toBe([$companyWh->id, $thirdPartyWh->id]);

    // Guard syncPartnerChambers against linking/converting a spare_parts warehouse
    expect(fn () => Warehouse::syncPartnerChambers($this->client, 'client', [
        'chambers' => [
            ['id' => $spareWh->id, 'name' => 'Attempted Hijack'],
        ],
    ]))->toThrow(ValidationException::class);

    $spareWh->refresh();
    expect($spareWh->stock_type)->toBe('spare_parts')
        ->and($spareWh->client_id)->toBeNull();
});

test('WarehouseStockScopeRule validates merchandise and spare_parts scopes and rejects deleted/mismatched warehouses', function () {
    $companyWh = Warehouse::create(['name' => 'Chambre Société Scope', 'stock_type' => 'company']);
    $thirdPartyWh = Warehouse::create(['name' => 'Chambre Client Scope', 'stock_type' => 'third_party', 'client_id' => $this->client->id]);
    $spareWh = Warehouse::create(['name' => 'Magasin PR Scope', 'stock_type' => 'spare_parts']);
    $deletedWh = Warehouse::create(['name' => 'Magasin Archivé', 'stock_type' => 'spare_parts']);
    $deletedWh->delete();

    // Merchandise scope allows company & third_party, rejects spare_parts & deleted
    expect(Validator::make(['warehouse_id' => $companyWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('merchandise')]])->passes())->toBeTrue();
    expect(Validator::make(['warehouse_id' => $thirdPartyWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('merchandise')]])->passes())->toBeTrue();
    expect(Validator::make(['warehouse_id' => $spareWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('merchandise')]])->fails())->toBeTrue();
    expect(Validator::make(['warehouse_id' => $deletedWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('merchandise')]])->fails())->toBeTrue();

    // Spare parts scope allows spare_parts, rejects company, third_party & deleted
    expect(Validator::make(['warehouse_id' => $spareWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('spare_parts')]])->passes())->toBeTrue();
    expect(Validator::make(['warehouse_id' => $companyWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('spare_parts')]])->fails())->toBeTrue();
    expect(Validator::make(['warehouse_id' => $thirdPartyWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('spare_parts')]])->fails())->toBeTrue();
    expect(Validator::make(['warehouse_id' => $deletedWh->id], ['warehouse_id' => [new WarehouseStockScopeRule('spare_parts')]])->fails())->toBeTrue();

    // Invalid scope throws InvalidArgumentException
    expect(fn () => new WarehouseStockScopeRule('invalid_scope'))->toThrow(\InvalidArgumentException::class);
});

test('WarehouseController CRUD supports all 3 stock types, index filtering, and normalizes spare_parts fields', function () {
    // Invalid stock_type is rejected with 422
    $this->postJson('/api/warehouses', [
        'name' => 'Bad Type',
        'stock_type' => 'unknown_type',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $companyRes = $this->postJson('/api/warehouses', [
        'name' => 'Chambre A Société',
        'stock_type' => 'company',
        'warehouse_category_id' => $this->category->id,
        'warehouse_type' => 'FishType',
    ]);
    $companyRes->assertStatus(201);
    $companyId = $companyRes->json('warehouse.id');

    $thirdRes = $this->postJson('/api/warehouses', [
        'name' => 'Chambre B Client',
        'stock_type' => 'third_party',
        'client_id' => $this->client->id,
        'warehouse_type' => 'FishType',
        'has_sejour' => true,
    ]);
    $thirdRes->assertStatus(201);
    $thirdId = $thirdRes->json('warehouse.id');

    $spareRes = $this->postJson('/api/warehouses', [
        'name' => 'Magasin Technique Central',
        'stock_type' => 'spare_parts',
        'warehouse_category_id' => $this->category->id,
        'client_id' => $this->client->id,
        'supplier_id' => $this->supplier->id,
        'warehouse_type' => 'FishType',
        'has_sejour' => true,
        'operation_service_fee' => 99.5,
        'allow_production_effect' => true,
        'is_carton_source' => true,
    ]);
    $spareRes->assertStatus(201);
    expect($spareRes->json('warehouse.stock_type'))->toBe('spare_parts')
        ->and($spareRes->json('warehouse.client_id'))->toBeNull()
        ->and($spareRes->json('warehouse.supplier_id'))->toBeNull()
        ->and($spareRes->json('warehouse.warehouse_type'))->toBeNull()
        ->and($spareRes->json('warehouse.has_sejour'))->toBeFalse()
        ->and((float) $spareRes->json('warehouse.operation_service_fee'))->toBe(0.0)
        ->and($spareRes->json('warehouse.allow_production_effect'))->toBeFalse()
        ->and($spareRes->json('warehouse.is_carton_source'))->toBeFalse()
        ->and($spareRes->json('summary_snackbar.model'))->toBe('Warehouse')
        ->and($spareRes->json('summary_snackbar.stock_type'))->toBe('spare_parts');
    $spareId = $spareRes->json('warehouse.id');

    // Index filtering: company, third_party, spare_parts, merchandise, all, omitted
    expect(collect($this->getJson('/api/warehouses?stock_type=company')->assertStatus(200)->json('warehouses'))->pluck('id')->all())
        ->toBe([$companyId]);
    expect(collect($this->getJson('/api/warehouses?stock_type=third_party')->assertStatus(200)->json('warehouses'))->pluck('id')->all())
        ->toBe([$thirdId]);
    expect(collect($this->getJson('/api/warehouses?stock_type=spare_parts')->assertStatus(200)->json('warehouses'))->pluck('id')->all())
        ->toBe([$spareId]);
    expect(collect($this->getJson('/api/warehouses?stock_type=merchandise')->assertStatus(200)->json('warehouses'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$companyId, $thirdId])->sort()->values()->all());
    expect(collect($this->getJson('/api/warehouses?stock_type=all')->assertStatus(200)->json('warehouses'))->pluck('id')->all())
        ->toHaveCount(3);
    expect(collect($this->getJson('/api/warehouses')->assertStatus(200)->json('warehouses'))->pluck('id')->all())
        ->toHaveCount(3);
});

test('WarehouseController update returns 422 when converting warehouses with existing operational records or linked spare parts', function () {
    // 1. Merchandise -> spare_parts blocked for every operational table
    $chargeCat = ChargeCategory::create(['name' => 'Cat C', 'is_allow_negative' => false]);
    $detailChargeCat = DetailChargeCategory::create(['name' => 'Det C', 'charge_category_id' => $chargeCat->id]);
    $charge = Charge::create(['date' => '2026-05-01', 'charge_category_id' => $chargeCat->id, 'supplier_id' => $this->supplier->id]);

    $whWithDetailCharge = Warehouse::create(['name' => 'WH DetailCharge', 'stock_type' => 'company']);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $detailChargeCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'warehouse_id' => $whWithDetailCharge->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $this->putJson("/api/warehouses/{$whWithDetailCharge->id}", [
        'name' => 'WH DetailCharge',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $prodCat = ProductionCategory::create(['name' => 'Cat P']);
    $detProdCat = DetailProductionCategory::create(['name' => 'Det P', 'production_category_id' => $prodCat->id]);
    $prod = Production::create(['date' => '2026-05-01', 'production_category_id' => $prodCat->id, 'supplier_id' => $this->supplier->id]);
    $whWithDetailProd = Warehouse::create(['name' => 'WH DetailProd', 'stock_type' => 'company']);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detProdCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'warehouse_id' => $whWithDetailProd->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $this->putJson("/api/warehouses/{$whWithDetailProd->id}", [
        'name' => 'WH DetailProd',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $shipCat = ShippingCategory::create(['name' => 'Cat S']);
    $detShipCat = DetailShippingCategory::create(['name' => 'Det S', 'shipping_category_id' => $shipCat->id]);
    $ship = Shipping::create(['date' => '2026-05-01', 'shipping_category_id' => $shipCat->id, 'client_id' => $this->client->id]);
    $whWithDetailShip = Warehouse::create(['name' => 'WH DetailShip', 'stock_type' => 'company']);
    DetailShipping::create([
        'shipping_id' => $ship->id,
        'detail_shipping_category_id' => $detShipCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 50,
        'unit_price' => 12,
        'total_price' => 600,
        'warehouse_id' => $whWithDetailShip->id,
        'warehouse_operation' => 'stock_out',
    ]);
    $this->putJson("/api/warehouses/{$whWithDetailShip->id}", [
        'name' => 'WH DetailShip',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $inv = Inventory::create(['date' => '2026-05-01', 'total_weight' => 100, 'total_price' => 1000]);
    $detInvCat = DetailInventoryCategory::create(['name' => 'Det I']);
    $whWithDetailInv = Warehouse::create(['name' => 'WH DetailInv', 'stock_type' => 'company']);
    DetailInventory::create([
        'inventory_id' => $inv->id,
        'detail_inventory_category_id' => $detInvCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'warehouse_id' => $whWithDetailInv->id,
        'warehouse_operation' => 'stock_in',
    ]);
    $this->putJson("/api/warehouses/{$whWithDetailInv->id}", [
        'name' => 'WH DetailInv',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $whTransferSrc = Warehouse::create(['name' => 'WH TransferSrc', 'stock_type' => 'company']);
    $whTransferDst = Warehouse::create(['name' => 'WH TransferDst', 'stock_type' => 'company']);
    $transfer = WarehouseTransfer::create(['date' => '2026-05-01']);
    DetailWarehouseTransfer::create([
        'warehouse_transfer_id' => $transfer->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'weight' => 50,
        'source_warehouse_id' => $whTransferSrc->id,
        'destination_warehouse_id' => $whTransferDst->id,
    ]);
    $this->putJson("/api/warehouses/{$whTransferSrc->id}", [
        'name' => 'WH TransferSrc',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');
    $this->putJson("/api/warehouses/{$whTransferDst->id}", [
        'name' => 'WH TransferDst',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $whWithBalance = Warehouse::create(['name' => 'WH Balance', 'stock_type' => 'company']);
    WarehouseBalance::create([
        'warehouse_id' => $whWithBalance->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'reception_tracking_number' => 'BAL-900',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-01',
        'total_weight' => 200,
        'remaining_weight' => 200,
        'package_count' => 10,
        'unit_price' => 10,
        'total_price' => 2000,
        'source_type' => 'DetailCharge',
        'source_id' => 900,
        'is_finished' => false,
    ]);
    $this->putJson("/api/warehouses/{$whWithBalance->id}", [
        'name' => 'WH Balance',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $whWithSejour = Warehouse::create(['name' => 'WH Sejour', 'stock_type' => 'third_party', 'client_id' => $this->client->id, 'has_sejour' => true]);
    SejourRate::create([
        'warehouse_id' => $whWithSejour->id,
        'start_date' => '2026-05-01',
        'daily_rate_per_kg' => 0.05,
        'service_unit_price' => 0.15,
        'weight_unit' => 1000,
    ]);
    $this->putJson("/api/warehouses/{$whWithSejour->id}", [
        'name' => 'WH Sejour',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $whWithStorageInv = Warehouse::create(['name' => 'WH StorageInv', 'stock_type' => 'third_party', 'client_id' => $this->client->id, 'has_sejour' => true]);
    StorageInvoice::create([
        'warehouse_id' => $whWithStorageInv->id,
        'invoice_number' => '05V001',
        'year' => 2026,
        'month' => 5,
        'total_stock_in_kg' => 100,
        'total_stock_out_kg' => 0,
        'manipulation_in_amount' => 10,
        'manipulation_out_amount' => 0,
        'sejour_amount' => 50,
        'total_amount' => 60,
        'service_unit_price' => 0.10,
        'daily_rate_per_kg' => 0.05,
        'weight_unit' => 1000,
        'status' => 'finalized',
    ]);
    $this->putJson("/api/warehouses/{$whWithStorageInv->id}", [
        'name' => 'WH StorageInv',
        'stock_type' => 'spare_parts',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    // Clean merchandise warehouse with NO records CAN convert to spare_parts and normalizes fields
    $cleanWh = Warehouse::create([
        'name' => 'Clean Convertible WH',
        'stock_type' => 'third_party',
        'client_id' => $this->client->id,
        'has_sejour' => true,
        'operation_service_fee' => 15,
        'allow_production_effect' => true,
        'is_carton_source' => true,
    ]);
    $convertedRes = $this->putJson("/api/warehouses/{$cleanWh->id}", [
        'name' => 'Clean Convertible WH',
        'stock_type' => 'spare_parts',
    ]);
    $convertedRes->assertStatus(200);
    expect($convertedRes->json('warehouse.stock_type'))->toBe('spare_parts')
        ->and($convertedRes->json('warehouse.client_id'))->toBeNull()
        ->and($convertedRes->json('warehouse.warehouse_type'))->toBeNull()
        ->and($convertedRes->json('warehouse.has_sejour'))->toBeFalse()
        ->and((float) $convertedRes->json('warehouse.operation_service_fee'))->toBe(0.0)
        ->and($convertedRes->json('warehouse.allow_production_effect'))->toBeFalse()
        ->and($convertedRes->json('warehouse.is_carton_source'))->toBeFalse();

    // 2. Spare parts warehouse with linked spare_parts SKU cannot convert to company/third_party
    $spareWithSku = Warehouse::create(['name' => 'Magasin Linked', 'stock_type' => 'spare_parts']);
    $part = SparePart::create([
        'name' => 'Joint SPI 45x60',
        'warehouse_id' => $spareWithSku->id,
        'current_stock' => 12,
    ]);

    $this->putJson("/api/warehouses/{$spareWithSku->id}", [
        'name' => 'Magasin Linked',
        'stock_type' => 'company',
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    $this->putJson("/api/warehouses/{$spareWithSku->id}", [
        'name' => 'Magasin Linked',
        'stock_type' => 'third_party',
        'client_id' => $this->client->id,
    ])->assertStatus(422)->assertJsonValidationErrors('stock_type');

    // Once linked spare part is deleted, conversion back to company succeeds & restores default FishType
    $part->delete();
    $backToCompany = $this->putJson("/api/warehouses/{$spareWithSku->id}", [
        'name' => 'Magasin Linked',
        'stock_type' => 'company',
    ]);
    $backToCompany->assertStatus(200);
    expect($backToCompany->json('warehouse.stock_type'))->toBe('company')
        ->and($backToCompany->json('warehouse.warehouse_type'))->toBe('FishType');
});

test('spare_parts warehouses are excluded from warehousesWithStock, recalculation, sejour rates, storage invoices, and FishTypeWap', function () {
    $companyWh = Warehouse::create([
        'name' => 'Chambre Congélation 1',
        'stock_type' => 'company',
        'has_sejour' => false,
    ]);
    $thirdPartyWh = Warehouse::create([
        'name' => 'Chambre Client 1',
        'stock_type' => 'third_party',
        'client_id' => $this->client->id,
        'has_sejour' => true,
    ]);
    $spareWh = Warehouse::create([
        'name' => 'Magasin Pièces 1',
        'stock_type' => 'spare_parts',
    ]);

    // Seed normal merchandise balance on companyWh
    WarehouseBalance::create([
        'warehouse_id' => $companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'reception_tracking_number' => 'MERCH-100',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-01',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 15.0,
        'total_price' => 15000,
        'source_type' => 'DetailCharge',
        'source_id' => 1,
        'is_finished' => false,
    ]);

    // Simulate a stray legacy balance row on spareWh directly via DB to test defensive exclusions
    DB::table('warehouse_balances')->insert([
        'warehouse_id' => $spareWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'reception_tracking_number' => 'STRAY-SPARE-999',
        'warehouse_operation' => 'stock_in',
        'date' => '2025-01-01', // very old -> would trigger FEFO alert if not excluded
        'total_weight' => 5000,
        'remaining_weight' => 5000,
        'package_count' => 250,
        'unit_price' => 99.0,
        'total_price' => 495000,
        'source_type' => 'DetailCharge',
        'source_id' => 999,
        'is_finished' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('warehouses')->where('id', $spareWh->id)->update(['total_weight' => 5000]);

    // 1. warehousesWithStock excludes spareWh across all filter modes
    $withStockIds = collect($this->getJson('/api/warehouses/with-stock')->assertStatus(200)->json('warehouses'))->pluck('id')->all();
    expect($withStockIds)->toBe([$companyWh->id])
        ->and($withStockIds)->not->toContain($spareWh->id);

    $withStockDatedIds = collect($this->getJson('/api/warehouses/with-stock?max_date=2026-12-31')->assertStatus(200)->json('warehouses'))->pluck('id')->all();
    expect($withStockDatedIds)->toBe([$companyWh->id]);

    expect($this->getJson('/api/warehouses/with-stock?stock_type=spare_parts')->assertStatus(200)->json('warehouses'))->toBe([]);

    // available-balances, articles, balances-for-transfer reject spare_parts with 422
    $this->getJson("/api/warehouses/available-balances?warehouse_id={$spareWh->id}")->assertStatus(422);
    $this->getJson("/api/warehouses/articles?warehouse_id={$spareWh->id}")->assertStatus(422);
    $this->getJson("/api/warehouses/balances-for-transfer?warehouse_id={$spareWh->id}&stockable_type=FishType&stockable_id={$this->fish->id}")->assertStatus(422);

    // 2. Recalculate: explicit spare_parts ID -> 422; recalculate-all skips spare_parts
    $this->postJson('/api/warehouses/recalculate/preview', ['warehouse_ids' => [$spareWh->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('warehouse_ids');
    $this->postJson('/api/warehouses/recalculate', ['warehouse_ids' => [$spareWh->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('warehouse_ids');

    $recalcAll = $this->postJson('/api/warehouses/recalculate/preview', []);
    $recalcAll->assertStatus(200);
    $recalcWhIds = collect($recalcAll->json('warehouses'))->pluck('warehouse_id')->all();
    expect($recalcWhIds)->not->toContain($spareWh->id)
        ->and($recalcWhIds)->toContain($companyWh->id, $thirdPartyWh->id);

    // 3. Sejour rates creation & updates reject spare_parts with 422
    $this->postJson("/api/warehouses/{$spareWh->id}/sejour-rates", [
        'start_date' => '2026-05-01',
        'daily_rate_per_kg' => 0.05,
        'service_unit_price' => 0.15,
    ])->assertStatus(422)->assertJsonValidationErrors('warehouse_id');

    $validRateRes = $this->postJson("/api/warehouses/{$thirdPartyWh->id}/sejour-rates", [
        'start_date' => '2026-05-01',
        'daily_rate_per_kg' => 0.05,
        'service_unit_price' => 0.15,
    ])->assertStatus(201);
    $rateId = $validRateRes->json('rate.id');
    // Force an edge-case orphan rate onto spareWh and verify PUT rejects it too
    DB::table('sejour_rates')->where('id', $rateId)->update(['warehouse_id' => $spareWh->id]);
    $this->putJson("/api/warehouses/sejour-rates/{$rateId}", [
        'start_date' => '2026-05-01',
        'daily_rate_per_kg' => 0.08,
    ])->assertStatus(422)->assertJsonValidationErrors('warehouse_id');
    expect($this->getJson("/api/warehouses/{$spareWh->id}/sejour-rates")->assertStatus(200)->json('rates'))->toBe([]);

    // 4. Storage Invoices reject spare_parts with 422
    $this->getJson("/api/storage-invoices/preview?warehouse_id={$spareWh->id}&year=2026&month=5")
        ->assertStatus(422)
        ->assertJsonValidationErrors('warehouse_id');
    $this->postJson('/api/storage-invoices/generate', [
        'warehouse_id' => $spareWh->id,
        'year' => 2026,
        'month' => 5,
    ])->assertStatus(422)->assertJsonValidationErrors('warehouse_id');

    // 5. FishTypeWapController & FishTypeWap::getWapForFishType exclude spare_parts (no !== 'third_party' trap!)
    FishTypeWap::create([
        'fish_type_id' => $this->fish->id,
        'warehouse_id' => null, // Global company stock WAP rule
        'date_start' => '2026-01-01',
        'date_end' => null,
        'wap' => 22.00,
    ]);
    FishTypeWap::clearCachedRules();

    expect(FishTypeWap::getWapForFishType($this->fish->id, $companyWh->id, '2026-05-15'))->toBe(22.0)
        ->and(FishTypeWap::getWapForFishType($this->fish->id, $thirdPartyWh->id, '2026-05-15'))->toBeNull()
        ->and(FishTypeWap::getWapForFishType($this->fish->id, $spareWh->id, '2026-05-15'))->toBeNull();

    $this->postJson("/api/fish-types/{$this->fish->id}/waps", [
        'warehouse_id' => $spareWh->id,
        'date_start' => '2026-05-01',
        'wap' => 25.00,
    ])->assertStatus(422)->assertJsonValidationErrors('warehouse_id');
});

test('WarehouseValuationService, WarehouseController analytics, and GraphQL Resolver exclude spare_parts from all merchandise calculations', function () {
    $companyWh = Warehouse::create([
        'name' => 'Chambre Compagnie Eval',
        'stock_type' => 'company',
    ]);
    $spareWh = Warehouse::create([
        'name' => 'Magasin Pièces Eval',
        'stock_type' => 'spare_parts',
    ]);

    FishTypeWap::create([
        'fish_type_id' => $this->fish->id,
        'warehouse_id' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'wap' => 20.00,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'EVAL-C1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-10',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 15.0,
        'total_price' => 15000,
        'source_type' => 'DetailCharge',
        'source_id' => 1,
        'is_finished' => false,
    ]);

    // Stray balance row inside spare_parts warehouse (must be completely excluded)
    DB::table('warehouse_balances')->insert([
        'warehouse_id' => $spareWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fish->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'STRAY-EVAL-SPARE',
        'warehouse_operation' => 'stock_in',
        'date' => '2025-01-01',
        'total_weight' => 9000,
        'remaining_weight' => 9000,
        'package_count' => 450,
        'unit_price' => 50.0,
        'total_price' => 450000,
        'source_type' => 'DetailCharge',
        'source_id' => 2,
        'is_finished' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 1. WarehouseValuationService unit checks
    $valService = app(WarehouseValuationService::class);
    $meta = $valService->loadWarehousesMeta();
    expect(array_keys($meta))->toBe([$companyWh->id]);
    $filteredCollection = $valService->filterWarehouses(collect([$companyWh, $spareWh]), ['stock_regime' => 'all']);
    expect($filteredCollection->pluck('id')->all())->toBe([$companyWh->id]);

    $strayBalance = WarehouseBalance::where('warehouse_id', $spareWh->id)->first();
    $evalSpare = $valService->evaluateBalance(
        $strayBalance,
        $spareWh,
        '2026-05-15',
        'auto',
        $valService->loadWapRules(),
        $valService->loadSejourRatesByWarehouse()
    );
    expect($evalSpare['stock_type'])->toBe('spare_parts')
        ->and($evalSpare['is_company_stock'])->toBeFalse()
        ->and($evalSpare['is_merchandise_stock'])->toBeFalse()
        ->and($evalSpare['configured_wap'])->toBeNull()
        ->and($evalSpare['has_sejour'])->toBeFalse()
        ->and((float) $evalSpare['sejour_amount'])->toBe(0.0);

    // 2. REST merchandise endpoints: only 1000kg / 20000 MAD from companyWh
    $hierRes = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&valuation_mode=auto');
    $hierRes->assertStatus(200);
    expect((float) $hierRes->json('summary.total_weight'))->toBe(1000.0)
        ->and((float) $hierRes->json('summary.company_weight'))->toBe(1000.0)
        ->and((float) $hierRes->json('summary.third_party_weight'))->toBe(0.0)
        ->and((float) $hierRes->json('summary.total_valuation'))->toBe(20000.0)
        ->and($hierRes->json('summary.chambers_count'))->toBe(1)
        ->and(collect($hierRes->json('chambers'))->pluck('id')->all())->toBe([$companyWh->id])
        ->and($hierRes->json('fefo_alerts'))->toBe([]);

    // Filtering hierarchicalStock specifically by stock_type=spare_parts returns empty chambers & 0 emballages
    $hierSpareRes = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&stock_type=spare_parts');
    $hierSpareRes->assertStatus(200);
    expect($hierSpareRes->json('chambers'))->toBe([])
        ->and((float) $hierSpareRes->json('summary.total_weight'))->toBe(0.0)
        ->and($hierSpareRes->json('emballages'))->toBe([]);

    $chOverview = $this->getJson('/api/warehouses/chambers-overview?date=2026-05-15');
    $chOverview->assertStatus(200);
    expect(collect($chOverview->json('chambers'))->pluck('id')->all())->toBe([$companyWh->id]);

    $spOverview = $this->getJson('/api/warehouses/species-overview?date=2026-05-15');
    $spOverview->assertStatus(200);
    expect((float) $spOverview->json('species.0.total_weight'))->toBe(1000.0)
        ->and((float) $spOverview->json('species.0.third_party_weight'))->toBe(0.0);

    $lotRes = $this->getJson('/api/warehouses/stock-par-lot?date=2026-05-15&status=all');
    $lotRes->assertStatus(200);
    expect(collect($lotRes->json('lots'))->pluck('lot_number')->all())->toBe(['EVAL-C1']);

    $journalRes = $this->getJson('/api/warehouses/stock-movements-journal?date_from=2024-01-01&date_to=2026-12-31');
    $journalRes->assertStatus(200);
    expect((float) $journalRes->json('totals.total_in_weight'))->toBe(1000.0);

    $analyticsRes = $this->getJson('/api/warehouses/analytics?date_from=2024-01-01&date_to=2026-12-31');
    $analyticsRes->assertStatus(200);
    expect((float) $analyticsRes->json('summary.in_weight'))->toBe(1000.0);

    // chamberLots on spareWh returns 404
    $this->getJson("/api/warehouses/{$spareWh->id}/lots")->assertStatus(404);

    // 3. GraphQL queries & mutations
    $gqlMerch = $this->postJson('/api/graphql', [
        'query' => 'query {
            warehouses(stock_type: "merchandise") { id name stock_type }
            spareWarehouses: warehouses(stock_type: "spare_parts") { id name stock_type warehouse_type has_sejour }
            chambersOverview(date: "2026-05-15") { id name total_weight }
            hierarchicalStock(date: "2026-05-15") {
                summary { total_weight company_weight third_party_weight company_valuation }
                chambers { id name }
            }
        }',
    ]);
    $gqlMerch->assertStatus(200);
    expect($gqlMerch->json('errors'))->toBeNull()
        ->and(collect($gqlMerch->json('data.warehouses'))->pluck('id')->map(fn ($id) => (int) $id)->all())->toBe([$companyWh->id])
        ->and(collect($gqlMerch->json('data.spareWarehouses'))->pluck('id')->map(fn ($id) => (int) $id)->all())->toBe([$spareWh->id])
        ->and($gqlMerch->json('data.spareWarehouses.0.warehouse_type'))->toBeNull()
        ->and($gqlMerch->json('data.spareWarehouses.0.has_sejour'))->toBeFalse()
        ->and(collect($gqlMerch->json('data.chambersOverview'))->pluck('id')->map(fn ($id) => (int) $id)->all())->toBe([$companyWh->id])
        ->and((float) $gqlMerch->json('data.hierarchicalStock.summary.total_weight'))->toBe(1000.0)
        ->and((float) $gqlMerch->json('data.hierarchicalStock.summary.company_valuation'))->toBe(20000.0);

    // GraphQL createWarehouse with spare_parts normalizes fields cleanly
    $gqlCreateSpare = $this->postJson('/api/graphql', [
        'query' => 'mutation {
            createWarehouse(name: "GQL Spare Store", stock_type: "spare_parts", has_sejour: true, operation_service_fee: 40, warehouse_type: "FishType") {
                id name stock_type warehouse_type has_sejour operation_service_fee client_id supplier_id
            }
        }',
    ]);
    $gqlCreateSpare->assertStatus(200);
    expect($gqlCreateSpare->json('errors'))->toBeNull()
        ->and($gqlCreateSpare->json('data.createWarehouse.stock_type'))->toBe('spare_parts')
        ->and($gqlCreateSpare->json('data.createWarehouse.warehouse_type'))->toBeNull()
        ->and($gqlCreateSpare->json('data.createWarehouse.has_sejour'))->toBeFalse()
        ->and((float) $gqlCreateSpare->json('data.createWarehouse.operation_service_fee'))->toBe(0.0);
});
