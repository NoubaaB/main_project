<?php

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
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
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\Tools\CalculateBusinessRuleTool;
use App\Services\Ai\Tools\SearchBusinessKnowledgeTool;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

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
function bk5MakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true, string $prefix = 'BK5'): User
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
function bk5BindMockLm(array $responses, array &$history = []): UnslothClient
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
 * @return array<int, Response>
 */
function bk5DiscoveryResponses(string $modelId = 'lmstudio-community/Qwen3.8-27B-GGUF'): array
{
    return [
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => $modelId,
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => $modelId,
            'model_identifier' => $modelId,
            'loaded' => [$modelId],
            'supports_tools' => true,
            'is_vision' => false,
            'supports_reasoning' => true,
            'chat_template' => "{%- if reasoning_effort in ['low', 'medium', 'xhigh'] %}{% endif %}",
            'context_length' => 124672,
            'max_context_length' => 262144,
            'parallel_slots' => 4,
        ])),
    ];
}

/**
 * @param array<string, mixed> $delta
 * @param array<string, mixed>|null $usage
 */
function bk5SseChunk(array $delta, ?string $finishReason = null, ?array $usage = null): string
{
    $event = [
        'id' => 'chatcmpl-bk5-' . Str::random(6),
        'object' => 'chat.completion.chunk',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'choices' => [[
            'index' => 0,
            'delta' => $delta,
            'finish_reason' => $finishReason,
        ]],
    ];

    if ($usage !== null) {
        $event['usage'] = $usage;
    }

    return 'data: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
}

/**
 * @param array<int, array{id: string, name: string, arguments: string}> $toolCalls
 */
function bk5ToolCallsSse(array $toolCalls, string $reasoning = ''): string
{
    $chunks = [];
    if ($reasoning !== '') {
        $chunks[] = bk5SseChunk(['reasoning_content' => $reasoning]);
    }

    $indexed = [];
    foreach (array_values($toolCalls) as $idx => $tc) {
        $indexed[] = [
            'index' => $idx,
            'id' => $tc['id'],
            'type' => 'function',
            'function' => [
                'name' => $tc['name'],
                'arguments' => $tc['arguments'],
            ],
        ];
    }

    $chunks[] = bk5SseChunk(['tool_calls' => $indexed], 'tool_calls');
    $chunks[] = "data: [DONE]\n\n";

    return implode('', $chunks);
}

function bk5FinalAnswerSse(string $content, string $reasoning = ''): string
{
    $chunks = [];
    if ($reasoning !== '') {
        $chunks[] = bk5SseChunk(['reasoning_content' => $reasoning]);
    }
    $chunks[] = bk5SseChunk(
        ['content' => $content],
        'stop',
        ['prompt_tokens' => 100, 'completion_tokens' => 40, 'total_tokens' => 140]
    );
    $chunks[] = "data: [DONE]\n\n";

    return implode('', $chunks);
}

/**
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function bk5ParseSse(string $raw): array
{
    $frames = [];
    $blocks = preg_split("/\r?\n\r?\n/", trim($raw)) ?: [];

    foreach ($blocks as $block) {
        $lines = preg_split("/\r?\n/", trim($block)) ?: [];
        $eventName = 'message';
        $dataLines = [];

        foreach ($lines as $line) {
            if (str_starts_with($line, 'event:')) {
                $eventName = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = trim(substr($line, 5));
            }
        }

        if (!empty($dataLines)) {
            $decoded = json_decode(implode("\n", $dataLines), true);
            $frames[] = [
                'event' => $eventName,
                'data' => is_array($decoded) ? $decoded : ['raw' => implode("\n", $dataLines)],
            ];
        }
    }

    return $frames;
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function bk5HgtRulePayload(array $overrides = []): array
{
    $base = [
        'code' => 'AI_HGT_YIELD_' . strtoupper(uniqid()),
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
        'aliases' => [
            ['locale' => 'en', 'alias' => 'HGT Yield', 'is_primary' => true],
            ['locale' => 'fr', 'alias' => 'Rendement HGT', 'is_primary' => true],
            ['locale' => 'es', 'alias' => 'Rendimiento HGT', 'is_primary' => true],
            ['locale' => 'ar', 'alias' => 'نسبة إنتاج HGT', 'is_primary' => false],
            ['locale' => 'darija', 'alias' => 'نسبة ديال الحوت HGT', 'is_primary' => false],
        ],
    ];

    return array_merge($base, $overrides);
}

/**
 * @param array<string, mixed> $overrides
 * @return array{rule: AiBusinessRule, version: AiBusinessRuleVersion}
 */
