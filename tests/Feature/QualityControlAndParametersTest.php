<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\QualityControl;
use App\Models\QualityParameter;
use App\Models\QualitySetting;
use App\Models\QualityTemplate;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Services\QualityControl\QualityEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function qcRoleUser(array $permissions, bool $isSuperAdmin = false): User
{
    $role = Role::create([
        'name' => 'QC Test Role ' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::create([
        'name' => 'QC User ' . uniqid(),
        'email' => 'qc_' . uniqid() . '@test.com',
        'password' => Hash::make('password'),
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

test('migration seeds 17 system parameters, 3 system templates, and singleton quality settings', function () {
    $params = QualityParameter::query()->ordered()->get();
    expect($params)->toHaveCount(17);

    $codes = $params->pluck('code')->all();
    expect($codes)->toContain(
        'eu_skin', 'eu_eyes', 'eu_gills', 'eu_abdomen',
        'eu_backbone', 'eu_organs', 'eu_texture', 'eu_odor',
        'core_temp_fresh', 'core_temp_frozen', 'truck_temp',
        'glazing_percent', 'histamine_ppm',
        'packaging_integrity', 'labeling_traceability', 'foreign_matter_free', 'cold_chain_seal'
    );

    $skin = $params->firstWhere('code', 'eu_skin');
    expect($skin->legacy_column)->toBe('skin_grade')
        ->and($skin->is_system)->toBeTrue()
        ->and($skin->options)->toBeArray()->toHaveCount(4)
        ->and($skin->options[0]['description_fr'])->not->toBeEmpty()
        ->and($skin->options[0]['description_en'])->not->toBeEmpty()
        ->and($skin->options[0]['description_es'])->not->toBeEmpty();

    $templates = QualityTemplate::query()->ordered()->get();
    expect($templates)->toHaveCount(3)
        ->and($templates->pluck('code')->all())->toEqual([
            'fresh_reception_eu',
            'frozen_post_production',
            'export_pre_loading',
        ]);
    foreach ($templates as $tpl) {
        expect($tpl->parameter_ids)->toBeArray()->not->toBeEmpty()
            ->and($tpl->is_system)->toBeTrue();
    }

    $settings = QualitySetting::current();
    expect($settings->id)->toBe(1)
        ->and($settings->evaluation_mode)->toBe('strict_worst')
        ->and($settings->auto_reject_on_critical_fail)->toBeTrue()
        ->and($settings->reference_prefix)->toBe('QC')
        ->and((float) $settings->min_pass_score_percent)->toBe(80.0);
});

test('QualityParameterController enforces settings.quality permissions and supports full CRUD, toggle, reorder, and system protection', function () {
    $reader = qcRoleUser(['charges.view']);
    Sanctum::actingAs($reader);

    $this->getJson('/api/quality-parameters')->assertStatus(200)
        ->assertJsonCount(17, 'quality_parameters');

    $this->postJson('/api/quality-parameters', [
        'category' => 'custom',
        'name_fr' => 'Paramètre interdit',
        'input_type' => 'boolean',
    ])->assertStatus(403);

    $admin = qcRoleUser(['settings.quality']);
    Sanctum::actingAs($admin);

    // Create custom parameter
    $createRes = $this->postJson('/api/quality-parameters', [
        'code' => 'salt_percent',
        'category' => 'physicochemical',
        'name_fr' => 'Taux de sel',
        'name_en' => 'Salt Percentage',
        'name_es' => 'Porcentaje de Sal',
        'input_type' => 'numeric_range',
        'unit' => '%',
        'min_value' => 0.5,
        'warning_min' => 1.0,
        'warning_max' => 2.5,
        'max_value' => 3.0,
        'target_value' => 1.8,
        'applies_to_modules' => ['production', 'shipping'],
        'applies_to_states' => ['frozen'],
        'is_active' => true,
        'is_required' => false,
        'is_critical' => false,
        'weight_score' => 1.5,
    ])->assertStatus(201);

    $customId = $createRes->json('quality_parameter.id');
    expect($createRes->json('quality_parameter.code'))->toBe('salt_percent')
        ->and($createRes->json('quality_parameter.is_system'))->toBeFalse();

    // Update custom parameter
    $this->putJson("/api/quality-parameters/{$customId}", [
        'code' => 'salt_percent',
        'category' => 'physicochemical',
        'name_fr' => 'Taux de sel modifié',
        'input_type' => 'numeric_range',
        'unit' => '%',
        'min_value' => 0.5,
        'max_value' => 3.5,
    ])->assertStatus(200)
        ->assertJsonPath('quality_parameter.name_fr', 'Taux de sel modifié');

    // Toggle active
    $this->patchJson("/api/quality-parameters/{$customId}/toggle-active", [
        'is_active' => false,
    ])->assertStatus(200)
        ->assertJsonPath('quality_parameter.is_active', false);

    // Reorder (order array)
    $firstSys = QualityParameter::where('code', 'eu_skin')->first();
    $secondSys = QualityParameter::where('code', 'eu_eyes')->first();
    $this->postJson('/api/quality-parameters/reorder', [
        'order' => [$secondSys->id, $firstSys->id, $customId],
    ])->assertStatus(200);

    expect($secondSys->fresh()->display_order)->toBe(10)
        ->and($firstSys->fresh()->display_order)->toBe(20)
        ->and(QualityParameter::find($customId)->display_order)->toBe(30);

    // Cannot delete system parameter
    $this->deleteJson("/api/quality-parameters/{$firstSys->id}")->assertStatus(422);

    // Can delete custom parameter
    $this->deleteJson("/api/quality-parameters/{$customId}")->assertStatus(200);
    expect(QualityParameter::find($customId))->toBeNull();
});

test('QualityTemplateController and QualitySettingController support CRUD, default exclusivity, reset, and RBAC', function () {
    $viewer = qcRoleUser(['quality_control.view']);
    Sanctum::actingAs($viewer);

    $this->getJson('/api/quality-templates')->assertStatus(200)
        ->assertJsonCount(3, 'quality_templates');
    $this->getJson('/api/quality-settings')->assertStatus(200)
        ->assertJsonPath('quality_settings.reference_prefix', 'QC');

    $this->putJson('/api/quality-settings', ['reference_prefix' => 'NOPE'])->assertStatus(403);
    $this->postJson('/api/quality-templates', [
        'name_fr' => 'Forbidden',
        'parameter_ids' => [QualityParameter::first()->id],
    ])->assertStatus(403);

    // Master settings.manage expands to settings.quality
    $manager = qcRoleUser(['settings.manage']);
    Sanctum::actingAs($manager);

    $paramIds = QualityParameter::query()->limit(3)->pluck('id')->all();
    $tplRes = $this->postJson('/api/quality-templates', [
        'name_fr' => 'Checklist Rapide Expédition',
        'name_en' => 'Quick Shipping Checklist',
        'source_module' => 'shipping',
        'storage_type' => 'frozen',
        'default_inspection_type' => 'export_release',
        'parameter_ids' => $paramIds,
        'is_default' => true,
        'is_active' => true,
    ])->assertStatus(201);

    $tplId = $tplRes->json('quality_template.id');
    // Prior default for shipping+frozen should now be unset
    $priorDefault = QualityTemplate::where('code', 'export_pre_loading')->first();
    expect($priorDefault->is_default)->toBeFalse();

    // Protect system template deletion
    $this->deleteJson("/api/quality-templates/{$priorDefault->id}")->assertStatus(422);

    // Update & delete custom template
    $this->putJson("/api/quality-templates/{$tplId}", [
        'name_fr' => 'Checklist Rapide V2',
        'parameter_ids' => $paramIds,
        'is_active' => true,
    ])->assertStatus(200)
        ->assertJsonPath('quality_template.name_fr', 'Checklist Rapide V2');

    $this->deleteJson("/api/quality-templates/{$tplId}")->assertStatus(200);

    // Update & reset settings
    $this->putJson('/api/quality-settings', [
        'evaluation_mode' => 'weighted_score',
        'min_pass_score_percent' => 85,
        'auto_reinspection_on_warning' => true,
        'sanitary_approval_number' => 'ONSSA-DAK-2026',
        'reference_prefix' => 'QCLAB',
    ])->assertStatus(200)
        ->assertJsonPath('quality_settings.evaluation_mode', 'weighted_score')
        ->assertJsonPath('quality_settings.sanitary_approval_number', 'ONSSA-DAK-2026')
        ->assertJsonPath('quality_settings.reference_prefix', 'QCLAB');

    $this->postJson('/api/quality-settings/reset')->assertStatus(200)
        ->assertJsonPath('quality_settings.evaluation_mode', 'strict_worst')
        ->assertJsonPath('quality_settings.reference_prefix', 'QC')
        ->assertJsonPath('quality_settings.sanitary_approval_number', null);
});

test('QualityEvaluationService evaluates numeric_range, eu_grade, score_scale, boolean, select, critical CCP breach, legacy sync, and immutable threshold_snapshot', function () {
    $evaluator = app(QualityEvaluationService::class);
    $settings = QualitySetting::current();

    $tempFrozen = QualityParameter::where('code', 'core_temp_frozen')->first();
    $skinParam = QualityParameter::where('code', 'eu_skin')->first();
    $foreignMatter = QualityParameter::where('code', 'foreign_matter_free')->first();

    // Custom score_scale and select params
    $scaleParam = QualityParameter::create([
        'code' => 'visual_score',
        'category' => 'custom',
        'name_fr' => 'Score visuel',
        'name_en' => 'Visual Score',
        'name_es' => 'Puntuación Visual',
        'input_type' => 'score_scale',
        'scale_min' => 1,
        'scale_max' => 5,
        'applies_to_modules' => ['production'],
        'applies_to_states' => ['frozen'],
        'is_active' => true,
    ]);
    $selectParam = QualityParameter::create([
        'code' => 'commercial_caliber',
        'category' => 'custom',
        'name_fr' => 'Calibre',
        'name_en' => 'Caliber',
        'name_es' => 'Calibre',
        'input_type' => 'select',
        'options' => [
            ['value' => 'premium', 'label_fr' => 'Premium', 'status' => 'pass', 'score' => 100],
            ['value' => 'mixed', 'label_fr' => 'Mixte', 'status' => 'warning', 'score' => 65],
            ['value' => 'undersized', 'label_fr' => 'Hors calibre', 'status' => 'fail', 'score' => 0],
        ],
        'applies_to_modules' => ['production'],
        'applies_to_states' => ['frozen'],
        'is_active' => true,
    ]);

    // numeric_range: pass (-20), warning (-16.5), fail (-10 -> critical breach!)
    $passTemp = $evaluator->evaluateItem($tempFrozen, ['numeric_value' => -20], $settings);
    $warnTemp = $evaluator->evaluateItem($tempFrozen, ['numeric_value' => -16.5], $settings);
    $failTemp = $evaluator->evaluateItem($tempFrozen, ['numeric_value' => -10], $settings);

    expect($passTemp['status'])->toBe('pass')
        ->and($passTemp['is_critical_breach'])->toBeFalse()
        ->and($warnTemp['status'])->toBe('warning')
        ->and($warnTemp['result'])->toBe('pass')
        ->and($failTemp['status'])->toBe('fail')
        ->and($failTemp['result'])->toBe('fail')
        ->and($failTemp['is_critical_breach'])->toBeTrue();

    // eu_grade
    $euB = $evaluator->evaluateItem($skinParam, ['value' => 'b'], $settings);
    expect($euB['status'])->toBe('warning')->and($euB['_score'])->toBe(65.0);

    // boolean critical failure
    $fmFail = $evaluator->evaluateItem($foreignMatter, ['boolean_value' => false], $settings);
    expect($fmFail['status'])->toBe('fail')->and($fmFail['is_critical_breach'])->toBeTrue();

    // score_scale
    $scalePass = $evaluator->evaluateItem($scaleParam, ['numeric_value' => 4], $settings);
    $scaleWarn = $evaluator->evaluateItem($scaleParam, ['numeric_value' => 3], $settings);
    expect($scalePass['status'])->toBe('pass')->and($scaleWarn['status'])->toBe('warning');

    // select
    $selWarn = $evaluator->evaluateItem($selectParam, ['value' => 'mixed'], $settings);
    expect($selWarn['status'])->toBe('warning')->and($selWarn['_score'])->toBe(65.0);

    // Persist on a Production QC and verify critical CCP auto-reject + bidirectional legacy sync + snapshot immutability
    $prodCat = ProductionCategory::create(['name' => 'Freeze Cat', 'enable_quality_control' => true]);
    $production = Production::create([
        'date' => '2026-12-20',
        'production_category_id' => $prodCat->id,
        'total_weight' => 1000,
        'total_price' => 12000,
    ]);

    $qc = QualityControl::create([
        'source_type' => 'production',
        'production_id' => $production->id,
        'storage_type' => 'frozen',
        'inspection_date' => '2026-12-20',
        'approval_status' => 'pending',
    ]);

    $evaluator->evaluateAndPersist($qc, [
        ['quality_parameter_id' => $skinParam->id, 'value' => 'extra'],
        ['quality_parameter_id' => $tempFrozen->id, 'numeric_value' => -10],
        ['quality_parameter_id' => $foreignMatter->id, 'boolean_value' => true],
    ], true);

    $qc->refresh();
    expect($qc->skin_grade)->toBe('extra')
        ->and((float) $qc->temperature)->toBe(-10.0)
        ->and($qc->overall_grade)->toBe('extra')
        ->and($qc->critical_failed)->toBeTrue()
        ->and($qc->conformity_status)->toBe('fail')
        ->and($qc->decision)->toBe('rejected')
        ->and($qc->evaluated_params_count)->toBe(3)
        ->and($qc->failed_params_count)->toBe(1);

    // Snapshot immutability: change tempFrozen max_value later and verify item snapshot still holds -15
    $tempItemBefore = $qc->items()->where('parameter_code', 'core_temp_frozen')->first();
    expect((float) $tempItemBefore->threshold_snapshot['max_value'])->toBe(-15.0);

    $tempFrozen->update(['max_value' => -5.0]);
    $tempItemAfter = $tempItemBefore->fresh();
    expect((float) $tempItemAfter->threshold_snapshot['max_value'])->toBe(-15.0)
        ->and($tempItemAfter->status)->toBe('fail');

    // Legacy 2-way sync: QC without items[] still evaluates legacy EU columns + temperature
    $legacyQc = QualityControl::create([
        'source_type' => 'production',
        'production_id' => $production->id,
        'storage_type' => 'fresh',
        'inspection_date' => '2026-12-21',
        'temperature' => 1.5,
        'skin_grade' => 'extra',
        'eye_grade' => 'a',
        'approval_status' => 'pending',
    ]);
    $evaluator->evaluateAndPersist($legacyQc, [], false);
    $legacyQc->refresh();

    expect($legacyQc->overall_grade)->toBe('a')
        ->and($legacyQc->decision)->toBe('accepted')
        ->and($legacyQc->conformity_status)->toBe('pass')
        ->and($legacyQc->evaluated_params_count)->toBe(3)
        ->and($legacyQc->items()->count())->toBe(3);
});

test('Multi-source QC CRUD works for Production, Charge, Shipping, and Standalone with KPIs, by-source RBAC, source-options, and category flags', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // Enable QC on Charge & Shipping categories via API
    $chargeCatRes = $this->postJson('/api/charge-categories', [
        'name_fr' => 'Réception Frais QC',
        'enable_quality_control' => true,
    ])->assertStatus(201)
        ->assertJsonPath('charge_category.enable_quality_control', true);
    $chargeCatId = $chargeCatRes->json('charge_category.id');

    $shipCatRes = $this->postJson('/api/shipping-categories', [
        'name_fr' => 'Expédition Export QC',
        'enable_quality_control' => true,
    ])->assertStatus(201)
        ->assertJsonPath('shipping_category.enable_quality_control', true);
    $shipCatId = $shipCatRes->json('shipping_category.id');

    $prodCat = ProductionCategory::create(['name' => 'Prod QC Cat', 'enable_quality_control' => true]);
    $supplier = Supplier::create(['name' => 'Armateur Test']);
    $client = Client::create(['name' => 'Export Client Test']);
    $family = FishFamily::create(['name_fr' => 'Pélagique', 'name_en' => 'Pelagic', 'name_es' => 'Pelágico']);
    $fish = FishType::create([
        'name_fr' => 'Sardine',
        'name_en' => 'Sardine',
        'name_es' => 'Sardina',
        'name_in_invoice' => 'SARDINE',
        'fish_family_id' => $family->id,
    ]);

    $charge = Charge::create([
        'date' => '2026-12-20',
        'charge_category_id' => $chargeCatId,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['REC-9001'],
        'total_weight' => 4500,
        'total_price' => 45000,
    ]);
    $dcc = DetailChargeCategory::create(['name_fr' => 'Achat Poisson', 'charge_category_id' => $chargeCatId]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $dcc->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $fish->id,
        'weight' => 4500,
        'unit_price' => 10,
        'total_price' => 45000,
    ]);

    $production = Production::create([
        'date' => '2026-12-21',
        'production_category_id' => $prodCat->id,
        'charge_id' => $charge->id,
        'production_tracking_number' => ['PRD-9001'],
        'total_weight' => 4200,
        'total_price' => 50000,
    ]);

    $shipping = Shipping::create([
        'date' => '2026-12-22',
        'shipping_category_id' => $shipCatId,
        'client_id' => $client->id,
        'shipping_tracking_number' => ['EXP-9001'],
        'total_weight' => 4000,
        'total_price' => 80000,
    ]);

    $freshTemp = QualityParameter::where('code', 'core_temp_fresh')->first();
    $frozenTemp = QualityParameter::where('code', 'core_temp_frozen')->first();
    $packaging = QualityParameter::where('code', 'packaging_integrity')->first();
    $freshTpl = QualityTemplate::where('code', 'fresh_reception_eu')->first();

    // 1. Create Charge QC (Pass)
    $chargeQcRes = $this->postJson('/api/quality-control', [
        'source_type' => 'charge',
        'charge_id' => $charge->id,
        'quality_template_id' => $freshTpl->id,
        'inspection_date' => '2026-12-20',
        'storage_type' => 'fresh',
        'inspection_type' => 'reception',
        'species' => 'Sardine',
        'quantity_kg' => 4500,
        'inspector_name' => 'Dr. Amine',
        'items' => [
            ['quality_parameter_id' => $freshTemp->id, 'numeric_value' => 1.2],
            ['quality_parameter_id' => $packaging->id, 'boolean_value' => true],
        ],
    ])->assertStatus(201);

    $chargeQcId = $chargeQcRes->json('quality_control.id');
    expect($chargeQcRes->json('quality_control.source_type'))->toBe('charge')
        ->and($chargeQcRes->json('quality_control.reference_code'))->toStartWith('QC-2026-')
        ->and($chargeQcRes->json('quality_control.conformity_status'))->toBe('pass')
        ->and((float) $chargeQcRes->json('quality_control.conformity_score'))->toBe(100.0);

    // 2. Create Shipping QC (Fail due to critical frozen temp)
    $shipQcRes = $this->postJson('/api/quality-control', [
        'source_type' => 'shipping',
        'shipping_id' => $shipping->id,
        'inspection_date' => '2026-12-22',
        'storage_type' => 'frozen',
        'inspection_type' => 'export_release',
        'species' => 'Sardine',
        'items' => [
            ['quality_parameter_id' => $frozenTemp->id, 'numeric_value' => -11.0],
            ['quality_parameter_id' => $packaging->id, 'boolean_value' => true],
        ],
    ])->assertStatus(201);

    expect($shipQcRes->json('quality_control.conformity_status'))->toBe('fail')
        ->and($shipQcRes->json('quality_control.critical_failed'))->toBeTrue()
        ->and($shipQcRes->json('quality_control.decision'))->toBe('rejected');

    // 3. Create Production QC (Warning)
    $prodQcRes = $this->postJson('/api/quality-control', [
        'source_type' => 'production',
        'production_id' => $production->id,
        'inspection_date' => '2026-12-21',
        'storage_type' => 'frozen',
        'inspection_type' => 'post_freezing',
        'items' => [
            ['quality_parameter_id' => $frozenTemp->id, 'numeric_value' => -16.5],
        ],
    ])->assertStatus(201);

    $prodQcId = $prodQcRes->json('quality_control.id');
    expect($prodQcRes->json('quality_control.conformity_status'))->toBe('warning');

    // Approve Charge QC
    $this->postJson("/api/quality-control/{$chargeQcId}/approve", [
        'approval_status' => 'approved',
    ])->assertStatus(200)
        ->assertJsonPath('quality_control.approval_status', 'approved');
    expect(QualityControl::find($chargeQcId)->approved_at)->not->toBeNull();

    // Global Hub Index & KPIs
    $hubRes = $this->getJson('/api/quality-controls')->assertStatus(200);
    expect($hubRes->json('kpis.total'))->toBe(3)
        ->and($hubRes->json('kpis.passed'))->toBe(1)
        ->and($hubRes->json('kpis.warning'))->toBe(1)
        ->and($hubRes->json('kpis.failed'))->toBe(1)
        ->and($hubRes->json('kpis.by_source.charge'))->toBe(1)
        ->and($hubRes->json('kpis.by_source.production'))->toBe(1)
        ->and($hubRes->json('kpis.by_source.shipping'))->toBe(1)
        ->and($hubRes->json('kpis.defect_pareto'))->toBeArray()->not->toBeEmpty()
        ->and($hubRes->json('kpis.trend'))->toHaveCount(3);

    // showRecord endpoint
    $this->getJson("/api/quality-controls/{$chargeQcId}")->assertStatus(200)
        ->assertJsonPath('quality_control.id', $chargeQcId);

    // source-options endpoint for charge, production, shipping
    $optCharge = $this->getJson('/api/quality-controls/source-options/charge')->assertStatus(200);
    expect($optCharge->json('options.0.id'))->toBe($charge->id)
        ->and($optCharge->json('options.0.species_list'))->toContain('Sardine')
        ->and($optCharge->json('options.0.tracking'))->toBe('REC-9001');

    $this->getJson('/api/quality-controls/source-options/production')->assertStatus(200)
        ->assertJsonPath('options.0.id', $production->id);
    $this->getJson('/api/quality-controls/source-options/shipping')->assertStatus(200)
        ->assertJsonPath('options.0.id', $shipping->id);

    // Eager-loaded quality_controls on Charges, Productions, Shippings list endpoints
    $chargesList = $this->getJson('/api/charges/get_charges?all=1')->assertStatus(200);
    expect($chargesList->json('charges.0.quality_controls'))->toHaveCount(1);

    $prodsList = $this->getJson('/api/productions?all=1')->assertStatus(200);
    expect($prodsList->json('productions.0.quality_controls'))->toHaveCount(1);

    $shipsList = $this->getJson('/api/shippings/get_shippings?all=1')->assertStatus(200);
    expect($shipsList->json('shippings.0.quality_controls'))->toHaveCount(1);

    // Auth bootstrap includes quality_parameters, quality_templates, quality_settings
    $meRes = $this->getJson('/api/me')->assertStatus(200);
    expect($meRes->json('quality_parameters'))->toHaveCount(17)
        ->and($meRes->json('quality_templates'))->toHaveCount(3)
        ->and($meRes->json('quality_settings.reference_prefix'))->toBe('QC');

    // by-source RBAC: charges.view user can read charge QC, forbidden on shipping/production QC & legacy /api/quality-control/{production}
    $chargesOnly = qcRoleUser(['charges.view']);
    Sanctum::actingAs($chargesOnly);
    $this->getJson("/api/quality-controls/by-source/charge/{$charge->id}")->assertStatus(200)
        ->assertJsonCount(1, 'quality_controls');
    $this->getJson("/api/quality-controls/by-source/shipping/{$shipping->id}")->assertStatus(403);
    $this->getJson("/api/quality-controls/by-source/production/{$production->id}")->assertStatus(403);
    $this->getJson("/api/quality-control/{$production->id}")->assertStatus(403);
});

test('GraphQL exposes qualityControls, qualityParameters, qualityTemplates, qualitySettings and module quality_controls', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $chargeCat = ChargeCategory::create(['name' => 'GQL Charge Cat', 'enable_quality_control' => true]);
    $charge = Charge::create([
        'date' => now()->toDateString(),
        'charge_category_id' => $chargeCat->id,
        'total_weight' => 500,
        'total_price' => 5000,
    ]);
    $qc = QualityControl::create([
        'reference_code' => QualityControl::generateReferenceCode(),
        'source_type' => 'charge',
        'charge_id' => $charge->id,
        'inspection_date' => now()->toDateString(),
        'conformity_status' => 'pass',
        'conformity_score' => 95.0,
        'overall_grade' => 'extra',
        'decision' => 'accepted_premium',
        'approval_status' => 'approved',
    ]);

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => '{
            qualityParameters(active_only: true) { id code category input_type }
            qualityTemplates(active_only: true) { id code source_module parameter_ids }
            qualitySettings { id reference_prefix evaluation_mode }
            qualityControls { id reference_code source_type conformity_status conformity_score }
            charges(all: true) {
                id
                charge_category { id enable_quality_control }
                quality_control { id status overall_score conformity_status }
                quality_controls { id reference_code conformity_status conformity_score }
            }
        }',
    ])->assertStatus(200);

    expect($gqlRes->json('errors'))->toBeNull()
        ->and($gqlRes->json('data.qualityParameters'))->toHaveCount(17)
        ->and($gqlRes->json('data.qualityTemplates'))->toHaveCount(3)
        ->and($gqlRes->json('data.qualitySettings.reference_prefix'))->toBe('QC')
        ->and($gqlRes->json('data.qualityControls.0.id'))->toBe((string) $qc->id)
        ->and($gqlRes->json('data.charges.0.charge_category.enable_quality_control'))->toBeTrue()
        ->and($gqlRes->json('data.charges.0.quality_controls.0.conformity_status'))->toBe('pass');
});

