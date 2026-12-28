<?php

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;
use App\Models\AiToolCall;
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
use App\Services\Ai\Agent\AiAgentOrchestrator;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeHgtReconciliationService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use App\Services\Ai\BusinessKnowledge\SafeFormulaEvaluator;
use App\Services\Ai\Tools\CalculateBusinessRuleTool;
use App\Services\Ai\Tools\SearchBusinessKnowledgeTool;
use App\Services\Ai\UnslothClient;
use Database\Seeders\BusinessKnowledgeHgtPilotSeeder;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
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
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * @param array<int, string> $permissions
 */
function bk6MakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true, string $prefix = 'BK6'): User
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
 * @param array<int, Response> $responses
 * @param array<int, array<string, mixed>> $history
 */
function bk6BindMockLm(array $responses, array &$history = []): UnslothClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $guzzle = new GuzzleClient([
        'handler' => $stack,
        'http_errors' => false,
    ]);

    $lm = new UnslothClient(
        $guzzle,
        'http://127.0.0.1:8888',
        'http://127.0.0.1:8888/v1',
        'lmstudio-community/Qwen3.8-27B-GGUF',
        60
    );

    app()->instance(UnslothClient::class, $lm);
    app()->forgetInstance(AiAgentOrchestrator::class);

    return $lm;
}

/**
 * Seed realistic HGT + noise data for pilot & reconciliation verification.
 *
 * @return array<string, mixed>
 */
function bk6SeedReconciliationDataset(string $date = '2026-12-15'): array
{
    $uid = strtoupper(uniqid());
    $family = FishFamily::create([
        'name_fr' => 'Pélagique ' . $uid,
        'name_en' => 'Pelagic ' . $uid,
        'name_es' => 'Pelágico ' . $uid,
    ]);

    $procHgt = FishProcessType::withTrashed()->firstOrCreate(['name' => 'HGT']);
    $fishFresh = FishType::create([
        'name_fr' => 'Sardine Fraîche ' . $uid,
        'name_en' => 'Fresh Sardine ' . $uid,
        'name_es' => 'Sardina Fresca ' . $uid,
        'name_in_invoice' => 'SARDINE_F_' . $uid,
        'type' => 'fresh',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procHgt->id,
    ]);
    $fishFrozen = FishType::create([
        'name_fr' => 'Sardine Congelée ' . $uid,
        'name_en' => 'Frozen Sardine ' . $uid,
        'name_es' => 'Sardina Congelada ' . $uid,
        'name_in_invoice' => 'SARDINE_Z_' . $uid,
        'type' => 'frozen',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $procHgt->id,
    ]);

    // Exact 'hgt' GuanoType vs non-exact 'Guano HGT' with process='HGT'
    $guanoExactHgt = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => 'hgt'],
        [
            'name_fr' => 'Farine HGT ' . $uid,
            'name_es' => 'Harina HGT ' . $uid,
            'name_in_invoice' => 'GUANO_HGT_EXACT_' . $uid,
        ]
    );
    $guanoSubstringNoise = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => 'Guano HGT'],
        [
            'name_fr' => 'Guano HGT Sous-produit ' . $uid,
            'name_es' => 'Guano HGT Subproducto ' . $uid,
            'name_in_invoice' => 'GUANO_HGT_NOISE_' . $uid,
            'process' => 'HGT',
        ]
    );

    $chargeCatProd = ChargeCategory::create(['name' => 'Réception Production ' . $uid, 'is_production' => true]);
    $detailChargeCatProd = DetailChargeCategory::create(['name' => 'Poisson Prod ' . $uid, 'charge_category_id' => $chargeCatProd->id]);

    $chargeCatNonProd = ChargeCategory::create(['name' => 'Achat Divers ' . $uid, 'is_production' => false]);
    $detailChargeCatNonProd = DetailChargeCategory::create(['name' => 'Divers ' . $uid, 'charge_category_id' => $chargeCatNonProd->id]);

    $prodCat = ProductionCategory::create(['name' => 'Production HGT ' . $uid]);
    $detailProdCat = DetailProductionCategory::create(['name' => 'Ligne HGT ' . $uid, 'production_category_id' => $prodCat->id, 'warehouse_operation' => 'stock_in']);

    // Production charges (is_production = 1): 1000 kg
    $chargeProd = Charge::create(['date' => $date, 'charge_category_id' => $chargeCatProd->id]);
    DetailCharge::create([
        'charge_id' => $chargeProd->id,
        'detail_charge_category_id' => $detailChargeCatProd->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFresh->id,
        'weight' => 1000,
    ]);

    // Non-production charges (is_production = 0): 400 kg (excluded from yield denominator, tracked in diagnostics)
    $chargeNonProd = Charge::create(['date' => $date, 'charge_category_id' => $chargeCatNonProd->id]);
    DetailCharge::create([
        'charge_id' => $chargeNonProd->id,
        'detail_charge_category_id' => $detailChargeCatNonProd->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFresh->id,
        'weight' => 400,
    ]);

    // Production: 600 kg fish HGT + 100 kg exact 'hgt' guano + 250 kg 'Guano HGT' (excluded)
    $prod = Production::create([
        'date' => $date,
        'production_category_id' => $prodCat->id,
        'production_type' => 'intern',
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFrozen->id,
        'weight' => 600,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoExactHgt->id,
        'weight' => 100,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoSubstringNoise->id,
        'weight' => 250,
    ]);

    // Soft-deleted production line (excluded, tracked in diagnostics)
    $softDeletedLine = DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFrozen->id,
        'weight' => 999,
    ]);
    $softDeletedLine->delete();

    return compact('fishFresh', 'fishFrozen', 'guanoExactHgt', 'guanoSubstringNoise', 'chargeCatProd', 'chargeCatNonProd');
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Draft Pilot Seed, Idempotency & Non-Executability Until Independent Approval
// ─────────────────────────────────────────────────────────────────────────────