function bk5CreateAndApproveRule(
    User $author,
    User $approver,
    array $overrides = [],
    ?string $effectiveFrom = '2026-01-01'
): array {
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $rule = $ruleService->createDraft($author, bk5HgtRulePayload($overrides));
    $draft = $rule->versions->firstOrFail();
    $ruleService->submitForApproval($author, $draft);
    $active = $ruleService->approveVersion($approver, $draft, 'Stage 5 AI test approval', $effectiveFrom);

    return [
        'rule' => $rule->fresh(['activeVersion', 'versions']),
        'version' => $active,
    ];
}

function bk5SeedHgtProductionData(string $date = '2026-12-15', float $fishProdWeight = 600.0, float $guanoProdWeight = 100.0, float $chargeWeight = 1000.0): void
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
    $guanoHgt = GuanoType::withTrashed()->firstOrCreate(
        ['name_en' => 'HGT'],
        [
            'name_fr' => 'Farine HGT ' . $uid,
            'name_es' => 'Harina HGT ' . $uid,
            'name_in_invoice' => 'GUANO_HGT_' . $uid,
        ]
    );

    $chargeCat = ChargeCategory::create(['name' => 'Réception Usine ' . $uid, 'is_production' => true]);
    $detailChargeCat = DetailChargeCategory::create(['name' => 'Poisson ' . $uid, 'charge_category_id' => $chargeCat->id]);
    $prodCat = ProductionCategory::create(['name' => 'Production HGT ' . $uid]);
    $detailProdCat = DetailProductionCategory::create(['name' => 'Ligne ' . $uid, 'production_category_id' => $prodCat->id, 'warehouse_operation' => 'stock_in']);

    $charge = Charge::create(['date' => $date, 'charge_category_id' => $chargeCat->id]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $detailChargeCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishFresh->id,
        'weight' => $chargeWeight,
    ]);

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
        'weight' => $fishProdWeight,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoHgt->id,
        'weight' => $guanoProdWeight,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Tool Registry & Zero-Bypass RBAC + Search-First Prompt Injection
// ─────────────────────────────────────────────────────────────────────────────

