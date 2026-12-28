<?php

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleVersion;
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
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeDomainAggregator;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use App\Services\Ai\BusinessKnowledge\RuleAstValidator;
use App\Services\Ai\BusinessKnowledge\SafeFormulaEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

/**
 * Create a user backed by a DB role with exact permissions and flags.
 *
 * @param array<int, string> $permissions
 */
function bkeMakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true): User
{
    $role = Role::create([
        'name' => 'BKE Role ' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Create, submit, and approve a Business Knowledge rule version.
 *
 * @param array<string, mixed> $overrides
 * @return array{rule: AiBusinessRule, version: AiBusinessRuleVersion}
 */
function bkeCreateAndApproveRule(
    User $author,
    User $approver,
    array $overrides = [],
    ?string $effectiveFrom = '2026-01-01'
): array {
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);

    $payload = array_merge([
        'code' => 'BKE_RULE_' . strtoupper(uniqid()),
        'category' => AiBusinessRule::CATEGORY_PRODUCTION_YIELD,
        'scope' => AiBusinessRule::SCOPE_COMPANY,
        'rule_type' => AiBusinessRule::TYPE_FORMULA,
        'name_fr' => 'Règle Test BKE',
        'name_en' => 'BKE Test Rule',
        'name_es' => 'Regla Prueba BKE',
        'formula_human_fr' => 'Formule BKE',
        'formula_human_en' => 'BKE Formula',
        'formula_human_es' => 'Fórmula BKE',
        'formula_ast' => [
            'type' => 'variable',
            'name' => 'metric_val',
        ],
        'variables' => [
            [
                'name' => 'metric_val',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [],
            ],
        ],
        'allowed_filters' => ['date_from', 'date_to'],
        'unit' => 'kg',
        'precision' => 2,
        'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
        'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ], $overrides);

    $rule = $ruleService->createDraft($author, $payload);
    $draft = $rule->versions->firstOrFail();
    $ruleService->submitForApproval($author, $draft);
    $active = $ruleService->approveVersion($approver, $draft, 'Approved in edge case test', $effectiveFrom);

    return [
        'rule' => $rule->fresh(['activeVersion', 'versions']),
        'version' => $active,
    ];
}

/**
 * Seed minimal ERP domain catalogs for productions, charges, shippings, and warehouse balances.
 *
 * @return array<string, mixed>
 */
function bkeSeedDomainCatalogs(): array
{
    $family = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
    ]);

    $hgtProcess = FishProcessType::create([
        'name' => 'HGT',
        'description' => 'Headed Gutted Tailed',
    ]);

    $entierProcess = FishProcessType::create([
        'name' => 'ENTIER',
        'description' => 'Whole Fish',
    ]);

    $hgtFish = FishType::create([
        'name_fr' => 'Sardine HGT',
        'name_en' => 'HGT Sardine',
        'name_es' => 'Sardina HGT',
        'name_in_invoice' => 'SARDINE HGT',
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $hgtProcess->id,
    ]);

    $entierFish = FishType::create([
        'name_fr' => 'Sardine Entière',
        'name_en' => 'Whole Sardine',
        'name_es' => 'Sardina Entera',
        'name_in_invoice' => 'SARDINE ENTIERE',
        'type' => 'fresh',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $entierProcess->id,
    ]);

    $hgtGuano = GuanoType::create([
        'name_fr' => 'HGT',
        'name_en' => 'HGT',
        'name_es' => 'HGT',
        'name_in_invoice' => 'GUANO HGT',
        'process' => 'HGT',
    ]);

    $prodCat = ProductionCategory::create(['name' => 'Standard Production']);
    $detailProdCat = DetailProductionCategory::create([
        'name' => 'Output Detail',
        'production_category_id' => $prodCat->id,
    ]);

    $chargeProdCat = ChargeCategory::create([
        'name' => 'Reception Production',
        'is_production' => true,
    ]);
    $detailChargeProdCat = DetailChargeCategory::create([
        'name_fr' => 'Ligne Réception',
        'name_en' => 'Reception Line',
        'name_es' => 'Línea Recepción',
        'charge_category_id' => $chargeProdCat->id,
    ]);

    $shippingCat = ShippingCategory::create([
        'name' => 'Export Sale',
    ]);
    $detailShippingCat = DetailShippingCategory::create([
        'name_fr' => 'Ligne Expédition',
        'name_en' => 'Shipping Line',
        'name_es' => 'Línea Envío',
        'shipping_category_id' => $shippingCat->id,
    ]);

    $warehouse = Warehouse::create(['name' => 'Cold Room A']);
    $supplier = Supplier::create(['name' => 'Supplier Alpha']);
    $client = Client::create(['name' => 'Client Omega']);

    return compact(
        'family',
        'hgtProcess',
        'entierProcess',
        'hgtFish',
        'entierFish',
        'hgtGuano',
        'prodCat',
        'detailProdCat',
        'chargeProdCat',
        'detailChargeProdCat',
        'shippingCat',
        'detailShippingCat',
        'warehouse',
        'supplier',
        'client'
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. LIKE Wildcard & SQL Injection Resistance
// ─────────────────────────────────────────────────────────────────────────────

it('treats LIKE wildcards (%, _, !) and apostrophes literally in contains_ci without wildcard expansion or SQL errors', function () {
    $cat = bkeSeedDomainCatalogs();
    $author = bkeMakeUser(['ai.business_knowledge.create']);
    $approver = bkeMakeUser(['ai.business_knowledge.approve']);
    $operator = bkeMakeUser(['ai.business_knowledge.use', 'production.view']);

    $guanoLiteralWildcard = GuanoType::create([
        'name_fr' => '100%_HGT!test',
        'name_en' => '100%_HGT!test',
        'name_es' => '100%_HGT!test',
        'name_in_invoice' => '100%_HGT!test',
    ]);

    // Decoy row that WOULD match if % or _ expanded as SQL LIKE wildcards
    $guanoDecoy = GuanoType::create([
        'name_fr' => '1000XHGTtest',
        'name_en' => '1000XHGTtest',
        'name_es' => '1000XHGTtest',
        'name_in_invoice' => '1000XHGTtest',
    ]);

    $guanoApostrophe = GuanoType::create([
        'name_fr' => "O'Brien!Special",
        'name_en' => "O'Brien!Special",
        'name_es' => "O'Brien!Special",
        'name_in_invoice' => "O'Brien!Special",
    ]);

    $prod = Production::create([
        'date' => '2026-12-15',
        'production_category_id' => $cat['prodCat']->id,
    ]);

    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoLiteralWildcard->id,
        'weight' => 50.00,
    ]);

    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoDecoy->id,
        'weight' => 200.00,
    ]);

    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoApostrophe->id,
        'weight' => 75.00,
    ]);

    // 1a. contains_ci with '%', '_', '!' must match ONLY '100%_HGT!test' (50), never '1000XHGTtest' (200)
    $wildcardRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_LIKE_WILDCARD_LITERAL',
        'formula_ast' => ['type' => 'variable', 'name' => 'guano_w'],
        'variables' => [[
            'name' => 'guano_w',
            'source_key' => 'production_details',
            'aggregate' => 'SUM',
            'field' => 'weight',
            'filters' => [
                ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                ['field' => 'guano_type_name', 'op' => 'contains_ci', 'value' => '100%_HGT!'],
            ],
        ]],
    ]);

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);
    $resWildcard = $calc->calculateRule($operator, $wildcardRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);

    expect($resWildcard['ok'])->toBeTrue()
        ->and($resWildcard['value'])->toBe(50.0);

    // 1b. contains_ci with apostrophe & bang ("O'Brien!") must match ONLY 75.0 with zero SQL error
    $apostropheRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_LIKE_APOSTROPHE_LITERAL',
        'formula_ast' => ['type' => 'variable', 'name' => 'guano_w'],
        'variables' => [[
            'name' => 'guano_w',
            'source_key' => 'production_details',
            'aggregate' => 'SUM',
            'field' => 'weight',
            'filters' => [
                ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                ['field' => 'guano_type_name', 'op' => 'contains_ci', 'value' => "o'brien!"],
            ],
        ]],
    ]);

    $resApostrophe = $calc->calculateRule($operator, $apostropheRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);

    expect($resApostrophe['ok'])->toBeTrue()
        ->and($resApostrophe['value'])->toBe(75.0);
});

