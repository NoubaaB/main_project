<?php

use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailProductionPackage;
use App\Models\Fishery;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Ship;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SecondaryPackagingService;
use App\Services\Stock\StockLotLedgerService;
use App\Services\WarehouseCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);

    $this->supplierA = Supplier::create(['name' => 'Armement Atlantique']);
    $this->supplierB = Supplier::create(['name' => 'Peche du Sud']);
    $this->clientA = Client::create(['name' => 'Export Iberica']);
    $this->clientB = Client::create(['name' => 'Client Custody Nord']);
    $this->clientC = Client::create(['name' => 'Client Detail Custody']);

    $this->fishery = Fishery::create(['name' => 'Port Laayoune']);
    $this->ship = Ship::create(['name' => 'Chalutier Atlas']);
    $this->origin = Origin::create(['name' => 'Zone C']);

    // Packaging warehouses (company + third_party) & fish chambers (company + third_party) + spare_parts
    $this->pkgWarehouseMain = Warehouse::create([
        'name' => 'Magasin Emballage Principal',
        'warehouse_type' => 'PackageType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'is_carton_source' => true,
        'allow_production_effect' => true,
    ]);

    $this->pkgWarehouseSecondary = Warehouse::create([
        'name' => 'Magasin Emballage Annexe',
        'warehouse_type' => 'PackageType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'is_carton_source' => true,
        'allow_production_effect' => true,
    ]);

    $this->pkgWarehouseThirdParty = Warehouse::create([
        'name' => 'Magasin Emballage Client B',
        'warehouse_type' => 'PackageType',
        'stock_type' => Warehouse::STOCK_TYPE_THIRD_PARTY,
        'client_id' => $this->clientB->id,
        'is_carton_source' => true,
    ]);

    $this->fishChamberCompany = Warehouse::create([
        'name' => 'Chambre Congelation A',
        'warehouse_type' => 'FishType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
    ]);

    $this->fishChamberThirdParty = Warehouse::create([
        'name' => 'Chambre Tiers Client C',
        'warehouse_type' => 'FishType',
        'stock_type' => Warehouse::STOCK_TYPE_THIRD_PARTY,
        'client_id' => $this->clientC->id,
    ]);

    $this->spareWarehouse = Warehouse::create([
        'name' => 'Magasin Pieces Rechange',
        'stock_type' => Warehouse::STOCK_TYPE_SPARE_PARTS,
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
    ]);

    $this->frozenFish = FishType::create([
        'name_fr' => 'Sardine Congelee',
        'name_en' => 'Frozen Sardine',
        'name_es' => 'Sardina Congelada',
        'name_in_invoice' => 'FROZEN SARDINE',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
    ]);

    $this->pkgCarton = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'size' => 20,
        'type_emballage' => 'Carton',
    ]);

    $this->pkgFilm = PackageType::create([
        'name_fr' => 'Film Etirable',
        'name_en' => 'Stretch Film',
        'name_es' => 'Film Estirable',
        'size' => 1,
        'type_emballage' => 'Film',
    ]);

    $this->pkgTape = PackageType::create([
        'name_fr' => 'Ruban Adhesif',
        'name_en' => 'Packing Tape',
        'name_es' => 'Cinta Adhesiva',
        'size' => 1,
        'type_emballage' => 'Scotch',
    ]);

    $this->prodCatFreezing = ProductionCategory::create([
        'name' => 'Congelation',
        'name_fr' => 'Congélation',
        'name_en' => 'Freezing',
        'name_es' => 'Congelación',
        'enable_suppliers' => true,
        'enable_clients' => true,
        'enable_production_type' => true,
        'enable_detail_package' => true,
    ]);

    $this->prodCatSubcontract = ProductionCategory::create([
        'name' => 'Sous-Traitance',
        'name_fr' => 'Sous-Traitance',
        'name_en' => 'Subcontracting',
        'name_es' => 'Subcontratación',
        'enable_clients' => true,
        'enable_production_type' => true,
        'enable_detail_package' => true,
    ]);

    $this->detailCatOutput = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini',
        'production_category_id' => $this->prodCatFreezing->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_price' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
    ]);

    $this->chargeCat = ChargeCategory::create([
        'name' => 'Reception Poisson',
        'is_production' => true,
    ]);

    // Seed packaging balances with distinct warehouse-specific unit prices:
    // - Carton in Main: 6.00 MAD/unit
    // - Carton in Secondary: 8.50 MAD/unit
    // - Carton in Third-Party Pkg WH: 7.00 MAD/unit
    // - Film in Main: 10.00 MAD/unit
    // - Tape in Main: 4.50 MAD/unit
    $ledger = app(StockLotLedgerService::class);
    $seedDate = '2026-01-01';

    $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouseMain->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCarton->id,
        'entry_bon' => 'BON-CTN-MAIN',
        'movement_date' => $seedDate,
        'package_count' => 1000,
        'unit_price' => 6.0,
        'total_price' => 6000.0,
    ], $this->admin);

    $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouseSecondary->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCarton->id,
        'entry_bon' => 'BON-CTN-SEC',
        'movement_date' => $seedDate,
        'package_count' => 1000,
        'unit_price' => 8.5,
        'total_price' => 8500.0,
    ], $this->admin);

    $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouseThirdParty->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCarton->id,
        'entry_bon' => 'BON-CTN-TP',
        'movement_date' => $seedDate,
        'package_count' => 500,
        'unit_price' => 7.0,
        'total_price' => 3500.0,
    ], $this->admin);

    $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouseMain->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgFilm->id,
        'entry_bon' => 'BON-FILM-MAIN',
        'movement_date' => $seedDate,
        'package_count' => 1000,
        'unit_price' => 10.0,
        'total_price' => 10000.0,
    ], $this->admin);

    $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouseMain->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgTape->id,
        'entry_bon' => 'BON-TAPE-MAIN',
        'movement_date' => $seedDate,
        'package_count' => 1000,
        'unit_price' => 4.5,
        'total_price' => 4500.0,
    ], $this->admin);

    WarehouseCacheService::bumpVersion();
});