test('enforces zero-bypass RBAC in AiToolRegistry & GET /api/ai/tools and injects search-first protocol only for authorized roles', function () {
    /** @var AiToolRegistry $registry */
    $registry = app(AiToolRegistry::class);
    /** @var DakhlaFiscalPromptBuilder $promptBuilder */
    $promptBuilder = app(DakhlaFiscalPromptBuilder::class);

    // Both tools are registered and read-only
    $searchTool = $registry->get('search_business_knowledge');
    $calcTool = $registry->get('calculate_business_rule');
    expect($searchTool)->toBeInstanceOf(SearchBusinessKnowledgeTool::class)
        ->and($calcTool)->toBeInstanceOf(CalculateBusinessRuleTool::class)
        ->and($searchTool->isReadOnly())->toBeTrue()
        ->and($calcTool->isReadOnly())->toBeTrue();

    // 1. Super Admin WITHOUT explicit ai.business_knowledge.* -> NEITHER tool exposed, prompt omits protocol
    $bareSuperAdmin = bk5MakeUser(['ai_prompt.view', 'production.view', 'charges.view'], isSuperAdmin: true, prefix: 'BareSA');
    $saTools = $registry->getAuthorizedToolNames($bareSuperAdmin);
    expect($saTools)->not->toContain('search_business_knowledge')
        ->and($saTools)->not->toContain('calculate_business_rule');

    Sanctum::actingAs($bareSuperAdmin);
    $apiToolsBare = collect($this->getJson('/api/ai/tools')->assertOk()->json('tools'))->pluck('name')->all();
    expect($apiToolsBare)->not->toContain('search_business_knowledge')
        ->and($apiToolsBare)->not->toContain('calculate_business_rule');

    $barePrompt = $promptBuilder->buildNativeAgentSystemPrompt($bareSuperAdmin, $registry->getAuthorizedTools($bareSuperAdmin));
    expect($barePrompt)->not->toContain('BUSINESS KNOWLEDGE & RULES CENTER PROTOCOL (MANDATORY SEARCH-FIRST)')
        ->and($barePrompt)->not->toContain('search_business_knowledge')
        ->and($barePrompt)->not->toContain('calculate_business_rule');

    // 2. User with ai.business_knowledge.view ONLY -> search_business_knowledge exposed, calculate_business_rule excluded
    $viewer = bk5MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_VIEW,
    ], isSuperAdmin: false, prefix: 'BkViewer');
    $viewerTools = $registry->getAuthorizedToolNames($viewer);
    expect($viewerTools)->toContain('search_business_knowledge')
        ->and($viewerTools)->not->toContain('calculate_business_rule');

    Sanctum::actingAs($viewer);
    $apiToolsViewer = collect($this->getJson('/api/ai/tools')->assertOk()->json('tools'))->pluck('name')->all();
    expect($apiToolsViewer)->toContain('search_business_knowledge')
        ->and($apiToolsViewer)->not->toContain('calculate_business_rule');

    // 3. User with ai.business_knowledge.use -> BOTH tools exposed & prompt injects search-first protocol
    $bkUser = bk5MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
    ], isSuperAdmin: false, prefix: 'BkUser');
    $userTools = $registry->getAuthorizedToolNames($bkUser);
    expect($userTools)->toContain('search_business_knowledge')
        ->and($userTools)->toContain('calculate_business_rule');

    Sanctum::actingAs($bkUser);
    $apiToolsUser = collect($this->getJson('/api/ai/tools')->assertOk()->json('tools'))->pluck('name')->all();
    expect($apiToolsUser)->toContain('search_business_knowledge')
        ->and($apiToolsUser)->toContain('calculate_business_rule');

    $authPrompt = $promptBuilder->buildNativeAgentSystemPrompt($bkUser, $registry->getAuthorizedTools($bkUser));
    expect($authPrompt)->toContain('BUSINESS KNOWLEDGE & RULES CENTER PROTOCOL (MANDATORY SEARCH-FIRST)')
        ->and($authPrompt)->toContain('search_business_knowledge')
        ->and($authPrompt)->toContain('calculate_business_rule');
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. End-to-End Orchestrator Case 1: 1 Approved Active Rule -> Search -> Calculate 70%
// ─────────────────────────────────────────────────────────────────────────────

