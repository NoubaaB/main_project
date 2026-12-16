<?php

use App\Models\Client;
use App\Models\DetailInventory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\GuanoType;
use App\Models\Inventory;
use App\Models\PackageType;
use App\Models\Role;
use App\Models\SejourRate;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseCategory;
use App\Models\WarehouseStockReset;
use App\Observers\ModelChangeObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
    FishTypeWap::clearCachedRules();

    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);

    $this->category = WarehouseCategory::create(['name' => 'Zone Froid Hub']);

    $this->companyWh = Warehouse::create([
        'name' => 'CH Company 1',
        'warehouse_category_id' => $this->category->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
        'is_carton_source' => false,
    ]);

    $this->clientA = Client::create(['name' => 'Atlantique Custody SA']);
    $this->clientB = Client::create(['name' => 'Mer Sud Partner']);

    $this->clientWh = Warehouse::create([
        'name' => 'CH Client Atlantique',
        'warehouse_category_id' => $this->category->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'third_party',
        'client_id' => $this->clientA->id,
        'has_sejour' => true,
        'is_carton_source' => false,
    ]);

    $this->clientWhB = Warehouse::create([
        'name' => 'CH Client Mer Sud',
        'warehouse_category_id' => $this->category->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'third_party',
        'client_id' => $this->clientB->id,
        'has_sejour' => false,
        'is_carton_source' => false,
    ]);

    $this->packagingWh = Warehouse::create([
        'name' => 'Depot Emballage Central',
        'warehouse_category_id' => $this->category->id,
        'warehouse_type' => 'PackageType',
        'stock_type' => 'company',
        'is_carton_source' => true,
    ]);

    $this->packagingFlagWh = Warehouse::create([
        'name' => 'Annexe Cartons',
        'warehouse_category_id' => $this->category->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
        'is_carton_source' => true,
    ]);

    $this->spareWh = Warehouse::create([
        'name' => 'Magasin Pieces Detachees',
        'warehouse_category_id' => $this->category->id,
        'stock_type' => 'spare_parts',
    ]);

    $this->pelagic = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
    ]);

    $this->demersal = FishFamily::create([
        'name_fr' => 'Demersal',
        'name_en' => 'Demersal',
        'name_es' => 'Demersal',
    ]);

    $this->sardine = FishType::create([
        'name_fr' => 'Sardine Entiere',
        'name_en' => 'Whole Sardine',
        'name_es' => 'Sardina Entera',
        'name_in_invoice' => 'SARDINE',
        'fish_family_id' => $this->pelagic->id,
    ]);

    $this->octopus = FishType::create([
        'name_fr' => 'Poulpe Congele',
        'name_en' => 'Frozen Octopus',
        'name_es' => 'Pulpo Congelado',
        'name_in_invoice' => 'OCTOPUS',
        'fish_family_id' => $this->demersal->id,
    ]);

    $this->guano = GuanoType::create([
        'name_fr' => 'Farine de Poisson',
        'name_en' => 'Fishmeal',
        'name_es' => 'Harina de Pescado',
        'name_in_invoice' => 'FISHMEAL',
    ]);

    $this->carton20 = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'name_in_invoice' => 'CARTON 20KG',
        'size' => 20,
    ]);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

test('all 5 warehouse hub endpoints enforce warehouses.view permission', function () {
    $restrictedRole = Role::create([
        'name' => 'Limited Viewer',
        'is_super_admin' => false,
        'permissions' => ['charges.view'],
    ]);
    $restrictedUser = User::factory()->create([
        'role_id' => $restrictedRole->id,
        'is_active' => true,
    ]);

    $bal = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'LOT-PERM-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-01',
        'total_weight' => 100,
        'remaining_weight' => 100,
        'package_count' => 5,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    Sanctum::actingAs($restrictedUser);

    $this->getJson('/api/warehouses/hub/inventory-markers')->assertStatus(403);
    $this->getJson('/api/warehouses/hub/overview')->assertStatus(403);
    $this->getJson("/api/warehouses/hub/article-balances?stockable_type=FishType&stockable_id={$this->sardine->id}")->assertStatus(403);
    $this->getJson("/api/warehouses/hub/balance-timeline/{$bal->id}")->assertStatus(403);
    $this->getJson('/api/warehouses/hub/statistics')->assertStatus(403);
    $this->getJson("/api/warehouses/hub/article-wap-history?stockable_type=FishType&stockable_id={$this->sardine->id}")->assertStatus(403);
    $this->getJson('/api/warehouses/hub/wap-analytics/filters')->assertStatus(403);
    $this->getJson('/api/warehouses/hub/wap-analytics')->assertStatus(403);

    $permittedRole = Role::create([
        'name' => 'Warehouse Viewer',
        'is_super_admin' => false,
        'permissions' => ['warehouses.view'],
    ]);
    $permittedUser = User::factory()->create([
        'role_id' => $permittedRole->id,
        'is_active' => true,
    ]);

    Sanctum::actingAs($permittedUser);

    $this->getJson('/api/warehouses/hub/inventory-markers')->assertStatus(200);
    $this->getJson('/api/warehouses/hub/overview')->assertStatus(200);
    $this->getJson("/api/warehouses/hub/article-balances?stockable_type=FishType&stockable_id={$this->sardine->id}")->assertStatus(200);
    $this->getJson("/api/warehouses/hub/balance-timeline/{$bal->id}")->assertStatus(200);
    $this->getJson('/api/warehouses/hub/statistics')->assertStatus(200);
    $this->getJson("/api/warehouses/hub/article-wap-history?stockable_type=FishType&stockable_id={$this->sardine->id}")->assertStatus(200);
    $this->getJson('/api/warehouses/hub/wap-analytics/filters')->assertStatus(200);
    $this->getJson('/api/warehouses/hub/wap-analytics')->assertStatus(200);
});