it('blocks SQL injection tokens (-- and ; SELECT) in RuleAstValidator while aggregator binds them literally without SQL error', function () {
    $cat = bkeSeedDomainCatalogs();
    $author = bkeMakeUser(['ai.business_knowledge.create']);
    $operator = bkeMakeUser(['ai.business_knowledge.use', 'production.view']);

    $guanoSqlLiteral = GuanoType::create([
        'name_fr' => "Batch--Alpha; SELECT 1",
        'name_en' => "Batch--Alpha; SELECT 1",
        'name_es' => "Batch--Alpha; SELECT 1",
        'name_in_invoice' => "Batch--Alpha; SELECT 1",
    ]);

    $prod = Production::create([
        'date' => '2026-12-15',
        'production_category_id' => $cat['prodCat']->id,
    ]);

    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoSqlLiteral->id,
        'weight' => 90.00,
    ]);

    // 1c-i. Defense-in-depth: Rule creation / AST validation rejects '--' and '; SELECT' in filter values
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    foreach (["--", "'; SELECT * FROM users;--", "Alpha; SELECT 1"] as $sqliVal) {
        expect(fn () => $ruleService->createDraft($author, [
            'code' => 'BKE_SQLI_' . strtoupper(uniqid()),
            'category' => AiBusinessRule::CATEGORY_PRODUCTION_YIELD,
            'scope' => AiBusinessRule::SCOPE_COMPANY,
            'rule_type' => AiBusinessRule::TYPE_FORMULA,
            'name_fr' => 'Test SQLi',
            'name_en' => 'SQLi Test',
            'name_es' => 'Prueba SQLi',
            'formula_ast' => ['type' => 'variable', 'name' => 'w'],
            'variables' => [[
                'name' => 'w',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'guano_type_name', 'op' => 'contains_ci', 'value' => $sqliVal],
                ],
            ]],
        ]))->toThrow(ValidationException::class);
    }

    // 1c-ii. Aggregator SQL layer: even if invoked directly with '--' or '; SELECT', PDO binding treats it literally
    /** @var BusinessKnowledgeDomainAggregator $aggregator */
    $aggregator = app(BusinessKnowledgeDomainAggregator::class);

    $literalMatchVersion = new AiBusinessRuleVersion([
        'variables' => [[
            'name' => 'w_match',
            'source_key' => 'production_details',
            'aggregate' => 'SUM',
            'field' => 'weight',
            'filters' => [
                ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                ['field' => 'guano_type_name', 'op' => 'contains_ci', 'value' => '--alpha; select 1'],
            ],
        ]],
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ]);

    $aggMatch = $aggregator->aggregateVersionVariables($literalMatchVersion, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);

    expect($aggMatch['ok'])->toBeTrue()
        ->and($aggMatch['values']['w_match'])->toBe(90.0);

    $sqliProbeVersion = new AiBusinessRuleVersion([
        'variables' => [[
            'name' => 'w_probe',
            'source_key' => 'production_details',
            'aggregate' => 'SUM',
            'field' => 'weight',
            'filters' => [
                ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                ['field' => 'guano_type_name', 'op' => 'contains_ci', 'value' => "'; SELECT * FROM users;--"],
            ],
        ]],
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ]);

    $aggProbe = $aggregator->aggregateVersionVariables($sqliProbeVersion, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);

    expect($aggProbe['ok'])->toBeTrue()
        ->and($aggProbe['values']['w_probe'])->toBe(0.0);
});

