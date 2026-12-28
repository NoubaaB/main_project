<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishProcessType;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Observers\ModelChangeObserver;
use App\Support\DetailTotalsSummaryHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    ModelChangeObserver::resetMutes();
    Event::fake([ModelChanged::class]);

    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);

    $this->supplier = Supplier::create(['name' => 'Atlantic Catch SARL']);
    $this->client = Client::create(['name' => 'Europa Cold Imports SA']);

    $this->chargeCategory = ChargeCategory::create([
        'name' => 'Reception Poisson',
        'is_production' => true,
        'is_allow_negative' => false,
    ]);
    $this->detailChargeCategory = DetailChargeCategory::create([
        'name_fr' => 'Detail Charge Poisson',
        'name_en' => 'Fish Charge Detail',
        'name_es' => 'Detalle Carga Pescado',
        'charge_category_id' => $this->chargeCategory->id,
    ]);

    $this->prodCategory = ProductionCategory::create(['name' => 'Congelation Ligne B']);
    $this->detailProdCategory = DetailProductionCategory::create([
        'name_fr' => 'Detail Production Fini',
        'name_en' => 'Finished Production Detail',
        'name_es' => 'Detalle Produccion Terminado',
        'production_category_id' => $this->prodCategory->id,
    ]);

    $this->shipCategory = ShippingCategory::create(['name' => 'Expedition Export']);
    $this->detailShipCategory = DetailShippingCategory::create([
        'name_fr' => 'Detail Expedition',
        'name_en' => 'Shipping Detail',
        'name_es' => 'Detalle Envio',
        'shipping_category_id' => $this->shipCategory->id,
    ]);

    $this->warehouse = Warehouse::create([
        'name' => 'Chambre Froide Principale',
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
    ]);

    $this->ptEntier = FishProcessType::create([
        'name' => 'Entier',
        'description' => 'Whole fish',
        'productivity_color' => '#4CAF50',
    ]);
    $this->ptHgt = FishProcessType::create([
        'name' => 'HGT',
        'description' => 'Headed Gutted Tailed',
        'productivity_color' => '#FF9800',
    ]);
    $this->ptFilet = FishProcessType::create([
        'name' => 'Filet',
        'description' => 'Fillet',
        'productivity_color' => '#2196F3',
    ]);

    $this->fishEntier = FishType::create([
        'name_fr' => 'Sardine Entiere',
        'name_en' => 'Whole Sardine',
        'name_es' => 'Sardina Entera',
        'name_in_invoice' => 'SARDINE ENTIERE',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptEntier->id,
    ]);
    $this->fishHgt = FishType::create([
        'name_fr' => 'Maquereau HGT',
        'name_en' => 'Mackerel HGT',
        'name_es' => 'Caballa HGT',
        'name_in_invoice' => 'MAQUEREAU HGT',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptHgt->id,
    ]);
    $this->fishFilet = FishType::create([
        'name_fr' => 'Sardine Filet',
        'name_en' => 'Sardine Fillet',
        'name_es' => 'Filete Sardina',
        'name_in_invoice' => 'SARDINE FILET',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptFilet->id,
    ]);
    $this->fishDeletedHgt = FishType::create([
        'name_fr' => 'Maquereau HGT Supprime',
        'name_en' => 'Deleted Mackerel HGT',
        'name_es' => 'Caballa HGT Eliminada',
        'name_in_invoice' => 'DELETED HGT',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptHgt->id,
    ]);
    $this->fishDeletedHgt->delete();

    $this->guanoType = GuanoType::create([
        'name_fr' => 'Guano Farine',
        'name_en' => 'Guano Meal',
        'name_es' => 'Harina Guano',
        'name_in_invoice' => 'GUANO FARINE',
        'process' => 'Entier',
    ]);

    $this->packageType = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => '20KG Box',
        'name_es' => 'Caja 20KG',
        'name_in_invoice' => 'CARTON 20KG',
        'size' => 20,
    ]);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

