<?php

use App\Models\Client;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\PackageType;
use App\Models\SejourRate;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseCategory;
use App\Models\WarehouseStockReset;
use App\Services\WarehouseCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);
    FishTypeWap::clearCachedRules();
    Cache::flush();

    $this->category = WarehouseCategory::create(['name' => 'Tunnel Congélation']);
    $this->family = FishFamily::create([
        'name_fr' => 'Pélagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $this->sardine = FishType::create([
        'name_fr' => 'Sardine Congelée',
        'name_en' => 'Frozen Sardine',
        'name_es' => 'Sardina Congelada',
        'name_in_invoice' => 'SARDINE FROZEN',
        'fish_family_id' => $this->family->id,
    ]);

    $this->mackerel = FishType::create([
        'name_fr' => 'Maquereau Entier',
        'name_en' => 'Whole Mackerel',
        'name_es' => 'Caballa Entera',
        'name_in_invoice' => 'MACKEREL WHOLE',
        'fish_family_id' => $this->family->id,
    ]);

    $this->package20 = PackageType::create([
        'name_fr' => 'Carton 20kg',
        'name_en' => 'Carton 20kg',
        'name_es' => 'Caja 20kg',
        'size' => 20,
    ]);
});

test('hierarchicalStock include_lots=false matches full KPIs without lots and chamberLots lazily loads paginated lots via REST and GraphQL', function () {
    $companyWh = Warehouse::create([
        'name' => 'Chambre Société 1',
        'warehouse_category_id' => $this->category->id,
        'stock_type' => 'company',
        'has_sejour' => false,
    ]);

    FishTypeWap::create([
        'fish_type_id' => $this->sardine->id,
        'warehouse_id' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'wap' => 15.0,
    ]);

    $b1 = WarehouseBalance::create([
        'warehouse_id' => $companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'LOT-LAZY-001',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-01',
        'total_weight' => 1000,
        'remaining_weight' => 800,
        'package_count' => 40,
        'unit_price' => 10.0,
        'total_price' => 10000,
        'source_type' => 'DetailCharge',
        'source_id' => 1,
        'is_finished' => false,
    ]);

    $b2 = WarehouseBalance::create([
        'warehouse_id' => $companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'LOT-LAZY-002',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-10',
        'total_weight' => 600,
        'remaining_weight' => 600,
        'package_count' => 30,
        'unit_price' => 11.0,
        'total_price' => 6600,
        'source_type' => 'DetailCharge',
        'source_id' => 2,
        'is_finished' => false,
    ]);

    $bDepleted = WarehouseBalance::create([
        'warehouse_id' => $companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->mackerel->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'LOT-DEP-003',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-05',
        'total_weight' => 500,
        'remaining_weight' => 0,
        'package_count' => 25,
        'unit_price' => 9.0,
        'total_price' => 4500,
        'source_type' => 'DetailCharge',
        'source_id' => 3,
        'is_finished' => true,
    ]);

    // 1. Default include_lots=true returns lots
    $fullRes = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&valuation_mode=auto');
    $fullRes->assertStatus(200);
    expect($fullRes->json('chambers.0.species.0.lots'))->toHaveCount(2);

    // 2. include_lots=false preserves exact summary/chambers/species KPIs while omitting lots
    $slimRes = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&valuation_mode=auto&include_lots=0');
    $slimRes->assertStatus(200);
    expect((float) $slimRes->json('summary.company_weight'))->toBe(1400.0);
    expect((float) $slimRes->json('summary.company_valuation'))->toBe(21000.0);
    expect($slimRes->json('chambers.0.species.0.lots_count'))->toBe(2);
    expect($slimRes->json('chambers.0.species.0.lots'))->toBe([]);

    // 3. GraphQL hierarchicalStock(include_lots: false)
    $gqlHier = $this->postJson('/api/graphql', [
        'query' => 'query {
            hierarchicalStock(date: "2026-05-15", valuation_mode: "auto", include_lots: false) {
                summary { company_weight company_valuation }
                chambers { id total_weight species { stockable_id lots_count lots { id } } }
            }
        }',
    ]);
    $gqlHier->assertStatus(200);
    expect($gqlHier->json('errors'))->toBeNull();
    expect((float) $gqlHier->json('data.hierarchicalStock.summary.company_weight'))->toBe(1400.0);
    expect($gqlHier->json('data.hierarchicalStock.chambers.0.species.0.lots'))->toBe([]);

    // 4. REST chamberLots pagination & filters
    $lotsPage1 = $this->getJson("/api/warehouses/{$companyWh->id}/lots?stockable_type=FishType&stockable_id={$this->sardine->id}&package_type_id={$this->package20->id}&date=2026-05-15&page=1&per_page=1");
    $lotsPage1->assertStatus(200);
    expect($lotsPage1->json('meta.total'))->toBe(2);
    expect($lotsPage1->json('meta.last_page'))->toBe(2);
    expect($lotsPage1->json('lots'))->toHaveCount(1);
    expect($lotsPage1->json('lots.0.id'))->toBe($b2->id);
    expect((float) $lotsPage1->json('lots.0.configured_wap'))->toBe(15.0);
    expect($lotsPage1->json('chamber.id'))->toBe($companyWh->id);

    // Search + depleted status filter
    $depletedRes = $this->getJson("/api/warehouses/{$companyWh->id}/lots?status=depleted&date=2026-05-15");
    $depletedRes->assertStatus(200);
    expect($depletedRes->json('meta.total'))->toBe(1);
    expect($depletedRes->json('lots.0.id'))->toBe($bDepleted->id);

    // 5. GraphQL chamberLots
    $gqlLots = $this->postJson('/api/graphql', [
        'query' => 'query($wh: Int!, $sid: Int) {
            chamberLots(warehouse_id: $wh, stockable_id: $sid, date: "2026-05-15", status: "partially_out") {
                meta { total page last_page }
                chamber { id name stock_type }
                lots { id reception_tracking_number remaining_weight unit_price configured_wap status }
            }
        }',
        'variables' => ['wh' => $companyWh->id, 'sid' => $this->sardine->id],
    ]);
    $gqlLots->assertStatus(200);
    expect($gqlLots->json('errors'))->toBeNull();
    expect($gqlLots->json('data.chamberLots.meta.total'))->toBe(1);
    expect((int) $gqlLots->json('data.chamberLots.lots.0.id'))->toBe($b1->id);
    expect($gqlLots->json('data.chamberLots.lots.0.status'))->toBe('partially_out');
});

