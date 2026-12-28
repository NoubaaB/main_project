<?php

use App\Models\AiConversation;
use App\Models\AiExport;
use App\Models\AiMessage;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiAgentOrchestrator;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\AiContentSanitizer;
use App\Services\Ai\AiUiBlueprintService;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\Export\AiTabularExportService;
use App\Services\Ai\Mutations\AiMutationCatalogRegistry;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry;
use App\Services\Ai\Tools\QueryErpDatabaseTool;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Storage::fake('local');
    ModelChangeObserver::resetMutes();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * Create a user with explicit role permissions.
 *
 * @param array<int, string> $permissions
 */
function expTestRoleUser(string $roleName, array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true): User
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
 * Bind a mocked Guzzle-backed UnslothClient into the Laravel container and flush route controllers.
 *
 * @param array<int, Response> $responses
 * @param array<int, array<string, mixed>> $history
 */
function expTestBindMockLm(array $responses, array &$history = []): UnslothClient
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
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }

    return $lm;
}

/**
 * Standard Unsloth Studio /v1/models + /api/inference/status discovery pair with tool support enabled.
 *
 * @return array<int, Response>
 */
function expTestDiscoveryResponses(string $modelId = 'lmstudio-community/Qwen3.8-27B-GGUF'): array
{
    return [
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'object' => 'list',
            'data' => [[
                'id' => $modelId,
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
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
 * Build one OpenAI-compatible SSE chunk.
 *
 * @param array<string, mixed> $delta
 */
function expTestSseChunk(
    array $delta,
    ?string $finishReason = null,
    string $model = 'lmstudio-community/Qwen3.8-27B-GGUF'
): string {
    $event = [
        'id' => 'chatcmpl-exp-' . Str::random(6),
        'object' => 'chat.completion.chunk',
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'delta' => $delta,
            'finish_reason' => $finishReason,
        ]],
    ];

    return 'data: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
}

/**
 * Build an SSE response body containing optional preface narration and one or more tool calls.
 *
 * @param array<int, array{id: string, name: string, arguments: string}> $toolCalls
 */
function expTestToolCallsSseBody(array $toolCalls, string $preface = '', string $reasoning = ''): string
{
    $chunks = [];
    if ($reasoning !== '') {
        $chunks[] = expTestSseChunk(['reasoning_content' => $reasoning]);
    }
    if ($preface !== '') {
        $chunks[] = expTestSseChunk(['content' => $preface]);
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

    $chunks[] = expTestSseChunk(['tool_calls' => $indexed], 'tool_calls');
    $chunks[] = "data: [DONE]\n\n";

    return implode('', $chunks);
}

/**
 * Build an SSE response body from an ordered list of content chunks.
 *
 * @param array<int, string> $contentChunks
 */
function expTestChunkedAnswerSseBody(array $contentChunks, string $reasoning = ''): string
{
    $chunks = [];
    if ($reasoning !== '') {
        $chunks[] = expTestSseChunk(['reasoning_content' => $reasoning]);
    }

    $lastIndex = count($contentChunks) - 1;
    foreach (array_values($contentChunks) as $idx => $text) {
        $chunks[] = expTestSseChunk(['content' => $text], $idx === $lastIndex ? 'stop' : null);
    }

    $chunks[] = "data: [DONE]\n\n";

    return implode('', $chunks);
}

/**
 * Parse raw SSE event frames emitted by AiAssistantController::chatStream().
 *
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function expTestParseSse(string $raw): array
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
 * Parse RFC 4180 CSV bytes (stripping leading UTF-8 BOM if present).
 *
 * @return array<int, array<int, string>>
 */
function expTestParseCsvBytes(string $bytes): array
{
    $body = str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes;
    $fp = fopen('php://temp', 'r+b');
    fwrite($fp, $body);
    rewind($fp);

    $rows = [];
    while (($row = fgetcsv($fp, 0, ',', '"', '')) !== false) {
        $rows[] = $row;
    }
    fclose($fp);

    return $rows;
}

/**
 * Seed realistic Charges + Suppliers + ChargeCategories dataset including:
 * - soft-deleted rows (deleted_at != null)
 * - negative numeric decimals (-123.45)
 * - spreadsheet formula-injection strings (=, +, @, -TEXT, \t, \r)
 * - UTF-8 accents
 *
 * @return array<string, mixed>
 */
function expTestSeedChargesDataset(): array
{
    $catRaw = ChargeCategory::create([
        'name' => 'Achats Matière Première',
        'name_fr' => 'Achats Matière Première',
        'name_en' => 'Raw Material Purchases',
    ]);
    $catFuel = ChargeCategory::create([
        'name' => 'Carburant & Énergie',
        'name_fr' => 'Carburant & Énergie',
        'name_en' => 'Fuel & Energy',
    ]);

    $supAtlantic = Supplier::create(['name' => 'Armement Atlantique Sud']);
    $supAfriquia = Supplier::create(['name' => 'Afriquia Dakhla']);

    $activeSpecs = [
        [
            'date' => '2026-11-01',
            'charge_category_id' => $catRaw->id,
            'supplier_id' => $supAtlantic->id,
            'total_weight' => 1500.50,
            'total_price' => 18500.75,
            'description' => 'Réception Café Dakhla — Équipe Été',
        ],
        [
            'date' => '2026-11-02',
            'charge_category_id' => $catFuel->id,
            'supplier_id' => $supAfriquia->id,
            'total_weight' => -45.67,
            'total_price' => -123.45,
            'description' => 'Avoir ajustement carburant négatif',
        ],
        [
            'date' => '2026-11-03',
            'charge_category_id' => $catRaw->id,
            'supplier_id' => $supAtlantic->id,
            'total_weight' => 800.00,
            'total_price' => 9600.00,
            'description' => "=CMD|' /C calc'!A0",
        ],
        [
            'date' => '2026-11-04',
            'charge_category_id' => $catRaw->id,
            'supplier_id' => $supAtlantic->id,
            'total_weight' => 420.00,
            'total_price' => 5040.00,
            'description' => '+SUM(1,2)',
        ],
        [
            'date' => '2026-11-05',
            'charge_category_id' => $catFuel->id,
            'supplier_id' => $supAfriquia->id,
            'total_weight' => 310.00,
            'total_price' => 3720.00,
            'description' => '@HYPERLINK("http://evil.test","click")',
        ],
        [
            'date' => '2026-11-06',
            'charge_category_id' => $catFuel->id,
            'supplier_id' => $supAfriquia->id,
            'total_weight' => 250.00,
            'total_price' => 3000.00,
            'description' => '-TEXT',
        ],
        [
            'date' => '2026-11-07',
            'charge_category_id' => $catRaw->id,
            'supplier_id' => $supAtlantic->id,
            'total_weight' => 100.00,
            'total_price' => 1200.00,
            'description' => "\tTAB_FORMULA_TEST",
        ],
    ];

    $activeCharges = [];
    foreach ($activeSpecs as $spec) {
        $activeCharges[] = Charge::create($spec);
    }

    $deleted1 = Charge::create([
        'date' => '2026-11-08',
        'charge_category_id' => $catRaw->id,
        'supplier_id' => $supAtlantic->id,
        'total_weight' => 9999.00,
        'total_price' => 99999.00,
        'description' => 'MUST_NOT_APPEAR_SOFT_DELETED_1',
    ]);
    $deleted1->delete();

    $deleted2 = Charge::create([
        'date' => '2026-11-09',
        'charge_category_id' => $catFuel->id,
        'supplier_id' => $supAfriquia->id,
        'total_weight' => 8888.00,
        'total_price' => 88888.00,
        'description' => 'MUST_NOT_APPEAR_SOFT_DELETED_2',
    ]);
    $deleted2->delete();

    return [
        'categories' => ['raw' => $catRaw, 'fuel' => $catFuel],
        'suppliers' => ['atlantic' => $supAtlantic, 'afriquia' => $supAfriquia],
        'active_charges' => $activeCharges,
        'deleted_charges' => [$deleted1, $deleted2],
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. STRICT INVARIANTS GUARD
// ─────────────────────────────────────────────────────────────────────────────

test('1. strict invariants: 13 read-only tools, 6 proposal tools, 6 mutation modules, MAX_ROUNDS=6, and ai_exports blocked/excluded everywhere', function () {
    $superAdmin = expTestRoleUser('SuperAdmin', [], isSuperAdmin: true);

    // 1. AiToolRegistry::all() remains exact count = 13 read-only tools
    $toolRegistry = app(AiToolRegistry::class);
    $allReadOnlyTools = $toolRegistry->all();
    expect($allReadOnlyTools)->toHaveCount(13)
        ->and(array_keys($allReadOnlyTools))->toEqualCanonicalizing([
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

    foreach ($allReadOnlyTools as $tool) {
        expect($tool->isReadOnly())->toBeTrue();
    }

    // 2. AiProposalToolRegistry::all() remains exact 6; AiMutationCatalogRegistry::allowedModules() remains exact 6
    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect($proposalRegistry->all())->toHaveCount(6)
        ->and(array_keys($proposalRegistry->all()))->toEqualCanonicalizing([
            'propose_spare_part_mutation',
            'propose_charge_mutation',
            'propose_production_mutation',
            'propose_shipping_mutation',
            'propose_data_entry_batch',
            'propose_trash_mutation',
        ]);

    expect(AiMutationCatalogRegistry::allowedModules())->toHaveCount(6)
        ->and(AiMutationCatalogRegistry::allowedModules())->toEqualCanonicalizing([
            'spare_parts',
            'charges',
            'production',
            'shippings',
            'data_entry',
            'trash',
        ]);

    expect(AiAgentOrchestrator::MAX_ROUNDS)->toBe(6);

    // 3. ai_exports is blocked in ErpSchemaInspector::SYSTEM_BLOCKED_TABLES and rejected by QueryErpDatabaseTool
    $blockedTables = (new ReflectionClassConstant(ErpSchemaInspector::class, 'SYSTEM_BLOCKED_TABLES'))->getValue();
    expect($blockedTables)->toBeArray()->toContain('ai_exports');

    $inspector = app(ErpSchemaInspector::class);
    expect($inspector->canUserViewTable($superAdmin, 'ai_exports'))->toBeFalse();

    /** @var QueryErpDatabaseTool $queryTool */
    $queryTool = $toolRegistry->get('query_erp_database');

    $queryDenied = $queryTool->execute($superAdmin, [
        'mode' => 'query',
        'table' => 'ai_exports',
        'limit' => 10,
    ]);
    $exportDenied = $queryTool->execute($superAdmin, [
        'mode' => 'export',
        'table' => 'ai_exports',
        'formats' => ['csv'],
    ]);
    $schemaDenied = $queryTool->execute($superAdmin, [
        'mode' => 'describe_schema',
        'tables' => ['ai_exports'],
    ]);

    expect($queryDenied['ok'])->toBeFalse()
        ->and($queryDenied['permission_denied'])->toBeTrue()
        ->and($queryDenied['denied_tables'])->toContain('ai_exports')
        ->and($exportDenied['ok'])->toBeFalse()
        ->and($exportDenied['permission_denied'])->toBeTrue()
        ->and($exportDenied['denied_tables'])->toContain('ai_exports')
        ->and($schemaDenied['ok'])->toBeFalse()
        ->and($schemaDenied['permission_denied'])->toBeTrue()
        ->and($schemaDenied['denied_tables'])->toContain('ai_exports');

    // 4. ai_exports is excluded in ModelChangeObserver & AiChangeModuleRegistry
    $observerExcluded = (new ReflectionClassConstant(ModelChangeObserver::class, 'TRIGGER_EXCLUDED_TABLES'))->getValue();
    expect($observerExcluded)->toBeArray()->toContain('ai_exports')
        ->and(AiChangeModuleRegistry::EXCLUDED_TABLES)->toContain('ai_exports');
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. QueryErpDatabaseTool SELECT ALIASING, SAFETY & JOIN COLLISION DISAMBIGUATION
// ─────────────────────────────────────────────────────────────────────────────

test('2. QueryErpDatabaseTool supports explicit "table.column as alias" syntax and rejects unsafe aliases & REDACTED_COLUMNS', function () {
    $superAdmin = expTestRoleUser('SuperAdmin', [], isSuperAdmin: true);
    $seeded = expTestSeedChargesDataset();

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');

    // 1. Explicit "table.column as alias", case-insensitive "AS", and object {column, alias}
    $validArgs = $tool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id', 'type' => 'left'],
            ['table' => 'charge_categories', 'first' => 'charges.charge_category_id', 'second' => 'charge_categories.id', 'type' => 'left'],
        ],
        'select' => [
            'charges.id as charge_id',
            'charges.date AS charge_date',
            'suppliers.name as supplier_name',
            'charge_categories.name as category_name',
            ['column' => 'charges.total_price', 'alias' => 'amount_mad'],
        ],
        'order_by' => [
            ['alias' => 'charge_id', 'direction' => 'asc'],
        ],
        'limit' => 10,
    ]);

    expect($validArgs['valid'])->toBeTrue();

    $result = $tool->execute($superAdmin, $validArgs['arguments']);
    expect($result['ok'])->toBeTrue()
        ->and($result['row_count'])->toBe(7)
        ->and($result['columns'])->toBe([
            'charge_id',
            'charge_date',
            'supplier_name',
            'category_name',
            'amount_mad',
        ]);

    $firstRow = $result['rows'][0];
    expect((int) $firstRow['charge_id'])->toBe($seeded['active_charges'][0]->id)
        ->and($firstRow['supplier_name'])->toBe('Armement Atlantique Sud')
        ->and($firstRow['category_name'])->toBe('Achats Matière Première')
        ->and((float) $firstRow['amount_mad'])->toBe(18500.75);

    // 2. Unsafe aliases MUST be rejected in validation
    $sqlInjectionAlias = $tool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'select' => ['charges.id as id; DROP TABLE charges'],
    ]);
    $leadingDigitAlias = $tool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'select' => ['charges.id as 123_invalid'],
    ]);
    $overlongAlias = $tool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'select' => ['charges.id as ' . str_repeat('a', 65)],
    ]);
    $unsafeObjectAlias = $tool->validateArguments([
        'mode' => 'query',
        'table' => 'charges',
        'select' => [['column' => 'charges.id', 'alias' => 'x; DELETE FROM charges']],
    ]);

    expect($sqlInjectionAlias['valid'])->toBeFalse()
        ->and($leadingDigitAlias['valid'])->toBeFalse()
        ->and($overlongAlias['valid'])->toBeFalse()
        ->and($unsafeObjectAlias['valid'])->toBeFalse();

    // 3. REDACTED_COLUMNS explicitly selected -> rejected with permission_denied
    $redactedExplicit = $tool->validateArguments([
        'mode' => 'query',
        'table' => 'users',
        'select' => ['users.id as user_id', 'users.password as secret_pwd'],
    ]);
    expect($redactedExplicit['valid'])->toBeTrue();
    $redactedExec = $tool->execute($superAdmin, $redactedExplicit['arguments']);
    expect($redactedExec['ok'])->toBeFalse()
        ->and($redactedExec['permission_denied'])->toBeTrue()
        ->and(strtolower((string) $redactedExec['error']))->toContain('redacted');

    // 4. Implicit column projection on users MUST strip password & remember_token in both query and export
    $usersQuery = $tool->execute($superAdmin, ['mode' => 'query', 'table' => 'users', 'limit' => 5]);
    expect($usersQuery['ok'])->toBeTrue()
        ->and($usersQuery['columns'])->not->toContain('password')
        ->and($usersQuery['columns'])->not->toContain('remember_token')
        ->and($usersQuery['rows'][0])->not->toHaveKeys(['password', 'remember_token']);

    $usersExport = $tool->execute($superAdmin, [
        'mode' => 'export',
        'table' => 'users',
        'formats' => ['csv'],
    ]);
    expect($usersExport['ok'])->toBeTrue()
        ->and($usersExport['columns'])->not->toContain('password')
        ->and($usersExport['columns'])->not->toContain('remember_token');
});

