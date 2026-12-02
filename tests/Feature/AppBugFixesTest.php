<?php

use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\Corporal;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailInventoryCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\FortnightActivity;
use App\Models\GuanoType;
use App\Models\Inventory;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Section;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseTransferCategory;
use App\Models\Workforce;
use App\Services\ChargeCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);
    FishTypeWap::clearCachedRules();

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique Fix',
        'name_en' => 'Pelagic Fix',
        'name_es' => 'Pelagico Fix',
    ]);

    $this->freshFish = FishType::create([
        'name_fr' => 'Sardine Fraiche Fix',
        'name_en' => 'Fresh Sardine Fix',
        'name_es' => 'Sardina Fresca Fix',
        'name_in_invoice' => 'FRESH SARDINE FIX',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
    ]);

    $this->frozenFish = FishType::create([
        'name_fr' => 'Sardine Congelee Fix',
        'name_en' => 'Frozen Sardine Fix',
        'name_es' => 'Sardina Congelada Fix',
        'name_in_invoice' => 'FROZEN SARDINE FIX',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
    ]);

    $this->guano = GuanoType::create([
        'name_fr' => 'Farine Poisson Fix',
        'name_en' => 'Fish Meal Fix',
        'name_es' => 'Harina Pescado Fix',
        'name_in_invoice' => 'GUANO MEAL FIX',
    ]);

    $this->packageType = PackageType::create([
        'name_fr' => 'Cartons 20kg Standard',
        'name_en' => 'Cartons 20kg Standard',
        'name_es' => 'Cartones 20kg Standard',
        'name_in_invoice' => 'CARTON 20KG',
        'size' => 20,
    ]);
});

test('warehouse balance keeps package lots open across morph formats and falls back to historical valuation for guano and packages', function () {
    $wh = Warehouse::create([
        'name' => 'Magasin Emballages Fix',
        'warehouse_type' => 'PackageType',
        'is_carton_source' => true,
    ]);

    foreach (['PackageType', PackageType::class] as $idx => $morphType) {
        $pkgBalance = WarehouseBalance::create([
            'warehouse_id' => $wh->id,
            'stockable_type' => $morphType,
            'stockable_id' => $this->packageType->id,
            'reception_tracking_number' => "PKG-{$idx}",
            'warehouse_operation' => 'stock_in',
            'date' => now()->subDays(3)->format('Y-m-d'),
            'total_weight' => 0,
            'remaining_weight' => 0,
            'package_count' => 100,
            'unit_price' => 5.5,
            'total_price' => 550.0,
            'source_type' => 'DetailCharge',
            'source_id' => 100 + $idx,
            'is_finished' => true,
        ]);

        $pkgBalance->recalculateRemaining();
        $pkgBalance->refresh();

        expect($pkgBalance->is_finished)->toBeFalse();
        expect((float) $pkgBalance->wap)->toBe(5.5);
        expect((float) $pkgBalance->effective_total_price)->toBe(550.0);

        WarehouseBalanceOperation::create([
            'warehouse_balance_id' => $pkgBalance->id,
            'warehouse_operation' => 'stock_out',
            'date' => now()->format('Y-m-d'),
            'weight' => 0,
            'package_count' => 40,
            'source_type' => 'DetailProduction',
            'source_id' => 200 + $idx,
        ]);

        $pkgBalance->recalculateRemaining();
        $pkgBalance->refresh();

        expect($pkgBalance->is_finished)->toBeFalse();
        expect((float) $pkgBalance->effective_total_price)->toBe(330.0);

        WarehouseBalanceOperation::create([
            'warehouse_balance_id' => $pkgBalance->id,
            'warehouse_operation' => 'stock_out',
            'date' => now()->format('Y-m-d'),
            'weight' => 0,
            'package_count' => 60,
            'source_type' => 'DetailProduction',
            'source_id' => 300 + $idx,
        ]);

        $pkgBalance->recalculateRemaining();
        $pkgBalance->refresh();

        expect($pkgBalance->is_finished)->toBeTrue();
        expect((float) $pkgBalance->effective_total_price)->toBe(0.0);
    }

    $guanoWh = Warehouse::create(['name' => 'Silo Guano Fix']);
    $guanoBalance = WarehouseBalance::create([
        'warehouse_id' => $guanoWh->id,
        'stockable_type' => GuanoType::class,
        'stockable_id' => $this->guano->id,
        'reception_tracking_number' => 'GUANO-01',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->format('Y-m-d'),
        'total_weight' => 1000,
        'remaining_weight' => 400,
        'package_count' => 10,
        'unit_price' => 3.5,
        'total_price' => 3500.0,
        'source_type' => 'DetailProduction',
        'source_id' => 901,
        'is_finished' => false,
    ]);

    expect((float) $guanoBalance->wap)->toBe(3.5);
    expect((float) $guanoBalance->effective_total_price)->toBe(1400.0);

    $resetRes = $this->getJson("/api/inventory/preview-reset?warehouse_ids[]={$guanoWh->id}");
    $resetRes->assertStatus(200);
    expect((float) $resetRes->json('grand_total_price'))->toBe(1400.0);
});