// =========================================================================
// 1. RBAC ENFORCEMENT
// =========================================================================

test('packaging statistics endpoint enforces production.view permission (403 without, 200 with)', function () {
    $roleNoAccess = Role::create([
        'name' => 'No Prod Access',
        'is_super_admin' => false,
        'permissions' => ['charges.view'],
    ]);
    $userNoAccess = User::factory()->create([
        'role_id' => $roleNoAccess->id,
        'is_active' => true,
    ]);

    Sanctum::actingAs($userNoAccess);
    $this->getJson('/api/productions/packaging-statistics')->assertStatus(403);

    $roleWithView = Role::create([
        'name' => 'Production Viewer',
        'is_super_admin' => false,
        'permissions' => ['production.view'],
    ]);
    $userWithView = User::factory()->create([
        'role_id' => $roleWithView->id,
        'is_active' => true,
    ]);

    Sanctum::actingAs($userWithView);
    $res = $this->getJson('/api/productions/packaging-statistics');
    $res->assertStatus(200)
        ->assertJsonStructure([
            'filters',
            'filter_options' => ['suppliers', 'clients', 'package_types', 'warehouses', 'production_categories', 'production_types'],
            'summary' => [
                'total_consumed_quantity',
                'total_boxes',
                'total_cost',
                'productions_count',
                'package_rows_count',
                'distinct_package_types_count',
                'distinct_partners_count',
                'avg_consumed_per_production',
                'avg_cost_per_production',
                'top_partner',
                'top_package_type',
            ],
            'time_series' => ['periods', 'totals', 'by_partner', 'by_package_type'],
            'partner_rankings',
            'package_type_breakdown',
            'warehouse_breakdown',
            'rows',
            'rows_total_count',
        ]);

    // Spare parts warehouse MUST NEVER appear in filter_options.warehouses
    $whIds = collect($res->json('filter_options.warehouses'))->pluck('id')->all();
    expect($whIds)->not->toContain($this->spareWarehouse->id);
});

// =========================================================================
// 2. DETERMINISTIC 7-STEP PARTNER RESOLUTION, RANKINGS, 100% SHARE & TIME SERIES
// =========================================================================

