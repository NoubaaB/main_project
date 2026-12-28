<?php

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiToolCall;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\Corporal;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\FortnightActivity;
use App\Models\Role;
use App\Models\Section;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Team;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseCategory;
use App\Models\WarehouseTransfer;
use App\Models\WarehouseTransferCategory;
use App\Models\Workforce;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiAgentOrchestrator;
use App\Services\Ai\Agent\AiPermissionGuard;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\AiUiBlueprintService;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
    FishTypeWap::clearCachedRules();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * Create a user with exact role settings mirroring live DB role configs.
 *
 * @param array<int, string> $permissions
 */
function p2RoleUser(string $roleName, array $permissions, bool $isSuperAdmin = false, bool $isActive = true): User
{
    $role = Role::create([
        'name' => $roleName . ' ' . Str::random(6),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Bind a mocked Unsloth Studio UnslothClient into the Laravel container and reset orchestrator singleton.
 *
 * @param array<int, Response> $responses
 * @param array<int, array<string, mixed>> $history
 */
function p2BindMockLm(array $responses, array &$history = []): UnslothClient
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
        'http://192.168.1.160:8888',
        'http://192.168.1.160:8888/v1',
        'lmstudio-community/Qwen3.8-27B-GGUF',
        60
    );

    app()->instance(UnslothClient::class, $lm);
    app()->forgetInstance(AiAgentOrchestrator::class);

    return $lm;
}

/**
 * Standard Unsloth Studio /v1/models + /api/inference/status discovery pair with tool support enabled.
 *
 * @return array<int, Response>
 */
function p2UnslothDiscoveryResponses(string $modelId = 'lmstudio-community/Qwen3.8-27B-GGUF'): array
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
 * Build a single OpenAI SSE stream chunk.
 *
 * @param array<string, mixed> $delta
 * @param array<string, mixed>|null $usage
 */
function p2SseChunk(
    array $delta,
    ?string $finishReason = null,
    string $model = 'lmstudio-community/Qwen3.8-27B-GGUF',
    ?array $usage = null
): string {
    $event = [
        'id' => 'chatcmpl-p2-' . Str::random(6),
        'object' => 'chat.completion.chunk',
        'model' => $model,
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
 * Build a complete SSE stream response body for a round returning tool_calls.
 *
 * @param array<int, array{id: string, name: string, arguments: string}> $toolCalls
 */
function p2ToolCallsSseBody(array $toolCalls, string $reasoning = '', string $preface = ''): string
{
    $chunks = [];
    if ($reasoning !== '') {
        $chunks[] = p2SseChunk(['reasoning_content' => $reasoning]);
    }
    if ($preface !== '') {
        $chunks[] = p2SseChunk(['content' => $preface]);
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

    $chunks[] = p2SseChunk(['tool_calls' => $indexed], 'tool_calls');
    $chunks[] = "data: [DONE]\n\n";

    return implode('', $chunks);
}

/**
 * Build a complete SSE stream response body for a final synthesis answer.
 */
function p2FinalAnswerSseBody(string $content, string $reasoning = '', ?array $usage = null): string
{
    $chunks = [];
    if ($reasoning !== '') {
        $chunks[] = p2SseChunk(['reasoning_content' => $reasoning]);
    }
    $chunks[] = p2SseChunk(['content' => $content], 'stop', 'lmstudio-community/Qwen3.8-27B-GGUF', $usage);
    $chunks[] = "data: [DONE]\n\n";

    return implode('', $chunks);
}

/**
 * Parse raw SSE frames emitted by chatStream().
 *
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function p2ParseSse(string $raw): array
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
 * Seed realistic multi-module ERP data across Warehouses, Transfers, Charges, Invoices, Workforce, and Spare Parts.
 *
 * @return array<string, mixed>
 */
function p2SeedErpDataset(User $actor): array
{
    $whCat = WarehouseCategory::create(['name' => 'Zone Congélation Dakhla']);
    $companyWh = Warehouse::create([
        'name' => 'Chambre Froide Centrale A',
        'warehouse_category_id' => $whCat->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
        'is_carton_source' => false,
    ]);
    $secondWh = Warehouse::create([
        'name' => 'Chambre Froide Annexe B',
        'warehouse_category_id' => $whCat->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
        'is_carton_source' => false,
    ]);

    $family = FishFamily::create([
        'name_fr' => 'Pélagiques',
        'name_en' => 'Pelagics',
        'name_es' => 'Pelágicos',
    ]);
    $fish = FishType::create([
        'name_fr' => 'Sardine Entière',
        'name_en' => 'Whole Sardine',
        'name_es' => 'Sardina Entera',
        'name_in_invoice' => 'SARDINE',
        'fish_family_id' => $family->id,
    ]);

    $supplier = Supplier::create(['name' => 'Armement Atlantique Sud']);
    $client = Client::create(['name' => 'Export Iberica SL']);

    $balance = WarehouseBalance::create([
        'warehouse_id' => $companyWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fish->id,
        'reception_tracking_number' => 'LOT-SAR-2026-01',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(10)->toDateString(),
        'total_weight' => 5000,
        'remaining_weight' => 3800,
        'package_count' => 190,
        'unit_price' => 11.50,
        'total_price' => 57500,
        'source_type' => 'DetailCharge',
        'source_id' => 1,
        'is_finished' => false,
    ]);

    WarehouseTransferCategory::create(['name' => 'Transfert Inter-Chambres']);
    $transfer = WarehouseTransfer::create([
        'date' => now()->subDays(2)->toDateString(),
        'total_weight' => 1200,
        'transfer_tracking_number' => ['TR-2026-001'],
    ]);

    $chargeCat = ChargeCategory::create(['name' => 'Achats Matière Première']);
    $detailChargeCat = DetailChargeCategory::create([
        'name_fr' => 'Sardine Fraîche',
        'name_en' => 'Fresh Sardine',
        'name_es' => 'Sardina Fresca',
        'article_type' => 'text',
        'charge_category_id' => $chargeCat->id,
    ]);
    $charge = Charge::create([
        'date' => now()->subDays(5)->toDateString(),
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 5000,
        'total_price' => 57500,
        'allow_invoice' => true,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $detailChargeCat->id,
        'article_description' => 'Sardine Fraîche Lot 01',
        'weight' => 5000,
        'unit_price' => 11.50,
        'total_price' => 57500,
        'supplier_id' => $supplier->id,
    ]);

    $supplierInvoice = SupplierInvoice::create([
        'date' => now()->subDays(20)->toDateString(),
        'supplier_id' => $supplier->id,
        'tracking_numbers' => ['SUP-INV-2026-001'],
        'type_invoice' => 'local',
        'total_weight' => 5000,
        'total_price' => 57500,
    ]);

    $clientInvoice = ClientInvoice::create([
        'date' => now()->subDays(15)->toDateString(),
        'client_id' => $client->id,
        'tracking_numbers' => ['CLI-INV-2026-001'],
        'type_invoice' => 'export',
        'total_weight' => 3000,
        'total_price' => 75000,
    ]);

    $section = Section::create(['name' => 'Conditionnement & Tri', 'daily_price' => 180]);
    $corporal = Corporal::create(['full_name' => 'Hassan Chef Equipe', 'sex' => 'male', 'daily_price' => 200]);
    $team = Team::create([
        'name' => 'Équipe A Matin',
        'corporal_id' => $corporal->id,
    ]);
    $workforce = Workforce::create([
        'full_name' => 'Khadija Ouali',
        'matricule' => 'WF-2026-101',
        'sex' => 'female',
        'daily_price' => 130,
        'status' => 'active',
    ]);
    $fortnight = FortnightActivity::create([
        'workforce_id' => $workforce->id,
        'date' => now()->subDays(1)->toDateString(),
        'fortnight_period' => 'Q1',
        'section_id' => $section->id,
        'corporal_id' => null,
        'price' => 130,
        'is_fixed_price' => false,
    ]);

    $spWh = Warehouse::create([
        'name' => 'Magasin Pièces Technique',
        'warehouse_category_id' => $whCat->id,
        'stock_type' => 'spare_parts',
    ]);
    $spCat = SparePartCategory::create([
        'name_fr' => 'Compresseurs',
        'name_en' => 'Compressors',
        'name_es' => 'Compresores',
        'code' => 'CMP-' . uniqid(),
    ]);
    $sparePart = SparePart::create([
        'reference' => 'PR-CMP-001',
        'name' => 'Joint Compresseur Bitzer',
        'spare_part_category_id' => $spCat->id,
        'warehouse_id' => $spWh->id,
        'unit' => 'pcs',
        'current_stock' => 4,
        'min_stock' => 10,
        'unit_price' => 450,
    ]);
    SparePartMovement::create([
        'spare_part_id' => $sparePart->id,
        'type' => 'stock_in',
        'quantity' => 4,
        'quantity_delta' => 4,
        'stock_before' => 0,
        'stock_after' => 4,
        'unit_cost' => 450,
        'total_cost' => 1800,
        'date' => now()->subDay()->toDateString(),
        'user_id' => $actor->id,
    ]);

    return compact(
        'companyWh',
        'secondWh',
        'fish',
        'supplier',
        'client',
        'balance',
        'transfer',
        'charge',
        'supplierInvoice',
        'clientInvoice',
        'section',
        'corporal',
        'team',
        'workforce',
        'fortnight',
        'spWh',
        'spCat',
        'sparePart'
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. LIVE DB ROLE MATRIX (Super Admin, Admin, Observateur, Controle de Stock, Ressource Humaine)
// ─────────────────────────────────────────────────────────────────────────────

test('Super Admin and Admin roles get exact native tools (11 vs 13 with explicit BK) and full SQL/thinking visibility across SSE and history APIs', function () {
    $superAdmin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    $admin = p2RoleUser('admin', Role::allPermissionKeys(), isSuperAdmin: true);
    p2SeedErpDataset($superAdmin);

    $expectedSuperAdmin11 = [
        'query_erp_database',
        'warehouse_stock_overview',
        'article_wap_history',
        'client_wap_analytics',
        'invoice_settlement_summary',
        'spare_parts_inventory',
        'analyze_spreadsheet',
        'inspect_attachment',
        'app_navigation',
        'render_ui_blueprint',
        'list_soft_deleted_records',
    ];

    $expectedAll13 = array_merge($expectedSuperAdmin11, [
        'search_business_knowledge',
        'calculate_business_rule',
    ]);

    // 1. Super Admin (explicit ai.chat.view, no explicit BK opt-in) GET /api/ai/tools -> 11 tools
    Sanctum::actingAs($superAdmin);
    $saToolsRes = $this->getJson('/api/ai/tools')->assertOk();
    $saToolNames = collect($saToolsRes->json('tools'))->pluck('name')->all();
    expect($saToolsRes->json('count'))->toBe(11)
        ->and($saToolNames)->toEqualCanonicalizing($expectedSuperAdmin11);

    // 2. Admin (Role::allPermissionKeys() incl. explicit BK opt-in) GET /api/ai/tools -> all 13 tools
    Sanctum::actingAs($admin);
    $adminToolsRes = $this->getJson('/api/ai/tools')->assertOk();
    $adminToolNames = collect($adminToolsRes->json('tools'))->pluck('name')->all();
    expect($adminToolsRes->json('count'))->toBe(13)
        ->and($adminToolNames)->toEqualCanonicalizing($expectedAll13);

    // 3. Super Admin streaming chat receives full SQL & thinking events and full DB access (including spare_parts + users)
    $sseResponses = array_merge(p2UnslothDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'text/event-stream'], p2ToolCallsSseBody([
            [
                'id' => 'call_sa_sql_1',
                'name' => 'query_erp_database',
                'arguments' => json_encode(['mode' => 'query', 'table' => 'charges', 'limit' => 5]),
            ],
        ], 'Super admin CoT check')),
        new Response(200, ['Content-Type' => 'text/event-stream'], p2FinalAnswerSseBody(
            'Found 1 charge totaling 57,500 MAD.',
            'Synthesizing super admin answer',
            ['prompt_tokens' => 120, 'completion_tokens' => 45, 'total_tokens' => 165]
        )),
    ]);

    p2BindMockLm($sseResponses);
    Sanctum::actingAs($superAdmin);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Show recent charges',
        'thinking_mode' => 'high',
    ])->assertOk();

    $frames = p2ParseSse($streamRes->streamedContent());
    $events = array_column($frames, 'event');

    expect($events)->toContain('meta', 'stage', 'tool_start', 'tool_result', 'sql', 'thinking_delta', 'thinking_done', 'answer_delta', 'done');

    $meta = collect($frames)->firstWhere('event', 'meta')['data'];
    $sqlFrame = collect($frames)->firstWhere('event', 'sql')['data'];
    $doneFrame = collect($frames)->firstWhere('event', 'done')['data'];

    expect($meta['agent_mode'])->toBe('native_tools')
        ->and($meta['permissions']['view_sql'])->toBeTrue()
        ->and($meta['permissions']['view_thinking'])->toBeTrue()
        ->and($sqlFrame['tool_name'])->toBe('query_erp_database')
        ->and($sqlFrame['sql'])->toContain('charges')
        ->and($doneFrame['message']['reasoning'])->toContain('Super admin CoT check')
        ->and($doneFrame['message']['sql_queries'])->not->toBeEmpty()
        ->and($doneFrame['agent_run_id'])->not->toBeEmpty();

    // Super Admin can also inspect spare_parts and users via query_erp_database (sensitive cols scrubbed)
    $queryTool = app(AiToolRegistry::class)->get('query_erp_database');
    $spRes = $queryTool->execute($superAdmin, ['mode' => 'query', 'table' => 'spare_parts', 'limit' => 5]);
    $usrRes = $queryTool->execute($superAdmin, ['mode' => 'query', 'table' => 'users', 'limit' => 5]);
    expect($spRes['ok'])->toBeTrue()
        ->and($spRes['row_count'])->toBe(1)
        ->and($usrRes['ok'])->toBeTrue()
        ->and($usrRes['rows'][0])->not->toHaveKey('password')
        ->and($usrRes['rows'][0])->not->toHaveKey('remember_token');
});

test('Observateur gets 7 tools (no spare_parts_inventory), cannot query spare_parts/users, and SQL/thinking are strictly hidden everywhere', function () {
    $observateurPerms = [
        'dashboard.view',
        'user_statistics.view',
        'ai_prompt.view',
        'charges.view',
        'production.view',
        'quality_control.view',
        'shippings.view',
        'warehouses.view',
        'warehouse_transfers.view',
        'inventory.view',
        'workforce.view',
        'supplier_invoices.view',
        'client_invoices.view',
        'order_transfers.view',
    ];

    $observateur = p2RoleUser('Observateur', $observateurPerms);
    $otherUser = p2RoleUser('OtherUser', ['ai_prompt.view', 'charges.view']);
    p2SeedErpDataset($observateur);

    // Create an audit row for another user to verify Observateur cannot inspect other users' tool calls
    AiToolCall::create([
        'agent_run_id' => (string) Str::uuid(),
        'tool_call_id' => 'call_other_user_1',
        'user_id' => $otherUser->id,
        'actor_role' => 'OtherUser',
        'tool_name' => 'query_erp_database',
        'status' => AiToolCall::STATUS_SUCCESS,
        'permission_granted' => true,
        'result_summary' => ['ok' => true, 'sql' => 'SELECT * FROM charges'],
    ]);

    Sanctum::actingAs($observateur);
    $toolsRes = $this->getJson('/api/ai/tools')->assertOk();
    $names = collect($toolsRes->json('tools'))->pluck('name')->all();

    expect($toolsRes->json('count'))->toBe(10)
        ->and($names)->not->toContain('spare_parts_inventory')
        ->and($names)->toEqualCanonicalizing([
            'query_erp_database',
            'warehouse_stock_overview',
            'article_wap_history',
            'client_wap_analytics',
            'invoice_settlement_summary',
            'analyze_spreadsheet',
            'inspect_attachment',
            'app_navigation',
            'render_ui_blueprint',
            'list_soft_deleted_records',
        ]);

    // Cannot inspect or query spare_parts or users via query_erp_database
    $queryTool = app(AiToolRegistry::class)->get('query_erp_database');
    $schemaDenied = $queryTool->execute($observateur, [
        'mode' => 'describe_schema',
        'tables' => ['spare_parts', 'users'],
    ]);
    $querySpDenied = $queryTool->execute($observateur, ['mode' => 'query', 'table' => 'spare_parts', 'limit' => 5]);
    $queryUsrDenied = $queryTool->execute($observateur, ['mode' => 'query', 'table' => 'users', 'limit' => 5]);

    expect($schemaDenied['ok'])->toBeFalse()
        ->and($schemaDenied['permission_denied'])->toBeTrue()
        ->and($schemaDenied['denied_tables'])->toEqualCanonicalizing(['spare_parts', 'users'])
        ->and($querySpDenied['ok'])->toBeFalse()
        ->and($querySpDenied['permission_denied'])->toBeTrue()
        ->and($queryUsrDenied['ok'])->toBeFalse()
        ->and($queryUsrDenied['permission_denied'])->toBeTrue();

    // SSE stream hides sql & thinking_delta and strips SQL keys from tool_result, done, tool-calls, and conversationMessages
    $sseResponses = array_merge(p2UnslothDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'text/event-stream'], p2ToolCallsSseBody([
            [
                'id' => 'call_obs_1',
                'name' => 'query_erp_database',
                'arguments' => json_encode(['mode' => 'query', 'table' => 'charges', 'limit' => 5]),
            ],
        ], 'Secret reasoning that Observateur must NOT see')),
        new Response(200, ['Content-Type' => 'text/event-stream'], p2FinalAnswerSseBody(
            'There is 1 recorded charge totaling 57,500 MAD.',
            'Secret synthesis reasoning'
        )),
    ]);

    p2BindMockLm($sseResponses);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Summarize charges',
        'thinking_mode' => 'high',
    ])->assertOk();

    $frames = p2ParseSse($streamRes->streamedContent());
    $events = array_column($frames, 'event');

    expect($events)->not->toContain('sql')
        ->and($events)->not->toContain('thinking_delta')
        ->and($events)->toContain('meta', 'tool_start', 'tool_result', 'thinking_done', 'answer_delta', 'done');

    $meta = collect($frames)->firstWhere('event', 'meta')['data'];
    $toolResult = collect($frames)->firstWhere('event', 'tool_result')['data'];
    $thinkingDone = collect($frames)->firstWhere('event', 'thinking_done')['data'];
    $done = collect($frames)->firstWhere('event', 'done')['data'];

    expect($meta['permissions']['view_sql'])->toBeFalse()
        ->and($meta['permissions']['view_thinking'])->toBeFalse()
        ->and($meta['available_tools'])->not->toContain('spare_parts_inventory')
        ->and($thinkingDone['has_reasoning'])->toBeFalse()
        ->and($done['message']['reasoning'])->toBeNull()
        ->and($done['message']['sql_queries'])->toBe([])
        ->and(array_key_exists('sql', $toolResult['result_summary'] ?? []))->toBeFalse()
        ->and(array_key_exists('executed_sql', $toolResult['result_summary'] ?? []))->toBeFalse();

    // GET /api/ai/tool-calls: scoped to own user_id even if ?user_id=$otherUser->id is passed, and SQL keys hidden
    $tcRes = $this->getJson('/api/ai/tool-calls?user_id=' . $otherUser->id)->assertOk();
    $tcIds = collect($tcRes->json('tool_calls'))->pluck('tool_call_id')->all();
    expect($tcIds)->toContain('call_obs_1')
        ->and($tcIds)->not->toContain('call_other_user_1');
    expect($tcRes->json('tool_calls.0.result_summary'))->not->toHaveKeys(['sql', 'executed_sql', 'sql_summary', 'query']);

    // GET /api/ai/conversations/{id}/messages hides reasoning and sql_queries
    $convId = $done['conversation_id'];
    $msgsRes = $this->getJson("/api/ai/conversations/{$convId}/messages")->assertOk();
    $assistantMsg = collect($msgsRes->json('messages'))->firstWhere('role', 'assistant');
    expect($assistantMsg['reasoning'])->toBeNull()
        ->and($assistantMsg['sql_queries'])->toBe([])
        ->and($assistantMsg['agent_run_id'])->toBe($done['agent_run_id'])
        ->and($assistantMsg['tool_calls'])->toHaveCount(1);
});