test('production propagates client_name and computes equilibrium across normalized morph types', function () {
    $supplier = Supplier::create(['name' => 'Fournisseur Test Eq']);
    $client = Client::create(['name' => 'Client Prestataire Atlas']);
    $chargeCat = ChargeCategory::create(['name' => 'Reception Test']);
    $dcCat = DetailChargeCategory::create(['name' => 'Frais', 'charge_category_id' => $chargeCat->id]);
    $prodCat = ProductionCategory::create(['name' => 'Production Prestation']);
    $dpCat = DetailProductionCategory::create(['name' => 'Sortie Finie', 'production_category_id' => $prodCat->id]);
    $whIn = Warehouse::create(['name' => 'Chambre Client Atlas', 'stock_type' => 'third_party', 'client_id' => $client->id]);
    $whRaw = Warehouse::create(['name' => 'Chambre Matiere Frais']);

    WarehouseBalance::create([
        'warehouse_id' => $whRaw->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->freshFish->id,
        'reception_tracking_number' => 'REC-EQ-1',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->format('Y-m-d'),
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 6.0,
        'total_price' => 6000,
        'source_type' => 'DetailCharge',
        'source_id' => 501,
        'is_finished' => false,
    ]);

    $charge = Charge::create([
        'date' => now()->subDays(2)->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 1000,
        'total_price' => 6000,
    ]);

    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $dcCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->freshFish->id,
        'weight' => 1000,
        'unit_price' => 6.0,
        'total_price' => 6000,
        'warehouse_id' => $whRaw->id,
        'warehouse_operation' => 'stock_in',
        'nbr_box' => 50,
    ]);

    $prodRes = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'charge_id' => $charge->id,
        'supplier_id' => $supplier->id,
        'client_id' => $client->id,
        'production_type' => 'standard',
        'reception_tracking_number' => ['REC-EQ-1'],
        'production_tracking_number' => ['PROD-EQ-1'],
        'details' => [
            [
                'detail_production_category_id' => $dpCat->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->freshFish->id,
                'weight' => 1000,
                'unit_price' => 6.0,
                'total_price' => 6000,
                'warehouse_id' => $whRaw->id,
                'warehouse_operation' => 'stock_out',
                'nbr_box' => 50,
            ],
            [
                'detail_production_category_id' => $dpCat->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->frozenFish->id,
                'weight' => 600,
                'unit_price' => 14.0,
                'total_price' => 8400,
                'warehouse_id' => $whIn->id,
                'warehouse_operation' => 'stock_in',
                'nbr_box' => 30,
            ],
            [
                'detail_production_category_id' => $dpCat->id,
                'stockable_type' => GuanoType::class,
                'stockable_id' => $this->guano->id,
                'weight' => 250,
                'unit_price' => 4.0,
                'total_price' => 1000,
                'warehouse_id' => $whIn->id,
                'warehouse_operation' => 'stock_in',
                'nbr_box' => 5,
            ],
        ],
    ]);

    $prodRes->assertStatus(201);
    $prod = Production::findOrFail($prodRes->json('production.id'));

    expect((float) $prod->fresh_reception_weight)->toBe(1000.0);
    expect((float) $prod->frozen_production_weight)->toBe(600.0);
    expect((float) $prod->guano_production_weight)->toBe(250.0);
    expect((float) $prod->equilibrium)->toBe(-150.0);
    expect($prod->equilibrium_status)->toBe('shortage');

    $inBalance = WarehouseBalance::where('warehouse_id', $whIn->id)->first();
    expect($inBalance)->not->toBeNull();
    expect($inBalance->client_name)->toBe('Client Prestataire Atlas');

    $outOp = WarehouseBalanceOperation::whereHas('warehouseBalance', fn ($q) => $q->where('warehouse_id', $whRaw->id))->first();
    expect($outOp)->not->toBeNull();
    expect($outOp->client_name)->toBe('Client Prestataire Atlas');
});