it('rejects malicious or unregistered runtime filter keys and invalid filter values in calculateRule and previewVersion', function () {
    bkeSeedDomainCatalogs();
    $author = bkeMakeUser(['ai.business_knowledge.create']);
    $approver = bkeMakeUser(['ai.business_knowledge.approve']);
    $operator = bkeMakeUser(['ai.business_knowledge.use', 'ai.business_knowledge.test', 'production.view']);

    $created = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_RUNTIME_FILTER_GUARD',
        'allowed_filters' => ['date_from', 'date_to', 'warehouse_id'],
    ]);

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);

    $badFilterCases = [
        ['date_from' => '2026-12-01', 'date_to' => '2026-12-31', '1=1 OR' => '1'],
        ['date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'date_from; DROP TABLE users;--' => '1'],
        ['date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'unregistered_field' => 'foo'],
        // Registered globally in ALLOWED_RUNTIME_FILTERS, but NOT permitted on this rule version's allowed_filters
        ['date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'supplier_id' => 1],
        // Valid key with SQLi payload value
        ['date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'warehouse_id' => '1 OR 1=1'],
        ['date_from' => "2026-12-01' OR '1'='1", 'date_to' => '2026-12-31'],
    ];

    foreach ($badFilterCases as $filters) {
        $calcRes = $calc->calculateRule($operator, $created['rule']->id, null, $filters);
        expect($calcRes['ok'])->toBeFalse()
            ->and($calcRes['status'])->toBe('validation_error');

        $prevRes = $calc->previewVersion($operator, $created['version'], $filters);
        expect($prevRes['ok'])->toBeFalse()
            ->and($prevRes['status'])->toBe('validation_error');
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Boundary Numeric & Rounding Cases
// ─────────────────────────────────────────────────────────────────────────────

it('handles near-zero denominators (1e-13 vs 1e-11), negative zero normalization, and unrounded sums before division', function () {
    /** @var SafeFormulaEvaluator $evaluator */
    $evaluator = app(SafeFormulaEvaluator::class);

    $pctVersion = new AiBusinessRuleVersion([
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => [
                'type' => 'binary',
                'op' => 'ADD',
                'left' => ['type' => 'variable', 'name' => 'a'],
                'right' => ['type' => 'variable', 'name' => 'b'],
            ],
            'denominator' => ['type' => 'variable', 'name' => 'd'],
        ],
        'variables' => [
            ['name' => 'a'],
            ['name' => 'b'],
            ['name' => 'd'],
        ],
        'unit' => '%',
        'precision' => 2,
        'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
        'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ]);

    // Near-zero denominator 1e-13 (<= ZERO_EPSILON 1e-12) triggers zero-denominator policies
    foreach ([1e-13, -1e-13] as $tinyDenom) {
        $pctVersion->zero_denominator_policy = AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE;
        $resCannot = $evaluator->evaluate($pctVersion, ['a' => 10, 'b' => 0, 'd' => $tinyDenom]);
        expect($resCannot['ok'])->toBeFalse()
            ->and($resCannot['status'])->toBe('cannot_calculate')
            ->and($resCannot['value'])->toBeNull();

        $pctVersion->zero_denominator_policy = AiBusinessRuleVersion::ZERO_DENOM_RETURN_ZERO;
        $resZero = $evaluator->evaluate($pctVersion, ['a' => 10, 'b' => 0, 'd' => $tinyDenom]);
        expect($resZero['ok'])->toBeTrue()
            ->and($resZero['status'])->toBe('ok')
            ->and($resZero['value'])->toBe(0.0)
            ->and(json_encode($resZero['value']))->toBe('0');

        $pctVersion->zero_denominator_policy = AiBusinessRuleVersion::ZERO_DENOM_RETURN_NULL;
        $resNull = $evaluator->evaluate($pctVersion, ['a' => 10, 'b' => 0, 'd' => $tinyDenom]);
        expect($resNull['ok'])->toBeFalse()
            ->and($resNull['status'])->toBe('null')
            ->and($resNull['value'])->toBeNull();
    }

    // Denominator above epsilon (1e-11 > 1e-12) still computes normally
    $pctVersion->zero_denominator_policy = AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE;
    $resAboveEps = $evaluator->evaluate($pctVersion, ['a' => 1e-11, 'b' => 0, 'd' => 1e-11]);
    expect($resAboveEps['ok'])->toBeTrue()
        ->and($resAboveEps['value'])->toBe(100.0);

    // Negative zero (-0.0) normalizes to +0.0 without sign-bit "-0" leak
    $negZeroNormalized = $evaluator->roundResult(-0.0, 2, AiBusinessRuleVersion::ROUND_HALF_UP);
    expect($negZeroNormalized)->toBe(0.0)
        ->and(json_encode($negZeroNormalized))->toBe('0')
        ->and(sprintf('%.2f', $negZeroNormalized))->toBe('0.00');

    $resNegZeroEval = $evaluator->evaluate($pctVersion, ['a' => -0.001, 'b' => 0.0, 'd' => 100.0]);
    expect($resNegZeroEval['ok'])->toBeTrue()
        ->and($resNegZeroEval['value'])->toBe(0.0)
        ->and(json_encode($resNegZeroEval['value']))->toBe('0')
        ->and(sprintf('%.2f', $resNegZeroEval['value']))->toBe('0.00');

    // Unrounded sum before division: (33.335 + 33.335) / 100 * 100 = 66.67% under HALF_UP
    // (Premature rounding of 33.335 -> 33.34 would erroneously yield 66.68%)
    $resUnroundedSumPct = $evaluator->evaluate($pctVersion, ['a' => 33.335, 'b' => 33.335, 'd' => 100.0]);
    expect($resUnroundedSumPct['ok'])->toBeTrue()
        ->and($resUnroundedSumPct['value'])->toBe(66.67);

    // Unrounded sum before DIV: (33.335 + 33.335) / 100 = 0.6667 at precision 4
    $ratioVersion = new AiBusinessRuleVersion([
        'formula_ast' => [
            'type' => 'binary',
            'op' => 'DIV',
            'left' => [
                'type' => 'binary',
                'op' => 'ADD',
                'left' => ['type' => 'variable', 'name' => 'a'],
                'right' => ['type' => 'variable', 'name' => 'b'],
            ],
            'right' => ['type' => 'variable', 'name' => 'd'],
        ],
        'variables' => [['name' => 'a'], ['name' => 'b'], ['name' => 'd']],
        'unit' => 'ratio',
        'precision' => 4,
        'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
        'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ]);

    $resRatio = $evaluator->evaluate($ratioVersion, ['a' => 33.335, 'b' => 33.335, 'd' => 100.0]);
    expect($resRatio['ok'])->toBeTrue()
        ->and($resRatio['value'])->toBe(0.6667);
});

it('differentiates half_up, half_down, ceil, floor, and truncate rounding modes accurately on positive and negative boundaries', function () {
    /** @var SafeFormulaEvaluator $evaluator */
    $evaluator = app(SafeFormulaEvaluator::class);

    // Positive midpoint 66.675 -> 2 decimals
    expect($evaluator->roundResult(66.675, 2, AiBusinessRuleVersion::ROUND_HALF_UP))->toBe(66.68)
        ->and($evaluator->roundResult(66.675, 2, AiBusinessRuleVersion::ROUND_HALF_DOWN))->toBe(66.67)
        ->and($evaluator->roundResult(66.675, 2, AiBusinessRuleVersion::ROUND_CEIL))->toBe(66.68)
        ->and($evaluator->roundResult(66.675, 2, AiBusinessRuleVersion::ROUND_FLOOR))->toBe(66.67)
        ->and($evaluator->roundResult(66.675, 2, AiBusinessRuleVersion::ROUND_TRUNCATE))->toBe(66.67);

    // Positive non-midpoint 66.674 -> 2 decimals
    expect($evaluator->roundResult(66.674, 2, AiBusinessRuleVersion::ROUND_HALF_UP))->toBe(66.67)
        ->and($evaluator->roundResult(66.674, 2, AiBusinessRuleVersion::ROUND_HALF_DOWN))->toBe(66.67)
        ->and($evaluator->roundResult(66.674, 2, AiBusinessRuleVersion::ROUND_CEIL))->toBe(66.68)
        ->and($evaluator->roundResult(66.674, 2, AiBusinessRuleVersion::ROUND_FLOOR))->toBe(66.67)
        ->and($evaluator->roundResult(66.674, 2, AiBusinessRuleVersion::ROUND_TRUNCATE))->toBe(66.67);

    // Negative non-midpoint -66.674 -> 2 decimals (floor = -66.68 vs truncate/ceil = -66.67)
    expect($evaluator->roundResult(-66.674, 2, AiBusinessRuleVersion::ROUND_CEIL))->toBe(-66.67)
        ->and($evaluator->roundResult(-66.674, 2, AiBusinessRuleVersion::ROUND_FLOOR))->toBe(-66.68)
        ->and($evaluator->roundResult(-66.674, 2, AiBusinessRuleVersion::ROUND_TRUNCATE))->toBe(-66.67)
        ->and($evaluator->roundResult(-66.675, 2, AiBusinessRuleVersion::ROUND_HALF_UP))->toBe(-66.68)
        ->and($evaluator->roundResult(-66.675, 2, AiBusinessRuleVersion::ROUND_HALF_DOWN))->toBe(-66.67);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Other Registered Sources (shipping_details, warehouse_balances, productions_header, charges_header)
// ─────────────────────────────────────────────────────────────────────────────

it('aggregates warehouse_balances.package_count, productions_header, charges_header, and shipping_details while respecting soft deletes', function () {
    $cat = bkeSeedDomainCatalogs();
    $author = bkeMakeUser(['ai.business_knowledge.create']);
    $approver = bkeMakeUser(['ai.business_knowledge.approve']);
    $user = bkeMakeUser([
        'ai.business_knowledge.use',
        'warehouses.view',
        'shippings.view',
        'production.view',
        'charges.view',
    ]);

    // Warehouse Balances: 2 active rows + 1 soft-deleted row
    WarehouseBalance::create([
        'warehouse_id' => $cat['warehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['hgtFish']->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-10',
        'total_weight' => 500,
        'remaining_weight' => 300,
        'total_price' => 5000,
        'unit_price' => 10,
        'package_count' => 25,
        'is_finished' => false,
    ]);

    WarehouseBalance::create([
        'warehouse_id' => $cat['warehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['hgtFish']->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-12',
        'total_weight' => 400,
        'remaining_weight' => 400,
        'total_price' => 4000,
        'unit_price' => 10,
        'package_count' => 15,
        'is_finished' => false,
    ]);

    $deletedBalance = WarehouseBalance::create([
        'warehouse_id' => $cat['warehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['hgtFish']->id,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-12',
        'total_weight' => 999,
        'remaining_weight' => 999,
        'total_price' => 9999,
        'unit_price' => 10,
        'package_count' => 100,
        'is_finished' => false,
    ]);
    $deletedBalance->delete();

    // Shippings & Detail Shippings:
    // Active shipping + active detail (included: 120 kg)
    // Active shipping + soft-deleted detail (excluded: 500 kg)
    // Soft-deleted shipping + active detail (excluded: 700 kg)
    $activeShipping = Shipping::create([
        'date' => '2026-12-14',
        'shipping_category_id' => $cat['shippingCat']->id,
        'direction' => 'export',
        'client_id' => $cat['client']->id,
    ]);

    DetailShipping::create([
        'shipping_id' => $activeShipping->id,
        'detail_shipping_category_id' => $cat['detailShippingCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['hgtFish']->id,
        'weight' => 120.00,
        'total_price' => 2400.00,
        'nbr_box' => 6,
        'warehouse_id' => $cat['warehouse']->id,
    ]);

    $deletedDetailShipping = DetailShipping::create([
        'shipping_id' => $activeShipping->id,
        'detail_shipping_category_id' => $cat['detailShippingCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['hgtFish']->id,
        'weight' => 500.00,
        'total_price' => 10000.00,
        'nbr_box' => 25,
        'warehouse_id' => $cat['warehouse']->id,
    ]);
    $deletedDetailShipping->delete();

    $deletedShipping = Shipping::create([
        'date' => '2026-12-14',
        'shipping_category_id' => $cat['shippingCat']->id,
        'direction' => 'export',
        'client_id' => $cat['client']->id,
    ]);
    DetailShipping::create([
        'shipping_id' => $deletedShipping->id,
        'detail_shipping_category_id' => $cat['detailShippingCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['hgtFish']->id,
        'weight' => 700.00,
        'total_price' => 14000.00,
        'nbr_box' => 35,
        'warehouse_id' => $cat['warehouse']->id,
    ]);
    $deletedShipping->delete();

    // Productions header + Charges header (with 1 active + 1 soft-deleted each)
    Production::create([
        'date' => '2026-12-15',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'total_weight' => 850.00,
        'frozen_production_weight' => 650.00,
        'guano_production_weight' => 200.00,
    ]);
    $deletedProd = Production::create([
        'date' => '2026-12-15',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'total_weight' => 9999.00,
    ]);
    $deletedProd->delete();

    Charge::create([
        'date' => '2026-12-15',
        'charge_category_id' => $cat['chargeProdCat']->id,
        'total_weight' => 1000.00,
        'total_weight_invoice' => 980.00,
        'total_price' => 15000.00,
    ]);
    $deletedCharge = Charge::create([
        'date' => '2026-12-15',
        'charge_category_id' => $cat['chargeProdCat']->id,
        'total_weight' => 8888.00,
    ]);
    $deletedCharge->delete();

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);

    // 3a. warehouse_balances.package_count SUM = 25 + 15 = 40
    $wbRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_WB_PACKAGE_COUNT',
        'formula_ast' => ['type' => 'variable', 'name' => 'pkg_count'],
        'variables' => [[
            'name' => 'pkg_count',
            'source_key' => 'warehouse_balances',
            'aggregate' => 'SUM',
            'field' => 'package_count',
            'filters' => [
                ['field' => 'is_finished', 'op' => '=', 'value' => 0],
                ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
            ],
        ]],
        'allowed_filters' => ['date_from', 'date_to', 'warehouse_id'],
        'unit' => 'boxes',
    ]);

    $wbRes = $calc->calculateRule($user, $wbRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
        'warehouse_id' => $cat['warehouse']->id,
    ]);
    expect($wbRes['ok'])->toBeTrue()
        ->and($wbRes['value'])->toBe(40.0);

    // 3b. shipping_details respects both shippings.deleted_at and detail_shippings.deleted_at (120 kg)
    $shipRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_SHIPPING_DETAILS_WEIGHT',
        'formula_ast' => ['type' => 'variable', 'name' => 'shipped_w'],
        'variables' => [[
            'name' => 'shipped_w',
            'source_key' => 'shipping_details',
            'aggregate' => 'SUM',
            'field' => 'weight',
            'filters' => [
                ['field' => 'direction', 'op' => '=', 'value' => 'export'],
            ],
        ]],
        'allowed_filters' => ['date_from', 'date_to', 'client_id'],
        'unit' => 'kg',
    ]);

    $shipRes = $calc->calculateRule($user, $shipRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
        'client_id' => $cat['client']->id,
    ]);
    expect($shipRes['ok'])->toBeTrue()
        ->and($shipRes['value'])->toBe(120.0);

    // 3c. productions_header / charges_header ratio = 850 / 1000 * 100 = 85.0%
    $headerRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_HEADER_RATIO',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => ['type' => 'variable', 'name' => 'prod_hdr'],
            'denominator' => ['type' => 'variable', 'name' => 'chg_hdr'],
        ],
        'variables' => [
            [
                'name' => 'prod_hdr',
                'source_key' => 'productions_header',
                'aggregate' => 'SUM',
                'field' => 'total_weight',
                'filters' => [
                    ['field' => 'production_type', 'op' => '=', 'value' => 'intern'],
                ],
            ],
            [
                'name' => 'chg_hdr',
                'source_key' => 'charges_header',
                'aggregate' => 'SUM',
                'field' => 'total_weight',
                'filters' => [
                    ['field' => 'charge_is_production', 'op' => '=', 'value' => 1],
                ],
            ],
        ],
        'allowed_filters' => ['date_from', 'date_to'],
        'unit' => '%',
    ]);

    $headerRes = $calc->calculateRule($user, $headerRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);
    expect($headerRes['ok'])->toBeTrue()
        ->and($headerRes['inputs']['prod_hdr'])->toBe(850.0)
        ->and($headerRes['inputs']['chg_hdr'])->toBe(1000.0)
        ->and($headerRes['value'])->toBe(85.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Double-Count & Multi-Line Non-Inflation
// ─────────────────────────────────────────────────────────────────────────────

it('computes exact additive sums across 3 detail_charges x 4 detail_productions FishType x 2 detail_productions GuanoType lines without cross-product inflation', function () {
    $cat = bkeSeedDomainCatalogs();
    $author = bkeMakeUser(['ai.business_knowledge.create']);
    $approver = bkeMakeUser(['ai.business_knowledge.approve']);
    $user = bkeMakeUser(['ai.business_knowledge.use', 'production.view', 'charges.view']);

    // 1 Charge with 3 detail_charges lines (100 + 200 + 300 = 600 kg)
    $charge = Charge::create([
        'date' => '2026-12-18',
        'charge_category_id' => $cat['chargeProdCat']->id,
        'supplier_id' => $cat['supplier']->id,
    ]);
    foreach ([100.0, 200.0, 300.0] as $w) {
        DetailCharge::create([
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $cat['detailChargeProdCat']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $cat['hgtFish']->id,
            'weight' => $w,
        ]);
    }

    // 1 Production linked to that Charge with 4 FishType lines (80 + 90 + 100 + 110 = 380 kg)
    // and 2 GuanoType lines (40 + 60 = 100 kg)
    $prod = Production::create([
        'date' => '2026-12-18',
        'production_category_id' => $cat['prodCat']->id,
        'charge_id' => $charge->id,
        'supplier_id' => $cat['supplier']->id,
    ]);
    foreach ([80.0, 90.0, 100.0, 110.0] as $w) {
        DetailProduction::create([
            'production_id' => $prod->id,
            'detail_production_category_id' => $cat['detailProdCat']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $cat['hgtFish']->id,
            'weight' => $w,
        ]);
    }
    foreach ([40.0, 60.0] as $w) {
        DetailProduction::create([
            'production_id' => $prod->id,
            'detail_production_category_id' => $cat['detailProdCat']->id,
            'stockable_type' => 'GuanoType',
            'stockable_id' => $cat['hgtGuano']->id,
            'weight' => $w,
        ]);
    }

    $yieldRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_NO_CROSS_PRODUCT',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => [
                'type' => 'binary',
                'op' => 'ADD',
                'left' => ['type' => 'variable', 'name' => 'fish_out'],
                'right' => ['type' => 'variable', 'name' => 'guano_out'],
            ],
            'denominator' => ['type' => 'variable', 'name' => 'raw_in'],
        ],
        'variables' => [
            [
                'name' => 'fish_out',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
            [
                'name' => 'guano_out',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                    ['field' => 'guano_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
            [
                'name' => 'raw_in',
                'source_key' => 'charge_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                    ['field' => 'charge_is_production', 'op' => '=', 'value' => 1],
                ],
            ],
        ],
        'allowed_filters' => ['date_from', 'date_to'],
        'unit' => '%',
    ]);

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);
    $res = $calc->calculateRule($user, $yieldRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);

    // Must be (380 + 100) / 600 * 100 = 80.0%, NEVER 3x4x2 cross-product inflated!
    expect($res['ok'])->toBeTrue()
        ->and($res['inputs']['fish_out'])->toBe(380.0)
        ->and($res['inputs']['guano_out'])->toBe(100.0)
        ->and($res['inputs']['raw_in'])->toBe(600.0)
        ->and($res['value'])->toBe(80.0);
});

it('rejects rules that combine overlapping production_details variables or mix productions_header with production_details', function () {
    bkeSeedDomainCatalogs();
    $author = bkeMakeUser(['ai.business_knowledge.create']);
    $approver = bkeMakeUser(['ai.business_knowledge.approve']);
    $user = bkeMakeUser(['ai.business_knowledge.use', 'ai.business_knowledge.test', 'production.view']);

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);

    // 4a. Overlapping production_details variables (unfiltered FishType + HGT FishType)
    $overlappingRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_OVERLAP_PROD_DETAILS',
        'formula_ast' => [
            'type' => 'binary',
            'op' => 'ADD',
            'left' => ['type' => 'variable', 'name' => 'all_fish'],
            'right' => ['type' => 'variable', 'name' => 'hgt_fish'],
        ],
        'variables' => [
            [
                'name' => 'all_fish',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                ],
            ],
            [
                'name' => 'hgt_fish',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
        ],
        'allowed_filters' => ['date_from', 'date_to'],
        'unit' => 'kg',
    ]);

    $overlapCalc = $calc->calculateRule($user, $overlappingRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);
    $overlapPreview = $calc->previewVersion($user, $overlappingRule['version'], [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);

    expect($overlapCalc['ok'])->toBeFalse()
        ->and($overlapCalc['status'])->toBe('validation_error')
        ->and($overlapPreview['ok'])->toBeFalse()
        ->and($overlapPreview['status'])->toBe('validation_error');

    // 4b. Mixing productions_header total/frozen weight with production_details weight
    $mixedHeaderDetailRule = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_MIXED_HEADER_DETAIL',
        'formula_ast' => [
            'type' => 'binary',
            'op' => 'ADD',
            'left' => ['type' => 'variable', 'name' => 'hdr_weight'],
            'right' => ['type' => 'variable', 'name' => 'dtl_weight'],
        ],
        'variables' => [
            [
                'name' => 'hdr_weight',
                'source_key' => 'productions_header',
                'aggregate' => 'SUM',
                'field' => 'frozen_production_weight',
                'filters' => [],
            ],
            [
                'name' => 'dtl_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                ],
            ],
        ],
        'allowed_filters' => ['date_from', 'date_to'],
        'unit' => 'kg',
    ]);

    $mixedCalc = $calc->calculateRule($user, $mixedHeaderDetailRule['rule']->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);
    $mixedPreview = $calc->previewVersion($user, $mixedHeaderDetailRule['version'], [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-31',
    ]);

    expect($mixedCalc['ok'])->toBeFalse()
        ->and($mixedCalc['status'])->toBe('validation_error')
        ->and($mixedPreview['ok'])->toBeFalse()
        ->and($mixedPreview['status'])->toBe('validation_error');
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Deactivated / Soft-Deleted User or Revoked Role Mid-Session
// ─────────────────────────────────────────────────────────────────────────────

it('immediately denies stale in-memory user instances when deactivated, soft-deleted, or stripped of role/permissions mid-session', function () {
    $cat = bkeSeedDomainCatalogs();
    $author = bkeMakeUser(['ai.business_knowledge.create']);
    $approver = bkeMakeUser(['ai.business_knowledge.approve']);

    // Even with is_super_admin = true, revocation/deactivation in DB must deny immediately
    $staleUser = bkeMakeUser([
        'ai.business_knowledge.use',
        'ai.business_knowledge.test',
        'production.view',
    ], isSuperAdmin: true, isActive: true);

    // Eager-load role relation onto the stale in-memory $staleUser instance
    $staleUser->load('role');
    $originalRoleId = $staleUser->role_id;
    $originalPerms = $staleUser->role->permissions;

    $prod = Production::create([
        'date' => '2026-12-16',
        'production_category_id' => $cat['prodCat']->id,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['hgtFish']->id,
        'weight' => 250.00,
    ]);

    $created = bkeCreateAndApproveRule($author, $approver, [
        'code' => 'BKE_STALE_USER_RBAC',
    ]);

    /** @var BusinessKnowledgeCalculatorService $calc */
    $calc = app(BusinessKnowledgeCalculatorService::class);
    $filters = ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

    // Baseline succeeds before mid-session revocation
    expect($calc->calculateRule($staleUser, $created['rule']->id, null, $filters)['ok'])->toBeTrue()
        ->and($calc->previewVersion($staleUser, $created['version'], $filters)['ok'])->toBeTrue();

    // Vector A: User deactivated in DB (is_active = false) while in-memory $staleUser still has is_active = true
    DB::table('users')->where('id', $staleUser->id)->update(['is_active' => false]);

    $resDeactivatedCalc = $calc->calculateRule($staleUser, $created['rule']->id, null, $filters);
    $resDeactivatedPrev = $calc->previewVersion($staleUser, $created['version'], $filters);
    expect($resDeactivatedCalc['ok'])->toBeFalse()->and($resDeactivatedCalc['permission_denied'])->toBeTrue()
        ->and($resDeactivatedPrev['ok'])->toBeFalse()->and($resDeactivatedPrev['permission_denied'])->toBeTrue();

    // Restore is_active, then Vector B: Role stripped from user in DB (role_id = null)
    DB::table('users')->where('id', $staleUser->id)->update(['is_active' => true, 'role_id' => null]);

    $resNoRoleCalc = $calc->calculateRule($staleUser, $created['rule']->id, null, $filters);
    $resNoRolePrev = $calc->previewVersion($staleUser, $created['version'], $filters);
    expect($resNoRoleCalc['ok'])->toBeFalse()->and($resNoRoleCalc['permission_denied'])->toBeTrue()
        ->and($resNoRolePrev['ok'])->toBeFalse()->and($resNoRolePrev['permission_denied'])->toBeTrue();

    // Restore role_id, then Vector C: User soft-deleted in DB (deleted_at set)
    DB::table('users')->where('id', $staleUser->id)->update(['role_id' => $originalRoleId, 'deleted_at' => now()]);

    $resTrashedUserCalc = $calc->calculateRule($staleUser, $created['rule']->id, null, $filters);
    $resTrashedUserPrev = $calc->previewVersion($staleUser, $created['version'], $filters);
    expect($resTrashedUserCalc['ok'])->toBeFalse()->and($resTrashedUserCalc['permission_denied'])->toBeTrue()
        ->and($resTrashedUserPrev['ok'])->toBeFalse()->and($resTrashedUserPrev['permission_denied'])->toBeTrue();

    // Restore user deleted_at, then Vector D: Strip production.view from role in DB (is_super_admin still true!)
    DB::table('users')->where('id', $staleUser->id)->update(['deleted_at' => null]);
    DB::table('roles')->where('id', $originalRoleId)->update([
        'permissions' => json_encode(['ai.business_knowledge.use', 'ai.business_knowledge.test']),
    ]);

    $resRevokedSourceCalc = $calc->calculateRule($staleUser, $created['rule']->id, null, $filters);
    $resRevokedSourcePrev = $calc->previewVersion($staleUser, $created['version'], $filters);
    expect($resRevokedSourceCalc['ok'])->toBeFalse()->and($resRevokedSourceCalc['permission_denied'])->toBeTrue()
        ->and($resRevokedSourceCalc)->not->toHaveKey('value')
        ->and($resRevokedSourcePrev['ok'])->toBeFalse()->and($resRevokedSourcePrev['permission_denied'])->toBeTrue()
        ->and($resRevokedSourcePrev['value'])->toBeNull();

    // Vector E: Strip ai.business_knowledge.use / .test from role in DB
    DB::table('roles')->where('id', $originalRoleId)->update([
        'permissions' => json_encode(['production.view']),
    ]);

    $resRevokedBkCalc = $calc->calculateRule($staleUser, $created['rule']->id, null, $filters);
    $resRevokedBkPrev = $calc->previewVersion($staleUser, $created['version'], $filters);
    expect($resRevokedBkCalc['ok'])->toBeFalse()->and($resRevokedBkCalc['permission_denied'])->toBeTrue()
        ->and($resRevokedBkPrev['ok'])->toBeFalse()->and($resRevokedBkPrev['permission_denied'])->toBeTrue();

    // Restore permissions, then Vector F: Soft-delete the role itself in DB
    DB::table('roles')->where('id', $originalRoleId)->update([
        'permissions' => json_encode($originalPerms),
        'deleted_at' => now(),
    ]);

    $resTrashedRoleCalc = $calc->calculateRule($staleUser, $created['rule']->id, null, $filters);
    $resTrashedRolePrev = $calc->previewVersion($staleUser, $created['version'], $filters);
    expect($resTrashedRoleCalc['ok'])->toBeFalse()->and($resTrashedRoleCalc['permission_denied'])->toBeTrue()
        ->and($resTrashedRolePrev['ok'])->toBeFalse()->and($resTrashedRolePrev['permission_denied'])->toBeTrue();

    // Audit trail recorded denials without leaking values
    expect(
        AiBusinessKnowledgeUsageLog::query()
            ->where('user_id', $staleUser->id)
            ->where('outcome', AiBusinessKnowledgeUsageLog::OUTCOME_DENIED)
            ->count()
    )->toBeGreaterThanOrEqual(12);
});
