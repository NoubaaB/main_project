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
use App\Observers\ModelChangeObserver;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeDomainAggregator;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeHgtReconciliationService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSearchService;
use App\Services\Ai\BusinessKnowledge\RuleAstValidator;
use App\Services\Ai\BusinessKnowledge\SafeFormulaEvaluator;
use App\Services\Ai\Tools\CalculateBusinessRuleTool;
use App\Services\Ai\Tools\SearchBusinessKnowledgeTool;
use Database\Seeders\BusinessKnowledgeHgtPilotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
});

afterEach(function () {
    DB::disableQueryLog();
    ModelChangeObserver::resetMutes();
});

/**
 * @param array<int, string> $permissions
 */
function bk7RegMakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true, string $prefix = 'BK7'): User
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
 * Seed isolated multi-batch Stage 7 fixture dataset:
 * - Batch 1 (Pure-HGT): fresh Entier charge (is_production=1, 1000 kg) linked via productions.charge_id
 *   to a pure-HGT production (600 kg HGT fish + 100 kg Guano Entier) => v2 yield = 70.00%.
 * - Batch 2 (Mixed-HGT): fresh Entier charge (is_production=1, 500 kg) linked via productions.charge_id
 *   to a mixed production (200 kg HGT fish + 150 kg Entier fish + 50 kg Guano Entier) => excluded from v2.
 * - Batch 3 (Congele non-prod): frozen HGT charge (is_production=0, 400 kg) => excluded from v1 & v2.
 * - Soft-deleted DetailProduction (999 kg HGT fish) => excluded from v1 & v2.
 *
 * @return array<string, mixed>
 */