test('warehouse controller recalculation preserves open packages, avoids hardcoded 993 in hierarchical stock, and filters warehousesWithStock', function () {
    $client = Client::create(['name' => 'Client Stock Filter']);
    $supplier = Supplier::create(['name' => 'Supplier Stock Filter']);

    $embWh = Warehouse::create([
        'name' => 'Depot Cartons Dynamic',
        'warehouse_type' => 'PackageType',
        'is_carton_source' => true,
        'stock_type' => 'company',
    ]);

    $clientWh = Warehouse::create([
        'name' => 'Chambre Client 1',
        'warehouse_type' => 'FishType',
        'stock_type' => 'third_party',
        'client_id' => $client->id,
    ]);

    $supplierWh = Warehouse::create([
        'name' => 'Chambre Fournisseur 1',
        'warehouse_type' => 'FishType',
        'stock_type' => 'third_party',
        'supplier_id' => $supplier->id,
    ]);

    $pkgBal = WarehouseBalance::create([
        'warehouse_id' => $embWh->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'reception_tracking_number' => 'CARTON-01',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->format('Y-m-d'),
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 80,
        'unit_price' => 4.0,
        'total_price' => 320.0,
        'source_type' => 'DetailCharge',
        'source_id' => 701,
        'is_finished' => true,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $pkgBal->id,
        'warehouse_operation' => 'stock_out',
        'date' => now()->format('Y-m-d'),
        'weight' => 0,
        'package_count' => 30,
        'source_type' => 'DetailProduction',
        'source_id' => 702,
    ]);

    // Simulate legacy corrupted row mistakenly marked finished despite 50 open packages remaining
    DB::table('warehouse_balances')->where('id', $pkgBal->id)->update(['is_finished' => 1]);

    WarehouseBalance::create([
        'warehouse_id' => $clientWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->frozenFish->id,
        'reception_tracking_number' => 'CLI-101',
        'warehouse_operation' => 'stock_in',
        'date' => now()->format('Y-m-d'),
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 25,
        'unit_price' => 15.0,
        'total_price' => 7500.0,
        'source_type' => 'DetailProduction',
        'source_id' => 703,
        'is_finished' => false,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $supplierWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->frozenFish->id,
        'reception_tracking_number' => 'SUP-101',
        'warehouse_operation' => 'stock_in',
        'date' => now()->format('Y-m-d'),
        'total_weight' => 300,
        'remaining_weight' => 300,
        'package_count' => 15,
        'unit_price' => 12.0,
        'total_price' => 3600.0,
        'source_type' => 'DetailProduction',
        'source_id' => 704,
        'is_finished' => false,
    ]);

    $previewRes = $this->postJson('/api/warehouses/recalculate/preview', [
        'warehouse_ids' => [$embWh->id],
    ]);
    $previewRes->assertStatus(200);
    expect($previewRes->json('summary.balances_updated'))->toBeGreaterThanOrEqual(1);

    $execRes = $this->postJson('/api/warehouses/recalculate', [
        'warehouse_ids' => [$embWh->id],
    ]);
    $execRes->assertStatus(200);

    $pkgBal->refresh();
    expect($pkgBal->is_finished)->toBeFalse();

    $hierRes = $this->getJson('/api/warehouses/hierarchical-stock');
    $hierRes->assertStatus(200);

    $chamberIds = collect($hierRes->json('chambers'))->pluck('id')->all();
    expect($chamberIds)->not->toContain($embWh->id);

    $cartons = collect($hierRes->json('emballages'))->firstWhere('type', 'Cartons');
    expect((float) $cartons['total_quantity'])->toBe(50.0);

    $clientFilterRes = $this->getJson("/api/warehouses/with-stock?stock_type=third_party&client_id={$client->id}");
    $clientFilterRes->assertStatus(200);
    $filteredIds = collect($clientFilterRes->json('warehouses'))->pluck('id')->all();
    expect($filteredIds)->toBe([$clientWh->id]);
});

