<?php

use App\Events\ModelChanged;
use App\Models\AiTrigger;
use App\Models\AiTriggerLog;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Section;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\AiTriggerEvaluatorService;
use App\Services\Ai\AppRouteCatalogService;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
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
function spareAiRoleUser(array $permissions): User
{
    $role = Role::create([
        'name' => 'SpareAiRole-' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

/**
 * @param array<int, Response> $responses
 */
function spareAiMockLm(array $responses): UnslothClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $guzzle = new Client(['handler' => $stack, 'http_errors' => false]);

    return new UnslothClient(
        $guzzle,
        'http://192.168.1.160:8888',
        'http://192.168.1.160:8888/v1',
        'lmstudio-community/Qwen3.8-27B-GGUF',
        60
    );
}

/**
 * Standard Unsloth Studio /v1/models + /api/inference/status discovery pair.
 *
 * @return array<int, Response>
 */
function spareAiUnslothDiscoveryResponses(string $modelId = 'lmstudio-community/Qwen3.8-27B-GGUF'): array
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
            'supports_tools' => false,
            'is_vision' => false,
            'supports_reasoning' => false,
            'context_length' => 124672,
            'max_context_length' => 262144,
        ])),
    ];
}

/**
 * @return array{
 *   category: SparePartCategory,
 *   supplier: Supplier,
 *   warehouse: Warehouse,
 *   section: Section,
 *   workforce: Workforce
 * }
 */
