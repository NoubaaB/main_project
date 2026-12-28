<?php

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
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
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeDomainAggregator;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

/**
 * Create a user backed by a DB role with exact permissions and super-admin flag.
 *
 * @param array<int, string> $permissions
 */
function bk4MakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true, string $prefix = 'BK4'): User
{
    $role = Role::create([
        'name' => $prefix . ' Role ' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'name' => $prefix . ' User ' . uniqid(),
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Build canonical HGT yield rule payload.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function bk4HgtPayload(array $overrides = []): array
{
    $base = [
        'code' => 'CALC_HGT_YIELD_' . strtoupper(uniqid()),
        'category' => AiBusinessRule::CATEGORY_PRODUCTION_YIELD,
        'scope' => AiBusinessRule::SCOPE_PRODUCTION,
        'rule_type' => AiBusinessRule::TYPE_FORMULA,
        'name_fr' => 'Rendement HGT Production',
        'name_en' => 'HGT Production Yield',
        'name_es' => 'Rendimiento de Producción HGT',
        'name_ar' => 'نسبة إنتاج HGT',
        'formula_human_fr' => '(Production Poisson HGT + Production Guano HGT) / Réception HGT * 100',
        'formula_human_en' => '(HGT Fish Production + HGT Guano Production) / HGT Reception * 100',
        'formula_human_es' => '(Producción Pescado HGT + Producción Guano HGT) / Recepción HGT * 100',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => [
                'type' => 'binary',
                'op' => 'ADD',
                'left' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
                'right' => ['type' => 'variable', 'name' => 'hgt_guano_production_weight'],
            ],
            'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
        ],
        'variables' => [
            [
                'name' => 'hgt_frozen_production_weight',
                'label_en' => 'HGT Fish Production Weight',
                'label_fr' => 'Poids Production Poisson HGT',
                'label_es' => 'Peso Producción Pescado HGT',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
            [
                'name' => 'hgt_guano_production_weight',
                'label_en' => 'HGT Guano Production Weight',
                'label_fr' => 'Poids Production Guano HGT',
                'label_es' => 'Peso Producción Guano HGT',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                    ['field' => 'guano_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
            [
                'name' => 'hgt_charge_weight',
                'label_en' => 'HGT Charge Weight',
                'label_fr' => 'Poids Charge HGT',
                'label_es' => 'Peso Carga HGT',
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
        'allowed_filters' => ['date_from', 'date_to', 'fish_type_id', 'supplier_id', 'warehouse_id'],
        'unit' => '%',
        'precision' => 2,
        'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
        'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
    ];

    return array_merge($base, $overrides);
}

/**
 * Create, submit, and approve a rule with two distinct users.
 *
 * @param array<string, mixed> $overrides
 * @return array{rule: AiBusinessRule, version: AiBusinessRuleVersion}
 */
function bk4CreateAndApproveRule(
    User $author,
    User $approver,
    array $overrides = [],
    ?string $effectiveFrom = '2026-01-01'
): array {
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $rule = $ruleService->createDraft($author, bk4HgtPayload($overrides));
    $draft = $rule->versions->firstOrFail();
    $ruleService->submitForApproval($author, $draft);
    $active = $ruleService->approveVersion($approver, $draft, 'Stage 4 test approval', $effectiveFrom);

    return [
        'rule' => $rule->fresh(['activeVersion', 'versions']),
        'version' => $active,
    ];
}

/**
 * Seed baseline ERP catalog items for HGT & non-HGT production/charge records.
 *
 * @return array<string, mixed>
 */
function bk4SeedCatalog(): array
{
    $uid = strtoupper(uniqid());
    $family = FishFamily::create([
        'name_fr' => 'Pélagique ' . $uid,
        'name_en' => 'Pelagic ' . $uid,
        'name_es' => 'Pelágico ' . $uid,
    ]);

    $procHgt = FishProcessType::withTrashed()->firstOrCreate(['name' => '  hGt  ']); // tests trim + case-insensitive match
    $procWhole = FishProcessType::create(['name' => 'WHOLE_' . $uid]);

    $fishHgtFresh = FishType::create([
        'name_fr' => 'Sardine Fraîche HGT ' . $uid,
        'name_en' => 'Fresh Sardine HGT ' . $uid,
        'name_es' => 'Sardina Fresca HGT ' . $uid,
        'name_in_invoice' => 'SARDINE_F_HGT_' . $uid,
        'type' => 'fresh',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procHgt->id,
    ]);

    $fishHgtFrozen = FishType::create([
        'name_fr' => 'Sardine Congelée HGT ' . $uid,
        'name_en' => 'Frozen Sardine HGT ' . $uid,
        'name_es' => 'Sardina Congelada HGT ' . $uid,
        'name_in_invoice' => 'SARDINE_Z_HGT_' . $uid,
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procHgt->id,
    ]);

    $fishLegacyProcessOnly = FishType::create([
        'name_fr' => 'Maquereau Legacy ' . $uid,
        'name_en' => 'Mackerel Legacy ' . $uid,
        'name_es' => 'Caballa Legacy ' . $uid,
        'name_in_invoice' => 'MACK_LEGACY_' . $uid,
        'type' => 'frozen',
        'process' => 'HGT', // Legacy column only; fish_process_type_id points to WHOLE
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procWhole->id,
    ]);

    $guanoHgt = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => '  Hgt  '], // Exact normalized match via name_en
        [
            'name_fr' => 'Farine HGT ' . $uid,
            'name_es' => 'Harina HGT ' . $uid,
            'name_in_invoice' => 'GUANO_HGT_EXACT_' . $uid,
        ]
    );

    $guanoSubstringNoise = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => 'Guano HGT'], // Substring should NOT match exact normalized 'HGT'
        [
            'name_fr' => 'Guano HGT Sous-produit ' . $uid,
            'name_es' => 'Guano HGT Subproducto ' . $uid,
            'name_in_invoice' => 'GUANO_SUBSTR_' . $uid,
            'process' => 'HGT', // Process fallback should NOT match guano_type_name
        ]
    );

    $chargeCatProd = ChargeCategory::create([
        'name' => 'Réception Usine ' . $uid,
        'is_production' => true,
    ]);
    $detailChargeCat = DetailChargeCategory::create([
        'name' => 'Poisson Réception ' . $uid,
        'charge_category_id' => $chargeCatProd->id,
    ]);

    $chargeCatNonProd = ChargeCategory::create([
        'name' => 'Charges Diverses ' . $uid,
        'is_production' => false,
    ]);
    $detailChargeCatNonProd = DetailChargeCategory::create([
        'name' => 'Divers ' . $uid,
        'charge_category_id' => $chargeCatNonProd->id,
    ]);

    $prodCat = ProductionCategory::create(['name' => 'Congélation ' . $uid]);
    $detailProdCat = DetailProductionCategory::create([
        'name' => 'Production Ligne ' . $uid,
        'production_category_id' => $prodCat->id,
        'warehouse_operation' => 'stock_in',
    ]);

    return compact(
        'family',
        'procHgt',
        'procWhole',
        'fishHgtFresh',
        'fishHgtFrozen',
        'fishLegacyProcessOnly',
        'guanoHgt',
        'guanoSubstringNoise',
        'chargeCatProd',
        'detailChargeCat',
        'chargeCatNonProd',
        'detailChargeCatNonProd',
        'prodCat',
        'detailProdCat'
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. All 5 Canonical HGT Cases Against Real DB Records (+ Canonical & Legacy Morphs)
// ─────────────────────────────────────────────────────────────────────────────

it('computes all 5 canonical HGT yield cases against real DB records with both canonical and legacy morph types', function () {
    $author = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ]);

    $created = bk4CreateAndApproveRule($author, $approver, ['code' => 'HGT_5_CASES_REAL_DB']);
    $rule = $created['rule'];
    $cat = bk4SeedCatalog();

    /** @var BusinessKnowledgeCalculatorService $calculator */
    $calculator = app(BusinessKnowledgeCalculatorService::class);

    // Case 1 (2026-12-01..2026-12-01): 600 fish + 100 guano / 1000 charge = 70.0%
    // Mix canonical ('FishType'/'GuanoType') AND legacy ('App\Models\FishType'/'App\Models\GuanoType')
    $c1 = Charge::create([
        'date' => '2026-12-01',
        'charge_category_id' => $cat['chargeCatProd']->id,
        'total_weight' => 1000,
        'total_price' => 5000,
    ]);
    DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 600,
        'weight_invoice' => 600,
        'unit_price' => 5,
        'total_price' => 3000,
    ]);
    DetailCharge::create([
        'charge_id' => $c1->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'App\\Models\\FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 400,
        'weight_invoice' => 400,
        'unit_price' => 5,
        'total_price' => 2000,
    ]);

    $p1 = Production::create([
        'date' => '2026-12-01',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'total_weight' => 700,
    ]);
    DetailProduction::create([
        'production_id' => $p1->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'App\\Models\\FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $p1->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'App\\Models\\GuanoType',
        'stockable_id' => $cat['guanoHgt']->id,
        'weight' => 100,
    ]);

    $res1 = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-01',
    ]);
    expect($res1['ok'])->toBeTrue()
        ->and($res1['status'])->toBe('ok')
        ->and($res1['value'])->toBe(70.0)
        ->and($res1['inputs'])->toBe([
            'hgt_frozen_production_weight' => 600.0,
            'hgt_guano_production_weight' => 100.0,
            'hgt_charge_weight' => 1000.0,
        ]);

    // Case 2 (2026-12-02..2026-12-02): 700 fish + 0 guano / 1000 charge = 70.0%
    $c2 = Charge::create([
        'date' => '2026-12-02',
        'charge_category_id' => $cat['chargeCatProd']->id,
        'total_weight' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $c2->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 1000,
    ]);
    $p2 = Production::create([
        'date' => '2026-12-02',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'total_weight' => 700,
    ]);
    DetailProduction::create([
        'production_id' => $p2->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 700,
    ]);

    $res2 = $calculator->calculateRule($operator, null, $rule->code, [
        'date_from' => '2026-12-02',
        'date_to' => '2026-12-02',
    ]);
    expect($res2['ok'])->toBeTrue()
        ->and($res2['value'])->toBe(70.0)
        ->and($res2['inputs']['hgt_guano_production_weight'])->toBe(0.0);

    // Case 3 (2026-12-03..2026-12-03): 0 fish + 300 guano / 1000 charge = 30.0%
    $c3 = Charge::create([
        'date' => '2026-12-03',
        'charge_category_id' => $cat['chargeCatProd']->id,
        'total_weight' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $c3->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 1000,
    ]);
    $p3 = Production::create([
        'date' => '2026-12-03',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'total_weight' => 300,
    ]);
    DetailProduction::create([
        'production_id' => $p3->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoHgt']->id,
        'weight' => 300,
    ]);

    $res3 = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-03',
        'date_to' => '2026-12-03',
    ]);
    expect($res3['ok'])->toBeTrue()
        ->and($res3['value'])->toBe(30.0)
        ->and($res3['inputs']['hgt_frozen_production_weight'])->toBe(0.0)
        ->and($res3['inputs']['hgt_guano_production_weight'])->toBe(300.0);

    // Case 4 (2026-12-04..2026-12-04): production exists, denom = 0 -> cannot_calculate
    $p4 = Production::create([
        'date' => '2026-12-04',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
        'total_weight' => 250,
    ]);
    DetailProduction::create([
        'production_id' => $p4->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 250,
    ]);

    $res4 = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-04',
        'date_to' => '2026-12-04',
    ]);
    expect($res4['ok'])->toBeFalse()
        ->and($res4['status'])->toBe('cannot_calculate')
        ->and($res4['outcome'])->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_ZERO_DENOMINATOR)
        ->and($res4['value'])->toBeNull();

    // Case 5 (2026-12-05..2026-12-05): 0 fish + 0 guano / 1000 charge = 0.0%
    $c5 = Charge::create([
        'date' => '2026-12-05',
        'charge_category_id' => $cat['chargeCatProd']->id,
        'total_weight' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $c5->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 1000,
    ]);

    $res5 = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-05',
        'date_to' => '2026-12-05',
    ]);
    expect($res5['ok'])->toBeTrue()
        ->and($res5['status'])->toBe('ok')
        ->and($res5['value'])->toBe(0.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Owner Decisions #1–#8 (Scopes, No M×N Inflation, Double-Count Guard, Rounding, Null Policy)
// ─────────────────────────────────────────────────────────────────────────────

it('enforces Owner Decisions 1-5 and 7-8: independent date anchor, clarification on missing period, detail weight vs invoice weight, is_production, exact HGT matching, soft-deletes, unrounded HALF_UP, and null weight policy', function () {
    $author = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ]);

    $created = bk4CreateAndApproveRule($author, $approver, ['code' => 'HGT_OWNER_DECISIONS']);
    $rule = $created['rule'];
    $cat = bk4SeedCatalog();

    /** @var BusinessKnowledgeCalculatorService $calculator */
    $calculator = app(BusinessKnowledgeCalculatorService::class);

    // Owner Decision #1: Missing period triggers clarification_required
    $noPeriod = $calculator->calculateRule($operator, $rule->id, null, []);
    expect($noPeriod['ok'])->toBeFalse()
        ->and($noPeriod['status'])->toBe('clarification_required')
        ->and($noPeriod['clarification_required'])->toBeTrue();

    // Owner Decision #1 (Independent date anchor: production linked via charge_id to out-of-window charge)
    $outOfWindowCharge = Charge::create([
        'date' => '2026-12-05', // Outside query window 2026-12-10..2026-12-20
        'charge_category_id' => $cat['chargeCatProd']->id,
        'total_weight' => 9999,
    ]);
    DetailCharge::create([
        'charge_id' => $outOfWindowCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 9999,
    ]);
    $linkedProduction = Production::create([
        'date' => '2026-12-15', // Inside query window 2026-12-10..2026-12-20
        'charge_id' => $outOfWindowCharge->id,
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $linkedProduction->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 100.004,
    ]);

    // In-window production + charge lines testing:
    // - Owner Decision #2: weight (300) vs weight_invoice (8888), is_production=true vs is_production=false
    // - Owner Decision #4: legacy fish_types.process='HGT' excluded, 'Guano HGT' substring excluded
    // - Owner Decision #5: soft-deleted transaction excluded
    // - Owner Decision #7: unrounded sums (100.004 + 100.004) / 300 * 100 = 66.669333... -> HALF_UP 66.67
    $inWindowCharge = Charge::create([
        'date' => '2026-12-16',
        'charge_category_id' => $cat['chargeCatProd']->id,
        'total_weight' => 300,
    ]);
    DetailCharge::create([
        'charge_id' => $inWindowCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 300,
        'weight_invoice' => 8888, // MUST be ignored
    ]);
    // Non-production charge category MUST be excluded
    $nonProdCharge = Charge::create([
        'date' => '2026-12-16',
        'charge_category_id' => $cat['chargeCatNonProd']->id,
        'total_weight' => 5000,
    ]);
    DetailCharge::create([
        'charge_id' => $nonProdCharge->id,
        'detail_charge_category_id' => $cat['detailChargeCatNonProd']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 5000,
    ]);

    // Second in-window production line (sums unrounded before division)
    $inWindowProd = Production::create([
        'date' => '2026-12-17',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $inWindowProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 100.004, // unrounded sum with 100.004 = 200.008 -> 200.008 / 300 * 100 = 66.669333 -> 66.67
    ]);
    // Legacy process-only fish MUST be excluded
    DetailProduction::create([
        'production_id' => $inWindowProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishLegacyProcessOnly']->id,
        'weight' => 900,
    ]);
    // Substring 'Guano HGT' MUST be excluded
    DetailProduction::create([
        'production_id' => $inWindowProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoSubstringNoise']->id,
        'weight' => 900,
    ]);
    // Soft-deleted detail line MUST be excluded
    $deletedLine = DetailProduction::create([
        'production_id' => $inWindowProd->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 5000,
    ]);
    $deletedLine->delete();

    $res = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-10',
        'date_to' => '2026-12-20',
    ]);

    expect($res['ok'])->toBeTrue()
        ->and($res['value'])->toBe(66.67)
        ->and($res['inputs']['hgt_frozen_production_weight'])->toBe(200.01 > 200.00 ? 200.008 : 200.008)
        ->and($res['inputs']['hgt_guano_production_weight'])->toBe(0.0)
        ->and($res['inputs']['hgt_charge_weight'])->toBe(300.0);

    // Owner Decision #5: soft-deleting catalog items later keeps historical active transactions
    $cat['fishHgtFresh']->delete();
    $cat['fishHgtFrozen']->delete();
    $cat['procHgt']->delete();
    $cat['chargeCatProd']->delete();

    $afterCatalogDelete = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-10',
        'date_to' => '2026-12-20',
    ]);
    expect($afterCatalogDelete['ok'])->toBeTrue()
        ->and($afterCatalogDelete['value'])->toBe(66.67);

    // Owner Decision #8: NULL individual weight triggers explicit warning under explicit_warning, refuses under missing_refuses
    $cat2 = bk4SeedCatalog();
    $nullProd = Production::create([
        'date' => '2026-12-22',
        'production_category_id' => $cat2['prodCat']->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $nullProd->id,
        'detail_production_category_id' => $cat2['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat2['fishHgtFrozen']->id,
        'weight' => 500,
    ]);
    DetailProduction::create([
        'production_id' => $nullProd->id,
        'detail_production_category_id' => $cat2['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat2['fishHgtFrozen']->id,
        'weight' => null,
    ]);
    $nullCharge = Charge::create([
        'date' => '2026-12-22',
        'charge_category_id' => $cat2['chargeCatProd']->id,
        'total_weight' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $nullCharge->id,
        'detail_charge_category_id' => $cat2['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat2['fishHgtFresh']->id,
        'weight' => 1000,
    ]);

    $warnRes = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-12-22',
        'date_to' => '2026-12-22',
    ]);
    expect($warnRes['ok'])->toBeTrue()
        ->and($warnRes['value'])->toBe(50.0)
        ->and($warnRes['warnings'])->not->toBeEmpty();
    expect(implode(' ', $warnRes['warnings']))->toContain('NULL');

    // Missing refuses rule
    $refuseCreated = bk4CreateAndApproveRule($author, $approver, [
        'code' => 'HGT_MISSING_REFUSES_RULE',
        'null_policy' => AiBusinessRuleVersion::NULL_MISSING_REFUSES,
    ]);
    $refuseRes = $calculator->calculateRule($operator, $refuseCreated['rule']->id, null, [
        'date_from' => '2026-12-22',
        'date_to' => '2026-12-22',
    ]);
    expect($refuseRes['ok'])->toBeFalse()
        ->and($refuseRes['status'])->toBe('missing_input')
        ->and($refuseRes['outcome'])->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR);
});

