<?php

use App\Events\ModelChanged;
use App\Models\AiTrigger;
use App\Models\AiTriggerLog;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Notification;
use App\Models\Role;
use App\Models\StaticCharge;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\AiTriggerEvaluatorService;
use App\Services\Ai\AppRouteCatalogService;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\LmStudioClient;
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
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

function aiTrigMockLm(array $responses): LmStudioClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $guzzle = new Client(['handler' => $stack, 'http_errors' => false]);

    return new LmStudioClient(
        $guzzle,
        'http://192.168.1.160:1234',
        'http://192.168.1.160:1234/v1',
        'qwen/qwen4-35b-a3b',
        60
    );
}

/**
 * @param array<int, string> $permissions
 */
function aiTrigRoleUser(array $permissions): User
{
    $role = Role::create([
        'name' => 'TrigRole ' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

function seedChargeDependencies(): array
{
    $cat = ChargeCategory::create(['name' => 'Reception Fish ' . uniqid()]);
    $supplier = Supplier::create(['name' => 'Supplier Dakhla ' . uniqid(), 'payment_delay_days' => 15]);

    return [$cat, $supplier];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. UNLIMITED ROLE-GATED CRUD (>100 ROWS WITHOUT CAP, RBAC 403, NOTIFICATIONS)
// ─────────────────────────────────────────────────────────────────────────────

test('unlimited AI CRUD blocks unauthorized roles with 403, blocks transactional/unmapped tables, and protects forbidden system tables', function () {
    $staticCharge = StaticCharge::create([
        'name_en' => 'Electricity Fixed Fee',
        'name_fr' => 'Frais Électricité',
        'name_es' => 'Tarifa Eléctrica',
        'amount' => 2500,
        'date_range_type' => 'all_time',
        'is_active' => true,
    ]);

    // User has ai_prompt.view & charges.view — but NO settings.static_charges
    $unauthorizedUser = aiTrigRoleUser(['ai_prompt.view', 'charges.view']);
    Sanctum::actingAs($unauthorizedUser);

    $blockRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'delete',
        'table' => 'static_charges',
        'where' => ['id' => $staticCharge->id],
    ]);

    $blockRes->assertStatus(403)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'settings.static_charges');

    expect(StaticCharge::where('id', $staticCharge->id)->exists())->toBeTrue();

    // Chat proposing ```action-json delete on static_charges marks action_payload unauthorized (403)
    $lm = aiTrigMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'models' => [['type' => 'llm', 'key' => 'qwen/qwen4-35b-a3b', 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [[
                'message' => [
                    'content' => "Prepared delete action.\n```action-json\n{\"operation\":\"delete\",\"table\":\"static_charges\",\"where\":{\"id\":{$staticCharge->id}},\"summary\":\"Delete static charge\"}\n```",
                ],
            ]],
        ])),
    ]);
    $this->app->instance(LmStudioClient::class, $lm);

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Delete electricity static charge',
        'auto_execute' => true,
    ])->assertOk();

    expect($chatRes->json('action_payload.status'))->toBe('unauthorized')
        ->and($chatRes->json('action_payload.permission_denied'))->toBeTrue()
        ->and($chatRes->json('action_payload.executed'))->toBeFalse()
        ->and(StaticCharge::where('id', $staticCharge->id)->exists())->toBeTrue();

    // Even Super Admin cannot mutate forbidden system tables, transactional ERP tables, or unmapped tables via AI CRUD
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    foreach (['users', 'roles', 'ai_triggers', 'notifications', 'mail_settings', 'password_reset_logs', 'ai_tool_calls', 'websockets_statistics_entries'] as $forbiddenTable) {
        $this->postJson('/api/ai/actions/execute', [
            'operation' => 'delete',
            'table' => $forbiddenTable,
            'allow_all' => true,
        ])->assertStatus(403)
            ->assertJsonPath('permission_denied', true)
            ->assertJsonPath('required_permission', 'system.protected');
    }

    foreach (['charges', 'detail_charges', 'productions', 'shippings', 'supplier_invoices', 'client_invoices', 'warehouse_balances', 'fortnight_activities'] as $txTable) {
        $this->postJson('/api/ai/actions/execute', [
            'operation' => 'insert',
            'table' => $txTable,
            'data' => ['description' => 'Should be blocked'],
        ])->assertStatus(403)
            ->assertJsonPath('permission_denied', true)
            ->assertJsonPath('domain_service_required', true)
            ->assertJsonPath('required_permission', 'domain.service_required');
    }

    foreach (['company_settings', 'record_issues'] as $unmappedTable) {
        $this->postJson('/api/ai/actions/execute', [
            'operation' => 'update',
            'table' => $unmappedTable,
            'allow_all' => true,
            'set' => ['id' => 1],
        ])->assertStatus(403)
            ->assertJsonPath('permission_denied', true)
            ->assertJsonPath('required_permission', 'table.unmapped');
    }
});