test('Controle de Stock receives 403 without ai_prompt.view and strict warehouse/transfer-only scope with ai_prompt.view', function () {
    $stockPermsWithoutAi = [
        'dashboard.view',
        'warehouses.view',
        'warehouses.create',
        'warehouses.edit',
        'warehouses.delete',
        'warehouses.storage_invoices',
        'warehouses.sejour_rates',
        'warehouse_transfers.view',
        'warehouse_transfers.create',
        'warehouse_transfers.edit',
        'warehouse_transfers.delete',
    ];

    $stockNoAi = p2RoleUser('Controle de Stock NoAI', $stockPermsWithoutAi);
    Sanctum::actingAs($stockNoAi);
    $this->getJson('/api/ai/tools')->assertStatus(403);
    $this->getJson('/api/ai/tool-calls')->assertStatus(403);
    $this->postJson('/api/ai/chat', ['message' => 'Stock overview'])->assertStatus(403);
    $this->post('/api/ai/chat/stream', ['message' => 'Stock overview'])->assertStatus(403);

    $stockWithAi = p2RoleUser('Controle de Stock', array_merge(['ai_prompt.view'], $stockPermsWithoutAi));
    p2SeedErpDataset($stockWithAi);

    Sanctum::actingAs($stockWithAi);
    $toolsRes = $this->getJson('/api/ai/tools')->assertOk();
    $toolNames = collect($toolsRes->json('tools'))->pluck('name')->all();

    expect($toolsRes->json('count'))->toBe(9)
        ->and($toolNames)->toEqualCanonicalizing([
            'warehouse_stock_overview',
            'article_wap_history',
            'client_wap_analytics',
            'query_erp_database',
            'analyze_spreadsheet',
            'inspect_attachment',
            'app_navigation',
            'render_ui_blueprint',
            'list_soft_deleted_records',
        ])
        ->and($toolNames)->not->toContain('invoice_settlement_summary')
        ->and($toolNames)->not->toContain('spare_parts_inventory');

    $registry = app(AiToolRegistry::class);
    $guard = app(AiPermissionGuard::class);

    // Allowed tool executions
    expect($registry->get('warehouse_stock_overview')->execute($stockWithAi, ['scope' => 'company'])['ok'])->toBeTrue()
        ->and($registry->get('article_wap_history')->execute($stockWithAi, ['article_name' => 'Whole Sardine'])['ok'])->toBeTrue()
        ->and($registry->get('client_wap_analytics')->execute($stockWithAi, ['data_source' => 'all'])['ok'])->toBeTrue()
        ->and($registry->get('app_navigation')->execute($stockWithAi, ['query' => 'warehouse'])['ok'])->toBeTrue()
        ->and($registry->get('render_ui_blueprint')->execute($stockWithAi, [
            'components' => [['type' => 'kpi_cards', 'cards' => [['label' => 'Stock', 'value' => 3800, 'unit' => 'kg']]]],
        ])['ok'])->toBeTrue();

    // Allowed warehouse/transfer/reference query_erp_database tables
    $queryTool = $registry->get('query_erp_database');
    expect($queryTool->execute($stockWithAi, ['mode' => 'query', 'table' => 'warehouses', 'limit' => 5])['ok'])->toBeTrue()
        ->and($queryTool->execute($stockWithAi, ['mode' => 'query', 'table' => 'warehouse_transfers', 'limit' => 5])['ok'])->toBeTrue()
        ->and($queryTool->execute($stockWithAi, ['mode' => 'query', 'table' => 'fish_types', 'limit' => 5])['ok'])->toBeTrue();

    // Denied tables & denied tools
    expect($queryTool->execute($stockWithAi, ['mode' => 'query', 'table' => 'charges', 'limit' => 5])['permission_denied'])->toBeTrue()
        ->and($queryTool->execute($stockWithAi, ['mode' => 'query', 'table' => 'supplier_invoices', 'limit' => 5])['permission_denied'])->toBeTrue()
        ->and($queryTool->execute($stockWithAi, ['mode' => 'query', 'table' => 'spare_parts', 'limit' => 5])['permission_denied'])->toBeTrue()
        ->and($guard->canExecuteTool($stockWithAi, $registry->get('invoice_settlement_summary'))['allowed'])->toBeFalse()
        ->and($guard->canExecuteTool($stockWithAi, $registry->get('spare_parts_inventory'))['allowed'])->toBeFalse();

    // Orchestrator enforces denial and writes status='denied' when LLM tries to call invoice_settlement_summary or spare_parts_inventory
    $lm = p2BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => 'call_denied_inv', 'type' => 'function', 'function' => ['name' => 'invoice_settlement_summary', 'arguments' => '{"side":"both"}']],
                        ['id' => 'call_denied_sp', 'type' => 'function', 'function' => ['name' => 'spare_parts_inventory', 'arguments' => '{"mode":"summary"}']],
                    ],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Access denied for invoices and spare parts.']]],
        ])),
    ]);

    $runRes = app(AiAgentOrchestrator::class)->run($stockWithAi, [['role' => 'user', 'content' => 'Check invoices & spare parts']], 'lmstudio-community/Qwen3.8-27B-GGUF');
    expect($runRes['tool_calls'])->toHaveCount(2)
        ->and($runRes['tool_calls'][0]['status'])->toBe(AiToolCall::STATUS_DENIED)
        ->and($runRes['tool_calls'][1]['status'])->toBe(AiToolCall::STATUS_DENIED);
});