test('executes end-to-end search-first -> calculate_business_rule flow via /api/ai/chat/stream with 70% result and sanitized audit logs', function () {
    $author = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk5MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'E2EOperator');

    $created = bk5CreateAndApproveRule($author, $approver, [
        'code' => 'PRODUCTION_HGT_YIELD',
    ], '2026-01-01');
    $version = $created['version'];

    bk5SeedHgtProductionData('2026-12-15', 600.0, 100.0, 1000.0);

    $history = [];
    $responses = array_merge(bk5DiscoveryResponses(), [
        // Round 1: Mandatory search_business_knowledge first
        new Response(200, ['Content-Type' => 'text/event-stream'], bk5ToolCallsSse([
            [
                'id' => 'call_bk_search_1',
                'name' => 'search_business_knowledge',
                'arguments' => json_encode([
                    'query' => 'HGT yield',
                    'period_start' => '2026-12-01',
                    'period_end' => '2026-12-27',
                ]),
            ],
        ], 'Searching Business Knowledge first')),
        // Round 2: calculate_business_rule
        new Response(200, ['Content-Type' => 'text/event-stream'], bk5ToolCallsSse([
            [
                'id' => 'call_bk_calc_1',
                'name' => 'calculate_business_rule',
                'arguments' => json_encode([
                    'rule_code' => 'PRODUCTION_HGT_YIELD',
                    'filters' => [
                        'date_from' => '2026-12-01',
                        'date_to' => '2026-12-27',
                    ],
                ]),
            ],
        ], 'Calculating approved rule server-side')),
        // Round 3: Final synthesis citing rule code, version, and exact 70%
        new Response(200, ['Content-Type' => 'text/event-stream'], bk5FinalAnswerSse(
            'Official rule **PRODUCTION_HGT_YIELD (v1)**: HGT Production Yield for 2026-12-01 to 2026-12-27 is **70%** ((600 + 100) / 1000 * 100).'
        )),
    ]);

    bk5BindMockLm($responses, $history);
    Sanctum::actingAs($operator);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'What is our HGT yield for December 1 to 27, 2026?',
    ])->assertOk();

    $frames = bk5ParseSse($streamRes->streamedContent());
    $doneFrame = collect($frames)->firstWhere('event', 'done')['data'];
    $agentRunId = $doneFrame['agent_run_id'] ?? null;

    expect($agentRunId)->not->toBeEmpty()
        ->and($doneFrame['message']['content'])->toContain('70%');

    // Verify tool calls sent back to LLM in Round 2 & Round 3 included exact server values
    $chatRequests = array_values(array_filter(
        $history,
        static fn (array $tx): bool => str_ends_with($tx['request']->getUri()->getPath(), '/chat/completions')
    ));
    expect($chatRequests)->toHaveCount(3);

    $round2Body = json_decode((string) $chatRequests[1]['request']->getBody(), true);
    $searchToolMsg = collect($round2Body['messages'])->firstWhere('role', 'tool');
    $searchPayload = json_decode((string) ($searchToolMsg['content'] ?? '{}'), true);
    expect($searchPayload['ok'])->toBeTrue()
        ->and($searchPayload['selected_rule']['code'])->toBe('PRODUCTION_HGT_YIELD')
        ->and($searchPayload['guidance'])->toBe('use_calculate_tool');

    $round3Body = json_decode((string) $chatRequests[2]['request']->getBody(), true);
    $calcToolMsg = collect($round3Body['messages'])->last(fn ($m) => ($m['role'] ?? '') === 'tool');
    $calcPayload = json_decode((string) ($calcToolMsg['content'] ?? '{}'), true);
    expect($calcPayload['ok'])->toBeTrue()
        ->and($calcPayload['value'])->toBe(70)
        ->and($calcPayload['unit'])->toBe('%')
        ->and($calcPayload['immutable_hash'])->toBe($version->immutable_hash);

    // Verify ai_tool_calls rows
    $toolCalls = AiToolCall::where('agent_run_id', $agentRunId)->orderBy('round_number')->get();
    expect($toolCalls)->toHaveCount(2)
        ->and($toolCalls[0]->tool_name)->toBe('search_business_knowledge')
        ->and($toolCalls[0]->status)->toBe(AiToolCall::STATUS_SUCCESS)
        ->and($toolCalls[1]->tool_name)->toBe('calculate_business_rule')
        ->and($toolCalls[1]->status)->toBe(AiToolCall::STATUS_SUCCESS)
        ->and($toolCalls[1]->result_summary['tool_kind'] ?? null)->toBe('business_knowledge_calculation');

    // Verify ai_business_knowledge_usage_logs (search + calculate) with agent_run_id & immutable_hash & zero row dumps
    $usageLogs = AiBusinessKnowledgeUsageLog::where('agent_run_id', $agentRunId)->orderBy('id')->get();
    expect($usageLogs)->toHaveCount(2);

    $searchLog = $usageLogs->firstWhere('action', AiBusinessKnowledgeUsageLog::ACTION_SEARCH);
    $calcLog = $usageLogs->firstWhere('action', AiBusinessKnowledgeUsageLog::ACTION_CALCULATE);

    expect($searchLog)->not->toBeNull()
        ->and($searchLog->channel)->toBe(AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL)
        ->and($searchLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS);

    expect($calcLog)->not->toBeNull()
        ->and($calcLog->channel)->toBe(AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL)
        ->and($calcLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS)
        ->and($calcLog->immutable_hash)->toBe($version->immutable_hash)
        ->and((float) $calcLog->result_value)->toBe(70.0)
        ->and($calcLog->filters)->toBe(['date_from' => '2026-12-01', 'date_to' => '2026-12-27']);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Orchestrator Cases 2 & 3: 0 Matching Rules & >1 Conflicting Rules
