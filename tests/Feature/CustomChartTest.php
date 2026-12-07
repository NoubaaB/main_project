<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\CustomChart;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\FishFamily;
use App\Models\FishProcessType;
use App\Models\FishType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);

    $this->processTypeMain = FishProcessType::create(['name' => 'Congélation Entier']);
    $this->processTypeOther = FishProcessType::create(['name' => 'Filet']);

    $this->family = FishFamily::create([
        'name_fr' => 'Pélagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $this->fishMain = FishType::create([
        'name_fr' => 'Sardine Entière',
        'name_en' => 'Whole Sardine',
        'name_es' => 'Sardina Entera',
        'name_in_invoice' => 'SARDINE ENTIER',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->processTypeMain->id,
    ]);

    $this->fishOther = FishType::create([
        'name_fr' => 'Anchois Filet',
        'name_en' => 'Anchovy Fillet',
        'name_es' => 'Filete Anchoa',
        'name_in_invoice' => 'ANCHOIS FILET',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->processTypeOther->id,
    ]);

    $this->supplier = Supplier::create(['name' => 'Fournisseur Test Charts']);

    $this->chargeCategory = ChargeCategory::create([
        'name' => 'Réception Usine',
        'is_production' => true,
    ]);
    $this->detailChargeCategory = DetailChargeCategory::create([
        'name' => 'Poisson Frais',
        'charge_category_id' => $this->chargeCategory->id,
    ]);

    $this->productionCategory = ProductionCategory::create([
        'name' => 'Production Congelé',
    ]);
    $this->detailProductionCategory = DetailProductionCategory::create([
        'name' => 'Produit Congelé',
        'production_category_id' => $this->productionCategory->id,
    ]);
});

test('can create custom chart with empty series names using user mixed formula payload', function () {
    Event::fake([ModelChanged::class]);

    $viewerRole = Role::create([
        'name' => 'Chart Viewer',
        'is_super_admin' => false,
        'permissions' => ['settings.charts'],
    ]);
    $otherUser = User::factory()->create([
        'role_id' => $viewerRole->id,
        'is_active' => true,
    ]);

    $payload = [
        'title' => 'test title',
        'chart_type' => 'mixed',
        'display_type' => 'chart',
        'date_range_type' => 'dynamic',
        'fixed_month' => null,
        'fixed_year' => 2026,
        'dynamic_start' => '2025-12-31',
        'dynamic_end' => '2026-12-07',
        'grid_cols' => 12,
        'is_active' => true,
        'chart_options' => ['stacked' => false],
        'series' => [
            [
                'name' => '',
                'series_type' => 'column',
                'measure_unit' => 'Kg',
                'is_visible' => true,
                'color' => '#d97706',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => [
                    'category_id' => $this->chargeCategory->id,
                    'fish_process_type_id' => $this->processTypeMain->id,
                ],
                'is_formula' => false,
                'formula_expression' => '',
                'formula_series_refs' => [],
                'sort_order' => 0,
            ],
            [
                'name' => '',
                'series_type' => 'column',
                'measure_unit' => 'Kg',
                'is_visible' => true,
                'color' => '#0284c7',
                'data_source' => 'productions',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => [
                    'category_id' => $this->productionCategory->id,
                    'fish_process_type_id' => $this->processTypeMain->id,
                ],
                'is_formula' => false,
                'formula_expression' => '',
                'formula_series_refs' => [],
                'sort_order' => 1,
            ],
            [
                'name' => 'Yield Entier',
                'series_type' => 'column',
                'measure_unit' => 'Kg',
                'is_visible' => true,
                'color' => '#2563eb',
                'data_source' => 'productions',
                'aggregate_field' => 'count',
                'aggregate_function' => 'avg',
                'group_by' => 'month',
                'filters' => [],
                'is_formula' => true,
                'formula_expression' => 'S1 / S0 * 100 ',
                'formula_series_refs' => [],
                'sort_order' => 2,
            ],
        ],
    ];

    $response = $this->postJson('/api/custom-charts', $payload);

    $response->assertCreated()
        ->assertJsonPath('custom_chart.title', 'test title')
        ->assertJsonPath('custom_chart.series.0.name', 'Charges (S0)')
        ->assertJsonPath('custom_chart.series.1.name', 'Productions (S1)')
        ->assertJsonPath('custom_chart.series.2.name', 'Yield Entier');

    $this->assertDatabaseHas('custom_charts', [
        'title' => 'test title',
        'chart_type' => 'mixed',
    ]);
    $this->assertDatabaseHas('custom_chart_series', [
        'name' => 'Charges (S0)',
        'data_source' => 'charges',
    ]);
    $this->assertDatabaseHas('custom_chart_series', [
        'name' => 'Productions (S1)',
        'data_source' => 'productions',
    ]);
    $this->assertDatabaseHas('notifications', [
        'user_id' => $otherUser->id,
        'type' => 'CustomChart',
        'action' => 'created',
        'permission_key' => 'settings.charts',
    ]);

    Event::assertDispatched(ModelChanged::class, function ($event) {
        return $event->model === 'CustomChart' && $event->action === 'created';
    });
});