test('Ressource Humaine receives 403 without ai_prompt.view and strict workforce-only scope with ai_prompt.view', function () {
    $hrPermsWithoutAi = [
        'dashboard.view',
        'workforce.view',
        'workforce.manage',
        'workforce.create',
        'workforce.edit',
        'workforce.delete',
        'workforce.corporals',
        'workforce.teams',
        'workforce.sections',
        'workforce.fortnight',
        'workforce.absence',
        'workforce.statistics',
    ];

    $hrNoAi = p2RoleUser('Ressource Humaine NoAI', $hrPermsWithoutAi);
    Sanctum::actingAs($hrNoAi);
    $this->getJson('/api/ai/tools')->assertStatus(403);
    $this->getJson('/api/ai/tool-calls')->assertStatus(403);
    $this->postJson('/api/ai/chat', ['message' => 'List workers'])->assertStatus(403);
    $this->post('/api/ai/chat/stream', ['message' => 'List workers'])->assertStatus(403);

    $hrWithAi = p2RoleUser('Ressource Humaine', array_merge(['ai_prompt.view'], $hrPermsWithoutAi));
    p2SeedErpDataset($hrWithAi);

    Sanctum::actingAs($hrWithAi);
    $toolsRes = $this->getJson('/api/ai/tools')->assertOk();
    $toolNames = collect($toolsRes->json('tools'))->pluck('name')->all();

    expect($toolsRes->json('count'))->toBe(6)
        ->and($toolNames)->toEqualCanonicalizing([
            'query_erp_database',
            'analyze_spreadsheet',
            'inspect_attachment',
            'app_navigation',
            'render_ui_blueprint',
            'list_soft_deleted_records',
        ]);

    $registry = app(AiToolRegistry::class);
    $guard = app(AiPermissionGuard::class);
    $queryTool = $registry->get('query_erp_database');

    // Allowed workforce tables
    foreach (['workforces', 'sections', 'corporals', 'teams', 'fortnight_activities'] as $allowedTable) {
        $res = $queryTool->execute($hrWithAi, ['mode' => 'query', 'table' => $allowedTable, 'limit' => 5]);
        expect($res['ok'])->toBeTrue("Expected HR to query {$allowedTable}");
    }

    // Allowed app_navigation & render_ui_blueprint
    expect($registry->get('app_navigation')->execute($hrWithAi, ['query' => 'workforce'])['ok'])->toBeTrue()
        ->and($registry->get('render_ui_blueprint')->execute($hrWithAi, [
            'components' => [['type' => 'kpi_cards', 'cards' => [['label' => 'Active Staff', 'value' => 1]]]],
        ])['ok'])->toBeTrue();

    // Denied 5 specialized tools
    foreach ([
        'warehouse_stock_overview',
        'article_wap_history',
        'client_wap_analytics',
        'invoice_settlement_summary',
        'spare_parts_inventory',
    ] as $deniedTool) {
        expect($guard->canExecuteTool($hrWithAi, $registry->get($deniedTool))['allowed'])->toBeFalse("Expected HR denied {$deniedTool}");
    }

    // Denied tables via query_erp_database
    foreach (['charges', 'shippings', 'users'] as $deniedTable) {
        $res = $queryTool->execute($hrWithAi, ['mode' => 'query', 'table' => $deniedTable, 'limit' => 5]);
        expect($res['ok'])->toBeFalse()
            ->and($res['permission_denied'])->toBeTrue();
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. CROSS-MODULE JOIN BLOCKING, SUB-MODULE ISOLATION & HISTORY REVOCATION
// ─────────────────────────────────────────────────────────────────────────────

test('query_erp_database blocks cross-module joins into unauthorized tables and logs status=denied', function () {
    $user = p2RoleUser('StockOnly', ['ai_prompt.view', 'warehouses.view']);
    p2SeedErpDataset($user);

    $unauthorizedJoinTargets = [
        ['primary' => 'warehouses', 'join' => 'charges', 'first' => 'warehouses.id', 'second' => 'charges.id'],
        ['primary' => 'suppliers', 'join' => 'supplier_invoices', 'first' => 'suppliers.id', 'second' => 'supplier_invoices.supplier_id'],
        ['primary' => 'suppliers', 'join' => 'users', 'first' => 'suppliers.id', 'second' => 'users.id'],
        ['primary' => 'warehouses', 'join' => 'password_reset_logs', 'first' => 'warehouses.id', 'second' => 'password_reset_logs.id'],
    ];

    $responses = [];
    foreach ($unauthorizedJoinTargets as $idx => $target) {
        $responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_xjoin_' . ($idx + 1),
                        'type' => 'function',
                        'function' => [
                            'name' => 'query_erp_database',
                            'arguments' => json_encode([
                                'mode' => 'query',
                                'table' => $target['primary'],
                                'joins' => [[
                                    'table' => $target['join'],
                                    'first' => $target['first'],
                                    'second' => $target['second'],
                                    'type' => 'left',
                                ]],
                                'limit' => 5,
                            ]),
                        ],
                    ]],
                ],
            ]],
        ]));
    }
    $responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Blocked cross-module joins.']]],
    ]));

    p2BindMockLm($responses);
    $run = app(AiAgentOrchestrator::class)->run($user, [['role' => 'user', 'content' => 'Attempt cross joins']], 'lmstudio-community/Qwen3.8-27B-GGUF');

    expect($run['tool_calls'])->toHaveCount(4);
    foreach ($run['tool_calls'] as $tc) {
        expect($tc['status'])->toBe(AiToolCall::STATUS_DENIED)
            ->and($tc['permission_granted'])->toBeFalse();
    }

    $dbRows = AiToolCall::where('agent_run_id', $run['agent_run_id'])->get();
    expect($dbRows)->toHaveCount(4);
    foreach ($dbRows as $row) {
        expect($row->status)->toBe(AiToolCall::STATUS_DENIED)
            ->and($row->error_message)->toContain('Permission denied');
    }
});

test('invoice_settlement_summary enforces strict supplier vs client sub-module permission isolation', function () {
    $supplierOnlyUser = p2RoleUser('SupplierAcct', ['ai_prompt.view', 'supplier_invoices.view']);
    p2SeedErpDataset($supplierOnlyUser);

    $tool = app(AiToolRegistry::class)->get('invoice_settlement_summary');

    // Direct execution: supplier succeeds, client returns permission_denied=true
    $supRes = $tool->execute($supplierOnlyUser, ['side' => 'supplier']);
    $cliRes = $tool->execute($supplierOnlyUser, ['side' => 'client']);
    expect($supRes['ok'])->toBeTrue()
        ->and($cliRes['ok'])->toBeFalse()
        ->and($cliRes['permission_denied'])->toBeTrue()
        ->and($cliRes['denied_sides'])->toContain('client');

    // Orchestrator execution logs status='denied' when side='client' is attempted
    p2BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_cli_inv_denied',
                        'type' => 'function',
                        'function' => ['name' => 'invoice_settlement_summary', 'arguments' => '{"side":"client"}'],
                    ]],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Client invoices are restricted.']]],
        ])),
    ]);

    $run = app(AiAgentOrchestrator::class)->run($supplierOnlyUser, [['role' => 'user', 'content' => 'Show client invoices']], 'lmstudio-community/Qwen3.8-27B-GGUF');
    expect($run['tool_calls'][0]['status'])->toBe(AiToolCall::STATUS_DENIED)
        ->and($run['tool_calls'][0]['error_message'])->toContain('client');
});

test('conversation history redacts prior assistant turns referencing revoked permissions in outgoing LLM messages', function () {
    $role = Role::create([
        'name' => 'Revocable Role ' . Str::random(5),
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view', 'warehouses.view'],
    ]);
    $user = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    p2SeedErpDataset($user);

    $history = [];
    p2BindMockLm(array_merge(p2UnslothDiscoveryResponses(), [
        // Turn 1 Round 1: query charges
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_rev_t1',
                        'type' => 'function',
                        'function' => ['name' => 'query_erp_database', 'arguments' => '{"mode":"query","table":"charges","limit":5}'],
                    ]],
                ],
            ]],
        ])),
        // Turn 1 Round 2: answer referencing charges
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Confidential charge total is 57,500 MAD from Armement Atlantique Sud.']]],
        ])),
        // Turn 2 (after charges.view revoked): direct response
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Here is your warehouse stock summary only.']]],
        ])),
    ]), $history);

    Sanctum::actingAs($user);

    // Turn 1 while user has charges.view
    $t1 = $this->postJson('/api/ai/chat', [
        'message' => 'What are our recent charges?',
        'incognito' => false,
    ])->assertOk();

    $convId = $t1->json('conversation_id');
    expect($t1->json('answer'))->toContain('57,500 MAD');

    // Revoke charges.view on the role and refresh user relation
    $role->update(['permissions' => ['ai_prompt.view', 'warehouses.view']]);
    $user->refresh();
    Sanctum::actingAs($user);

    // Turn 2 on the same conversation
    $this->postJson('/api/ai/chat', [
        'conversation_id' => $convId,
        'message' => 'Now tell me about our warehouses',
        'incognito' => false,
    ])->assertOk();

    // Find the Turn 2 outgoing chat/completions request payload
    $turn2ChatReq = collect($history)
        ->filter(fn (array $entry) => str_contains((string) $entry['request']->getUri(), '/chat/completions'))
        ->last();
    $turn2Payload = json_decode((string) $turn2ChatReq['request']->getBody(), true);
    $assistantHistMsgs = collect($turn2Payload['messages'])->where('role', 'assistant')->values();

    expect($assistantHistMsgs)->toHaveCount(1)
        ->and($assistantHistMsgs[0]['content'])->toContain('omitted due to updated permission scope')
        ->and($assistantHistMsgs[0]['content'])->not->toContain('57,500 MAD');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. PARALLEL TOOLS, MULTI-ROUND + UI BLUEPRINT, SSE & SYNC CHAT, HISTORY TURN 2