test('partnerChambersSummary groups client and supplier chambers accurately via REST and GraphQL', function () {
    $clientA = Client::create(['name' => 'Alpha Marine Client']);
    $clientB = Client::create(['name' => 'Beta Empty Client']);
    $supplierC = Supplier::create(['name' => 'Gamma Armement']);

    // Company chamber must NOT appear in partnerChambersSummary
    Warehouse::create(['name' => 'Company Chamber', 'stock_type' => 'company']);

    $whA1 = Warehouse::create([
        'name' => 'Chambre Alpha 1',
        'warehouse_category_id' => $this->category->id,
        'stock_type' => 'third_party',
        'client_id' => $clientA->id,
        'has_sejour' => true,
    ]);
    $whA2 = Warehouse::create([
        'name' => 'Chambre Alpha 2',
        'warehouse_category_id' => $this->category->id,
        'stock_type' => 'third_party',
        'client_id' => $clientA->id,
        'has_sejour' => false,
    ]);
    $whB = Warehouse::create([
        'name' => 'Chambre Beta Vide',
        'stock_type' => 'third_party',
        'client_id' => $clientB->id,
        'has_sejour' => false,
    ]);
    $whC = Warehouse::create([
        'name' => 'Chambre Gamma Sup',
        'stock_type' => 'third_party',
        'supplier_id' => $supplierC->id,
        'has_sejour' => true,
    ]);

    SejourRate::create([
        'warehouse_id' => $whA1->id,
        'start_date' => '2026-05-01',
        'end_date' => null,
        'daily_rate_per_kg' => 0.10,
        'service_unit_price' => 0.25,
        'weight_unit' => 1000,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $whA1->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'CLI-A1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-11', // 5 inclusive days to 2026-05-15 => 1000 * 5 * 0.10 = 500 sejour, manip = 250
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 10.0,
        'total_price' => 10000,
        'source_type' => 'DetailCharge',
        'source_id' => 10,
        'is_finished' => false,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $whC->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->mackerel->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'SUP-C1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-13',
        'total_weight' => 400,
        'remaining_weight' => 400,
        'package_count' => 20,
        'unit_price' => 8.0,
        'total_price' => 3200,
        'source_type' => 'DetailCharge',
        'source_id' => 11,
        'is_finished' => false,
    ]);

    $resAll = $this->getJson('/api/warehouses/partner-chambers-summary?date=2026-05-15&status=all');
    $resAll->assertStatus(200);
    expect($resAll->json('summary.partners_count'))->toBe(3);
    expect($resAll->json('summary.active_partners_count'))->toBe(2);
    expect($resAll->json('summary.chambers_count'))->toBe(4);
    expect($resAll->json('summary.occupied_chambers_count'))->toBe(2);
    expect((float) $resAll->json('summary.total_weight'))->toBe(1400.0);
    expect((float) $resAll->json('summary.total_sejour_amount'))->toBe(500.0);
    expect((float) $resAll->json('summary.total_manipulation_fee'))->toBe(250.0);

    $alphaGroup = collect($resAll->json('partners'))->firstWhere('partner_key', "client:{$clientA->id}");
    expect($alphaGroup['chambers_count'])->toBe(2);
    expect($alphaGroup['occupied_chambers_count'])->toBe(1);
    expect((float) $alphaGroup['total_sejour_amount'])->toBe(500.0);
    expect((float) $alphaGroup['total_manipulation_fee'])->toBe(250.0);

    // Occupied filter + GraphQL check
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => 'query {
            partnerChambersSummary(date: "2026-05-15", status: "occupied", page: 1, per_page: 5) {
                summary { partners_count active_partners_count total_weight total_sejour_amount }
                meta { total page last_page }
                partners {
                    partner_key
                    partner_type
                    partner_name
                    total_weight
                    chambers { id name total_weight sejour_amount manipulation_fee }
                }
            }
        }',
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();
    expect($gqlRes->json('data.partnerChambersSummary.meta.total'))->toBe(2);
    expect($gqlRes->json('data.partnerChambersSummary.partners.0.partner_name'))->toBe('Alpha Marine Client');
});

