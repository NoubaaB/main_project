<?php

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleApproval;
use App\Models\AiBusinessRuleVersion;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\FishFamily;
use App\Models\FishProcessType;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeDomainAggregator;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeHgtReconciliationService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use App\Services\Ai\BusinessKnowledge\RuleAstValidator;
use Database\Seeders\BusinessKnowledgeHgtPilotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * @param array<int, string> $permissions
 */
function bk7MakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true, string $prefix = 'BK7'): User
{
    $role = Role::create([
        'name' => $prefix . ' Role ' . Str::random(6),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'name' => $prefix . ' User ' . Str::random(6),
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Seed minimal Stage 7 domain catalogs (HGT, non-HGT ENTIER, no-process fish, Guano Entier, Guano HGT).
 *
 * @return array<string, mixed>
 */
function bk7SeedCatalogs(): array
{
    $uid = strtoupper(Str::random(6));

    $family = FishFamily::create([
        'name_fr' => 'Pélagique ' . $uid,
        'name_en' => 'Pelagic ' . $uid,
        'name_es' => 'Pelágico ' . $uid,
    ]);

    $procHgt = FishProcessType::withTrashed()->firstOrCreate(['name' => 'HGT']);
    $procEntier = FishProcessType::withTrashed()->firstOrCreate(['name' => 'ENTIER']);

    $freshHgtFish = FishType::create([
        'name_fr' => 'Sardine Fraîche HGT ' . $uid,
        'name_en' => 'Fresh HGT Sardine ' . $uid,
        'name_es' => 'Sardina Fresca HGT ' . $uid,
        'name_in_invoice' => 'SARD_FHGT_' . $uid,
        'type' => 'fresh',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procHgt->id,
    ]);

    $freshEntierFish = FishType::create([
        'name_fr' => 'Sardine Fraîche Entière ' . $uid,
        'name_en' => 'Fresh Whole Sardine ' . $uid,
        'name_es' => 'Sardina Fresca Entera ' . $uid,
        'name_in_invoice' => 'SARD_FENT_' . $uid,
        'type' => 'fresh',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procEntier->id,
    ]);

    $frozenHgtFish = FishType::create([
        'name_fr' => 'Sardine Congelée HGT ' . $uid,
        'name_en' => 'Frozen HGT Sardine ' . $uid,
        'name_es' => 'Sardina Congelada HGT ' . $uid,
        'name_in_invoice' => 'SARD_ZHGT_' . $uid,
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procHgt->id,
    ]);

    $frozenEntierFish = FishType::create([
        'name_fr' => 'Sardine Congelée Entière ' . $uid,
        'name_en' => 'Frozen Whole Sardine ' . $uid,
        'name_es' => 'Sardina Congelada Entera ' . $uid,
        'name_in_invoice' => 'SARD_ZENT_' . $uid,
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procEntier->id,
    ]);

    $fishWithoutProcess = FishType::create([
        'name_fr' => 'Poisson Sans Process ' . $uid,
        'name_en' => 'Fish No Process ' . $uid,
        'name_es' => 'Pescado Sin Proceso ' . $uid,
        'name_in_invoice' => 'FISH_NOPROC_' . $uid,
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => null,
    ]);

    $guanoEntier = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => 'Guano Entier'],
        [
            'name_fr' => 'Guano Entier',
            'name_es' => 'Guano Entero',
            'name_in_invoice' => 'GUANO_ENTIER_' . $uid,
            'process' => 'ENTIER',
        ]
    );

    $guanoExactHgt = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => 'hgt'],
        [
            'name_fr' => 'hgt',
            'name_es' => 'hgt',
            'name_in_invoice' => 'GUANO_HGT_EXACT_' . $uid,
            'process' => 'HGT',
        ]
    );

    $chargeCatProd = ChargeCategory::create([
        'name' => 'Réception Production ' . $uid,
        'is_production' => true,
    ]);
    $detailChargeCatProd = DetailChargeCategory::create([
        'name' => 'Poisson Frais Prod ' . $uid,
        'charge_category_id' => $chargeCatProd->id,
    ]);

    $chargeCatNonProd = ChargeCategory::create([
        'name' => 'Achat Externe ' . $uid,
        'is_production' => false,
    ]);
    $detailChargeCatNonProd = DetailChargeCategory::create([
        'name' => 'Poisson Non Prod ' . $uid,
        'charge_category_id' => $chargeCatNonProd->id,
    ]);

    $prodCat = ProductionCategory::create(['name' => 'Production Stage7 ' . $uid]);
    $detailProdCat = DetailProductionCategory::create([
        'name' => 'Ligne Stage7 ' . $uid,
        'production_category_id' => $prodCat->id,
        'warehouse_operation' => 'stock_in',
    ]);

    return compact(
        'family',
        'procHgt',
        'procEntier',
        'freshHgtFish',
        'freshEntierFish',
        'frozenHgtFish',
        'frozenEntierFish',
        'fishWithoutProcess',
        'guanoEntier',
        'guanoExactHgt',
        'chargeCatProd',
        'detailChargeCatProd',
        'chargeCatNonProd',
        'detailChargeCatNonProd',
        'prodCat',
        'detailProdCat'
    );
}

/**
 * Helper to execute an in-memory single-variable aggregation through BusinessKnowledgeDomainAggregator.
 *
 * @return array<string, mixed>
 */