test('computes deterministic 7-step partner attribution, rankings, 100% share sum, and daily/weekly/monthly/yearly time series', function () {
    // Step 2 (production.supplier): Supplier A -> 100 Cartons @ 6.0 = 600 + 20 Film @ 10.0 = 200 => 120 units, 800 MAD
    $prodSupA = Production::create([
        'date' => '2026-02-10',
        'production_category_id' => $this->prodCatFreezing->id,
        'production_type' => 'standard',
        'supplier_id' => $this->supplierA->id,
        'production_tracking_number' => ['PROD-SUP-A'],
        'total_weight' => 2000,
        'total_price' => 20000,
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodSupA->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 100,
        'multiplier' => 1,
        'consumed_quantity' => 100,
        'warehouse_id' => $this->pkgWarehouseMain->id,
        'notes' => 'Master cartons Sup A',
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodSupA->id,
        'package_type_id' => $this->pkgFilm->id,
        'nbr_box' => 10,
        'multiplier' => 2,
        'consumed_quantity' => 20,
        'warehouse_id' => $this->pkgWarehouseMain->id,
        'notes' => 'Film Sup A',
    ]);

    // Step 1 (sous_traitance + client_id wins even if supplier_id also present!):
    // Client A -> 200 Cartons @ 8.5 (Secondary WH) = 1700 MAD
    $prodClientA = Production::create([
        'date' => '2026-02-12',
        'production_category_id' => $this->prodCatSubcontract->id,
        'production_type' => 'sous_traitance',
        'supplier_id' => $this->supplierA->id, // Step 1 MUST prioritize client_id over supplier_id!
        'client_id' => $this->clientA->id,
        'production_tracking_number' => ['PROD-ST-CLA'],
        'total_weight' => 4000,
        'total_price' => 12000,
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodClientA->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 200,
        'multiplier' => 1,
        'consumed_quantity' => 200,
        'warehouse_id' => $this->pkgWarehouseSecondary->id,
    ]);

    // Step 4 (charge.supplier fallback): production supplier_id=null, client_id=null, linked to Charge of Supplier B
    // Supplier B -> 50 Tape @ 4.5 (warehouse_id=null fallback!) = 225 MAD
    $chargeSupB = Charge::create([
        'date' => '2026-03-04',
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplierB->id,
        'total_weight' => 1000,
        'total_price' => 10000,
    ]);
    $prodChargeFallback = Production::create([
        'date' => '2026-03-05',
        'production_category_id' => $this->prodCatFreezing->id,
        'charge_id' => $chargeSupB->id,
        'production_tracking_number' => ['PROD-CH-SUPB'],
        'total_weight' => 900,
        'total_price' => 9000,
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodChargeFallback->id,
        'package_type_id' => $this->pkgTape->id,
        'nbr_box' => 25,
        'multiplier' => 2,
        'consumed_quantity' => 50,
        'warehouse_id' => null,
    ]);

    // Step 5 (dpp.warehouse third_party custody): Client B -> 40 Cartons @ 7.0 = 280 MAD
    $prodPkgWh = Production::create([
        'date' => '2026-03-18',
        'production_category_id' => $this->prodCatFreezing->id,
        'production_tracking_number' => ['PROD-PKGWH-CLB'],
        'total_weight' => 800,
        'total_price' => 8000,
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodPkgWh->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 40,
        'multiplier' => 1,
        'consumed_quantity' => 40,
        'warehouse_id' => $this->pkgWarehouseThirdParty->id,
    ]);

    // Step 6 (detail_productions third_party warehouse custody): Client C -> 60 Film @ 10.0 = 600 MAD
    $prodDetailWh = Production::create([
        'date' => '2026-04-02',
        'production_category_id' => $this->prodCatFreezing->id,
        'production_tracking_number' => ['PROD-DETWH-CLC'],
        'total_weight' => 1200,
        'total_price' => 12000,
    ]);
    DetailProduction::create([
        'production_id' => $prodDetailWh->id,
        'detail_production_category_id' => $this->detailCatOutput->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->frozenFish->id,
        'weight' => 1200,
        'warehouse_id' => $this->fishChamberThirdParty->id,
        'warehouse_operation' => 'stock_in',
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodDetailWh->id,
        'package_type_id' => $this->pkgFilm->id,
        'nbr_box' => 60,
        'multiplier' => 1,
        'consumed_quantity' => 60,
        'warehouse_id' => $this->pkgWarehouseMain->id,
    ]);

    // Step 7 (internal): no supplier, no client, no charge, company warehouses -> 30 Cartons @ 6.0 = 180 MAD
    $prodInternal = Production::create([
        'date' => '2026-04-15',
        'production_category_id' => $this->prodCatFreezing->id,
        'production_type' => 'intern',
        'production_tracking_number' => ['PROD-INT-01'],
        'total_weight' => 600,
        'total_price' => 6000,
    ]);
    DetailProduction::create([
        'production_id' => $prodInternal->id,
        'detail_production_category_id' => $this->detailCatOutput->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->frozenFish->id,
        'weight' => 600,
        'warehouse_id' => $this->fishChamberCompany->id,
        'warehouse_operation' => 'stock_in',
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodInternal->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 30,
        'multiplier' => 1,
        'consumed_quantity' => 30,
        'warehouse_id' => $this->pkgWarehouseMain->id,
    ]);

    // Total consumed across all 6 productions: 120 + 200 + 50 + 40 + 60 + 30 = 500 units!
    // Total boxes: (100+10) + 200 + 25 + 40 + 60 + 30 = 465 boxes!
    // Total cost: 800 + 1700 + 225 + 280 + 600 + 180 = 3785 MAD!
    $res = $this->getJson('/api/productions/packaging-statistics?date_start=2026-02-01&date_end=2026-04-30&granularity=monthly&top_limit=3');
    $res->assertStatus(200);

    $summary = $res->json('summary');
    expect((float) $summary['total_consumed_quantity'])->toBe(500.0);
    expect((float) $summary['total_boxes'])->toBe(465.0);
    expect((float) $summary['total_cost'])->toBe(3785.0);
    expect($summary['productions_count'])->toBe(6);
    expect($summary['package_rows_count'])->toBe(7);
    expect($summary['distinct_package_types_count'])->toBe(3);
    expect($summary['distinct_partners_count'])->toBe(6);
    expect((float) $summary['avg_consumed_per_production'])->toBe(round(500 / 6, 2));
    expect((float) $summary['avg_cost_per_production'])->toBe(round(3785 / 6, 2));

    // Top partner MUST be Client A (200 units = 40%, 1700 MAD)
    expect($summary['top_partner']['partner_key'])->toBe("client:{$this->clientA->id}");
    expect($summary['top_partner']['partner_name'])->toBe('Export Iberica');
    expect((float) $summary['top_partner']['total_consumed_quantity'])->toBe(200.0);
    expect((float) $summary['top_partner']['share_quantity_pct'])->toBe(40.0);

    // Top package type MUST be Carton 20KG (100 + 200 + 40 + 30 = 370 units = 74%)
    expect($summary['top_package_type']['package_type_id'])->toBe($this->pkgCarton->id);
    expect((float) $summary['top_package_type']['total_consumed_quantity'])->toBe(370.0);
    expect((float) $summary['top_package_type']['share_quantity_pct'])->toBe(74.0);

    // Partner rankings exact deterministic order:
    // #1 Client A (200), #2 Supplier A (120), #3 Client C (60), #4 Supplier B (50), #5 Client B (40), #6 Internal (30)
    $rankings = $res->json('partner_rankings');
    expect($rankings)->toHaveCount(6);
    expect(array_column($rankings, 'rank'))->toBe([1, 2, 3, 4, 5, 6]);
    expect(array_column($rankings, 'partner_key'))->toBe([
        "client:{$this->clientA->id}",
        "supplier:{$this->supplierA->id}",
        "client:{$this->clientC->id}",
        "supplier:{$this->supplierB->id}",
        "client:{$this->clientB->id}",
        'internal:0',
    ]);

    // Zero double-counting: partner shares sum to exactly 100.0%
    $shareQtySum = round(array_sum(array_column($rankings, 'share_quantity_pct')), 2);
    $shareCostSum = round(array_sum(array_column($rankings, 'share_cost_pct')), 2);
    expect($shareQtySum)->toBe(100.0);
    expect(abs($shareCostSum - 100.0))->toBeLessThanOrEqual(0.02);

    // Verify partner_source attribution on ledger rows
    $rowsByProd = collect($res->json('rows'))->keyBy('production_id');
    expect($rowsByProd[$prodClientA->id]['partner_source'])->toBe('production.client');
    expect($rowsByProd[$prodSupA->id]['partner_source'])->toBe('production.supplier');
    expect($rowsByProd[$prodChargeFallback->id]['partner_source'])->toBe('charge.supplier');
    expect($rowsByProd[$prodPkgWh->id]['partner_source'])->toBe('package_warehouse');
    expect($rowsByProd[$prodDetailWh->id]['partner_source'])->toBe('detail_warehouse');
    expect($rowsByProd[$prodInternal->id]['partner_source'])->toBe('internal');
    expect($res->json('rows_total_count'))->toBe(7);
    expect($res->json('rows.0.date'))->toBe('2026-04-15'); // sorted date DESC

    // Verify time_series monthly + top_limit=3 creates top 3 + 'other' bucket (4 entries total)
    $tsMonthly = $res->json('time_series');
    expect($tsMonthly['periods'])->toBe(['2026-02', '2026-03', '2026-04']);
    expect($tsMonthly['by_partner'])->toHaveCount(4);
    expect($tsMonthly['by_partner'][3]['partner_key'])->toBe('other');
    expect((float) $tsMonthly['by_partner'][3]['total_consumed_quantity'])->toBe(120.0); // 50 + 40 + 30
    expect($tsMonthly['by_partner'][3]['data_quantity'])->toEqual([0, 90, 30]);

    // Verify package_type_breakdown avg_unit_price & top_partner_name
    $pkgBreakdown = collect($res->json('package_type_breakdown'))->keyBy('package_type_id');
    expect($pkgBreakdown[$this->pkgCarton->id]['top_partner_name'])->toBe('Export Iberica');
    expect((float) $pkgBreakdown[$this->pkgCarton->id]['total_cost'])->toBe(2760.0); // 600 + 1700 + 280 + 180
    expect((float) $pkgBreakdown[$this->pkgCarton->id]['avg_unit_price'])->toBe(round(2760 / 370, 4));

    // Test daily, weekly, yearly granularities (SQLite + MySQL portable PHP bucketing)
    $resDaily = $this->getJson('/api/productions/packaging-statistics?date_start=2026-02-01&date_end=2026-04-30&granularity=daily');
    $resDaily->assertStatus(200);
    expect($resDaily->json('time_series.periods'))->toBe([
        '2026-02-10',
        '2026-02-12',
        '2026-03-05',
        '2026-03-18',
        '2026-04-02',
        '2026-04-15',
    ]);

    $resWeekly = $this->getJson('/api/productions/packaging-statistics?date_start=2026-02-01&date_end=2026-04-30&granularity=weekly');
    $resWeekly->assertStatus(200);
    // 2026-02-10 (Tue) & 2026-02-12 (Thu) are BOTH in ISO week 2026-W07!
    expect($resWeekly->json('time_series.periods'))->toBe([
        '2026-W07',
        '2026-W10',
        '2026-W12',
        '2026-W14',
        '2026-W16',
    ]);
    expect((float) $resWeekly->json('time_series.totals.0.consumed_quantity'))->toBe(320.0); // 120 + 200 in W07

    $resYearly = $this->getJson('/api/productions/packaging-statistics?date_start=2026-02-01&date_end=2026-04-30&granularity=yearly');
    $resYearly->assertStatus(200);
    expect($resYearly->json('time_series.periods'))->toBe(['2026']);
    expect((float) $resYearly->json('time_series.totals.0.consumed_quantity'))->toBe(500.0);
});