test('unlimited AI CRUD blocks transactional charges with 403 domain_service_required and executes >100 bulk inserts, updates, Excel imports, and deletes on static_charges', function () {
    // (a) Transactional tables (charges, etc.) return 403 domain_service_required even for users with charges.* or Super Admin
    $chargesActor = aiTrigRoleUser(['ai_prompt.view', 'charges.view', 'charges.create', 'charges.edit', 'charges.delete']);
    Sanctum::actingAs($chargesActor);

    foreach (['insert', 'update', 'delete'] as $op) {
        $this->postJson('/api/ai/actions/execute', [
            'operation' => $op,
            'table' => 'charges',
            'data' => ['total_weight' => 100, 'total_price' => 1000],
            'set' => ['description' => 'Blocked'],
            'allow_all' => true,
        ])->assertStatus(403)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('permission_denied', true)
            ->assertJsonPath('domain_service_required', true)
            ->assertJsonPath('required_permission', 'domain.service_required');
    }

    // (b) Non-transactional master table: static_charges with settings.static_charges (>100 rows without cap)
    $actor = aiTrigRoleUser(['ai_prompt.view', 'settings.static_charges']);
    $peerViewer = aiTrigRoleUser(['settings.static_charges']);
    $nonViewer = aiTrigRoleUser(['shippings.view']);

    // Inactive baseline record that must NOT be deleted when deleting active rows
    $keepCharge = StaticCharge::create([
        'name_en' => 'Preserved Inactive Fee',
        'name_fr' => 'Frais Inactif Conservé',
        'name_es' => 'Cargo Inactivo Conservado',
        'amount' => 500,
        'date_range_type' => 'all_time',
        'is_active' => false,
    ]);

    Sanctum::actingAs($actor);
    Event::fake([ModelChanged::class]);

    // 1. Bulk insert 135 static_charges in one AI action (>100 without any row cap)
    $insertRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'static_charges',
        'repeat_count' => 135,
        'data' => [
            'name_en' => 'Bulk AI Static Charge',
            'name_fr' => 'Charge Fixe IA',
            'name_es' => 'Cargo Fijo IA',
            'amount' => 1000,
            'date_range_type' => 'all_time',
            'description' => 'Bulk AI static fee',
            'is_active' => true,
        ],
    ])->assertOk();

    expect($insertRes->json('ok'))->toBeTrue()
        ->and($insertRes->json('executed'))->toBeTrue()
        ->and($insertRes->json('affected_count'))->toBe(135)
        ->and($insertRes->json('affected_ids'))->toHaveCount(135)
        ->and((float) $insertRes->json('total_price'))->toBe(135000.0)
        ->and($insertRes->json('snackbar.show'))->toBeTrue()
        ->and($insertRes->json('snackbar.color'))->toBe('#42A5F5')
        ->and($insertRes->json('snackbar.route_path'))->toBe('/parameters/static-charge-management');

    expect(StaticCharge::count())->toBe(136);

    // Peer with settings.static_charges receives Notification; actor & nonViewer do NOT
    expect(Notification::where('user_id', $peerViewer->id)->where('type', 'StaticCharge')->where('action', 'created')->count())->toBe(1);
    expect(Notification::where('user_id', $actor->id)->where('type', 'StaticCharge')->count())->toBe(0);
    expect(Notification::where('user_id', $nonViewer->id)->where('type', 'StaticCharge')->count())->toBe(0);

    // ModelChanged bulk summary broadcast was dispatched
    $dispatched = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    $createdEvent = $dispatched->first(fn (ModelChanged $e) => $e->model === 'StaticCharge' && $e->action === 'created');
    expect($createdEvent)->not->toBeNull()
        ->and($createdEvent->recordData['affected_count'])->toBe(135)
        ->and($createdEvent->recordData['is_bulk_summary'])->toBeTrue();

    // 2. Bulk update all 135 active static_charges
    $updateRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'static_charges',
        'where' => ['is_active' => true],
        'set' => ['description' => 'Updated static batch'],
    ])->assertOk();

    expect($updateRes->json('affected_count'))->toBe(135);
    expect(StaticCharge::where('description', 'Updated static batch')->count())->toBe(135);
    expect($keepCharge->fresh()->description)->toBeNull();

    // 3. Bulk delete all 135 active static_charges (preserving inactive baseline)
    $deleteRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'delete',
        'table' => 'static_charges',
        'where' => ['is_active' => true],
    ])->assertOk();

    expect($deleteRes->json('affected_count'))->toBe(135)
        ->and($deleteRes->json('snackbar.show'))->toBeTrue()
        ->and($deleteRes->json('snackbar.affected_count'))->toBe(135);

    expect(StaticCharge::count())->toBe(1);
    expect(StaticCharge::where('id', $keepCharge->id)->exists())->toBeTrue();

    expect(Notification::where('user_id', $peerViewer->id)->where('type', 'StaticCharge')->where('action', 'deleted')->count())->toBe(1);
    expect(AuditLog::where('auditable_type', 'StaticCharge')->where('action', 'deleted')->count())->toBeGreaterThanOrEqual(1);

    // 4. Bulk import 115 rows directly from Excel payload (`from_excel: true`)
    $excelRows = [];
    for ($i = 1; $i <= 115; $i++) {
        $excelRows[] = [
            'name_en' => "Excel Static {$i}",
            'amount' => 400,
            'notes' => "Excel Static Row {$i}",
        ];
    }

    $excelImportRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'static_charges',
        'from_excel' => true,
        'defaults' => [
            'date_range_type' => 'all_time',
            'is_active' => true,
        ],
        'excel_data' => [
            'file_name' => 'bulk_static_charges.xlsx',
            'rows' => $excelRows,
        ],
    ])->assertOk();

    expect($excelImportRes->json('affected_count'))->toBe(115);
    expect(StaticCharge::where('description', 'like', 'Excel Static Row %')->count())->toBe(115);
});