// ─────────────────────────────────────────────────────────────────────────────

test('returns methodology_undefined_never_invent when 0 rules match and ask_clarification_conflict when >1 conflicting rules tie', function () {
    $author = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk5MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'SearchMatrixOp');

    // Case 2: 0 matching rules via AiAgentOrchestrator
    $historyNoMatch = [];
    bk5BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-1',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_nomatch_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'search_business_knowledge',
                            'arguments' => json_encode(['query' => 'nonexistent mystery metric']),
                        ],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-2',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => 'No approved official methodology is defined in the Business Knowledge Center for that metric.',
                ],
                'finish_reason' => 'stop',
            ]],
        ])),
    ], $historyNoMatch);

    /** @var AiAgentOrchestrator $orchestrator */
    $orchestrator = app(AiAgentOrchestrator::class);
    $noMatchRun = $orchestrator->run(
        $operator,
        [['role' => 'user', 'content' => 'What is the mystery metric?']],
        'lmstudio-community/Qwen3.8-27B-GGUF'
    );

    expect($noMatchRun['ok'])->toBeTrue();
    $secondReq = json_decode((string) $historyNoMatch[1]['request']->getBody(), true);
    $noMatchToolPayload = json_decode((string) collect($secondReq['messages'])->last()['content'], true);
    expect($noMatchToolPayload['methodology_defined'])->toBeFalse()
        ->and($noMatchToolPayload['selected_rule'])->toBeNull()
        ->and($noMatchToolPayload['guidance'])->toBe('methodology_undefined_never_invent');

    // Case 3: >1 conflicting active rules with identical specificity -> stop & ask clarification
    bk5CreateAndApproveRule($author, $approver, [
        'code' => 'CONFLICT_ALPHA',
        'name_en' => 'Alpha Fish Yield',
        'aliases' => [['locale' => 'en', 'alias' => 'shared_conflict_ratio', 'is_primary' => true]],
    ], '2026-01-01');
    bk5CreateAndApproveRule($author, $approver, [
        'code' => 'CONFLICT_BETA',
        'name_en' => 'Beta Fish Yield',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
            'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
        ],
        'aliases' => [['locale' => 'en', 'alias' => 'shared_conflict_ratio', 'is_primary' => true]],
    ], '2026-01-01');

    $historyConflict = [];
    bk5BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-c1',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_conflict_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'search_business_knowledge',
                            'arguments' => json_encode(['query' => 'shared_conflict_ratio', 'as_of_date' => '2026-06-01']),
                        ],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'cmpl-c2',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Two conflicting official methodologies exist (CONFLICT_ALPHA and CONFLICT_BETA). Please clarify which one to apply.',
                ],
                'finish_reason' => 'stop',
            ]],
        ])),
    ], $historyConflict);

    $conflictOrchestrator = app(AiAgentOrchestrator::class);
    $conflictRun = $conflictOrchestrator->run(
        $operator,
        [['role' => 'user', 'content' => 'Compute shared_conflict_ratio']],
        'lmstudio-community/Qwen3.8-27B-GGUF'
    );

    expect($conflictRun['ok'])->toBeTrue();
    $conflictReq = json_decode((string) $historyConflict[1]['request']->getBody(), true);
    $conflictToolPayload = json_decode((string) collect($conflictReq['messages'])->last()['content'], true);
    expect($conflictToolPayload['methodology_defined'])->toBeTrue()
        ->and($conflictToolPayload['conflict_detected'])->toBeTrue()
        ->and($conflictToolPayload['clarification_required'])->toBeTrue()
        ->and($conflictToolPayload['selected_rule'])->toBeNull()
        ->and($conflictToolPayload['conflicting_rules'])->toHaveCount(2)
        ->and($conflictToolPayload['guidance'])->toBe('ask_clarification_conflict');
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Case 4: Historical Period Resolution, Spanning Conflict & Omitted Period
// ─────────────────────────────────────────────────────────────────────────────