// =========================================================================
// 3. FILTERING SUITE (partner_type, supplier_id, client_id, CSV/array IDs, date range)
// =========================================================================

test('filters packaging statistics accurately across partner_type, supplier_id, client_id, CSV/array IDs, production_type, and date bounds', function () {
    $chargeSupB = Charge::create([
        'date' => '2026-05-01',
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplierB->id,
        'total_weight' => 500,
        'total_price' => 5000,
    ]);

    $p1 = Production::create([
        'date' => '2026-05-01',
        'production_category_id' => $this->prodCatFreezing->id,
        'production_type' => 'standard',
        'supplier_id' => $this->supplierA->id,
    ]);
    DetailProductionPackage::create([
        'production_id' => $p1->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 10,
        'multiplier' => 1,
        'consumed_quantity' => 10,
        'warehouse_id' => $this->pkgWarehouseMain->id,
    ]);

    $p2 = Production::create([
        'date' => '2026-05-05',
        'production_category_id' => $this->prodCatFreezing->id,
        'charge_id' => $chargeSupB->id, // attributed to Supplier B via charge.supplier!
    ]);
    DetailProductionPackage::create([
        'production_id' => $p2->id,
        'package_type_id' => $this->pkgFilm->id,
        'nbr_box' => 15,
        'multiplier' => 1,
        'consumed_quantity' => 15,
        'warehouse_id' => $this->pkgWarehouseMain->id,
    ]);

    $p3 = Production::create([
        'date' => '2026-05-10',
        'production_category_id' => $this->prodCatSubcontract->id,
        'production_type' => 'sous_traitance',
        'client_id' => $this->clientA->id,
    ]);
    DetailProductionPackage::create([
        'production_id' => $p3->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 30,
        'multiplier' => 1,
        'consumed_quantity' => 30,
        'warehouse_id' => $this->pkgWarehouseSecondary->id,
    ]);

    $p4 = Production::create([
        'date' => '2026-05-15',
        'production_category_id' => $this->prodCatFreezing->id,
        'production_type' => 'intern',
    ]);
    DetailProductionPackage::create([
        'production_id' => $p4->id,
        'package_type_id' => $this->pkgTape->id,
        'nbr_box' => 5,
        'multiplier' => 2,
        'consumed_quantity' => 10,
        'warehouse_id' => $this->pkgWarehouseMain->id,
    ]);

    // Filter partner_type=supplier -> p1 (10) + p2 (15) = 25
    $resSup = $this->getJson('/api/productions/packaging-statistics?date_start=2026-05-01&date_end=2026-05-31&partner_type=supplier');
    $resSup->assertStatus(200);
    expect((float) $resSup->json('summary.total_consumed_quantity'))->toBe(25.0);
    expect($resSup->json('summary.distinct_partners_count'))->toBe(2);

    // Filter supplier_id=Supplier B -> matches charge.supplier fallback (p2 = 15)!
    $resSupB = $this->getJson("/api/productions/packaging-statistics?date_start=2026-05-01&date_end=2026-05-31&supplier_id={$this->supplierB->id}");
    $resSupB->assertStatus(200);
    expect((float) $resSupB->json('summary.total_consumed_quantity'))->toBe(15.0);
    expect($resSupB->json('rows.0.partner_source'))->toBe('charge.supplier');

    // Filter partner_type=client + client_id=Client A -> p3 (30)
    $resClA = $this->getJson("/api/productions/packaging-statistics?date_start=2026-05-01&date_end=2026-05-31&partner_type=client&client_id={$this->clientA->id}");
    $resClA->assertStatus(200);
    expect((float) $resClA->json('summary.total_consumed_quantity'))->toBe(30.0);

    // Filter partner_type=internal -> p4 (10)
    $resInt = $this->getJson('/api/productions/packaging-statistics?date_start=2026-05-01&date_end=2026-05-31&partner_type=internal');
    $resInt->assertStatus(200);
    expect((float) $resInt->json('summary.total_consumed_quantity'))->toBe(10.0);

    // Filter package_type_ids via CSV string (Carton + Tape -> 10 + 30 + 10 = 50)
    $csvPkgs = "{$this->pkgCarton->id},{$this->pkgTape->id}";
    $resPkgCsv = $this->getJson("/api/productions/packaging-statistics?date_start=2026-05-01&date_end=2026-05-31&package_type_ids={$csvPkgs}");
    $resPkgCsv->assertStatus(200);
    expect((float) $resPkgCsv->json('summary.total_consumed_quantity'))->toBe(50.0);

    // Filter warehouse_ids via array param (Secondary WH -> p3 = 30)
    $resWhArr = $this->getJson("/api/productions/packaging-statistics?date_start=2026-05-01&date_end=2026-05-31&warehouse_ids[]={$this->pkgWarehouseSecondary->id}");
    $resWhArr->assertStatus(200);
    expect((float) $resWhArr->json('summary.total_consumed_quantity'))->toBe(30.0);

    // Filter production_category_ids via CSV (Subcontract -> p3 = 30)
    $resCat = $this->getJson("/api/productions/packaging-statistics?date_start=2026-05-01&date_end=2026-05-31&production_category_ids={$this->prodCatSubcontract->id}");
    $resCat->assertStatus(200);
    expect((float) $resCat->json('summary.total_consumed_quantity'))->toBe(30.0);

    // Filter exact single-day date range (SQLite dateUpperBound safety check!) -> p2 only (2026-05-05)
    $resSingleDay = $this->getJson('/api/productions/packaging-statistics?date_start=2026-05-05&date_end=2026-05-05');
    $resSingleDay->assertStatus(200);
    expect((float) $resSingleDay->json('summary.total_consumed_quantity'))->toBe(15.0);

    // Validation rejects invalid date_end < date_start
    $this->getJson('/api/productions/packaging-statistics?date_start=2026-05-10&date_end=2026-05-01')
        ->assertStatus(422);
});