function createSummaryScopedUser(array $permissions): User
{
    $role = Role::create([
        'name' => 'SummaryRole-' . implode('-', $permissions) . '-' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

function assertSummaryMatches(array $actual, array $expected): void
{
    expect($actual['record_count'])->toBe($expected['record_count']);
    expect($actual['detail_count'])->toBe($expected['detail_count']);
    expect((float) $actual['total_weight'])->toBe((float) $expected['total_weight']);
    expect((float) $actual['total_weight_invoice'])->toBe((float) $expected['total_weight_invoice']);
    expect((float) $actual['total_price'])->toBe((float) $expected['total_price']);
    expect((float) $actual['total_secondary_packaging_cost'])->toBe((float) $expected['total_secondary_packaging_cost']);
    expect((float) $actual['total_boxes'])->toBe((float) $expected['total_boxes']);
    expect($actual['is_detail_filtered'])->toBe($expected['is_detail_filtered']);
}

// =========================================================================
// 1. UNFILTERED + SINGLE/MULTI FILTERED MIXED-DETAIL SUMMARIES (REST & GQL)
// =========================================================================

test('Charge REST and GraphQL summaries match all details unfiltered and only matching details under single/multi fish_process_type filters while keeping parent totals intact', function () {
    $today = now()->format('Y-m-d');
    $priorYearDate = now()->subYear()->startOfYear()->addDays(15)->format('Y-m-d');

    // Mixed Charge 1 (current year)
    $charge1 = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 0,
        'total_weight_invoice' => 0,
        'total_price' => 0,
    ]);
    // Entier (alias): w=500.25, wi=490.10, p=5002.50, boxes=25
    DetailCharge::create([
        'charge_id' => $charge1->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 500.25,
        'weight_invoice' => 490.10,
        'unit_price' => 10.00,
        'total_price' => 5002.50,
        'nbr_box' => 25,
    ]);
    // HGT (alias): w=300.50, wi=295.00, p=3606.00, boxes=15.5
    DetailCharge::create([
        'charge_id' => $charge1->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 300.50,
        'weight_invoice' => 295.00,
        'unit_price' => 12.00,
        'total_price' => 3606.00,
        'nbr_box' => 15.5,
    ]);
    // Filet (legacy FQCN): w=200.00, wi=190.25, p=3800.00, boxes=10
    DetailCharge::create([
        'charge_id' => $charge1->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 200.00,
        'weight_invoice' => 190.25,
        'unit_price' => 19.00,
        'total_price' => 3800.00,
        'nbr_box' => 10,
    ]);
    // Guano: w=150.00, wi=150.00, p=600.00, boxes=0
    DetailCharge::create([
        'charge_id' => $charge1->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 150.00,
        'weight_invoice' => 150.00,
        'unit_price' => 4.00,
        'total_price' => 600.00,
        'nbr_box' => 0,
    ]);
    // Soft-deleted FishType(HGT) - must be excluded when filtering by HGT, included unfiltered
    DetailCharge::create([
        'charge_id' => $charge1->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishDeletedHgt->id,
        'weight' => 50.00,
        'weight_invoice' => 50.00,
        'unit_price' => 8.00,
        'total_price' => 400.00,
        'nbr_box' => 2,
    ]);
    // Soft-deleted detail row - always excluded
    $deletedDetail = DetailCharge::create([
        'charge_id' => $charge1->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 99.00,
        'weight_invoice' => 99.00,
        'unit_price' => 12.00,
        'total_price' => 1188.00,
        'nbr_box' => 5,
    ]);
    $deletedDetail->delete();

    // Charge 2 (current year, HGT + Package)
    $charge2 = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 0,
        'total_weight_invoice' => 0,
        'total_price' => 0,
    ]);
    DetailCharge::create([
        'charge_id' => $charge2->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishHgt->id,
        'weight' => 120.00,
        'weight_invoice' => 115.50,
        'unit_price' => 11.00,
        'total_price' => 1320.00,
        'nbr_box' => 6,
    ]);
    DetailCharge::create([
        'charge_id' => $charge2->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'weight' => 0,
        'weight_invoice' => 0,
        'nbr_box' => 40,
        'unit_price' => 5.00,
        'total_price' => 200.00,
    ]);

    // Charge 3 (prior year, Entier - tests date range & all=true)
    $chargePrior = Charge::create([
        'date' => $priorYearDate,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 0,
        'total_weight_invoice' => 0,
        'total_price' => 0,
    ]);
    DetailCharge::create([
        'charge_id' => $chargePrior->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 400.00,
        'weight_invoice' => 380.00,
        'unit_price' => 9.00,
        'total_price' => 3600.00,
        'nbr_box' => 20,
    ]);

    $charge1->refresh();
    $charge2->refresh();

    // Expected current-year unfiltered:
    // charge1 active details (5): w=1200.75, wi=1175.35, p=13408.50, boxes=52.5
    // charge2 active details (2): w=120.00,  wi=115.50,  p=1520.00,  boxes=46.0
    $expectedUnfiltered = [
        'record_count' => 2,
        'detail_count' => 7,
        'total_weight' => 1320.75,
        'total_weight_invoice' => 1290.85,
        'total_price' => 14928.50,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 98.5,
        'is_detail_filtered' => false,
    ];

    $resUnfiltered = $this->getJson('/api/charges/get_charges');
    $resUnfiltered->assertStatus(200);
    assertSummaryMatches($resUnfiltered->json('summary'), $expectedUnfiltered);

    // Expected single filter HGT across charge1 + charge2:
    // charge1 HGT: w=300.50, wi=295.00, p=3606.00, boxes=15.5
    // charge2 HGT: w=120.00, wi=115.50, p=1320.00, boxes=6.0
    $expectedHgt = [
        'record_count' => 2,
        'detail_count' => 2,
        'total_weight' => 420.50,
        'total_weight_invoice' => 410.50,
        'total_price' => 4926.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 21.5,
        'is_detail_filtered' => true,
    ];

    $resHgt = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptHgt->id}");
    $resHgt->assertStatus(200);
    assertSummaryMatches($resHgt->json('summary'), $expectedHgt);

    // Verify parent totals on returned records were NOT mutated!
    $returnedCharge1 = collect($resHgt->json('charges'))->firstWhere('id', $charge1->id);
    expect((float) $returnedCharge1['total_weight'])->toBe((float) $charge1->total_weight);
    expect((float) $returnedCharge1['total_weight_invoice'])->toBe((float) $charge1->total_weight_invoice);
    expect((float) $returnedCharge1['total_price'])->toBe((float) $charge1->total_price);

    // Expected multi filter [HGT, Filet]:
    // charge1 HGT + Filet: w=500.50, wi=485.25, p=7406.00, boxes=25.5
    // charge2 HGT:         w=120.00, wi=115.50, p=1320.00, boxes=6.0
    $expectedMulti = [
        'record_count' => 2,
        'detail_count' => 3,
        'total_weight' => 620.50,
        'total_weight_invoice' => 600.75,
        'total_price' => 8726.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 31.5,
        'is_detail_filtered' => true,
    ];

    $resMulti = $this->getJson("/api/charges/get_charges?fish_process_type_ids[]={$this->ptHgt->id}&fish_process_type_ids[]={$this->ptFilet->id}");
    $resMulti->assertStatus(200);
    assertSummaryMatches($resMulti->json('summary'), $expectedMulti);

    // Paginated REST mode also returns matching summary for page items
    $resPage = $this->getJson("/api/charges/get_charges?per_page=1&page=1&fish_process_type_id={$this->ptHgt->id}");
    $resPage->assertStatus(200);
    expect($resPage->json('charges'))->toHaveCount(1);
    expect($resPage->json('summary.record_count'))->toBe(1);
    expect($resPage->json('summary.detail_count'))->toBe(1);
    expect($resPage->json('summary.is_detail_filtered'))->toBeTrue();

    // GraphQL parity across unfiltered, single, multi, date_start/date_end, all:true, and zero-match
    $priorStart = now()->subYear()->startOfYear()->format('Y-m-d');
    $priorEnd = now()->subYear()->endOfYear()->format('Y-m-d');

    $gql = 'query($hgtId: Int, $multiIds: [Int], $priorStart: String, $priorEnd: String, $missingId: Int) {
        unfiltered: chargesDetailSummary {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        singleHgt: chargesDetailSummary(fish_process_type_id: $hgtId) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        multi: chargesDetailSummary(fish_process_type_ids: $multiIds) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        priorYear: chargesDetailSummary(date_start: $priorStart, date_end: $priorEnd) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        allRecords: chargesDetailSummary(all: true) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        zeroMatch: chargesDetailSummary(fish_process_type_id: $missingId) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
    }';

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => [
            'hgtId' => $this->ptHgt->id,
            'multiIds' => [$this->ptHgt->id, $this->ptFilet->id],
            'priorStart' => $priorStart,
            'priorEnd' => $priorEnd,
            'missingId' => 999999,
        ],
    ]);

    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();

    assertSummaryMatches($gqlRes->json('data.unfiltered'), $expectedUnfiltered);
    assertSummaryMatches($gqlRes->json('data.singleHgt'), $expectedHgt);
    assertSummaryMatches($gqlRes->json('data.multi'), $expectedMulti);
    assertSummaryMatches($gqlRes->json('data.priorYear'), [
        'record_count' => 1,
        'detail_count' => 1,
        'total_weight' => 400.0,
        'total_weight_invoice' => 380.0,
        'total_price' => 3600.0,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 20.0,
        'is_detail_filtered' => false,
    ]);
    assertSummaryMatches($gqlRes->json('data.allRecords'), [
        'record_count' => 3,
        'detail_count' => 8,
        'total_weight' => 1720.75,
        'total_weight_invoice' => 1670.85,
        'total_price' => 18528.50,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 118.5,
        'is_detail_filtered' => false,
    ]);
    assertSummaryMatches($gqlRes->json('data.zeroMatch'), [
        'record_count' => 0,
        'detail_count' => 0,
        'total_weight' => 0.0,
        'total_weight_invoice' => 0.0,
        'total_price' => 0.0,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 0.0,
        'is_detail_filtered' => true,
    ]);
});

