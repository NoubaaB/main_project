<?php

use App\Models\Client;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\SejourRate;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);
    FishTypeWap::clearCachedRules();
    Cache::forget('auth_bootstrap_data');

    $this->category = WarehouseCategory::create([
        'name' => 'Tunnel & Froid',
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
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
});

test('partner creation and update create, disambiguate, rename, and add multiple linked third_party chambers', function () {
    // 1. Create Client with auto-created chamber + custom name
    $clientRes = $this->postJson('/api/clients', [
        'name' => 'Oceanis Client SA',
        'create_chamber' => true,
        'chamber_name' => 'Chambre Oceanis A',
        'chamber_category_id' => $this->category->id,
        'chamber_has_sejour' => true,
    ]);
    $clientRes->assertStatus(201);
    $client = $clientRes->json('client');
    $createdWh = $clientRes->json('created_warehouse');

    expect($createdWh)->not->toBeNull();
    expect($createdWh['name'])->toBe('Chambre Oceanis A');
    expect($createdWh['stock_type'])->toBe('third_party');
    expect((int) $createdWh['client_id'])->toBe((int) $client['id']);
    expect($createdWh['has_sejour'])->toBeTrue();
    expect($client['warehouses'])->toHaveCount(1);
    expect($clientRes->json('summary_snackbar.model'))->toBe('Client');

    // 2. Update client: rename existing chamber + add a second chamber
    $updRes = $this->putJson("/api/clients/{$client['id']}", [
        'name' => 'Oceanis Client SA',
        'chambers' => [
            [
                'id' => $createdWh['id'],
                'name' => 'Chambre Oceanis Renamed',
                'has_sejour' => true,
            ],
            [
                'name' => 'Chambre Oceanis B',
                'has_sejour' => false,
                'warehouse_category_id' => $this->category->id,
            ],
        ],
    ]);
    $updRes->assertStatus(200);
    expect($updRes->json('client.warehouses'))->toHaveCount(2);
    $names = collect($updRes->json('client.warehouses'))->pluck('name')->all();
    expect($names)->toContain('Chambre Oceanis Renamed', 'Chambre Oceanis B');

    // 3. Supplier with colliding chamber name disambiguates automatically
    Warehouse::create(['name' => 'Atlas Fournisseur', 'stock_type' => 'company']);

    $supRes = $this->postJson('/api/suppliers', [
        'name' => 'Atlas Fournisseur',
        'create_chamber' => true,
    ]);
    $supRes->assertStatus(201);
    $supWh = $supRes->json('created_warehouse');
    expect($supWh['name'])->toBe('Atlas Fournisseur (2)');
    expect($supWh['stock_type'])->toBe('third_party');
    expect((int) $supWh['supplier_id'])->toBe((int) $supRes->json('supplier.id'));

    // 4. Auth bootstrap /api/me includes partner relations & sejourRates
    $meRes = $this->getJson('/api/me');
    $meRes->assertStatus(200);
    $bootstrapClient = collect($meRes->json('clients'))->firstWhere('id', $client['id']);
    expect($bootstrapClient['warehouses'])->toHaveCount(2);
    $bootstrapWh = collect($meRes->json('warehouses'))->firstWhere('id', $createdWh['id']);
    expect($bootstrapWh['client']['name'])->toBe('Oceanis Client SA');
    expect(array_key_exists('sejour_rates', $bootstrapWh))->toBeTrue();
});

test('warehouse CRUD normalizes client stock_type and clears partner links when switched to company', function () {
    $client = Client::create(['name' => 'Client Normalization']);

    $res = $this->postJson('/api/warehouses', [
        'name' => 'Chambre Client Norm',
        'stock_type' => 'client',
        'client_id' => $client->id,
        'has_sejour' => true,
    ]);
    $res->assertStatus(201);
    $wh = $res->json('warehouse');
    expect($wh['stock_type'])->toBe('third_party');
    expect((int) $wh['client_id'])->toBe((int) $client->id);
    expect($wh['client']['name'])->toBe('Client Normalization');

    // Switch back to company => clears client_id & supplier_id
    $upd = $this->putJson("/api/warehouses/{$wh['id']}", [
        'name' => 'Chambre Client Norm',
        'stock_type' => 'company',
    ]);
    $upd->assertStatus(200);
    expect($upd->json('warehouse.stock_type'))->toBe('company');
    expect($upd->json('warehouse.client_id'))->toBeNull();
    expect($upd->json('warehouse.supplier_id'))->toBeNull();
});