// =========================================================================
// 4. PER-ROW unit_price & total_cost HYDRATION (REST & GraphQL) + SAVE SAFETY
// =========================================================================

test('hydrates per-row unit_price and total_cost on DetailProductionPackage across REST index, REST show, and GraphQL queries', function () {
    $charge = Charge::create([
        'date' => '2026-06-01',
        'charge_category_id' => $this->chargeCat->id,
        'supplier_id' => $this->supplierB->id,
        'total_weight' => 1000,
        'total_price' => 15000,
    ]);

    $createRes = $this->postJson('/api/productions', [
        'date' => '2026-06-01',
        'production_category_id' => $this->prodCatFreezing->id,
        'production_type' => 'standard',
        'fishery_id' => $this->fishery->id,
        'ship_id' => $this->ship->id,
        'origin_id' => $this->origin->id,
        'charge_id' => $charge->id,
        'production_tracking_number' => ['PROD-HYDRATE-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatOutput->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 500,
                'unit_price' => 20,
                'total_price' => 10000,
                'warehouse_id' => $this->fishChamberCompany->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 12,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouseMain->id, // 6.00 -> 72.00
                'notes' => 'Main warehouse cartons',
            ],
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouseSecondary->id, // 8.50 -> 85.00
                'notes' => 'Secondary warehouse cartons',
            ],
            [
                'package_type_id' => $this->pkgTape->id,
                'nbr_box' => 2,
                'multiplier' => 2, // consumed = 4 @ 4.50 -> 18.00
                'warehouse_id' => null,
                'notes' => 'Tape fallback price',
            ],
        ],
    ]);

    $createRes->assertStatus(201);
    $prodId = $createRes->json('production.id');
    // Expected total cost: 72.0 + 85.0 + 18.0 = 175.0
    expect((float) $createRes->json('production.total_secondary_packaging_cost'))->toBe(175.0);

    $assertPackageRowsPricing = function (array $pkgs, float $expectedTotal): void {
        expect($pkgs)->toHaveCount(3);
        expect((float) $pkgs[0]['unit_price'])->toBe(6.0);
        expect((float) $pkgs[0]['total_cost'])->toBe(72.0);
        expect((float) $pkgs[1]['unit_price'])->toBe(8.5);
        expect((float) $pkgs[1]['total_cost'])->toBe(85.0);
        expect((float) $pkgs[2]['unit_price'])->toBe(4.5);
        expect((float) $pkgs[2]['total_cost'])->toBe(18.0);
        $sumRowCosts = round(array_sum(array_map(fn ($r) => (float) $r['total_cost'], $pkgs)), 2);
        expect($sumRowCosts)->toBe($expectedTotal);
    };

    // 1. REST POST response
    $assertPackageRowsPricing($createRes->json('production.detail_production_packages'), 175.0);

    // 2. REST GET /api/productions/{id} (also verifies fishery, ship, origin, charge.supplier eager-loading!)
    $showRes = $this->getJson("/api/productions/{$prodId}");
    $showRes->assertStatus(200);
    $assertPackageRowsPricing($showRes->json('production.detail_production_packages'), 175.0);
    expect((float) $showRes->json('production.secondary_packaging_breakdown.total_cost'))->toBe(175.0);
    expect($showRes->json('production.fishery.id'))->toBe($this->fishery->id);
    expect($showRes->json('production.ship.id'))->toBe($this->ship->id);
    expect($showRes->json('production.origin.id'))->toBe($this->origin->id);
    expect($showRes->json('production.charge.supplier.id'))->toBe($this->supplierB->id);

    // 3. REST GET /api/productions (with single-day SQLite date range + charge.supplier!)
    $indexRes = $this->getJson('/api/productions?date_start=2026-06-01&date_end=2026-06-01');
    $indexRes->assertStatus(200);
    $listed = collect($indexRes->json('productions'))->firstWhere('id', $prodId);
    expect($listed)->not->toBeNull();
    $assertPackageRowsPricing($listed['detail_production_packages'], 175.0);
    expect($listed['charge']['supplier']['id'])->toBe($this->supplierB->id);

    // 4. GraphQL production(id)
    $gqlSingle = <<<'GQL'