test('clearing legacy-backed parameters on update clears legacy columns, avoids duplicate items, and does not resurrect stale values on fresh-to-frozen switch', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $prodCat = ProductionCategory::create(['name' => 'Clear Test Prod Cat', 'enable_quality_control' => true]);
    $production = Production::create([
        'date' => '2026-12-20',
        'production_category_id' => $prodCat->id,
        'total_weight' => 1000,
        'total_price' => 10000,
    ]);

    $skinParam = QualityParameter::where('code', 'eu_skin')->first();
    $freshTemp = QualityParameter::where('code', 'core_temp_fresh')->first();
    $frozenTemp = QualityParameter::where('code', 'core_temp_frozen')->first();
    $packaging = QualityParameter::where('code', 'packaging_integrity')->first();

    // Create fresh QC with eu_skin + core_temp_fresh + packaging
    $createRes = $this->postJson('/api/quality-control', [
        'source_type' => 'production',
        'production_id' => $production->id,
        'storage_type' => 'fresh',
        'inspection_date' => '2026-12-20',
        'items' => [
            ['quality_parameter_id' => $skinParam->id, 'value' => 'extra'],
            ['quality_parameter_id' => $freshTemp->id, 'numeric_value' => 1.5],
            ['quality_parameter_id' => $packaging->id, 'boolean_value' => true],
        ],
    ])->assertStatus(201);

    $qcId = $createRes->json('quality_control.id');
    $qc = QualityControl::find($qcId);
    expect($qc->skin_grade)->toBe('extra')
        ->and((float) $qc->temperature)->toBe(1.5)
        ->and($qc->items()->count())->toBe(3);

    // Update: explicitly clear eu_skin and core_temp_fresh (value: null) while keeping packaging = true
    $updateRes = $this->putJson("/api/quality-control/{$qcId}", [
        'storage_type' => 'fresh',
        'inspection_date' => '2026-12-20',
        'items' => [
            ['quality_parameter_id' => $skinParam->id, 'value' => null],
            ['quality_parameter_id' => $freshTemp->id, 'numeric_value' => null],
            ['quality_parameter_id' => $packaging->id, 'boolean_value' => true],
        ],
    ])->assertStatus(200);

    $qc->refresh();
    expect($qc->skin_grade)->toBeNull()
        ->and($qc->temperature)->toBeNull()
        ->and($qc->overall_grade)->toBeNull()
        ->and($qc->conformity_status)->toBe('pass')
        ->and($qc->evaluated_params_count)->toBe(1)
        ->and($qc->items()->count())->toBe(3)
        ->and($qc->items()->where('quality_parameter_id', $skinParam->id)->count())->toBe(1)
        ->and($qc->items()->where('quality_parameter_id', $freshTemp->id)->count())->toBe(1)
        ->and($qc->items()->where('quality_parameter_id', $skinParam->id)->first()->status)->toBe('n_a')
        ->and($qc->items()->where('quality_parameter_id', $freshTemp->id)->first()->status)->toBe('n_a');

    // Re-populate fresh temp, then switch to frozen WITHOUT entering frozen temp -> must NOT resurrect old fresh temp as critical CCP fail!
    $this->putJson("/api/quality-control/{$qcId}", [
        'storage_type' => 'fresh',
        'inspection_date' => '2026-12-20',
        'items' => [
            ['quality_parameter_id' => $skinParam->id, 'value' => 'a'],
            ['quality_parameter_id' => $freshTemp->id, 'numeric_value' => 2.0],
        ],
    ])->assertStatus(200);

    $this->putJson("/api/quality-control/{$qcId}", [
        'storage_type' => 'frozen',
        'inspection_date' => '2026-12-20',
        'items' => [
            ['quality_parameter_id' => $frozenTemp->id, 'numeric_value' => null],
            ['quality_parameter_id' => $packaging->id, 'boolean_value' => true],
        ],
    ])->assertStatus(200);

    $qc->refresh();
    expect($qc->skin_grade)->toBeNull()
        ->and($qc->temperature)->toBeNull()
        ->and($qc->critical_failed)->toBeFalse()
        ->and($qc->conformity_status)->toBe('pass')
        ->and($qc->evaluated_params_count)->toBe(1)
        ->and($qc->items()->count())->toBe(2);
});