test('overview enforces scope isolation, 4-tier hierarchy, category_counts before chip filter, and excludes spare_parts', function () {
    // Company stock: Sardine (Pelagic), Octopus (Demersal), Guano
    WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'COMP-SARD-01',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-01',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'package_type_id' => $this->carton20->id,
        'unit_price' => 12,
        'total_price' => 12000,
        'source_type' => 'DetailCharge',
        'source_id' => 10,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->octopus->id,
        'reception_tracking_number' => 'COMP-OCT-01',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-02',
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 25,
        'package_type_id' => $this->carton20->id,
        'unit_price' => 80,
        'total_price' => 40000,
        'source_type' => 'DetailProduction',
        'source_id' => 20,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guano->id,
        'reception_tracking_number' => 'COMP-GUANO-01',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-03',
        'total_weight' => 400,
        'remaining_weight' => 400,
        'package_count' => 10,
        'unit_price' => 5,
        'total_price' => 2000,
    ]);

    // Client stock (should NOT appear in company scope)
    WarehouseBalance::create([
        'warehouse_id' => $this->clientWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'CLIENT-SARD-01',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-01',
        'total_weight' => 3000,
        'remaining_weight' => 3000,
        'package_count' => 150,
        'unit_price' => 15,
        'total_price' => 45000,
    ]);

    // Packaging stock (Dual-UOM units)
    WarehouseBalance::create([
        'warehouse_id' => $this->packagingWh->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton20->id,
        'reception_tracking_number' => 'EMB-01',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-01',
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 1200,
        'unit_price' => 8.5,
        'total_price' => 10200,
    ]);

    // Spare parts warehouse rogue row (must be excluded everywhere)
    WarehouseBalance::create([
        'warehouse_id' => $this->spareWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'SPARE-LEAK',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-01',
        'total_weight' => 99999,
        'remaining_weight' => 99999,
        'package_count' => 10,
        'unit_price' => 100,
        'total_price' => 9999900,
    ]);

    // 1. Company scope overview
    $res = $this->getJson('/api/warehouses/hub/overview?scope=company');
    $res->assertStatus(200);
    $res->assertJson([
        'scope' => 'company',
        'unit' => 'Kg',
        'category_counts' => [
            'all' => 3,
            'FishType' => 2,
            'GuanoType' => 1,
            'PackageType' => 0,
        ],
    ]);

    $data = $res->json();
    expect((float) $data['kpis']['total_remaining_qty'])->toBe(1900.0);
    expect((float) $data['kpis']['total_valuation'])->toBe(54000.0);
    expect($data['kpis']['active_balances_count'])->toBe(3);
    expect($data['kpis']['active_chambers_count'])->toBe(1);

    $groupKeys = collect($data['groups'])->pluck('group_key')->all();
    expect($groupKeys)->toContain(
        "FishType:family:{$this->pelagic->id}",
        "FishType:family:{$this->demersal->id}",
        'GuanoType:all'
    );

    // 2. Filtering by article_category=GuanoType preserves category_counts across all categories
    $guanoRes = $this->getJson('/api/warehouses/hub/overview?scope=company&article_category=GuanoType');
    $guanoRes->assertStatus(200);
    $guanoData = $guanoRes->json();
    expect($guanoData['category_counts']['all'])->toBe(3);
    expect($guanoData['category_counts']['FishType'])->toBe(2);
    expect($guanoData['category_counts']['GuanoType'])->toBe(1);
    expect($guanoData['groups'])->toHaveCount(1);
    expect($guanoData['groups'][0]['group_key'])->toBe('GuanoType:all');
    expect((float) $guanoData['kpis']['total_remaining_qty'])->toBe(400.0);
});

test('packaging scope uses dual-UOM package_count in units and deducts out_packages cleanly', function () {
    $pkgBal = WarehouseBalance::create([
        'warehouse_id' => $this->packagingWh->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton20->id,
        'reception_tracking_number' => 'EMB-LOT-100',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-01',
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 500,
        'unit_price' => 10,
        'total_price' => 5000,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $pkgBal->id,
        'date' => '2026-12-05',
        'weight' => 0,
        'package_count' => 125,
        'unit_price' => 10,
        'total_price' => 1250,
        'source_type' => 'DetailProduction',
        'source_id' => 88,
        'client_name' => 'Ligne Production 1',
    ]);

    // Also seed a packaging balance in is_carton_source=true warehouse with warehouse_type='FishType'
    WarehouseBalance::create([
        'warehouse_id' => $this->packagingFlagWh->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton20->id,
        'reception_tracking_number' => 'EMB-LOT-200',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-02',
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 200,
        'unit_price' => 10,
        'total_price' => 2000,
    ]);

    $overview = $this->getJson('/api/warehouses/hub/overview?scope=packaging');
    $overview->assertStatus(200);
    $ov = $overview->json();
    expect($ov['scope'])->toBe('packaging');
    expect($ov['unit'])->toBe('units');
    expect((float) $ov['kpis']['total_stock_in_qty'])->toBe(700.0);
    expect((float) $ov['kpis']['total_stock_out_qty'])->toBe(125.0);
    expect((float) $ov['kpis']['total_remaining_qty'])->toBe(575.0);
    expect((float) $ov['kpis']['total_valuation'])->toBe(5750.0);
    expect($ov['groups'][0]['group_key'])->toBe('PackageType:all');
    expect($ov['groups'][0]['articles'][0]['unit'])->toBe('units');

    // Tier 3 article-balances
    $lotsRes = $this->getJson("/api/warehouses/hub/article-balances?scope=packaging&stockable_type=PackageType&stockable_id={$this->carton20->id}");
    $lotsRes->assertStatus(200);
    $lot = collect($lotsRes->json('balances'))->firstWhere('id', $pkgBal->id);
    expect($lot['unit'])->toBe('units');
    expect((float) $lot['initial_qty'])->toBe(500.0);
    expect((float) $lot['exited_qty'])->toBe(125.0);
    expect((float) $lot['remaining_qty'])->toBe(375.0);
    expect($lot['status'])->toBe('partially_out');

    // Tier 4 balance-timeline
    $tlRes = $this->getJson("/api/warehouses/hub/balance-timeline/{$pkgBal->id}");
    $tlRes->assertStatus(200);
    $tl = $tlRes->json();
    expect($tl['unit'])->toBe('units');
    expect((float) $tl['initial_qty'])->toBe(500.0);
    expect((float) $tl['remaining_qty'])->toBe(375.0);
    expect($tl['timeline'])->toHaveCount(2);
    expect($tl['timeline'][0]['direction'])->toBe('in');
    expect((float) $tl['timeline'][0]['running_qty'])->toBe(500.0);
    expect($tl['timeline'][1]['direction'])->toBe('out');
    expect((float) $tl['timeline'][1]['running_qty'])->toBe(375.0);
});