function bk7AggregateSingleFilter(
    string $sourceKey,
    string $filterField,
    string $op,
    mixed $value,
    string $aggregate = 'SUM',
    string $field = 'weight',
    string $dateFrom = '2026-12-01',
    string $dateTo = '2026-12-31'
): array {
    /** @var BusinessKnowledgeDomainAggregator $aggregator */
    $aggregator = app(BusinessKnowledgeDomainAggregator::class);

    $version = new AiBusinessRuleVersion([
        'variables' => [[
            'name' => 'probe_var',
            'source_key' => $sourceKey,
            'aggregate' => $aggregate,
            'field' => $field,
            'filters' => [[
                'field' => $filterField,
                'op' => $op,
                'value' => $value,
            ]],
        ]],
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ]);

    return $aggregator->aggregateVersionVariables($version, [
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// Vector 1: Strict Boolean & Operator Filter Injection
// ─────────────────────────────────────────────────────────────────────────────

it('rejects invalid boolean values and disallowed operators on all 4 HGT batch-scope filters without SQL errors or injection', function () {
    $cat = bk7SeedCatalogs();

    // Seed a real production so DROP TABLE injection would be immediately detectable
    $charge = Charge::create(['date' => '2026-12-15', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 500,
    ]);
    $prod = Production::create([
        'date' => '2026-12-15',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $charge->id,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 300,
    ]);

    $operator = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'production.view',
        'charges.view',
    ], prefix: 'Vector1Op');

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);
    /** @var RuleAstValidator $astValidator */
    $astValidator = app(RuleAstValidator::class);

    $targets = [
        ['source' => 'production_details', 'field' => 'production_has_hgt_fish'],
        ['source' => 'production_details', 'field' => 'production_only_hgt_fish'],
        ['source' => 'charge_details', 'field' => 'linked_to_hgt_production'],
        ['source' => 'charge_details', 'field' => 'linked_to_pure_hgt_production'],
    ];

    $invalidValues = [
        'yes',
        'no',
        'DROP TABLE productions;',
        "true' OR '1'='1",
        null,
        [true],
        ['true'],
        [],
        2,
        -1,
        '',
    ];

    $invalidOperators = [
        '>',
        'like',
        'in',
        'not_in',
        'eq_ci',
        'contains_ci',
        'is_null',
        'is_not_null',
    ];

    foreach ($targets as $target) {
        $sourceKey = $target['source'];
        $filterField = $target['field'];

        foreach ($invalidValues as $badVal) {
            $aggRes = bk7AggregateSingleFilter($sourceKey, $filterField, '=', $badVal);
            expect($aggRes['ok'])->toBeFalse("Expected validation failure for {$filterField} = " . var_export($badVal, true))
                ->and($aggRes['status'])->toBe('validation_error')
                ->and($aggRes['values'])->toBe([]);

            $version = new AiBusinessRuleVersion([
                'formula_ast' => ['type' => 'variable', 'name' => 'probe_var'],
                'variables' => [[
                    'name' => 'probe_var',
                    'source_key' => $sourceKey,
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [['field' => $filterField, 'op' => '=', 'value' => $badVal]],
                ]],
                'allowed_filters' => ['date_from', 'date_to'],
                'unit' => 'kg',
                'precision' => 2,
                'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
                'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
                'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
            ]);

            $prevRes = $calc->previewVersion($operator, $version, [
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]);
            expect($prevRes['ok'])->toBeFalse()
                ->and($prevRes['status'])->toBe('validation_error');
        }

        foreach ($invalidOperators as $badOp) {
            $valForOp = in_array($badOp, ['in', 'not_in'], true)
                ? [true]
                : (in_array($badOp, ['is_null', 'is_not_null'], true) ? null : true);

            $aggOpRes = bk7AggregateSingleFilter($sourceKey, $filterField, $badOp, $valForOp);
            expect($aggOpRes['ok'])->toBeFalse("Expected validation failure for {$filterField} {$badOp}")
                ->and($aggOpRes['status'])->toBe('validation_error');

            $version = new AiBusinessRuleVersion([
                'formula_ast' => ['type' => 'variable', 'name' => 'probe_var'],
                'variables' => [[
                    'name' => 'probe_var',
                    'source_key' => $sourceKey,
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [['field' => $filterField, 'op' => $badOp, 'value' => $valForOp]],
                ]],
                'allowed_filters' => ['date_from', 'date_to'],
                'unit' => 'kg',
                'precision' => 2,
                'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
                'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
                'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
            ]);

            $prevOpRes = $calc->previewVersion($operator, $version, [
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]);
            expect($prevOpRes['ok'])->toBeFalse()
                ->and($prevOpRes['status'])->toBe('validation_error');
        }

        // RuleAstValidator must also directly reject '>', 'like', SQLi 'DROP TABLE productions;', null with '=', and arrays with '='
        foreach ([
            ['op' => '>', 'value' => true],
            ['op' => 'like', 'value' => 'true'],
            ['op' => '=', 'value' => 'DROP TABLE productions;'],
            ['op' => '=', 'value' => null],
            ['op' => '=', 'value' => [true]],
        ] as $astBadFilter) {
            $astCheck = $astValidator->validate([
                'formula_ast' => ['type' => 'variable', 'name' => 'probe_var'],
                'variables' => [[
                    'name' => 'probe_var',
                    'source_key' => $sourceKey,
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [array_merge(['field' => $filterField], $astBadFilter)],
                ]],
                'unit' => 'kg',
            ]);
            expect($astCheck['valid'])->toBeFalse();
        }
    }

    // Verify valid boolean forms (= true, = '1', != false) still work and productions table is completely intact
    expect(Production::count())->toBe(1)
        ->and(DetailProduction::count())->toBe(1)
        ->and(bk7AggregateSingleFilter('production_details', 'production_only_hgt_fish', '=', '1')['values']['probe_var'])->toBe(300.0)
        ->and(bk7AggregateSingleFilter('production_details', 'production_only_hgt_fish', '!=', false)['values']['probe_var'])->toBe(300.0)
        ->and(bk7AggregateSingleFilter('charge_details', 'linked_to_pure_hgt_production', '=', 'true')['values']['probe_var'])->toBe(500.0)
        ->and(bk7AggregateSingleFilter('charge_details', 'linked_to_pure_hgt_production', '!=', 0)['values']['probe_var'])->toBe(500.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 2: Zero-Fish Production Edge Case
// ─────────────────────────────────────────────────────────────────────────────

it('does not falsely match a zero-fish Guano-Entier-only production under production_only_hgt_fish = true or linked_to_pure_hgt_production = true', function () {
    $cat = bk7SeedCatalogs();

    // Charge linked to Guano-only production (must NOT match linked_to_pure_hgt_production = true)
    $guanoOnlyCharge = Charge::create(['date' => '2026-12-16', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $guanoOnlyCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 800,
    ]);

    // Production with ONLY Guano Entier (ZERO FishType detail_productions rows)
    $guanoOnlyProd = Production::create([
        'date' => '2026-12-16',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $guanoOnlyCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $guanoOnlyProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 250,
    ]);

    // Control pure-HGT production (600 kg HGT fish + 100 kg Guano Entier) linked to 1000 kg fresh charge
    $pureCharge = Charge::create(['date' => '2026-12-16', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $pureCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 1000,
    ]);
    $pureProd = Production::create([
        'date' => '2026-12-16',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $pureCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $pureProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $pureProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 100,
    ]);

    // Guano-only production (250 kg) must NOT match production_only_hgt_fish = true or production_has_hgt_fish = true
    $onlyHgtAll = bk7AggregateSingleFilter('production_details', 'production_only_hgt_fish', '=', true);
    expect($onlyHgtAll['ok'])->toBeTrue()
        ->and($onlyHgtAll['values']['probe_var'])->toBe(700.0) // 600 + 100 (NOT 950)
        ->and($onlyHgtAll['details']['probe_var']['row_count'])->toBe(2);

    $hasHgtAll = bk7AggregateSingleFilter('production_details', 'production_has_hgt_fish', '=', true);
    expect($hasHgtAll['ok'])->toBeTrue()
        ->and($hasHgtAll['values']['probe_var'])->toBe(700.0);

    // Guano-only production MUST match production_only_hgt_fish = false
    $notOnlyHgt = bk7AggregateSingleFilter('production_details', 'production_only_hgt_fish', '=', false);
    expect($notOnlyHgt['ok'])->toBeTrue()
        ->and($notOnlyHgt['values']['probe_var'])->toBe(250.0)
        ->and($notOnlyHgt['details']['probe_var']['row_count'])->toBe(1);

    // Charge linked to Guano-only production (800 kg) must NOT match linked_to_pure_hgt_production = true
    $linkedPure = bk7AggregateSingleFilter('charge_details', 'linked_to_pure_hgt_production', '=', true);
    expect($linkedPure['ok'])->toBeTrue()
        ->and($linkedPure['values']['probe_var'])->toBe(1000.0)
        ->and($linkedPure['details']['probe_var']['row_count'])->toBe(1);

    // Revised Draft v2 reconciliation excludes the Guano-only production and its charge cleanly
    /** @var BusinessKnowledgeHgtReconciliationService $reconciler */
    $reconciler = app(BusinessKnowledgeHgtReconciliationService::class);
    $report = $reconciler->reconcile('2026-12-01', '2026-12-31');

    expect($report['ok'])->toBeTrue()
        ->and($report['revised_v2']['reconciliation']['matched'])->toBeTrue()
        ->and($report['revised_v2']['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['revised_v2']['engine']['inputs']['hgt_fish_production_weight'])->toBe(600.0)
        ->and($report['revised_v2']['engine']['inputs']['hgt_guano_production_weight'])->toBe(100.0)
        ->and($report['revised_v2']['engine']['inputs']['hgt_charge_weight'])->toBe(1000.0)
        ->and($report['revised_v2']['engine']['value'])->toBe(70.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 3: Soft-Delete, Mixed-Batch Boundary, Morph Variants & Multi-Detail Charges
// ─────────────────────────────────────────────────────────────────────────────

it('handles soft-deleted vs active non-HGT rows, FishType FQCN morph variants, and multi-detail charges without double counting', function () {
    $cat = bk7SeedCatalogs();

    // 1. Mixed production where non-HGT FishType was SOFT-DELETED -> remaining active lines ARE pure-HGT
    //    Also tests multi-detail charge_details (400 + 600 = 1000, plus 999 soft-deleted) AND 2 pure-HGT productions
    //    linked to the SAME charge (must NOT double-count detail_charges).
    $chargePureMulti = Charge::create(['date' => '2026-12-17', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $chargePureMulti->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 400,
    ]);
    DetailCharge::create([
        'charge_id' => $chargePureMulti->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'App\\Models\\FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 600,
    ]);
    $softDeletedDc = DetailCharge::create([
        'charge_id' => $chargePureMulti->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 999,
    ]);
    $softDeletedDc->delete();

    // Production A (soft-deleted non-HGT FishType + active 'FishType' HGT + active Guano Entier)
    $prodSoftMixed = Production::create([
        'date' => '2026-12-17',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $chargePureMulti->id,
    ]);
    DetailProduction::create([
        'production_id' => $prodSoftMixed->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 300,
    ]);
    DetailProduction::create([
        'production_id' => $prodSoftMixed->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 50,
    ]);
    $deletedNonHgtLine = DetailProduction::create([
        'production_id' => $prodSoftMixed->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'App\\Models\\FishType',
        'stockable_id' => $cat['frozenEntierFish']->id,
        'weight' => 200,
    ]);
    $deletedNonHgtLine->delete();

    // Production B (second pure-HGT production linked to the SAME $chargePureMulti, using 'App\Models\FishType' morph)
    $prodFqcnPure = Production::create([
        'date' => '2026-12-17',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $chargePureMulti->id,
    ]);
    DetailProduction::create([
        'production_id' => $prodFqcnPure->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'App\\Models\\FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 350,
    ]);
    DetailProduction::create([
        'production_id' => $prodFqcnPure->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'App\\Models\\GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 50,
    ]);

    // 2. Active mixed production with FQCN non-HGT FishType -> disqualifies entire production AND its linked charge
    $chargeMixedActive = Charge::create(['date' => '2026-12-17', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $chargeMixedActive->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 700,
    ]);
    $prodActiveMixed = Production::create([
        'date' => '2026-12-17',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $chargeMixedActive->id,
    ]);
    DetailProduction::create([
        'production_id' => $prodActiveMixed->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 450,
    ]);
    DetailProduction::create([
        'production_id' => $prodActiveMixed->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 80,
    ]);
    DetailProduction::create([
        'production_id' => $prodActiveMixed->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'App\\Models\\FishType',
        'stockable_id' => $cat['frozenEntierFish']->id,
        'weight' => 150,
    ]);

    // 3. Mixed production where non-HGT FishType has fish_process_type_id = NULL -> ALSO disqualifies batch & linked charge
    $chargeNullProc = Charge::create(['date' => '2026-12-17', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $chargeNullProc->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 500,
    ]);
    $prodNullProc = Production::create([
        'date' => '2026-12-17',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $chargeNullProc->id,
    ]);
    DetailProduction::create([
        'production_id' => $prodNullProc->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 200,
    ]);
    DetailProduction::create([
        'production_id' => $prodNullProc->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishWithoutProcess']->id,
        'weight' => 60,
    ]);

    // 4. Soft-deleted pure-HGT production linked to an active charge -> must NOT satisfy linked_to_pure_hgt_production
    $chargeDeletedProd = Charge::create(['date' => '2026-12-17', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $chargeDeletedProd->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 900,
    ]);
    $deletedPureProd = Production::create([
        'date' => '2026-12-17',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $chargeDeletedProd->id,
    ]);
    DetailProduction::create([
        'production_id' => $deletedPureProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 500,
    ]);
    $deletedPureProd->delete();

    // Assert production_only_hgt_fish = true includes ONLY prodSoftMixed (300 + 50) + prodFqcnPure (350 + 50) = 750
    $onlyHgt = bk7AggregateSingleFilter('production_details', 'production_only_hgt_fish', '=', true);
    expect($onlyHgt['ok'])->toBeTrue()
        ->and($onlyHgt['values']['probe_var'])->toBe(750.0)
        ->and($onlyHgt['details']['probe_var']['row_count'])->toBe(4);

    // Assert production_has_hgt_fish = true includes prodSoftMixed (350) + prodFqcnPure (400) + prodActiveMixed (680) + prodNullProc (260) = 1690
    $hasHgt = bk7AggregateSingleFilter('production_details', 'production_has_hgt_fish', '=', true);
    expect($hasHgt['ok'])->toBeTrue()
        ->and($hasHgt['values']['probe_var'])->toBe(1690.0)
        ->and($hasHgt['details']['probe_var']['row_count'])->toBe(9);

    // Assert linked_to_pure_hgt_production = true includes ONLY $chargePureMulti (400 + 600 = 1000, row_count = 2; zero double-count across 2 productions)
    $linkedPureSum = bk7AggregateSingleFilter('charge_details', 'linked_to_pure_hgt_production', '=', true, 'SUM', 'weight');
    $linkedPureCount = bk7AggregateSingleFilter('charge_details', 'linked_to_pure_hgt_production', '=', true, 'COUNT', 'id');
    expect($linkedPureSum['ok'])->toBeTrue()
        ->and($linkedPureSum['values']['probe_var'])->toBe(1000.0)
        ->and($linkedPureCount['values']['probe_var'])->toBe(2.0);

    // Assert linked_to_hgt_production = true includes $chargePureMulti (1000) + $chargeMixedActive (700) + $chargeNullProc (500) = 2200
    $linkedAnyHgt = bk7AggregateSingleFilter('charge_details', 'linked_to_hgt_production', '=', true, 'SUM', 'weight');
    expect($linkedAnyHgt['ok'])->toBeTrue()
        ->and($linkedAnyHgt['values']['probe_var'])->toBe(2200.0)
        ->and($linkedAnyHgt['details']['probe_var']['row_count'])->toBe(4);

    // Assert v2 engine evaluated via DomainAggregator on Draft v2 definition:
    // Fish HGT on pure-HGT = 300 + 350 = 650; Guano Entier on pure-HGT = 50 + 50 = 100; Fresh linked pure-HGT charge = 400 + 600 = 1000
    // Yield = (650 + 100) / 1000 * 100 = 75.00%
    /** @var BusinessKnowledgeHgtReconciliationService $reconciler */
    $reconciler = app(BusinessKnowledgeHgtReconciliationService::class);
    $report = $reconciler->reconcile('2026-12-01', '2026-12-31');

    expect($report['ok'])->toBeTrue()
        ->and($report['revised_v2']['reconciliation']['matched'])->toBeTrue()
        ->and($report['revised_v2']['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['revised_v2']['engine']['inputs']['hgt_fish_production_weight'])->toBe(650.0)
        ->and($report['revised_v2']['engine']['inputs']['hgt_guano_production_weight'])->toBe(100.0)
        ->and($report['revised_v2']['engine']['inputs']['hgt_charge_weight'])->toBe(1000.0)
        ->and($report['revised_v2']['engine']['value'])->toBe(75.0)
        ->and($report['revised_v2']['fish_only_ratio']['value'])->toBe(65.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 4: Version Non-Mutation, Idempotency & Non-Executability Until Distinct Approval
// ─────────────────────────────────────────────────────────────────────────────

it('keeps Draft v1 unmutated and leaves Draft v2 non-executable until explicitly approved by a distinct approver', function () {
    $cat = bk7SeedCatalogs();

    // Seed pure-HGT data: 700 + 100 / 1000 = 80% under v2
    $charge = Charge::create(['date' => '2026-12-18', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 1000,
    ]);
    $prod = Production::create([
        'date' => '2026-12-18',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $charge->id,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 700,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 100,
    ]);

    $creator = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: true, prefix: 'V2Creator');

    $approver = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: false, prefix: 'V2Approver');

    $operator = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'V2Operator');

    $seeder = new BusinessKnowledgeHgtPilotSeeder();
    $rule = $seeder->seedDraft($creator);
    /** @var AiBusinessRuleVersion $v1Before */
    $v1Before = $rule->versions()->with(['aliases', 'tests'])->firstOrFail();

    $v1Snapshot = [
        'version_number' => $v1Before->version_number,
        'status' => $v1Before->status,
        'name_en' => $v1Before->name_en,
        'name_fr' => $v1Before->name_fr,
        'name_es' => $v1Before->name_es,
        'description_en' => $v1Before->description_en,
        'formula_human_en' => $v1Before->formula_human_en,
        'formula_ast' => $v1Before->formula_ast,
        'variables' => $v1Before->variables,
        'keywords' => $v1Before->keywords,
        'approved_by' => $v1Before->approved_by,
        'approved_at' => $v1Before->approved_at,
        'immutable_hash' => $v1Before->immutable_hash,
        'aliases' => $v1Before->aliases->pluck('alias')->sort()->values()->all(),
        'test_names' => $v1Before->tests->pluck('name')->sort()->values()->all(),
    ];

    // Branch v2 twice to verify idempotency and zero mutation to v1
    $v2 = $seeder->seedRevisedDraftV2($creator);
    $v2Second = $seeder->seedRevisedDraftV2($creator);

    expect($v2Second->id)->toBe($v2->id)
        ->and(AiBusinessRuleVersion::where('rule_id', $rule->id)->count())->toBe(2)
        ->and($v2->version_number)->toBe(2)
        ->and($v2->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v2->supersedes_version_id)->toBe($v1Before->id)
        ->and($v2->approved_by)->toBeNull()
        ->and($v2->approved_at)->toBeNull()
        ->and($v2->immutable_hash)->toBeNull()
        ->and($rule->fresh()->active_version_id)->toBeNull();

    // Assert Draft v1 is 100% unmodified
    $v1After = AiBusinessRuleVersion::with(['aliases', 'tests'])->findOrFail($v1Before->id);
    expect([
        'version_number' => $v1After->version_number,
        'status' => $v1After->status,
        'name_en' => $v1After->name_en,
        'name_fr' => $v1After->name_fr,
        'name_es' => $v1After->name_es,
        'description_en' => $v1After->description_en,
        'formula_human_en' => $v1After->formula_human_en,
        'formula_ast' => $v1After->formula_ast,
        'variables' => $v1After->variables,
        'keywords' => $v1After->keywords,
        'approved_by' => $v1After->approved_by,
        'approved_at' => $v1After->approved_at,
        'immutable_hash' => $v1After->immutable_hash,
        'aliases' => $v1After->aliases->pluck('alias')->sort()->values()->all(),
        'test_names' => $v1After->tests->pluck('name')->sort()->values()->all(),
    ])->toBe($v1Snapshot);

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);

    // Rejected while Draft (both implicit version and explicit requestedVersionNumber = 2)
    $calcDraftDefault = $calc->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);
    $calcDraftV2 = $calc->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ], requestedVersionNumber: 2);

    expect($calcDraftDefault['ok'])->toBeFalse()
        ->and($calcDraftV2['ok'])->toBeFalse()
        ->and($calcDraftV2['status'])->toBe('validation_error');

    // Submit v2 -> still rejected while Pending -> creator self-approval blocked
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $v2Pending = $ruleService->submitForApproval($creator, $v2);
    expect($v2Pending->status)->toBe(AiBusinessRuleVersion::STATUS_PENDING);

    $calcPendingV2 = $calc->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ], requestedVersionNumber: 2);
    expect($calcPendingV2['ok'])->toBeFalse()
        ->and($calcPendingV2['status'])->toBe('validation_error');

    expect(fn () => $ruleService->approveVersion($creator, $v2Pending, 'Self-approval attempt on v2'))
        ->toThrow(ValidationException::class);
    expect($v2Pending->fresh()->status)->toBe(AiBusinessRuleVersion::STATUS_PENDING);

    // Distinct approver activates v2 -> now executable and computes 80.0%
    $v2Active = $ruleService->approveVersion($approver, $v2Pending, 'Approved v2 operational definition', '2026-01-01');
    expect($v2Active->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($v2Active->immutable_hash)->not->toBeEmpty()
        ->and($rule->fresh()->active_version_id)->toBe($v2Active->id);

    $calcActiveV2 = $calc->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);
    expect($calcActiveV2['ok'])->toBeTrue()
        ->and($calcActiveV2['version_number'])->toBe(2)
        ->and($calcActiveV2['value'])->toBe(80.0)
        ->and($calcActiveV2['immutable_hash'])->toBe($v2Active->immutable_hash);
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 5: Read-Only Reconciliation Invariant (0 Writes & 0 Mutating Queries)
// ─────────────────────────────────────────────────────────────────────────────

it('executes BusinessKnowledgeHgtReconciliationService::reconcile() and ai:reconcile-hgt with zero DB writes and zero mutating SQL statements', function () {
    $cat = bk7SeedCatalogs();

    // Seed mixed + pure-HGT + Guano-only data and Draft v1 + Draft v2 rule records
    $charge = Charge::create(['date' => '2026-12-20', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 1000,
    ]);
    $prod = Production::create([
        'date' => '2026-12-20',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $charge->id,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 650,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 100,
    ]);

    $creator = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
    ], prefix: 'ROCreator');
    (new BusinessKnowledgeHgtPilotSeeder())->seedRevisedDraftV2($creator);

    $snapshotCounts = static fn (): array => [
        'productions' => DB::table('productions')->count(),
        'detail_productions' => DB::table('detail_productions')->count(),
        'charges' => DB::table('charges')->count(),
        'detail_charges' => DB::table('detail_charges')->count(),
        'ai_business_rules' => DB::table('ai_business_rules')->count(),
        'ai_business_rule_versions' => DB::table('ai_business_rule_versions')->count(),
        'ai_business_rule_aliases' => DB::table('ai_business_rule_aliases')->count(),
        'ai_business_rule_tests' => DB::table('ai_business_rule_tests')->count(),
        'ai_business_rule_approvals' => DB::table('ai_business_rule_approvals')->count(),
        'ai_business_knowledge_usage_logs' => DB::table('ai_business_knowledge_usage_logs')->count(),
    ];

    $beforeCounts = $snapshotCounts();

    $mutatingSql = [];
    $totalQueries = 0;
    DB::listen(static function ($query) use (&$mutatingSql, &$totalQueries): void {
        $totalQueries++;
        $sqlTrimmed = ltrim($query->sql);
        if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE|TRUNCATE)\b/i', $sqlTrimmed)) {
            $mutatingSql[] = $query->sql;
        }
    });

    /** @var BusinessKnowledgeHgtReconciliationService $reconciler */
    $reconciler = app(BusinessKnowledgeHgtReconciliationService::class);
    $report = $reconciler->reconcile('2026-12-01', '2026-12-31');

    $cliExit = Artisan::call('ai:reconcile-hgt', [
        '--from' => '2026-12-01',
        '--to' => '2026-12-31',
        '--json' => true,
    ]);
    $cliJson = json_decode(Artisan::output(), true);

    expect($report['ok'])->toBeTrue()
        ->and($report['read_only'])->toBeTrue()
        ->and($report['revised_v2']['reconciliation']['matched'])->toBeTrue()
        ->and($report['revised_v2']['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['revised_v2']['engine']['value'])->toBe(75.0)
        ->and($cliExit)->toBe(0)
        ->and($cliJson['ok'])->toBeTrue()
        ->and($cliJson['read_only'])->toBeTrue()
        ->and($totalQueries)->toBeGreaterThan(0)
        ->and($mutatingSql)->toBe([])
        ->and($snapshotCounts())->toBe($beforeCounts);
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 6: HTTP API Round-Trip (Draft v2 Branch, Fixture Runner, Preview & Zero-Bypass RBAC)
// ─────────────────────────────────────────────────────────────────────────────

it('completes HTTP API round-trip for Draft v2 branching, fixture runner, preview-period, and enforces zero-bypass Super Admin RBAC denial', function () {
    $cat = bk7SeedCatalogs();

    // Pure-HGT batch: 1000 kg fresh Entier charge -> 600 kg HGT fish + 100 kg Guano Entier => 70.0%
    $pureCharge = Charge::create(['date' => '2026-12-22', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $pureCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 1000,
    ]);
    $pureProd = Production::create([
        'date' => '2026-12-22',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $pureCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $pureProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $pureProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 100,
    ]);

    // Mixed batch: 500 kg fresh charge -> 200 kg HGT + 150 kg Entier + 50 kg Guano Entier => excluded by v2
    $mixedCharge = Charge::create(['date' => '2026-12-22', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 500,
    ]);
    $mixedProd = Production::create([
        'date' => '2026-12-22',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $mixedCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 200,
    ]);
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenEntierFish']->id,
        'weight' => 150,
    ]);
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 50,
    ]);

    // Seed Draft v1
    $editor = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'production.view',
        'charges.view',
    ], prefix: 'HttpV2Editor');

    $rule = (new BusinessKnowledgeHgtPilotSeeder())->seedDraft($editor);
    $v1 = $rule->versions()->where('version_number', 1)->firstOrFail();

    // 1. Branch Draft v2 via HTTP POST /api/ai/business-knowledge/rules/{rule}/versions
    $v2Payload = BusinessKnowledgeHgtPilotSeeder::revisedDefinitionV2();
    $v2Payload['base_version_id'] = $v1->id;

    $branchResp = $this->actingAs($editor, 'sanctum')
        ->postJson("/api/ai/business-knowledge/rules/{$rule->id}/versions", $v2Payload);

    $branchResp->assertStatus(201)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('version.version_number', 2)
        ->assertJsonPath('version.status', AiBusinessRuleVersion::STATUS_DRAFT);

    $v2Id = (int) $branchResp->json('version.id');

    // 2. Run isolated fixtures via HTTP POST /api/ai/business-knowledge/versions/{version}/run-tests
    $testResp = $this->actingAs($editor, 'sanctum')
        ->postJson("/api/ai/business-knowledge/versions/{$v2Id}/run-tests", [
            'run_fixtures' => true,
        ]);

    $testResp->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('summary.total', 5)
        ->assertJsonPath('summary.passed', 5)
        ->assertJsonPath('summary.all_passed', true);

    // 3. Run live period preview via HTTP POST /api/ai/business-knowledge/versions/{version}/preview-period
    $previewResp = $this->actingAs($editor, 'sanctum')
        ->postJson("/api/ai/business-knowledge/versions/{$v2Id}/preview-period", [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]);

    $previewResp->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('value', 70)
        ->assertJsonPath('inputs.hgt_fish_production_weight', 600)
        ->assertJsonPath('inputs.hgt_guano_production_weight', 100)
        ->assertJsonPath('inputs.hgt_charge_weight', 1000);

    // 4. Zero Super Admin bypass on HTTP preview-period:
    // 4a. Super Admin with production.view + charges.view but WITHOUT ai.business_knowledge.test -> 403
    $saNoTest = bk7MakeUser(['production.view', 'charges.view'], isSuperAdmin: true, prefix: 'HttpSANoTest');
    $this->actingAs($saNoTest, 'sanctum')
        ->postJson("/api/ai/business-knowledge/versions/{$v2Id}/preview-period", [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ])
        ->assertStatus(403)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('code', 'permission_denied');

    // 4b. Super Admin with ai.business_knowledge.test + production.view but WITHOUT charges.view -> 403, no leaked numbers
    $saNoCharges = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'production.view',
    ], isSuperAdmin: true, prefix: 'HttpSANoCharges');
    $noChargesResp = $this->actingAs($saNoCharges, 'sanctum')
        ->postJson("/api/ai/business-knowledge/versions/{$v2Id}/preview-period", [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]);
    $noChargesResp->assertStatus(403)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('code', 'source_permission_denied')
        ->assertJsonMissingPath('inputs')
        ->assertJsonMissingPath('value');

    // 4c. Super Admin with ai.business_knowledge.test + charges.view but WITHOUT production.view -> 403, no leaked numbers
    $saNoProd = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'charges.view',
    ], isSuperAdmin: true, prefix: 'HttpSANoProd');
    $noProdResp = $this->actingAs($saNoProd, 'sanctum')
        ->postJson("/api/ai/business-knowledge/versions/{$v2Id}/preview-period", [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]);
    $noProdResp->assertStatus(403)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('code', 'source_permission_denied')
        ->assertJsonMissingPath('inputs')
        ->assertJsonMissingPath('value');
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 7: RuleAstValidator vs Runtime DomainAggregator Boolean & Date Contracts
// ─────────────────────────────────────────────────────────────────────────────

