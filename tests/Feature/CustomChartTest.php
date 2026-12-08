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

test('persists, previews, duplicates, updates, and computes complex chart_options and series_options', function () {
    Event::fake([ModelChanged::class]);

    $charge = Charge::create([
        'date' => '2026-01-12',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 1000,
        'unit_price' => 5,
        'total_price' => 5000,
    ]);

    $prod = Production::create([
        'date' => '2026-01-18',
        'production_category_id' => $this->productionCategory->id,
        'total_weight' => 800,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $this->detailProductionCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 800,
        'unit_price' => 10,
        'total_price' => 8000,
    ]);

    $complexChartOptions = [
        'stacked' => false,
        'stack_type' => 'normal',
        'bar_column_width' => '60%',
        'bar_border_radius' => 10,
        'bar_border_radius_application' => 'end',
        'bar_border_radius_when_stacked' => 'last',
        'bar_data_labels_position' => 'top',
        'stroke_line_cap' => 'round',
        'marker_hover_offset' => 4,
        'gradient_shade' => 'light',
        'gradient_type' => 'vertical',
        'pattern_width' => 8,
        'pattern_height' => 8,
        'animations_enabled' => true,
        'animations_speed' => 650,
        'legend_show' => true,
        'legend_position' => 'bottom',
        'legend_horizontal_align' => 'left',
        'legend_floating' => false,
        'grid_show' => true,
        'grid_stroke_dash_array' => 6,
        'grid_xaxis_lines' => true,
        'grid_yaxis_lines' => true,
        'data_labels_enabled' => false,
        'data_labels_pill' => true,
        'data_labels_offset_y' => -4,
        'tooltip_shared' => true,
        'tooltip_intersect' => false,
        'toolbar_show' => true,
        'toolbar_download' => true,
        'toolbar_zoom' => true,
        'toolbar_pan' => false,
        'drop_shadow_enabled' => true,
        'drop_shadow_blur' => 5,
        'drop_shadow_opacity' => 0.3,
        'theme_palette' => 'custom',
        'annotations_yaxis' => [
            [
                'y' => 1500,
                'y2' => null,
                'borderColor' => '#e11d48',
                'borderWidth' => 2,
                'strokeDashArray' => 5,
                'fillColor' => 'rgba(225,29,72,0.12)',
                'opacity' => 0.2,
                'yAxisIndex' => 0,
                'labelText' => 'Target 1.5T',
                'labelBgColor' => '#e11d48',
                'labelTextColor' => '#ffffff',
            ],
        ],
    ];

    $columnSeriesOptions = [
        'stroke_style' => 'solid',
        'stroke_width' => 2,
        'stroke_color' => '#92400e',
        'fill_type' => 'gradient',
        'fill_opacity' => 0.9,
        'gradient_opacity_from' => 0.95,
        'gradient_opacity_to' => 0.45,
        'data_labels_enabled' => true,
        'drop_shadow_enabled' => false,
    ];

    $dashedLineSeriesOptions = [
        'stroke_style' => 'dashed',
        'stroke_width' => 4,
        'stroke_curve' => 'stepline',
        'marker_size' => 6,
        'marker_shape' => 'diamond',
        'marker_stroke_width' => 2,
        'fill_type' => 'solid',
        'fill_opacity' => 1,
        'drop_shadow_enabled' => true,
        'yaxis_opposite' => false,
    ];

    $dottedAreaSeriesOptions = [
        'stroke_style' => 'dotted',
        'stroke_width' => 3,
        'stroke_curve' => 'smooth',
        'fill_type' => 'pattern',
        'pattern_style' => 'slantedLines',
        'pattern_stroke_width' => 2,
        'fill_opacity' => 0.35,
        'yaxis_opposite' => true,
        'yaxis_min' => 0,
        'yaxis_max' => 100,
        'yaxis_logarithmic' => false,
    ];

    $scatterSeriesOptions = [
        'marker_size' => 7,
        'marker_shape' => 'star',
        'marker_stroke_width' => 1,
        'fill_opacity' => 0.85,
    ];

    $payload = [
        'title' => 'Complex Mixed Design Studio',
        'chart_type' => 'mixed',
        'display_type' => 'chart',
        'date_range_type' => 'fixed_year',
        'fixed_year' => 2026,
        'grid_cols' => 12,
        'is_active' => true,
        'chart_options' => $complexChartOptions,
        'series' => [
            [
                'name' => 'Receptions Gradient',
                'series_type' => 'column',
                'measure_unit' => 'Kg',
                'color' => '#d97706',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => ['category_id' => $this->chargeCategory->id],
                'series_options' => $columnSeriesOptions,
                'sort_order' => 0,
            ],
            [
                'name' => 'Productions Dashed',
                'series_type' => 'line',
                'measure_unit' => 'Kg',
                'color' => '#0284c7',
                'data_source' => 'productions',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => ['category_id' => $this->productionCategory->id],
                'series_options' => $dashedLineSeriesOptions,
                'sort_order' => 1,
            ],
            [
                'name' => 'Yield Dotted Area',
                'series_type' => 'area',
                'measure_unit' => '%',
                'color' => '#0d9488',
                'data_source' => 'productions',
                'aggregate_field' => 'count',
                'aggregate_function' => 'avg',
                'group_by' => 'month',
                'filters' => [],
                'is_formula' => true,
                'formula_expression' => 'S1 / S0 * 100',
                'series_options' => $dottedAreaSeriesOptions,
                'sort_order' => 2,
            ],
            [
                'name' => 'Reception Batches Scatter',
                'series_type' => 'scatter',
                'measure_unit' => 'Kg',
                'color' => '#7c3aed',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => ['category_id' => $this->chargeCategory->id],
                'series_options' => $scatterSeriesOptions,
                'sort_order' => 3,
            ],
        ],
    ];

    // 1. Preview without saving preserves chart_options & series_options
    $previewRes = $this->postJson('/api/custom-charts/preview', $payload);
    $previewRes->assertOk()
        ->assertJsonPath('categories', ['2026-01'])
        ->assertJsonPath('chart_options.grid_stroke_dash_array', 6)
        ->assertJsonPath('chart_options.animations_speed', 650)
        ->assertJsonPath('chart_options.annotations_yaxis.0.labelText', 'Target 1.5T')
        ->assertJsonPath('series.0.type', 'column')
        ->assertJsonPath('series.0.series_options', $columnSeriesOptions)
        ->assertJsonPath('series.1.type', 'line')
        ->assertJsonPath('series.1.series_options', $dashedLineSeriesOptions)
        ->assertJsonPath('series.2.type', 'area')
        ->assertJsonPath('series.2.series_options', $dottedAreaSeriesOptions)
        ->assertJsonPath('series.2.data', [80])
        ->assertJsonPath('series.3.type', 'scatter')
        ->assertJsonPath('series.3.series_options', $scatterSeriesOptions);
    expect(CustomChart::count())->toBe(0);

    // 2. Store persists chart_options & series_options cleanly
    $storeRes = $this->postJson('/api/custom-charts', $payload);
    $storeRes->assertCreated()
        ->assertJsonPath('custom_chart.chart_options.legend_position', 'bottom')
        ->assertJsonPath('custom_chart.chart_options.annotations_yaxis.0.y', 1500)
        ->assertJsonPath('custom_chart.series.0.series_options', $columnSeriesOptions)
        ->assertJsonPath('custom_chart.series.1.series_options', $dashedLineSeriesOptions)
        ->assertJsonPath('custom_chart.series.2.series_options', $dottedAreaSeriesOptions)
        ->assertJsonPath('custom_chart.series.3.series_options', $scatterSeriesOptions);

    $chartId = $storeRes->json('custom_chart.id');

    $savedChart = CustomChart::with('series')->findOrFail($chartId);
    expect($savedChart->chart_options)->toBe($complexChartOptions)
        ->and($savedChart->series[0]->series_options)->toBe($columnSeriesOptions)
        ->and($savedChart->series[1]->series_options)->toBe($dashedLineSeriesOptions)
        ->and($savedChart->series[2]->series_options)->toBe($dottedAreaSeriesOptions)
        ->and($savedChart->series[3]->series_options)->toBe($scatterSeriesOptions);

    // 3. Fetch /data returns faithful chart_options and series_options
    $dataRes = $this->getJson("/api/custom-charts/{$chartId}/data");
    $dataRes->assertOk()
        ->assertJsonPath('categories', ['2026-01'])
        ->assertJsonPath('chart_options', $complexChartOptions)
        ->assertJsonPath('series.0.series_options', $columnSeriesOptions)
        ->assertJsonPath('series.0.data', [1000])
        ->assertJsonPath('series.1.series_options', $dashedLineSeriesOptions)
        ->assertJsonPath('series.1.data', [800])
        ->assertJsonPath('series.2.series_options', $dottedAreaSeriesOptions)
        ->assertJsonPath('series.2.data', [80])
        ->assertJsonPath('series.3.series_options', $scatterSeriesOptions)
        ->assertJsonPath('series.3.data', [1000]);

    // 4. Duplicate copies chart_options and every series' series_options
    $dupRes = $this->postJson("/api/custom-charts/{$chartId}/duplicate");
    $dupRes->assertCreated()
        ->assertJsonPath('custom_chart.title', 'Complex Mixed Design Studio (Copy)')
        ->assertJsonPath('custom_chart.chart_options', $complexChartOptions)
        ->assertJsonPath('custom_chart.series.0.series_options', $columnSeriesOptions)
        ->assertJsonPath('custom_chart.series.1.series_options', $dashedLineSeriesOptions)
        ->assertJsonPath('custom_chart.series.2.series_options', $dottedAreaSeriesOptions)
        ->assertJsonPath('custom_chart.series.3.series_options', $scatterSeriesOptions);

    $dupId = $dupRes->json('custom_chart.id');
    expect($dupId)->not->toBe($chartId);

    $this->getJson("/api/custom-charts/{$dupId}/data")
        ->assertOk()
        ->assertJsonPath('chart_options', $complexChartOptions)
        ->assertJsonPath('series.1.series_options', $dashedLineSeriesOptions);

    // 5. Update modifies chart_options and series_options cleanly (including dashdot & empty defaults)
    $updatedChartOptions = [
        ...$complexChartOptions,
        'theme_palette' => 'palette3',
        'grid_show' => false,
        'annotations_yaxis' => [],
    ];
    $updatedSeries0Options = [
        'stroke_style' => 'dashdot',
        'stroke_width' => 2,
        'fill_type' => 'pattern',
        'pattern_style' => 'circles',
        'pattern_stroke_width' => 3,
    ];

    $updatePayload = [
        ...$payload,
        'title' => 'Complex Mixed Design Updated',
        'chart_options' => $updatedChartOptions,
        'series' => [
            [
                ...$payload['series'][0],
                'series_options' => $updatedSeries0Options,
            ],
            [
                ...collect($payload['series'][1])->except('series_options')->all(),
            ],
        ],
    ];

    $this->putJson("/api/custom-charts/{$chartId}", $updatePayload)
        ->assertOk()
        ->assertJsonPath('custom_chart.chart_options.theme_palette', 'palette3')
        ->assertJsonPath('custom_chart.chart_options.grid_show', false)
        ->assertJsonPath('custom_chart.series.0.series_options', $updatedSeries0Options)
        ->assertJsonPath('custom_chart.series.1.series_options', []);

    $this->getJson("/api/custom-charts/{$chartId}/data")
        ->assertOk()
        ->assertJsonPath('chart_options.theme_palette', 'palette3')
        ->assertJsonPath('chart_options.grid_show', false)
        ->assertJsonPath('series.0.series_options', $updatedSeries0Options)
        ->assertJsonPath('series.1.series_options', []);
});