query($id: ID!) {
    production(id: $id) {
        id
        total_secondary_packaging_cost
        secondary_packaging_breakdown
        detail_production_packages {
            id
            package_type_id
            consumed_quantity
            unit_price
            total_cost
            warehouse_id
            notes
        }
    }
}
GQL;
    $gqlSingleRes = $this->postJson('/api/graphql', [
        'query' => $gqlSingle,
        'variables' => ['id' => (string) $prodId],
    ]);
    $gqlSingleRes->assertStatus(200);
    expect($gqlSingleRes->json('errors'))->toBeNull();
    $assertPackageRowsPricing($gqlSingleRes->json('data.production.detail_production_packages'), 175.0);

    // 5. GraphQL productions list
    $gqlList = <<<'GQL'
query {
    productions(date_start: "2026-06-01", date_end: "2026-06-01") {
        id
        total_secondary_packaging_cost
        detail_production_packages {
            id
            consumed_quantity
            unit_price
            total_cost
        }
    }
}
GQL;
    $gqlListRes = $this->postJson('/api/graphql', ['query' => $gqlList]);
    $gqlListRes->assertStatus(200);
    expect($gqlListRes->json('errors'))->toBeNull();
    $gqlRow = collect($gqlListRes->json('data.productions'))->firstWhere('id', (string) $prodId);
    expect($gqlRow)->not->toBeNull();
    $assertPackageRowsPricing($gqlRow['detail_production_packages'], 175.0);

    // 6. Transient pricing properties NEVER dirty DB save()
    $pkgModel = DetailProductionPackage::where('production_id', $prodId)->firstOrFail();
    $pkgModel->setResolvedPricing(99.99, 999.99);
    expect($pkgModel->unit_price)->toBe(99.99);
    expect($pkgModel->total_cost)->toBe(999.99);
    $pkgModel->notes = 'Updated safely';
    expect($pkgModel->save())->toBeTrue();
    $pkgModel->clearResolvedPricing();
    expect($pkgModel->unit_price)->toBe(6.0);

    // 7. SecondaryPackagingService::recalculateForDateRange works cleanly with dateUpperBound instance call
    $recalc = SecondaryPackagingService::recalculateForDateRange('2026-06-01', '2026-06-01');
    expect($recalc['productions_count'])->toBe(1);
    expect((float) $recalc['total_secondary_packaging_cost'])->toBe(175.0);
});