test('inventory controller tracking number uniqueness check and stock_out use inventory_tracking_number column', function () {
    $wh = Warehouse::create(['name' => 'Chambre Inventaire Fix']);
    DetailInventoryCategory::create(['name' => 'Ajustement Fix']);
    $cat = DetailInventoryCategory::first();

    WarehouseBalance::create([
        'warehouse_id' => $wh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->frozenFish->id,
        'reception_tracking_number' => 'INV-LOT-1',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->format('Y-m-d'),
        'total_weight' => 400,
        'remaining_weight' => 400,
        'package_count' => 20,
        'unit_price' => 10.0,
        'total_price' => 4000,
        'source_type' => 'DetailCharge',
        'source_id' => 801,
        'is_finished' => false,
    ]);

    $storeRes = $this->postJson('/api/inventory', [
        'date' => now()->format('Y-m-d'),
        'inventory_tracking_number' => ['INV-2026-FIX'],
        'details' => [
            [
                'detail_inventory_category_id' => $cat->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->frozenFish->id,
                'weight' => 150,
                'unit_price' => 10.0,
                'total_price' => 1500,
                'warehouse_id' => $wh->id,
                'warehouse_operation' => 'stock_out',
                'nbr_box' => 7,
            ],
        ],
    ]);
    $storeRes->assertStatus(201);

    $checkRes = $this->postJson('/api/inventory/check-tracking-number', [
        'tracking_number' => 'INV-2026-FIX',
    ]);
    $checkRes->assertStatus(200);
    expect($checkRes->json('exists'))->toBeTrue();

    $missRes = $this->postJson('/api/inventory/check-tracking-number', [
        'tracking_number' => 'INV-MISSING-999',
    ]);
    $missRes->assertStatus(200);
    expect($missRes->json('exists'))->toBeFalse();
});