test('date range reconstruction, status filters, and balance timeline running balance work accurately', function () {
    $bal = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'LOT-HIST-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-20',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 10,
        'total_price' => 10000,
        'supplier_name' => 'Armement Nord',
        'source_type' => 'DetailCharge',
        'source_id' => 1,
    ]);

    // Outflow BEFORE range (2026-11-25): -200 Kg -> remaining = 800 Kg
    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal->id,
        'date' => '2026-11-25',
        'weight' => 200,
        'package_count' => 10,
        'unit_price' => 10,
        'total_price' => 2000,
        'source_type' => 'DetailShipping',
        'source_id' => 11,
        'client_name' => 'Client Nov',
    ]);

    // Outflow INSIDE range (2026-12-05): -300 Kg -> remaining as of 2026-12-10 = 500 Kg
    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal->id,
        'date' => '2026-12-05',
        'weight' => 300,
        'package_count' => 15,
        'unit_price' => 10,
        'total_price' => 3000,
        'source_type' => 'DetailShipping',
        'source_id' => 12,
        'client_name' => 'Client Dec 1',
    ]);

    // Outflow AFTER range (2026-12-20): -500 Kg -> depleted after range!
    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal->id,
        'date' => '2026-12-20',
        'weight' => 500,
        'package_count' => 25,
        'unit_price' => 10,
        'total_price' => 5000,
        'source_type' => 'DetailShipping',
        'source_id' => 13,
        'client_name' => 'Client Dec 2',
    ]);

    // Range [2026-12-01, 2026-12-10]: balance entered before range, so stock_in_qty = 0,
    // stock_out_qty = 300, remaining_qty as of 2026-12-10 = 500, status = partially_out!
    $ovRes = $this->getJson('/api/warehouses/hub/overview?scope=company&date_start=2026-12-01&date_end=2026-12-10&status=partially_out');
    $ovRes->assertStatus(200);
    $ov = $ovRes->json();
    expect((float) $ov['kpis']['total_stock_in_qty'])->toBe(0.0);
    expect((float) $ov['kpis']['total_stock_out_qty'])->toBe(300.0);
    expect((float) $ov['kpis']['total_remaining_qty'])->toBe(500.0);
    expect((float) $ov['kpis']['total_remaining_boxes'])->toBe(25.0);

    // By 2026-12-25, the balance is depleted
    $depRes = $this->getJson('/api/warehouses/hub/overview?scope=company&date_start=2026-12-01&date_end=2026-12-25&status=depleted');
    $depRes->assertStatus(200);
    expect($depRes->json('groups'))->toHaveCount(1);
    expect((float) $depRes->json('groups.0.articles.0.remaining_qty'))->toBe(0.0);
    expect((float) $depRes->json('groups.0.articles.0.stock_out_qty'))->toBe(800.0);

    // Timeline flags in_selected_range accurately across all 4 chronological events
    $tlRes = $this->getJson("/api/warehouses/hub/balance-timeline/{$bal->id}?date_start=2026-12-01&date_end=2026-12-10");
    $tlRes->assertStatus(200);
    $tl = $tlRes->json();
    expect($tl['timeline'])->toHaveCount(4);
    expect($tl['timeline'][0]['direction'])->toBe('in');
    expect((float) $tl['timeline'][0]['running_qty'])->toBe(1000.0);
    expect($tl['timeline'][0]['in_selected_range'])->toBeFalse();

    expect($tl['timeline'][1]['direction'])->toBe('out');
    expect((float) $tl['timeline'][1]['running_qty'])->toBe(800.0);
    expect($tl['timeline'][1]['in_selected_range'])->toBeFalse();

    expect($tl['timeline'][2]['direction'])->toBe('out');
    expect((float) $tl['timeline'][2]['running_qty'])->toBe(500.0);
    expect($tl['timeline'][2]['in_selected_range'])->toBeTrue();

    expect($tl['timeline'][3]['direction'])->toBe('out');
    expect((float) $tl['timeline'][3]['running_qty'])->toBe(0.0);
    expect($tl['timeline'][3]['in_selected_range'])->toBeFalse();
});