// =========================================================================
// 5. CACHE INVALIDATION ON NEW PRODUCTION WITH PACKAGE_DETAILS
// =========================================================================

test('invalidates packaging statistics cache automatically when a new production with package_details is created', function () {
    expect(WarehouseCacheService::isInvalidatingModel('ProductionCategory'))->toBeTrue();

    // Warm the cache (0 records initially)
    $versionBefore = WarehouseCacheService::getVersion();
    $res1 = $this->getJson('/api/productions/packaging-statistics?date_start=2026-07-01&date_end=2026-07-31');
    $res1->assertStatus(200);
    expect((float) $res1->json('summary.total_consumed_quantity'))->toBe(0.0);

    // Create a new production with package_details via API
    $createRes = $this->postJson('/api/productions', [
        'date' => '2026-07-15',
        'production_category_id' => $this->prodCatFreezing->id,
        'supplier_id' => $this->supplierA->id,
        'production_tracking_number' => ['PROD-CACHE-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatOutput->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 400,
                'unit_price' => 15,
                'total_price' => 6000,
                'warehouse_id' => $this->fishChamberCompany->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 25,
                'multiplier' => 2, // consumed = 50 @ 6.0 = 300.0
                'warehouse_id' => $this->pkgWarehouseMain->id,
            ],
        ],
    ]);
    $createRes->assertStatus(201);

    // Cache version MUST have bumped and subsequent read MUST return fresh stats immediately!
    expect(WarehouseCacheService::getVersion())->toBeGreaterThan($versionBefore);

    $res2 = $this->getJson('/api/productions/packaging-statistics?date_start=2026-07-01&date_end=2026-07-31');
    $res2->assertStatus(200);
    expect((float) $res2->json('summary.total_consumed_quantity'))->toBe(50.0);
    expect((float) $res2->json('summary.total_cost'))->toBe(300.0);
    expect($res2->json('summary.top_partner.partner_name'))->toBe('Armement Atlantique');
});