test('Production REST and GraphQL summaries match all details unfiltered and only matching details under single/multi fish_process_type filters including secondary_packaging_cost while keeping parent totals intact', function () {
    $today = now()->format('Y-m-d');

    $prod1 = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 1050.00,
        'total_price' => 14900.00,
        'total_secondary_packaging_cost' => 420.75,
    ]);
    // Entier (alias)
    DetailProduction::create([
        'production_id' => $prod1->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 400.00,
        'unit_price' => 12.00,
        'total_price' => 4800.00,
        'secondary_packaging_cost' => 120.25,
        'nbr_box' => 20,
    ]);
    // HGT (alias)
    DetailProduction::create([
        'production_id' => $prod1->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 300.00,
        'unit_price' => 15.00,
        'total_price' => 4500.00,
        'secondary_packaging_cost' => 150.50,
        'nbr_box' => 15,
    ]);
    // Filet (FQCN)
    DetailProduction::create([
        'production_id' => $prod1->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 250.00,
        'unit_price' => 20.00,
        'total_price' => 5000.00,
        'secondary_packaging_cost' => 150.00,
        'nbr_box' => 12.5,
    ]);
    // Guano
    DetailProduction::create([
        'production_id' => $prod1->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 100.00,
        'unit_price' => 6.00,
        'total_price' => 600.00,
        'secondary_packaging_cost' => 0.00,
        'nbr_box' => 0,
    ]);

    // Prod 2: Filet only (alias)
    $prod2 = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 180.00,
        'total_price' => 3600.00,
        'total_secondary_packaging_cost' => 75.25,
    ]);
    DetailProduction::create([
        'production_id' => $prod2->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFilet->id,
        'weight' => 180.00,
        'unit_price' => 20.00,
        'total_price' => 3600.00,
        'secondary_packaging_cost' => 75.25,
        'nbr_box' => 9,
    ]);

    $expectedUnfiltered = [
        'record_count' => 2,
        'detail_count' => 5,
        'total_weight' => 1230.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 18500.00,
        'total_secondary_packaging_cost' => 496.00,
        'total_boxes' => 56.5,
        'is_detail_filtered' => false,
    ];

    $expectedFilet = [
        'record_count' => 2,
        'detail_count' => 2,
        'total_weight' => 430.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 8600.00,
        'total_secondary_packaging_cost' => 225.25,
        'total_boxes' => 21.5,
        'is_detail_filtered' => true,
    ];

    $expectedMulti = [
        'record_count' => 2,
        'detail_count' => 3,
        'total_weight' => 730.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 13100.00,
        'total_secondary_packaging_cost' => 375.75,
        'total_boxes' => 36.5,
        'is_detail_filtered' => true,
    ];

    // REST unfiltered
    $resUnfiltered = $this->getJson('/api/productions');
    $resUnfiltered->assertStatus(200);
    assertSummaryMatches($resUnfiltered->json('summary'), $expectedUnfiltered);

    // REST single Filet
    $resFilet = $this->getJson("/api/productions?fish_process_type_id={$this->ptFilet->id}");
    $resFilet->assertStatus(200);
    assertSummaryMatches($resFilet->json('summary'), $expectedFilet);

    // Parent totals remain untouched
    $returnedProd1 = collect($resFilet->json('productions'))->firstWhere('id', $prod1->id);
    expect((float) $returnedProd1['total_weight'])->toBe(1050.0);
    expect((float) $returnedProd1['total_price'])->toBe(14900.0);
    expect((float) $returnedProd1['total_secondary_packaging_cost'])->toBe(420.75);

    // REST multi [HGT, Filet]
    $resMulti = $this->getJson("/api/productions?fish_process_type_ids={$this->ptHgt->id},{$this->ptFilet->id}");
    $resMulti->assertStatus(200);
    assertSummaryMatches($resMulti->json('summary'), $expectedMulti);

    // GraphQL parity
    $gql = 'query($filetId: Int, $multiIds: [Int]) {
        unfiltered: productionsDetailSummary {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        singleFilet: productionsDetailSummary(fish_process_type_id: $filetId) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        multi: productionsDetailSummary(fish_process_type_ids: $multiIds) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
    }';
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => [
            'filetId' => $this->ptFilet->id,
            'multiIds' => [$this->ptHgt->id, $this->ptFilet->id],
        ],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();

    assertSummaryMatches($gqlRes->json('data.unfiltered'), $expectedUnfiltered);
    assertSummaryMatches($gqlRes->json('data.singleFilet'), $expectedFilet);
    assertSummaryMatches($gqlRes->json('data.multi'), $expectedMulti);
});