// ─────────────────────────────────────────────────────────────────────────────

test('parallel function calling + multi-round render_ui_blueprint works end-to-end across chatStream(), chat(), Turn 2, and tool-calls API', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    p2SeedErpDataset($admin);

    $uiBlueprintPayload = [
        'components' => [
            [
                'type' => 'kpi_cards',
                'title' => 'Warehouse KPIs',
                'cards' => [
                    ['label' => 'Company Stock', 'value' => 3800, 'unit' => 'kg'],
                ],
            ],
            [
                'type' => 'apex_chart',
                'title' => 'Stock by Warehouse',
                'chart_type' => 'bar',
                'categories' => ['Chambre Froide Centrale A'],
                'series' => [['name' => 'Stock (kg)', 'data' => [3800]]],
            ],
            [
                'type' => 'data_table',
                'title' => 'Lots in Stock',
                'columns' => [
                    ['key' => 'lot', 'label' => 'Lot'],
                    ['key' => 'kg', 'label' => 'Weight (kg)'],
                ],
                'rows' => [
                    ['lot' => 'LOT-SAR-2026-01', 'kg' => 3800],
                ],
            ],
            [
                'type' => 'route_buttons',
                'title' => 'Quick Actions',
                'buttons' => [
                    ['label' => 'Open Warehouses', 'route_path' => '/warehouses/company'],
                ],
            ],
        ],
    ];

    // --- PART A: chatStream() with Round 1 (2 parallel tools) -> Round 2 (render_ui_blueprint) -> Round 3 (synthesis) -> Turn 2 ---
    $streamHistory = [];
    p2BindMockLm(array_merge(p2UnslothDiscoveryResponses(), [
        // Turn 1, Round 1: parallel tool calls
        new Response(200, ['Content-Type' => 'text/event-stream'], p2ToolCallsSseBody([
            [
                'id' => 'call_par_wh',
                'name' => 'warehouse_stock_overview',
                'arguments' => json_encode(['scope' => 'company']),
            ],
            [
                'id' => 'call_par_nav',
                'name' => 'app_navigation',
                'arguments' => json_encode(['query' => 'warehouses']),
            ],
        ], 'Calling warehouse overview and route navigation in parallel')),
        // Turn 1, Round 2: render_ui_blueprint
        new Response(200, ['Content-Type' => 'text/event-stream'], p2ToolCallsSseBody([
            [
                'id' => 'call_ui_bp',
                'name' => 'render_ui_blueprint',
                'arguments' => json_encode($uiBlueprintPayload),
            ],
        ], 'Rendering visual dashboard blocks')),
        // Turn 1, Round 3: final synthesis
        new Response(200, ['Content-Type' => 'text/event-stream'], p2FinalAnswerSseBody(
            'Central Warehouse A currently holds **3,800 kg** of Whole Sardine across lot LOT-SAR-2026-01.',
            'Finalizing answer',
            ['prompt_tokens' => 250, 'completion_tokens' => 60, 'total_tokens' => 310]
        )),
        // Turn 2 follow-up on same conversation
        new Response(200, ['Content-Type' => 'text/event-stream'], p2FinalAnswerSseBody(
            'Follow-up confirmed: lot LOT-SAR-2026-01 remains in Chambre Froide Centrale A.'
        )),
    ]), $streamHistory);

    Sanctum::actingAs($admin);
    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Give me a cold-storage overview with charts and navigation',
        'thinking_mode' => 'medium',
    ])->assertOk();

    $frames = p2ParseSse($streamRes->streamedContent());
    $events = array_column($frames, 'event');

    // Verify SSE event ordering & presence: meta -> stage -> tool_start -> tool_result -> ui -> answer_delta -> done
    $metaIdx = array_search('meta', $events, true);
    $firstStageIdx = array_search('stage', $events, true);
    $firstToolStartIdx = array_search('tool_start', $events, true);
    $firstToolResultIdx = array_search('tool_result', $events, true);
    $uiIdx = array_search('ui', $events, true);
    $answerIdx = array_search('answer_delta', $events, true);
    $doneIdx = array_search('done', $events, true);

    expect($metaIdx)->not->toBeFalse()
        ->and($firstStageIdx)->toBeGreaterThan($metaIdx)
        ->and($firstToolStartIdx)->toBeGreaterThan($firstStageIdx)
        ->and($firstToolResultIdx)->toBeGreaterThan($firstToolStartIdx)
        ->and($uiIdx)->toBeGreaterThan($firstToolResultIdx)
        ->and($answerIdx)->toBeGreaterThan($uiIdx)
        ->and($doneIdx)->toBeGreaterThan($answerIdx);

    $done = collect($frames)->firstWhere('event', 'done')['data'];
    $runId = $done['agent_run_id'];
    $convId = $done['conversation_id'];
    $assistantMsgId = $done['assistant_message_id'];

    expect($done['ok'])->toBeTrue()
        ->and($done['agent_mode'])->toBe('native_tools')
        ->and($done['tool_calls'])->toHaveCount(3)
        ->and($done['message']['ui_components'])->toHaveCount(4);

    // Single agent_run_id, unique tool_call_id, ai_message_id attached
    $auditRows = AiToolCall::where('agent_run_id', $runId)->orderBy('id')->get();
    expect($auditRows)->toHaveCount(3)
        ->and($auditRows->pluck('tool_call_id')->unique()->count())->toBe(3)
        ->and($auditRows->pluck('ai_message_id')->unique()->all())->toBe([$assistantMsgId])
        ->and($auditRows->pluck('round_number')->all())->toBe([1, 1, 2])
        ->and($auditRows->pluck('status')->unique()->all())->toBe([AiToolCall::STATUS_SUCCESS]);

    // GET /api/ai/tool-calls?agent_run_id=... returns full lifecycle history
    $historyRes = $this->getJson("/api/ai/tool-calls?agent_run_id={$runId}&conversation_id={$convId}&status=success")->assertOk();
    expect($historyRes->json('meta.total'))->toBe(3)
        ->and(collect($historyRes->json('tool_calls'))->pluck('tool_name')->all())
        ->toEqualCanonicalizing(['warehouse_stock_overview', 'app_navigation', 'render_ui_blueprint']);

    // Turn 2 follow-up with history
    $turn2Stream = $this->post('/api/ai/chat/stream', [
        'conversation_id' => $convId,
        'message' => 'Which lot was that again?',
    ])->assertOk();
    $turn2Done = collect(p2ParseSse($turn2Stream->streamedContent()))->firstWhere('event', 'done')['data'];
    expect($turn2Done['conversation_id'])->toBe($convId)
        ->and($turn2Done['message']['content'])->toContain('LOT-SAR-2026-01');

    // --- PART B: synchronous chat() with parallel Round 1 + render_ui_blueprint Round 2 + synthesis ---
    p2BindMockLm(array_merge(p2UnslothDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => 'call_sync_wh', 'type' => 'function', 'function' => ['name' => 'warehouse_stock_overview', 'arguments' => '{"scope":"company"}']],
                        ['id' => 'call_sync_q', 'type' => 'function', 'function' => ['name' => 'query_erp_database', 'arguments' => '{"mode":"query","table":"warehouse_transfers","limit":5}']],
                    ],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => 'call_sync_ui', 'type' => 'function', 'function' => ['name' => 'render_ui_blueprint', 'arguments' => json_encode($uiBlueprintPayload)]],
                    ],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => 'Sync chat summary: 3,800 kg in stock and 1 transfer recorded.'],
            ]],
        ])),
    ]));

    $syncRes = $this->postJson('/api/ai/chat', [
        'message' => 'Sync warehouse and transfer report',
    ])->assertOk();

    expect($syncRes->json('ok'))->toBeTrue()
        ->and($syncRes->json('agent_mode'))->toBe('native_tools')
        ->and($syncRes->json('tool_calls'))->toHaveCount(3)
        ->and($syncRes->json('ui_components'))->toHaveCount(4)
        ->and($syncRes->json('answer'))->toContain('3,800 kg')
        ->and(AiToolCall::where('agent_run_id', $syncRes->json('agent_run_id'))->where('ai_message_id', $syncRes->json('assistant_message_id'))->count())->toBe(3);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. VALIDATION ERROR, DUPLICATE BLOCKING, MAX_ROUNDS=6, TIMEOUT, SCRUBBING, CANCEL & INCOGNITO
// ─────────────────────────────────────────────────────────────────────────────

test('handles invalid tool JSON/args (validation_error) and duplicate-call blocking (duplicate_blocked) cleanly', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    p2SeedErpDataset($admin);

    p2BindMockLm([
        // Round 1: invalid JSON + invalid argument value + valid call
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => 'call_bad_json', 'type' => 'function', 'function' => ['name' => 'warehouse_stock_overview', 'arguments' => '{invalid-json']],
                        ['id' => 'call_bad_arg', 'type' => 'function', 'function' => ['name' => 'warehouse_stock_overview', 'arguments' => '{"scope":"invalid_scope"}']],
                        ['id' => 'call_valid_1', 'type' => 'function', 'function' => ['name' => 'warehouse_stock_overview', 'arguments' => '{"scope":"company"}']],
                    ],
                ],
            ]],
        ])),
        // Round 2: identical tool call + args with new tool_call_id -> duplicate_blocked (proves non-unique (agent_run_id, call_signature) index)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => 'call_dup_round2', 'type' => 'function', 'function' => ['name' => 'warehouse_stock_overview', 'arguments' => '{"scope":"company"}']],
                    ],
                ],
            ]],
        ])),
        // Round 3: synthesis
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Recovered after validation and duplicate guard.']]],
        ])),
    ]);

    $run = app(AiAgentOrchestrator::class)->run($admin, [['role' => 'user', 'content' => 'Test validation & dupes']], 'lmstudio-community/Qwen3.8-27B-GGUF');

    expect($run['tool_calls'])->toHaveCount(4)
        ->and($run['tool_calls'][0]['status'])->toBe(AiToolCall::STATUS_VALIDATION_ERROR)
        ->and($run['tool_calls'][1]['status'])->toBe(AiToolCall::STATUS_VALIDATION_ERROR)
        ->and($run['tool_calls'][2]['status'])->toBe(AiToolCall::STATUS_SUCCESS)
        ->and($run['tool_calls'][3]['status'])->toBe(AiToolCall::STATUS_DUPLICATE_BLOCKED);

    // Verify 2 rows share identical (agent_run_id, call_signature) in DB (non-unique index)
    $validSig = AiToolCall::where('agent_run_id', $run['agent_run_id'])->where('tool_call_id', 'call_valid_1')->value('call_signature');
    $dupSig = AiToolCall::where('agent_run_id', $run['agent_run_id'])->where('tool_call_id', 'call_dup_round2')->value('call_signature');
    expect($validSig)->toBe($dupSig)
        ->and(AiToolCall::where('agent_run_id', $run['agent_run_id'])->where('call_signature', $validSig)->count())->toBe(2);
});