test('3. QueryErpDatabaseTool automatically disambiguates unaliased colliding join columns in query and export modes', function () {
    $user = expTestRoleUser('ChargesAnalyst', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');

    $baseParams = [
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id', 'type' => 'left'],
            ['table' => 'charge_categories', 'first' => 'charges.charge_category_id', 'second' => 'charge_categories.id', 'type' => 'left'],
        ],
        'select' => [
            'charges.id',
            'suppliers.id',
            'suppliers.name',
            'charge_categories.name',
            'charges.total_price',
        ],
        'order_by' => [
            ['column' => 'charges.id', 'direction' => 'asc'],
        ],
    ];

    // Query mode
    $queryValidated = $tool->validateArguments(array_merge(['mode' => 'query', 'limit' => 10], $baseParams));
    expect($queryValidated['valid'])->toBeTrue();
    $queryRes = $tool->execute($user, $queryValidated['arguments']);

    expect($queryRes['ok'])->toBeTrue()
        ->and($queryRes['columns'])->toBe([
            'id',
            'suppliers_id',
            'suppliers_name',
            'charge_categories_name',
            'total_price',
        ])
        ->and($queryRes['rows'])->toHaveCount(7);

    // Verify BOTH values survive in every row with zero silent key overwrite
    expect($queryRes['rows'][0]['suppliers_name'])->toBe('Armement Atlantique Sud')
        ->and($queryRes['rows'][0]['charge_categories_name'])->toBe('Achats Matière Première')
        ->and($queryRes['rows'][1]['suppliers_name'])->toBe('Afriquia Dakhla')
        ->and($queryRes['rows'][1]['charge_categories_name'])->toBe('Carburant & Énergie')
        ->and($queryRes['rows'][0])->toHaveKeys(['id', 'suppliers_id', 'suppliers_name', 'charge_categories_name']);

    // Export mode preserves exact disambiguated column names in CSV headers and data rows
    $exportValidated = $tool->validateArguments(array_merge([
        'mode' => 'export',
        'formats' => ['csv'],
        'title' => 'Disambiguated Charges',
    ], $baseParams));
    expect($exportValidated['valid'])->toBeTrue();
    $exportRes = $tool->execute($user, $exportValidated['arguments']);

    expect($exportRes['ok'])->toBeTrue()
        ->and($exportRes['columns'])->toBe([
            'id',
            'suppliers_id',
            'suppliers_name',
            'charge_categories_name',
            'total_price',
        ]);

    $exportRecord = AiExport::where('uuid', $exportRes['export_uuid'])->firstOrFail();
    $csvRows = expTestParseCsvBytes((string) Storage::disk('local')->get($exportRecord->csv_path));
    expect($csvRows[0])->toBe(['id', 'suppliers_id', 'suppliers_name', 'charge_categories_name', 'total_price'])
        ->and($csvRows[1][2])->toBe('Armement Atlantique Sud')
        ->and($csvRows[1][3])->toBe('Achats Matière Première')
        ->and($csvRows[2][2])->toBe('Afriquia Dakhla')
        ->and($csvRows[2][3])->toBe('Carburant & Énergie');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. SERVER-SIDE CSV + EXCEL EXPORT (QueryErpDatabaseTool + AiTabularExportService)
// ─────────────────────────────────────────────────────────────────────────────

test('4. mode: "export" generates UTF-8 BOM CSV + styled XLSX, excludes soft-deleted rows, preserves negative decimals, neutralizes formula injection, and returns exact file_export contract', function () {
    $user = expTestRoleUser('ChargesExporter', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');

    $validated = $tool->validateArguments([
        'mode' => 'export',
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id', 'type' => 'left'],
            ['table' => 'charge_categories', 'first' => 'charges.charge_category_id', 'second' => 'charge_categories.id', 'type' => 'left'],
        ],
        'select' => [
            'charges.id as charge_id',
            'charges.date as charge_date',
            'suppliers.name as supplier_name',
            'charge_categories.name as category_name',
            'charges.total_weight as weight_kg',
            'charges.total_price as total_price_mad',
            'charges.description as notes',
        ],
        'order_by' => [
            ['column' => 'charges.date', 'direction' => 'asc'],
        ],
        'title' => 'Nov 2026 Charges / Report [Full]: *Test*',
        'filename_prefix' => 'charges_nov_2026',
        'formats' => ['xlsx', 'csv'],
    ]);

    expect($validated['valid'])->toBeTrue();

    $result = $tool->execute($user, $validated['arguments']);

    expect($result['ok'])->toBeTrue()
        ->and($result['mode'])->toBe('export')
        ->and($result['tool_kind'])->toBe('database_export')
        ->and($result['row_count'])->toBe(7)
        ->and($result['truncated'])->toBeFalse()
        ->and($result['sample_rows'])->toHaveCount(AiTabularExportService::SAMPLE_ROW_LIMIT)
        ->and($result['ui_components'])->toHaveCount(1);

    // Verify exact file_export UI component contract
    $block = $result['ui_components'][0];
    $uuid = (string) $result['export_uuid'];
    expect($uuid)->not->toBeEmpty()
        ->and($block['type'])->toBe('file_export')
        ->and($block['export_uuid'])->toBe($uuid)
        ->and($block['title'])->toBe('Nov 2026 Charges / Report [Full]: *Test*')
        ->and($block['filename_base'])->toStartWith('charges_nov_2026')
        ->and($block['row_count'])->toBe(7)
        ->and($block['truncated'])->toBeFalse()
        ->and($block['columns'])->toBe([
            'charge_id',
            'charge_date',
            'supplier_name',
            'category_name',
            'weight_kg',
            'total_price_mad',
            'notes',
        ])
        ->and($block['formats'])->toBe(['xlsx', 'csv'])
        ->and($block['xlsx_url'])->toBe("/api/ai/exports/{$uuid}/download?format=xlsx")
        ->and($block['csv_url'])->toBe("/api/ai/exports/{$uuid}/download?format=csv")
        ->and($block['xlsx_size_bytes'])->toBeInt()->toBeGreaterThan(0)
        ->and($block['csv_size_bytes'])->toBeInt()->toBeGreaterThan(0)
        ->and($block['expires_at'])->toBeString()->not->toBeEmpty();

    // Verify AiUiBlueprintService accepts valid file_export & strictly rejects unsafe URLs
    $blueprint = app(AiUiBlueprintService::class);
    $validatedBlocks = $blueprint->parseAndValidate([$block], $user);
    expect($validatedBlocks)->toHaveCount(1)
        ->and($validatedBlocks[0]['type'])->toBe('file_export')
        ->and($validatedBlocks[0]['xlsx_url'])->toBe($block['xlsx_url']);

    $rejectedUnsafe = $blueprint->parseAndValidate([
        ['type' => 'file_export', 'xlsx_url' => 'https://evil.example/payload.xlsx'],
        ['type' => 'file_export', 'csv_url' => 'javascript:alert(1)'],
        ['type' => 'file_export', 'csv_url' => '/api/ai/exports/../../etc/passwd'],
    ], $user);
    expect($rejectedUnsafe)->toBeEmpty();

    // Verify AiExport DB row + hidden storage paths + physical files on local disk
    $export = AiExport::where('uuid', $uuid)->firstOrFail();
    expect($export->user_id)->toBe($user->id)
        ->and($export->row_count)->toBe(7)
        ->and($export->truncated)->toBeFalse()
        ->and($export->tables_referenced)->toEqualCanonicalizing(['charges', 'suppliers', 'charge_categories'])
        ->and($export->toArray())->not->toHaveKeys(['csv_path', 'xlsx_path'])
        ->and($export->csv_path)->toBe("ai_exports/{$user->id}/{$uuid}.csv")
        ->and($export->xlsx_path)->toBe("ai_exports/{$user->id}/{$uuid}.xlsx")
        ->and(Storage::disk('local')->exists($export->csv_path))->toBeTrue()
        ->and(Storage::disk('local')->exists($export->xlsx_path))->toBeTrue();

    // ── CSV verification ──
    $csvBytes = (string) Storage::disk('local')->get($export->csv_path);
    expect(str_starts_with($csvBytes, "\xEF\xBB\xBF"))->toBeTrue()
        ->and($csvBytes)->not->toContain('MUST_NOT_APPEAR_SOFT_DELETED');

    $csvRows = expTestParseCsvBytes($csvBytes);
    expect($csvRows)->toHaveCount(8) // 1 header + 7 active data rows
        ->and($csvRows[0])->toBe($block['columns'])
        // Row 1: UTF-8 accents preserved
        ->and($csvRows[1][6])->toBe('Réception Café Dakhla — Équipe Été')
        // Row 2: negative decimals preserved as numeric strings (NOT prefixed with ')
        ->and($csvRows[2][4])->toBe('-45.67')
        ->and($csvRows[2][5])->toBe('-123.45')
        // Rows 3..7: formula-injection payloads neutralized with leading single quote '
        ->and($csvRows[3][6])->toBe("'=CMD|' /C calc'!A0")
        ->and($csvRows[4][6])->toBe("'+SUM(1,2)")
        ->and($csvRows[5][6])->toBe("'@HYPERLINK(\"http://evil.test\",\"click\")")
        ->and($csvRows[6][6])->toBe("'-TEXT")
        ->and($csvRows[7][6])->toBe("'\tTAB_FORMULA_TEST");

    // ── XLSX round-trip verification via PhpSpreadsheet IOFactory ──
    $xlsxBytes = (string) Storage::disk('local')->get($export->xlsx_path);
    expect(substr($xlsxBytes, 0, 4))->toBe("PK\x03\x04");

    $tmpXlsx = tempnam(sys_get_temp_dir(), 'pest_xlsx_check_');
    expect($tmpXlsx)->not->toBeFalse();

    try {
        file_put_contents($tmpXlsx, $xlsxBytes);
        $spreadsheet = IOFactory::load($tmpXlsx);
        $sheet = $spreadsheet->getActiveSheet();

        $lastCol = Coordinate::stringFromColumnIndex(count($block['columns'])); // 'G'

        // Sheet title sanitized (<=31 chars, invalid characters stripped)
        expect(mb_strlen($sheet->getTitle(), 'UTF-8'))->toBeLessThanOrEqual(31)
            ->and($sheet->getTitle())->not->toMatch('/[\[\]:\*\?\/\\\\]/');

        // Exact row count: 1 header + 7 data rows = 8
        expect($sheet->getHighestDataRow())->toBe(8)
            ->and($sheet->getFreezePane())->toBe('A2')
            ->and($sheet->getAutoFilter()->getRange())->toBe("A1:{$lastCol}8");

        // Header fill #1565C0 + bold white font
        $headerStyle = $sheet->getStyle('A1');
        expect($headerStyle->getFill()->getFillType())->toBe(Fill::FILL_SOLID)
            ->and(strtoupper((string) $headerStyle->getFill()->getStartColor()->getRGB()))->toBe('1565C0')
            ->and($headerStyle->getFont()->getBold())->toBeTrue()
            ->and(strtoupper((string) $headerStyle->getFont()->getColor()->getRGB()))->toBe('FFFFFF');

        // Row 3 in Excel (data row 2): negative decimal -123.45 preserved as NUMERIC cell
        $negPriceCell = $sheet->getCell('F3');
        expect($negPriceCell->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and((float) $negPriceCell->getValue())->toBe(-123.45);

        $negWeightCell = $sheet->getCell('E3');
        expect($negWeightCell->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and((float) $negWeightCell->getValue())->toBe(-45.67);

        // Rows 4..8 in Excel (data rows 3..7): formula strings stored as neutralized STRING cells
        expect($sheet->getCell('G4')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('G4')->getValue())->toBe("'=CMD|' /C calc'!A0")
            ->and($sheet->getCell('G5')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('G5')->getValue())->toBe("'+SUM(1,2)")
            ->and($sheet->getCell('G6')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('G6')->getValue())->toBe("'@HYPERLINK(\"http://evil.test\",\"click\")")
            ->and($sheet->getCell('G7')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('G7')->getValue())->toBe("'-TEXT")
            ->and($sheet->getCell('G8')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('G8')->getValue())->toBe("'\tTAB_FORMULA_TEST");

        // Confirm soft-deleted sentinel never appears anywhere in sheet values
        $allSheetText = json_encode($sheet->toArray(null, true, false, false)) ?: '';
        expect($allSheetText)->not->toContain('MUST_NOT_APPEAR_SOFT_DELETED');

        $spreadsheet->disconnectWorksheets();
    } finally {
        if (is_string($tmpXlsx) && is_file($tmpXlsx)) {
            @unlink($tmpXlsx);
        }
    }
});

test('5. mode: "export" enforces max_rows truncation cap and single-format selection', function () {
    $user = expTestRoleUser('TruncateExporter', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset(); // 7 active rows

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');

    $validated = $tool->validateArguments([
        'mode' => 'export',
        'table' => 'charges',
        'select' => ['charges.id', 'charges.date', 'charges.total_price'],
        'order_by' => [['column' => 'charges.id', 'direction' => 'asc']],
        'formats' => ['csv'],
        'max_rows' => 3,
        'title' => 'Capped Charges Export',
    ]);

    expect($validated['valid'])->toBeTrue();

    $result = $tool->execute($user, $validated['arguments']);
    expect($result['ok'])->toBeTrue()
        ->and($result['row_count'])->toBe(3)
        ->and($result['truncated'])->toBeTrue()
        ->and($result['sample_rows'])->toHaveCount(3);

    $block = $result['ui_components'][0];
    expect($block['truncated'])->toBeTrue()
        ->and($block['row_count'])->toBe(3)
        ->and($block['formats'])->toBe(['csv'])
        ->and($block)->toHaveKey('csv_url')
        ->and($block)->not->toHaveKey('xlsx_url');

    $export = AiExport::where('uuid', $result['export_uuid'])->firstOrFail();
    expect($export->truncated)->toBeTrue()
        ->and($export->row_count)->toBe(3)
        ->and($export->csv_path)->not->toBeNull()
        ->and($export->xlsx_path)->toBeNull();

    $csvRows = expTestParseCsvBytes((string) Storage::disk('local')->get($export->csv_path));
    expect($csvRows)->toHaveCount(4); // 1 header + 3 capped data rows

    // Requesting unavailable xlsx format on a CSV-only export returns 410
    Sanctum::actingAs($user);
    $this->get("/api/ai/exports/{$export->uuid}/download?format=xlsx")->assertStatus(410);
});

test('6. mode: "export" enforces RBAC on primary and joined tables and creates zero AiExport rows or files when denied', function () {
    $warehouseOnlyUser = expTestRoleUser('WarehouseOnly', ['ai_prompt.view', 'warehouses.view']);
    $chargesOnlyUser = expTestRoleUser('ChargesOnly', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');

    // Denied on primary table (charges)
    $deniedPrimary = $tool->execute($warehouseOnlyUser, [
        'mode' => 'export',
        'table' => 'charges',
        'formats' => ['xlsx', 'csv'],
    ]);

    expect($deniedPrimary['ok'])->toBeFalse()
        ->and($deniedPrimary['permission_denied'])->toBeTrue()
        ->and($deniedPrimary['denied_tables'])->toContain('charges');

    // Denied on joined table (charges user joining unauthorized spare_parts)
    $deniedJoin = $tool->execute($chargesOnlyUser, [
        'mode' => 'export',
        'table' => 'charges',
        'joins' => [
            ['table' => 'spare_parts', 'first' => 'charges.id', 'second' => 'spare_parts.id', 'type' => 'left'],
        ],
        'formats' => ['xlsx', 'csv'],
    ]);

    expect($deniedJoin['ok'])->toBeFalse()
        ->and($deniedJoin['permission_denied'])->toBeTrue()
        ->and($deniedJoin['denied_tables'])->toContain('spare_parts');

    expect(AiExport::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('ai_exports'))->toBe([]);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. DOWNLOAD ENDPOINT SECURITY (GET /api/ai/exports/{uuid}/download)
// ─────────────────────────────────────────────────────────────────────────────

test('7. GET /api/ai/exports/{uuid}/download streams CSV and XLSX with RFC 5987 headers and security controls for owner', function () {
    $owner = expTestRoleUser('ExportOwner', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');
    $exportRes = $tool->execute($owner, [
        'mode' => 'export',
        'table' => 'charges',
        'select' => ['charges.id', 'charges.date', 'charges.total_price'],
        'filename_prefix' => 'charges_owner_check',
        'formats' => ['xlsx', 'csv'],
    ]);
    $uuid = (string) $exportRes['export_uuid'];

    Sanctum::actingAs($owner);

    // 1. Download CSV
    $csvResp = $this->get("/api/ai/exports/{$uuid}/download?format=csv")->assertOk();
    $csvContentType = (string) $csvResp->headers->get('Content-Type');
    $csvDisposition = (string) $csvResp->headers->get('Content-Disposition');
    $csvCacheControl = (string) $csvResp->headers->get('Cache-Control');

    expect($csvContentType)->toContain('text/csv')
        ->and($csvDisposition)->toContain('attachment;')
        ->and($csvDisposition)->toContain('.csv"')
        ->and($csvDisposition)->toContain("filename*=UTF-8''")
        ->and($csvResp->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($csvCacheControl)->toContain('no-store')
        ->and($csvCacheControl)->toContain('private')
        ->and((string) $csvResp->headers->get('Access-Control-Expose-Headers'))->toContain('Content-Disposition');

    $csvBytes = $csvResp->streamedContent();
    expect(str_starts_with($csvBytes, "\xEF\xBB\xBF"))->toBeTrue()
        ->and(expTestParseCsvBytes($csvBytes))->toHaveCount(8);

    // 2. Download XLSX (explicit format=xlsx and default omitted format)
    $xlsxResp = $this->get("/api/ai/exports/{$uuid}/download?format=xlsx")->assertOk();
    $xlsxDisposition = (string) $xlsxResp->headers->get('Content-Disposition');
    $xlsxCacheControl = (string) $xlsxResp->headers->get('Cache-Control');

    expect($xlsxResp->headers->get('Content-Type'))
        ->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($xlsxDisposition)->toContain('attachment;')
        ->and($xlsxDisposition)->toContain('.xlsx"')
        ->and($xlsxDisposition)->toContain("filename*=UTF-8''")
        ->and($xlsxResp->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($xlsxCacheControl)->toContain('no-store')
        ->and($xlsxCacheControl)->toContain('private');

    $xlsxBytes = $xlsxResp->streamedContent();
    expect(substr($xlsxBytes, 0, 4))->toBe("PK\x03\x04");

    $defaultXlsxResp = $this->get("/api/ai/exports/{$uuid}/download")->assertOk();
    expect(substr($defaultXlsxResp->streamedContent(), 0, 4))->toBe("PK\x03\x04");
});

test('8. GET /api/ai/exports/{uuid}/download enforces 422, 404, 403 (even against Super Admin), 410 expiry, 403 live RBAC revocation, and 410 missing file', function () {
    $ownerRole = Role::create([
        'name' => 'RevocableOwner ' . Str::random(6),
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view'],
    ]);
    $owner = User::factory()->create([
        'role_id' => $ownerRole->id,
        'is_active' => true,
    ]);

    $otherRegularUser = expTestRoleUser('OtherChargesUser', ['ai_prompt.view', 'charges.view']);
    $otherSuperAdmin = expTestRoleUser('OtherSuperAdmin', [], isSuperAdmin: true);
    expTestSeedChargesDataset();

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');
    $exportRes = $tool->execute($owner, [
        'mode' => 'export',
        'table' => 'charges',
        'select' => ['charges.id', 'charges.total_price'],
        'formats' => ['xlsx', 'csv'],
    ]);
    $uuid = (string) $exportRes['export_uuid'];
    $export = AiExport::where('uuid', $uuid)->firstOrFail();

    // Unauthenticated -> 401
    $this->getJson("/api/ai/exports/{$uuid}/download?format=csv")->assertStatus(401);

    // Invalid format -> 422
    Sanctum::actingAs($owner);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=pdf")->assertStatus(422);

    // Unknown UUID -> 404
    $this->getJson('/api/ai/exports/00000000-0000-4000-8000-000000000000/download?format=csv')->assertStatus(404);

    // Non-owner regular user (even with charges.view) -> 403
    Sanctum::actingAs($otherRegularUser);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=csv")->assertStatus(403);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=xlsx")->assertStatus(403);

    // Non-owner Super Admin -> STRICT 403 (zero cross-user bypass!)
    Sanctum::actingAs($otherSuperAdmin);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=csv")->assertStatus(403);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=xlsx")->assertStatus(403);

    // Live download-time RBAC revocation: owner initially succeeds (200), then loses charges.view -> 403
    Sanctum::actingAs($owner);
    $this->get("/api/ai/exports/{$uuid}/download?format=csv")->assertOk();

    $ownerRole->update(['permissions' => ['ai_prompt.view']]);
    Cache::flush();
    $owner->refresh()->unsetRelation('role');
    Sanctum::actingAs($owner);

    $revokedCsv = $this->getJson("/api/ai/exports/{$uuid}/download?format=csv")->assertStatus(403);
    expect($revokedCsv->json('denied_tables'))->toContain('charges');
    $revokedXlsx = $this->getJson("/api/ai/exports/{$uuid}/download?format=xlsx")->assertStatus(403);
    expect($revokedXlsx->json('denied_tables'))->toContain('charges');

    // Restore charges.view so we can test expiry & missing file checks
    $ownerRole->update(['permissions' => ['ai_prompt.view', 'charges.view']]);
    Cache::flush();
    $owner->refresh()->unsetRelation('role');
    Sanctum::actingAs($owner);
    $this->get("/api/ai/exports/{$uuid}/download?format=csv")->assertOk();

    // Expired export -> 410
    $export->update(['expires_at' => now()->subMinute()]);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=csv")->assertStatus(410);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=xlsx")->assertStatus(410);

    // Unexpire & delete physical CSV file on disk -> 410 for CSV while XLSX remains 200
    $export->update(['expires_at' => now()->addHours(12)]);
    Storage::disk('local')->delete($export->csv_path);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=csv")->assertStatus(410);
    $this->get("/api/ai/exports/{$uuid}/download?format=xlsx")->assertOk();

    // Delete physical XLSX file too -> 410
    Storage::disk('local')->delete($export->xlsx_path);
    $this->getJson("/api/ai/exports/{$uuid}/download?format=xlsx")->assertStatus(410);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. PRUNE COMMAND (ai:prune-expired-exports)
// ─────────────────────────────────────────────────────────────────────────────

test('9. ai:prune-expired-exports deletes expired AiExport rows and disk files while keeping unexpired exports intact', function () {
    $user = expTestRoleUser('PruneUser', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');

    $exp1Res = $tool->execute($user, ['mode' => 'export', 'table' => 'charges', 'formats' => ['xlsx', 'csv'], 'title' => 'Expired 1']);
    $exp2Res = $tool->execute($user, ['mode' => 'export', 'table' => 'charges', 'formats' => ['xlsx', 'csv'], 'title' => 'Expired 2']);
    $freshRes = $tool->execute($user, ['mode' => 'export', 'table' => 'charges', 'formats' => ['xlsx', 'csv'], 'title' => 'Fresh Export']);

    $exp1 = AiExport::where('uuid', $exp1Res['export_uuid'])->firstOrFail();
    $exp2 = AiExport::where('uuid', $exp2Res['export_uuid'])->firstOrFail();
    $fresh = AiExport::where('uuid', $freshRes['export_uuid'])->firstOrFail();

    $exp1->update(['expires_at' => now()->subMinutes(5)]);
    $exp2->update(['expires_at' => now()->subHours(26)]);
    $fresh->update(['expires_at' => now()->addHours(20)]);

    $this->artisan('ai:prune-expired-exports')
        ->expectsOutputToContain('Pruned 2 expired AI export record(s) and 4 file(s).')
        ->assertExitCode(0);

    expect(AiExport::find($exp1->id))->toBeNull()
        ->and(AiExport::find($exp2->id))->toBeNull()
        ->and(AiExport::find($fresh->id))->not->toBeNull();

    $disk = Storage::disk('local');
    expect($disk->exists($exp1->csv_path))->toBeFalse()
        ->and($disk->exists($exp1->xlsx_path))->toBeFalse()
        ->and($disk->exists($exp2->csv_path))->toBeFalse()
        ->and($disk->exists($exp2->xlsx_path))->toBeFalse()
        ->and($disk->exists($fresh->csv_path))->toBeTrue()
        ->and($disk->exists($fresh->xlsx_path))->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. NARRATION RESET & <tool_call> XML LEAK SANITIZATION (UNIT + ORCHESTRATOR + SSE)
// ─────────────────────────────────────────────────────────────────────────────

test('10. AiContentSanitizer strips complete, nested, unclosed, and orphan tool-call XML (including 1-byte streaming chunks) while preserving markdown, SQL, and math', function () {
    $rawMixed = implode("\n", [
        'Total charges where x < 100 and margin > 0:',
        '```sql',
        'SELECT id, total_price FROM charges WHERE total_price < 100;',
        '```',
        '<tool_call><function=query_erp_database><parameter=filters>[{"column":"date","operator":">=","value":"2026-11-01"}]</parameter></function></tool_call>',
        'All figures verified.</parameter></function></tool_call>',
        '<|tool_call|>{"name":"query_erp_database","arguments":{"table":"charges"}}<|/tool_call|>',
        '<tool_call><function=query_erp_database><parameter=table>charges',
    ]);

    $cleaned = AiContentSanitizer::stripLeakedToolCallXml($rawMixed);

    expect($cleaned)->toContain('Total charges where x < 100 and margin > 0:')
        ->and($cleaned)->toContain('SELECT id, total_price FROM charges WHERE total_price < 100;')
        ->and($cleaned)->toContain('All figures verified.')
        ->and($cleaned)->not->toContain('<tool_call')
        ->and($cleaned)->not->toContain('</tool_call')
        ->and($cleaned)->not->toContain('<|tool_call|>')
        ->and($cleaned)->not->toContain('<function=')
        ->and($cleaned)->not->toContain('</function')
        ->and($cleaned)->not->toContain('<parameter=')
        ->and($cleaned)->not->toContain('</parameter');

    // Streaming holdback filter fed 1 byte at a time across every tag boundary
    $streamedOut = '';
    $filter = AiContentSanitizer::createStreamXmlFilter(function (string $chunk) use (&$streamedOut): void {
        $streamedOut .= $chunk;
    });

    $len = strlen($rawMixed);
    for ($i = 0; $i < $len; $i++) {
        ($filter['push'])($rawMixed[$i]);
    }
    ($filter['flush'])();

    expect($streamedOut)->toContain('Total charges where x < 100 and margin > 0:')
        ->and($streamedOut)->toContain('SELECT id, total_price FROM charges WHERE total_price < 100;')
        ->and($streamedOut)->toContain('All figures verified.')
        ->and($streamedOut)->not->toContain('<tool_call')
        ->and($streamedOut)->not->toContain('</tool_call')
        ->and($streamedOut)->not->toContain('<|tool_call|>')
        ->and($streamedOut)->not->toContain('<function=')
        ->and($streamedOut)->not->toContain('</function')
        ->and($streamedOut)->not->toContain('<parameter=')
        ->and($streamedOut)->not->toContain('</parameter');

    // Verify reset() clears mid-tag buffered state cleanly
    $resetOut = '';
    $resetFilter = AiContentSanitizer::createStreamXmlFilter(function (string $chunk) use (&$resetOut): void {
        $resetOut .= $chunk;
    });
    ($resetFilter['push'])('Old preface <tool_c');
    ($resetFilter['reset'])();
    $resetOut = '';
    ($resetFilter['push'])('Clean final answer with y < 50.');
    ($resetFilter['flush'])();
    expect($resetOut)->toBe('Clean final answer with y < 50.');

    // Verify XML tool call recovery parser supports both Qwen XML and Hermes JSON formats
    $recovered = AiContentSanitizer::extractXmlToolCalls(
        '<tool_call><function=query_erp_database><parameter=table>charges</parameter><parameter=limit>25</parameter></function></tool_call>'
        . '<tool_call>{"name":"app_navigation","arguments":{"query":"charges"}}</tool_call>'
    );
    expect($recovered)->toHaveCount(2)
        ->and($recovered[0]['function']['name'])->toBe('query_erp_database')
        ->and(json_decode($recovered[0]['function']['arguments'], true))->toBe(['table' => 'charges', 'limit' => 25])
        ->and($recovered[1]['function']['name'])->toBe('app_navigation')
        ->and(json_decode($recovered[1]['function']['arguments'], true))->toBe(['query' => 'charges']);
});

test('11. AiAgentOrchestrator fires onAnswerReset on pre-tool narration and keeps ONLY the final answer round in content', function () {
    $user = expTestRoleUser('AgentUser', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();

    // Streaming multi-round: Round 1 emits pre-tool narration + tool call; Round 2 emits final answer
    expTestBindMockLm([
        new Response(200, ['Content-Type' => 'text/event-stream'], expTestToolCallsSseBody(
            [[
                'id' => 'call_round1_charges',
                'name' => 'query_erp_database',
                'arguments' => (string) json_encode(['mode' => 'query', 'table' => 'charges', 'limit' => 5]),
            ]],
            'Let me pull the remaining rows for November...'
        )),
        new Response(200, ['Content-Type' => 'text/event-stream'], expTestChunkedAnswerSseBody([
            'Here is the final November summary: ',
            '7 active charges found.',
        ])),
    ]);

    $resets = [];
    $deltasBeforeReset = '';
    $deltasAfterReset = '';
    $hasReset = false;

    $result = app(AiAgentOrchestrator::class)->run(
        $user,
        [['role' => 'user', 'content' => 'Summarize November charges']],
        'lmstudio-community/Qwen3.8-27B-GGUF',
        ['stream' => true, 'thinking_mode' => 'off'],
        [
            'onAnswerDelta' => function (string $delta) use (&$deltasBeforeReset, &$deltasAfterReset, &$hasReset): void {
                if ($hasReset) {
                    $deltasAfterReset .= $delta;
                } else {
                    $deltasBeforeReset .= $delta;
                }
            },
            'onAnswerReset' => function (array $payload) use (&$resets, &$hasReset): void {
                $resets[] = $payload;
                $hasReset = true;
            },
        ]
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['rounds'])->toBe(2)
        ->and($resets)->toHaveCount(1)
        ->and($resets[0]['reason'])->toBe('tool_round')
        ->and($resets[0]['round'])->toBe(1)
        ->and($deltasBeforeReset)->toContain('Let me pull the remaining rows')
        ->and($deltasAfterReset)->toBe('Here is the final November summary: 7 active charges found.')
        ->and($result['content'])->toBe('Here is the final November summary: 7 active charges found.')
        ->and($result['content'])->not->toContain('Let me pull the remaining rows');

    // Non-streaming multi-round also discards Round 1 pre-tool text from final content
    expTestBindMockLm([
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Checking database now, please wait...',
                    'tool_calls' => [[
                        'id' => 'call_sync_r1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'query_erp_database',
                            'arguments' => (string) json_encode(['mode' => 'query', 'table' => 'charges', 'limit' => 2]),
                        ],
                    ]],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Final non-streaming summary: 2 rows inspected.',
                ],
            ]],
        ])),
    ]);

    $syncRes = app(AiAgentOrchestrator::class)->run(
        $user,
        [['role' => 'user', 'content' => 'Check charges']],
        'lmstudio-community/Qwen3.8-27B-GGUF',
        ['stream' => false, 'thinking_mode' => 'off']
    );

    expect($syncRes['ok'])->toBeTrue()
        ->and($syncRes['content'])->toBe('Final non-streaming summary: 2 rows inspected.')
        ->and($syncRes['content'])->not->toContain('Checking database now');
});

test('12. AiAgentOrchestrator Round 7 (MAX_ROUNDS=6 exhaustion) omits tools, injects no-tools/no-XML notice, and strips raw <tool_call> XML from streamed deltas & final content', function () {
    $user = expTestRoleUser('MaxRoundsUser', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();

    // 6 distinct tool-calling rounds (limit: 1..6) so none are duplicate-blocked
    $responses = [];
    for ($r = 1; $r <= AiAgentOrchestrator::MAX_ROUNDS; $r++) {
        $responses[] = new Response(200, ['Content-Type' => 'text/event-stream'], expTestToolCallsSseBody(
            [[
                'id' => "call_r{$r}",
                'name' => 'query_erp_database',
                'arguments' => (string) json_encode([
                    'mode' => 'query',
                    'table' => 'charges',
                    'select' => ['charges.id', 'charges.total_price'],
                    'limit' => $r,
                ]),
            ]],
            $r === 1 ? 'Intermediate narration round 1...' : ''
        ));
    }

    // Round 7 (synthesis after MAX_ROUNDS=6): mocked LLM leaks raw <tool_call> XML split across chunks
    $responses[] = new Response(200, ['Content-Type' => 'text/event-stream'], expTestChunkedAnswerSseBody([
        'Completed analysis of retrieved charges. ',
        '<tool_cal',
        'l><function=query_erp_database><parameter=table>charges</parameter>',
        '<parameter=limit>50</parameter></function></tool_call>',
        ' All totals are ready.',
    ]));

    $history = [];
    expTestBindMockLm($responses, $history);

    $streamedDeltas = '';
    $resets = 0;

    $result = app(AiAgentOrchestrator::class)->run(
        $user,
        [['role' => 'user', 'content' => 'Analyze all November charges thoroughly']],
        'lmstudio-community/Qwen3.8-27B-GGUF',
        ['stream' => true, 'thinking_mode' => 'off'],
        [
            'onAnswerDelta' => function (string $delta) use (&$streamedDeltas): void {
                $streamedDeltas .= $delta;
            },
            'onAnswerReset' => function () use (&$resets, &$streamedDeltas): void {
                $resets++;
                $streamedDeltas = '';
            },
        ]
    );

    // Inspect outgoing /chat/completions HTTP payloads
    $chatReqs = array_values(array_filter(
        $history,
        fn (array $h): bool => str_contains((string) $h['request']->getUri()->getPath(), '/chat/completions')
    ));

    expect($chatReqs)->toHaveCount(7);

    // Rounds 1..6 MUST include tools
    for ($i = 0; $i < 6; $i++) {
        $body = json_decode((string) $chatReqs[$i]['request']->getBody(), true);
        expect($body['tools'] ?? [])->not->toBeEmpty();
    }

    // Round 7 MUST omit tools and include the no-tools/no-XML notice
    $round7Body = json_decode((string) $chatReqs[6]['request']->getBody(), true);
    expect(array_key_exists('tools', $round7Body))->toBeFalse();

    $round7Messages = $round7Body['messages'] ?? [];
    $lastNoticeMsg = end($round7Messages);
    expect($lastNoticeMsg['role'] ?? null)->toBe('user')
        ->and((string) ($lastNoticeMsg['content'] ?? ''))->toContain('Maximum tool-calling rounds reached')
        ->and((string) ($lastNoticeMsg['content'] ?? ''))->toContain('tools are now disabled')
        ->and((string) ($lastNoticeMsg['content'] ?? ''))->toContain('<tool_call>');

    // Zero <tool_call>, <function=, or <parameter= in streamed deltas OR final content
    expect($resets)->toBe(1)
        ->and($streamedDeltas)->toContain('Completed analysis of retrieved charges.')
        ->and($streamedDeltas)->toContain('All totals are ready.')
        ->and($streamedDeltas)->not->toContain('<tool_call')
        ->and($streamedDeltas)->not->toContain('<function=')
        ->and($streamedDeltas)->not->toContain('<parameter=')
        ->and($result['content'])->toContain('Completed analysis of retrieved charges.')
        ->and($result['content'])->toContain('All totals are ready.')
        ->and($result['content'])->not->toContain('Intermediate narration round 1')
        ->and($result['content'])->not->toContain('<tool_call')
        ->and($result['content'])->not->toContain('<function=')
        ->and($result['content'])->not->toContain('<parameter=');
});

test('13. AiAssistantController SSE /api/ai/chat/stream emits answer_reset, links AiExport to conversation & message, emits file_export UI, and strips leaked XML from deltas & DB', function () {
    $user = expTestRoleUser('SseExportUser', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();
    Sanctum::actingAs($user);

    // ── Part A: 2-round SSE export with pre-tool narration + leaked unclosed/orphan XML in final round ──
    $sseExportResponses = array_merge(expTestDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'text/event-stream'], expTestToolCallsSseBody(
            [[
                'id' => 'call_sse_export_1',
                'name' => 'query_erp_database',
                'arguments' => (string) json_encode([
                    'mode' => 'export',
                    'table' => 'charges',
                    'joins' => [
                        ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id', 'type' => 'left'],
                    ],
                    'select' => [
                        'charges.id as charge_id',
                        'charges.date as charge_date',
                        'suppliers.name as supplier_name',
                        'charges.total_price as amount_mad',
                    ],
                    'title' => 'November Charges Export',
                    'filename_prefix' => 'nov_charges_sse',
                    'formats' => ['xlsx', 'csv'],
                ]),
            ]],
            'Hold on, I am pulling all November charges for your export...'
        )),
        new Response(200, ['Content-Type' => 'text/event-stream'], expTestChunkedAnswerSseBody([
            'Your November charges export (7 rows) is ready below. ',
            '<tool_call><function=query_erp_database><parameter=limit>50',
        ])),
    ]);

    expTestBindMockLm($sseExportResponses);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Export all November charges to Excel and CSV',
        'thinking_mode' => 'off',
    ])->assertOk();

    $frames = expTestParseSse($streamRes->streamedContent());
    $eventNames = array_column($frames, 'event');

    expect($eventNames)->toContain('meta', 'tool_start', 'tool_result', 'answer_reset', 'ui', 'answer_delta', 'done');

    // Verify answer_reset emitted for intermediate narration round
    $resetFrame = collect($frames)->firstWhere('event', 'answer_reset');
    expect($resetFrame)->not->toBeNull()
        ->and($resetFrame['data']['reason'])->toBe('tool_round')
        ->and($resetFrame['data']['round'])->toBe(1);

    // Collect answer_delta text emitted AFTER answer_reset
    $resetIndex = array_search('answer_reset', $eventNames, true);
    $postResetAnswer = '';
    foreach ($frames as $idx => $frame) {
        if ($idx > $resetIndex && $frame['event'] === 'answer_delta') {
            $postResetAnswer .= (string) ($frame['data']['delta'] ?? '');
        }
    }

    expect($postResetAnswer)->toContain('Your November charges export (7 rows) is ready below.')
        ->and($postResetAnswer)->not->toContain('Hold on, I am pulling')
        ->and($postResetAnswer)->not->toContain('<tool_call')
        ->and($postResetAnswer)->not->toContain('<function=')
        ->and($postResetAnswer)->not->toContain('<parameter=');

    // Verify file_export emitted in SSE ui event AND in done payload
    $uiFrame = collect($frames)->firstWhere('event', 'ui');
    expect($uiFrame)->not->toBeNull();
    $emittedExportBlock = collect($uiFrame['data']['ui_components'] ?? [])->firstWhere('type', 'file_export');
    expect($emittedExportBlock)->not->toBeNull()
        ->and($emittedExportBlock['row_count'])->toBe(7)
        ->and($emittedExportBlock['formats'])->toBe(['xlsx', 'csv']);

    $doneFrame = collect($frames)->firstWhere('event', 'done')['data'];
    expect($doneFrame['ok'])->toBeTrue()
        ->and($doneFrame['message']['content'])->toBe('Your November charges export (7 rows) is ready below.')
        ->and($doneFrame['message']['content'])->not->toContain('Hold on, I am pulling')
        ->and($doneFrame['message']['content'])->not->toContain('<tool_call')
        ->and(collect($doneFrame['message']['ui_components'])->firstWhere('type', 'file_export'))->not->toBeNull();

    // Verify persisted AiMessage and AiExport linking (conversation_id + ai_message_id)
    $convId = (int) $doneFrame['conversation_id'];
    $assistantMsgId = (int) $doneFrame['assistant_message_id'];
    $persistedMsg = AiMessage::findOrFail($assistantMsgId);

    expect($persistedMsg->content)->toBe('Your November charges export (7 rows) is ready below.')
        ->and($persistedMsg->content)->not->toContain('<tool_call')
        ->and(collect($persistedMsg->ui_components)->firstWhere('type', 'file_export'))->not->toBeNull();

    $exportRecord = AiExport::where('uuid', $emittedExportBlock['export_uuid'])->firstOrFail();
    expect($exportRecord->user_id)->toBe($user->id)
        ->and($exportRecord->conversation_id)->toBe($convId)
        ->and($exportRecord->ai_message_id)->toBe($assistantMsgId);

    // End-to-end download via emitted URLs succeeds immediately for owner
    $dlXlsx = $this->get($emittedExportBlock['xlsx_url'])->assertOk();
    expect(substr($dlXlsx->streamedContent(), 0, 4))->toBe("PK\x03\x04");
    $dlCsv = $this->get($emittedExportBlock['csv_url'])->assertOk();
    expect(str_starts_with($dlCsv->streamedContent(), "\xEF\xBB\xBF"))->toBeTrue();

    // ── Part B: Round 7 exhaustion over SSE /api/ai/chat/stream strips COMPLETE <tool_call> XML before SSE & DB persistence ──
    Cache::flush();
    $round7SseResponses = expTestDiscoveryResponses();
    for ($r = 1; $r <= AiAgentOrchestrator::MAX_ROUNDS; $r++) {
        $round7SseResponses[] = new Response(200, ['Content-Type' => 'text/event-stream'], expTestToolCallsSseBody([[
            'id' => "call_sse_r7_{$r}",
            'name' => 'query_erp_database',
            'arguments' => (string) json_encode([
                'mode' => 'query',
                'table' => 'charges',
                'select' => ['charges.id', 'charges.date'],
                'limit' => $r,
            ]),
        ]]));
    }
    $round7SseResponses[] = new Response(200, ['Content-Type' => 'text/event-stream'], expTestChunkedAnswerSseBody([
        'Final Round 7 synthesis answer. ',
        '<tool_call><function=query_erp_database><parameter=table>charges</parameter></function></tool_call>',
        ' End of report.',
    ]));

    expTestBindMockLm($round7SseResponses);

    $r7Stream = $this->post('/api/ai/chat/stream', [
        'message' => 'Run deep multi-round audit of charges',
        'thinking_mode' => 'off',
    ])->assertOk();

    $r7Frames = expTestParseSse($r7Stream->streamedContent());
    $r7Deltas = collect($r7Frames)
        ->where('event', 'answer_delta')
        ->pluck('data.delta')
        ->implode('');
    $r7Done = collect($r7Frames)->firstWhere('event', 'done')['data'];
    $r7Persisted = AiMessage::findOrFail((int) $r7Done['assistant_message_id']);

    foreach ([$r7Deltas, (string) $r7Done['message']['content'], (string) $r7Persisted->content] as $textOut) {
        expect($textOut)->toContain('Final Round 7 synthesis answer.')
            ->and($textOut)->toContain('End of report.')
            ->and($textOut)->not->toContain('<tool_call')
            ->and($textOut)->not->toContain('<function=')
            ->and($textOut)->not->toContain('<parameter=');
    }

    // ── Part C: Synchronous POST /api/ai/chat also links AiExport & strips leaked XML ──
    Cache::flush();
    $syncResponses = array_merge(expTestDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Generating export synchronously...',
                    'tool_calls' => [[
                        'id' => 'call_sync_export_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'query_erp_database',
                            'arguments' => (string) json_encode([
                                'mode' => 'export',
                                'table' => 'charges',
                                'select' => ['charges.id', 'charges.total_price'],
                                'formats' => ['csv'],
                                'title' => 'Sync Charges CSV',
                            ]),
                        ],
                    ]],
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Sync export ready.<tool_call><function=query_erp_database><parameter=table>charges',
                ],
            ]],
        ])),
    ]);

    expTestBindMockLm($syncResponses);

    $syncChat = $this->postJson('/api/ai/chat', [
        'message' => 'Export charges as CSV',
        'thinking_mode' => 'off',
    ])->assertOk();

    $syncExportBlock = collect($syncChat->json('ui_components'))->firstWhere('type', 'file_export');
    expect($syncExportBlock)->not->toBeNull()
        ->and($syncChat->json('answer'))->toBe('Sync export ready.')
        ->and($syncChat->json('answer'))->not->toContain('Generating export synchronously')
        ->and($syncChat->json('answer'))->not->toContain('<tool_call');

    $syncExport = AiExport::where('uuid', $syncExportBlock['export_uuid'])->firstOrFail();
    expect($syncExport->conversation_id)->toBe((int) $syncChat->json('conversation_id'))
        ->and($syncExport->ai_message_id)->toBe((int) $syncChat->json('assistant_message_id'));
});