test('handles historical period resolution, spanning period conflicts, and omitted periods cleanly', function () {
    $author = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE, BusinessKnowledgePermissionGuard::PERM_EDIT]);
    $approver = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk5MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'HistOp');

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var CalculateBusinessRuleTool $calcTool */
    $calcTool = app(CalculateBusinessRuleTool::class);
    /** @var BusinessKnowledgeCalculatorService $calcService */
    $calcService = app(BusinessKnowledgeCalculatorService::class);

    // v1 (2026-01-01..2026-05-31): FishType only = 60%
    $v1Payload = bk5HgtRulePayload([
        'code' => 'HIST_TOOL_RULE',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
            'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
        ],
        'variables' => [
            bk5HgtRulePayload()['variables'][0],
            bk5HgtRulePayload()['variables'][2],
        ],
    ]);
    $created = bk5CreateAndApproveRule($author, $approver, $v1Payload, '2026-01-01');
    $rule = $created['rule'];
    $v1 = $created['version'];

    // v2 (2026-06-01..null): FishType + GuanoType = 70%
    $v2Draft = $ruleService->branchNewDraftVersion($author, $rule, $v1, [
        'formula_ast' => bk5HgtRulePayload()['formula_ast'],
        'variables' => bk5HgtRulePayload()['variables'],
    ], 'Include guano from June');
    $ruleService->submitForApproval($author, $v2Draft);
    $ruleService->approveVersion($approver, $v2Draft, 'V2 effective June 1', '2026-06-01');

    bk5SeedHgtProductionData('2026-03-10', 600.0, 100.0, 1000.0);

    // 1. Historical period 2026-03-01..2026-03-31 resolves & executes v1 (60%)
    $histOut = $calcTool->execute($operator, [
        'rule_code' => 'HIST_TOOL_RULE',
        'filters' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'],
    ]);
    expect($histOut['ok'])->toBeTrue()
        ->and($histOut['version_number'])->toBe(1)
        ->and($histOut['immutable_hash'])->toBe($v1->immutable_hash)
        ->and($histOut['value'])->toBe(60.0);

    // 2. Spanning period 2026-05-15..2026-06-15 returns clarification_required with period conflict
    $spanService = $calcService->calculateRule($operator, null, 'HIST_TOOL_RULE', [
        'date_from' => '2026-05-15',
        'date_to' => '2026-06-15',
    ]);
    expect($spanService['ok'])->toBeFalse()
        ->and($spanService['period_version_conflict'])->toBeTrue()
        ->and($spanService['reason'])->toBe('period_spans_multiple_versions');

    $spanTool = $calcTool->execute($operator, [
        'rule_code' => 'HIST_TOOL_RULE',
        'filters' => ['date_from' => '2026-05-15', 'date_to' => '2026-06-15'],
    ]);
    expect($spanTool['ok'])->toBeFalse()
        ->and($spanTool['clarification_required'])->toBeTrue()
        ->and($spanTool['reason'])->toBe('period_version_conflict')
        ->and($spanTool['conflicting_versions'])->toHaveCount(2);

    // 3. Omitted period returns clarification_required (never silently picks a date range)
    $omittedTool = $calcTool->execute($operator, [
        'rule_code' => 'HIST_TOOL_RULE',
        'filters' => [],
    ]);
    expect($omittedTool['ok'])->toBeFalse()
        ->and($omittedTool['clarification_required'])->toBeTrue()
        ->and($omittedTool['reason'])->toBe('clarification_required');
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Case 5: Zero Admin Bypass Per-Source RBAC Denial in Tools & Orchestrator
// ─────────────────────────────────────────────────────────────────────────────