test('global and chamber WAP rules support auto, ongoing, dated, and historical valuation modes with 4-tier precedence', function () {
    $companyWh1 = Warehouse::create([
        'name' => 'Societe Ch1',
        'stock_type' => 'company',
        'has_sejour' => true,
    ]);
    $companyWh2 = Warehouse::create([
        'name' => 'Societe Ch2',
        'stock_type' => 'company',
        'has_sejour' => false,
    ]);
    $client = Client::create(['name' => 'Client Tiers SARL']);
    $clientWh = Warehouse::create([
        'name' => 'Chambre Tiers 1',
        'stock_type' => 'third_party',
        'client_id' => $client->id,
        'has_sejour' => true,
    ]);

    // Global ongoing rule (warehouse_id = null, date_end = null) via API
    $wapGlobalOngoingRes = $this->postJson("/api/fish-types/{$this->sardine->id}/waps", [
        'warehouse_id' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'wap' => 14.00,
    ]);
    $wapGlobalOngoingRes->assertStatus(201);
    expect($wapGlobalOngoingRes->json('wap.warehouse_id'))->toBeNull();
    expect($wapGlobalOngoingRes->json('wap.is_ongoing'))->toBeTrue();
    expect($wapGlobalOngoingRes->json('wap.scope'))->toBe('global');

    // Global dated rule for May 2026
    $this->postJson("/api/fish-types/{$this->sardine->id}/waps", [
        'warehouse_id' => '',
        'date_start' => '2026-05-01',
        'date_end' => '2026-05-31',
        'wap' => 16.50,
    ])->assertStatus(201);

    // Chamber-specific ongoing rule on Ch1
    $this->postJson("/api/fish-types/{$this->sardine->id}/waps", [
        'warehouse_id' => $companyWh1->id,
        'date_start' => '2026-02-01',
        'date_end' => null,
        'wap' => 18.00,
    ])->assertStatus(201);

    // Chamber-specific dated rule on Ch1 for May 10..20
    $this->postJson("/api/fish-types/{$this->sardine->id}/waps", [
        'warehouse_id' => $companyWh1->id,
        'date_start' => '2026-05-10',
        'date_end' => '2026-05-20',
        'wap' => 21.00,
    ])->assertStatus(201);

    // Check 4-tier precedence in FishTypeWap
    // May 15 on Ch1 -> chamber dated (21.00)
    expect(FishTypeWap::getWapForFishType($this->sardine->id, $companyWh1->id, '2026-05-15', 'auto'))->toBe(21.0);
    // May 25 on Ch1 -> chamber ongoing (18.00) beats global dated (16.50)
    expect(FishTypeWap::getWapForFishType($this->sardine->id, $companyWh1->id, '2026-05-25', 'auto'))->toBe(18.0);
    // May 15 on Ch2 -> global dated (16.50)
    expect(FishTypeWap::getWapForFishType($this->sardine->id, $companyWh2->id, '2026-05-15', 'auto'))->toBe(16.5);
    // June 05 on Ch2 -> global ongoing (14.00)
    expect(FishTypeWap::getWapForFishType($this->sardine->id, $companyWh2->id, '2026-06-05', 'auto'))->toBe(14.0);
    // Ongoing mode on Ch1 on May 15 -> skips dated 21.00, returns chamber ongoing (18.00)
    expect(FishTypeWap::getWapForFishType($this->sardine->id, $companyWh1->id, '2026-05-15', 'ongoing'))->toBe(18.0);
    // Dated mode on Ch2 on June 05 -> no dated rule active -> null (historical fallback)
    expect(FishTypeWap::getWapForFishType($this->sardine->id, $companyWh2->id, '2026-06-05', 'dated'))->toBeNull();
    // Third-party chamber does NOT inherit global Company Stock rule
    expect(FishTypeWap::getWapForFishType($this->sardine->id, $clientWh->id, '2026-05-15', 'auto'))->toBeNull();

    // Seed balances (note: create balances BEFORE asserting dynamic valuation changes)
    // Lot 1 in Company Ch1: Sardine 1000kg, historical unit_price 10.00 (entered 2026-05-06 => 10 inclusive days on 2026-05-15)
    WarehouseBalance::create([
        'warehouse_id' => $companyWh1->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'LOT-C1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-06',
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 10.0,
        'total_price' => 10000,
        'source_type' => 'DetailCharge',
        'source_id' => 1,
        'is_finished' => false,
    ]);

    // Lot 2 in Company Ch2: Mackerel (NO WAP rule) 500kg, historical 12.00 = 6000 MAD
    WarehouseBalance::create([
        'warehouse_id' => $companyWh2->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->mackerel->id,
        'reception_tracking_number' => 'LOT-C2',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-06',
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 25,
        'unit_price' => 12.0,
        'total_price' => 6000,
        'source_type' => 'DetailCharge',
        'source_id' => 2,
        'is_finished' => false,
    ]);

    // Lot 3 in Client Ch1: Sardine 2000kg, declared 9.00 = 18000 MAD (client stock, must NOT enter company_valuation)
    WarehouseBalance::create([
        'warehouse_id' => $clientWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'LOT-CL1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-05-11',
        'total_weight' => 2000,
        'remaining_weight' => 2000,
        'package_count' => 100,
        'unit_price' => 9.0,
        'total_price' => 18000,
        'source_type' => 'DetailCharge',
        'source_id' => 3,
        'is_finished' => false,
    ]);

    // Configure Séjour on BOTH Company Ch1 (ongoing) AND Client Ch1 (dated)
    SejourRate::create([
        'warehouse_id' => $companyWh1->id,
        'start_date' => '2026-01-01',
        'end_date' => null,
        'daily_rate_per_kg' => 0.05,
        'service_unit_price' => 0.20,
        'weight_unit' => 1000,
    ]);

    SejourRate::create([
        'warehouse_id' => $clientWh->id,
        'start_date' => '2026-05-01',
        'end_date' => '2026-05-31',
        'daily_rate_per_kg' => 0.08,
        'service_unit_price' => 0.30,
        'weight_unit' => 1000,
    ]);

    // Evaluate on refDate = 2026-05-15 in 'auto' mode
    $resAuto = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&valuation_mode=auto');
    $resAuto->assertStatus(200);
    $summary = $resAuto->json('summary');

    // Company weight: 1000 + 500 = 1500; Client weight: 2000
    expect((float) $summary['company_weight'])->toBe(1500.0);
    expect((float) $summary['third_party_weight'])->toBe(2000.0);
    // Company valuation: Ch1 (1000 * 21.00 = 21000) + Ch2 (500 * 12.00 = 6000) = 27000
    expect((float) $summary['company_valuation'])->toBe(27000.0);
    // Client valuation kept separate: 2000 * 9.00 = 18000
    expect((float) $summary['third_party_valuation'])->toBe(18000.0);
    expect((float) $summary['client_valuation'])->toBe(18000.0);
    // WAP configured % on company stock: 1000 / 1500 = 66.7%
    expect((float) $summary['wap_configured_pct'])->toBe(66.7);
    expect((float) $summary['historical_fallback_pct'])->toBe(33.3);
    // Séjour amounts:
    // Company Ch1: 1000kg * 10 days (May 6..15 inclusive) * 0.05 = 500.00
    // Client Ch1: 2000kg * 5 days (May 11..15 inclusive) * 0.08 = 800.00
    expect((float) $summary['company_sejour_amount'])->toBe(500.0);
    expect((float) $summary['client_sejour_amount'])->toBe(800.0);
    expect((float) $summary['total_sejour_amount'])->toBe(1300.0);
    expect($summary['sejour_chambers_count'])->toBe(2);

    // Evaluate in 'ongoing' mode on 2026-05-15 => Ch1 uses 18.00 (18000) + Ch2 (6000) = 24000
    $resOngoing = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&valuation_mode=ongoing');
    $resOngoing->assertStatus(200);
    expect((float) $resOngoing->json('summary.company_valuation'))->toBe(24000.0);

    // Evaluate in 'historical' mode => Ch1 uses historical balance price
    // Note: WarehouseBalance::creating applied active WAP on insert (21.00), so let's verify historical matches balance->unit_price * weight
    $resHist = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&valuation_mode=historical');
    $resHist->assertStatus(200);
    expect((float) $resHist->json('summary.wap_configured_pct'))->toBe(0.0);
    expect((float) $resHist->json('summary.company_valuation_delta'))->toBe(0.0);

    // Filter by stock_regime=company vs third_party and client_id
    $resCompanyOnly = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-05-15&stock_regime=company');
    $resCompanyOnly->assertStatus(200);
    expect($resCompanyOnly->json('chambers'))->toHaveCount(2);
    expect((float) $resCompanyOnly->json('summary.third_party_weight'))->toBe(0.0);

    $resClientOnly = $this->getJson("/api/warehouses/hierarchical-stock?date=2026-05-15&stock_regime=third_party&client_id={$client->id}");
    $resClientOnly->assertStatus(200);
    expect($resClientOnly->json('chambers'))->toHaveCount(1);
    expect($resClientOnly->json('chambers.0.client_name'))->toBe('Client Tiers SARL');
    expect($resClientOnly->json('chambers.0.sejour_status'))->toBe('dated');
    expect((float) $resClientOnly->json('chambers.0.sejour_amount'))->toBe(800.0);

    // Verify chambersOverview, speciesOverview, stockParLot, and GraphQL parity
    $chOverview = $this->getJson('/api/warehouses/chambers-overview?date=2026-05-15&valuation_mode=auto&stock_regime=company');
    $chOverview->assertStatus(200);
    expect($chOverview->json('chambers'))->toHaveCount(2);
    $ch1Overview = collect($chOverview->json('chambers'))->firstWhere('id', $companyWh1->id);
    expect((float) $ch1Overview['valuation'])->toBe(21000.0);
    expect((float) $ch1Overview['sejour_amount'])->toBe(500.0);
    expect($ch1Overview['sejour_status'])->toBe('ongoing');

    $spOverview = $this->getJson('/api/warehouses/species-overview?date=2026-05-15&valuation_mode=ongoing&stock_regime=company');
    $spOverview->assertStatus(200);
    $sardineSp = collect($spOverview->json('species'))->firstWhere('stockable_id', $this->sardine->id);
    expect((float) $sardineSp['total_valuation'])->toBe(18000.0);
    expect((float) $sardineSp['configured_wap'])->toBe(18.0);
    expect($sardineSp['wap_source'])->toBe('ongoing');

    $lotRes = $this->getJson('/api/warehouses/stock-par-lot?date=2026-05-15&valuation_mode=auto&stock_regime=third_party');
    $lotRes->assertStatus(200);
    expect($lotRes->json('lots'))->toHaveCount(1);
    expect((float) $lotRes->json('lots.0.sejour_amount'))->toBe(800.0);
    expect((float) $lotRes->json('summary.client_sejour_amount'))->toBe(800.0);

    // GraphQL parity query
    $gqlQuery = 'query($date: String, $mode: String, $regime: String) {
        hierarchicalStock(date: $date, valuation_mode: $mode, stock_regime: $regime) {
            valuation_mode
            summary {
                company_weight
                third_party_weight
                company_valuation
                third_party_valuation
                company_sejour_amount
                client_sejour_amount
                total_sejour_amount
                wap_configured_pct
            }
            chambers {
                id
                stock_regime
                client_name
                sejour_status
                sejour_amount
                species {
                    configured_wap
                    wap_source
                    wap_scope
                }
            }
        }
    }';
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gqlQuery,
        'variables' => ['date' => '2026-05-15', 'mode' => 'auto', 'regime' => 'all'],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();
    expect((float) $gqlRes->json('data.hierarchicalStock.summary.company_valuation'))->toBe(27000.0);
    expect((float) $gqlRes->json('data.hierarchicalStock.summary.total_sejour_amount'))->toBe(1300.0);
});