test('upgrade_quality_control_and_parameters migration down() and up() are cleanly reversible on SQLite', function () {
    $migration = require database_path('migrations/2026_12_29_100001_upgrade_quality_control_and_parameters.php');

    $migration->down();
    expect(\Illuminate\Support\Facades\Schema::hasTable('quality_parameters'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Schema::hasTable('quality_templates'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Schema::hasTable('quality_settings'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('quality_controls', 'reference_code'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('quality_control_items', 'parameter_code'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('charge_categories', 'enable_quality_control'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('shipping_categories', 'enable_quality_control'))->toBeFalse();

    $migration->up();
    expect(QualityParameter::count())->toBe(17)
        ->and(QualityTemplate::count())->toBe(3)
        ->and(QualitySetting::count())->toBe(1)
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('quality_controls', 'reference_code'))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('quality_control_items', 'parameter_code'))->toBeTrue();
});

test('GET /api/quality-controls supports ids[] and CSV ids preserving exact requested order with full items.parameter and source relations, plus storage_type filtering', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $chargeCat = ChargeCategory::create(['name' => 'Batch Print Charge Cat', 'enable_quality_control' => true]);
    $prodCat = ProductionCategory::create(['name' => 'Batch Print Prod Cat', 'enable_quality_control' => true]);
    $shipCat = ShippingCategory::create(['name' => 'Batch Print Ship Cat', 'enable_quality_control' => true]);
    $supplier = Supplier::create(['name' => 'Supplier Batch']);
    $client = Client::create(['name' => 'Client Batch']);

    $charge = Charge::create([
        'date' => '2026-12-10',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['REC-BP-1'],
        'total_weight' => 1200,
        'total_price' => 12000,
    ]);
    $production = Production::create([
        'date' => '2026-12-11',
        'production_category_id' => $prodCat->id,
        'charge_id' => $charge->id,
        'production_tracking_number' => ['PRD-BP-2'],
        'total_weight' => 1100,
        'total_price' => 15000,
    ]);
    $shipping = Shipping::create([
        'date' => '2026-12-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'shipping_tracking_number' => ['EXP-BP-3'],
        'total_weight' => 1000,
        'total_price' => 20000,
    ]);

    $freshTemp = QualityParameter::where('code', 'core_temp_fresh')->first();
    $frozenTemp = QualityParameter::where('code', 'core_temp_frozen')->first();
    $packaging = QualityParameter::where('code', 'packaging_integrity')->first();

    // Create 3 QCs with ascending dates so default DESC order would be [qc3, qc2, qc1]
    $qc1Res = $this->postJson('/api/quality-control', [
        'source_type' => 'charge',
        'charge_id' => $charge->id,
        'inspection_date' => '2026-12-10',
        'storage_type' => 'fresh',
        'species' => 'Sardine',
        'items' => [
            ['quality_parameter_id' => $freshTemp->id, 'numeric_value' => 1.0],
        ],
    ])->assertStatus(201);
    $qc1Id = (int) $qc1Res->json('quality_control.id');

    $qc2Res = $this->postJson('/api/quality-control', [
        'source_type' => 'production',
        'production_id' => $production->id,
        'inspection_date' => '2026-12-11',
        'storage_type' => 'chilled',
        'species' => 'Maquereau',
        'items' => [
            ['quality_parameter_id' => $packaging->id, 'boolean_value' => true],
        ],
    ])->assertStatus(201);
    $qc2Id = (int) $qc2Res->json('quality_control.id');

    $qc3Res = $this->postJson('/api/quality-control', [
        'source_type' => 'shipping',
        'shipping_id' => $shipping->id,
        'inspection_date' => '2026-12-12',
        'storage_type' => 'frozen',
        'species' => 'Poulpe',
        'items' => [
            ['quality_parameter_id' => $frozenTemp->id, 'numeric_value' => -19.5],
        ],
    ])->assertStatus(201);
    $qc3Id = (int) $qc3Res->json('quality_control.id');

    // 1. Array ids[] query preserving exact non-default order [qc2, qc1, qc3]
    $arrRes = $this->getJson("/api/quality-controls?ids[]={$qc2Id}&ids[]={$qc1Id}&ids[]={$qc3Id}")
        ->assertStatus(200);

    $returnedIds = collect($arrRes->json('quality_controls'))->pluck('id')->all();
    expect($returnedIds)->toBe([$qc2Id, $qc1Id, $qc3Id])
        ->and($arrRes->json('quality_controls.0.items.0.parameter.code'))->toBe('packaging_integrity')
        ->and($arrRes->json('quality_controls.0.production.production_tracking_number'))->toBe(['PRD-BP-2'])
        ->and($arrRes->json('quality_controls.1.items.0.parameter.code'))->toBe('core_temp_fresh')
        ->and($arrRes->json('quality_controls.1.charge.reception_tracking_number'))->toBe(['REC-BP-1'])
        ->and($arrRes->json('quality_controls.2.items.0.parameter.code'))->toBe('core_temp_frozen')
        ->and($arrRes->json('quality_controls.2.shipping.shipping_tracking_number'))->toBe(['EXP-BP-3']);

    // 2. CSV ids query with duplicates and invalid tokens sanitized, preserving [qc1, qc3]
    $csvRes = $this->getJson("/api/quality-controls?ids={$qc1Id},0,-5,abc,{$qc3Id},{$qc1Id}")
        ->assertStatus(200);

    expect(collect($csvRes->json('quality_controls'))->pluck('id')->all())
        ->toBe([$qc1Id, $qc3Id]);

    // 3. storage_type single string filter
    $frozenRes = $this->getJson('/api/quality-controls?storage_type=frozen')
        ->assertStatus(200);
    expect(collect($frozenRes->json('quality_controls'))->pluck('id')->all())
        ->toBe([$qc3Id]);

    // 4. storage_type array filter
    $multiStorageRes = $this->getJson('/api/quality-controls?storage_type[]=fresh&storage_type[]=chilled')
        ->assertStatus(200);
    expect(collect($multiStorageRes->json('quality_controls'))->pluck('id')->all())
        ->toEqualCanonicalizing([$qc1Id, $qc2Id]);

    // 5. storage_type=all returns all 3
    $allStorageRes = $this->getJson('/api/quality-controls?storage_type=all')
        ->assertStatus(200);
    expect($allStorageRes->json('quality_controls'))->toHaveCount(3);
});

test('POST /api/quality-controls/bulk-approve updates multiple QCs atomically, sets approver/reinspection, broadcasts 1 summary WS event, and enforces RBAC', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Bulk App Charge Cat', 'enable_quality_control' => true]);
    $prodCat = ProductionCategory::create(['name' => 'Bulk App Prod Cat', 'enable_quality_control' => true]);
    $shipCat = ShippingCategory::create(['name' => 'Bulk App Ship Cat', 'enable_quality_control' => true]);

    $charge = Charge::create([
        'date' => '2026-12-15',
        'charge_category_id' => $chargeCat->id,
        'total_weight' => 800,
        'total_price' => 8000,
    ]);
    $production = Production::create([
        'date' => '2026-12-15',
        'production_category_id' => $prodCat->id,
        'charge_id' => $charge->id,
        'total_weight' => 750,
        'total_price' => 9000,
    ]);
    $shipping = Shipping::create([
        'date' => '2026-12-15',
        'shipping_category_id' => $shipCat->id,
        'total_weight' => 700,
        'total_price' => 11000,
    ]);

    $qcCharge = QualityControl::create([
        'reference_code' => QualityControl::generateReferenceCode('2026-12-15'),
        'source_type' => 'charge',
        'charge_id' => $charge->id,
        'inspection_date' => '2026-12-15',
        'approval_status' => 'pending',
        'notes' => 'Initial note',
    ]);
    $qcProd = QualityControl::create([
        'reference_code' => QualityControl::generateReferenceCode('2026-12-15'),
        'source_type' => 'production',
        'production_id' => $production->id,
        'inspection_date' => '2026-12-15',
        'approval_status' => 'pending',
    ]);
    $qcShip = QualityControl::create([
        'reference_code' => QualityControl::generateReferenceCode('2026-12-15'),
        'source_type' => 'shipping',
        'shipping_id' => $shipping->id,
        'inspection_date' => '2026-12-15',
        'approval_status' => 'pending',
    ]);

    // Unauthorized viewer (quality_control.view only) -> 403
    $viewer = qcRoleUser(['quality_control.view']);
    Sanctum::actingAs($viewer);
    $this->postJson('/api/quality-controls/bulk-approve', [
        'ids' => [$qcCharge->id, $qcProd->id],
        'approval_status' => 'approved',
    ])->assertStatus(403);

    // Authorized editor (quality_control.edit) -> needs_reinspection sets reinspection_required = true
    $editor = qcRoleUser(['quality_control.view', 'quality_control.edit']);
    Sanctum::actingAs($editor);

    Event::fake([ModelChanged::class]);

    $reinspRes = $this->postJson('/api/quality-controls/bulk-approve', [
        'ids' => [$qcProd->id, $qcCharge->id, $qcShip->id],
        'approval_status' => 'needs_reinspection',
        'notes' => 'Recheck core temp',
        'corrective_action' => 'Re-freeze tunnel B',
    ])->assertStatus(200);

    expect($reinspRes->json('updated_count'))->toBe(3)
        ->and($reinspRes->json('updated_ids'))->toBe([$qcProd->id, $qcCharge->id, $qcShip->id])
        ->and(collect($reinspRes->json('quality_controls'))->pluck('id')->all())
        ->toBe([$qcProd->id, $qcCharge->id, $qcShip->id]);

    foreach ([$qcCharge->fresh(), $qcProd->fresh(), $qcShip->fresh()] as $fresh) {
        expect($fresh->approval_status)->toBe('needs_reinspection')
            ->and((int) $fresh->approved_by)->toBe($editor->id)
            ->and($fresh->approved_at)->not->toBeNull()
            ->and($fresh->reinspection_required)->toBeTrue()
            ->and($fresh->corrective_action)->toBe('Re-freeze tunnel B');
    }
    expect($qcCharge->fresh()->notes)->toBe("Initial note\nRecheck core temp")
        ->and($qcProd->fresh()->notes)->toBe('Recheck core temp');

    // Exactly 1 summary WS event broadcast to quality-control + charges + productions + shippings
    $wsEvents = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $ev) => $ev->model === 'QualityControl')
        ->values();
    expect($wsEvents)->toHaveCount(1);
    $ev = $wsEvents->first();
    expect($ev->action)->toBe('updated')
        ->and($ev->recordData['updated_count'])->toBe(3)
        ->and($ev->recordData['updated_ids'])->toBe([$qcProd->id, $qcCharge->id, $qcShip->id])
        ->and($ev->recordData['approval_status'])->toBe('needs_reinspection');
    $channelNames = array_map(fn ($ch) => $ch->name, $ev->broadcastOn());
    expect($channelNames)->toContain(
        'private-quality-control',
        'private-charges',
        'private-productions',
        'private-shippings'
    );

    // Authorized manager (quality_control.manage) -> approved clears reinspection_required
    $manager = qcRoleUser(['quality_control.manage']);
    Sanctum::actingAs($manager);
    $approveRes = $this->postJson('/api/quality-controls/bulk-approve', [
        'ids' => [$qcCharge->id, $qcProd->id],
        'approval_status' => 'approved',
    ])->assertStatus(200);

    expect($approveRes->json('updated_count'))->toBe(2)
        ->and($qcCharge->fresh()->approval_status)->toBe('approved')
        ->and((int) $qcCharge->fresh()->approved_by)->toBe($manager->id)
        ->and($qcCharge->fresh()->approved_at)->not->toBeNull()
        ->and($qcCharge->fresh()->reinspection_required)->toBeFalse()
        ->and($qcProd->fresh()->approval_status)->toBe('approved')
        ->and($qcProd->fresh()->reinspection_required)->toBeFalse();
});