it('rejects invalid boolean filter operators/values at save time in RuleAstValidator, accepts valid boolean forms, and rejects malformed runtime dates', function () {
    /** @var RuleAstValidator $astValidator */
    $astValidator = app(RuleAstValidator::class);
    /** @var BusinessKnowledgeDomainAggregator $aggregator */
    $aggregator = app(BusinessKnowledgeDomainAggregator::class);

    $booleanTargets = [
        ['source' => 'production_details', 'field' => 'production_has_hgt_fish'],
        ['source' => 'production_details', 'field' => 'production_only_hgt_fish'],
        ['source' => 'charge_details', 'field' => 'linked_to_hgt_production'],
        ['source' => 'charge_details', 'field' => 'linked_to_pure_hgt_production'],
    ];

    $edgeFilters = [
        ['op' => 'in', 'value' => [true]],
        ['op' => 'eq_ci', 'value' => 'true'],
        ['op' => 'contains_ci', 'value' => 'tr'],
        ['op' => '=', 'value' => 'yes'],
    ];

    $validBooleanForms = [
        ['op' => '=', 'value' => true],
        ['op' => '=', 'value' => false],
        ['op' => '=', 'value' => '1'],
        ['op' => '!=', 'value' => '0'],
    ];

    foreach ($booleanTargets as $target) {
        foreach ($edgeFilters as $edgeFilter) {
            $filterDef = array_merge(['field' => $target['field']], $edgeFilter);
            $payload = [
                'formula_ast' => ['type' => 'variable', 'name' => 'probe_var'],
                'variables' => [[
                    'name' => 'probe_var',
                    'source_key' => $target['source'],
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [$filterDef],
                ]],
                'unit' => 'kg',
            ];

            // Save-time validation must now reject invalid operators/values on boolean fields
            $astResult = $astValidator->validate($payload);
            expect($astResult['valid'])->toBeFalse("Expected RuleAstValidator rejection for {$target['field']} {$edgeFilter['op']}");

            // Runtime aggregator also rejects independently as defense-in-depth
            $version = new AiBusinessRuleVersion([
                'variables' => $payload['variables'],
                'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
            ]);
            $aggResult = $aggregator->aggregateVersionVariables($version, [
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]);
            expect($aggResult['ok'])->toBeFalse()
                ->and($aggResult['status'])->toBe('validation_error')
                ->and($aggResult['values'])->toBe([]);
        }

        foreach ($validBooleanForms as $validForm) {
            $astOk = $astValidator->validate([
                'formula_ast' => ['type' => 'variable', 'name' => 'probe_var'],
                'variables' => [[
                    'name' => 'probe_var',
                    'source_key' => $target['source'],
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [array_merge(['field' => $target['field']], $validForm)],
                ]],
                'unit' => 'kg',
            ]);
            expect($astOk['valid'])->toBeTrue();
        }
    }

    // Malformed runtime date_from / date_to cleanly returns validation_error without SQL errors
    $dateVersion = new AiBusinessRuleVersion([
        'variables' => [[
            'name' => 'probe_var',
            'source_key' => 'production_details',
            'aggregate' => 'SUM',
            'field' => 'weight',
            'filters' => [
                ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
            ],
        ]],
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ]);

    foreach ([
        ['date_from' => '2026-13-45', 'date_to' => '2026-12-31'],
        ['date_from' => '2026-12-01', 'date_to' => '2026-13-45'],
        ['date_from' => 'not-a-date', 'date_to' => '2026-12-31'],
    ] as $badDates) {
        $badDateAgg = $aggregator->aggregateVersionVariables($dateVersion, $badDates);
        expect($badDateAgg['ok'])->toBeFalse()
            ->and($badDateAgg['status'])->toBe('validation_error')
            ->and($badDateAgg['values'])->toBe([]);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 8: Double-Count Guard Interaction with Stage 7 Filters
// ─────────────────────────────────────────────────────────────────────────────

it('evaluates double-count guard across Stage 7 boolean filters and FishType vs GuanoType partitions', function () {
    /** @var BusinessKnowledgeDomainAggregator $aggregator */
    $aggregator = app(BusinessKnowledgeDomainAggregator::class);

    // 1. production_only_hgt_fish = true vs production_only_hgt_fish = false => disjoint partition (allowed)
    $trueVsFalse = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'pure_hgt_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
            [
                'name' => 'non_pure_hgt_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => false],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($trueVsFalse)['valid'])->toBeTrue();

    // 2. FishType vs GuanoType on the SAME pure-HGT batch (production_only_hgt_fish = true) => disjoint on stockable_type (allowed)
    $fishVsGuanoSamePureBatch = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'pure_hgt_fish_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
            [
                'name' => 'pure_hgt_guano_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($fishVsGuanoSamePureBatch)['valid'])->toBeTrue();

    // 3. Overlapping subset: production_only_hgt_fish = true vs production_has_hgt_fish = true => MUST reject
    $pureVsHasOverlap = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'pure_hgt_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
            [
                'name' => 'any_hgt_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_has_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
        ],
    ]);
    $overlapRes = $aggregator->validateNoDoubleCounting($pureVsHasOverlap);
    expect($overlapRes['valid'])->toBeFalse()
        ->and($overlapRes['errors'])->not->toBeEmpty();

    // 4. Same boolean value (true vs true) on production_only_hgt_fish without stockable_type split => MUST reject
    $sameBoolOverlap = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'pure_a',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
            [
                'name' => 'pure_b',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($sameBoolOverlap)['valid'])->toBeFalse();

    // 5. Boolean normalization bypass guard: true vs 'true' and false vs 'false' MUST reject
    $boolVsStringTrue = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'pure_bool',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                ],
            ],
            [
                'name' => 'pure_str',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => 'true'],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($boolVsStringTrue)['valid'])->toBeFalse();

    $boolVsStringFalse = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'non_pure_bool',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => false],
                ],
            ],
            [
                'name' => 'non_pure_str',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => 'false'],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($boolVsStringFalse)['valid'])->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 9: Draft v1 & v2 Immutability + Draft v3 Idempotent Branching & Non-Executability