test('supports scatter and polarArea types and rejects invalid types or non-array options', function () {
    $charge = Charge::create([
        'date' => '2026-04-10',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 600,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 600,
        'unit_price' => 5,
        'total_price' => 3000,
    ]);

    // Scatter chart (omitted series_type defaults to 'scatter' and omitted series_options defaults to [])
    $scatterRes = $this->postJson('/api/custom-charts', [
        'title' => 'Scatter Chart',
        'chart_type' => 'scatter',
        'display_type' => 'chart',
        'date_range_type' => 'fixed_year',
        'fixed_year' => 2026,
        'series' => [
            [
                'name' => 'Scatter Charges',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
            ],
        ],
    ])->assertCreated()
        ->assertJsonPath('custom_chart.chart_type', 'scatter')
        ->assertJsonPath('custom_chart.series.0.series_type', 'scatter')
        ->assertJsonPath('custom_chart.series.0.series_options', []);

    $this->getJson('/api/custom-charts/' . $scatterRes->json('custom_chart.id') . '/data')
        ->assertOk()
        ->assertJsonPath('chart_options', [])
        ->assertJsonPath('series.0.type', 'scatter')
        ->assertJsonPath('series.0.series_options', [])
        ->assertJsonPath('series.0.data', [600]);

    // PolarArea chart with custom polar/pie options
    $polarRes = $this->postJson('/api/custom-charts', [
        'title' => 'Polar Area Chart',
        'chart_type' => 'polarArea',
        'display_type' => 'chart',
        'date_range_type' => 'fixed_year',
        'fixed_year' => 2026,
        'chart_options' => [
            'pie_start_angle' => -90,
            'pie_end_angle' => 270,
            'pie_stroke_width' => 2,
        ],
        'series' => [
            [
                'name' => 'Polar Charges',
                'series_type' => 'polarArea',
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'series_options' => [
                    'fill_opacity' => 0.75,
                    'stroke_width' => 2,
                ],
            ],
        ],
    ])->assertCreated()
        ->assertJsonPath('custom_chart.chart_type', 'polarArea')
        ->assertJsonPath('custom_chart.series.0.series_type', 'polarArea');

    $this->getJson('/api/custom-charts/' . $polarRes->json('custom_chart.id') . '/data')
        ->assertOk()
        ->assertJsonPath('chart_options.pie_start_angle', -90)
        ->assertJsonPath('series.0.type', 'polarArea')
        ->assertJsonPath('series.0.series_options.fill_opacity', 0.75);

    // Reject unsupported chart_type
    $this->postJson('/api/custom-charts', [
        'title' => 'Invalid Type',
        'chart_type' => 'candlestick',
        'display_type' => 'chart',
        'date_range_type' => 'all',
        'series' => [
            ['name' => 'S0', 'data_source' => 'charges'],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['chart_type']);

    // Reject unsupported series_type
    $this->postJson('/api/custom-charts', [
        'title' => 'Invalid Series Type',
        'chart_type' => 'mixed',
        'display_type' => 'chart',
        'date_range_type' => 'all',
        'series' => [
            ['name' => 'S0', 'series_type' => 'radialBar', 'data_source' => 'charges'],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['series.0.series_type']);

    // Reject non-array chart_options & series_options
    $this->postJson('/api/custom-charts', [
        'title' => 'Invalid Options',
        'chart_type' => 'line',
        'display_type' => 'chart',
        'date_range_type' => 'all',
        'chart_options' => 'not-an-array',
        'series' => [
            ['name' => 'S0', 'series_type' => 'line', 'series_options' => 'bad', 'data_source' => 'charges'],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['chart_options', 'series.0.series_options']);
});

test('assigns sequential display_order on store, filters only_active=1, and validates & broadcasts reorder', function () {
    $baseSeries = [
        [
            'name' => 'Weight',
            'data_source' => 'charges',
            'aggregate_field' => 'total_weight',
            'aggregate_function' => 'sum',
            'group_by' => 'month',
        ],
    ];

    $c1 = $this->postJson('/api/custom-charts', [
        'title' => 'Chart One',
        'chart_type' => 'bar',
        'display_type' => 'chart',
        'date_range_type' => 'all',
        'series' => $baseSeries,
    ])->assertCreated()
        ->assertJsonPath('custom_chart.display_order', 0)
        ->json('custom_chart');

    $c2 = $this->postJson('/api/custom-charts', [
        'title' => 'Chart Two',
        'chart_type' => 'line',
        'display_type' => 'statistic',
        'date_range_type' => 'all',
        'display_order' => null,
        'series' => $baseSeries,
    ])->assertCreated()
        ->assertJsonPath('custom_chart.display_order', 1)
        ->json('custom_chart');

    $c3 = $this->postJson('/api/custom-charts', [
        'title' => 'Chart Three',
        'chart_type' => 'area',
        'display_type' => 'chart',
        'date_range_type' => 'all',
        'series' => $baseSeries,
    ])->assertCreated()
        ->assertJsonPath('custom_chart.display_order', 2)
        ->json('custom_chart');

    // Toggle Chart Two inactive and verify only_active=1 filtering
    $this->postJson("/api/custom-charts/{$c2['id']}/toggle-active")
        ->assertOk()
        ->assertJsonPath('custom_chart.is_active', false);

    $this->getJson('/api/custom-charts')
        ->assertOk()
        ->assertJsonCount(3, 'custom_charts');

    $activeRes = $this->getJson('/api/custom-charts?only_active=1')
        ->assertOk()
        ->assertJsonCount(2, 'custom_charts');
    expect(collect($activeRes->json('custom_charts'))->pluck('id')->all())
        ->toBe([$c1['id'], $c3['id']]);

    // Reject unknown chart ID on reorder
    $this->postJson('/api/custom-charts/reorder', [
        'items' => [
            ['id' => 999999, 'display_order' => 0],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.id']);

    // Reorder and verify DB + response + ModelChanged broadcast
    Event::fake([ModelChanged::class]);

    $reorderPayload = [
        'items' => [
            ['id' => $c3['id'], 'display_order' => 0],
            ['id' => $c1['id'], 'display_order' => 1],
            ['id' => $c2['id'], 'display_order' => 2],
        ],
    ];

    $reorderRes = $this->postJson('/api/custom-charts/reorder', $reorderPayload)
        ->assertOk()
        ->assertJsonPath('message', 'Reordered')
        ->assertJsonCount(3, 'custom_charts');

    expect(collect($reorderRes->json('custom_charts'))->pluck('id')->all())
        ->toBe([$c3['id'], $c1['id'], $c2['id']]);

    $this->assertDatabaseHas('custom_charts', ['id' => $c3['id'], 'display_order' => 0]);
    $this->assertDatabaseHas('custom_charts', ['id' => $c1['id'], 'display_order' => 1]);
    $this->assertDatabaseHas('custom_charts', ['id' => $c2['id'], 'display_order' => 2]);

    Event::assertDispatched(ModelChanged::class, function ($event) use ($reorderPayload) {
        return $event->model === 'CustomChart'
            && $event->action === 'updated'
            && $event->recordId === 0
            && ($event->recordData['is_bulk_summary'] ?? null) === false
            && ($event->recordData['reordered'] ?? null) === true
            && ($event->recordData['items'] ?? null) === $reorderPayload['items'];
    });
});

test('includes meta and stat_summary in chart data and respects sort_order for formula series in preview and data', function () {
    // Jan: Charge 1000, Production 750 => Yield 75%
    // Feb: Charge 1000, Production 850 => Yield 85%
    $chargeJan = Charge::create([
        'date' => '2026-01-10',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeJan->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 1000,
        'unit_price' => 5,
        'total_price' => 5000,
    ]);

    $chargeFeb = Charge::create([
        'date' => '2026-02-10',
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeFeb->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 1000,
        'unit_price' => 5,
        'total_price' => 5000,
    ]);

    $prodJan = Production::create([
        'date' => '2026-01-12',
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
        'date' => '2026-02-12',
        'production_category_id' => $this->productionCategory->id,
        'total_weight' => 850,
    ]);
    DetailProduction::create([
        'production_id' => $prodFeb->id,
        'detail_production_category_id' => $this->detailProductionCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishMain->id,
        'weight' => 850,
        'unit_price' => 10,
        'total_price' => 8500,
    ]);

    // Intentionally send series out of sort_order sequence:
    // sort_order 1 = productions (750, 850), sort_order 0 = charges (1000, 1000), sort_order 2 = formula S1 / S0 * 100
    $payload = [
        'title' => 'Out-of-order Formula KPI',
        'chart_type' => 'line',
        'display_type' => 'statistic',
        'date_range_type' => 'fixed_year',
        'fixed_year' => 2026,
        'grid_cols' => 4,
        'is_active' => true,
        'series' => [
            [
                'name' => 'Prod Second',
                'series_type' => 'line',
                'measure_unit' => 'Kg',
                'is_visible' => true,
                'data_source' => 'productions',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => ['category_id' => $this->productionCategory->id],
                'sort_order' => 1,
            ],
            [
                'name' => 'Charges First',
                'series_type' => 'line',
                'measure_unit' => 'Kg',
                'is_visible' => true,
                'data_source' => 'charges',
                'aggregate_field' => 'total_weight',
                'aggregate_function' => 'sum',
                'group_by' => 'month',
                'filters' => ['category_id' => $this->chargeCategory->id],
                'sort_order' => 0,
            ],
            [
                'name' => 'Yield Formula',
                'series_type' => 'line',
                'measure_unit' => '%',
                'is_visible' => true,
                'data_source' => 'productions',
                'aggregate_field' => 'count',
                'aggregate_function' => 'avg',
                'group_by' => 'month',
                'is_formula' => true,
                'formula_expression' => 'S1 / S0 * 100',
                'sort_order' => 2,
            ],
        ],
    ];

    // Preview must respect sort_order in both formula evaluation and output ordering, and include meta
    $this->postJson('/api/custom-charts/preview', $payload)
        ->assertOk()
        ->assertJsonPath('categories', ['2026-01', '2026-02'])
        ->assertJsonPath('meta.chart_type', 'line')
        ->assertJsonPath('meta.display_type', 'statistic')
        ->assertJsonPath('meta.grid_cols', 4)
        ->assertJsonPath('meta.is_active', true)
        ->assertJsonPath('series.0.name', 'Charges First')
        ->assertJsonPath('series.1.name', 'Prod Second')
        ->assertJsonPath('series.2.name', 'Yield Formula')
        ->assertJsonPath('series.2.data', [75, 85]);

    // Persisted KPI with hidden inputs and visible formula series
    $kpiPayload = [
        ...$payload,
        'series' => [
            [...$payload['series'][0], 'is_visible' => false],
            [...$payload['series'][1], 'is_visible' => false],
            [...$payload['series'][2], 'is_visible' => true],
        ],
    ];

    $chartId = $this->postJson('/api/custom-charts', $kpiPayload)
        ->assertCreated()
        ->json('custom_chart.id');

    $this->getJson("/api/custom-charts/{$chartId}/data")
        ->assertOk()
        ->assertJsonPath('categories', ['2026-01', '2026-02'])
        ->assertJsonPath('series.0.name', 'Yield Formula')
        ->assertJsonPath('series.0.data', [75, 85])
        ->assertJsonPath('meta.chart_type', 'line')
        ->assertJsonPath('meta.display_type', 'statistic')
        ->assertJsonPath('meta.grid_cols', 4)
        ->assertJsonPath('meta.is_active', true)
        ->assertJsonPath('meta.stat_summary.aggregation_mode', 'avg')
        ->assertJsonPath('meta.stat_summary.raw_value', 80)
        ->assertJsonPath('meta.stat_summary.unit', '%')
        ->assertJsonPath('meta.stat_summary.period_count', 2)
        ->assertJsonPath('meta.stat_summary.latest_value', 85)
        ->assertJsonPath('meta.stat_summary.latest_period', '2026-02')
        ->assertJsonPath('meta.stat_summary.previous_value', 75)
        ->assertJsonPath('meta.stat_summary.delta_pct', 13.33);
});