it('seeds PRODUCTION_HGT_YIELD idempotently as Draft v1, blocks execution until approved by a separate approver, and passes all 5 fixtures', function () {
    $author = bk6MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: true, prefix: 'PilotAuthor');

    $approver = bk6MakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: false, prefix: 'PilotApprover');

    $operator = bk6MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'PilotOperator');

    $seeder = new BusinessKnowledgeHgtPilotSeeder();
    $rule = $seeder->seedDraft($author);

    expect($rule->code)->toBe(BusinessKnowledgeHgtPilotSeeder::RULE_CODE)
        ->and($rule->active_version_id)->toBeNull()
        ->and($rule->latest_version_number)->toBe(1)
        ->and($rule->versions)->toHaveCount(1);

    /** @var AiBusinessRuleVersion $v1 */
    $v1 = $rule->versions->first();
    expect($v1->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v1->tests)->toHaveCount(5)
        ->and($v1->aliases->count())->toBeGreaterThanOrEqual(10);

    // Idempotent second call via seedDraft() and run() creates zero duplicates
    $second = $seeder->seedDraft($author);
    $seeder->run();
    expect($second->id)->toBe($rule->id)
        ->and(AiBusinessRule::where('code', BusinessKnowledgeHgtPilotSeeder::RULE_CODE)->count())->toBe(1)
        ->and(AiBusinessRuleVersion::where('rule_id', $rule->id)->count())->toBe(1)
        ->and(AiBusinessRuleTest::where('rule_version_id', $v1->id)->count())->toBe(5);

    // Non-executable while in Draft status (both search and calculate refuse)
    /** @var SearchBusinessKnowledgeTool $searchTool */
    $searchTool = app(SearchBusinessKnowledgeTool::class);
    /** @var CalculateBusinessRuleTool $calcTool */
    $calcTool = app(CalculateBusinessRuleTool::class);

    $draftSearch = $searchTool->execute($operator, ['query' => 'HGT yield']);
    expect($draftSearch['methodology_defined'])->toBeFalse();

    $draftCalc = $calcTool->execute($operator, [
        'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
        'filters' => ['date_from' => '2026-12-01', 'date_to' => '2026-12-27'],
    ]);
    expect($draftCalc['ok'])->toBeFalse();

    // All 5 isolated fixtures pass on Draft v1
    /** @var SafeFormulaEvaluator $evaluator */
    $evaluator = app(SafeFormulaEvaluator::class);
    $fixtureRun = $evaluator->runFixtures($v1);
    expect($fixtureRun['summary']['total'])->toBe(5)
        ->and($fixtureRun['summary']['passed'])->toBe(5)
        ->and($fixtureRun['summary']['failed'])->toBe(0)
        ->and($fixtureRun['summary']['all_passed'])->toBeTrue();

    // Submit by author -> self-approval blocked -> independent approval activates v1
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $submitted = $ruleService->submitForApproval($author, $v1);
    expect($submitted->status)->toBe(AiBusinessRuleVersion::STATUS_PENDING);

    expect(fn () => $ruleService->approveVersion($author, $submitted, 'Self-approve attempt'))
        ->toThrow(ValidationException::class);

    $active = $ruleService->approveVersion($approver, $submitted, 'Approved for pilot', '2026-01-01');
    expect($active->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($active->immutable_hash)->not->toBeEmpty()
        ->and($rule->fresh()->active_version_id)->toBe($active->id);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Distinct Operational States (0% vs cannot_calculate vs clarification vs search_first vs permission_denied)
// ─────────────────────────────────────────────────────────────────────────────

it('distinguishes 0%, cannot_calculate, clarification_required, search_first_required, and permission_denied cleanly', function () {
    $author = bk6MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk6MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk6MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'StatesOperator');

    $rule = (new BusinessKnowledgeHgtPilotSeeder())->seedDraft($author);
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $v1 = $ruleService->submitForApproval($author, $rule->versions->first());
    $ruleService->approveVersion($approver, $v1, 'Approve pilot', '2026-01-01');

    // Seed day 2026-12-05 with 1000 kg HGT charge and 0 kg HGT production -> 0%
    $cat = bk6SeedReconciliationDataset('2026-12-15'); // 600+100/1000 on Dec 15
    $chargeCatProd = $cat['chargeCatProd'];
    $detailChargeCat = DetailChargeCategory::create(['name' => 'ZeroDay ' . uniqid(), 'charge_category_id' => $chargeCatProd->id]);
    $zeroDayCharge = Charge::create(['date' => '2026-12-05', 'charge_category_id' => $chargeCatProd->id]);
    DetailCharge::create([
        'charge_id' => $zeroDayCharge->id,
        'detail_charge_category_id' => $detailChargeCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $cat['fishFresh']->id,
        'weight' => 1000,
    ]);

    /** @var CalculateBusinessRuleTool $calcTool */
    $calcTool = app(CalculateBusinessRuleTool::class);

    // 1. 0% (0 + 0 / 1000) -> ok: true, status: 'ok', value: 0.0
    $zeroYield = $calcTool->execute($operator, [
        'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
        'filters' => ['date_from' => '2026-12-05', 'date_to' => '2026-12-05'],
    ]);
    expect($zeroYield['ok'])->toBeTrue()
        ->and($zeroYield['status'])->toBe('ok')
        ->and($zeroYield['value'])->toBe(0.0);

    // 2. cannot_calculate (denom = 0 on empty day 2026-12-06) -> ok: false, status: 'cannot_calculate', value: null
    $cannotCalc = $calcTool->execute($operator, [
        'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
        'filters' => ['date_from' => '2026-12-06', 'date_to' => '2026-12-06'],
    ]);
    expect($cannotCalc['ok'])->toBeFalse()
        ->and($cannotCalc['status'])->toBe('cannot_calculate')
        ->and($cannotCalc['value'])->toBeNull();

    // 3. clarification_required (missing period)
    $clarification = $calcTool->execute($operator, [
        'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
        'filters' => [],
    ]);
    expect($clarification['ok'])->toBeFalse()
        ->and($clarification['clarification_required'])->toBeTrue()
        ->and($clarification['reason'])->toBe('clarification_required');

    // 4. search_first_required (direct call with agent_run_id before search_business_knowledge)
    $searchFirstBlocked = $calcTool->execute($operator, [
        'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
        'filters' => ['date_from' => '2026-12-15', 'date_to' => '2026-12-15'],
    ], ['agent_run_id' => (string) Str::uuid()]);
    expect($searchFirstBlocked['ok'])->toBeFalse()
        ->and($searchFirstBlocked['search_first_required'])->toBeTrue();

    // 5. permission_denied (Super Admin missing charges.view)
    $partialSuperAdmin = bk6MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
    ], isSuperAdmin: true, prefix: 'PartialPilotSA');

    $permDenied = $calcTool->execute($partialSuperAdmin, [
        'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
        'filters' => ['date_from' => '2026-12-15', 'date_to' => '2026-12-15'],
    ]);
    expect($permDenied['ok'])->toBeFalse()
        ->and($permDenied['permission_denied'])->toBeTrue()
        ->and($permDenied['missing_permissions'])->toBe(['charges.view']);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Runtime Search-First Enforcement in AiAgentOrchestrator