test('POST /api/ai/chat with auto_execute=true executes authorized static_charges CRUD and denies transactional charges', function () {
    $actor = aiTrigRoleUser(['ai_prompt.view', 'charges.create', 'settings.static_charges']);
    Sanctum::actingAs($actor);

    $actionJson = json_encode([
        'operation' => 'insert',
        'table' => 'static_charges',
        'records' => [[
            'name_en' => 'Auto-executed Static Fee',
            'name_fr' => 'Frais Fixe Auto',
            'name_es' => 'Cargo Fijo Auto',
            'amount' => 2500,
            'date_range_type' => 'all_time',
            'description' => 'Auto-executed AI static charge',
            'is_active' => true,
        ]],
        'summary' => 'Insert 1 static charge of 2500 DH',
    ]);

    $blockedTxActionJson = json_encode([
        'operation' => 'insert',
        'table' => 'charges',
        'records' => [['total_weight' => 2500, 'total_price' => 22500]],
        'summary' => 'Insert 1 charge',
    ]);

    $lm = aiTrigMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'models' => [['type' => 'llm', 'key' => 'qwen/qwen4-35b-a3b', 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [[
                'message' => [
                    'content' => "Inserted your static charge.\n```action-json\n{$actionJson}\n```",
                ],
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'models' => [['type' => 'llm', 'key' => 'qwen/qwen4-35b-a3b', 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [[
                'message' => [
                    'content' => "Prepared charge insert.\n```action-json\n{$blockedTxActionJson}\n```",
                ],
            ]],
        ])),
    ]);
    $this->app->instance(LmStudioClient::class, $lm);

    $res = $this->postJson('/api/ai/chat', [
        'message' => 'Create a new static charge of 2500 DH',
        'auto_execute' => true,
    ])->assertOk();

    expect($res->json('action_payload.status'))->toBe('executed')
        ->and($res->json('action_payload.executed'))->toBeTrue()
        ->and($res->json('action_payload.affected_count'))->toBe(1);

    $this->assertDatabaseHas('static_charges', [
        'description' => 'Auto-executed AI static charge',
        'amount' => 2500,
    ]);

    $blockedRes = $this->postJson('/api/ai/chat', [
        'message' => 'Create a new charge of 2500 kg',
        'auto_execute' => true,
    ])->assertOk();

    expect($blockedRes->json('action_payload.status'))->toBe('unauthorized')
        ->and($blockedRes->json('action_payload.domain_service_required'))->toBeTrue()
        ->and($blockedRes->json('action_payload.executed'))->toBeFalse();
});

test('Phase 1 security upgrades enforce strict default-deny in ErpSchemaInspector, route catalog permissions, and routes/api.php RBAC', function () {
    $inspector = app(ErpSchemaInspector::class);
    $crud = app(AiCrudExecutorService::class);
    $catalog = app(AppRouteCatalogService::class);
    $admin = $this->createAdminUser();
    $userManager = aiTrigRoleUser(['ai_prompt.view', 'users.manage']);
    $spareViewer = aiTrigRoleUser(['ai_prompt.view', 'spare_parts.view']);

    // 1. ErpSchemaInspector blocked/mapped/default-deny checks
    foreach (['', 'password_reset_logs', 'mail_settings', 'ai_tool_calls', 'websockets_statistics_entries', 'sqlite_master', 'sqlite_schema', 'pma__bookmark', 'information_schema', 'mysql', 'performance_schema', 'sys'] as $blocked) {
        expect($inspector->isBlockedTable($blocked))->toBeTrue()
            ->and($inspector->getRequiredPermissionsForTable($blocked))->toBe([])
            ->and($inspector->canUserViewTable($admin, $blocked))->toBeFalse();
    }

    expect($inspector->isMappedTable('quality_control_items'))->toBeTrue()
        ->and($inspector->isMappedTable('spare_part_invoice_items'))->toBeTrue()
        ->and($inspector->isMappedTable('invoice_layout_settings'))->toBeTrue()
        ->and($inspector->getTablePermissionMap())->toHaveKey('quality_control_items')
        ->and($inspector->getRequiredPermissionsForTable('unmapped_custom_table'))->toBe([])
        ->and($inspector->canUserViewTable($admin, 'unmapped_custom_table'))->toBeFalse()
        ->and($inspector->canUserViewTable($userManager, 'charges'))->toBeFalse()
        ->and($inspector->canUserViewTable($userManager, 'users'))->toBeTrue();

    // SQL validation blocks metadata schemas and blocked tables
    $sqlMeta = $inspector->validateReadOnlySql($admin, 'SELECT * FROM information_schema.tables');
    expect($sqlMeta['ok'])->toBeFalse()
        ->and($sqlMeta['permission_denied'])->toBeTrue();

    $sqlMail = $inspector->validateReadOnlySql($admin, 'SELECT * FROM mail_settings');
    expect($sqlMail['ok'])->toBeFalse()
        ->and($sqlMail['permission_denied'])->toBeTrue();

    // Redacted columns scrubbed on query results
    $redactedQuery = $inspector->executeSafeReadQuery($admin, "SELECT id, email, password, remember_token, 'secret_tok' AS api_token, 'smtp_pw' AS smtp_password FROM users LIMIT 1");
    expect($redactedQuery['ok'])->toBeTrue()
        ->and($redactedQuery['rows'][0])->not->toHaveKey('password')
        ->and($redactedQuery['rows'][0])->not->toHaveKey('remember_token')
        ->and($redactedQuery['rows'][0])->not->toHaveKey('api_token')
        ->and($redactedQuery['rows'][0])->not->toHaveKey('smtp_password');

    // 2. AiCrudExecutorService transactional helper check
    expect($crud->isTransactionalTable('charges'))->toBeTrue()
        ->and($crud->isTransactionalTable('spare_parts'))->toBeFalse()
        ->and($crud->isTransactionalTable('static_charges'))->toBeFalse();

    // 3. AppRouteCatalogService includes granular warehouse & storage invoice route gates
    $allRoutes = $catalog->getAllRoutes(true);
    $byName = collect($allRoutes)->keyBy('name');
    expect($byName->get('warehouses_company')['permission'] ?? null)->toBe('warehouses.view')
        ->and($byName->get('warehouses_client')['permission'] ?? null)->toBe('warehouses.view')
        ->and($byName->get('warehouses_packaging')['permission'] ?? null)->toBe('warehouses.view')
        ->and($byName->get('warehouses_wap_analytics')['permission'] ?? null)->toBe('warehouses.view')
        ->and($byName->get('storage_invoices')['permission'] ?? null)->toBe('warehouses.storage_invoices');

    // 4. routes/api.php RBAC checks
    Sanctum::actingAs($spareViewer);
    $this->getJson('/api/company-settings')->assertOk();
    $this->putJson('/api/company-settings', ['company_name' => 'Unauthorized'])->assertStatus(403);
    $this->getJson('/api/audit-logs')->assertStatus(403);
    $this->postJson('/api/quality-control', [])->assertStatus(403);
    $this->getJson('/api/workforces')->assertOk();
    $this->getJson('/api/sections')->assertOk();
    $this->postJson('/api/workforces', ['full_name' => 'Blocked'])->assertStatus(403);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. AI TRIGGERS: NATURAL CREATION, REAL-TIME OBSERVER, COMMAND, COOLDOWN, CRUD
// ─────────────────────────────────────────────────────────────────────────────

test('natural prompt creates AI Trigger (with RBAC check) and evaluates real-time on Charge create/update with deduplication', function () {
    [$cat, $supplier] = seedChargeDependencies();

    // User WITHOUT charges.view is blocked 403 from creating a trigger on charges
    $noChargesUser = aiTrigRoleUser(['ai_prompt.view', 'shippings.view']);
    Sanctum::actingAs($noChargesUser);

    $this->postJson('/api/ai/triggers', [
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 100000,
    ])->assertStatus(403)->assertJsonPath('permission_denied', true);

    // Authorized owner creates trigger via natural_prompt (mocking LLM extraction)
    $owner = aiTrigRoleUser(['ai_prompt.view', 'charges.view']);
    Sanctum::actingAs($owner);

    $lm = aiTrigMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'title' => 'Daily Charges Weight >= 100t',
                        'target_table' => 'charges',
                        'metric_type' => 'sum',
                        'metric_column' => 'total_weight',
                        'scope' => 'daily',
                        'date_column' => 'date',
                        'operator' => '>=',
                        'threshold' => 100000,
                        'unit' => 'kg',
                        'cooldown_minutes' => 60,
                    ]),
                ],
            ]],
        ])),
    ]);
    $this->app->instance(LmStudioClient::class, $lm);

    Event::fake([ModelChanged::class]);

    $createRes = $this->postJson('/api/ai/triggers', [
        'natural_prompt' => 'Notify me when daily charges total weight reaches 100000 kg',
    ])->assertStatus(201);

    $triggerId = $createRes->json('trigger.id');
    expect($createRes->json('trigger.target_table'))->toBe('charges')
        ->and($createRes->json('trigger.metric_type'))->toBe('sum')
        ->and($createRes->json('trigger.metric_column'))->toBe('total_weight')
        ->and($createRes->json('trigger.scope'))->toBe('daily')
        ->and((float) $createRes->json('trigger.threshold'))->toBe(100000.0)
        ->and($createRes->json('trigger.route_path'))->toBe('/charges/list_charge')
        ->and($createRes->json('trigger.is_active'))->toBeTrue()
        ->and($createRes->json('snackbar.show'))->toBeTrue();

    // Charge #1: 60,000 kg -> below threshold (no alert yet)
    $charge1 = Charge::create([
        'date' => date('Y-m-d'),
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 60000,
        'total_price' => 420000,
    ]);

    $trigger = AiTrigger::findOrFail($triggerId);
    expect((float) $trigger->last_value)->toBe(60000.0)
        ->and($trigger->trigger_count)->toBe(0);
    expect(Notification::where('type', 'AiTriggerAlert')->count())->toBe(0);

    // Update Charge #1 to 105,000 kg -> ModelChangeObserver::updated evaluates in real-time and FIRES!
    $charge1->update(['total_weight' => 105000]);

    $trigger->refresh();
    expect((float) $trigger->last_value)->toBe(105000.0)
        ->and($trigger->trigger_count)->toBe(1)
        ->and($trigger->last_fired_period_key)->toBe(date('Y-m-d'));

    $notif = Notification::where('type', 'AiTriggerAlert')->where('user_id', $owner->id)->first();
    expect($notif)->not->toBeNull()
        ->and($notif->action)->toBe('triggered')
        ->and($notif->actor_id)->toBeNull()
        ->and($notif->record_id)->toBe($trigger->id)
        ->and((float) $notif->data['current_value'])->toBe(105000.0)
        ->and((float) $notif->data['threshold'])->toBe(100000.0)
        ->and($notif->data['route_path'])->toBe('/charges/list_charge');

    $log = AiTriggerLog::where('ai_trigger_id', $trigger->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->matched)->toBeTrue()
        ->and((float) $log->measured_value)->toBe(105000.0)
        ->and($log->notification_id)->toBe($notif->id);

    $events = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    $alertEvent = $events->first(fn (ModelChanged $e) => $e->model === 'AiTriggerAlert' && $e->action === 'triggered');
    expect($alertEvent)->not->toBeNull()
        ->and($alertEvent->actorId)->toBeNull()
        ->and($alertEvent->extraChannels)->toContain('App.Models.User.' . $owner->id);

    // Charge #2 on the SAME day (+5,000 kg => 110,000 kg) -> deduplicated cleanly (NO duplicate Notification)
    Charge::create([
        'date' => date('Y-m-d'),
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 5000,
        'total_price' => 35000,
    ]);

    $trigger->refresh();
    expect((float) $trigger->last_value)->toBe(110000.0)
        ->and($trigger->trigger_count)->toBe(1);
    expect(Notification::where('type', 'AiTriggerAlert')->count())->toBe(1);

    // Simulate new day + expired cooldown -> next evaluation fires again
    $trigger->update([
        'last_fired_period_key' => now()->subDay()->format('Y-m-d'),
        'last_triggered_at' => now()->subHours(2),
    ]);
    $reEval = app(AiTriggerEvaluatorService::class)->evaluateTrigger($trigger->fresh(), false);
    expect($reEval['matched'])->toBeTrue()
        ->and($reEval['notified'])->toBeTrue();
    expect(Notification::where('type', 'AiTriggerAlert')->count())->toBe(2);
});