test('warehouse transfer splits across multiple FIFO balances, handles packages only, and propagates client_name', function () {
    $client = Client::create(['name' => 'Client Transfer Dest']);
    $cat = WarehouseTransferCategory::create(['name' => 'Transfert Multi-Lots']);
    $srcWh = Warehouse::create(['name' => 'Chambre Source FIFO']);
    $dstWh = Warehouse::create([
        'name' => 'Chambre Dest Client',
        'stock_type' => 'third_party',
        'client_id' => $client->id,
    ]);

    $lot1 = WarehouseBalance::create([
        'warehouse_id' => $srcWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->frozenFish->id,
        'reception_tracking_number' => 'TR-LOT-1',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(5)->format('Y-m-d'),
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 40,
        'unit_price' => 10.0,
        'total_price' => 10000,
        'source_type' => 'DetailCharge',
        'source_id' => 911,
        'is_finished' => false,
    ]);

    $lot2 = WarehouseBalance::create([
        'warehouse_id' => $srcWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->frozenFish->id,
        'reception_tracking_number' => 'TR-LOT-2',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->format('Y-m-d'),
        'total_weight' => 1500,
        'remaining_weight' => 1500,
        'package_count' => 60,
        'unit_price' => 12.0,
        'total_price' => 18000,
        'source_type' => 'DetailCharge',
        'source_id' => 912,
        'is_finished' => false,
    ]);

    $pkgLot = WarehouseBalance::create([
        'warehouse_id' => $srcWh->id,
        'stockable_type' => PackageType::class,
        'stockable_id' => $this->packageType->id,
        'reception_tracking_number' => 'PKG-LOT-1',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(1)->format('Y-m-d'),
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 50,
        'unit_price' => 5.0,
        'total_price' => 250,
        'source_type' => 'DetailCharge',
        'source_id' => 913,
        'is_finished' => false,
    ]);

    $res = $this->postJson('/api/warehouse-transfer', [
        'date' => now()->format('Y-m-d'),
        'transfer_tracking_number' => ['TRF-MULTI-01'],
        'details' => [
            [
                'warehouse_transfer_category_id' => $cat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 1800,
                'nbr_box' => 72,
                'source_warehouse_id' => $srcWh->id,
                'destination_warehouse_id' => $dstWh->id,
            ],
            [
                'warehouse_transfer_category_id' => $cat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->packageType->id,
                'weight' => 0,
                'nbr_box' => 25,
                'source_warehouse_id' => $srcWh->id,
                'destination_warehouse_id' => $dstWh->id,
            ],
        ],
    ]);

    $res->assertStatus(201);

    $lot1->refresh();
    $lot2->refresh();
    $pkgLot->refresh();

    expect((float) $lot1->remaining_weight)->toBe(0.0);
    expect($lot1->is_finished)->toBeTrue();
    expect((float) $lot2->remaining_weight)->toBe(700.0);
    expect($lot2->is_finished)->toBeFalse();

    $outOpsLot1 = WarehouseBalanceOperation::where('warehouse_balance_id', $lot1->id)->first();
    $outOpsLot2 = WarehouseBalanceOperation::where('warehouse_balance_id', $lot2->id)->first();
    expect($outOpsLot1->client_name)->toBe('Client Transfer Dest');
    expect($outOpsLot2->client_name)->toBe('Client Transfer Dest');

    $pkgOp = WarehouseBalanceOperation::where('warehouse_balance_id', $pkgLot->id)->first();
    expect($pkgOp)->not->toBeNull();
    expect((float) $pkgOp->package_count)->toBe(25.0);
    expect($pkgLot->is_finished)->toBeFalse();

    $destFishBals = WarehouseBalance::where('warehouse_id', $dstWh->id)
        ->where('stockable_id', $this->frozenFish->id)
        ->orderBy('id')
        ->get();
    expect($destFishBals)->toHaveCount(2);
    expect((float) $destFishBals->sum('remaining_weight'))->toBe(1800.0);
    expect($destFishBals->every(fn ($b) => $b->client_name === 'Client Transfer Dest'))->toBeTrue();
});

test('charge calculation service syncs charge totals, tva, and linked warehouse balances', function () {
    $supplier = Supplier::create(['name' => 'Supplier TVA Sync']);
    $cat = ChargeCategory::create(['name' => 'Reception TVA Sync']);
    $dcCat = DetailChargeCategory::create(['name' => 'Achat Poisson', 'charge_category_id' => $cat->id]);
    $wh = Warehouse::create(['name' => 'Chambre TVA Sync']);

    $chargeRes = $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['CHG-TVA-01'],
        'tax_percentage' => 20,
        'details' => [
            [
                'detail_charge_category_id' => $dcCat->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->freshFish->id,
                'weight' => 100,
                'unit_price' => 10.0,
                'total_price' => 1000.0,
                'warehouse_id' => $wh->id,
                'warehouse_operation' => 'stock_in',
                'nbr_box' => 10,
            ],
        ],
    ]);
    $chargeRes->assertStatus(201);

    $charge = Charge::findOrFail($chargeRes->json('charge.id'));
    $detail = $charge->detailCharges()->first();
    $balance = WarehouseBalance::where('source_type', 'DetailCharge')
        ->where('source_id', $detail->id)
        ->first();

    // Simulate stale denormalized values on both Charge and WarehouseBalance
    $detail->update(['weight' => 120, 'unit_price' => 15.0, 'total_price' => 1800.0]);
    $charge->update(['tva_rate' => 20, 'tva_amount' => 0, 'total_ttc' => 0, 'total_price' => 500.0, 'total_weight' => 50.0]);
    $balance->update(['total_weight' => 50, 'remaining_weight' => 50, 'unit_price' => 1.0, 'total_price' => 50.0]);

    $service = new ChargeCalculationService();
    $service->recalculateSingle($charge->fresh());

    $charge->refresh();
    $balance->refresh();

    expect((float) $charge->total_weight)->toBe(120.0);
    expect((float) $charge->total_price)->toBe(1800.0);
    expect((float) $charge->tva_amount)->toBe(360.0);
    expect((float) $charge->total_ttc)->toBe(2160.0);

    expect((float) $balance->total_weight)->toBe(120.0);
    expect((float) $balance->remaining_weight)->toBe(120.0);
    expect((float) $balance->unit_price)->toBe(15.0);
    expect((float) $balance->total_price)->toBe(1800.0);
});