function spareAiSeedDependencies(): array
{
    $category = SparePartCategory::create([
        'name_fr' => 'Roulements & Paliers',
        'name_en' => 'Bearings',
        'name_es' => 'Rodamientos',
        'code' => 'BRG-' . uniqid(),
    ]);

    $supplier = Supplier::create([
        'name' => 'SKF Maroc ' . uniqid(),
    ]);

    $warehouse = Warehouse::create([
        'name' => 'Magasin Technique ' . uniqid(),
        'stock_type' => 'spare_parts',
    ]);

    $section = Section::create([
        'name' => 'Tunnel Congélation',
        'daily_price' => 250,
    ]);

    $workforce = Workforce::create([
        'full_name' => 'Youssef Mechanic',
        'matricule' => 'MEC-' . rand(100, 999),
        'status' => 'active',
    ]);

    return compact('category', 'supplier', 'warehouse', 'section', 'workforce');
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. SCHEMA INSPECTOR & RBAC SQL QUERIES
// ─────────────────────────────────────────────────────────────────────────────

test('ErpSchemaInspector enforces spare_parts.view RBAC on schema prompt and read-only SQL queries', function () {
    $deps = spareAiSeedDependencies();

    $bearing = SparePart::create([
        'name' => 'Roulement SKF 6205',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['warehouse']->id,
        'bin_location' => 'A01-R2-B03',
        'machine_compatibility' => 'Compresseur Mycom N°1',
        'unit' => 'pcs',
        'current_stock' => 3,
        'min_stock' => 5,
        'unit_price' => 150.00,
    ]);

    $belt = SparePart::create([
        'name' => 'Courroie Trapézoïdale B52',
        'spare_part_category_id' => $deps['category']->id,
        'unit' => 'pcs',
        'current_stock' => 20,
        'min_stock' => 4,
        'unit_price' => 80.00,
    ]);

    SparePartMovement::create([
        'spare_part_id' => $bearing->id,
        'type' => 'stock_out',
        'quantity' => 2,
        'quantity_delta' => -2,
        'stock_before' => 5,
        'stock_after' => 3,
        'unit_cost' => 150.00,
        'total_cost' => 300.00,
        'date' => date('Y-m-d'),
        'section_id' => $deps['section']->id,
        'workforce_id' => $deps['workforce']->id,
        'machine_name' => 'Compresseur Mycom N°1',
        'work_order_ref' => 'OT-2026-11',
    ]);

    $inspector = app(ErpSchemaInspector::class);

    // User WITHOUT spare_parts.view cannot see or query spare parts tables
    $noSpareUser = spareAiRoleUser(['ai_prompt.view', 'charges.view']);
    expect($inspector->canUserViewTable($noSpareUser, 'spare_parts'))->toBeFalse()
        ->and($inspector->canUserViewTable($noSpareUser, 'spare_part_categories'))->toBeFalse()
        ->and($inspector->canUserViewTable($noSpareUser, 'spare_part_movements'))->toBeFalse();

    $unauthorizedSchema = $inspector->getAuthorizedSchema($noSpareUser, true);
    expect($unauthorizedSchema)->not->toHaveKey('spare_parts')
        ->and($unauthorizedSchema)->not->toHaveKey('spare_part_categories')
        ->and($unauthorizedSchema)->not->toHaveKey('spare_part_movements');

    $unauthorizedPrompt = $inspector->buildSchemaPrompt($noSpareUser, ['spare_parts', 'spare_part_movements']);
    expect($unauthorizedPrompt)->not->toContain('spare_parts')
        ->and($unauthorizedPrompt)->not->toContain('spare_part_movements');

    foreach (['spare_parts', 'spare_part_categories', 'spare_part_movements'] as $tbl) {
        $denied = $inspector->executeSafeReadQuery($noSpareUser, "SELECT * FROM {$tbl}");
        expect($denied['ok'])->toBeFalse()
            ->and($denied['permission_denied'])->toBeTrue()
            ->and($denied['denied_tables'])->toContain($tbl);
    }

    // Storekeeper WITH spare_parts.view can inspect schema and query live stock, low-stock alerts, technician/machine usage & cost
    $storekeeper = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view']);
    expect($inspector->canUserViewTable($storekeeper, 'spare_parts'))->toBeTrue()
        ->and($inspector->canUserViewTable($storekeeper, 'spare_part_categories'))->toBeTrue()
        ->and($inspector->canUserViewTable($storekeeper, 'spare_part_movements'))->toBeTrue();

    $authorizedSchema = $inspector->getAuthorizedSchema($storekeeper);
    expect($authorizedSchema)->toHaveKey('spare_parts')
        ->and($authorizedSchema)->toHaveKey('spare_part_categories')
        ->and($authorizedSchema)->toHaveKey('spare_part_movements')
        ->and($authorizedSchema['spare_parts']['model'])->toBe('SparePart')
        ->and($authorizedSchema['spare_part_movements']['model'])->toBe('SparePartMovement');

    $authorizedPrompt = $inspector->buildSchemaPrompt($storekeeper, [], 11000, ['spare_parts', 'spare_part_movements']);
    expect($authorizedPrompt)->toContain('spare_parts')
        ->and($authorizedPrompt)->toContain('spare_part_movements')
        ->and($authorizedPrompt)->toContain('current_stock');

    // Low-stock alert SQL
    $lowStockSql = $inspector->executeSafeReadQuery(
        $storekeeper,
        'SELECT reference, name, current_stock, min_stock, (current_stock * unit_price) AS stock_value FROM spare_parts WHERE deleted_at IS NULL AND min_stock > 0 AND current_stock <= min_stock'
    );
    expect($lowStockSql['ok'])->toBeTrue()
        ->and($lowStockSql['row_count'])->toBe(1)
        ->and($lowStockSql['rows'][0]['name'])->toBe('Roulement SKF 6205')
        ->and((float) $lowStockSql['rows'][0]['stock_value'])->toBe(450.0);

    // Stock-out machine/technician usage & cost SQL
    $usageSql = $inspector->executeSafeReadQuery(
        $storekeeper,
        "SELECT machine_name, recipient_name, SUM(quantity) AS issued_qty, SUM(total_cost) AS issued_cost FROM spare_part_movements WHERE deleted_at IS NULL AND type = 'stock_out' GROUP BY machine_name, recipient_name"
    );
    expect($usageSql['ok'])->toBeTrue()
        ->and($usageSql['row_count'])->toBe(1)
        ->and($usageSql['rows'][0]['machine_name'])->toBe('Compresseur Mycom N°1')
        ->and($usageSql['rows'][0]['recipient_name'])->toBe('Youssef Mechanic')
        ->and((float) $usageSql['rows'][0]['issued_cost'])->toBe(300.0);

    // Storekeeper still cannot query unauthorized tables
    $deniedCharges = $inspector->executeSafeReadQuery($storekeeper, 'SELECT * FROM charges');
    expect($deniedCharges['ok'])->toBeFalse()
        ->and($deniedCharges['permission_denied'])->toBeTrue();

    expect($belt->stock_status)->toBe('in_stock');
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. AI CRUD: RBAC, AUTO-REFERENCE PIECE CREATE, ATOMIC MOVEMENTS & NEGATIVE STOCK GUARD
// ─────────────────────────────────────────────────────────────────────────────

test('AiCrudExecutorService enforces granular spare_parts checkPermission and legacy /api/ai/actions/execute returns 410 without mutating stock', function () {
    $deps = spareAiSeedDependencies();
    $part = SparePart::create([
        'name' => 'Joint Mécanique',
        'spare_part_category_id' => $deps['category']->id,
        'current_stock' => 10,
        'min_stock' => 2,
        'unit_price' => 95,
    ]);

    $crud = app(AiCrudExecutorService::class);

    // View-only user denied on create/edit/delete/stock_in/stock_out
    $viewer = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view']);
    expect($crud->checkPermission($viewer, 'spare_parts', 'insert')['allowed'])->toBeFalse()
        ->and($crud->checkPermission($viewer, 'spare_part_categories', 'insert')['allowed'])->toBeFalse()
        ->and($crud->checkPermission($viewer, 'spare_part_movements', 'stock_in')['allowed'])->toBeFalse()
        ->and($crud->checkPermission($viewer, 'spare_part_movements', 'stock_out')['allowed'])->toBeFalse();

    Sanctum::actingAs($viewer);
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_parts',
        'data' => ['name' => 'Unauthorized Part'],
    ])->assertStatus(410)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('executed', false)
        ->assertJsonPath('code', 'legacy_crud_retired')
        ->assertJsonPath('legacy_retired', true);

    // Granular checkPermission isolation preserved
    $stockInOnlyUser = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view', 'spare_parts.stock_in']);
    expect($crud->checkPermission($stockInOnlyUser, 'spare_part_movements', 'stock_in')['allowed'])->toBeTrue()
        ->and($crud->checkPermission($stockInOnlyUser, 'spare_part_movements', 'stock_out')['allowed'])->toBeFalse();

    Sanctum::actingAs($stockInOnlyUser);
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part->id,
            'type' => 'stock_out',
            'quantity' => 2,
        ],
    ])->assertStatus(410)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('executed', false)
        ->assertJsonPath('code', 'legacy_crud_retired')
        ->assertJsonPath('legacy_retired', true);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'stock_out',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part->id,
            'quantity' => 2,
        ],
    ])->assertStatus(410)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('executed', false)
        ->assertJsonPath('code', 'legacy_crud_retired')
        ->assertJsonPath('legacy_retired', true);

    $stockOutOnlyUser = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view', 'spare_parts.stock_out']);
    expect($crud->checkPermission($stockOutOnlyUser, 'spare_part_movements', 'stock_out')['allowed'])->toBeTrue()
        ->and($crud->checkPermission($stockOutOnlyUser, 'spare_part_movements', 'stock_in')['allowed'])->toBeFalse();

    Sanctum::actingAs($stockOutOnlyUser);
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part->id,
            'type' => 'stock_in',
            'quantity' => 5,
        ],
    ])->assertStatus(410)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('executed', false)
        ->assertJsonPath('code', 'legacy_crud_retired')
        ->assertJsonPath('legacy_retired', true);

    // Editor cannot mutate spare_parts via legacy /api/ai/actions/execute (410, zero DB change)
    $editor = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view', 'spare_parts.edit']);
    Sanctum::actingAs($editor);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'spare_parts',
        'where' => ['id' => $part->id],
        'set' => ['current_stock' => 999],
    ])->assertStatus(410)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('executed', false)
        ->assertJsonPath('code', 'legacy_crud_retired')
        ->assertJsonPath('legacy_retired', true);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'spare_parts',
        'where' => ['id' => $part->id],
        'set' => ['bin_location' => 'B04-R1-S2', 'min_stock' => 4],
    ])->assertStatus(410)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('executed', false)
        ->assertJsonPath('code', 'legacy_crud_retired')
        ->assertJsonPath('legacy_retired', true);

    $part->refresh();
    expect((float) $part->current_stock)->toBe(10.0)
        ->and($part->bin_location)->toBeNull()
        ->and((float) $part->min_stock)->toBe(2.0)
        ->and(SparePart::count())->toBe(1)
        ->and(SparePartMovement::count())->toBe(0);
});