test('stockParLot lazy operations, server-paginated journal, analytics rewrite, and dashboardData N+1 elimination work cleanly', function () {
    $wh = Warehouse::create(['name' => 'Chambre Analytics', 'stock_type' => 'company']);

    $bal1 = WarehouseBalance::create([
        'warehouse_id' => $wh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'LOT-AN-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-06-01',
        'total_weight' => 1000,
        'remaining_weight' => 700,
        'package_count' => 50,
        'unit_price' => 10.0,
        'total_price' => 10000,
        'supplier_name' => 'Fournisseur A',
        'source_type' => 'DetailCharge',
        'source_id' => 100,
        'is_finished' => false,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal1->id,
        'date' => '2026-06-05',
        'weight' => 300,
        'unit_price' => 10.0,
        'total_price' => 3000,
        'package_count' => 15,
        'source_type' => 'DetailShipping',
        'source_id' => 200,
        'client_name' => 'Client Export',
    ]);

    $bal2 = WarehouseBalance::create([
        'warehouse_id' => $wh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->mackerel->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'LOT-AN-2',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-06-10',
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 25,
        'unit_price' => 12.0,
        'total_price' => 6000,
        'supplier_name' => 'Fournisseur B',
        'source_type' => 'DetailCharge',
        'source_id' => 101,
        'is_finished' => false,
    ]);

    // 1. stockParLot with include_operations=0 + lazy lotArticleOperations + summary remaining boxes & SKU IDs
    $splSlim = $this->getJson('/api/warehouses/stock-par-lot?status=in_stock&include_operations=0&date=2026-06-15');
    $splSlim->assertStatus(200);
    expect((float) $splSlim->json('summary.total_initial_boxes'))->toBe(75.0);
    expect((float) $splSlim->json('summary.total_remaining_boxes'))->toBe(60.0);
    $lot1 = collect($splSlim->json('lots'))->firstWhere('lot_number', 'LOT-AN-1');
    expect($lot1['articles'][0]['stockable_id'])->toBe($this->sardine->id);
    expect($lot1['articles'][0]['stockable_type'])->toBe('FishType');
    expect($lot1['articles'][0]['package_type_id'])->toBe($this->package20->id);
    expect($lot1['articles'][0]['operations_count'])->toBe(1);
    expect($lot1['articles'][0]['operations'])->toBe([]);

    $gqlSpl = $this->postJson('/api/graphql', [
        'query' => 'query {
            stockParLot(status: "in_stock", include_operations: false, date: "2026-06-15") {
                summary { total_initial_boxes total_remaining_boxes }
                lots {
                    lot_number
                    articles { id warehouse_id stockable_id stockable_type package_type_id remaining_boxes }
                }
            }
        }',
    ]);
    $gqlSpl->assertStatus(200);
    expect($gqlSpl->json('errors'))->toBeNull();
    expect((float) $gqlSpl->json('data.stockParLot.summary.total_initial_boxes'))->toBe(75.0);
    expect((float) $gqlSpl->json('data.stockParLot.summary.total_remaining_boxes'))->toBe(60.0);
    $gqlLot1 = collect($gqlSpl->json('data.stockParLot.lots'))->firstWhere('lot_number', 'LOT-AN-1');
    expect((int) $gqlLot1['articles'][0]['stockable_id'])->toBe($this->sardine->id);
    expect($gqlLot1['articles'][0]['stockable_type'])->toBe('FishType');
    expect((int) $gqlLot1['articles'][0]['package_type_id'])->toBe($this->package20->id);
    expect((float) $gqlLot1['articles'][0]['remaining_boxes'])->toBe(35.0);

    $opsRes = $this->getJson("/api/warehouses/lot-articles/{$bal1->id}/operations");
    $opsRes->assertStatus(200);
    expect($opsRes->json('operations'))->toHaveCount(1);
    expect((float) $opsRes->json('operations.0.weight'))->toBe(300.0);

    // 2. Server-paginated stockMovementsJournal (page 1 & page 2 across IN + OUT)
    $jPage1 = $this->getJson('/api/warehouses/stock-movements-journal?page=1&per_page=2&date_from=2026-06-01&date_to=2026-06-30');
    $jPage1->assertStatus(200);
    expect($jPage1->json('totals.total_count'))->toBe(3);
    expect($jPage1->json('pagination.total'))->toBe(3);
    expect($jPage1->json('pagination.last_page'))->toBe(2);
    expect($jPage1->json('movements'))->toHaveCount(2);

    $jPage2 = $this->getJson('/api/warehouses/stock-movements-journal?page=2&per_page=2&date_from=2026-06-01&date_to=2026-06-30');
    $jPage2->assertStatus(200);
    expect($jPage2->json('movements'))->toHaveCount(1);
    expect($jPage2->json('movements.0.direction'))->toBe('IN');

    // 3. Analytics single-pass rewrite (REST & GraphQL parity)
    $anRes = $this->getJson('/api/warehouses/analytics?date_from=2026-06-01&date_to=2026-06-30&granularity=weekly');
    $anRes->assertStatus(200);
    expect((float) $anRes->json('summary.in_weight'))->toBe(1500.0);
    expect((float) $anRes->json('summary.out_weight'))->toBe(300.0);
    expect((float) $anRes->json('summary.net_weight'))->toBe(1200.0);
    expect((float) $anRes->json('ratios.destocking_rate'))->toBe(20.0);
    expect($anRes->json('partners.suppliers'))->toHaveCount(2);
    expect($anRes->json('partners.clients'))->toHaveCount(1);

    $gqlAn = $this->postJson('/api/graphql', [
        'query' => 'query {
            warehouseAnalytics(date_from: "2026-06-01", date_to: "2026-06-30", granularity: "daily") {
                summary { in_weight out_weight net_weight }
                ratios { destocking_rate turnover_ratio_weight }
                timeline { date label cumulative_net_weight }
                species { article_name total_flow share_pct }
                partners { suppliers { partner_name total_weight } clients { partner_name total_weight } }
            }
        }',
    ]);
    $gqlAn->assertStatus(200);
    expect($gqlAn->json('errors'))->toBeNull();
    expect((float) $gqlAn->json('data.warehouseAnalytics.summary.in_weight'))->toBe(1500.0);
    expect((float) $gqlAn->json('data.warehouseAnalytics.ratios.destocking_rate'))->toBe(20.0);

    // 4. dashboardData executes bounded SQL queries (no 2xN FishTypeWap N+1)
    DB::enableQueryLog();
    DB::flushQueryLog();
    $dashRes = $this->getJson("/api/warehouses/dashboard-data?warehouse_ids[]={$wh->id}&active_only=1");
    $dashQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $dashRes->assertStatus(200);
    expect($dashRes->json('balances'))->toHaveCount(2);
    expect(count($dashQueries))->toBeLessThanOrEqual(12);
});