test('workforce breakdown, statistics, and fortnight graphql preserve cni and string fortnight_period Q1/Q2', function () {
    $section = Section::create(['name' => 'Section Filetage Fix', 'daily_price' => 120]);
    $corporal = Corporal::create(['full_name' => 'Caporal Hassan Fix', 'cni' => 'CP9988']);
    $workforce = Workforce::create([
        'full_name' => 'Ouvrier Karim Fix',
        'matricule' => 'MAT-CNI-01',
        'sex' => 'male',
        'cni' => 'AB123456',
        'daily_price' => 120,
    ]);

    FortnightActivity::create([
        'workforce_id' => $workforce->id,
        'date' => '2026-06-05',
        'fortnight_period' => 'Q1',
        'section_id' => $section->id,
        'corporal_id' => $corporal->id,
        'price' => 120,
        'is_fixed_price' => false,
    ]);

    $breakdownRes = $this->getJson('/api/fortnight-activities/breakdown?year=2026&month=6');
    $breakdownRes->assertStatus(200);
    expect($breakdownRes->json('workforces.0.cni'))->toBe('AB123456');
    expect($breakdownRes->json('workforces.0.cin'))->toBe('AB123456');
    expect($breakdownRes->json('sections.0.workforces.0.cni'))->toBe('AB123456');
    expect($breakdownRes->json('corporals.0.workforces.0.cni'))->toBe('AB123456');

    $statsRes = $this->getJson('/api/fortnight-activities/statistics?date_start=2026-06-01&date_end=2026-06-30');
    $statsRes->assertStatus(200);
    expect($statsRes->json('workforces.0.cni'))->toBe('AB123456');
    expect($statsRes->json('workforces.0.cin'))->toBe('AB123456');

    $gqlList = $this->postJson('/api/graphql', [
        'query' => 'query($year: Int!, $month: Int!, $fp: String, $ds: String!, $de: String!, $wfIds: [Int]) {
            fortnightActivities(year: $year, month: $month, workforce_ids: $wfIds, fortnight_period: $fp) {
                id fortnight_period workforce { id cni }
            }
            workforceStatistics(date_start: $ds, date_end: $de) {
                workforces { id cni cin }
            }
            fortnightBreakdown(year: $year, month: $month) {
                workforces { id cni cin }
                sections { workforces { id cni cin } }
            }
        }',
        'variables' => ['year' => 2026, 'month' => 6, 'fp' => 'Q1', 'ds' => '2026-06-01', 'de' => '2026-06-30', 'wfIds' => [$workforce->id]],
    ]);
    $gqlList->assertStatus(200);
    expect($gqlList->json('errors'))->toBeNull();
    expect($gqlList->json('data.fortnightActivities.0.fortnight_period'))->toBe('Q1');
    expect($gqlList->json('data.workforceStatistics.workforces.0.cni'))->toBe('AB123456');
    expect($gqlList->json('data.fortnightBreakdown.workforces.0.cni'))->toBe('AB123456');
    expect($gqlList->json('data.fortnightBreakdown.sections.0.workforces.0.cni'))->toBe('AB123456');

    $gqlCreate = $this->postJson('/api/graphql', [
        'query' => 'mutation($wf: Int!, $date: String!, $price: Float!, $sec: Int, $fp: String) {
            createFortnightActivity(workforce_id: $wf, date: $date, price: $price, section_id: $sec, is_fixed_price: true, fortnight_period: $fp) {
                activity { id fortnight_period }
            }
        }',
        'variables' => [
            'wf' => $workforce->id,
            'date' => '2026-06-18',
            'price' => 130.0,
            'sec' => $section->id,
            'fp' => 'Q2',
        ],
    ]);
    $gqlCreate->assertStatus(200);
    expect($gqlCreate->json('errors'))->toBeNull();
    expect($gqlCreate->json('data.createFortnightActivity.activity.fortnight_period'))->toBe('Q2');

    $createdId = $gqlCreate->json('data.createFortnightActivity.activity.id');
    $gqlUpdate = $this->postJson('/api/graphql', [
        'query' => 'mutation($id: ID!, $fp: String) {
            updateFortnightActivity(id: $id, fortnight_period: $fp) {
                activity { id fortnight_period }
            }
        }',
        'variables' => ['id' => (string) $createdId, 'fp' => 'Q1'],
    ]);
    $gqlUpdate->assertStatus(200);
    expect($gqlUpdate->json('errors'))->toBeNull();
    expect($gqlUpdate->json('data.updateFortnightActivity.activity.fortnight_period'))->toBe('Q1');
});