// ─────────────────────────────────────────────────────────────────────────────

it('blocks Round 1 calculate_business_rule without prior search_business_knowledge and succeeds after multilingual search_business_knowledge', function () {
    $author = bk6MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk6MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk6MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'SearchFirstOrchOp');

    $rule = (new BusinessKnowledgeHgtPilotSeeder())->seedDraft($author);
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $v1 = $ruleService->submitForApproval($author, $rule->versions->first());
    $approvedV1 = $ruleService->approveVersion($approver, $v1, 'Approved for orchestrator test', '2026-01-01');

    bk6SeedReconciliationDataset('2026-12-15');

    // Part A: LLM attempts calculate_business_rule in Round 1 WITHOUT search_business_knowledge
    $historyBypass = [];
    bk6BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-sf-1',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_direct_calc_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'calculate_business_rule',
                            'arguments' => json_encode([
                                'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
                                'filters' => ['date_from' => '2026-12-01', 'date_to' => '2026-12-27'],
                            ]),
                        ],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-sf-2',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Must search first.',
                ],
                'finish_reason' => 'stop',
            ]],
        ])),
    ], $historyBypass);

    /** @var AiAgentOrchestrator $orchestratorA */
    $orchestratorA = app(AiAgentOrchestrator::class);
    $runA = $orchestratorA->run(
        $operator,
        [['role' => 'user', 'content' => 'Calculate PRODUCTION_HGT_YIELD for Dec 2026']],
        'lmstudio-community/Qwen3.8-27B-GGUF'
    );

    expect($runA['ok'])->toBeTrue();
    $round2ReqA = json_decode((string) $historyBypass[1]['request']->getBody(), true);
    $toolMsgA = json_decode((string) collect($round2ReqA['messages'])->last()['content'], true);
    expect($toolMsgA['ok'])->toBeFalse()
        ->and($toolMsgA['search_first_required'])->toBeTrue();

    // No calculation usage log created when search-first blocked execution
    expect(
        AiBusinessKnowledgeUsageLog::where('agent_run_id', $runA['agent_run_id'])
            ->where('action', AiBusinessKnowledgeUsageLog::ACTION_CALCULATE)
            ->exists()
    )->toBeFalse();

    // Part B: Round 1 calls search_business_knowledge (Darija alias) -> Round 2 calls calculate_business_rule -> 70%
    $historyValid = [];
    bk6BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-ok-1',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_search_darija_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'search_business_knowledge',
                            'arguments' => json_encode([
                                'query' => 'rendement dial HGT',
                                'period_start' => '2026-12-01',
                                'period_end' => '2026-12-27',
                            ]),
                        ],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-ok-2',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_calc_after_search_2',
                        'type' => 'function',
                        'function' => [
                            'name' => 'calculate_business_rule',
                            'arguments' => json_encode([
                                'rule_code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
                                'filters' => ['date_from' => '2026-12-01', 'date_to' => '2026-12-27'],
                            ]),
                        ],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-ok-3',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => 'PRODUCTION_HGT_YIELD (v1) = 70%.',
                ],
                'finish_reason' => 'stop',
            ]],
        ])),
    ], $historyValid);

    /** @var AiAgentOrchestrator $orchestratorB */
    $orchestratorB = app(AiAgentOrchestrator::class);
    $runB = $orchestratorB->run(
        $operator,
        [['role' => 'user', 'content' => 'Chhal rendement dial HGT f decembre 2026?']],
        'lmstudio-community/Qwen3.8-27B-GGUF'
    );

    expect($runB['ok'])->toBeTrue();
    $round3ReqB = json_decode((string) $historyValid[2]['request']->getBody(), true);
    $calcPayloadB = json_decode((string) collect($round3ReqB['messages'])->last()['content'], true);
    expect($calcPayloadB['ok'])->toBeTrue()
        ->and($calcPayloadB['value'])->toBe(70)
        ->and($calcPayloadB['immutable_hash'])->toBe($approvedV1->immutable_hash);

    // Matching agent_run_id in both ai_tool_calls and ai_business_knowledge_usage_logs
    $runIdB = $runB['agent_run_id'];
    $toolCallRows = AiToolCall::where('agent_run_id', $runIdB)->orderBy('round_number')->get();
    $usageLogRows = AiBusinessKnowledgeUsageLog::where('agent_run_id', $runIdB)->orderBy('id')->get();

    expect($toolCallRows)->toHaveCount(2)
        ->and($toolCallRows[0]->tool_name)->toBe('search_business_knowledge')
        ->and($toolCallRows[0]->status)->toBe(AiToolCall::STATUS_SUCCESS)
        ->and($toolCallRows[1]->tool_name)->toBe('calculate_business_rule')
        ->and($toolCallRows[1]->status)->toBe(AiToolCall::STATUS_SUCCESS);

    expect($usageLogRows)->toHaveCount(2)
        ->and($usageLogRows->pluck('action')->all())->toBe([
            AiBusinessKnowledgeUsageLog::ACTION_SEARCH,
            AiBusinessKnowledgeUsageLog::ACTION_CALCULATE,
        ])
        ->and($usageLogRows[1]->immutable_hash)->toBe($approvedV1->immutable_hash)
        ->and((float) $usageLogRows[1]->result_value)->toBe(70.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Read-Only Reconciliation Service & Artisan Command (`ai:reconcile-hgt`)
// ─────────────────────────────────────────────────────────────────────────────

it('reconciles PRODUCTION_HGT_YIELD with 0.000000 delta, separates is_production and guano variants, and performs zero DB writes', function () {
    bk6SeedReconciliationDataset('2026-12-15');

    $snapshotCounts = fn (): array => [
        'productions' => DB::table('productions')->count(),
        'detail_productions' => DB::table('detail_productions')->count(),
        'charges' => DB::table('charges')->count(),
        'detail_charges' => DB::table('detail_charges')->count(),
        'ai_business_rules' => DB::table('ai_business_rules')->count(),
        'ai_business_rule_versions' => DB::table('ai_business_rule_versions')->count(),
        'ai_business_rule_tests' => DB::table('ai_business_rule_tests')->count(),
        'ai_business_knowledge_usage_logs' => DB::table('ai_business_knowledge_usage_logs')->count(),
    ];

    $beforeCounts = $snapshotCounts();

    /** @var BusinessKnowledgeHgtReconciliationService $reconciler */
    $reconciler = app(BusinessKnowledgeHgtReconciliationService::class);
    $report = $reconciler->reconcile('2026-12-01', '2026-12-31');

    expect($report['ok'])->toBeTrue()
        ->and($report['read_only'])->toBeTrue()
        ->and($report['double_count_check']['valid'])->toBeTrue()
        ->and($report['fixtures']['summary']['total'])->toBe(5)
        ->and($report['fixtures']['summary']['passed'])->toBe(5)
        ->and($report['fixtures']['summary']['all_passed'])->toBeTrue()
        ->and($report['engine']['ok'])->toBeTrue()
        ->and($report['engine']['value'])->toBe(70.0)
        ->and($report['reference']['value'])->toBe(70.0)
        ->and($report['reconciliation']['matched'])->toBeTrue()
        ->and($report['reconciliation']['status_matched'])->toBeTrue()
        ->and($report['reconciliation']['reconciliation_delta'])->toBe(0.0)
        ->and($report['reconciliation']['max_variable_delta'])->toBe(0.0);

    // Diagnostics separate charge_categories.is_production=1 (1000 kg) vs 0 (400 kg)
    expect($report['diagnostics']['charge_fish_hgt_by_is_production']['is_production_1']['weight'])->toBe(1000.0)
        ->and($report['diagnostics']['charge_fish_hgt_by_is_production']['is_production_0_or_null']['weight'])->toBe(400.0);

    // Diagnostics distinguish exact 'hgt' guano (100 kg) vs 'Guano HGT' / process='HGT' (250 kg)
    expect($report['diagnostics']['guano_hgt_catalog_and_period']['period_exact_name_hgt']['weight'])->toBe(100.0)
        ->and($report['diagnostics']['guano_hgt_catalog_and_period']['period_guano_hgt_substring_or_process_excluded_by_exact_name']['weight'])->toBe(250.0);

    // Soft-deleted 999 kg line tracked in excluded diagnostics
    expect($report['diagnostics']['soft_deleted_excluded']['production_fish_hgt']['weight'])->toBe(999.0);

    // Verify Artisan command `ai:reconcile-hgt --json` succeeds cleanly
    $exitCode = Artisan::call('ai:reconcile-hgt', [
        '--from' => '2026-12-01',
        '--to' => '2026-12-31',
        '--json' => true,
    ]);
    $cliJson = json_decode(Artisan::output(), true);
    expect($exitCode)->toBe(0)
        ->and($cliJson['ok'])->toBeTrue()
        ->and($cliJson['reconciliation']['matched'])->toBeTrue()
        ->and($cliJson['reconciliation']['reconciliation_delta'])->toBe(0);

    // Strictly zero DB writes across all inspected tables
    expect($snapshotCounts())->toBe($beforeCounts);
});