function bk7RegSeedStage7MultiBatchDataset(string $date = '2026-10-15'): array
{
    $uid = strtoupper(uniqid());
    $family = FishFamily::create([
        'name_fr' => 'Pélagique S7 ' . $uid,
        'name_en' => 'Pelagic S7 ' . $uid,
        'name_es' => 'Pelágico S7 ' . $uid,
    ]);

    $procHgt = FishProcessType::withTrashed()->firstOrCreate(['name' => 'HGT']);
    $procEntier = FishProcessType::withTrashed()->firstOrCreate(['name' => 'ENTIER']);

    $fishFreshEntier = FishType::create([
        'name_fr' => 'Sardine Fraîche Entière ' . $uid,
        'name_en' => 'Fresh Whole Sardine ' . $uid,
        'name_es' => 'Sardina Fresca Entera ' . $uid,
        'name_in_invoice' => 'SARDINE_F_ENTIER_' . $uid,
        'type' => 'fresh',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procEntier->id,
    ]);

    $fishFrozenHgt = FishType::create([
        'name_fr' => 'Sardine Congelée HGT ' . $uid,
        'name_en' => 'Frozen HGT Sardine ' . $uid,
        'name_es' => 'Sardina Congelada HGT ' . $uid,
        'name_in_invoice' => 'SARDINE_Z_HGT_' . $uid,
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procHgt->id,
    ]);

    $fishFrozenEntier = FishType::create([
        'name_fr' => 'Sardine Congelée Entière ' . $uid,
        'name_en' => 'Frozen Whole Sardine ' . $uid,
        'name_es' => 'Sardina Congelada Entera ' . $uid,
        'name_in_invoice' => 'SARDINE_Z_ENTIER_' . $uid,
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procEntier->id,
    ]);

    $guanoEntier = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => 'Guano Entier'],
        [
            'name_fr' => 'Guano Entier',
            'name_es' => 'Guano Entero ' . $uid,
            'name_in_invoice' => 'GUANO_ENTIER_' . $uid,
        ]
    );

    $chargeCatProd = ChargeCategory::create(['name' => 'Réception Usine S7 ' . $uid, 'is_production' => true]);
    $detailChargeCatProd = DetailChargeCategory::create(['name' => 'Poisson S7 ' . $uid, 'charge_category_id' => $chargeCatProd->id]);

    $chargeCatCongele = ChargeCategory::create(['name' => 'Congelé Hors Prod S7 ' . $uid, 'is_production' => false]);
    $detailChargeCatCongele = DetailChargeCategory::create(['name' => 'Congelé S7 ' . $uid, 'charge_category_id' => $chargeCatCongele->id]);

    $prodCat = ProductionCategory::create(['name' => 'Production S7 ' . $uid]);
    $detailProdCat = DetailProductionCategory::create(['name' => 'Ligne S7 ' . $uid, 'production_category_id' => $prodCat->id, 'warehouse_operation' => 'stock_in']);

    // Batch 1: Pure-HGT batch (1000 kg fresh Entier charge -> 600 kg HGT fish + 100 kg Guano Entier)
    $pureCharge = Charge::create(['date' => $date, 'charge_category_id' => $chargeCatProd->id]);
    DetailCharge::create([
        'charge_id' => $pureCharge->id,
        'detail_charge_category_id' => $detailChargeCatProd->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFreshEntier->id,
        'weight' => 1000,
    ]);

    $pureProd = Production::create([
        'date' => $date,
        'charge_id' => $pureCharge->id,
        'production_category_id' => $prodCat->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $pureProd->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFrozenHgt->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $pureProd->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoEntier->id,
        'weight' => 100,
    ]);

    // Batch 2: Mixed batch (500 kg fresh Entier charge -> 200 kg HGT fish + 150 kg Entier fish + 50 kg Guano Entier)
    $mixedCharge = Charge::create(['date' => $date, 'charge_category_id' => $chargeCatProd->id]);
    DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $detailChargeCatProd->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFreshEntier->id,
        'weight' => 500,
    ]);

    $mixedProd = Production::create([
        'date' => $date,
        'charge_id' => $mixedCharge->id,
        'production_category_id' => $prodCat->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFrozenHgt->id,
        'weight' => 200,
    ]);
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFrozenEntier->id,
        'weight' => 150,
    ]);
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoEntier->id,
        'weight' => 50,
    ]);

    // Batch 3: Congelé is_production=0 HGT charge (400 kg) -> excluded from both v1 & v2
    $congeleCharge = Charge::create(['date' => $date, 'charge_category_id' => $chargeCatCongele->id]);
    DetailCharge::create([
        'charge_id' => $congeleCharge->id,
        'detail_charge_category_id' => $detailChargeCatCongele->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFrozenHgt->id,
        'weight' => 400,
    ]);

    // Soft-deleted DetailProduction row (999 kg) -> excluded from both v1 & v2
    $deletedProdLine = DetailProduction::create([
        'production_id' => $pureProd->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFrozenHgt->id,
        'weight' => 999,
    ]);
    $deletedProdLine->delete();

    return compact(
        'pureCharge',
        'pureProd',
        'mixedCharge',
        'mixedProd',
        'congeleCharge',
        'guanoEntier',
        'fishFreshEntier',
        'fishFrozenHgt',
        'chargeCatCongele',
        'detailChargeCatCongele',
        'prodCat',
        'detailProdCat'
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. HGT Revision Draft v2 Lifecycle & History Preservation
// ─────────────────────────────────────────────────────────────────────────────

it('preserves Draft v1 unchanged while branching Draft v2 idempotently and keeps both non-executable until independent approval', function () {
    $author = bk7RegMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
    ], prefix: 'S7Author');
    $approver = bk7RegMakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE], prefix: 'S7Approver');
    $operator = bk7RegMakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], prefix: 'S7Operator');

    $seeder = new BusinessKnowledgeHgtPilotSeeder();
    $rule = $seeder->seedDraft($author);
    $v1Before = $rule->versions()->where('version_number', 1)->firstOrFail();
    $v1VarsBefore = $v1Before->variables;

    $v2 = $seeder->seedRevisedDraftV2($author);

    // Calling seedRevisedDraftV2 again is strictly idempotent
    $v2Second = $seeder->seedRevisedDraftV2($author);
    expect($v2Second->id)->toBe($v2->id)
        ->and(AiBusinessRuleVersion::where('rule_id', $rule->id)->count())->toBe(2);

    $v1After = $v1Before->fresh();
    expect($v1After->version_number)->toBe(1)
        ->and($v1After->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v1After->variables)->toBe($v1VarsBefore)
        ->and($v2->version_number)->toBe(2)
        ->and($v2->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v2->supersedes_version_id)->toBe($v1After->id)
        ->and(trim((string) $v2->change_reason))->not->toBe('')
        ->and($rule->fresh()->active_version_id)->toBeNull();

    // Verify v2 operational filters are present
    $v2VarsJson = json_encode($v2->variables);
    expect($v2VarsJson)->toContain('production_only_hgt_fish')
        ->and($v2VarsJson)->toContain('Guano Entier')
        ->and($v2VarsJson)->toContain('linked_to_pure_hgt_production');

    // Neither Draft v1 nor Draft v2 is executable before separate submission & approval
    /** @var SearchBusinessKnowledgeTool $searchTool */
    $searchTool = app(SearchBusinessKnowledgeTool::class);
    /** @var CalculateBusinessRuleTool $calcTool */
    $calcTool = app(CalculateBusinessRuleTool::class);

    expect($searchTool->execute($operator, ['query' => 'pure HGT yield'])['methodology_defined'])->toBeFalse()
        ->and($calcTool->execute($operator, ['rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE, 'version_number' => 1, 'filters' => ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']])['ok'])->toBeFalse()
        ->and($calcTool->execute($operator, ['rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE, 'version_number' => 2, 'filters' => ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']])['ok'])->toBeFalse();

    // Submit & approve v2 separately -> becomes active
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $submittedV2 = $ruleService->submitForApproval($author, $v2);
    $activeV2 = $ruleService->approveVersion($approver, $submittedV2, 'Owner approved Stage 7 v2', '2026-10-01');

    expect($activeV2->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($rule->fresh()->active_version_id)->toBe($activeV2->id)
        ->and($v1After->fresh()->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Pure-HGT vs Mixed-HGT Isolation & Side-by-Side Reconciliation
// ─────────────────────────────────────────────────────────────────────────────

it('reconciles Old Draft v1 vs Revised Draft v2 side-by-side with zero delta, isolates pure-HGT batch, and executes ai:reconcile-hgt read-only', function () {
    bk7RegSeedStage7MultiBatchDataset('2026-10-15');

    $snapshotCounts = fn (): array => [
        'productions' => DB::table('productions')->count(),
        'detail_productions' => DB::table('detail_productions')->count(),
        'charges' => DB::table('charges')->count(),
        'detail_charges' => DB::table('detail_charges')->count(),
        'ai_business_rules' => DB::table('ai_business_rules')->count(),
        'ai_business_rule_versions' => DB::table('ai_business_rule_versions')->count(),
        'ai_business_knowledge_usage_logs' => DB::table('ai_business_knowledge_usage_logs')->count(),
    ];
    $before = $snapshotCounts();

    /** @var BusinessKnowledgeHgtReconciliationService $reconciler */
    $reconciler = app(BusinessKnowledgeHgtReconciliationService::class);
    $report = $reconciler->reconcile('2026-10-01', '2026-10-31');

    // Old Draft v1: denominator = 0 (since only fresh Entier charges exist & Congele is_production=0) -> cannot_calculate, delta=0
    expect($report['ok'])->toBeTrue()
        ->and($report['read_only'])->toBeTrue()
        ->and($report['engine']['status'])->toBe('cannot_calculate')
        ->and($report['engine']['inputs']['hgt_charge_weight'])->toBe(0.0)
        ->and($report['engine']['inputs']['hgt_fish_production_weight'])->toBe(800.0) // 600 pure + 200 mixed
        ->and($report['reconciliation']['matched'])->toBeTrue()
        ->and($report['reconciliation']['reconciliation_delta'])->toBe(0.0);

    // Revised Draft v2: strictly isolates Pure-HGT batch (600 + 100 / 1000 = 70%), excludes Mixed batch & Congele & soft-deleted
    $v2 = $report['revised_v2'];
    expect($v2['ok'])->toBeTrue()
        ->and($v2['fixtures']['summary']['passed'])->toBe(5)
        ->and($v2['fixtures']['summary']['total'])->toBe(5)
        ->and($v2['engine']['status'])->toBe('ok')
        ->and($v2['engine']['value'])->toBe(70.0)
        ->and($v2['engine']['inputs'])->toBe([
            'hgt_fish_production_weight' => 600.0,
            'hgt_guano_production_weight' => 100.0,
            'hgt_charge_weight' => 1000.0,
        ])
        ->and($v2['fish_only_ratio']['value'])->toBe(60.0)
        ->and($v2['reconciliation']['matched'])->toBeTrue()
        ->and($v2['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['comparison']['both_reconciled'])->toBeTrue();

    // Artisan CLI read-only verification
    $exitCode = Artisan::call('ai:reconcile-hgt', [
        '--from' => '2026-10-01',
        '--to' => '2026-10-31',
        '--json' => true,
    ]);
    $cliReport = json_decode(Artisan::output(), true);
    expect($exitCode)->toBe(0)
        ->and($cliReport['ok'])->toBeTrue()
        ->and($cliReport['comparison']['both_reconciled'])->toBeTrue()
        ->and($cliReport['revised_v2']['engine']['value'])->toBe(70);

    expect($snapshotCounts())->toBe($before);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Stage 7 End-to-End Regressions (a)–(h)
// ─────────────────────────────────────────────────────────────────────────────

it('enforces Stage 7 RBAC (a, b), non-executable lifecycle states (c), silent-conflict prevention (d), and no-invented-methodology fallback (e)', function () {
    $author = bk7RegMakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE, BusinessKnowledgePermissionGuard::PERM_EDIT, BusinessKnowledgePermissionGuard::PERM_ARCHIVE], prefix: 'S7RegAuthor');
    $approver = bk7RegMakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE], prefix: 'S7RegApprover');
    bk7RegSeedStage7MultiBatchDataset('2026-10-15');

    $seeder = new BusinessKnowledgeHgtPilotSeeder();
    $v2Draft = $seeder->seedRevisedDraftV2($author);
    $rule = $v2Draft->rule;

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var BusinessKnowledgeCalculatorService $calculator */
    $calculator = app(BusinessKnowledgeCalculatorService::class);
    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);
    /** @var SearchBusinessKnowledgeTool $searchTool */
    $searchTool = app(SearchBusinessKnowledgeTool::class);

    // (c) Non-executable lifecycle states: draft, pending, rejected, archived, expired
    // 1. Draft
    $fullOperator = bk7RegMakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], prefix: 'S7FullOp');

    expect($calculator->calculateRule($fullOperator, $rule->id, null, ['date_from' => '2026-10-01', 'date_to' => '2026-10-31'], 2)['ok'])->toBeFalse();

    // 2. Pending
    $pendingV2 = $ruleService->submitForApproval($author, $v2Draft);
    expect($calculator->calculateRule($fullOperator, $rule->id, null, ['date_from' => '2026-10-01', 'date_to' => '2026-10-31'], 2)['ok'])->toBeFalse();

    // 3. Rejected
    $rejectedV2 = $ruleService->rejectVersion($approver, $pendingV2, 'Test rejected state');
    expect($calculator->calculateRule($fullOperator, $rule->id, null, ['date_from' => '2026-10-01', 'date_to' => '2026-10-31'], 2)['ok'])->toBeFalse();

    // Re-submit & approve v2 effective 2026-10-01
    $ruleService->updateDraft($author, $rejectedV2, ['change_reason' => 'Resubmitting']);
    $pendingV2Again = $ruleService->submitForApproval($author, $rejectedV2);
    $activeV2 = $ruleService->approveVersion($approver, $pendingV2Again, 'Approved v2', '2026-10-01');

    // (a) No production permission = no weights (even for Super Admin)
    $noProdSuperAdmin = bk7RegMakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'charges.view',
    ], isSuperAdmin: true, prefix: 'NoProdSA');
    $noProdRes = $calculator->calculateRule($noProdSuperAdmin, $rule->id, null, [
        'date_from' => '2026-10-01',
        'date_to' => '2026-10-31',
    ]);
    expect($noProdRes['ok'])->toBeFalse()
        ->and($noProdRes['permission_denied'])->toBeTrue()
        ->and($noProdRes['source_access']['missing_permissions'])->toContain('production.view')
        ->and($noProdRes)->not->toHaveKey('inputs');

    // (b) Production without charges permission = no yield (zero Super Admin bypass)
    $noChargesSuperAdmin = bk7RegMakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
    ], isSuperAdmin: true, prefix: 'NoChargesSA');
    $noChargesRes = $calculator->calculateRule($noChargesSuperAdmin, $rule->id, null, [
        'date_from' => '2026-10-01',
        'date_to' => '2026-10-31',
    ]);
    expect($noChargesRes['ok'])->toBeFalse()
        ->and($noChargesRes['permission_denied'])->toBeTrue()
        ->and($noChargesRes['source_access']['missing_permissions'])->toBe(['charges.view'])
        ->and($noChargesRes)->not->toHaveKey('inputs')
        ->and($noChargesRes)->not->toHaveKey('value');

    // (c continued) Expired & Archived versions
    // Branch v3 effective 2026-11-01 -> v2 gets effective_to = 2026-10-31 (expired for November)
    $v3Draft = $ruleService->branchNewDraftVersion($author, $rule->fresh(), $activeV2, [], 'V3 Nov');
    $ruleService->submitForApproval($author, $v3Draft);
    $activeV3 = $ruleService->approveVersion($approver, $v3Draft, 'Approved v3', '2026-11-01');
    expect($calculator->calculateRule($fullOperator, $rule->id, null, ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'], 2)['ok'])->toBeFalse();

    // (d) Spanning period conflict never silently picks one
    $spanConflict = $calculator->calculateRule($fullOperator, $rule->id, null, [
        'date_from' => '2026-10-15',
        'date_to' => '2026-11-15',
    ]);
    expect($spanConflict['ok'])->toBeFalse()
        ->and($spanConflict['outcome'])->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_CONFLICT)
        ->and($spanConflict['period_version_conflict'])->toBeTrue();

    // Conflicting active rules with equal specificity never tie-break silently
    $conflictPayload = BusinessKnowledgeHgtPilotSeeder::definition();
    $conflictRule = $ruleService->createDraft($author, array_merge($conflictPayload, [
        'code' => 'CONFLICT_ALT_HGT',
        'aliases' => [['locale' => 'en', 'alias' => 'pure HGT yield', 'is_primary' => false]],
    ]));
    $cDraft = $ruleService->submitForApproval($author, $conflictRule->versions->first());
    $ruleService->approveVersion($approver, $cDraft, 'Active tie', '2026-11-01');

    $conflictSearch = $searchService->search('pure HGT yield', asOfDate: '2026-11-15');
    expect($conflictSearch['conflict_detected'])->toBeTrue()
        ->and($conflictSearch['selected_rule'])->toBeNull()
        ->and($conflictSearch['conflicting_rules'])->toHaveCount(2);

    // Archive rule -> never executable
    $ruleService->archiveRule($author, $rule->fresh(), 'Archive check');
    expect($calculator->calculateRule($fullOperator, $rule->id, null, ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])['ok'])->toBeFalse();

    // (e) No rule = no invented official formula
    $noRuleSearch = $searchTool->execute($fullOperator, ['query' => 'nonexistent_kpi_xyz_999']);
    expect($noRuleSearch['methodology_defined'])->toBeFalse()
        ->and($noRuleSearch['selected_rule'])->toBeNull()
        ->and($noRuleSearch['guidance'])->toBe('methodology_undefined_never_invent');

    $noRuleCalc = $calculator->calculateRule($fullOperator, null, 'NONEXISTENT_RULE_CODE', [
        'date_from' => '2026-10-01',
        'date_to' => '2026-10-31',
    ]);
    expect($noRuleCalc['ok'])->toBeFalse()
        ->and($noRuleCalc['status'])->toBe('not_found');
});