test('Shipping REST and GraphQL summaries match all details unfiltered and only matching details under single/multi fish_process_type filters while keeping parent totals intact', function () {
    $today = now()->format('Y-m-d');

    $ship1 = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 950.00,
        'total_price' => 19100.00,
    ]);
    // Entier (alias)
    DetailShipping::create([
        'shipping_id' => $ship1->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 400.00,
        'unit_price' => 16.00,
        'total_price' => 6400.00,
        'nbr_box' => 20,
    ]);
    // HGT (FQCN)
    DetailShipping::create([
        'shipping_id' => $ship1->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishHgt->id,
        'weight' => 350.00,
        'unit_price' => 20.00,
        'total_price' => 7000.00,
        'nbr_box' => 17.5,
    ]);
    // Filet (alias)
    DetailShipping::create([
        'shipping_id' => $ship1->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFilet->id,
        'weight' => 200.00,
        'unit_price' => 26.00,
        'total_price' => 5200.00,
        'nbr_box' => 10,
    ]);
    // Service line (NULL stockable)
    DetailShipping::create([
        'shipping_id' => $ship1->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'article_description' => 'Fret maritime',
        'stockable_type' => null,
        'stockable_id' => null,
        'weight' => 0,
        'unit_price' => 0,
        'total_price' => 500.00,
        'nbr_box' => 0,
    ]);

    $ship2 = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 150.00,
        'total_price' => 3000.00,
    ]);
    DetailShipping::create([
        'shipping_id' => $ship2->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 150.00,
        'unit_price' => 20.00,
        'total_price' => 3000.00,
        'nbr_box' => 7.5,
    ]);

    $expectedUnfiltered = [
        'record_count' => 2,
        'detail_count' => 5,
        'total_weight' => 1100.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 22100.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 55.0,
        'is_detail_filtered' => false,
    ];

    $expectedHgt = [
        'record_count' => 2,
        'detail_count' => 2,
        'total_weight' => 500.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 10000.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 25.0,
        'is_detail_filtered' => true,
    ];

    $expectedMulti = [
        'record_count' => 2,
        'detail_count' => 3,
        'total_weight' => 700.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 15200.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 35.0,
        'is_detail_filtered' => true,
    ];

    $resUnfiltered = $this->getJson('/api/shippings/get_shippings');
    $resUnfiltered->assertStatus(200);
    assertSummaryMatches($resUnfiltered->json('summary'), $expectedUnfiltered);

    $resHgt = $this->getJson("/api/shippings/get_shippings?fish_process_type_id={$this->ptHgt->id}");
    $resHgt->assertStatus(200);
    assertSummaryMatches($resHgt->json('summary'), $expectedHgt);

    // Parent totals remain untouched
    $returnedShip1 = collect($resHgt->json('shippings'))->firstWhere('id', $ship1->id);
    expect((float) $returnedShip1['total_weight'])->toBe(950.0);
    expect((float) $returnedShip1['total_price'])->toBe(19100.0);

    $resMulti = $this->getJson("/api/shippings/get_shippings?fish_process_type_ids[]={$this->ptHgt->id}&fish_process_type_ids[]={$this->ptFilet->id}");
    $resMulti->assertStatus(200);
    assertSummaryMatches($resMulti->json('summary'), $expectedMulti);

    $gql = 'query($hgtId: Int, $multiIds: [Int]) {
        unfiltered: shippingsDetailSummary {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        singleHgt: shippingsDetailSummary(fish_process_type_id: $hgtId) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
        multi: shippingsDetailSummary(fish_process_type_ids: $multiIds) {
            record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered
        }
    }';
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => [
            'hgtId' => $this->ptHgt->id,
            'multiIds' => [$this->ptHgt->id, $this->ptFilet->id],
        ],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();

    assertSummaryMatches($gqlRes->json('data.unfiltered'), $expectedUnfiltered);
    assertSummaryMatches($gqlRes->json('data.singleHgt'), $expectedHgt);
    assertSummaryMatches($gqlRes->json('data.multi'), $expectedMulti);
});