test('enforces zero Super Admin bypass on per-source RBAC in Search & Calculate tools and logs denied outcome with null result', function () {
    $author = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);

    $created = bk5CreateAndApproveRule($author, $approver, ['code' => 'RBAC_AI_ZERO_BYPASS'], '2026-01-01');
    bk5SeedHgtProductionData('2026-12-15', 600.0, 100.0, 1000.0);

    // Super Admin with ai.business_knowledge.use + production.view WITHOUT charges.view
    $partialSuperAdmin = bk5MakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
    ], isSuperAdmin: true, prefix: 'PartialAiSA');

    /** @var SearchBusinessKnowledgeTool $searchTool */
    $searchTool = app(SearchBusinessKnowledgeTool::class);
    $searchOut = $searchTool->execute($partialSuperAdmin, [
        'query' => 'RBAC_AI_ZERO_BYPASS',
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-27',
    ]);

    expect($searchOut['ok'])->toBeTrue()
        ->and($searchOut['selected_rule']['user_authorized_to_calculate'])->toBeFalse()
        ->and($searchOut['selected_rule']['missing_source_permissions'])->toBe(['charges.view'])
        ->and($searchOut['guidance'])->toBe('missing_source_permissions');

    /** @var CalculateBusinessRuleTool $calcTool */
    $calcTool = app(CalculateBusinessRuleTool::class);
    $calcOut = $calcTool->execute($partialSuperAdmin, [
        'rule_code' => 'RBAC_AI_ZERO_BYPASS',
        'filters' => ['date_from' => '2026-12-01', 'date_to' => '2026-12-27'],
    ]);

    expect($calcOut['ok'])->toBeFalse()
        ->and($calcOut['permission_denied'])->toBeTrue()
        ->and($calcOut['missing_permissions'])->toBe(['charges.view'])
        ->and($calcOut)->not->toHaveKey('inputs')
        ->and($calcOut)->not->toHaveKey('value');

    $deniedLog = AiBusinessKnowledgeUsageLog::query()
        ->where('user_id', $partialSuperAdmin->id)
        ->where('action', AiBusinessKnowledgeUsageLog::ACTION_CALCULATE)
        ->latest('id')
        ->first();
    expect($deniedLog)->not->toBeNull()
        ->and($deniedLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_DENIED)
        ->and($deniedLog->result_value)->toBeNull();
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Case 6: Non-Executable States Refused & Tool validateArguments() Hardening
// ─────────────────────────────────────────────────────────────────────────────