test('bounds agent loop to MAX_ROUNDS=6 and performs final synthesis without tools', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    p2SeedErpDataset($admin);

    $history = [];
    $responses = [];
    for ($r = 1; $r <= AiAgentOrchestrator::MAX_ROUNDS; $r++) {
        $responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => "call_bound_{$r}",
                        'type' => 'function',
                        'function' => [
                            'name' => 'app_navigation',
                            'arguments' => json_encode(['query' => "step {$r}"]),
                        ],
                    ]],
                ],
            ]],
        ]));
    }
    // 7th call: synthesis without tools
    $responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Final synthesis after 6 bounded rounds.']]],
    ]));

    p2BindMockLm($responses, $history);
    $run = app(AiAgentOrchestrator::class)->run($admin, [['role' => 'user', 'content' => 'Loop forever']], 'lmstudio-community/Qwen3.8-27B-GGUF');

    expect($run['rounds'])->toBe(AiAgentOrchestrator::MAX_ROUNDS)
        ->and($run['tool_calls'])->toHaveCount(AiAgentOrchestrator::MAX_ROUNDS)
        ->and($run['content'])->toBe('Final synthesis after 6 bounded rounds.')
        ->and($history)->toHaveCount(AiAgentOrchestrator::MAX_ROUNDS + 1);

    // 7th synthesis request must omit `tools`
    $lastReqBody = json_decode((string) $history[AiAgentOrchestrator::MAX_ROUNDS]['request']->getBody(), true);
    expect(array_key_exists('tools', $lastReqBody))->toBeFalse();
});

test('tool timeout logs status=timeout and scrubs secrets, emails, phones, and raw DB dumps from audit logs', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);

    $timeoutTool = new class implements AiToolInterface {
        public function name(): string
        {
            return 'slow_timeout_probe';
        }
        public function description(): string
        {
            return 'Simulated timeout & secret scrubbing probe.';
        }
        public function parametersSchema(): array
        {
            return ['type' => 'object', 'properties' => ['email' => ['type' => 'string'], 'note' => ['type' => 'string']]];
        }
        public function requiredPermissions(): array
        {
            return [];
        }
        public function isReadOnly(): bool
        {
            return true;
        }
        public function timeoutSeconds(): int
        {
            return 1;
        }
        public function validateArguments(array $arguments): array
        {
            return ['valid' => true, 'arguments' => $arguments, 'errors' => []];
        }
        public function execute(User $user, array $validatedArguments, array $context = []): array
        {
            throw new \RuntimeException(
                'Query timeout max_statement_time exceeded using sk-secret1234567890 Bearer tok_live_abc123 password=MySecret99 for admin@villamar.ma or +212 612-345-678 / 0612345678'
            );
        }
    };

    $registry = new AiToolRegistry(app(AiPermissionGuard::class));
    $registry->register($timeoutTool);

    $logger = app(AiToolExecutionLogger::class);
    $summaryWithRawRows = $logger->sanitizeResultSummary([
        'ok' => true,
        'row_count' => 2,
        'rows' => [
            ['id' => 1, 'email' => 'secret@villamar.ma', 'total_price' => 99999],
            ['id' => 2, 'email' => 'other@villamar.ma', 'total_price' => 11111],
        ],
        'tables_referenced' => ['charges'],
    ]);
    expect($summaryWithRawRows)->not->toHaveKey('rows')
        ->and($summaryWithRawRows['row_count'])->toBe(2)
        ->and($summaryWithRawRows['columns'])->toBe(['id', 'email', 'total_price'])
        ->and($summaryWithRawRows['tables_referenced'])->toBe(['charges']);

    $lm = p2BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_timeout_scrub_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'slow_timeout_probe',
                            'arguments' => json_encode([
                                'email' => 'leaked@villamar.ma',
                                'note' => 'Call +212612345678 with sk-abcd12345678',
                            ]),
                        ],
                    ]],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Tool timed out safely.']]],
        ])),
    ]);

    $orchestrator = new AiAgentOrchestrator(
        $lm,
        $registry,
        app(AiPermissionGuard::class),
        $logger,
        app(AiUiBlueprintService::class)
    );

    $run = $orchestrator->run($admin, [['role' => 'user', 'content' => 'Run timeout probe']], 'lmstudio-community/Qwen3.8-27B-GGUF');
    $row = AiToolCall::where('agent_run_id', $run['agent_run_id'])->firstOrFail();

    expect($row->status)->toBe(AiToolCall::STATUS_TIMEOUT)
        ->and($row->error_message)->not->toContain('sk-secret1234567890')
        ->and($row->error_message)->not->toContain('tok_live_abc123')
        ->and($row->error_message)->not->toContain('MySecret99')
        ->and($row->error_message)->not->toContain('admin@villamar.ma')
        ->and($row->error_message)->not->toContain('612-345-678')
        ->and($row->error_message)->not->toContain('0612345678')
        ->and($row->error_message)->toContain('[REDACTED]')
        ->and($row->arguments['email'])->toBe('[REDACTED]')
        ->and($row->arguments['note'])->not->toContain('612345678')
        ->and($row->arguments['note'])->not->toContain('sk-abcd12345678');
});

test('cancellation (shouldAbort), incomplete execution lookup (incomplete_only=1 & AiToolCall::incomplete()), and incognito runs work accurately', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    p2SeedErpDataset($admin);

    // 1. Cooperative cancellation via shouldAbort after Round 1 first tool call
    p2BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => 'call_abort_1', 'type' => 'function', 'function' => ['name' => 'app_navigation', 'arguments' => '{"query":"charges"}']],
                        ['id' => 'call_abort_2', 'type' => 'function', 'function' => ['name' => 'app_navigation', 'arguments' => '{"query":"warehouses"}']],
                    ],
                ],
            ]],
        ])),
    ]);

    $abortCalls = 0;
    $abortedRun = app(AiAgentOrchestrator::class)->run(
        $admin,
        [['role' => 'user', 'content' => 'Run and cancel']],
        'lmstudio-community/Qwen3.8-27B-GGUF',
        [],
        [
            'shouldAbort' => function () use (&$abortCalls): bool {
                $abortCalls++;
                // Abort right before second tool call in loop
                return $abortCalls >= 4;
            },
        ]
    );

    expect($abortedRun['aborted'])->toBeTrue()
        ->and($abortedRun['ok'])->toBeFalse()
        ->and($abortedRun['finish_reason'])->toBe('aborted')
        ->and($abortedRun['tool_calls'])->toHaveCount(1);

    // 2. Incomplete execution lookup via AiToolCall::incomplete() and GET /api/ai/tool-calls?incomplete_only=1
    $incompleteRunId = (string) Str::uuid();
    AiToolCall::create([
        'agent_run_id' => $incompleteRunId,
        'tool_call_id' => 'call_hung_running',
        'user_id' => $admin->id,
        'tool_name' => 'query_erp_database',
        'status' => AiToolCall::STATUS_RUNNING,
        'started_at' => now()->subSeconds(30),
    ]);
    AiToolCall::create([
        'agent_run_id' => $incompleteRunId,
        'tool_call_id' => 'call_hung_pending',
        'user_id' => $admin->id,
        'tool_name' => 'warehouse_stock_overview',
        'status' => AiToolCall::STATUS_PENDING,
    ]);

    expect(AiToolCall::incomplete()->forRun($incompleteRunId)->count())->toBe(2);

    Sanctum::actingAs($admin);
    $incRes = $this->getJson("/api/ai/tool-calls?incomplete_only=1&agent_run_id={$incompleteRunId}")->assertOk();
    expect($incRes->json('meta.total'))->toBe(2)
        ->and(collect($incRes->json('tool_calls'))->pluck('status')->all())
        ->toEqualCanonicalizing(['running', 'pending']);

    // 3. Incognito run persists zero ai_conversations / ai_messages, while recording incognito=true ai_tool_calls grouped by agent_run_id
    p2BindMockLm(array_merge(p2UnslothDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_incog_1',
                        'type' => 'function',
                        'function' => ['name' => 'warehouse_stock_overview', 'arguments' => '{"scope":"company"}'],
                    ]],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Incognito stock response.']]],
        ])),
    ]));

    $incognitoChat = $this->postJson('/api/ai/chat', [
        'message' => 'Incognito warehouse check',
        'incognito' => true,
    ])->assertOk();

    $incogRunId = $incognitoChat->json('agent_run_id');
    expect($incognitoChat->json('incognito'))->toBeTrue()
        ->and($incognitoChat->json('conversation_id'))->toBeNull()
        ->and($incognitoChat->json('assistant_message_id'))->toBeNull()
        ->and(AiConversation::count())->toBe(0)
        ->and(AiMessage::count())->toBe(0);

    $incogAudit = AiToolCall::where('agent_run_id', $incogRunId)->firstOrFail();
    expect($incogAudit->incognito)->toBeTrue()
        ->and($incogAudit->conversation_id)->toBeNull()
        ->and($incogAudit->ai_message_id)->toBeNull()
        ->and($incogAudit->status)->toBe(AiToolCall::STATUS_SUCCESS);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. READ-ONLY ENFORCEMENT ACROSS REGISTRY & ALL 8 NATIVE TOOLS
// ─────────────────────────────────────────────────────────────────────────────

test('AiToolRegistry rejects non-read-only tools, all 8 tools are read-only, and QueryErpDatabaseTool performs zero DB writes', function () {
    $nonReadOnlyTool = new class implements AiToolInterface {
        public function name(): string
        {
            return 'unsafe_mutating_tool';
        }
        public function description(): string
        {
            return 'Mutates DB';
        }
        public function parametersSchema(): array
        {
            return ['type' => 'object', 'properties' => (object) []];
        }
        public function requiredPermissions(): array
        {
            return [];
        }
        public function isReadOnly(): bool
        {
            return false;
        }
        public function timeoutSeconds(): int
        {
            return 10;
        }
        public function validateArguments(array $arguments): array
        {
            return ['valid' => true, 'arguments' => [], 'errors' => []];
        }
        public function execute(User $user, array $validatedArguments, array $context = []): array
        {
            return ['ok' => true];
        }
    };

    $freshRegistry = new AiToolRegistry(app(AiPermissionGuard::class));
    expect(fn () => $freshRegistry->register($nonReadOnlyTool))->toThrow(\LogicException::class);

    $appRegistry = app(AiToolRegistry::class);
    $allTools = $appRegistry->all();
    expect($allTools)->toHaveCount(13)
        ->and(array_keys($allTools))->toEqualCanonicalizing([
            'query_erp_database',
            'warehouse_stock_overview',
            'article_wap_history',
            'client_wap_analytics',
            'invoice_settlement_summary',
            'spare_parts_inventory',
            'analyze_spreadsheet',
            'inspect_attachment',
            'app_navigation',
            'render_ui_blueprint',
            'list_soft_deleted_records',
            'search_business_knowledge',
            'calculate_business_rule',
        ]);
    foreach ($allTools as $tool) {
        expect($tool->isReadOnly())->toBeTrue();
    }

    // Verify QueryErpDatabaseTool executes strictly SELECT queries and performs zero writes
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    p2SeedErpDataset($admin);
    $beforeCharges = Charge::count();
    $beforeWarehouses = Warehouse::count();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $queryTool = $appRegistry->get('query_erp_database');
    $res = $queryTool->execute($admin, [
        'mode' => 'query',
        'table' => 'charges',
        'aggregates' => [['fn' => 'sum', 'column' => 'total_price', 'alias' => 'total']],
    ]);

    $queries = collect(DB::getQueryLog())->pluck('query')->all();
    DB::disableQueryLog();

    expect($res['ok'])->toBeTrue()
        ->and(Charge::count())->toBe($beforeCharges)
        ->and(Warehouse::count())->toBe($beforeWarehouses);

    foreach ($queries as $sql) {
        expect(strtoupper(ltrim($sql)))->not->toMatch('/^(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|REPLACE)\b/');
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. PHASE 2 HARDENING REGRESSION SUITE
// ─────────────────────────────────────────────────────────────────────────────

test('crud_mutation prompt on native tool-capable model stays in native read-only agent with zero action_payload and zero DB writes', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    p2SeedErpDataset($admin);
    $beforeCharges = Charge::count();
    $beforeSuppliers = Supplier::count();

    // Stream + sync requests for a mutation prompt on a native tool-capable model
    p2BindMockLm(array_merge(
        p2UnslothDiscoveryResponses(),
        [
            new Response(200, ['Content-Type' => 'text/event-stream'], p2ToolCallsSseBody([[
                'id' => 'call_mut_1',
                'name' => 'app_navigation',
                'arguments' => '{"query":"charges"}',
            ]])),
            new Response(200, ['Content-Type' => 'text/event-stream'], p2FinalAnswerSseBody(
                'AI assistant is strictly read-only. You can create or update charges manually in the Charges module.'
            )),
        ],
        p2UnslothDiscoveryResponses(),
        [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Read-only mode active: no database write or action_payload was executed.',
                    ],
                ]],
            ])),
        ]
    ));

    Sanctum::actingAs($admin);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Create a new charge of 5000 MAD for Armement Atlantique Sud and delete charge #1',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
    ]);
    $streamRes->assertOk();

    $frames = p2ParseSse($streamRes->streamedContent());
    $metaFrame = collect($frames)->firstWhere('event', 'meta');
    $actionFrames = collect($frames)->where('event', 'action')->values();
    $doneFrame = collect($frames)->firstWhere('event', 'done');

    expect($metaFrame)->not->toBeNull()
        ->and($metaFrame['data']['agent_mode'])->toBe('native_tools')
        ->and($actionFrames)->toHaveCount(0)
        ->and($doneFrame)->not->toBeNull()
        ->and($doneFrame['data']['agent_mode'])->toBe('native_tools')
        ->and($doneFrame['data']['message']['action_payload'])->toBeNull()
        ->and(Charge::count())->toBe($beforeCharges)
        ->and(Supplier::count())->toBe($beforeSuppliers);

    $syncRes = $this->postJson('/api/ai/chat', [
        'message' => 'Update charge #1 total_price to 99999 MAD',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
    ])->assertOk();

    expect($syncRes->json('agent_mode'))->toBe('native_tools')
        ->and($syncRes->json('action_payload'))->toBeNull()
        ->and($syncRes->json('message.action_payload'))->toBeNull()
        ->and(Charge::count())->toBe($beforeCharges);
});