// =========================================================================
// 2. CHARGE weight_invoice NULL FALLBACK vs EXPLICIT 0
// =========================================================================

test('Charge weight_invoice null falls back to weight whereas explicit 0 stays 0 in REST, GraphQL, and helper', function () {
    $today = now()->format('Y-m-d');
    $now = now();

    $charge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 570.25,
        'total_weight_invoice' => 430.75,
        'total_price' => 5702.50,
    ]);

    // Insert raw rows directly to preserve genuine NULL weight_invoice (bypassing DetailCharge::booted autofill)
    DB::table('detail_charges')->insert([
        [
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishEntier->id,
            'weight' => 250.25,
            'weight_invoice' => null, // NULL -> must fall back to weight (250.25)
            'unit_price' => 10.00,
            'total_price' => 2502.50,
            'nbr_box' => 12,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishHgt->id,
            'weight' => 120.00,
            'weight_invoice' => 0.00, // Explicit 0 -> MUST stay 0.0 (not 120.0)
            'unit_price' => 10.00,
            'total_price' => 1200.00,
            'nbr_box' => 6,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishFilet->id,
            'weight' => 200.00,
            'weight_invoice' => 180.50, // Explicit value -> 180.50
            'unit_price' => 10.00,
            'total_price' => 2000.00,
            'nbr_box' => 10,
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    $expectedAll = [
        'record_count' => 1,
        'detail_count' => 3,
        'total_weight' => 570.25,
        'total_weight_invoice' => 430.75, // 250.25 + 0.00 + 180.50
        'total_price' => 5702.50,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 28.0,
        'is_detail_filtered' => false,
    ];

    $resAll = $this->getJson('/api/charges/get_charges');
    $resAll->assertStatus(200);
    assertSummaryMatches($resAll->json('summary'), $expectedAll);

    // Filter specifically to HGT (the explicit weight_invoice=0 row)
    $resZeroWi = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptHgt->id}");
    $resZeroWi->assertStatus(200);
    assertSummaryMatches($resZeroWi->json('summary'), [
        'record_count' => 1,
        'detail_count' => 1,
        'total_weight' => 120.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 1200.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 6.0,
        'is_detail_filtered' => true,
    ]);

    // Filter specifically to Entier (the NULL weight_invoice row)
    $resNullWi = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptEntier->id}");
    $resNullWi->assertStatus(200);
    assertSummaryMatches($resNullWi->json('summary'), [
        'record_count' => 1,
        'detail_count' => 1,
        'total_weight' => 250.25,
        'total_weight_invoice' => 250.25,
        'total_price' => 2502.50,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 12.0,
        'is_detail_filtered' => true,
    ]);

    // GraphQL verification
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => 'query($hgtId: Int, $entierId: Int) {
            all: chargesDetailSummary { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered }
            zeroWi: chargesDetailSummary(fish_process_type_id: $hgtId) { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered }
            nullWi: chargesDetailSummary(fish_process_type_id: $entierId) { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered }
        }',
        'variables' => [
            'hgtId' => $this->ptHgt->id,
            'entierId' => $this->ptEntier->id,
        ],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();
    assertSummaryMatches($gqlRes->json('data.all'), $expectedAll);
    expect((float) $gqlRes->json('data.zeroWi.total_weight_invoice'))->toBe(0.0);
    expect((float) $gqlRes->json('data.nullWi.total_weight_invoice'))->toBe(250.25);

    // Direct helper test with empty string '' and explicit '0' / 0
    $direct = DetailTotalsSummaryHelper::summarize([
        [
            'detail_charges' => [
                ['weight' => 80, 'weight_invoice' => '', 'total_price' => 800, 'nbr_box' => 4],
                ['weight' => 60, 'weight_invoice' => '0', 'total_price' => 600, 'nbr_box' => 3],
                ['weight' => 50, 'weight_invoice' => 0, 'total_price' => 500, 'nbr_box' => 2],
            ],
        ],
    ], 'detail_charges', 'charge', false);
    expect($direct['total_weight'])->toBe(190.0);
    expect($direct['total_weight_invoice'])->toBe(80.0);
});