// =========================================================================
// 6. ALL-TIME (`all=1`) UNCONDITIONAL DATE-BOUND CLEARING VS CURRENT-YEAR DEFAULT
// =========================================================================

test('all=1 unconditionally clears date bounds to include prior-year records while omitting all defaults to current year', function () {
    $todayYmd = now()->format('Y-m-d');
    $yearStartYmd = now()->startOfYear()->format('Y-m-d');

    // Prior-year production (2024-06-10) -> 40 cartons @ 6.0 = 240 MAD
    $prodPriorYear = Production::create([
        'date' => '2024-06-10',
        'production_category_id' => $this->prodCatFreezing->id,
        'supplier_id' => $this->supplierA->id,
        'production_tracking_number' => ['PROD-2024-HIST'],
        'total_weight' => 800,
        'total_price' => 8000,
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodPriorYear->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 40,
        'multiplier' => 1,
        'consumed_quantity' => 40,
        'warehouse_id' => $this->pkgWarehouseMain->id,
    ]);

    // Current-year production -> 20 cartons @ 6.0 = 120 MAD
    $prodCurrentYear = Production::create([
        'date' => $todayYmd,
        'production_category_id' => $this->prodCatFreezing->id,
        'supplier_id' => $this->supplierB->id,
        'production_tracking_number' => ['PROD-CURR-YR'],
        'total_weight' => 400,
        'total_price' => 4000,
    ]);
    DetailProductionPackage::create([
        'production_id' => $prodCurrentYear->id,
        'package_type_id' => $this->pkgCarton->id,
        'nbr_box' => 20,
        'multiplier' => 1,
        'consumed_quantity' => 20,
        'warehouse_id' => $this->pkgWarehouseMain->id,
    ]);

    // 1. Default call (omitting `all`, `date_start`, `date_end`) -> defaults to current year and EXCLUDES 2024-06-10
    $resDefault = $this->getJson('/api/productions/packaging-statistics');
    $resDefault->assertStatus(200);
    expect($resDefault->json('filters.all'))->toBeFalse();
    expect($resDefault->json('filters.date_start'))->toBe($yearStartYmd);
    expect($resDefault->json('filters.date_end'))->toBe($todayYmd);
    expect((float) $resDefault->json('summary.total_consumed_quantity'))->toBe(20.0);
    expect($resDefault->json('summary.productions_count'))->toBe(1);

    // 2. `?all=1` clears date bounds and includes BOTH 2024-06-10 and current-year record (40 + 20 = 60)
    $resAll = $this->getJson('/api/productions/packaging-statistics?all=1');
    $resAll->assertStatus(200);
    expect($resAll->json('filters.all'))->toBeTrue();
    expect($resAll->json('filters.date_start'))->toBeNull();
    expect($resAll->json('filters.date_end'))->toBeNull();
    expect((float) $resAll->json('summary.total_consumed_quantity'))->toBe(60.0);
    expect($resAll->json('summary.productions_count'))->toBe(2);

    // 3. `?all=1` ALSO unconditionally clears explicit `date_start`/`date_end` if passed alongside `all=1`
    $resAllWithDates = $this->getJson("/api/productions/packaging-statistics?all=1&date_start={$yearStartYmd}&date_end={$todayYmd}");
    $resAllWithDates->assertStatus(200);
    expect($resAllWithDates->json('filters.all'))->toBeTrue();
    expect($resAllWithDates->json('filters.date_start'))->toBeNull();
    expect($resAllWithDates->json('filters.date_end'))->toBeNull();
    expect((float) $resAllWithDates->json('summary.total_consumed_quantity'))->toBe(60.0);
    expect($resAllWithDates->json('summary.productions_count'))->toBe(2);
});