it('prevents M×N join inflation across multi-line productions & charges and enforces the double-count guard', function () {
    $author = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ]);

    $created = bk4CreateAndApproveRule($author, $approver, ['code' => 'HGT_NO_MN_INFLATION']);
    $rule = $created['rule'];
    $cat = bk4SeedCatalog();

    // Multi-line charge (4 detail lines summing to 1000) & multi-line production (3 fish lines=600 + 2 guano lines=100)
    $charge = Charge::create([
        'date' => '2026-11-10',
        'charge_category_id' => $cat['chargeCatProd']->id,
    ]);
    foreach ([250, 250, 300, 200] as $w) {
        DetailCharge::create([
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $cat['detailChargeCat']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $cat['fishHgtFresh']->id,
            'weight' => $w,
        ]);
    }

    $prod = Production::create([
        'date' => '2026-11-10',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
    ]);
    foreach ([200, 200, 200] as $w) {
        DetailProduction::create([
            'production_id' => $prod->id,
            'detail_production_category_id' => $cat['detailProdCat']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $cat['fishHgtFrozen']->id,
            'weight' => $w,
        ]);
    }
    foreach ([40, 60] as $w) {
        DetailProduction::create([
            'production_id' => $prod->id,
            'detail_production_category_id' => $cat['detailProdCat']->id,
            'stockable_type' => 'GuanoType',
            'stockable_id' => $cat['guanoHgt']->id,
            'weight' => $w,
        ]);
    }

    /** @var BusinessKnowledgeCalculatorService $calculator */
    $calculator = app(BusinessKnowledgeCalculatorService::class);
    $res = $calculator->calculateRule($operator, $rule->id, null, [
        'date_from' => '2026-11-10',
        'date_to' => '2026-11-10',
    ]);

    // Must be exact 600 + 100 / 1000 = 70%, NEVER 4*(600+100) / 5*1000
    expect($res['ok'])->toBeTrue()
        ->and($res['value'])->toBe(70.0)
        ->and($res['inputs'])->toBe([
            'hgt_frozen_production_weight' => 600.0,
            'hgt_guano_production_weight' => 100.0,
            'hgt_charge_weight' => 1000.0,
        ]);

    /** @var BusinessKnowledgeDomainAggregator $aggregator */
    $aggregator = app(BusinessKnowledgeDomainAggregator::class);

    // Double-count guard 1: mixing productions_header + production_details weight
    $mixedHeaderDetail = bk4CreateAndApproveRule($author, $approver, [
        'code' => 'DOUBLE_COUNT_HEADER_DETAIL',
        'formula_ast' => [
            'type' => 'binary',
            'op' => 'ADD',
            'left' => ['type' => 'variable', 'name' => 'prod_header_w'],
            'right' => ['type' => 'variable', 'name' => 'prod_detail_w'],
        ],
        'variables' => [
            [
                'name' => 'prod_header_w',
                'source_key' => 'productions_header',
                'aggregate' => 'SUM',
                'field' => 'total_weight',
                'filters' => [],
            ],
            [
                'name' => 'prod_detail_w',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType']],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($mixedHeaderDetail['version'])['valid'])->toBeFalse();
    $mixedCalc = $calculator->calculateRule($operator, $mixedHeaderDetail['rule']->id, null, [
        'date_from' => '2026-11-10',
        'date_to' => '2026-11-10',
    ]);
    expect($mixedCalc['ok'])->toBeFalse()
        ->and($mixedCalc['status'])->toBe('validation_error');

    // Double-count guard 2: overlapping variables on production_details without mutually exclusive filters
    $overlappingVars = bk4CreateAndApproveRule($author, $approver, [
        'code' => 'DOUBLE_COUNT_OVERLAP',
        'formula_ast' => [
            'type' => 'binary',
            'op' => 'ADD',
            'left' => ['type' => 'variable', 'name' => 'all_fish_w'],
            'right' => ['type' => 'variable', 'name' => 'hgt_fish_w'],
        ],
        'variables' => [
            [
                'name' => 'all_fish_w',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType']],
            ],
            [
                'name' => 'hgt_fish_w',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
        ],
    ]);
    expect($aggregator->validateNoDoubleCounting($overlappingVars['version'])['valid'])->toBeFalse();
    $overlapCalc = $calculator->calculateRule($operator, $overlappingVars['rule']->id, null, [
        'date_from' => '2026-11-10',
        'date_to' => '2026-11-10',
    ]);
    expect($overlapCalc['ok'])->toBeFalse()
        ->and($overlapCalc['status'])->toBe('validation_error');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Zero-Bypass Per-Source RBAC & Immediate DB Revocation
// ─────────────────────────────────────────────────────────────────────────────

it('enforces zero Super Admin bypass on per-source RBAC, refuses whole yield on missing source, logs denied with null result, and honors immediate DB revocation', function () {
    $author = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);

    $created = bk4CreateAndApproveRule($author, $approver, ['code' => 'HGT_ZERO_BYPASS_CALC']);
    $rule = $created['rule'];
    $version = $created['version'];

    $cat = bk4SeedCatalog();
    $c = Charge::create(['date' => '2026-12-10', 'charge_category_id' => $cat['chargeCatProd']->id]);
    DetailCharge::create([
        'charge_id' => $c->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 1000,
    ]);
    $p = Production::create(['date' => '2026-12-10', 'production_category_id' => $cat['prodCat']->id, 'production_type' => 'intern']);
    DetailProduction::create([
        'production_id' => $p->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 700,
    ]);

    /** @var BusinessKnowledgeCalculatorService $calculator */
    $calculator = app(BusinessKnowledgeCalculatorService::class);

    // 1. Super Admin WITHOUT ai.business_knowledge.use (even with production.view + charges.view) -> DENIED
    $noUseSuperAdmin = bk4MakeUser(['ai_prompt.view', 'production.view', 'charges.view'], isSuperAdmin: true);
    $resNoUse = $calculator->calculateRule($noUseSuperAdmin, $rule->id, null, [
        'date_from' => '2026-12-10',
        'date_to' => '2026-12-10',
    ]);
    expect($resNoUse['ok'])->toBeFalse()
        ->and($resNoUse['permission_denied'])->toBeTrue()
        ->and($resNoUse['outcome'])->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_DENIED)
        ->and($resNoUse)->not->toHaveKey('inputs');

    // 2. Super Admin with ai.business_knowledge.use + charges.view WITHOUT production.view -> DENIED
    $noProdSuperAdmin = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'charges.view',
    ], isSuperAdmin: true);
    $resNoProd = $calculator->calculateRule($noProdSuperAdmin, $rule->id, null, [
        'date_from' => '2026-12-10',
        'date_to' => '2026-12-10',
    ]);
    expect($resNoProd['ok'])->toBeFalse()
        ->and($resNoProd['permission_denied'])->toBeTrue()
        ->and($resNoProd['source_access']['missing_permissions'])->toBe(['production.view'])
        ->and($resNoProd)->not->toHaveKey('inputs');

    // 3. Super Admin with ai.business_knowledge.use + production.view WITHOUT charges.view -> ENTIRE yield refused
    $noChargesSuperAdmin = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
    ], isSuperAdmin: true);
    $resNoCharges = $calculator->calculateRule($noChargesSuperAdmin, $rule->id, null, [
        'date_from' => '2026-12-10',
        'date_to' => '2026-12-10',
    ]);
    expect($resNoCharges['ok'])->toBeFalse()
        ->and($resNoCharges['permission_denied'])->toBeTrue()
        ->and($resNoCharges['outcome'])->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_DENIED)
        ->and($resNoCharges['source_access']['missing_permissions'])->toBe(['charges.view'])
        ->and($resNoCharges)->not->toHaveKey('inputs')
        ->and($resNoCharges)->not->toHaveKey('value');

    $deniedLog = AiBusinessKnowledgeUsageLog::query()
        ->where('user_id', $noChargesSuperAdmin->id)
        ->where('rule_version_id', $version->id)
        ->latest('id')
        ->first();
    expect($deniedLog)->not->toBeNull()
        ->and($deniedLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_DENIED)
        ->and($deniedLog->result_value)->toBeNull();

    // 4. Fully authorized non-super-admin -> succeeds, then immediate DB revocation denies without refreshing $user
    $authorizedUser = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false);
    $authorizedUser->load('role');

    $okRes = $calculator->calculateRule($authorizedUser, $rule->id, null, [
        'date_from' => '2026-12-10',
        'date_to' => '2026-12-10',
    ]);
    expect($okRes['ok'])->toBeTrue()->and($okRes['value'])->toBe(70.0);

    Role::whereKey($authorizedUser->role_id)->update(['permissions' => json_encode([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
    ])]);

    $revokedRes = $calculator->calculateRule($authorizedUser, $rule->id, null, [
        'date_from' => '2026-12-10',
        'date_to' => '2026-12-10',
    ]);
    expect($revokedRes['ok'])->toBeFalse()
        ->and($revokedRes['permission_denied'])->toBeTrue()
        ->and($revokedRes['source_access']['missing_permissions'])->toBe(['charges.view']);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Non-Executable Versions, Historical Resolution (Correction A), Disallowed Runtime Filters