// ─────────────────────────────────────────────────────────────────────────────

it('preserves Draft v1 and Draft v2 unmutated while branching Draft v3 idempotently and keeping it non-executable until distinct approval', function () {
    $cat = bk7SeedCatalogs();

    // Pure-HGT batch linked to eligible fresh is_production=1 charge (600 + 100 / 1000 = 70%)
    $charge = Charge::create(['date' => '2026-12-23', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 1000,
    ]);
    $prod = Production::create([
        'date' => '2026-12-23',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $charge->id,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 100,
    ]);

    $creator = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: true, prefix: 'V3Creator');

    $approver = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: false, prefix: 'V3Approver');

    $operator = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'V3Operator');

    $seeder = new BusinessKnowledgeHgtPilotSeeder();
    $v2Before = $seeder->seedRevisedDraftV2($creator);
    $rule = $v2Before->rule()->firstOrFail();
    $v1Before = $rule->versions()->with(['aliases', 'tests'])->where('version_number', 1)->firstOrFail();
    $v2Before->load(['aliases', 'tests']);

    $snapshotVersion = static fn (AiBusinessRuleVersion $v): array => [
        'version_number' => $v->version_number,
        'status' => $v->status,
        'name_en' => $v->name_en,
        'name_fr' => $v->name_fr,
        'name_es' => $v->name_es,
        'description_en' => $v->description_en,
        'formula_human_en' => $v->formula_human_en,
        'formula_ast' => $v->formula_ast,
        'variables' => $v->variables,
        'keywords' => $v->keywords,
        'approved_by' => $v->approved_by,
        'approved_at' => $v->approved_at,
        'immutable_hash' => $v->immutable_hash,
        'aliases' => $v->aliases->pluck('alias')->sort()->values()->all(),
        'test_names' => $v->tests->pluck('name')->sort()->values()->all(),
    ];

    $v1Snapshot = $snapshotVersion($v1Before);
    $v2Snapshot = $snapshotVersion($v2Before);

    // Branch Draft v3 twice -> strictly idempotent
    $v3 = $seeder->seedRevisedDraftV3($creator);
    $v3Second = $seeder->seedRevisedDraftV3($creator);

    expect($v3Second->id)->toBe($v3->id)
        ->and(AiBusinessRuleVersion::where('rule_id', $rule->id)->count())->toBe(3)
        ->and($v3->version_number)->toBe(3)
        ->and($v3->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v3->supersedes_version_id)->toBe($v2Before->id)
        ->and($v3->approved_by)->toBeNull()
        ->and($v3->approved_at)->toBeNull()
        ->and($v3->immutable_hash)->toBeNull()
        ->and($rule->fresh()->active_version_id)->toBeNull();

    // Assert BOTH Draft v1 and Draft v2 are 100% unmodified
    $v1After = AiBusinessRuleVersion::with(['aliases', 'tests'])->findOrFail($v1Before->id);
    $v2After = AiBusinessRuleVersion::with(['aliases', 'tests'])->findOrFail($v2Before->id);
    expect($snapshotVersion($v1After))->toBe($v1Snapshot)
        ->and($snapshotVersion($v2After))->toBe($v2Snapshot);

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);

    // Non-executable while Draft
    expect($calc->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ], requestedVersionNumber: 3)['ok'])->toBeFalse();

    // Submit v3 -> still non-executable while Pending -> creator self-approval blocked
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $v3Pending = $ruleService->submitForApproval($creator, $v3);
    expect($v3Pending->status)->toBe(AiBusinessRuleVersion::STATUS_PENDING)
        ->and($calc->calculateRule($operator, $rule->id, null, [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ], requestedVersionNumber: 3)['ok'])->toBeFalse();

    expect(fn () => $ruleService->approveVersion($creator, $v3Pending, 'Self-approval attempt on v3'))
        ->toThrow(ValidationException::class);
    expect($v3Pending->fresh()->status)->toBe(AiBusinessRuleVersion::STATUS_PENDING);

    // Distinct approver activates v3 -> now executable and computes 70.0%
    $v3Active = $ruleService->approveVersion($approver, $v3Pending, 'Approved v3 matched scope', '2026-01-01');
    expect($v3Active->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($v3Active->immutable_hash)->not->toBeEmpty()
        ->and($rule->fresh()->active_version_id)->toBe($v3Active->id);

    $calcActiveV3 = $calc->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);
    expect($calcActiveV3['ok'])->toBeTrue()
        ->and($calcActiveV3['version_number'])->toBe(3)
        ->and($calcActiveV3['value'])->toBe(70.0)
        ->and($calcActiveV3['immutable_hash'])->toBe($v3Active->immutable_hash);
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 10: Draft v3 Numerator Charge Eligibility Edge Cases
// ─────────────────────────────────────────────────────────────────────────────