test('mid-conversation permission revocation redacts historical assistant turns and reply_to quotes on messages endpoint', function () {
    $user = p2RoleUser('Scoped Analyst', ['ai_prompt.view', 'ai.view_sql', 'ai.view_thinking', 'charges.view', 'warehouses.view']);
    $seeded = p2SeedErpDataset($user);

    $conv = AiConversation::create([
        'user_id' => $user->id,
        'title' => 'Charges & Stock Audit',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'low',
        'last_message_at' => now(),
    ]);

    $uMsg1 = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $user->id,
        'role' => 'user',
        'content' => 'Show total charges',
    ]);

    $aMsg1 = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $user->id,
        'role' => 'assistant',
        'content' => 'Total charges equal 57,500.00 MAD across 5,000 kg.',
        'reasoning' => 'Queried charges table for supplier total.',
        'sql_queries' => [[
            'sql' => 'SELECT SUM(total_price) AS total FROM charges WHERE deleted_at IS NULL',
            'tables_referenced' => ['charges'],
            'duration_ms' => 4.2,
        ]],
        'ui_components' => [[
            'type' => 'kpi_card',
            'title' => 'Total Charges',
            'value' => '57,500.00 MAD',
            'route_path' => '/charges/list_charge',
        ]],
        'action_payload' => ['type' => 'legacy_stub'],
    ]);

    $runId = (string) Str::uuid();
    AiToolCall::create([
        'agent_run_id' => $runId,
        'tool_call_id' => 'call_rev_1',
        'conversation_id' => $conv->id,
        'ai_message_id' => $aMsg1->id,
        'user_id' => $user->id,
        'tool_name' => 'query_erp_database',
        'round_number' => 1,
        'status' => AiToolCall::STATUS_SUCCESS,
        'permission_granted' => true,
        'result_summary' => [
            'ok' => true,
            'tables_referenced' => ['charges'],
            'row_count' => 1,
            'columns' => ['total'],
        ],
    ]);

    $uMsg2 = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $user->id,
        'reply_to_id' => $aMsg1->id,
        'role' => 'user',
        'content' => 'Check warehouse stock too',
    ]);

    $aMsg2 = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $user->id,
        'reply_to_id' => $aMsg1->id,
        'role' => 'assistant',
        'content' => 'Warehouse Centrale A holds 3,800.00 kg.',
        'ui_components' => [[
            'type' => 'kpi_card',
            'title' => 'Company Stock',
            'value' => '3,800 kg',
            'route_path' => '/warehouses/company',
        ]],
    ]);

    Sanctum::actingAs($user);

    // Before revocation: full assistant payload and reply_to quote visible
    $beforeRes = $this->getJson("/api/ai/conversations/{$conv->id}/messages")->assertOk();
    $beforeMsgs = collect($beforeRes->json('messages'))->keyBy('id');
    expect($beforeMsgs[$aMsg1->id]['content'])->toContain('57,500.00 MAD')
        ->and($beforeMsgs[$aMsg1->id]['ui_components'])->toHaveCount(1)
        ->and($beforeMsgs[$aMsg1->id]['sql_queries'])->toHaveCount(1)
        ->and($beforeMsgs[$aMsg1->id]['tool_calls'])->toHaveCount(1)
        ->and($beforeMsgs[$uMsg2->id]['reply_to']['content'])->toContain('57,500.00 MAD');

    // Revoke charges.view mid-conversation (keep ai_prompt.view and warehouses.view)
    $user->role->update(['permissions' => ['ai_prompt.view', 'warehouses.view']]);
    $user->unsetRelation('role');

    $afterRes = $this->getJson("/api/ai/conversations/{$conv->id}/messages")->assertOk();
    $afterMsgs = collect($afterRes->json('messages'))->keyBy('id');

    expect($afterMsgs[$aMsg1->id]['content'])->toBe(AiPermissionGuard::REDACTED_HISTORY_NOTICE)
        ->and($afterMsgs[$aMsg1->id]['reasoning'])->toBeNull()
        ->and($afterMsgs[$aMsg1->id]['ui_components'])->toBe([])
        ->and($afterMsgs[$aMsg1->id]['sql_queries'])->toBe([])
        ->and($afterMsgs[$aMsg1->id]['tool_calls'])->toBe([])
        ->and($afterMsgs[$aMsg1->id]['action_payload'])->toBeNull()
        ->and($afterMsgs[$aMsg1->id]['trigger_payload'])->toBeNull()
        ->and($afterMsgs[$aMsg1->id]['agent_run_id'])->toBeNull()
        ->and($afterMsgs[$uMsg2->id]['reply_to']['content'])->toBe(AiPermissionGuard::REDACTED_HISTORY_NOTICE)
        ->and($afterMsgs[$aMsg2->id]['reply_to']['content'])->toBe(AiPermissionGuard::REDACTED_HISTORY_NOTICE)
        // Authorized turn on warehouses stays visible
        ->and($afterMsgs[$aMsg2->id]['content'])->toContain('3,800.00 kg');

    // Also verify conversations list redacts last_message_preview when last message is unauthorized
    $aMsg2->update([
        'content' => 'Charges detail leak',
        'sql_queries' => [['sql' => 'SELECT id FROM charges', 'tables_referenced' => ['charges']]],
    ]);
    $convListRes = $this->getJson('/api/ai/conversations')->assertOk();
    $convItem = collect($convListRes->json('conversations'))->firstWhere('id', $conv->id);
    expect($convItem['last_message_preview'])->toBe(AiPermissionGuard::REDACTED_HISTORY_NOTICE);
});

test('ClientWapAnalyticsTool denies shippings source and scopes all to client_warehouses for Controle de Stock without shipping leak or follow-up redaction', function () {
    $controleStock = p2RoleUser('Controle de Stock', [
        'ai_prompt.view',
        'dashboard.view',
        'warehouses.view',
        'warehouse_transfers.view',
    ]);
    $seeded = p2SeedErpDataset($controleStock);

    /** @var Client $client */
    $client = $seeded['client'];
    /** @var FishType $fish */
    $fish = $seeded['fish'];

    $whCat = WarehouseCategory::firstOrFail();
    $clientWh = Warehouse::create([
        'name' => 'Chambre Client Iberica',
        'warehouse_category_id' => $whCat->id,
        'warehouse_type' => 'FishType',
        'stock_type' => Warehouse::STOCK_TYPE_THIRD_PARTY,
        'client_id' => $client->id,
        'is_carton_source' => false,
    ]);
    WarehouseBalance::create([
        'warehouse_id' => $clientWh->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fish->id,
        'reception_tracking_number' => 'LOT-CLI-WAP-01',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(4)->toDateString(),
        'total_weight' => 2000,
        'remaining_weight' => 2000,
        'package_count' => 100,
        'unit_price' => 8.50,
        'total_price' => 17000,
        'source_type' => 'Client',
        'source_id' => $client->id,
        'is_finished' => false,
    ]);

    $shipCat = ShippingCategory::create(['name' => 'Export Conteneur']);
    $detailShipCat = DetailShippingCategory::create([
        'name_fr' => 'Sardine Export',
        'name_en' => 'Export Sardine',
        'name_es' => 'Sardina Exportación',
        'article_type' => 'FishType',
        'shipping_category_id' => $shipCat->id,
    ]);
    $shipping = Shipping::create([
        'date' => now()->subDays(3)->toDateString(),
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'total_weight' => 9000,
        'total_price' => 270000,
        'allow_invoice' => true,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipping->id,
        'detail_shipping_category_id' => $detailShipCat->id,
        'article_description' => 'Secret Shipping Price',
        'stockable_type' => 'FishType',
        'stockable_id' => $fish->id,
        'weight' => 9000,
        'unit_price' => 30.00,
        'total_price' => 270000,
    ]);

    /** @var \App\Services\Ai\Tools\ClientWapAnalyticsTool $tool */
    $tool = app(AiToolRegistry::class)->get('client_wap_analytics');

    // 1. Explicit data_source=shippings is denied
    $denied = $tool->execute($controleStock, $tool->validateArguments([
        'data_source' => 'shippings',
        'client_ids' => [$client->id],
    ])['arguments']);

    expect($denied['ok'])->toBeFalse()
        ->and($denied['permission_denied'])->toBeTrue()
        ->and($denied['denied_tables'])->toBe(['shippings', 'detail_shippings'])
        ->and($denied['error'])->toContain('shippings.view');

    // 2. data_source=all is automatically narrowed to client_warehouses (no shipping numbers or tables leaked)
    $scopedAll = $tool->execute($controleStock, $tool->validateArguments([
        'data_source' => 'all',
        'client_ids' => [$client->id],
        'articles' => ["FishType:{$fish->id}"],
    ])['arguments']);

    expect($scopedAll['ok'])->toBeTrue()
        ->and($scopedAll['data_source'])->toBe('client_warehouses')
        ->and($scopedAll['omitted_sources'])->toBe(['shippings'])
        ->and($scopedAll['tables_referenced'])->toBe(['clients', 'warehouses', 'warehouse_balances'])
        ->and($scopedAll['tables_referenced'])->not->toContain('shippings')
        ->and($scopedAll['tables_referenced'])->not->toContain('detail_shippings')
        ->and((float) ($scopedAll['kpis']['total_weight'] ?? 0))->toBe(2000.0)
        ->and((float) ($scopedAll['kpis']['total_price'] ?? 0))->toBe(17000.0)
        ->and((float) ($scopedAll['kpis']['overall_wap'] ?? 0))->toBe(8.5);

    // 3. Follow-up turn history for Controle de Stock does NOT redact this scoped assistant turn
    $conv = AiConversation::create([
        'user_id' => $controleStock->id,
        'title' => 'Client Custody WAP',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'low',
        'last_message_at' => now(),
    ]);
    $uMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $controleStock->id,
        'role' => 'user',
        'content' => 'Analyze client WAP',
    ]);
    $aMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $controleStock->id,
        'role' => 'assistant',
        'content' => 'Client custody WAP is 8.50 MAD/kg across 2,000 kg.',
    ]);
    AiToolCall::create([
        'agent_run_id' => (string) Str::uuid(),
        'tool_call_id' => 'call_cwa_1',
        'conversation_id' => $conv->id,
        'ai_message_id' => $aMsg->id,
        'user_id' => $controleStock->id,
        'tool_name' => 'client_wap_analytics',
        'round_number' => 1,
        'status' => AiToolCall::STATUS_SUCCESS,
        'permission_granted' => true,
        'result_summary' => [
            'ok' => true,
            'data_source' => 'client_warehouses',
            'omitted_sources' => ['shippings'],
            'tables_referenced' => ['clients', 'warehouses', 'warehouse_balances'],
        ],
    ]);

    Sanctum::actingAs($controleStock);
    $historyRes = $this->getJson("/api/ai/conversations/{$conv->id}/messages")->assertOk();
    $assistantPayload = collect($historyRes->json('messages'))->firstWhere('id', $aMsg->id);

    expect($assistantPayload['content'])->toBe('Client custody WAP is 8.50 MAD/kg across 2,000 kg.')
        ->and($assistantPayload['tool_calls'])->toHaveCount(1);
});