test('refuses draft/pending/rejected/archived/expired versions and rejects invalid/injection arguments in validateArguments()', function () {
    $author = bk5MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ]);
    $approver = bk5MakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);
    $operator = bk5MakeUser([
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, prefix: 'NonExecOp');

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var CalculateBusinessRuleTool $calcTool */
    $calcTool = app(CalculateBusinessRuleTool::class);
    /** @var SearchBusinessKnowledgeTool $searchTool */
    $searchTool = app(SearchBusinessKnowledgeTool::class);

    // Draft, Pending, Rejected, Archived, Expired
    $draftRule = $ruleService->createDraft($author, bk5HgtRulePayload(['code' => 'STATE_DRAFT']));
    $pendingRule = $ruleService->createDraft($author, bk5HgtRulePayload(['code' => 'STATE_PENDING']));
    $ruleService->submitForApproval($author, $pendingRule->versions->first());

    $rejectedRule = $ruleService->createDraft($author, bk5HgtRulePayload(['code' => 'STATE_REJECTED']));
    $rejV1 = $rejectedRule->versions->first();
    $ruleService->submitForApproval($author, $rejV1);
    $ruleService->rejectVersion($approver, $rejV1, 'Invalid');

    $archivedCreated = bk5CreateAndApproveRule($author, $approver, ['code' => 'STATE_ARCHIVED'], '2026-01-01');
    $ruleService->archiveRule($author, $archivedCreated['rule'], 'Archived');

    $expiredCreated = bk5CreateAndApproveRule($author, $approver, ['code' => 'STATE_EXPIRED'], '2026-01-01');
    $v2Draft = $ruleService->branchNewDraftVersion($author, $expiredCreated['rule'], $expiredCreated['version'], []);
    $ruleService->submitForApproval($author, $v2Draft);
    $ruleService->approveVersion($approver, $v2Draft, 'V2 effective March', '2026-03-01');

    foreach (['STATE_DRAFT', 'STATE_PENDING', 'STATE_REJECTED', 'STATE_ARCHIVED'] as $code) {
        $out = $calcTool->execute($operator, [
            'rule_code' => $code,
            'filters' => ['date_from' => '2026-06-01', 'date_to' => '2026-06-30'],
        ]);
        expect($out['ok'])->toBeFalse();
    }

    // Expired v1 requested in June 2026
    $expOut = $calcTool->execute($operator, [
        'rule_code' => 'STATE_EXPIRED',
        'version_number' => 1,
        'filters' => ['date_from' => '2026-06-01', 'date_to' => '2026-06-30'],
    ]);
    expect($expOut['ok'])->toBeFalse();

    // validateArguments() hardening on CalculateBusinessRuleTool
    expect($calcTool->validateArguments([])['valid'])->toBeFalse()
        ->and($calcTool->validateArguments(['rule_code' => 'RULE; DROP TABLE users;--'])['valid'])->toBeFalse()
        ->and($calcTool->validateArguments(['rule_code' => 'OK_CODE', 'filters' => ['raw_sql' => 'SELECT 1']])['valid'])->toBeFalse()
        ->and($calcTool->validateArguments(['rule_code' => 'OK_CODE', 'filters' => ['date_from' => '2026-02-30']])['valid'])->toBeFalse()
        ->and($calcTool->validateArguments(['rule_code' => 'OK_CODE', 'filters' => ['date_from' => '2026-12-10', 'date_to' => '2026-12-01']])['valid'])->toBeFalse()
        ->and($calcTool->validateArguments(['rule_code' => 'OK_CODE', 'filters' => ['supplier_id' => -5]])['valid'])->toBeFalse();

    // validateArguments() hardening on SearchBusinessKnowledgeTool
    expect($searchTool->validateArguments(['query' => '   '])['valid'])->toBeFalse()
        ->and($searchTool->validateArguments(['query' => 'HGT', 'as_of_date' => '2026-99-99'])['valid'])->toBeFalse()
        ->and($searchTool->validateArguments(['query' => 'HGT', 'period_start' => '2026-12-20', 'period_end' => '2026-12-01'])['valid'])->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Case 7: ErpSchemaInspector & QueryErpDatabaseTool Block All 7 ai_business_* Tables
// ─────────────────────────────────────────────────────────────────────────────

test('ErpSchemaInspector::getAuthorizedSchema() and QueryErpDatabaseTool block all 7 ai_business_* tables even for Super Admin', function () {
    $superAdmin = bk5MakeUser(['ai_prompt.view', 'users.manage'], isSuperAdmin: true, prefix: 'SchemaSA');

    /** @var ErpSchemaInspector $inspector */
    $inspector = app(ErpSchemaInspector::class);
    $schema = $inspector->getAuthorizedSchema($superAdmin);

    $bkTables = [
        'ai_business_rules',
        'ai_business_rule_versions',
        'ai_business_rule_aliases',
        'ai_business_rule_tests',
        'ai_business_rule_approvals',
        'ai_business_knowledge_notes',
        'ai_business_knowledge_usage_logs',
    ];

    $queryTool = app(AiToolRegistry::class)->get('query_erp_database');
    expect($queryTool)->not->toBeNull();

    foreach ($bkTables as $table) {
        expect(array_key_exists($table, $schema))->toBeFalse("Schema should not expose {$table}")
            ->and($inspector->isBlockedTable($table))->toBeTrue()
            ->and($inspector->canUserViewTable($superAdmin, $table))->toBeFalse();

        $describeDenied = $queryTool->execute($superAdmin, [
            'mode' => 'describe_schema',
            'tables' => [$table],
        ]);
        expect($describeDenied['ok'])->toBeFalse()
            ->and($describeDenied['permission_denied'])->toBeTrue()
            ->and($describeDenied['denied_tables'])->toContain($table);

        $queryDenied = $queryTool->execute($superAdmin, [
            'mode' => 'query',
            'table' => $table,
            'limit' => 5,
        ]);
        expect($queryDenied['ok'])->toBeFalse()
            ->and($queryDenied['permission_denied'])->toBeTrue();
    }
});