// =========================================================================
// 3. DETAIL total_price NULL FALLBACK: (weight > 0 ? weight : nbr_box) * unit_price
// =========================================================================

test('detail total_price null falls back to (weight > 0 ? weight : nbr_box) * unit_price while preserving explicit 0 across Charge, Production, and Shipping', function () {
    $today = now()->format('Y-m-d');
    $now = now();

    // Charge with DB-null total_price rows (bypassing DetailCharge::booted)
    $charge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 175.50,
        'total_weight_invoice' => 175.50,
        'total_price' => 1713.70,
    ]);
    DB::table('detail_charges')->insert([
        [
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishEntier->id,
            'weight' => 125.50,
            'weight_invoice' => 125.50,
            'nbr_box' => 10,
            'unit_price' => 12.40,
            'total_price' => null, // weight > 0 -> 125.5 * 12.4 = 1556.20
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => 'PackageType',
            'stockable_id' => $this->packageType->id,
            'weight' => 0,
            'weight_invoice' => 0,
            'nbr_box' => 35,
            'unit_price' => 4.50,
            'total_price' => null, // weight == 0 -> nbr_box * unit_price = 35 * 4.5 = 157.50
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishHgt->id,
            'weight' => 50.00,
            'weight_invoice' => 50.00,
            'nbr_box' => 2,
            'unit_price' => 10.00,
            'total_price' => 0.00, // Explicit 0 -> MUST stay 0.0
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    // Production with null total_price rows
    $prod = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 80.00,
        'total_price' => 1220.00,
        'total_secondary_packaging_cost' => 45.00,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 80.00,
        'nbr_box' => 4,
        'unit_price' => 14.00,
        'total_price' => null, // 80 * 14 = 1120.00
        'secondary_packaging_cost' => 45.00,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'weight' => null,
        'nbr_box' => 20,
        'unit_price' => 5.00,
        'total_price' => null, // 20 * 5 = 100.00
        'secondary_packaging_cost' => 0.00,
    ]);

    // Shipping with null total_price rows
    $ship = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 60.00,
        'total_price' => 1290.00,
    ]);
    DetailShipping::create([
        'shipping_id' => $ship->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFilet->id,
        'weight' => 60.00,
        'nbr_box' => 3,
        'unit_price' => 20.00,
        'total_price' => null, // 60 * 20 = 1200.00
    ]);
    DetailShipping::create([
        'shipping_id' => $ship->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'weight' => 0,
        'nbr_box' => 15,
        'unit_price' => 6.00,
        'total_price' => null, // 15 * 6 = 90.00
    ]);

    $chargeRes = $this->getJson('/api/charges/get_charges');
    $chargeRes->assertStatus(200);
    expect((float) $chargeRes->json('summary.total_price'))->toBe(1713.70);
    expect((float) $chargeRes->json('summary.total_boxes'))->toBe(47.0);

    $prodRes = $this->getJson('/api/productions');
    $prodRes->assertStatus(200);
    expect((float) $prodRes->json('summary.total_price'))->toBe(1220.00);
    expect((float) $prodRes->json('summary.total_secondary_packaging_cost'))->toBe(45.00);

    $shipRes = $this->getJson('/api/shippings/get_shippings');
    $shipRes->assertStatus(200);
    expect((float) $shipRes->json('summary.total_price'))->toBe(1290.00);

    // GraphQL parity
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => '{
            chargesDetailSummary { total_price total_boxes }
            productionsDetailSummary { total_price total_secondary_packaging_cost }
            shippingsDetailSummary { total_price total_boxes }
        }',
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();
    expect((float) $gqlRes->json('data.chargesDetailSummary.total_price'))->toBe(1713.70);
    expect((float) $gqlRes->json('data.productionsDetailSummary.total_price'))->toBe(1220.00);
    expect((float) $gqlRes->json('data.shippingsDetailSummary.total_price'))->toBe(1290.00);
});