test('SparePartsInventoryTool strips cross-module workforce/section/supplier details and omits unauthorized tables_referenced for spare_parts.view only', function () {
    $storekeeper = p2RoleUser('Storekeeper Only', ['ai_prompt.view', 'spare_parts.view']);
    $superAdmin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    $seeded = p2SeedErpDataset($superAdmin);

    /** @var SparePart $part */
    $part = $seeded['sparePart'];
    $part->update(['supplier_id' => $seeded['supplier']->id]);

    SparePartMovement::create([
        'spare_part_id' => $part->id,
        'type' => 'stock_out',
        'quantity' => 2,
        'quantity_delta' => -2,
        'stock_before' => 4,
        'stock_after' => 2,
        'unit_cost' => 450,
        'total_cost' => 900,
        'date' => now()->toDateString(),
        'section_id' => $seeded['section']->id,
        'workforce_id' => $seeded['workforce']->id,
        'supplier_id' => $seeded['supplier']->id,
        'machine_name' => 'Tunnel Congelation T1',
        'recipient_name' => 'Internal Note',
        'user_id' => $superAdmin->id,
    ]);

    /** @var \App\Services\Ai\Tools\SparePartsInventoryTool $tool */
    $tool = app(AiToolRegistry::class)->get('spare_parts_inventory');

    // 1. Summary mode
    $summary = $tool->execute($storekeeper, $tool->validateArguments(['mode' => 'summary'])['arguments']);
    expect($summary['ok'])->toBeTrue()
        ->and($summary['tables_referenced'])->toBe(['spare_parts', 'spare_part_categories', 'spare_part_movements'])
        ->and($summary['tables_referenced'])->not->toContain('warehouses')
        ->and($summary['tables_referenced'])->not->toContain('suppliers')
        ->and($summary['alert_parts'])->not->toBeEmpty()
        ->and($summary['alert_parts'][0])->not->toHaveKey('warehouse_name')
        ->and($summary['alert_parts'][0])->not->toHaveKey('supplier_name');

    // 2. Movements mode
    $movements = $tool->execute($storekeeper, $tool->validateArguments(['mode' => 'movements'])['arguments']);
    expect($movements['ok'])->toBeTrue()
        ->and($movements['tables_referenced'])->toBe(['spare_part_movements', 'spare_parts', 'spare_part_categories'])
        ->and($movements['tables_referenced'])->not->toContain('sections')
        ->and($movements['tables_referenced'])->not->toContain('workforces')
        ->and($movements['tables_referenced'])->not->toContain('suppliers')
        ->and($movements['movements'])->not->toBeEmpty()
        ->and($movements['movements'][0])->not->toHaveKey('section_name')
        ->and($movements['movements'][0])->not->toHaveKey('workforce_name')
        ->and($movements['movements'][0])->not->toHaveKey('supplier_name');

    // 3. Consumption by machine mode
    $consumption = $tool->execute($storekeeper, $tool->validateArguments(['mode' => 'consumption_by_machine'])['arguments']);
    expect($consumption['ok'])->toBeTrue()
        ->and($consumption['tables_referenced'])->toBe(['spare_part_movements', 'spare_parts'])
        ->and($consumption['tables_referenced'])->not->toContain('sections')
        ->and($consumption['tables_referenced'])->not->toContain('workforces')
        ->and($consumption['by_machine'])->not->toBeEmpty()
        ->and($consumption['by_machine'][0]['machine_name'])->toBe('Tunnel Congelation T1')
        ->and($consumption['by_section'])->toBe([])
        ->and($consumption['by_technician'])->toBe([]);

    // 4. Super Admin still receives full cross-module breakdowns
    $adminConsumption = $tool->execute($superAdmin, $tool->validateArguments(['mode' => 'consumption_by_machine'])['arguments']);
    expect($adminConsumption['by_section'])->not->toBeEmpty()
        ->and($adminConsumption['by_technician'])->not->toBeEmpty()
        ->and($adminConsumption['tables_referenced'])->toContain('sections', 'workforces');
});

test('non-ai.view_sql users receive zero SQL Connection details or columns across tool-calls API, SSE tool_result, and message history even on SQL errors', function () {
    $nonSqlUser = p2RoleUser('Charges Viewer No SQL', ['ai_prompt.view', 'charges.view']);
    p2SeedErpDataset($nonSqlUser);

    $conv = AiConversation::create([
        'user_id' => $nonSqlUser->id,
        'title' => 'SQL Error Redaction',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'low',
        'last_message_at' => now(),
    ]);
    $aMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $nonSqlUser->id,
        'role' => 'assistant',
        'content' => 'Handled query failure cleanly.',
        'sql_queries' => [[
            'sql' => 'SELECT id, total_price FROM charges',
            'tables_referenced' => ['charges'],
        ]],
    ]);
    $leakRunId = (string) Str::uuid();
    AiToolCall::create([
        'agent_run_id' => $leakRunId,
        'tool_call_id' => 'call_sqler_1',
        'conversation_id' => $conv->id,
        'ai_message_id' => $aMsg->id,
        'user_id' => $nonSqlUser->id,
        'tool_name' => 'query_erp_database',
        'round_number' => 1,
        'status' => AiToolCall::STATUS_ERROR,
        'permission_granted' => true,
        'result_summary' => [
            'ok' => false,
            'columns' => ['id', 'total_price'],
            'sql' => 'SELECT bad_col FROM charges',
            'executed_sql' => 'SELECT bad_col FROM charges',
            'sql_summary' => 'SELECT bad_col FROM charges',
            'nested' => ['columns' => ['secret_col']],
        ],
        'error_message' => "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'bad_col' (Connection: mysql, SQL: select `bad_col` from `charges`)",
    ]);

    Sanctum::actingAs($nonSqlUser);

    // 1. GET /api/ai/tool-calls redacts error_message and strips columns/sql
    $tcRes = $this->getJson("/api/ai/tool-calls?agent_run_id={$leakRunId}")->assertOk();
    $tcItem = $tcRes->json('tool_calls.0');
    expect($tcItem['error_message'])->not->toContain('Connection:')
        ->and($tcItem['error_message'])->not->toContain('SQL:')
        ->and($tcItem['error_message'])->not->toContain('from `charges`')
        ->and($tcItem['result_summary'])->not->toHaveKey('columns')
        ->and($tcItem['result_summary'])->not->toHaveKey('sql')
        ->and($tcItem['result_summary'])->not->toHaveKey('executed_sql')
        ->and($tcItem['result_summary'])->not->toHaveKey('sql_summary')
        ->and($tcItem['result_summary']['nested'])->not->toHaveKey('columns');

    // 2. GET /api/ai/conversations/{id}/messages hides sql_queries and strips columns/SQL from tool_calls
    $msgRes = $this->getJson("/api/ai/conversations/{$conv->id}/messages")->assertOk();
    $msgItem = collect($msgRes->json('messages'))->firstWhere('id', $aMsg->id);
    expect($msgItem['sql_queries'])->toBe([])
        ->and($msgItem['tool_calls'][0]['error_message'])->not->toContain('Connection:')
        ->and($msgItem['tool_calls'][0]['error_message'])->not->toContain('SQL:')
        ->and($msgItem['tool_calls'][0]['result_summary'])->not->toHaveKey('columns');

    // 3. Live SSE tool_result during query_erp_database execution + simulated DB SQL error omits columns and Connection/SQL dump
    p2BindMockLm(array_merge(p2UnslothDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'text/event-stream'], p2ToolCallsSseBody([[
            'id' => 'call_sse_sql_ok',
            'name' => 'query_erp_database',
            'arguments' => '{"mode":"query","table":"charges","select":["id","total_price"]}',
        ]])),
        new Response(200, ['Content-Type' => 'text/event-stream'], p2FinalAnswerSseBody('Done checking charges.')),
    ]));

    $sseRes = $this->post('/api/ai/chat/stream', [
        'message' => 'List charge totals',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
    ])->assertOk();
    $frames = p2ParseSse($sseRes->streamedContent());
    $sqlFrames = collect($frames)->where('event', 'sql')->values();
    $toolResultFrame = collect($frames)->firstWhere('event', 'tool_result');

    expect($sqlFrames)->toHaveCount(0)
        ->and($toolResultFrame)->not->toBeNull()
        ->and($toolResultFrame['data']['result_summary'])->not->toHaveKey('columns')
        ->and($toolResultFrame['data']['result_summary'])->not->toHaveKey('sql')
        ->and($toolResultFrame['data']['result_summary'])->not->toHaveKey('executed_sql');

    // 4. Direct QueryErpDatabaseTool SQL error execution for non-ai.view_sql user strips (Connection: ... SQL: ...)
    /** @var \App\Services\Ai\Tools\QueryErpDatabaseTool $queryTool */
    $queryTool = app(AiToolRegistry::class)->get('query_erp_database');
    $validated = $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'select' => ['id', 'total_price'],
    ])['arguments'];

    $injected = false;
    DB::beforeExecuting(function () use (&$injected): void {
        if (!$injected) {
            $injected = true;
            throw new \Illuminate\Database\QueryException(
                'mysql',
                'select `id`, `total_price` from `charges`',
                [],
                new \PDOException("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x' in 'field list'")
            );
        }
    });

    $errResult = $queryTool->execute($nonSqlUser, $validated, ['can_view_sql' => false]);
    expect($errResult['ok'])->toBeFalse()
        ->and($errResult['error'])->not->toContain('Connection:')
        ->and($errResult['error'])->not->toContain('SQL:')
        ->and($errResult['error'])->not->toContain('from `charges`');
});