test('historical valuation delta, supplier chamber filter, warehouse index filters, and WAP rule update/delete work cleanly', function () {
    $supplier = Supplier::create(['name' => 'Armement Sud']);
    $companyWh = Warehouse::create([
        'name' => 'Chambre Compagnie Delta',
        'stock_type' => 'company',
        'has_sejour' => false,
    ]);
    $supplierWh = Warehouse::create([
        'name' => 'Chambre Armement Sud',
        'stock_type' => 'third_party',
        'supplier_id' => $supplier->id,
        'has_sejour' => true,
    ]);

    SejourRate::create([
        'warehouse_id' => $supplierWh->id,
        'start_date' => '2026-01-01',
        'end_date' => null,
        'daily_rate_per_kg' => 0.04,
        'service_unit_price' => 0.15,
        'weight_unit' => 1000,
    ]);

    // Balance entered BEFORE any WAP rule exists => recorded unit_price = 10.00 => historical_valuation = 10,000 MAD
    WarehouseBalance::create([
        'warehouse_id' => $companyWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'LOT-HIST-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-06-01',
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
        'warehouse_id' => $supplierWh->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->mackerel->id,
        'reception_tracking_number' => 'LOT-SUP-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-06-01',
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 25,
        'unit_price' => 8.0,
        'total_price' => 4000,
        'source_type' => 'DetailCharge',
        'source_id' => 11,
        'is_finished' => false,
    ]);

    // Now add a global dated WAP rule of 15.00 MAD/kg
    $wapCreate = $this->postJson("/api/fish-types/{$this->sardine->id}/waps", [
        'warehouse_id' => null,
        'date_start' => '2026-06-01',
        'date_end' => '2026-06-30',
        'wap' => 15.00,
    ]);
    $wapCreate->assertStatus(201);
    $wapId = $wapCreate->json('wap.id');

    // Auto mode => 15,000 MAD vs 10,000 MAD historical => delta = +5,000 MAD
    $resAuto = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-06-10&valuation_mode=auto&stock_regime=company');
    $resAuto->assertStatus(200);
    expect((float) $resAuto->json('summary.company_valuation'))->toBe(15000.0);
    expect((float) $resAuto->json('summary.company_historical_valuation'))->toBe(10000.0);
    expect((float) $resAuto->json('summary.company_valuation_delta'))->toBe(5000.0);

    // Historical mode => 10,000 MAD, delta = 0
    $resHist = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-06-10&valuation_mode=historical&stock_regime=company');
    $resHist->assertStatus(200);
    expect((float) $resHist->json('summary.company_valuation'))->toBe(10000.0);
    expect((float) $resHist->json('summary.company_valuation_delta'))->toBe(0.0);

    // Update rule to ongoing with is_ongoing=true and new wap 17.00
    $wapUpd = $this->putJson("/api/fish-type-waps/{$wapId}", [
        'warehouse_id' => null,
        'date_start' => '2026-06-01',
        'is_ongoing' => true,
        'wap' => 17.00,
    ]);
    $wapUpd->assertStatus(200);
    expect($wapUpd->json('wap.is_ongoing'))->toBeTrue();
    expect($wapUpd->json('wap.date_end'))->toBeNull();

    $resOngoing = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-06-10&valuation_mode=ongoing&stock_regime=company');
    $resOngoing->assertStatus(200);
    expect((float) $resOngoing->json('summary.company_valuation'))->toBe(17000.0);
    expect((float) $resOngoing->json('summary.company_valuation_delta'))->toBe(7000.0);

    // Filter by supplier_id in hierarchicalStock & index
    $supFilterRes = $this->getJson("/api/warehouses/hierarchical-stock?date=2026-06-10&supplier_id={$supplier->id}");
    $supFilterRes->assertStatus(200);
    expect($supFilterRes->json('chambers'))->toHaveCount(1);
    expect($supFilterRes->json('chambers.0.supplier_name'))->toBe('Armement Sud');
    // 500kg * 10 days (June 1..10 inclusive) * 0.04 = 200.00
    expect((float) $supFilterRes->json('chambers.0.sejour_amount'))->toBe(200.0);

    $idxRes = $this->getJson("/api/warehouses?stock_type=client&supplier_id={$supplier->id}");
    $idxRes->assertStatus(200);
    expect($idxRes->json('warehouses'))->toHaveCount(1);
    expect($idxRes->json('warehouses.0.supplier.name'))->toBe('Armement Sud');
    expect($idxRes->json('warehouses.0.sejour_rates'))->toHaveCount(1);

    // Delete WAP rule -> returns to historical fallback
    $this->deleteJson("/api/fish-type-waps/{$wapId}")->assertStatus(200);
    $resAfterDel = $this->getJson('/api/warehouses/hierarchical-stock?date=2026-06-10&valuation_mode=auto&stock_regime=company');
    $resAfterDel->assertStatus(200);
    expect((float) $resAfterDel->json('summary.company_valuation'))->toBe(10000.0);
    expect((float) $resAfterDel->json('summary.wap_configured_pct'))->toBe(0.0);
});