test('legacy /api/ai/actions/execute and chat auto_execute are retired (410) for spare_part_categories, spare_parts, and spare_part_movements with zero DB mutations', function () {
    $deps = spareAiSeedDependencies();
    $storekeeper = spareAiRoleUser([
        'ai_prompt.view',
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
        'spare_parts.delete',
        'spare_parts.stock_in',
        'spare_parts.stock_out',
    ]);

    $part = SparePart::create([
        'name' => 'Électrovanne Danfoss EVR10',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['warehouse']->id,
        'current_stock' => 12,
        'min_stock' => 5,
        'unit_price' => 300.00,
    ]);

    Sanctum::actingAs($storekeeper);
    Event::fake([ModelChanged::class]);

    $legacyPayloads = [
        [
            'operation' => 'insert',
            'table' => 'spare_part_categories',
            'data' => ['name' => 'Électrovannes & Capteurs', 'code' => 'ELEC-CAP'],
        ],
        [
            'operation' => 'insert',
            'table' => 'spare_parts',
            'data' => [
                'name' => 'Capteur Pression AKS32R',
                'spare_part_category_id' => $deps['category']->id,
                'current_stock' => 4,
                'unit_price' => 450.00,
            ],
        ],
        [
            'operation' => 'insert',
            'table' => 'spare_part_movements',
            'data' => [
                'spare_part_id' => $part->id,
                'type' => 'stock_in',
                'quantity' => 12,
                'unit_cost' => 320.00,
            ],
        ],
        [
            'operation' => 'stock_out',
            'table' => 'spare_part_movements',
            'data' => [
                'spare_part_id' => $part->id,
                'quantity' => 8,
                'machine_name' => 'Évaporateur Tunnel 2',
            ],
        ],
        [
            'operation' => 'return',
            'table' => 'spare_part_movements',
            'data' => [
                'spare_part_id' => $part->id,
                'quantity' => 2,
            ],
        ],
        [
            'operation' => 'adjustment',
            'table' => 'spare_part_movements',
            'data' => [
                'spare_part_id' => $part->id,
                'new_stock' => 5,
            ],
        ],
        [
            'operation' => 'delete',
            'table' => 'spare_parts',
            'where' => ['id' => $part->id],
        ],
    ];

    foreach ($legacyPayloads as $payload) {
        $this->postJson('/api/ai/actions/execute', $payload)
            ->assertStatus(410)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('executed', false)
            ->assertJsonPath('code', 'legacy_crud_retired')
            ->assertJsonPath('legacy_retired', true);
    }

    // POST /api/ai/chat with auto_execute=true and action-json on spare_part_movements never mutates stock
    $actionJson = json_encode([
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'records' => [[
            'spare_part_id' => $part->id,
            'type' => 'stock_out',
            'quantity' => 2,
            'machine_name' => 'Compresseur N°3',
            'reason' => 'AI Chat Bon de Sortie',
        ]],
        'summary' => 'Issue 2 units of spare part',
    ]);

    $lm = spareAiMockLm(array_merge(spareAiUnslothDiscoveryResponses(), [
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'message' => [
                    'content' => "Prepared 2 units.\n```action-json\n{$actionJson}\n```",
                ],
            ]],
        ])),
    ]));
    $this->app->instance(UnslothClient::class, $lm);

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Sortie de 2 pièces pour Compresseur N°3',
        'auto_execute' => true,
    ])->assertOk();

    expect($chatRes->json('action_payload.executed'))->toBeFalse()
        ->and($chatRes->json('action_payload.legacy_retired'))->toBeTrue()
        ->and($chatRes->json('action_payload.code'))->toBe('legacy_crud_retired');

    expect(SparePartCategory::count())->toBe(1)
        ->and(SparePart::count())->toBe(1)
        ->and(SparePartMovement::count())->toBe(0)
        ->and((float) $part->fresh()->current_stock)->toBe(12.0);

    Event::assertNotDispatched(ModelChanged::class);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. AI TRIGGER EVALUATOR: /spare-parts ROUTE & REAL-TIME LOW-STOCK / STOCK-OUT ALERTS