it('excludes ineligible charge links from Draft v3 numerator while matching eligible active fresh production charges with zero reconciliation delta', function () {
    $cat = bk7SeedCatalogs();

    // 1. ELIGIBLE pure-HGT production: linked to active is_production=1 charge with fresh FishType detail (1000 kg -> 600 fish + 100 guano = 70%)
    $eligibleCharge = Charge::create(['date' => '2026-12-24', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $eligibleCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 1000,
    ]);
    $eligibleProd = Production::create([
        'date' => '2026-12-24',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $eligibleCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $eligibleProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $eligibleProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 100,
    ]);

    // 2. INELIGIBLE Case A: Pure-HGT production with charge_id = NULL (250 fish + 40 guano) -> included in v2, EXCLUDED in v3
    $nullChargeProd = Production::create([
        'date' => '2026-12-24',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => null,
    ]);
    DetailProduction::create([
        'production_id' => $nullChargeProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 250,
    ]);
    DetailProduction::create([
        'production_id' => $nullChargeProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 40,
    ]);

    // 3. INELIGIBLE Case B: Pure-HGT production linked to is_production = 0 fresh charge (300 fish + 50 guano) -> EXCLUDED in v3
    $nonProdCharge = Charge::create(['date' => '2026-12-24', 'charge_category_id' => $cat['chargeCatNonProd']->id]);
    DetailCharge::create([
        'charge_id' => $nonProdCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatNonProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 500,
    ]);
    $nonProdLinked = Production::create([
        'date' => '2026-12-24',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $nonProdCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $nonProdLinked->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 300,
    ]);
    DetailProduction::create([
        'production_id' => $nonProdLinked->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 50,
    ]);

    // 4. INELIGIBLE Case C: Pure-HGT production linked to is_production = 1 charge with ONLY frozen detail_charges (zero fresh lines) -> EXCLUDED in v3
    $frozenOnlyCharge = Charge::create(['date' => '2026-12-24', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $frozenOnlyCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 450,
    ]);
    $frozenChargeProd = Production::create([
        'date' => '2026-12-24',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $frozenOnlyCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $frozenChargeProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 200,
    ]);
    DetailProduction::create([
        'production_id' => $frozenChargeProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 30,
    ]);

    // 5. INELIGIBLE Case D: Pure-HGT production linked to soft-deleted charge -> EXCLUDED in v3
    $softDeletedCharge = Charge::create(['date' => '2026-12-24', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $softDeletedCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 600,
    ]);
    $deletedChargeProd = Production::create([
        'date' => '2026-12-24',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $softDeletedCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $deletedChargeProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 150,
    ]);
    $softDeletedCharge->delete();

    // 6. INELIGIBLE Case E: Pure-HGT production linked to active charge whose fresh detail_charges line is soft-deleted -> EXCLUDED in v3
    $deletedDetailsCharge = Charge::create(['date' => '2026-12-24', 'charge_category_id' => $cat['chargeCatProd']->id]);
    $dcToDelete = DetailCharge::create([
        'charge_id' => $deletedDetailsCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 700,
    ]);
    $dcToDelete->delete();
    $deletedDcProd = Production::create([
        'date' => '2026-12-24',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $deletedDetailsCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $deletedDcProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 180,
    ]);

    // Direct filter check: production_linked_to_eligible_hgt_charge = true selects ONLY $eligibleProd (600 + 100 = 700)
    $eligAgg = bk7AggregateSingleFilter('production_details', 'production_linked_to_eligible_hgt_charge', '=', true);
    expect($eligAgg['ok'])->toBeTrue()
        ->and($eligAgg['values']['probe_var'])->toBe(700.0)
        ->and($eligAgg['details']['probe_var']['row_count'])->toBe(2);

    // Complement check: production_linked_to_eligible_hgt_charge = false selects all 5 ineligible productions:
    // (250+40) + (300+50) + (200+30) + 150 + 180 = 1200
    $ineligAgg = bk7AggregateSingleFilter('production_details', 'production_linked_to_eligible_hgt_charge', '=', false);
    expect($ineligAgg['ok'])->toBeTrue()
        ->and($ineligAgg['values']['probe_var'])->toBe(1200.0)
        ->and($ineligAgg['details']['probe_var']['row_count'])->toBe(8);

    // Reconcile across v1 / v2 / v3
    /** @var BusinessKnowledgeHgtReconciliationService $reconciler */
    $reconciler = app(BusinessKnowledgeHgtReconciliationService::class);
    $report = $reconciler->reconcile('2026-12-01', '2026-12-31');

    // v2 numerator includes all 6 pure-HGT productions: fish = 600+250+300+200+150+180 = 1680, guano = 100+40+50+30 = 220, charge = 1000 => 190.0%
    // v3 numerator restricts to $eligibleProd ONLY: fish = 600, guano = 100, charge = 1000 => 70.0%
    expect($report['ok'])->toBeTrue()
        ->and($report['comparison']['all_reconciled'])->toBeTrue()
        ->and($report['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['revised_v2']['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['revised_v2']['engine']['inputs'])->toBe([
            'hgt_fish_production_weight' => 1680.0,
            'hgt_guano_production_weight' => 220.0,
            'hgt_charge_weight' => 1000.0,
        ])
        ->and($report['revised_v2']['engine']['value'])->toBe(190.0)
        ->and($report['revised_v3']['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['revised_v3']['engine']['inputs'])->toBe([
            'hgt_fish_production_weight' => 600.0,
            'hgt_guano_production_weight' => 100.0,
            'hgt_charge_weight' => 1000.0,
        ])
        ->and($report['revised_v3']['engine']['value'])->toBe(70.0)
        ->and($report['revised_v3']['fish_only_ratio']['value'])->toBe(60.0)
        ->and($report['comparison']['deltas_v3_vs_v2'])->toBe([
            'hgt_fish_production_weight' => -1080.0,
            'hgt_guano_production_weight' => -120.0,
            'hgt_charge_weight' => 0.0,
            'yield_percent' => -120.0,
            'fish_only_ratio_percent' => -108.0,
        ]);
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 11: Strict Boolean & Double-Count Guard on production_linked_to_eligible_hgt_charge
// ─────────────────────────────────────────────────────────────────────────────

it('enforces strict boolean validation and double-count guard on production_linked_to_eligible_hgt_charge', function () {
    /** @var RuleAstValidator $astValidator */
    $astValidator = app(RuleAstValidator::class);
    /** @var BusinessKnowledgeDomainAggregator $aggregator */
    $aggregator = app(BusinessKnowledgeDomainAggregator::class);

    // 1. Invalid operators & non-boolean strings rejected by RuleAstValidator AND DomainAggregator
    foreach ([
        ['op' => 'in', 'value' => [true]],
        ['op' => 'eq_ci', 'value' => 'true'],
        ['op' => 'contains_ci', 'value' => 'tr'],
        ['op' => '=', 'value' => 'yes'],
    ] as $badFilter) {
        $payload = [
            'formula_ast' => ['type' => 'variable', 'name' => 'probe_var'],
            'variables' => [[
                'name' => 'probe_var',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [array_merge(['field' => 'production_linked_to_eligible_hgt_charge'], $badFilter)],
            ]],
            'unit' => 'kg',
        ];

        expect($astValidator->validate($payload)['valid'])->toBeFalse();

        $version = new AiBusinessRuleVersion([
            'variables' => $payload['variables'],
            'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
        ]);
        $aggRes = $aggregator->aggregateVersionVariables($version, [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]);
        expect($aggRes['ok'])->toBeFalse()
            ->and($aggRes['status'])->toBe('validation_error');
    }

    // 2. Valid boolean forms accepted by RuleAstValidator
    foreach ([
        ['op' => '=', 'value' => true],
        ['op' => '!=', 'value' => false],
    ] as $goodFilter) {
        $okPayload = [
            'formula_ast' => ['type' => 'variable', 'name' => 'probe_var'],
            'variables' => [[
                'name' => 'probe_var',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [array_merge(['field' => 'production_linked_to_eligible_hgt_charge'], $goodFilter)],
            ]],
            'unit' => 'kg',
        ];
        expect($astValidator->validate($okPayload)['valid'])->toBeTrue();
    }

    // 3. Double-count guard rejects true vs 'true' on production_linked_to_eligible_hgt_charge
    $boolVsStrTrue = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'elig_bool',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_linked_to_eligible_hgt_charge', 'op' => '=', 'value' => true],
                ],
            ],
            [
                'name' => 'elig_str',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_linked_to_eligible_hgt_charge', 'op' => '=', 'value' => 'true'],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($boolVsStrTrue)['valid'])->toBeFalse();

    // 4. Disjoint true vs false allowed by double-count guard
    $trueVsFalse = new AiBusinessRuleVersion([
        'variables' => [
            [
                'name' => 'elig_true',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_linked_to_eligible_hgt_charge', 'op' => '=', 'value' => true],
                ],
            ],
            [
                'name' => 'elig_false',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'production_linked_to_eligible_hgt_charge', 'op' => '=', 'value' => false],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($trueVsFalse)['valid'])->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// Vector 12: Read-Only 3-Way Reconciliation (v1 vs v2 vs v3) with Zero Mutating SQL
// ─────────────────────────────────────────────────────────────────────────────

it('executes read-only 3-way reconciliation via ai:reconcile-hgt across v1, v2, and v3 with zero mutating SQL queries', function () {
    $cat = bk7SeedCatalogs();

    // Eligible pure-HGT batch (1000 fresh -> 650 HGT fish + 100 Guano Entier = 75%)
    $eligCharge = Charge::create(['date' => '2026-12-25', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $eligCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['freshEntierFish']->id,
        'weight' => 1000,
    ]);
    $eligProd = Production::create([
        'date' => '2026-12-25',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => $eligCharge->id,
    ]);
    DetailProduction::create([
        'production_id' => $eligProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 650,
    ]);
    DetailProduction::create([
        'production_id' => $eligProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoEntier']->id,
        'weight' => 100,
    ]);

    // Unlinked pure-HGT batch (300 HGT fish) -> included in v2 (105%), excluded in v3 (75%)
    $unlinkedProd = Production::create([
        'date' => '2026-12-25',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'charge_id' => null,
    ]);
    DetailProduction::create([
        'production_id' => $unlinkedProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['frozenHgtFish']->id,
        'weight' => 300,
    ]);

    $creator = bk7MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
    ], prefix: 'RO3WayCreator');
    (new BusinessKnowledgeHgtPilotSeeder())->seedRevisedDraftV3($creator);

    $snapshotCounts = static fn (): array => [
        'productions' => DB::table('productions')->count(),
        'detail_productions' => DB::table('detail_productions')->count(),
        'charges' => DB::table('charges')->count(),
        'detail_charges' => DB::table('detail_charges')->count(),
        'ai_business_rules' => DB::table('ai_business_rules')->count(),
        'ai_business_rule_versions' => DB::table('ai_business_rule_versions')->count(),
        'ai_business_rule_aliases' => DB::table('ai_business_rule_aliases')->count(),
        'ai_business_rule_tests' => DB::table('ai_business_rule_tests')->count(),
        'ai_business_rule_approvals' => DB::table('ai_business_rule_approvals')->count(),
        'ai_business_knowledge_usage_logs' => DB::table('ai_business_knowledge_usage_logs')->count(),
    ];
    $beforeCounts = $snapshotCounts();

    $mutatingSql = [];
    $totalQueries = 0;
    DB::listen(static function ($query) use (&$mutatingSql, &$totalQueries): void {
        $totalQueries++;
        $sqlTrimmed = ltrim($query->sql);
        if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE|TRUNCATE)\b/i', $sqlTrimmed)) {
            $mutatingSql[] = $query->sql;
        }
    });

    $cliExit = Artisan::call('ai:reconcile-hgt', [
        '--from' => '2026-12-01',
        '--to' => '2026-12-31',
        '--json' => true,
    ]);
    $cliJson = json_decode(Artisan::output(), true);

    expect($cliExit)->toBe(0)
        ->and($cliJson['ok'])->toBeTrue()
        ->and($cliJson['read_only'])->toBeTrue()
        ->and($cliJson['comparison']['all_reconciled'])->toBeTrue()
        ->and($cliJson['comparison']['v1']['matched'])->toBeTrue()
        ->and($cliJson['comparison']['v2']['matched'])->toBeTrue()
        ->and($cliJson['comparison']['v3']['matched'])->toBeTrue()
        ->and($cliJson['revised_v3']['ok'])->toBeTrue()
        ->and($cliJson['revised_v3']['engine']['value'])->toBe(75)
        ->and($cliJson['revised_v3']['reconciliation']['reconciliation_delta'])->toBe(0)
        ->and($cliJson['comparison']['v2']['engine_value'])->toBe(105)
        ->and($cliJson['comparison']['v3']['engine_value'])->toBe(75)
        ->and($cliJson['comparison']['deltas_v3_vs_v2']['hgt_fish_production_weight'])->toBe(-300)
        ->and($cliJson['comparison']['deltas_v3_vs_v2']['yield_percent'])->toBe(-30)
        ->and($totalQueries)->toBeGreaterThan(0)
        ->and($mutatingSql)->toBe([])
        ->and($snapshotCounts())->toBe($beforeCounts);
});