it('rejects injection, unregistered fields, SQL, eval, and invalid boolean filters cleanly (f), verifies 6-file i18n parity + Arabic/Darija aliases (g), and meets performance bounds (h)', function () {
    /** @var RuleAstValidator $validator */
    $validator = app(RuleAstValidator::class);
    /** @var BusinessKnowledgeDomainAggregator $aggregator */
    $aggregator = app(BusinessKnowledgeDomainAggregator::class);

    // (f) Injection, unregistered fields, SQL, eval, and bad boolean filters rejected
    $baseDef = BusinessKnowledgeHgtPilotSeeder::revisedDefinitionV2();

    // SQL injection in boolean filter value
    $badSqlFilter = $baseDef;
    $badSqlFilter['variables'][0]['filters'][2] = [
        'field' => 'production_only_hgt_fish',
        'op' => '=',
        'value' => 'DROP TABLE users',
    ];
    expect($validator->validate($badSqlFilter)['valid'])->toBeFalse();

    // Unregistered field
    $badField = $baseDef;
    $badField['variables'][0]['filters'][] = ['field' => 'secret_column', 'op' => '=', 'value' => '1'];
    expect($validator->validate($badField)['valid'])->toBeFalse();

    // Eval & SQL AST node
    $badEval = $baseDef;
    $badEval['formula_ast'] = ['type' => 'constant', 'value' => 1, 'eval' => 'eval("1+1")'];
    expect($validator->validate($badEval)['valid'])->toBeFalse();

    $badSqlAst = $baseDef;
    $badSqlAst['formula_ast'] = 'SELECT SUM(weight) FROM detail_productions';
    expect($validator->validate($badSqlAst)['valid'])->toBeFalse();

    // Invalid non-SQL boolean string passed to aggregator directly -> clean validation_error without SQL error
    $badBoolVersion = new AiBusinessRuleVersion([
        'variables' => [[
            'name' => 'bad_bool_var',
            'source_key' => 'production_details',
            'aggregate' => 'SUM',
            'field' => 'weight',
            'filters' => [
                ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => 'not_a_boolean'],
            ],
        ]],
    ]);
    $aggBadBool = $aggregator->aggregateVersionVariables($badBoolVersion, ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']);
    expect($aggBadBool['ok'])->toBeFalse()
        ->and($aggBadBool['status'])->toBe('validation_error');

    // (g) Full 6-file i18n key parity for all ai_* / ai_bk_* / perm_*business_knowledge* keys
    $localeFiles = [
        base_path('resources/js/locales/en/app.json'),
        base_path('resources/js/locales/fr/app.json'),
        base_path('resources/js/locales/es/app.json'),
        base_path('locals/en.json'),
        base_path('locals/fr.json'),
        base_path('locals/es.json'),
    ];
    $isRelevantKey = static fn (string $k): bool => str_starts_with($k, 'ai_')
        || (str_starts_with($k, 'perm_') && str_contains($k, 'business_knowledge'));

    $loadedKeys = [];
    foreach ($localeFiles as $idx => $path) {
        expect(file_exists($path))->toBeTrue("Missing locale file: {$path}");
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $relevant = array_values(array_filter(array_keys($decoded), $isRelevantKey));
        sort($relevant);
        $loadedKeys[$idx] = ['keys' => $relevant, 'data' => $decoded];

        foreach ($relevant as $k) {
            expect(is_string($decoded[$k]))->toBeTrue("Non-string translation for {$k} in {$path}")
                ->and(trim($decoded[$k]))->not->toBe('', "Empty translation for {$k} in {$path}");
        }
    }
    $baselineKeys = $loadedKeys[0]['keys'];
    expect(count($baselineKeys))->toBeGreaterThan(100);
    for ($i = 1; $i < count($localeFiles); $i++) {
        expect($loadedKeys[$i]['keys'])->toBe($baselineKeys, "Locale key parity mismatch in {$localeFiles[$i]}");
    }

    // Seed & approve v2 to test Arabic/Darija alias resolution + performance bounds (h)
    $author = bk7RegMakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE, BusinessKnowledgePermissionGuard::PERM_EDIT], prefix: 'S7PerfAuthor');
    $approver = bk7RegMakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE], prefix: 'S7PerfApprover');
    $operator = bk7RegMakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], prefix: 'S7PerfOp');

    bk7RegSeedStage7MultiBatchDataset('2026-10-15');

    $seeder = new BusinessKnowledgeHgtPilotSeeder();
    $v2Draft = $seeder->seedRevisedDraftV2($author);
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $pending = $ruleService->submitForApproval($author, $v2Draft);
    $ruleService->approveVersion($approver, $pending, 'Approve v2 for perf & AR/Darija', '2026-10-01');

    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);
    /** @var BusinessKnowledgeCalculatorService $calculator */
    $calculator = app(BusinessKnowledgeCalculatorService::class);

    // Arabic (with tashkeel/alef normalization) & Darija v2 aliases resolve cleanly
    $arSearch = $searchService->search('مَرْدُودِيَّة HGT الصافية', asOfDate: '2026-10-15');
    expect($arSearch['methodology_defined'])->toBeTrue()
        ->and($arSearch['selected_rule']['code'])->toBe(BusinessKnowledgeHgtPilotSeeder::RULE_CODE)
        ->and($arSearch['selected_rule']['version_number'])->toBe(2);

    $darijaSearch = $searchService->search('rendement HGT safi', asOfDate: '2026-10-15');
    expect($darijaSearch['methodology_defined'])->toBeTrue()
        ->and($darijaSearch['selected_rule']['code'])->toBe(BusinessKnowledgeHgtPilotSeeder::RULE_CODE)
        ->and($darijaSearch['selected_rule']['version_number'])->toBe(2);

    // (h) Performance bounds: bounded SQL query count (<= 25) and < 1000 ms execution time
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);

    $searchPerf = $searchService->search('pure HGT yield', periodStart: '2026-10-01', periodEnd: '2026-10-31', user: $operator);
    $calcPerf = $calculator->calculateRule($operator, null, BusinessKnowledgeHgtPilotSeeder::RULE_CODE, [
        'date_from' => '2026-10-01',
        'date_to' => '2026-10-31',
    ]);

    $elapsedMs = (microtime(true) - $t0) * 1000.0;
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($searchPerf['methodology_defined'])->toBeTrue()
        ->and($calcPerf['ok'])->toBeTrue()
        ->and($calcPerf['value'])->toBe(70.0)
        ->and($queryCount)->toBeLessThanOrEqual(25)
        ->and($elapsedMs)->toBeLessThan(1000.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. HGT Revision Draft v3 Lifecycle & 3-Way (v1 vs v2 vs v3) Reconciliation
// ─────────────────────────────────────────────────────────────────────────────

it('preserves Draft v1 & v2 while seeding Draft v3 idempotently, passes 5 fixtures, excludes unlinked and is_production=0 pure-HGT batches in v3, and reconciles v1/v2/v3 with zero delta', function () {
    $author = bk7RegMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_TEST,
    ], prefix: 'S7V3Author');
    $approver = bk7RegMakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE], prefix: 'S7V3Approver');
    $operator = bk7RegMakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], prefix: 'S7V3Operator');

    $seeder = new BusinessKnowledgeHgtPilotSeeder();
    $v2Before = $seeder->seedRevisedDraftV2($author);
    $rule = $v2Before->rule;
    $v1Before = $rule->versions()->where('version_number', 1)->firstOrFail();
    $v1VarsBefore = $v1Before->variables;
    $v2VarsBefore = $v2Before->variables;

    // 1. seedRevisedDraftV3() leaves v1 and v2 intact, creates v3 in draft status (supersedes_version_id -> v2->id), idempotent
    $v3 = $seeder->seedRevisedDraftV3($author);
    $v3Repeat = $seeder->seedRevisedDraftV3($author);

    expect($v3Repeat->id)->toBe($v3->id)
        ->and(AiBusinessRuleVersion::where('rule_id', $rule->id)->count())->toBe(3);

    $v1After = $v1Before->fresh();
    $v2After = $v2Before->fresh();

    expect($v1After->version_number)->toBe(1)
        ->and($v1After->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v1After->variables)->toBe($v1VarsBefore)
        ->and($v2After->version_number)->toBe(2)
        ->and($v2After->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v2After->variables)->toBe($v2VarsBefore)
        ->and($v3->version_number)->toBe(3)
        ->and($v3->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v3->supersedes_version_id)->toBe($v2After->id)
        ->and(trim((string) $v3->change_reason))->not->toBe('')
        ->and($rule->fresh()->active_version_id)->toBeNull();

    // Verify v3 includes production_linked_to_eligible_hgt_charge = true on BOTH numerator variables
    $v3VarsByName = collect($v3->variables)->keyBy('name');
    expect($v3VarsByName['hgt_fish_production_weight']['filters'])->toContain([
        'field' => 'production_linked_to_eligible_hgt_charge',
        'op' => '=',
        'value' => true,
    ])->and($v3VarsByName['hgt_guano_production_weight']['filters'])->toContain([
        'field' => 'production_linked_to_eligible_hgt_charge',
        'op' => '=',
        'value' => true,
    ]);

    // All 5 isolated fixtures pass on Draft v3
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var SafeFormulaEvaluator $evaluator */
    $evaluator = app(SafeFormulaEvaluator::class);
    $fixtureRun = $evaluator->runFixtures($v3);
    expect($fixtureRun['summary']['total'])->toBe(5)
        ->and($fixtureRun['summary']['passed'])->toBe(5)
        ->and($fixtureRun['summary']['all_passed'])->toBeTrue();

    // Non-executable until independent approval
    /** @var SearchBusinessKnowledgeTool $searchTool */
    $searchTool = app(SearchBusinessKnowledgeTool::class);
    /** @var CalculateBusinessRuleTool $calcTool */
    $calcTool = app(CalculateBusinessRuleTool::class);

    expect($searchTool->execute($operator, ['query' => 'linked eligible charge HGT yield'])['methodology_defined'])->toBeFalse()
        ->and($calcTool->execute($operator, [
            'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
            'version_number' => 3,
            'filters' => ['date_from' => '2026-10-01', 'date_to' => '2026-10-31'],
        ])['ok'])->toBeFalse();

    // 2. Multi-batch dataset + unlinked (charge_id = NULL) & is_production = 0 linked pure-HGT productions
    $fx = bk7RegSeedStage7MultiBatchDataset('2026-10-15');

    // Batch 4: Unlinked pure-HGT production (charge_id = NULL) -> 250 kg HGT fish + 50 kg Guano Entier
    $unlinkedPureProd = Production::create([
        'date' => '2026-10-15',
        'charge_id' => null,
        'production_category_id' => $fx['prodCat']->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $unlinkedPureProd->id,
        'detail_production_category_id' => $fx['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fx['fishFrozenHgt']->id,
        'weight' => 250,
    ]);
    DetailProduction::create([
        'production_id' => $unlinkedPureProd->id,
        'detail_production_category_id' => $fx['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $fx['guanoEntier']->id,
        'weight' => 50,
    ]);

    // Batch 5: Pure-HGT production linked to is_production = 0 fresh Entier charge (300 kg) -> 150 kg HGT fish + 40 kg Guano Entier
    $nonProdFreshCharge = Charge::create([
        'date' => '2026-10-15',
        'charge_category_id' => $fx['chargeCatCongele']->id, // is_production = false
    ]);
    DetailCharge::create([
        'charge_id' => $nonProdFreshCharge->id,
        'detail_charge_category_id' => $fx['detailChargeCatCongele']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fx['fishFreshEntier']->id,
        'weight' => 300,
    ]);
    $nonProdLinkedPureProd = Production::create([
        'date' => '2026-10-15',
        'charge_id' => $nonProdFreshCharge->id,
        'production_category_id' => $fx['prodCat']->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $nonProdLinkedPureProd->id,
        'detail_production_category_id' => $fx['detailProdCat']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fx['fishFrozenHgt']->id,
        'weight' => 150,
    ]);
    DetailProduction::create([
        'production_id' => $nonProdLinkedPureProd->id,
        'detail_production_category_id' => $fx['detailProdCat']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $fx['guanoEntier']->id,
        'weight' => 40,
    ]);

    $snapshotCounts = fn (): array => [
        'productions' => DB::table('productions')->count(),
        'detail_productions' => DB::table('detail_productions')->count(),
        'charges' => DB::table('charges')->count(),
        'detail_charges' => DB::table('detail_charges')->count(),
        'ai_business_rules' => DB::table('ai_business_rules')->count(),
        'ai_business_rule_versions' => DB::table('ai_business_rule_versions')->count(),
        'ai_business_knowledge_usage_logs' => DB::table('ai_business_knowledge_usage_logs')->count(),
    ];
    $beforeCounts = $snapshotCounts();

    /** @var BusinessKnowledgeHgtReconciliationService $reconciler */
    $reconciler = app(BusinessKnowledgeHgtReconciliationService::class);
    $report = $reconciler->reconcile('2026-10-01', '2026-10-31');

    expect($snapshotCounts())->toBe($beforeCounts);

    // v1: denominator 0 -> cannot_calculate, delta 0.0
    expect($report['ok'])->toBeTrue()
        ->and($report['read_only'])->toBeTrue()
        ->and($report['engine']['status'])->toBe('cannot_calculate')
        ->and($report['reconciliation']['matched'])->toBeTrue()
        ->and($report['reconciliation']['reconciliation_delta'])->toBe(0.0);

    // v2: includes Batch 1 (600+100) + Batch 4 unlinked (250+50) + Batch 5 is_production=0 linked (150+40) = 1000 + 190 / 1000 = 119.0%
    $repV2 = $report['revised_v2'];
    expect($repV2['ok'])->toBeTrue()
        ->and($repV2['engine']['status'])->toBe('ok')
        ->and($repV2['engine']['inputs'])->toBe([
            'hgt_fish_production_weight' => 1000.0,
            'hgt_guano_production_weight' => 190.0,
            'hgt_charge_weight' => 1000.0,
        ])
        ->and($repV2['engine']['value'])->toBe(119.0)
        ->and($repV2['fish_only_ratio']['value'])->toBe(100.0)
        ->and($repV2['reconciliation']['matched'])->toBeTrue()
        ->and($repV2['reconciliation']['reconciliation_delta'])->toBe(0.0);

    // v3: strictly excludes Batch 4 (charge_id=NULL) & Batch 5 (is_production=0) -> Batch 1 only (600+100 / 1000 = 70.0%)
    $repV3 = $report['revised_v3'];
    expect($repV3['ok'])->toBeTrue()
        ->and($repV3['fixtures']['summary']['passed'])->toBe(5)
        ->and($repV3['fixtures']['summary']['total'])->toBe(5)
        ->and($repV3['engine']['status'])->toBe('ok')
        ->and($repV3['engine']['inputs'])->toBe([
            'hgt_fish_production_weight' => 600.0,
            'hgt_guano_production_weight' => 100.0,
            'hgt_charge_weight' => 1000.0,
        ])
        ->and($repV3['engine']['value'])->toBe(70.0)
        ->and($repV3['fish_only_ratio']['value'])->toBe(60.0)
        ->and($repV3['reconciliation']['matched'])->toBeTrue()
        ->and($repV3['reconciliation']['reconciliation_delta'])->toBe(0.0);

    expect($report['comparison']['all_reconciled'])->toBeTrue()
        ->and($report['comparison']['v1']['reconciliation_delta'])->toBe(0.0)
        ->and($report['comparison']['v2']['reconciliation_delta'])->toBe(0.0)
        ->and($report['comparison']['v3']['reconciliation_delta'])->toBe(0.0)
        ->and($report['comparison']['deltas_v3_vs_v2'])->toBe([
            'hgt_fish_production_weight' => -400.0,
            'hgt_guano_production_weight' => -90.0,
            'hgt_charge_weight' => 0.0,
            'yield_percent' => -49.0,
            'fish_only_ratio_percent' => -40.0,
        ]);

    // Independent approval activates Draft v3 and enables official calculate_business_rule at 70.0%
    $submittedV3 = $ruleService->submitForApproval($author, $v3);
    $activeV3 = $ruleService->approveVersion($approver, $submittedV3, 'Owner approved Stage 7 v3', '2026-10-01');
    expect($activeV3->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($rule->fresh()->active_version_id)->toBe($activeV3->id);

    $searchV3 = $searchTool->execute($operator, [
        'query' => 'linked eligible charge HGT yield',
        'as_of_date' => '2026-10-15',
    ]);
    $calcV3 = $calcTool->execute($operator, [
        'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
        'version_number' => 3,
        'filters' => ['date_from' => '2026-10-01', 'date_to' => '2026-10-31'],
    ]);

    expect($searchV3['methodology_defined'])->toBeTrue()
        ->and($searchV3['selected_rule']['version_number'])->toBe(3)
        ->and($calcV3['ok'])->toBeTrue()
        ->and($calcV3['version_number'])->toBe(3)
        ->and($calcV3['value'])->toBe(70.0);

    // Note: reconcile() itself was read-only before approval; verify no extra DB mutations happened during reconcile()
    // (only approveVersion + calcTool usage log occurred after $beforeCounts snapshot)
    expect($beforeCounts['productions'])->toBe(DB::table('productions')->count())
        ->and($beforeCounts['charges'])->toBe(DB::table('charges')->count());
});