test('WAP update immediately invalidates cache across overview, article-balances, timeline, and statistics while keeping client custody isolated from global WAP', function () {
    $compBal = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'WAP-COMP-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-05',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 10,
        'total_price' => 10000,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $compBal->id,
        'date' => '2026-12-08',
        'weight' => 200,
        'package_count' => 10,
        'unit_price' => 10,
        'total_price' => 2000,
        'source_type' => 'DetailShipping',
        'source_id' => 99,
    ]);

    // Client custody stock + Sejour rate
    SejourRate::create([
        'warehouse_id' => $this->clientWh->id,
        'start_date' => '2026-12-01',
        'end_date' => null,
        'daily_rate_per_kg' => 0.5,
        'service_unit_price' => 0,
        'weight_unit' => 1000,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $this->clientWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'WAP-CLIENT-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-05',
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 25,
        'unit_price' => 12,
        'total_price' => 6000,
    ]);

    // Warm caches BEFORE WAP rule
    $ovBefore = $this->getJson('/api/warehouses/hub/overview?scope=company&date_end=2026-12-10')->assertStatus(200)->json();
    expect((float) $ovBefore['kpis']['total_valuation'])->toBe(8000.0); // 800 * 10
    expect($ovBefore['groups'][0]['articles'][0]['is_wap_configured'])->toBeFalse();

    $statsBefore = $this->getJson('/api/warehouses/hub/statistics?scope=company&date_start=2026-12-01&date_end=2026-12-10')->assertStatus(200)->json();
    expect((float) $statsBefore['summary']['total_in_price'])->toBe(10000.0);
    expect((float) $statsBefore['summary']['total_out_price'])->toBe(2000.0);

    // Create a Global Company WAP rule = 25.00 DH/Kg via API
    $this->postJson("/api/fish-types/{$this->sardine->id}/waps", [
        'warehouse_id' => null,
        'date_start' => '2026-12-01',
        'date_end' => null,
        'wap' => 25.0,
    ])->assertStatus(201);

    // Cache MUST be invalidated and live WAP = 25.00 reflected immediately across all endpoints!
    $ovAfter = $this->getJson('/api/warehouses/hub/overview?scope=company&date_end=2026-12-10')->assertStatus(200)->json();
    expect((float) $ovAfter['kpis']['total_valuation'])->toBe(20000.0); // 800 * 25
    expect((float) $ovAfter['kpis']['weighted_avg_wap'])->toBe(25.0);
    expect($ovAfter['groups'][0]['articles'][0]['is_wap_configured'])->toBeTrue();
    expect((float) $ovAfter['groups'][0]['articles'][0]['configured_wap'])->toBe(25.0);
    expect($ovAfter['groups'][0]['articles'][0]['wap_scope'])->toBe('global');

    $lotsAfter = $this->getJson("/api/warehouses/hub/article-balances?scope=company&stockable_type=FishType&stockable_id={$this->sardine->id}&date_end=2026-12-10")->assertStatus(200)->json();
    expect((float) $lotsAfter['balances'][0]['unit_price'])->toBe(25.0);
    expect((float) $lotsAfter['balances'][0]['total_valuation'])->toBe(20000.0);

    $tlAfter = $this->getJson("/api/warehouses/hub/balance-timeline/{$compBal->id}?date_end=2026-12-10")->assertStatus(200)->json();
    expect((float) $tlAfter['effective_wap'])->toBe(25.0);
    expect((float) $tlAfter['total_valuation'])->toBe(20000.0);

    $statsAfter = $this->getJson('/api/warehouses/hub/statistics?scope=company&date_start=2026-12-01&date_end=2026-12-10')->assertStatus(200)->json();
    expect((float) $statsAfter['summary']['total_in_price'])->toBe(25000.0); // 1000 * 25
    expect((float) $statsAfter['summary']['total_out_price'])->toBe(5000.0); // 200 * 25
    expect((float) $statsAfter['summary']['net_price'])->toBe(20000.0);

    // Client Custody chamber MUST NOT inherit global Company WAP (stays historical 12.00 + computes Séjour!)
    $clientOv = $this->getJson("/api/warehouses/hub/overview?scope=client&client_id={$this->clientA->id}&date_end=2026-12-10")->assertStatus(200)->json();
    expect((float) $clientOv['kpis']['total_valuation'])->toBe(6000.0); // 500 * 12 (historical)
    expect($clientOv['groups'][0]['articles'][0]['is_wap_configured'])->toBeFalse();
    // 2026-12-05 to 2026-12-10 inclusive = 6 days * 500 Kg * 0.5 = 1500
    expect((float) $clientOv['kpis']['total_sejour_amount'])->toBe(1500.0);
});

test('inventory markers return scoped checkpoints from detail_inventories and warehouse_stock_resets', function () {
    $inv1 = Inventory::create([
        'date' => '2026-12-01',
        'inventory_tracking_number' => ['INV-2026-12-A'],
        'total_weight' => 1500,
    ]);

    DetailInventory::create([
        'inventory_id' => $inv1->id,
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'weight' => 1000,
        'nbr_box' => 50,
    ]);
    DetailInventory::create([
        'inventory_id' => $inv1->id,
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->octopus->id,
        'weight' => 500,
        'nbr_box' => 25,
    ]);

    // Second inventory on the SAME date and SAME warehouse must consolidate into one entry
    $inv1b = Inventory::create([
        'date' => '2026-12-01',
        'inventory_tracking_number' => ['INV-2026-12-B'],
        'total_weight' => 250,
    ]);
    DetailInventory::create([
        'inventory_id' => $inv1b->id,
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guano->id,
        'weight' => 250,
        'nbr_box' => 5,
    ]);

    // Client inventory on a different date
    $inv2 = Inventory::create([
        'date' => '2026-12-04',
        'inventory_tracking_number' => ['INV-CLIENT-01'],
        'total_weight' => 800,
    ]);
    DetailInventory::create([
        'inventory_id' => $inv2->id,
        'warehouse_id' => $this->clientWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'weight' => 800,
        'nbr_box' => 40,
    ]);

    // Stock reset on a distinct date in companyWh (should appear as marker fallback)
    WarehouseStockReset::create([
        'warehouse_id' => $this->companyWh->id,
        'reset_date' => '2026-11-15',
        'reason' => 'Cloture Novembre',
        'total_weight_cleared' => 250,
        'articles_count' => 1,
        'balances_affected_count' => 2,
    ]);

    $compMarkersRes = $this->getJson('/api/warehouses/hub/inventory-markers?scope=company');
    $compMarkersRes->assertStatus(200);
    $markers = $compMarkersRes->json('markers');
    expect($markers)->toHaveCount(2);
    expect($markers[0]['date'])->toBe('2026-12-01');
    expect($markers[0]['warehouses'])->toHaveCount(1);
    expect($markers[0]['total_warehouses'])->toBe(1);
    expect($markers[0]['total_items'])->toBe(3);
    expect($markers[0]['warehouses'][0]['items_count'])->toBe(3);
    expect($markers[0]['warehouses'][0]['tracking_number'])->toContain('INV-2026-12-A', 'INV-2026-12-B');
    expect((float) $markers[0]['warehouses'][0]['total_weight'])->toBe(1750.0);

    expect($markers[1]['date'])->toBe('2026-11-15');
    expect($markers[1]['warehouses'][0]['inventory_id'])->toBeNull();
    expect($markers[1]['total_items'])->toBe(2);

    $clientMarkersRes = $this->getJson('/api/warehouses/hub/inventory-markers?scope=client');
    $clientMarkersRes->assertStatus(200);
    expect($clientMarkersRes->json('markers'))->toHaveCount(1);
    expect($clientMarkersRes->json('markers.0.date'))->toBe('2026-12-04');
});