// ─────────────────────────────────────────────────────────────────────────────

test('AiTriggerEvaluatorService routes spare_parts and spare_part_movements alerts to /spare-parts and fires in real time on stock_out', function () {
    $deps = spareAiSeedDependencies();
    $part = SparePart::create([
        'name' => 'Filtre Déshydrateur',
        'spare_part_category_id' => $deps['category']->id,
        'current_stock' => 10,
        'min_stock' => 5,
        'unit_price' => 250.00,
    ]);

    // Unauthorized user without spare_parts.view cannot create triggers on spare_parts or spare_part_movements
    $noSpareUser = spareAiRoleUser(['ai_prompt.view', 'ai.triggers.view', 'ai.triggers.create', 'charges.view']);
    Sanctum::actingAs($noSpareUser);

    $this->postJson('/api/ai/triggers', [
        'target_table' => 'spare_parts',
        'metric_type' => 'min',
        'metric_column' => 'current_stock',
        'scope' => 'all_time',
        'operator' => '<=',
        'threshold' => 5,
    ])->assertStatus(403)->assertJsonPath('permission_denied', true);

    // Authorized storekeeper creates triggers on both spare_parts and spare_part_movements
    $storekeeper = spareAiRoleUser([
        'ai_prompt.view',
        'ai.triggers.view',
        'ai.triggers.create',
        'spare_parts.view',
        'spare_parts.stock_out',
    ]);
    Sanctum::actingAs($storekeeper);
    Event::fake([ModelChanged::class]);

    $lowStockTriggerRes = $this->postJson('/api/ai/triggers', [
        'title' => 'Alerte Stock Bas Filtre',
        'target_table' => 'spare_parts',
        'metric_type' => 'min',
        'metric_column' => 'current_stock',
        'scope' => 'all_time',
        'operator' => '<=',
        'threshold' => 5,
        'filters' => ['id' => $part->id],
    ])->assertStatus(201);

    expect($lowStockTriggerRes->json('trigger.route_path'))->toBe('/spare-parts')
        ->and($lowStockTriggerRes->json('trigger.permission_key'))->toBe('spare_parts.view')
        ->and((float) $lowStockTriggerRes->json('trigger.last_value'))->toBe(10.0)
        ->and($lowStockTriggerRes->json('evaluation.matched'))->toBeFalse();

    $stockOutCostTriggerRes = $this->postJson('/api/ai/triggers', [
        'title' => 'Coût Sorties Magasin >= 1000 MAD',
        'target_table' => 'spare_part_movements',
        'metric_type' => 'sum',
        'metric_column' => 'total_cost',
        'scope' => 'daily',
        'date_column' => 'date',
        'operator' => '>=',
        'threshold' => 1000,
        'filters' => ['type' => 'stock_out'],
    ])->assertStatus(201);

    expect($stockOutCostTriggerRes->json('trigger.route_path'))->toBe('/spare-parts')
        ->and($stockOutCostTriggerRes->json('trigger.unit'))->toBe('MAD')
        ->and($stockOutCostTriggerRes->json('evaluation.matched'))->toBeFalse();

    // Perform stock_out of 6 units (10 -> 4, cost = 1500 MAD) via SparePartController -> fires BOTH triggers automatically
    $this->postJson("/api/spare-parts/{$part->id}/stock-out", [
        'quantity' => 6,
        'machine_name' => 'Tunnel 1',
    ])->assertStatus(201);

    $lowTrigger = AiTrigger::findOrFail($lowStockTriggerRes->json('trigger.id'));
    $costTrigger = AiTrigger::findOrFail($stockOutCostTriggerRes->json('trigger.id'));

    expect((float) $lowTrigger->last_value)->toBe(4.0)
        ->and($lowTrigger->trigger_count)->toBe(1)
        ->and((float) $costTrigger->last_value)->toBe(1500.0)
        ->and($costTrigger->trigger_count)->toBe(1);

    $alerts = Notification::where('type', 'AiTriggerAlert')
        ->where('user_id', $storekeeper->id)
        ->get();

    expect($alerts)->toHaveCount(2);
    foreach ($alerts as $alert) {
        expect($alert->data['route_path'] ?? null)->toBe('/spare-parts');
    }

    expect(AiTriggerLog::whereIn('ai_trigger_id', [$lowTrigger->id, $costTrigger->id])->where('matched', true)->count())->toBe(2);

    $dispatchedAlerts = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $e) => $e->model === 'AiTriggerAlert' && $e->action === 'triggered');
    expect($dispatchedAlerts->count())->toBeGreaterThanOrEqual(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. PROMPT BUILDER KEYWORDS & ROUTE CATALOG SUGGESTIONS
// ─────────────────────────────────────────────────────────────────────────────

test('DakhlaFiscalPromptBuilder and AppRouteCatalogService ground MRO spare parts terms and suggest /spare-parts with RBAC', function () {
    $promptBuilder = app(DakhlaFiscalPromptBuilder::class);
    $routeCatalog = app(AppRouteCatalogService::class);

    $storekeeper = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view']);
    $noSpareUser = spareAiRoleUser(['ai_prompt.view', 'charges.view']);

    // System context header documents MRO spare parts domain ONLY when authorized
    $header = $promptBuilder->buildSystemContextHeader($storekeeper);
    expect($header)->toContain('spare_parts')
        ->and($header)->toContain('spare_part_categories')
        ->and($header)->toContain('spare_part_movements')
        ->and($header)->toContain('stock_out');

    $deniedHeader = $promptBuilder->buildSystemContextHeader($noSpareUser);
    expect($deniedHeader)->not->toContain('spare_parts')
        ->and($deniedHeader)->not->toContain('spare_part_movements');

    // Keyword extraction across EN/FR/ES domain terms
    $promptsToKeywords = [
        'Combien de pièces de rechange sont en rupture au magasin ?' => 'spare_parts',
        'Show bon de sortie roulement for maintenance machine today' => 'spare_part_movements',
        'Liste des repuestos et recambios du magasinier storekeeper' => 'spare_parts',
        'Total stock out cost for compresseur this month' => 'spare_part_movements',
    ];

    foreach ($promptsToKeywords as $q => $expectedKw) {
        $extracted = $promptBuilder->extractPromptKeywords($q);
        expect($extracted)->toContain($expectedKw);
    }

    // SQL prompt includes spare_parts for storekeeper, excludes for user lacking spare_parts.view
    $sqlPromptAuthorized = $promptBuilder->buildSqlGenerationPrompt(
        $storekeeper,
        'Quel est le stock actuel des roulements en rupture au magasin ?'
    );
    expect($sqlPromptAuthorized['system'])->toContain('spare_parts')
        ->and($sqlPromptAuthorized['system'])->toContain('spare_part_movements');

    $sqlPromptDenied = $promptBuilder->buildSqlGenerationPrompt(
        $noSpareUser,
        'Quel est le stock actuel des roulements en rupture au magasin ?'
    );
    expect($sqlPromptDenied['system'])->not->toContain('spare_parts')
        ->and($sqlPromptDenied['system'])->not->toContain('spare_part_movements');

    // AppRouteCatalogService discovers /spare-parts, enforces RBAC, and suggests it for EN/FR/ES intents
    $routeCatalog->getAllRoutes(true);
    $spareRoute = $routeCatalog->findRouteByPath('/spare-parts');
    expect($spareRoute)->not->toBeNull()
        ->and($spareRoute['name'])->toBe('spare_parts_management')
        ->and($spareRoute['permission'])->toBe('spare_parts.view')
        ->and($spareRoute['module'])->toBe('spare_parts')
        ->and($spareRoute['color'])->toBe('#2563EB');

    expect($routeCatalog->isRoutePermittedForUser($storekeeper, '/spare-parts'))->toBeTrue()
        ->and($routeCatalog->isRoutePermittedForUser($noSpareUser, '/spare-parts'))->toBeFalse();

    foreach ([
        'Où faire un bon de sortie de roulement au magasin ?',
        'Open storekeeper spare parts stock out page',
        'Quiero ver el almacén de repuestos y recambios de mantenimiento',
    ] as $intentPrompt) {
        $suggestions = $routeCatalog->suggestRoutesForIntent($storekeeper, $intentPrompt);
        expect($suggestions)->not->toBeEmpty();
        expect($suggestions[0]['path'])->toBe('/spare-parts');

        $deniedSuggestions = $routeCatalog->suggestRoutesForIntent($noSpareUser, $intentPrompt);
        expect(array_column($deniedSuggestions, 'path'))->not->toContain('/spare-parts');
    }
});