test('QueryErpDatabaseTool enforces complexity caps, soft-delete join filtering, ErpSchemaInspector::REDACTED_COLUMNS, and logs timeout as status=timeout', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    $seeded = p2SeedErpDataset($admin);

    /** @var \App\Services\Ai\Tools\QueryErpDatabaseTool $queryTool */
    $queryTool = app(AiToolRegistry::class)->get('query_erp_database');

    // 1. Cap: joins <= 4
    $tooManyJoins = $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id'],
            ['table' => 'charge_categories', 'first' => 'charges.charge_category_id', 'second' => 'charge_categories.id'],
            ['table' => 'detail_charges', 'first' => 'charges.id', 'second' => 'detail_charges.charge_id'],
            ['table' => 'supplier_invoices', 'first' => 'charges.invoice_id', 'second' => 'supplier_invoices.id'],
            ['table' => 'trucks', 'first' => 'charges.id', 'second' => 'trucks.id'],
        ],
    ]);
    expect($tooManyJoins['valid'])->toBeFalse()
        ->and(implode(' ', $tooManyJoins['errors']))->toContain('4 tables');

    // 2. Duplicate / self join rejection
    $dupJoin = $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id'],
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id'],
        ],
    ]);
    expect($dupJoin['valid'])->toBeFalse()
        ->and(implode(' ', $dupJoin['errors']))->toContain('Duplicate join table');

    $selfJoin = $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'joins' => [
            ['table' => 'charges', 'first' => 'charges.id', 'second' => 'charges.id'],
        ],
    ]);
    expect($selfJoin['valid'])->toBeFalse()
        ->and(implode(' ', $selfJoin['errors']))->toContain('Duplicate join table');

    // 3. Cap: filters <= 15
    $sixteenFilters = array_map(
        static fn (int $i): array => ['column' => 'id', 'operator' => '>=', 'value' => $i],
        range(1, 16)
    );
    $tooManyFilters = $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'filters' => $sixteenFilters,
    ]);
    expect($tooManyFilters['valid'])->toBeFalse()
        ->and(implode(' ', $tooManyFilters['errors']))->toContain('15 predicates');

    // 4. Cap: in <= 100
    $tooManyIn = $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'filters' => [
            ['column' => 'id', 'operator' => 'in', 'value' => range(1, 101)],
        ],
    ]);
    expect($tooManyIn['valid'])->toBeFalse()
        ->and(implode(' ', $tooManyIn['errors']))->toContain('100 items');

    // 5. Soft-delete filtering on joins (inner + left join exclude soft-deleted joined rows)
    /** @var Supplier $supplier */
    $supplier = $seeded['supplier'];
    $supplier->delete();

    $innerJoinRes = $queryTool->execute($admin, $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id', 'type' => 'inner'],
        ],
        'select' => ['charges.id', 'suppliers.name'],
    ])['arguments'], ['can_view_sql' => true]);

    expect($innerJoinRes['ok'])->toBeTrue()
        ->and($innerJoinRes['row_count'])->toBe(0)
        ->and($innerJoinRes['sql'])->toContain('"suppliers"."deleted_at" is null');

    $leftJoinRes = $queryTool->execute($admin, $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id', 'type' => 'left'],
        ],
        'select' => ['charges.id', 'suppliers.name'],
    ])['arguments'], ['can_view_sql' => true]);

    expect($leftJoinRes['ok'])->toBeTrue()
        ->and($leftJoinRes['row_count'])->toBe(1)
        ->and($leftJoinRes['rows'][0]['name'])->toBeNull()
        ->and($leftJoinRes['sql'])->toContain('"suppliers"."deleted_at" is null');

    // 6. Shared ErpSchemaInspector::REDACTED_COLUMNS enforced
    expect(ErpSchemaInspector::REDACTED_COLUMNS)->toContain(
        'password',
        'remember_token',
        'app_secret',
        'access_token',
        'refresh_token',
        'private_key',
        'encryption_key',
        'session_id'
    );

    $blockedColRes = $queryTool->execute($admin, $queryTool->validateArguments([
        'mode' => 'query',
        'table' => 'users',
        'select' => ['id', 'password'],
    ])['arguments'], ['can_view_sql' => true]);

    expect($blockedColRes['ok'])->toBeFalse()
        ->and($blockedColRes['error'])->toContain('redacted');

    // 7. DB statement timeout returns 'timeout' => true and is logged as status=timeout by orchestrator
    $timeoutTriggered = false;
    DB::beforeExecuting(function (string $query) use (&$timeoutTriggered): void {
        $lower = strtolower($query);
        if (!$timeoutTriggered && str_contains($lower, 'select') && str_contains($lower, '"charges"')) {
            $timeoutTriggered = true;
            throw new \Illuminate\Database\QueryException(
                'mysql',
                'select `id` from `charges`',
                [],
                new \PDOException('SQLSTATE[70100]: Query execution was interrupted (max_statement_time exceeded)', 1969)
            );
        }
    });

    p2BindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_db_timeout_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'query_erp_database',
                            'arguments' => '{"mode":"query","table":"charges","select":["id"]}',
                        ],
                    ]],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => 'Query timed out, please narrow the date range.'],
            ]],
        ])),
    ]);

    $run = app(AiAgentOrchestrator::class)->run(
        $admin,
        [['role' => 'user', 'content' => 'Query all charges']],
        'lmstudio-community/Qwen3.8-27B-GGUF'
    );

    $auditRow = AiToolCall::where('agent_run_id', $run['agent_run_id'])->firstOrFail();
    expect($auditRow->status)->toBe(AiToolCall::STATUS_TIMEOUT);
});

test('Unsloth HTTP 500 emits clean SSE error, multi-user role isolation has zero cache bleed, aborted empty stream skips stub persistence, and incomplete_only=1 isolates user runs', function () {
    $admin = p2RoleUser('super admin', ['ai.chat.view'], isSuperAdmin: true);
    $stockUser = p2RoleUser('Controle de Stock', ['ai_prompt.view', 'warehouses.view', 'warehouse_transfers.view']);
    p2SeedErpDataset($admin);

    // 1. Unsloth HTTP 500 resilience -> clean HTTP 200 SSE stream with error event (no fatal exception)
    p2BindMockLm(array_merge(p2UnslothDiscoveryResponses(), [
        new Response(500, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['message' => 'Unsloth Studio inference backend crashed (OOM)'],
        ])),
    ]));

    Sanctum::actingAs($admin);
    $errStream = $this->post('/api/ai/chat/stream', [
        'message' => 'Check stock status',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
    ]);
    $errStream->assertOk();

    $errFrames = p2ParseSse($errStream->streamedContent());
    $errorFrame = collect($errFrames)->firstWhere('event', 'error');
    expect($errorFrame)->not->toBeNull()
        ->and($errorFrame['data']['ok'])->toBeFalse()
        ->and((string) ($errorFrame['data']['message'] ?? ''))->not->toBe('');

    // 2. Sequential & interleaved multi-user role isolation (zero route/schema/tool cache leak)
    Sanctum::actingAs($admin);
    $adminTools = $this->getJson('/api/ai/tools')->assertOk()->json('tools');
    $adminRoutes = $this->getJson('/api/ai/routes')->assertOk()->json('routes');
    expect(collect($adminTools)->pluck('name')->all())->toHaveCount(11)
        ->and(collect($adminRoutes)->pluck('path')->all())->toContain('/charges/list_charge', '/spare-parts');

    Sanctum::actingAs($stockUser);
    $stockTools = $this->getJson('/api/ai/tools')->assertOk()->json('tools');
    $stockRoutes = $this->getJson('/api/ai/routes')->assertOk()->json('routes');
    $stockToolNames = collect($stockTools)->pluck('name')->all();
    $stockRoutePaths = collect($stockRoutes)->pluck('path')->all();

    expect($stockToolNames)->toHaveCount(9)
        ->and($stockToolNames)->not->toContain('spare_parts_inventory', 'invoice_settlement_summary')
        ->and($stockRoutePaths)->not->toContain('/charges/list_charge', '/spare-parts')
        ->and($stockRoutePaths)->toContain('/warehouses/company');

    // Re-check Admin immediately after restricted user to confirm zero downward cache poisoning
    Sanctum::actingAs($admin);
    expect(collect($this->getJson('/api/ai/tools')->assertOk()->json('tools'))->pluck('name')->all())->toHaveCount(11);

    // 3. Cooperative cancellation on chatStream() skips persisting empty aborted assistant stub
    $beforeAssistantCount = AiMessage::where('role', 'assistant')->count();
    $beforeUserCount = AiMessage::where('role', 'user')->count();

    p2BindMockLm(p2UnslothDiscoveryResponses());
    $fakeAbortedRunId = (string) Str::uuid();
    $abortingOrchestrator = new class(
        app(UnslothClient::class),
        app(AiToolRegistry::class),
        app(AiPermissionGuard::class),
        app(AiToolExecutionLogger::class),
        app(AiUiBlueprintService::class),
        $fakeAbortedRunId
    ) extends AiAgentOrchestrator {
        public function __construct(
            UnslothClient $lm,
            AiToolRegistry $registry,
            AiPermissionGuard $guard,
            AiToolExecutionLogger $logger,
            AiUiBlueprintService $uiBlueprint,
            private string $forcedRunId
        ) {
            parent::__construct($lm, $registry, $guard, $logger, $uiBlueprint);
        }

        public function run(User $user, array $messages, string $model, array $context = [], array $callbacks = []): array
        {
            return [
                'ok' => false,
                'aborted' => true,
                'finish_reason' => 'aborted',
                'content' => '',
                'reasoning' => null,
                'thinking_ms' => 0,
                'ui_components' => [],
                'sql_queries' => [],
                'tool_calls' => [],
                'agent_run_id' => $this->forcedRunId,
                'rounds' => 1,
                'model' => $model,
                'usage' => [],
            ];
        }
    };
    app()->instance(AiAgentOrchestrator::class, $abortingOrchestrator);
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }

    Sanctum::actingAs($stockUser);
    $abortStream = $this->post('/api/ai/chat/stream', [
        'message' => 'Abort mid-flight test',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
    ])->assertOk();

    $rawAbortSse = $abortStream->streamedContent();
    $abortFrames = p2ParseSse($rawAbortSse);
    $abortDone = collect($abortFrames)->firstWhere('event', 'done');

    expect($abortDone)->not->toBeNull()
        ->and($abortDone['data']['aborted'])->toBeTrue()
        ->and($abortDone['data']['assistant_message_id'])->toBeNull()
        ->and($abortDone['data']['message'])->toBeNull()
        ->and(AiMessage::where('role', 'user')->count())->toBe($beforeUserCount + 1)
        ->and(AiMessage::where('role', 'assistant')->count())->toBe($beforeAssistantCount);

    app()->forgetInstance(AiAgentOrchestrator::class);
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }

    // 4. incomplete_only=1 interrupted-run query isolates non-super-admin user's running/pending calls
    $stockRunId = (string) Str::uuid();
    $adminRunId = (string) Str::uuid();

    AiToolCall::create([
        'agent_run_id' => $stockRunId,
        'tool_call_id' => 'call_inc_stock_run',
        'user_id' => $stockUser->id,
        'tool_name' => 'warehouse_stock_overview',
        'status' => AiToolCall::STATUS_RUNNING,
    ]);
    AiToolCall::create([
        'agent_run_id' => $stockRunId,
        'tool_call_id' => 'call_inc_stock_done',
        'user_id' => $stockUser->id,
        'tool_name' => 'app_navigation',
        'status' => AiToolCall::STATUS_SUCCESS,
    ]);
    AiToolCall::create([
        'agent_run_id' => $adminRunId,
        'tool_call_id' => 'call_inc_admin_run',
        'user_id' => $admin->id,
        'tool_name' => 'query_erp_database',
        'status' => AiToolCall::STATUS_PENDING,
    ]);

    Sanctum::actingAs($stockUser);
    $stockInc = $this->getJson('/api/ai/tool-calls?incomplete_only=1')->assertOk();
    $stockIncIds = collect($stockInc->json('tool_calls'))->pluck('tool_call_id')->all();
    expect($stockIncIds)->toBe(['call_inc_stock_run'])
        ->and($stockIncIds)->not->toContain('call_inc_stock_done', 'call_inc_admin_run');
});