test('POST /api/quality-controls/bulk-delete soft-deletes multiple QCs atomically, broadcasts 1 summary WS event, and enforces RBAC', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Bulk Del Charge Cat', 'enable_quality_control' => true]);
    $shipCat = ShippingCategory::create(['name' => 'Bulk Del Ship Cat', 'enable_quality_control' => true]);

    $charge = Charge::create([
        'date' => '2026-12-16',
        'charge_category_id' => $chargeCat->id,
        'total_weight' => 500,
        'total_price' => 5000,
    ]);
    $shipping = Shipping::create([
        'date' => '2026-12-16',
        'shipping_category_id' => $shipCat->id,
        'total_weight' => 450,
        'total_price' => 7000,
    ]);

    $qc1 = QualityControl::create([
        'reference_code' => QualityControl::generateReferenceCode('2026-12-16'),
        'source_type' => 'charge',
        'charge_id' => $charge->id,
        'inspection_date' => '2026-12-16',
        'approval_status' => 'pending',
    ]);
    $qc2 = QualityControl::create([
        'reference_code' => QualityControl::generateReferenceCode('2026-12-16'),
        'source_type' => 'shipping',
        'shipping_id' => $shipping->id,
        'inspection_date' => '2026-12-16',
        'approval_status' => 'pending',
    ]);
    $qcKeep = QualityControl::create([
        'reference_code' => QualityControl::generateReferenceCode('2026-12-16'),
        'source_type' => 'standalone',
        'inspection_date' => '2026-12-16',
        'approval_status' => 'pending',
    ]);

    // Unauthorized users (view / edit without delete) -> 403
    $viewer = qcRoleUser(['quality_control.view', 'quality_control.edit']);
    Sanctum::actingAs($viewer);
    $this->postJson('/api/quality-controls/bulk-delete', [
        'ids' => [$qc1->id, $qc2->id],
    ])->assertStatus(403);

    // Authorized deleter -> 200 & soft-deleted
    $deleter = qcRoleUser(['quality_control.delete']);
    Sanctum::actingAs($deleter);

    Event::fake([ModelChanged::class]);

    $delRes = $this->postJson('/api/quality-controls/bulk-delete', [
        'ids' => [$qc2->id, $qc1->id],
    ])->assertStatus(200);

    expect($delRes->json('deleted_count'))->toBe(2)
        ->and($delRes->json('deleted_ids'))->toBe([$qc2->id, $qc1->id]);

    $this->assertSoftDeleted('quality_controls', ['id' => $qc1->id]);
    $this->assertSoftDeleted('quality_controls', ['id' => $qc2->id]);
    expect(QualityControl::find($qcKeep->id))->not->toBeNull();

    // Exactly 1 summary WS event broadcast to quality-control + charges + shippings (NOT productions)
    $wsEvents = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $ev) => $ev->model === 'QualityControl')
        ->values();
    expect($wsEvents)->toHaveCount(1);
    $ev = $wsEvents->first();
    expect($ev->action)->toBe('deleted')
        ->and($ev->recordData['deleted_count'])->toBe(2)
        ->and($ev->recordData['deleted_ids'])->toBe([$qc2->id, $qc1->id]);
    $channelNames = array_map(fn ($ch) => $ch->name, $ev->broadcastOn());
    expect($channelNames)->toContain('private-quality-control', 'private-charges', 'private-shippings')
        ->not->toContain('private-productions');

    // Re-deleting already soft-deleted IDs -> 422
    $this->postJson('/api/quality-controls/bulk-delete', [
        'ids' => [$qc1->id],
    ])->assertStatus(422);
});