// ─────────────────────────────────────────────────────────────────────────────

it('refuses draft/pending/rejected/archived/expired versions, resolves historical approved versions by period, and rejects disallowed runtime filters', function () {
    $author = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ]);
    $approver = bk4MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ]);

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var BusinessKnowledgeCalculatorService $calculator */
    $calculator = app(BusinessKnowledgeCalculatorService::class);

    $cat = bk4SeedCatalog();
    // Seed March data (600 fish + 100 guano / 1000 charge) & July data (600 fish + 100 guano / 1000 charge)
    foreach (['2026-03-15', '2026-07-15'] as $d) {
        $c = Charge::create(['date' => $d, 'charge_category_id' => $cat['chargeCatProd']->id]);
        DetailCharge::create([
            'charge_id' => $c->id,
            'detail_charge_category_id' => $cat['detailChargeCat']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $cat['fishHgtFresh']->id,
            'weight' => 1000,
        ]);
        $p = Production::create(['date' => $d, 'production_category_id' => $cat['prodCat']->id, 'production_type' => 'intern']);
        DetailProduction::create([
            'production_id' => $p->id,
            'detail_production_category_id' => $cat['detailProdCat']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $cat['fishHgtFrozen']->id,
            'weight' => 600,
        ]);
        DetailProduction::create([
            'production_id' => $p->id,
            'detail_production_category_id' => $cat['detailProdCat']->id,
            'stockable_type' => 'GuanoType',
            'stockable_id' => $cat['guanoHgt']->id,
            'weight' => 100,
        ]);
    }

    // Non-executable states: draft, pending, rejected, archived
    $draftRule = $ruleService->createDraft($author, bk4HgtPayload(['code' => 'NON_EXEC_DRAFT_CALC']));
    expect($calculator->calculateRule($operator, $draftRule->id, null, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'])['ok'])->toBeFalse();

    $pendingRule = $ruleService->createDraft($author, bk4HgtPayload(['code' => 'NON_EXEC_PENDING_CALC']));
    $ruleService->submitForApproval($author, $pendingRule->versions->first());
    expect($calculator->calculateRule($operator, $pendingRule->id, null, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'])['ok'])->toBeFalse();

    $rejectedRule = $ruleService->createDraft($author, bk4HgtPayload(['code' => 'NON_EXEC_REJECTED_CALC']));
    $rejV1 = $rejectedRule->versions->first();
    $ruleService->submitForApproval($author, $rejV1);
    $ruleService->rejectVersion($approver, $rejV1, 'Bad formula');
    expect($calculator->calculateRule($operator, $rejectedRule->id, null, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'])['ok'])->toBeFalse();

    $archCreated = bk4CreateAndApproveRule($author, $approver, ['code' => 'NON_EXEC_ARCHIVED_CALC'], '2026-01-01');
    $ruleService->archiveRule($author, $archCreated['rule'], 'Retired');
    expect($calculator->calculateRule($operator, $archCreated['rule']->id, null, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'])['ok'])->toBeFalse();

    // Historical Period Resolution (Correction A):
    // v1 (2026-01-01..2026-05-31): FishType only (60%)
    // v2 (2026-06-01..null): FishType + GuanoType (70%)
    $histCreated = bk4CreateAndApproveRule($author, $approver, [
        'code' => 'HGT_HISTORICAL_CALC',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
            'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
        ],
        'variables' => [
            [
                'name' => 'hgt_frozen_production_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
            [
                'name' => 'hgt_charge_weight',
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
    ], '2026-01-01');
    $histRule = $histCreated['rule'];
    $v1 = $histCreated['version'];

    $v2Draft = $ruleService->branchNewDraftVersion($author, $histRule, $v1, [
        'formula_ast' => bk4HgtPayload()['formula_ast'],
        'variables' => bk4HgtPayload()['variables'],
    ], 'Include guano from June');
    $ruleService->submitForApproval($author, $v2Draft);
    $v2 = $ruleService->approveVersion($approver, $v2Draft, 'Activate v2 June 1', '2026-06-01');
    $v1->refresh();

    // March 2026 executes v1 (60%) with v1's immutable_hash
    $marchCalc = $calculator->calculateRule($operator, $histRule->id, null, [
        'date_from' => '2026-03-01',
        'date_to' => '2026-03-31',
    ]);
    expect($marchCalc['ok'])->toBeTrue()
        ->and($marchCalc['version_number'])->toBe(1)
        ->and($marchCalc['immutable_hash'])->toBe($v1->immutable_hash)
        ->and($marchCalc['value'])->toBe(60.0);

    // Explicit v2 for March 2026 is REFUSED
    $explicitV2InMarch = $calculator->calculateRule($operator, $histRule->id, null, [
        'date_from' => '2026-03-01',
        'date_to' => '2026-03-31',
    ], 2);
    expect($explicitV2InMarch['ok'])->toBeFalse()
        ->and($explicitV2InMarch['reason'])->toBe('version_not_effective_for_period');

    // Explicit v1 for July 2026 (expired window) is REFUSED
    $explicitV1InJuly = $calculator->calculateRule($operator, $histRule->id, null, [
        'date_from' => '2026-07-01',
        'date_to' => '2026-07-31',
    ], 1);
    expect($explicitV1InJuly['ok'])->toBeFalse()
        ->and($explicitV1InJuly['reason'])->toBe('version_not_effective_for_period');

    // July 2026 resolves v2 (70%)
    $julyCalc = $calculator->calculateRule($operator, $histRule->id, null, [
        'date_from' => '2026-07-01',
        'date_to' => '2026-07-31',
    ]);
    expect($julyCalc['ok'])->toBeTrue()
        ->and($julyCalc['version_number'])->toBe(2)
        ->and($julyCalc['immutable_hash'])->toBe($v2->immutable_hash)
        ->and($julyCalc['value'])->toBe(70.0);

    // Period spanning 2026-05-15..2026-06-15 detects conflict
    $spanningCalc = $calculator->calculateRule($operator, $histRule->id, null, [
        'date_from' => '2026-05-15',
        'date_to' => '2026-06-15',
    ]);
    expect($spanningCalc['ok'])->toBeFalse()
        ->and($spanningCalc['outcome'])->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_CONFLICT)
        ->and($spanningCalc['period_version_conflict'])->toBeTrue();

    // Disallowed runtime filters & unknown filter keys rejected
    $unknownFilter = $calculator->calculateRule($operator, $histRule->id, null, [
        'date_from' => '2026-07-01',
        'date_to' => '2026-07-31',
        'raw_sql_injection' => '1=1; DROP TABLE users;',
    ]);
    expect($unknownFilter['ok'])->toBeFalse()
        ->and($unknownFilter['status'])->toBe('validation_error');

    $disallowedFilter = $calculator->calculateRule($operator, $histRule->id, null, [
        'date_from' => '2026-07-01',
        'date_to' => '2026-07-31',
        'shipping_category_id' => 1,
    ]);
    expect($disallowedFilter['ok'])->toBeFalse()
        ->and($disallowedFilter['status'])->toBe('validation_error');
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. End-to-End Live DB Preview via HTTP API (`preview-period`)
// ─────────────────────────────────────────────────────────────────────────────

it('executes live DB preview via POST /api/ai/business-knowledge/versions/{version}/preview-period with strict per-source RBAC and usage logging', function () {
    $author = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, isActive: true, prefix: 'PreviewLiveAuthor');

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $rule = $ruleService->createDraft($author, bk4HgtPayload(['code' => 'PREVIEW_LIVE_DB_HGT']));
    $draftVersion = $rule->versions->firstOrFail();

    $cat = bk4SeedCatalog();
    $charge = Charge::create([
        'date' => '2026-12-18',
        'charge_category_id' => $cat['chargeCatProd']->id,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $cat['detailChargeCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFresh']->id,
        'weight' => 1000,
    ]);
    $prod = Production::create([
        'date' => '2026-12-18',
        'production_category_id' => $cat['prodCat']->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishHgtFrozen']->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $cat['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $cat['guanoHgt']->id,
        'weight' => 100,
    ]);

    // 1. Authorized tester gets live computed 70% preview on draft version
    Sanctum::actingAs($author);
    $res = $this->postJson("/api/ai/business-knowledge/versions/{$draftVersion->id}/preview-period", [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-27',
    ]);

    $res->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('value', 70)
        ->assertJsonPath('unit', '%')
        ->assertJsonPath('source_access.allowed', true)
        ->assertJsonPath('inputs.hgt_frozen_production_weight', 600)
        ->assertJsonPath('inputs.hgt_guano_production_weight', 100)
        ->assertJsonPath('inputs.hgt_charge_weight', 1000);

    expect($res->json())->not->toHaveKey('engine_pending');

    $previewLog = AiBusinessKnowledgeUsageLog::query()
        ->where('rule_version_id', $draftVersion->id)
        ->where('user_id', $author->id)
        ->where('channel', AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW)
        ->latest('id')
        ->first();
    expect($previewLog)->not->toBeNull()
        ->and($previewLog->action)->toBe(AiBusinessKnowledgeUsageLog::ACTION_TEST)
        ->and($previewLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS)
        ->and((float) $previewLog->result_value)->toBe(70.0);

    // 2. Super Admin missing charges.view gets 403 and zero computed inputs
    $partialSuperAdmin = bk4MakeUser([
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'production.view',
    ], isSuperAdmin: true, isActive: true, prefix: 'PreviewPartialSA');
    Sanctum::actingAs($partialSuperAdmin);

    $denied = $this->postJson("/api/ai/business-knowledge/versions/{$draftVersion->id}/preview-period", [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-27',
    ]);
    $denied->assertForbidden()
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('source_access.allowed', false);
    expect($denied->json())->not->toHaveKey('inputs');
});