// =========================================================================
// 4. LEGACY EMPTY-DETAIL FALLBACK (UNFILTERED ONLY) + ZERO MUTATION
// =========================================================================

test('empty-detail legacy records fall back to parent totals ONLY when unfiltered and never mutate models', function () {
    $today = now()->format('Y-m-d');

    // Legacy Charge with 0 details
    $legacyCharge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 500.00,
        'total_weight_invoice' => 475.50,
        'total_price' => 6000.00,
    ]);

    // Legacy Production with 0 details
    $legacyProd = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 300.00,
        'total_price' => 4500.00,
        'total_secondary_packaging_cost' => 125.75,
    ]);

    // Legacy Shipping with 0 details
    $legacyShip = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 400.00,
        'total_price' => 7200.00,
    ]);

    // Unfiltered REST: falls back to parent totals
    $cRes = $this->getJson('/api/charges/get_charges');
    $cRes->assertStatus(200);
    assertSummaryMatches($cRes->json('summary'), [
        'record_count' => 1,
        'detail_count' => 0,
        'total_weight' => 500.00,
        'total_weight_invoice' => 475.50,
        'total_price' => 6000.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 0.0,
        'is_detail_filtered' => false,
    ]);

    $pRes = $this->getJson('/api/productions');
    $pRes->assertStatus(200);
    assertSummaryMatches($pRes->json('summary'), [
        'record_count' => 1,
        'detail_count' => 0,
        'total_weight' => 300.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 4500.00,
        'total_secondary_packaging_cost' => 125.75,
        'total_boxes' => 0.0,
        'is_detail_filtered' => false,
    ]);

    $sRes = $this->getJson('/api/shippings/get_shippings');
    $sRes->assertStatus(200);
    assertSummaryMatches($sRes->json('summary'), [
        'record_count' => 1,
        'detail_count' => 0,
        'total_weight' => 400.00,
        'total_weight_invoice' => 0.0,
        'total_price' => 7200.00,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 0.0,
        'is_detail_filtered' => false,
    ]);

    // Filtered REST: legacy empty-detail rows produce 0 totals and is_detail_filtered: true
    $cFiltered = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptEntier->id}");
    $cFiltered->assertStatus(200);
    assertSummaryMatches($cFiltered->json('summary'), [
        'record_count' => 0,
        'detail_count' => 0,
        'total_weight' => 0.0,
        'total_weight_invoice' => 0.0,
        'total_price' => 0.0,
        'total_secondary_packaging_cost' => 0.0,
        'total_boxes' => 0.0,
        'is_detail_filtered' => true,
    ]);

    // Direct helper check: when isDetailFiltered === true, even if a record with empty details is passed,
    // it MUST NOT fall back to parent totals (must sum to 0) and MUST NOT mutate the model!
    $loadedCharge = Charge::with('detailCharges')->find($legacyCharge->id);
    $loadedProd = Production::with('detailProductions')->find($legacyProd->id);
    $loadedShip = Shipping::with('detailShippings')->find($legacyShip->id);

    assertSummaryMatches(
        DetailTotalsSummaryHelper::summarize([$loadedCharge], 'detail_charges', 'charge', true),
        [
            'record_count' => 1,
            'detail_count' => 0,
            'total_weight' => 0.0,
            'total_weight_invoice' => 0.0,
            'total_price' => 0.0,
            'total_secondary_packaging_cost' => 0.0,
            'total_boxes' => 0.0,
            'is_detail_filtered' => true,
        ]
    );
    assertSummaryMatches(
        DetailTotalsSummaryHelper::summarize([$loadedProd], 'detailProductions', 'production', true),
        [
            'record_count' => 1,
            'detail_count' => 0,
            'total_weight' => 0.0,
            'total_weight_invoice' => 0.0,
            'total_price' => 0.0,
            'total_secondary_packaging_cost' => 0.0,
            'total_boxes' => 0.0,
            'is_detail_filtered' => true,
        ]
    );
    assertSummaryMatches(
        DetailTotalsSummaryHelper::summarize([$loadedShip], 'detail_shippings', 'shipping', true),
        [
            'record_count' => 1,
            'detail_count' => 0,
            'total_weight' => 0.0,
            'total_weight_invoice' => 0.0,
            'total_price' => 0.0,
            'total_secondary_packaging_cost' => 0.0,
            'total_boxes' => 0.0,
            'is_detail_filtered' => true,
        ]
    );

    // Zero model mutation check
    expect($loadedCharge->getDirty())->toBe([]);
    expect((float) $loadedCharge->total_weight)->toBe(500.0);
    expect((float) $loadedCharge->total_weight_invoice)->toBe(475.5);
    expect((float) $loadedCharge->total_price)->toBe(6000.0);
    expect($loadedProd->getDirty())->toBe([]);
    expect((float) $loadedProd->total_secondary_packaging_cost)->toBe(125.75);
    expect($loadedShip->getDirty())->toBe([]);
    expect((float) $loadedShip->total_price)->toBe(7200.0);

    // GraphQL parity on legacy empty-detail records (unfiltered vs filtered)
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => 'query($ptId: Int) {
            cUnf: chargesDetailSummary { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered }
            pUnf: productionsDetailSummary { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered }
            sUnf: shippingsDetailSummary { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered }
            cFilt: chargesDetailSummary(fish_process_type_id: $ptId) { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered }
        }',
        'variables' => ['ptId' => $this->ptEntier->id],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();

    expect((float) $gqlRes->json('data.cUnf.total_weight'))->toBe(500.0);
    expect((float) $gqlRes->json('data.cUnf.total_weight_invoice'))->toBe(475.5);
    expect((float) $gqlRes->json('data.pUnf.total_secondary_packaging_cost'))->toBe(125.75);
    expect((float) $gqlRes->json('data.sUnf.total_price'))->toBe(7200.0);
    expect((float) $gqlRes->json('data.cFilt.total_weight'))->toBe(0.0);
    expect($gqlRes->json('data.cFilt.is_detail_filtered'))->toBeTrue();
});