test('graphql clientInvoices returns article_description, stockable fields, shipping totals, and detail_productions without schema errors', function () {
    $client = Client::create(['name' => 'Client GraphQL Facture']);
    $shipCat = ShippingCategory::create(['name' => 'Export Conteneur']);
    $dsCat = DetailShippingCategory::create(['name' => 'Palette Poisson', 'shipping_category_id' => $shipCat->id]);
    $wh = Warehouse::create(['name' => 'Chambre Export GQL']);

    $invoice = ClientInvoice::create([
        'date' => '2026-06-10',
        'type_invoice' => 'export',
        'tracking_numbers' => ['INV-CLI-GQL-01'],
        'client_id' => $client->id,
        'total_price' => 12000,
        'total_weight' => 800,
    ]);

    $shipping = Shipping::create([
        'date' => '2026-06-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'invoice_id' => $invoice->id,
        'shipping_tracking_number' => ['EXP-GQL-01'],
        'total_weight' => 800,
        'total_price' => 12000,
    ]);

    DetailShipping::create([
        'shipping_id' => $shipping->id,
        'detail_shipping_category_id' => $dsCat->id,
        'article_description' => 'Sardine export carton 20kg',
        'stockable_type' => FishType::class,
        'stockable_id' => $this->frozenFish->id,
        'warehouse_id' => $wh->id,
        'warehouse_operation' => 'stock_out',
        'weight' => 800,
        'unit_price' => 15.0,
        'total_price' => 12000,
    ]);

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => 'query {
            clientInvoices {
                id
                shippings {
                    id
                    shipping_tracking_number
                    total_weight
                    total_price
                    detail_shippings {
                        id
                        article_description
                        stockable_type
                        stockable_id
                        stockable { id name name_fr name_en name_es name_in_invoice type }
                        weight
                        unit_price
                        total_price
                    }
                }
                productions {
                    id
                    detail_productions {
                        id
                        article_description
                        stockable_type
                        stockable_id
                        stockable { id name name_in_invoice }
                    }
                }
            }
        }',
    ]);

    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();
    expect($gqlRes->json('data.clientInvoices.0.shippings.0.total_weight'))->toBe(800);
    expect($gqlRes->json('data.clientInvoices.0.shippings.0.detail_shippings.0.article_description'))
        ->toBe('Sardine export carton 20kg');
    expect($gqlRes->json('data.clientInvoices.0.shippings.0.detail_shippings.0.stockable.name_in_invoice'))
        ->toBe('FROZEN SARDINE FIX');
});