test('WarehouseCacheService caches reads and bumps version automatically on model updates and quiet saves', function () {
    $wh = Warehouse::create(['name' => 'Chambre Cache Sync', 'stock_type' => 'company']);

    WarehouseBalance::create([
        'warehouse_id' => $wh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'package_type_id' => $this->package20->id,
        'reception_tracking_number' => 'LOT-CACHE-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-01',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 10.0,
        'total_price' => 10000,
        'source_type' => 'DetailCharge',
        'source_id' => 1,
        'is_finished' => false,
    ]);

    $first = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&include_lots=0');
    $first->assertStatus(200);
    expect((float) $first->json('summary.company_valuation'))->toBe(10000.0);
    $v1 = WarehouseCacheService::getVersion();

    // Mutate WAP -> must bump cache version and reflect immediately
    $wap = FishTypeWap::create([
        'fish_type_id' => $this->sardine->id,
        'warehouse_id' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'wap' => 20.0,
    ]);
    $v2 = WarehouseCacheService::getVersion();
    expect($v2)->toBeGreaterThan($v1);

    $second = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&include_lots=0');
    $second->assertStatus(200);
    expect((float) $second->json('summary.company_valuation'))->toBe(20000.0);

    // Mutate SejourRate & WarehouseStockReset & quiet recalculateTotalWeight -> must bump version every time
    $rate = SejourRate::create([
        'warehouse_id' => $wh->id,
        'start_date' => '2026-01-01',
        'end_date' => null,
        'daily_rate_per_kg' => 0.02,
        'service_unit_price' => 0.10,
        'weight_unit' => 1000,
    ]);
    $v3 = WarehouseCacheService::getVersion();
    expect($v3)->toBeGreaterThan($v2);

    $wh->recalculateTotalWeight(); // uses saveQuietly()
    $v4 = WarehouseCacheService::getVersion();
    expect($v4)->toBeGreaterThan($v3);

    WarehouseStockReset::create([
        'warehouse_id' => $wh->id,
        'reset_date' => '2026-05-20',
        'reason' => 'Test checkpoint',
        'created_by' => $this->user->id,
    ]);
    $v5 = WarehouseCacheService::getVersion();
    expect($v5)->toBeGreaterThan($v4);

    // Cleanup WAP rule -> bumps again
    $wap->delete();
    $v6 = WarehouseCacheService::getVersion();
    expect($v6)->toBeGreaterThan($v5);
    $rate->delete();
});