// =========================================================================
// 5. PERMISSIONS ENFORCEMENT ON REST & GRAPHQL SUMMARY QUERIES
// =========================================================================

test('GraphQL detail summary queries enforce module view permissions alongside REST routes', function () {
    $today = now()->format('Y-m-d');

    $charge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'total_weight' => 100,
        'total_weight_invoice' => 100,
        'total_price' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'weight_invoice' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    // User with ONLY charges.view
    $chargeViewer = createSummaryScopedUser(['charges.view']);
    Sanctum::actingAs($chargeViewer);

    $this->getJson('/api/charges/get_charges')->assertStatus(200);
    $this->getJson('/api/productions')->assertStatus(403);
    $this->getJson('/api/shippings/get_shippings')->assertStatus(403);

    $gqlChargeAllowed = $this->postJson('/api/graphql', [
        'query' => '{ chargesDetailSummary { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered } }',
    ]);
    $gqlChargeAllowed->assertStatus(200);
    expect($gqlChargeAllowed->json('errors'))->toBeNull();
    expect((float) $gqlChargeAllowed->json('data.chargesDetailSummary.total_weight'))->toBe(100.0);

    $gqlProdDenied = $this->postJson('/api/graphql', [
        'query' => '{ productionsDetailSummary { record_count } }',
    ]);
    $gqlProdDenied->assertStatus(200);
    expect($gqlProdDenied->json('data.productionsDetailSummary'))->toBeNull();
    expect($gqlProdDenied->json('errors'))->not->toBeEmpty();

    $gqlShipDenied = $this->postJson('/api/graphql', [
        'query' => '{ shippingsDetailSummary { record_count } }',
    ]);
    $gqlShipDenied->assertStatus(200);
    expect($gqlShipDenied->json('data.shippingsDetailSummary'))->toBeNull();
    expect($gqlShipDenied->json('errors'))->not->toBeEmpty();

    // User with ONLY production.view
    $prodViewer = createSummaryScopedUser(['production.view']);
    Sanctum::actingAs($prodViewer);

    $gqlProdAllowed = $this->postJson('/api/graphql', [
        'query' => '{ productionsDetailSummary { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered } }',
    ]);
    $gqlProdAllowed->assertStatus(200);
    expect($gqlProdAllowed->json('errors'))->toBeNull();

    $gqlChargeDenied = $this->postJson('/api/graphql', [
        'query' => '{ chargesDetailSummary { record_count } }',
    ]);
    $gqlChargeDenied->assertStatus(200);
    expect($gqlChargeDenied->json('data.chargesDetailSummary'))->toBeNull();
    expect($gqlChargeDenied->json('errors'))->not->toBeEmpty();

    // User with ONLY shippings.view
    $shipViewer = createSummaryScopedUser(['shippings.view']);
    Sanctum::actingAs($shipViewer);

    $gqlShipAllowed = $this->postJson('/api/graphql', [
        'query' => '{ shippingsDetailSummary { record_count detail_count total_weight total_weight_invoice total_price total_secondary_packaging_cost total_boxes is_detail_filtered } }',
    ]);
    $gqlShipAllowed->assertStatus(200);
    expect($gqlShipAllowed->json('errors'))->toBeNull();

    // User with unrelated permission is denied everywhere
    $unrelated = createSummaryScopedUser(['workforce.view']);
    Sanctum::actingAs($unrelated);
    $gqlAllDenied = $this->postJson('/api/graphql', [
        'query' => '{
            chargesDetailSummary { record_count }
            productionsDetailSummary { record_count }
            shippingsDetailSummary { record_count }
        }',
    ]);
    $gqlAllDenied->assertStatus(200);
    expect($gqlAllDenied->json('data.chargesDetailSummary'))->toBeNull();
    expect($gqlAllDenied->json('data.productionsDetailSummary'))->toBeNull();
    expect($gqlAllDenied->json('data.shippingsDetailSummary'))->toBeNull();
    expect($gqlAllDenied->json('errors'))->toHaveCount(3);
});