test('statistics supports daily, weekly, monthly granularities and direction filtering', function () {
    $bal = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'STAT-LOT-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-10',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 20,
        'total_price' => 20000,
        'source_type' => 'DetailCharge',
        'source_id' => 501,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal->id,
        'date' => '2026-11-12',
        'weight' => 300,
        'package_count' => 15,
        'unit_price' => 20,
        'total_price' => 6000,
        'source_type' => 'DetailShipping',
        'source_id' => 601,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal->id,
        'date' => '2026-12-03',
        'weight' => 250,
        'package_count' => 12,
        'unit_price' => 20,
        'total_price' => 5000,
        'source_type' => 'DetailShipping',
        'source_id' => 602,
    ]);

    // Monthly granularity across Nov & Dec
    $monthly = $this->getJson('/api/warehouses/hub/statistics?scope=company&date_start=2026-11-01&date_end=2026-12-15&granularity=monthly');
    $monthly->assertStatus(200);
    $mData = $monthly->json();
    expect((float) $mData['summary']['total_in_qty'])->toBe(1000.0);
    expect((float) $mData['summary']['total_out_qty'])->toBe(550.0);
    expect((float) $mData['summary']['net_qty'])->toBe(450.0);
    expect($mData['summary']['operations_count'])->toBe(3);
    expect($mData['series'])->toHaveCount(2);
    expect($mData['series'][0]['label'])->toBe('2026-11');
    expect((float) $mData['series'][0]['in_qty'])->toBe(1000.0);
    expect((float) $mData['series'][0]['out_qty'])->toBe(300.0);
    expect($mData['series'][1]['label'])->toBe('2026-12');
    expect((float) $mData['series'][1]['out_qty'])->toBe(250.0);
    expect($mData['operations_truncated'])->toBeFalse();
    expect($mData['total_operations_count'])->toBe(3);

    // Direction=out only
    $outOnly = $this->getJson('/api/warehouses/hub/statistics?scope=company&date_start=2026-11-01&date_end=2026-12-15&granularity=weekly&direction=out');
    $outOnly->assertStatus(200);
    expect((float) $outOnly->json('summary.total_in_qty'))->toBe(0.0);
    expect((float) $outOnly->json('summary.total_out_qty'))->toBe(550.0);
    expect($outOnly->json('summary.operations_count'))->toBe(2);
});

test('statistics supports yearly granularity across multi-year date ranges', function () {
    $bal2025 = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'STAT-YR-2025',
        'warehouse_operation' => 'stock_in',
        'date' => '2025-03-15',
        'total_weight' => 1200,
        'remaining_weight' => 1200,
        'package_count' => 60,
        'unit_price' => 15,
        'total_price' => 18000,
        'source_type' => 'DetailCharge',
        'source_id' => 701,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal2025->id,
        'date' => '2025-11-20',
        'weight' => 450,
        'package_count' => 22,
        'unit_price' => 15,
        'total_price' => 6750,
        'source_type' => 'DetailShipping',
        'source_id' => 801,
    ]);

    $bal2026 = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->octopus->id,
        'reception_tracking_number' => 'STAT-YR-2026',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-02-10',
        'total_weight' => 800,
        'remaining_weight' => 800,
        'package_count' => 40,
        'unit_price' => 50,
        'total_price' => 40000,
        'source_type' => 'DetailCharge',
        'source_id' => 702,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal2025->id,
        'date' => '2026-04-05',
        'weight' => 300,
        'package_count' => 15,
        'unit_price' => 15,
        'total_price' => 4500,
        'source_type' => 'DetailShipping',
        'source_id' => 802,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal2026->id,
        'date' => '2026-09-12',
        'weight' => 200,
        'package_count' => 10,
        'unit_price' => 50,
        'total_price' => 10000,
        'source_type' => 'DetailShipping',
        'source_id' => 803,
    ]);

    $res = $this->getJson('/api/warehouses/hub/statistics?scope=company&date_start=2025-01-01&date_end=2026-12-31&granularity=yearly');
    $res->assertStatus(200);
    $data = $res->json();

    expect($data['granularity'])->toBe('yearly');
    expect((float) $data['summary']['total_in_qty'])->toBe(2000.0);
    expect((float) $data['summary']['total_out_qty'])->toBe(950.0);
    expect((float) $data['summary']['net_qty'])->toBe(1050.0);
    expect($data['summary']['operations_count'])->toBe(5);

    expect($data['series'])->toHaveCount(2);

    expect($data['series'][0]['bucket'])->toBe('2025-01-01');
    expect($data['series'][0]['label'])->toBe('2025');
    expect((float) $data['series'][0]['in_qty'])->toBe(1200.0);
    expect((float) $data['series'][0]['out_qty'])->toBe(450.0);
    expect((float) $data['series'][0]['net_qty'])->toBe(750.0);

    expect($data['series'][1]['bucket'])->toBe('2026-01-01');
    expect($data['series'][1]['label'])->toBe('2026');
    expect((float) $data['series'][1]['in_qty'])->toBe(800.0);
    expect((float) $data['series'][1]['out_qty'])->toBe(500.0);
    expect((float) $data['series'][1]['net_qty'])->toBe(300.0);
});