test('14. edge cases: 0-row export preserves styled headers, leading-zero ICE / >15-digit IDs / CR formulas are handled safely, and download endpoint blocks path traversal & missing ai_prompt.view', function () {
    $owner = expTestRoleUser('EdgeOwner', ['ai_prompt.view', 'charges.view']);
    $noAiUser = expTestRoleUser('NoAiUser', ['charges.view']);

    // Seed supplier with leading-zero Moroccan ICE (15 digits) + charge with \r formula + >15-digit numeric string
    $cat = ChargeCategory::create(['name' => 'Edge Cat']);
    $sup = Supplier::create([
        'name' => 'ICE Precision Supplier',
        'ice' => '001528945000018',
    ]);
    Charge::create([
        'date' => '2026-12-01',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_weight' => 10,
        'total_price' => 100,
        'description' => "\rCR_INJECTED_PAYLOAD",
    ]);
    Charge::create([
        'date' => '2026-12-02',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_weight' => 20,
        'total_price' => 200,
        'description' => '123456789012345678', // 18 digits: must stay STRING to avoid IEEE-754 precision loss
    ]);

    /** @var QueryErpDatabaseTool $tool */
    $tool = app(AiToolRegistry::class)->get('query_erp_database');

    // 1. 0-row export (filter matches nothing) still produces valid CSV + styled XLSX with headers
    $emptyValidated = $tool->validateArguments([
        'mode' => 'export',
        'table' => 'charges',
        'select' => ['charges.id as charge_id', 'charges.date', 'charges.total_price'],
        'filters' => [
            ['column' => 'charges.date', 'operator' => '=', 'value' => '1999-01-01'],
        ],
        'formats' => ['xlsx', 'csv'],
        'title' => 'Empty Charges Window',
    ]);
    expect($emptyValidated['valid'])->toBeTrue();
    $emptyRes = $tool->execute($owner, $emptyValidated['arguments']);

    expect($emptyRes['ok'])->toBeTrue()
        ->and($emptyRes['row_count'])->toBe(0)
        ->and($emptyRes['truncated'])->toBeFalse()
        ->and($emptyRes['sample_rows'])->toBe([]);

    $emptyExport = AiExport::where('uuid', $emptyRes['export_uuid'])->firstOrFail();
    $emptyCsvBytes = (string) Storage::disk('local')->get($emptyExport->csv_path);
    expect(str_starts_with($emptyCsvBytes, "\xEF\xBB\xBF"))->toBeTrue();
    $emptyCsvRows = expTestParseCsvBytes($emptyCsvBytes);
    expect($emptyCsvRows)->toHaveCount(1)
        ->and($emptyCsvRows[0])->toBe(['charge_id', 'date', 'total_price']);

    $tmpEmptyXlsx = tempnam(sys_get_temp_dir(), 'pest_empty_xlsx_');
    try {
        file_put_contents($tmpEmptyXlsx, (string) Storage::disk('local')->get($emptyExport->xlsx_path));
        $wb = IOFactory::load($tmpEmptyXlsx);
        $sh = $wb->getActiveSheet();
        expect($sh->getHighestDataRow())->toBe(1)
            ->and($sh->getFreezePane())->toBe('A2')
            ->and($sh->getCell('A1')->getValue())->toBe('charge_id')
            ->and(strtoupper((string) $sh->getStyle('A1')->getFill()->getStartColor()->getRGB()))->toBe('1565C0');
        $wb->disconnectWorksheets();
    } finally {
        if (is_string($tmpEmptyXlsx) && is_file($tmpEmptyXlsx)) {
            @unlink($tmpEmptyXlsx);
        }
    }

    // 2. Leading-zero ICE, >15-digit numeric string, and \r formula payload handling in CSV + XLSX
    $precisionValidated = $tool->validateArguments([
        'mode' => 'export',
        'table' => 'charges',
        'joins' => [
            ['table' => 'suppliers', 'first' => 'charges.supplier_id', 'second' => 'suppliers.id', 'type' => 'left'],
        ],
        'select' => ['charges.date', 'suppliers.ice as supplier_ice', 'charges.description as notes'],
        'order_by' => [['column' => 'charges.date', 'direction' => 'asc']],
        'formats' => ['xlsx', 'csv'],
        'title' => 'ICE & Precision Export',
    ]);
    $precRes = $tool->execute($owner, $precisionValidated['arguments']);
    $precExport = AiExport::where('uuid', $precRes['export_uuid'])->firstOrFail();

    $precCsvRows = expTestParseCsvBytes((string) Storage::disk('local')->get($precExport->csv_path));
    expect($precCsvRows[1][1])->toBe('001528945000018')
        ->and($precCsvRows[1][2])->toBe("'\rCR_INJECTED_PAYLOAD")
        ->and($precCsvRows[2][2])->toBe('123456789012345678');

    $tmpPrecXlsx = tempnam(sys_get_temp_dir(), 'pest_prec_xlsx_');
    try {
        file_put_contents($tmpPrecXlsx, (string) Storage::disk('local')->get($precExport->xlsx_path));
        $wb = IOFactory::load($tmpPrecXlsx);
        $sh = $wb->getActiveSheet();
        // Leading-zero ICE must remain STRING (not numeric 1528945000018)
        expect($sh->getCell('B2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sh->getCell('B2')->getValue())->toBe('001528945000018')
            // \r formula neutralized with leading ' (OOXML/XML 1.0 normalizes \r -> \n on readback)
            ->and($sh->getCell('C2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sh->getCell('C2')->getValue())->toBe("'\nCR_INJECTED_PAYLOAD")
            // 18-digit string must remain STRING (not rounded IEEE-754 float)
            ->and($sh->getCell('C3')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sh->getCell('C3')->getValue())->toBe('123456789012345678');
        $wb->disconnectWorksheets();
    } finally {
        if (is_string($tmpPrecXlsx) && is_file($tmpPrecXlsx)) {
            @unlink($tmpPrecXlsx);
        }
    }

    // 3. Download endpoint rejects user without ai_prompt.view (403) and blocks path-traversal / wrong-user paths (410)
    Sanctum::actingAs($noAiUser);
    $this->getJson("/api/ai/exports/{$precExport->uuid}/download?format=csv")->assertStatus(403);

    Sanctum::actingAs($owner);
    $precExport->update(['csv_path' => 'ai_exports/' . $owner->id . '/../../.env']);
    $this->getJson("/api/ai/exports/{$precExport->uuid}/download?format=csv")->assertStatus(410);

    $precExport->update(['csv_path' => 'ai_exports/999999/stolen.csv']);
    $this->getJson("/api/ai/exports/{$precExport->uuid}/download?format=csv")->assertStatus(410);
});

test('15. Round 7 emitting ONLY leaked <tool_call> XML after a mode: "export" round produces clean file_export fallback summary with zero XML in SSE and DB', function () {
    $user = expTestRoleUser('FallbackSseUser', ['ai_prompt.view', 'charges.view']);
    expTestSeedChargesDataset();
    Sanctum::actingAs($user);

    $responses = expTestDiscoveryResponses();
    // Round 1: export charges
    $responses[] = new Response(200, ['Content-Type' => 'text/event-stream'], expTestToolCallsSseBody([[
        'id' => 'call_fb_r1',
        'name' => 'query_erp_database',
        'arguments' => (string) json_encode([
            'mode' => 'export',
            'table' => 'charges',
            'select' => ['charges.id', 'charges.total_price'],
            'title' => 'Pure XML Fallback Export',
            'formats' => ['xlsx', 'csv'],
        ]),
    ]], 'Preparing export file...'));

    // Rounds 2..6: distinct query calls to hit MAX_ROUNDS=6 exhaustion
    for ($r = 2; $r <= AiAgentOrchestrator::MAX_ROUNDS; $r++) {
        $responses[] = new Response(200, ['Content-Type' => 'text/event-stream'], expTestToolCallsSseBody([[
            'id' => "call_fb_r{$r}",
            'name' => 'query_erp_database',
            'arguments' => (string) json_encode([
                'mode' => 'query',
                'table' => 'charges',
                'select' => ['charges.id'],
                'limit' => $r,
            ]),
        ]]));
    }

    // Round 7: model outputs ONLY raw leaked <tool_call> XML and zero prose
    $responses[] = new Response(200, ['Content-Type' => 'text/event-stream'], expTestChunkedAnswerSseBody([
        '<tool_call><function=query_erp_database><parameter=table>charges</parameter></function></tool_call>',
    ]));

    expTestBindMockLm($responses);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Export charges and summarize',
        'thinking_mode' => 'off',
    ])->assertOk();

    $frames = expTestParseSse($res->streamedContent());
    $eventNames = array_column($frames, 'event');
    $resetIdx = array_search('answer_reset', $eventNames, true);
    expect($resetIdx)->not->toBeFalse();

    $postResetDeltas = '';
    foreach ($frames as $idx => $frame) {
        if ($idx > $resetIdx && $frame['event'] === 'answer_delta') {
            $postResetDeltas .= (string) ($frame['data']['delta'] ?? '');
        }
    }

    $done = collect($frames)->firstWhere('event', 'done')['data'];
    $persisted = AiMessage::findOrFail((int) $done['assistant_message_id']);

    foreach ([$postResetDeltas, (string) $done['message']['content'], (string) $persisted->content] as $textOut) {
        expect($textOut)->toContain('Pure XML Fallback Export')
            ->and($textOut)->toContain('7 rows')
            ->and($textOut)->toContain('Excel (.xlsx)')
            ->and($textOut)->toContain('CSV (.csv)')
            ->and($textOut)->not->toContain('Preparing export file')
            ->and($textOut)->not->toContain('<tool_call')
            ->and($textOut)->not->toContain('<function=')
            ->and($textOut)->not->toContain('<parameter=');
    }
});