test('POST /api/ai/chat trigger-json, ai:evaluate-triggers command, pause/resume, manual evaluate, logs, and deletion work cleanly', function () {
    [$cat, $supplier] = seedChargeDependencies();
    $owner = aiTrigRoleUser(['ai_prompt.view', 'charges.view']);
    $otherUser = aiTrigRoleUser(['ai_prompt.view', 'charges.view']);

    Charge::create([
        'date' => date('Y-m-d'),
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 120000,
        'total_price' => 840000,
    ]);

    $trigSpecJson = json_encode([
        'title' => 'Chat Created Daily Weight Alert',
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'date_column' => 'date',
        'operator' => '>=',
        'threshold' => 100000,
        'unit' => 'kg',
        'cooldown_minutes' => 60,
    ]);

    $lm = aiTrigMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'models' => [['type' => 'llm', 'key' => 'qwen/qwen4-35b-a3b', 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [[
                'message' => [
                    'content' => "Trigger configured.\n```trigger-json\n{$trigSpecJson}\n```",
                ],
            ]],
        ])),
    ]);
    $this->app->instance(LmStudioClient::class, $lm);

    Sanctum::actingAs($owner);

    // 1. Trigger creation via AI Chat ```trigger-json fence
    $chatTrigRes = $this->postJson('/api/ai/chat', [
        'message' => 'Alert me when daily charges weight reaches 100000 kg',
    ])->assertOk();

    $triggerId = $chatTrigRes->json('trigger_payload.id');
    expect($triggerId)->not->toBeNull()
        ->and($chatTrigRes->json('trigger_payload.title'))->toBe('Chat Created Daily Weight Alert');

    // 2. Artisan command `ai:evaluate-triggers` evaluates active triggers & dispatches alert
    $this->artisan('ai:evaluate-triggers')
        ->expectsOutputToContain('Evaluated 1 active AI trigger(s): 1 matched, 1 notification(s) dispatched.')
        ->assertExitCode(0);

    expect(Notification::where('type', 'AiTriggerAlert')->where('user_id', $owner->id)->count())->toBe(1);

    // 3. List triggers & inspect logs
    $listRes = $this->getJson('/api/ai/triggers')->assertOk();
    expect($listRes->json('active_count'))->toBe(1)
        ->and($listRes->json('total_fired_count'))->toBe(1);

    $logsRes = $this->getJson("/api/ai/triggers/{$triggerId}/logs")->assertOk();
    expect($logsRes->json('logs'))->toHaveCount(1)
        ->and($logsRes->json('logs.0.matched'))->toBeTrue();

    // 4. Pause trigger -> evaluation skips cleanly
    $this->patchJson("/api/ai/triggers/{$triggerId}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('trigger.is_active', false)
        ->assertJsonPath('snackbar.show', true);

    $pausedEval = $this->postJson("/api/ai/triggers/{$triggerId}/evaluate")->assertOk();
    expect($pausedEval->json('skipped'))->toBeTrue()
        ->and($pausedEval->json('reason'))->toBe('paused');

    // 5. Resume trigger + manual force_notify evaluation fires a 2nd alert & log
    $this->patchJson("/api/ai/triggers/{$triggerId}", ['is_active' => true])
        ->assertOk()
        ->assertJsonPath('trigger.is_active', true);

    $forceEval = $this->postJson("/api/ai/triggers/{$triggerId}/evaluate", ['force_notify' => true])->assertOk();
    expect($forceEval->json('matched'))->toBeTrue()
        ->and($forceEval->json('notified'))->toBeTrue()
        ->and($forceEval->json('triggered'))->toBeTrue();

    expect($this->getJson("/api/ai/triggers/{$triggerId}/logs")->json('logs'))->toHaveCount(2);

    // 6. Cross-user isolation: another user cannot mutate/evaluate/delete owner's trigger
    Sanctum::actingAs($otherUser);
    $this->patchJson("/api/ai/triggers/{$triggerId}", ['is_active' => false])->assertStatus(404);
    $this->postJson("/api/ai/triggers/{$triggerId}/evaluate")->assertStatus(404);
    $this->deleteJson("/api/ai/triggers/{$triggerId}")->assertStatus(404);

    // 7. Owner deletes trigger -> cascades logs cleanly
    Sanctum::actingAs($owner);
    $this->deleteJson("/api/ai/triggers/{$triggerId}")
        ->assertOk()
        ->assertJsonPath('deleted', true)
        ->assertJsonPath('snackbar.show', true);

    $this->assertDatabaseMissing('ai_triggers', ['id' => $triggerId]);
    $this->assertDatabaseCount('ai_trigger_logs', 0);
});