test('chart data accurately filters FishType morph records and handles division by zero cleanly', function () {
    // Month 1 (2026-01): Charge = 1000kg (matching process type), Production = 750kg => Yield = 75%
    // Month 2 (2026-02): Charge = 0kg (no matching rows), Production = 200kg => Yield = 0% (not 200000000)
    $chargeJan = Charge::create([
        'date' => '2026-01-15',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeJan->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType', // short morph string stored by production DB
        'stockable_id' => $this->fishMain->id,
        'weight' => 1000,
        'unit_price' => 5,
        'total_price' => 5000,
    ]);
    // Different fish process type should be excluded by filter
    DetailCharge::create([
        'charge_id' => $chargeJan->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishOther->id,
        'weight' => 5000,
        'unit_price' => 5,
        'total_price' => 25000,
    ]);

    $prodJan = Production::create([
        'date' => '2026-01-16',
        'production_category_id' => $this->productionCategory->id,
        'total_weight' => 750,
    ]);
    DetailProduction::create([
        'production_id' => $prodJan->id,
        'detail_production_category_id' => $this->detailProductionCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 750,
        'unit_price' => 10,
        'total_price' => 7500,
    ]);

    $prodFeb = Production::create([
        'date' => '2026-02-10',
        'production_category_id' => $this->productionCategory->id,
        'total_weight' => 200,
    ]);
    DetailProduction::create([
        'production_id' => $prodFeb->id,
        'detail_production_category_id' => $this->detailProductionCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 200,
        'unit_price' => 10,
        'total_price' => 2000,
    ]);

    $createRes = $this->postJson('/api/custom-charts', [
        'title' => 'Yield Entier Test',
        'chart_type' => 'mixed',
        'display_type' => 'chart',
        'date_range_type' => 'fixed_year',
        'fixed_year' => 2026,
        'grid_cols' => 12,
        'is_active' => true,
        'series' => [
            [
                'name' => '',
                'series_type' => 'column',
                'measure_unit' => 'Kg',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => [
                    'category_id' => $this->chargeCategory->id,
                    'fish_process_type_id' => $this->processTypeMain->id,
                ],
                'is_formula' => false,
                'sort_order' => 0,
            ],
            [
                'name' => '',
                'series_type' => 'column',
                'measure_unit' => 'Kg',
                'data_source' => 'productions',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => [
                    'category_id' => $this->productionCategory->id,
                    'fish_process_type_id' => $this->processTypeMain->id,
                ],
                'is_formula' => false,
                'sort_order' => 1,
            ],
            [
                'name' => 'Yield Entier',
                'series_type' => 'line',
                'measure_unit' => '%',
                'data_source' => 'productions',
                'aggregate_field' => 'count',
                'aggregate_function' => 'avg',
                'group_by' => 'month',
                'filters' => [],
                'is_formula' => true,
                'formula_expression' => 'S1 / S0 * 100 ',
                'sort_order' => 2,
            ],
        ],
    ])->assertCreated();

    $chartId = $createRes->json('custom_chart.id');

    $dataRes = $this->getJson("/api/custom-charts/{$chartId}/data");
    $dataRes->assertOk()
        ->assertJsonPath('categories', ['2026-01', '2026-02'])
        ->assertJsonPath('series.0.name', 'Charges (S0)')
        ->assertJsonPath('series.0.data', [1000, 0])
        ->assertJsonPath('series.1.name', 'Productions (S1)')
        ->assertJsonPath('series.1.data', [750, 200])
        ->assertJsonPath('series.2.name', 'Yield Entier')
        ->assertJsonPath('series.2.data', [75, 0]);
});

test('can preview, update, duplicate, toggle active, and delete custom chart', function () {
    $charge = Charge::create([
        'date' => '2026-03-05',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 450,
        'unit_price' => 4,
        'total_price' => 1800,
    ]);

    // Preview without saving
    $previewRes = $this->postJson('/api/custom-charts/preview', [
        'title' => 'Unsaved Preview',
        'chart_type' => 'bar',
        'display_type' => 'chart',
        'date_range_type' => 'fixed_year',
        'fixed_year' => 2026,
        'series' => [
            [
                'name' => '',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => ['category_id' => $this->chargeCategory->id],
            ],
        ],
    ]);

    $previewRes->assertOk()
        ->assertJsonPath('categories', ['2026-03'])
        ->assertJsonPath('series.0.name', 'Charges (S0)')
        ->assertJsonPath('series.0.data', [450]);
    expect(CustomChart::count())->toBe(0);

    // Create -> Update (with empty name normalized) -> Duplicate -> Toggle Active -> Delete
    $created = $this->postJson('/api/custom-charts', [
        'title' => 'Initial Chart',
        'chart_type' => 'bar',
        'display_type' => 'chart',
        'date_range_type' => 'dynamic',
        'dynamic_start' => '2026-01-01',
        'dynamic_end' => '2026-12-31',
        'series' => [
            [
                'name' => 'Custom Name',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
            ],
        ],
    ])->assertCreated()->json('custom_chart');

    $this->putJson("/api/custom-charts/{$created['id']}", [
        'title' => 'Updated Chart',
        'chart_type' => 'line',
        'display_type' => 'chart',
        'date_range_type' => 'dynamic',
        'dynamic_start' => '2026-01-01',
        'dynamic_end' => '2026-12-31',
        'series' => [
            [
                'name' => '',
                'series_type' => 'line',
                'data_source' => 'shippings',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('custom_chart.title', 'Updated Chart')
        ->assertJsonPath('custom_chart.series.0.name', 'Shippings (S0)');

    $duplicated = $this->postJson("/api/custom-charts/{$created['id']}/duplicate")
        ->assertCreated()
        ->assertJsonPath('custom_chart.title', 'Updated Chart (Copy)')
        ->json('custom_chart');

    $this->postJson("/api/custom-charts/{$created['id']}/toggle-active")
        ->assertOk()
        ->assertJsonPath('custom_chart.is_active', false);

    $this->deleteJson("/api/custom-charts/{$created['id']}")->assertOk();
    $this->deleteJson("/api/custom-charts/{$duplicated['id']}")->assertOk();

    expect(CustomChart::count())->toBe(0);
});