test('article-wap-history computes weighted WAP, ignores unpriced transfers in WAP, overlays FishTypeWap rules, and supports daily/monthly/yearly', function () {
    // 2025-11-10 inflow: 1000 Kg @ 10 DH = 10,000 DH
    $bal2025 = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'HIST-WAP-2025',
        'warehouse_operation' => 'stock_in',
        'date' => '2025-11-10',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 10,
        'total_price' => 10000,
    ]);

    // 2025-11-15 outflow: 500 Kg @ 16 DH = 8,000 DH -> Nov weighted WAP = (10000+8000)/(1000+500) = 12.00
    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal2025->id,
        'date' => '2025-11-15',
        'weight' => 500,
        'package_count' => 25,
        'unit_price' => 16,
        'total_price' => 8000,
        'source_type' => 'DetailShipping',
        'source_id' => 101,
    ]);

    // 2026-03-05 inflow: 400 Kg @ 20 DH = 8,000 DH
    $bal2026 = WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'HIST-WAP-2026',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-03-05',
        'total_weight' => 400,
        'remaining_weight' => 400,
        'package_count' => 20,
        'unit_price' => 20,
        'total_price' => 8000,
    ]);

    // 2026-03-10 unpriced internal transfer inflow: 600 Kg @ 0 DH -> increases qty in Mar to 1000 Kg, must NOT dilute Mar WAP below 20!
    WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'HIST-UNPRICED-2026',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-03-10',
        'total_weight' => 600,
        'remaining_weight' => 600,
        'package_count' => 30,
        'unit_price' => 0,
        'total_price' => 0,
    ]);

    // 2026-04-02 unpriced-only bucket: 200 Kg @ 0 DH -> bucket wap MUST be null
    WarehouseBalance::create([
        'warehouse_id' => $this->companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'HIST-UNPRICED-APR',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-04-02',
        'total_weight' => 200,
        'remaining_weight' => 200,
        'package_count' => 10,
        'unit_price' => 0,
        'total_price' => 0,
    ]);

    // 2026-05-01 outflow with wap_override = 30 DH (200 Kg -> 6,000 DH)
    $overrideOp = new WarehouseBalanceOperation([
        'warehouse_balance_id' => $bal2026->id,
        'date' => '2026-05-01',
        'weight' => 200,
        'package_count' => 10,
        'unit_price' => 0,
        'total_price' => 0,
        'source_type' => 'DetailShipping',
        'source_id' => 102,
    ]);
    $overrideOp->wap_override = 30;
    $overrideOp->save();

    // Rogue spare_parts balance (must be excluded)
    WarehouseBalance::create([
        'warehouse_id' => $this->spareWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'SPARE-WAP-LEAK',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-03-01',
        'total_weight' => 5000,
        'remaining_weight' => 5000,
        'package_count' => 100,
        'unit_price' => 999,
        'total_price' => 4995000,
    ]);

    // Seed FishTypeWap rules after balances so creating hook doesn't overwrite historical inflows
    FishTypeWap::create([
        'fish_type_id' => $this->sardine->id,
        'warehouse_id' => null,
        'date_start' => '2025-01-01',
        'date_end' => '2025-12-31',
        'wap' => 14.50,
    ]);
    FishTypeWap::create([
        'fish_type_id' => $this->sardine->id,
        'warehouse_id' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'wap' => 24.00,
    ]);

    // 1. Monthly granularity
    $monthlyRes = $this->getJson("/api/warehouses/hub/article-wap-history?stockable_type=FishType&stockable_id={$this->sardine->id}&scope=company&date_start=2025-01-01&date_end=2026-12-31&granularity=monthly");
    $monthlyRes->assertStatus(200);
    $m = $monthlyRes->json();

    expect($m['article']['stockable_type'])->toBe('FishType');
    expect($m['article']['stockable_id'])->toBe($this->sardine->id);
    expect($m['article']['unit'])->toBe('Kg');
    expect($m['granularity'])->toBe('monthly');
    expect($m['scope'])->toBe('company');
    expect($m['summary']['has_configured_rules'])->toBeTrue();
    expect((float) $m['summary']['current_wap'])->toBe(24.0);
    // Priced movements: (10000 + 8000 + 8000 + 6000) / (1000 + 500 + 400 + 200) = 32000 / 2100 = 15.24
    expect((float) $m['summary']['period_wap'])->toBe(15.24);
    expect((float) $m['summary']['min_wap'])->toBe(12.0);
    expect((float) $m['summary']['max_wap'])->toBe(30.0);
    expect((float) $m['summary']['trend_pct'])->toBe(150.0); // (30 - 12) / 12 * 100
    expect((float) $m['summary']['total_qty'])->toBe(2900.0); // 1000+500+400+600+200+200
    expect((float) $m['summary']['total_price'])->toBe(32000.0);
    expect($m['summary']['operations_count'])->toBe(6);

    expect($m['series'])->toHaveCount(4);

    // 2025-11
    expect($m['series'][0]['bucket'])->toBe('2025-11-01');
    expect($m['series'][0]['label'])->toBe('2025-11');
    expect((float) $m['series'][0]['wap'])->toBe(12.0);
    expect((float) $m['series'][0]['in_wap'])->toBe(10.0);
    expect((float) $m['series'][0]['out_wap'])->toBe(16.0);
    expect((float) $m['series'][0]['configured_wap'])->toBe(14.5);
    expect((float) $m['series'][0]['min_price'])->toBe(10.0);
    expect((float) $m['series'][0]['max_price'])->toBe(16.0);

    // 2026-03 (unpriced 600kg transfer does not drag WAP below 20.0)
    expect($m['series'][1]['bucket'])->toBe('2026-03-01');
    expect((float) $m['series'][1]['qty'])->toBe(1000.0);
    expect((float) $m['series'][1]['wap'])->toBe(20.0);
    expect((float) $m['series'][1]['configured_wap'])->toBe(24.0);

    // 2026-04 (unpriced only -> wap is null)
    expect($m['series'][2]['bucket'])->toBe('2026-04-01');
    expect((float) $m['series'][2]['qty'])->toBe(200.0);
    expect($m['series'][2]['wap'])->toBeNull();
    expect((float) $m['series'][2]['configured_wap'])->toBe(24.0);

    // 2026-05 (wap_override = 30.0)
    expect($m['series'][3]['bucket'])->toBe('2026-05-01');
    expect((float) $m['series'][3]['wap'])->toBe(30.0);
    expect((float) $m['series'][3]['out_wap'])->toBe(30.0);

    // 2. Daily granularity
    $dailyRes = $this->getJson("/api/warehouses/hub/article-wap-history?stockable_type=FishType&stockable_id={$this->sardine->id}&scope=company&date_start=2025-11-01&date_end=2025-11-30&granularity=daily");
    $dailyRes->assertStatus(200);
    $d = $dailyRes->json();
    expect($d['granularity'])->toBe('daily');
    expect($d['series'])->toHaveCount(2);
    expect($d['series'][0]['bucket'])->toBe('2025-11-10');
    expect($d['series'][0]['label'])->toBe('2025-11-10');
    expect((float) $d['series'][0]['wap'])->toBe(10.0);
    expect($d['series'][1]['bucket'])->toBe('2025-11-15');
    expect((float) $d['series'][1]['wap'])->toBe(16.0);

    // 3. Yearly granularity
    $yearlyRes = $this->getJson("/api/warehouses/hub/article-wap-history?stockable_type=FishType&stockable_id={$this->sardine->id}&scope=company&date_start=2025-01-01&date_end=2026-12-31&granularity=yearly");
    $yearlyRes->assertStatus(200);
    $y = $yearlyRes->json();
    expect($y['granularity'])->toBe('yearly');
    expect($y['series'])->toHaveCount(2);
    expect($y['series'][0]['bucket'])->toBe('2025-01-01');
    expect($y['series'][0]['label'])->toBe('2025');
    expect((float) $y['series'][0]['wap'])->toBe(12.0);
    expect((float) $y['series'][0]['configured_wap'])->toBe(14.5);
    expect($y['series'][1]['bucket'])->toBe('2026-01-01');
    expect($y['series'][1]['label'])->toBe('2026');
    // 2026 priced: (8000 + 6000) / (400 + 200) = 14000 / 600 = 23.33
    expect((float) $y['series'][1]['wap'])->toBe(23.33);
    expect((float) $y['series'][1]['configured_wap'])->toBe(24.0);
});

test('wap-analytics/filters returns ranked articles, clients, and smart defaults while excluding spare_parts', function () {
    $shipCat = ShippingCategory::create(['name' => 'Vente Locale']);
    $dsCat = DetailShippingCategory::create(['name_fr' => 'Poisson', 'shipping_category_id' => $shipCat->id]);

    $shipA = Shipping::create([
        'date' => '2026-11-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $this->clientA->id,
        'total_weight' => 500,
        'total_price' => 7500,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipA->id,
        'detail_shipping_category_id' => $dsCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'weight' => 300,
        'unit_price' => 15,
        'total_price' => 4500,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipA->id,
        'detail_shipping_category_id' => $dsCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guano->id,
        'weight' => 200,
        'unit_price' => 5,
        'total_price' => 1000,
    ]);

    // Client B custody stock for Sardine (2 balances)
    WarehouseBalance::create([
        'warehouse_id' => $this->clientWhB->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-12',
        'total_weight' => 400,
        'remaining_weight' => 400,
        'package_count' => 20,
        'unit_price' => 18,
        'total_price' => 7200,
    ]);

    // Spare parts rogue row must NOT increment activity_count
    WarehouseBalance::create([
        'warehouse_id' => $this->spareWh->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton20->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-12',
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    $res = $this->getJson('/api/warehouses/hub/wap-analytics/filters');
    $res->assertStatus(200);
    $data = $res->json();

    expect($data['articles'])->toHaveCount(4);
    // Top article must be Sardine (activity_count = 2)
    expect($data['articles'][0]['key'])->toBe("FishType:{$this->sardine->id}");
    expect($data['articles'][0]['activity_count'])->toBe(2);
    expect($data['articles'][0]['unit'])->toBe('Kg');
    expect(array_key_exists('name_en', $data['articles'][0]))->toBeTrue();
    expect(array_key_exists('name_fr', $data['articles'][0]))->toBeTrue();
    expect(array_key_exists('name_es', $data['articles'][0]))->toBeTrue();

    // PackageType must have activity_count = 0 (spareWh excluded) and unit = 'units'
    $pkgArticle = collect($data['articles'])->firstWhere('key', "PackageType:{$this->carton20->id}");
    expect($pkgArticle['activity_count'])->toBe(0);
    expect($pkgArticle['unit'])->toBe('units');

    expect($data['clients'])->toHaveCount(2);
    expect($data['clients'][0]['id'])->toBe($this->clientA->id);
    expect($data['clients'][0]['shippings_count'])->toBe(2);
    expect($data['clients'][0]['custody_count'])->toBe(0);
    expect($data['clients'][0]['activity_count'])->toBe(2);

    expect($data['clients'][1]['id'])->toBe($this->clientB->id);
    expect($data['clients'][1]['shippings_count'])->toBe(0);
    expect($data['clients'][1]['custody_count'])->toBe(1);
    expect($data['clients'][1]['activity_count'])->toBe(1);

    expect($data['default_articles'])->toHaveCount(2);
    expect($data['default_articles'][0])->toBe("FishType:{$this->sardine->id}");
    expect($data['default_client_ids'])->toContain($this->clientA->id, $this->clientB->id);
});

test('wap-analytics aggregates 2 clients x 2 articles across daily, monthly, yearly granularities and data sources', function () {
    $shipCat = ShippingCategory::create(['name' => 'Vente Export']);
    $dsCat = DetailShippingCategory::create(['name_fr' => 'Ligne Vente', 'shipping_category_id' => $shipCat->id]);

    // Client A - 2025-11-10: Sardine shipping 200 Kg @ 12 DH = 2400 DH, Carton20 shipping 50 units @ 8 DH = 400 DH
    $shipA1 = Shipping::create([
        'date' => '2025-11-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $this->clientA->id,
        'total_weight' => 200,
        'total_price' => 2800,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipA1->id,
        'detail_shipping_category_id' => $dsCat->id,
        'stockable_type' => FishType::class, // FQCN morph variant
        'stockable_id' => $this->sardine->id,
        'weight' => 200,
        'unit_price' => 12,
        'total_price' => 2400,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipA1->id,
        'detail_shipping_category_id' => $dsCat->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton20->id,
        'weight' => 0,
        'nbr_box' => 50,
        'unit_price' => 8,
        'total_price' => 400,
    ]);

    // Client A - 2026-02-15: Sardine custody balance 300 Kg @ 17 DH = 5100 DH
    // Combined Client A Sardine = 500 Kg, 7500 DH => WAP 15.00
    WarehouseBalance::create([
        'warehouse_id' => $this->clientWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-02-15',
        'total_weight' => 300,
        'remaining_weight' => 300,
        'package_count' => 15,
        'unit_price' => 17,
        'total_price' => 5100,
    ]);

    // Client B - 2026-02-15: Sardine shipping 100 Kg @ 20 DH = 2000 DH
    $shipB1 = Shipping::create([
        'date' => '2026-02-15',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $this->clientB->id,
        'total_weight' => 100,
        'total_price' => 2000,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipB1->id,
        'detail_shipping_category_id' => $dsCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'weight' => 100,
        'unit_price' => 20,
        'total_price' => 2000,
    ]);

    // Client B - 2026-02-20: Carton20 custody balance 100 units @ 10 DH = 1000 DH
    WarehouseBalance::create([
        'warehouse_id' => $this->clientWhB->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton20->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-02-20',
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    // Client B - 2026-03-01: Unpriced Sardine movement (50 Kg @ 0 DH) -> bucket WAP must be null
    WarehouseBalance::create([
        'warehouse_id' => $this->clientWhB->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-03-01',
        'total_weight' => 50,
        'remaining_weight' => 50,
        'package_count' => 2,
        'unit_price' => 0,
        'total_price' => 0,
    ]);

    $articlesParam = "FishType:{$this->sardine->id},PackageType:{$this->carton20->id}";
    $clientsParam = "{$this->clientA->id},{$this->clientB->id}";

    // 1. Monthly granularity across all data sources
    $monthlyRes = $this->getJson("/api/warehouses/hub/wap-analytics?articles={$articlesParam}&client_ids={$clientsParam}&data_source=all&date_start=2025-01-01&date_end=2026-12-31&granularity=monthly");
    $monthlyRes->assertStatus(200);
    $m = $monthlyRes->json();

    expect($m['buckets'])->toHaveCount(3);
    expect(collect($m['buckets'])->pluck('label')->all())->toBe(['2025-11', '2026-02', '2026-03']);

    // Total qty: ClientA (200+50+300=550) + ClientB (100+100+50=250) = 800
    // Total price: ClientA (2400+400+5100=7900) + ClientB (2000+1000+0=3000) = 10900
    // Priced qty = 750, overall_wap = 10900 / 750 = 14.53
    expect((float) $m['kpis']['total_weight'])->toBe(800.0);
    expect((float) $m['kpis']['total_price'])->toBe(10900.0);
    expect((float) $m['kpis']['overall_wap'])->toBe(14.53);
    expect($m['kpis']['clients_count'])->toBe(2);
    expect($m['kpis']['articles_count'])->toBe(2);
    expect($m['kpis']['operations_count'])->toBe(6);

    expect($m['client_totals'])->toHaveCount(2);
    $ctA = collect($m['client_totals'])->firstWhere('client_id', $this->clientA->id);
    $ctB = collect($m['client_totals'])->firstWhere('client_id', $this->clientB->id);
    expect((float) $ctA['total_weight'])->toBe(550.0);
    expect((float) $ctA['total_price'])->toBe(7900.0);
    expect((float) $ctA['wap'])->toBe(14.36); // 7900 / 550
    expect($ctA['articles_count'])->toBe(2);

    expect((float) $ctB['total_weight'])->toBe(250.0);
    expect((float) $ctB['total_price'])->toBe(3000.0);
    expect((float) $ctB['wap'])->toBe(15.0); // 3000 / 200 priced

    // 2 clients x 2 articles = 4 distinct series
    expect($m['series'])->toHaveCount(4);
    expect($m['client_article_summary'])->toHaveCount(4);

    $seriesASard = collect($m['series'])->firstWhere('series_key', "{$this->clientA->id}:FishType:{$this->sardine->id}");
    expect($seriesASard['data'])->toHaveCount(3);
    expect((float) $seriesASard['data'][0]['wap'])->toBe(12.0); // 2025-11
    expect((float) $seriesASard['data'][1]['wap'])->toBe(17.0); // 2026-02
    expect($seriesASard['data'][2]['wap'])->toBeNull();         // 2026-03 (no ops)

    $seriesBSard = collect($m['series'])->firstWhere('series_key', "{$this->clientB->id}:FishType:{$this->sardine->id}");
    expect($seriesBSard['data'][0]['wap'])->toBeNull();
    expect((float) $seriesBSard['data'][1]['wap'])->toBe(20.0); // 2026-02
    expect($seriesBSard['data'][2]['wap'])->toBeNull();         // 2026-03 unpriced -> null, NOT 0!
    expect((float) $seriesBSard['data'][2]['weight'])->toBe(50.0);

    $sumASard = collect($m['client_article_summary'])->firstWhere('series_key', "{$this->clientA->id}:FishType:{$this->sardine->id}");
    expect((float) $sumASard['total_weight'])->toBe(500.0);
    expect((float) $sumASard['total_price'])->toBe(7500.0);
    expect((float) $sumASard['wap'])->toBe(15.0);
    expect((float) $sumASard['min_wap'])->toBe(12.0);
    expect((float) $sumASard['max_wap'])->toBe(17.0);
    expect($sumASard['shippings_ops'])->toBe(1);
    expect($sumASard['custody_ops'])->toBe(1);

    // 2. Daily granularity
    $dailyRes = $this->getJson("/api/warehouses/hub/wap-analytics?articles={$articlesParam}&client_ids={$clientsParam}&data_source=all&date_start=2026-02-01&date_end=2026-02-28&granularity=daily");
    $dailyRes->assertStatus(200);
    $d = $dailyRes->json();
    expect(collect($d['buckets'])->pluck('label')->all())->toBe(['2026-02-15', '2026-02-20']);
    expect((float) $d['kpis']['total_weight'])->toBe(500.0);
    expect((float) $d['kpis']['total_price'])->toBe(8100.0);

    // 3. Yearly granularity + data_source=shippings filter
    $yearlyShipRes = $this->getJson("/api/warehouses/hub/wap-analytics?articles={$articlesParam}&client_ids={$clientsParam}&data_source=shippings&date_start=2025-01-01&date_end=2026-12-31&granularity=yearly");
    $yearlyShipRes->assertStatus(200);
    $ys = $yearlyShipRes->json();
    expect(collect($ys['buckets'])->pluck('label')->all())->toBe(['2025', '2026']);
    expect((float) $ys['kpis']['total_weight'])->toBe(350.0); // 200 + 50 + 100
    expect((float) $ys['kpis']['total_price'])->toBe(4800.0); // 2400 + 400 + 2000
    expect($ys['kpis']['operations_count'])->toBe(3);
});
