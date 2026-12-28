<?php

use App\Events\ModelChanged;
use App\Models\ChargeCategory;
use App\Models\Corporal;
use App\Models\CostConfiguration;
use App\Models\CustomChart;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\QualityControl;
use App\Models\Role;
use App\Models\Section;
use App\Models\Team;
use App\Models\User;
use App\Models\Workforce;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
    config()->set('broadcasting.default', 'reverb');
});

afterEach(function () {
    Schema::dropIfExists('unmapped_secret_test');
});

/**
 * Create a non-super-admin user with an exact permission list.
 *
 * @param array<int, string> $permissions
 */
function p1RoleUser(array $permissions, bool $isActive = true): User
{
    $role = Role::create([
        'name' => 'P1 Role ' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Create a mocked Unsloth Studio UnslothClient with request history tracking.
 *
 * @param array<int, Response> $responses
 * @param array<int, array<string, mixed>> $history
 */
function p1MockUnslothClient(array $responses, array &$history = []): UnslothClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $guzzle = new Client([
        'handler' => $stack,
        'http_errors' => false,
    ]);

    return new UnslothClient(
        $guzzle,
        'http://192.168.1.160:8888',
        'http://192.168.1.160:8888/v1',
        'lmstudio-community/Qwen3.8-27B-GGUF',
        60
    );
}

/**
 * Build a single SSE data frame for OpenAI-compatible streaming tests.
 *
 * @param array<string, mixed> $delta
 * @param array<string, mixed>|null $usage
 */
function p1SseChunk(array $delta, ?string $finishReason = null, string $model = 'lmstudio-community/Qwen3.8-27B-GGUF', ?array $usage = null): string
{
    $event = [
        'id' => 'chatcmpl-p1-test',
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

    return 'data: ' . json_encode($event, JSON_UNESCAPED_UNICODE) . "\n\n";
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. SCHEMA INSPECTOR & AI CRUD SECURITY (BLOCKLISTS, DEFAULT-DENY, RBAC)
// ─────────────────────────────────────────────────────────────────────────────

test('sensitive table blocklists block password_reset_logs, mail_settings, ai_tool_calls, pma__users, websockets_statistics_entries even for Super Admin', function () {
    $superAdmin = $this->createAdminUser();
    $inspector = app(ErpSchemaInspector::class);
    $crud = app(AiCrudExecutorService::class);

    $blockedTables = [
        'password_reset_logs',
        'mail_settings',
        'ai_tool_calls',
        'pma__users',
        'websockets_statistics_entries',
    ];

    $authorizedSchema = $inspector->getAuthorizedSchema($superAdmin, true);

    foreach ($blockedTables as $table) {
        expect($inspector->isBlockedTable($table))->toBeTrue();
        expect($inspector->canUserViewTable($superAdmin, $table))->toBeFalse();
        expect($inspector->getRequiredPermissionsForTable($table))->toBe([]);
        expect(array_key_exists($table, $authorizedSchema))->toBeFalse();

        $valRes = $inspector->validateReadOnlySql($superAdmin, "SELECT * FROM {$table} LIMIT 5");
        expect($valRes['ok'])->toBeFalse()
            ->and($valRes['permission_denied'])->toBeTrue()
            ->and($valRes['denied_tables'])->toContain($table);

        $execRes = $inspector->executeSafeReadQuery($superAdmin, "SELECT * FROM {$table} LIMIT 5");
        expect($execRes['ok'])->toBeFalse()
            ->and($execRes['permission_denied'])->toBeTrue();

        foreach (['insert', 'update', 'delete'] as $op) {
            $perm = $crud->checkPermission($superAdmin, $table, $op);
            expect($perm['allowed'])->toBeFalse();

            $preview = $crud->previewAction($superAdmin, [
                'operation' => $op,
                'table' => $table,
                'allow_all' => true,
            ]);
            expect($preview['ok'])->toBeFalse()
                ->and($preview['status'])->toBe(403)
                ->and($preview['permission_denied'])->toBeTrue();
        }
    }
});

test('newly mapped tables quality_control_items, spare_part_invoice_items, invoice_layout_settings enforce exact RBAC permissions', function () {
    $inspector = app(ErpSchemaInspector::class);
    $crud = app(AiCrudExecutorService::class);

    $qcViewer = p1RoleUser(['quality_control.view']);
    $spViewer = p1RoleUser(['spare_parts.view']);
    $supInvViewer = p1RoleUser(['supplier_invoices.view']);
    $cliInvViewer = p1RoleUser(['client_invoices.view']);
    $settingsCompany = p1RoleUser(['settings.company']);
    $settingsManage = p1RoleUser(['settings.manage']);
    $unrelatedUser = p1RoleUser(['workforce.view', 'dashboard.view']);

    // 1. quality_control_items -> ['quality_control.view']
    expect($inspector->canUserViewTable($qcViewer, 'quality_control_items'))->toBeTrue()
        ->and($inspector->canUserViewTable($spViewer, 'quality_control_items'))->toBeFalse()
        ->and($inspector->canUserViewTable($unrelatedUser, 'quality_control_items'))->toBeFalse();

    if (Schema::hasTable('quality_control_items')) {
        expect($inspector->executeSafeReadQuery($qcViewer, 'SELECT * FROM quality_control_items LIMIT 1')['ok'])->toBeTrue();
        expect($inspector->executeSafeReadQuery($unrelatedUser, 'SELECT * FROM quality_control_items LIMIT 1')['permission_denied'])->toBeTrue();
    }

    // 2. spare_part_invoice_items -> ['spare_parts.view', 'supplier_invoices.view', 'client_invoices.view']
    expect($inspector->canUserViewTable($spViewer, 'spare_part_invoice_items'))->toBeTrue()
        ->and($inspector->canUserViewTable($supInvViewer, 'spare_part_invoice_items'))->toBeTrue()
        ->and($inspector->canUserViewTable($cliInvViewer, 'spare_part_invoice_items'))->toBeTrue()
        ->and($inspector->canUserViewTable($qcViewer, 'spare_part_invoice_items'))->toBeFalse()
        ->and($inspector->canUserViewTable($unrelatedUser, 'spare_part_invoice_items'))->toBeFalse();

    if (Schema::hasTable('spare_part_invoice_items')) {
        expect($inspector->executeSafeReadQuery($spViewer, 'SELECT * FROM spare_part_invoice_items LIMIT 1')['ok'])->toBeTrue();
        expect($inspector->executeSafeReadQuery($qcViewer, 'SELECT * FROM spare_part_invoice_items LIMIT 1')['permission_denied'])->toBeTrue();
    }

    // 3. invoice_layout_settings -> ['settings.company', 'settings.manage', 'supplier_invoices.view', 'client_invoices.view']
    expect($inspector->canUserViewTable($settingsCompany, 'invoice_layout_settings'))->toBeTrue()
        ->and($inspector->canUserViewTable($settingsManage, 'invoice_layout_settings'))->toBeTrue()
        ->and($inspector->canUserViewTable($supInvViewer, 'invoice_layout_settings'))->toBeTrue()
        ->and($inspector->canUserViewTable($cliInvViewer, 'invoice_layout_settings'))->toBeTrue()
        ->and($inspector->canUserViewTable($spViewer, 'invoice_layout_settings'))->toBeFalse()
        ->and($inspector->canUserViewTable($unrelatedUser, 'invoice_layout_settings'))->toBeFalse();

    if (Schema::hasTable('invoice_layout_settings')) {
        expect($inspector->executeSafeReadQuery($settingsCompany, 'SELECT * FROM invoice_layout_settings LIMIT 1')['ok'])->toBeTrue();
        expect($inspector->executeSafeReadQuery($spViewer, 'SELECT * FROM invoice_layout_settings LIMIT 1')['permission_denied'])->toBeTrue();
    }

    // quality_control_items & spare_part_invoice_items are also transactional-protected in AiCrudExecutorService
    expect($crud->isTransactionalTable('quality_control_items'))->toBeTrue()
        ->and($crud->isTransactionalTable('spare_part_invoice_items'))->toBeTrue();
});

test('strict default-deny blocks unmapped physical table even for Super Admin and users.manage', function () {
    Schema::create('unmapped_secret_test', function (Blueprint $table) {
        $table->id();
        $table->string('secret_note');
        $table->timestamps();
    });

    try {
        $superAdmin = $this->createAdminUser();
        $usersManageUser = p1RoleUser(['users.manage']);

        $inspector = app(ErpSchemaInspector::class);
        $crud = app(AiCrudExecutorService::class);

        $schema = $inspector->getSchema(true);
        expect(array_key_exists('unmapped_secret_test', $schema))->toBeTrue()
            ->and($schema['unmapped_secret_test']['is_mapped'])->toBeFalse()
            ->and($schema['unmapped_secret_test']['required_permissions'])->toBe([]);

        expect($inspector->isMappedTable('unmapped_secret_test'))->toBeFalse();

        foreach ([$superAdmin, $usersManageUser] as $actor) {
            expect($inspector->canUserViewTable($actor, 'unmapped_secret_test'))->toBeFalse();
            expect(array_key_exists('unmapped_secret_test', $inspector->getAuthorizedSchema($actor, true)))->toBeFalse();

            $val = $inspector->validateReadOnlySql($actor, 'SELECT * FROM unmapped_secret_test LIMIT 5');
            expect($val['ok'])->toBeFalse()
                ->and($val['permission_denied'])->toBeTrue()
                ->and($val['denied_tables'])->toContain('unmapped_secret_test');

            $exec = $inspector->executeSafeReadQuery($actor, 'SELECT * FROM unmapped_secret_test LIMIT 5');
            expect($exec['ok'])->toBeFalse()
                ->and($exec['permission_denied'])->toBeTrue();

            foreach (['insert', 'update', 'delete'] as $op) {
                $perm = $crud->checkPermission($actor, 'unmapped_secret_test', $op);
                expect($perm['allowed'])->toBeFalse()
                    ->and($perm['required_permission'])->toBe('table.unmapped');

                $preview = $crud->previewAction($actor, [
                    'operation' => $op,
                    'table' => 'unmapped_secret_test',
                    'values' => ['secret_note' => 'leaked'],
                    'allow_all' => true,
                ]);
                expect($preview['ok'])->toBeFalse()
                    ->and($preview['status'])->toBe(403)
                    ->and($preview['permission_denied'])->toBeTrue()
                    ->and($preview['required_permission'])->toBe('table.unmapped');
            }
        }
    } finally {
        Schema::dropIfExists('unmapped_secret_test');
    }
});

test('non-super-admin with ONLY users.manage can view users, roles, audit_logs but cannot view charges or supplier_invoices', function () {
    $userManager = p1RoleUser(['users.manage']);
    $inspector = app(ErpSchemaInspector::class);

    expect($inspector->canUserViewTable($userManager, 'users'))->toBeTrue()
        ->and($inspector->canUserViewTable($userManager, 'roles'))->toBeTrue()
        ->and($inspector->canUserViewTable($userManager, 'audit_logs'))->toBeTrue()
        ->and($inspector->canUserViewTable($userManager, 'charges'))->toBeFalse()
        ->and($inspector->canUserViewTable($userManager, 'supplier_invoices'))->toBeFalse();

    $authorized = $inspector->getAuthorizedSchema($userManager, true);
    expect(array_keys($authorized))->toContain('users', 'roles', 'audit_logs')
        ->not->toContain('charges', 'supplier_invoices');

    $usersSql = $inspector->executeSafeReadQuery($userManager, 'SELECT id, name, email, password, remember_token FROM users LIMIT 5');
    expect($usersSql['ok'])->toBeTrue()
        ->and($usersSql['row_count'])->toBeGreaterThanOrEqual(1);
    // Sensitive columns must be scrubbed
    expect($usersSql['rows'][0])->not->toHaveKey('password')
        ->not->toHaveKey('remember_token');

    $chargesSql = $inspector->executeSafeReadQuery($userManager, 'SELECT id FROM charges LIMIT 5');
    expect($chargesSql['ok'])->toBeFalse()
        ->and($chargesSql['permission_denied'])->toBeTrue();

    $supInvSql = $inspector->executeSafeReadQuery($userManager, 'SELECT id FROM supplier_invoices LIMIT 5');
    expect($supInvSql['ok'])->toBeFalse()
        ->and($supInvSql['permission_denied'])->toBeTrue();
});

test('transactional table protection blocks insert, update, delete with 403 and domain_service_required even for Super Admin', function () {
    $superAdmin = $this->createAdminUser();
    $crud = app(AiCrudExecutorService::class);

    $transactionalTables = [
        'charges',
        'detail_charges',
        'productions',
        'shippings',
        'supplier_invoices',
        'client_invoices',
        'warehouse_balances',
        'warehouse_transfers',
        'inventories',
        'fortnight_activities',
    ];

    foreach ($transactionalTables as $table) {
        expect($crud->isTransactionalTable($table))->toBeTrue();

        foreach (['insert', 'update', 'delete'] as $op) {
            $perm = $crud->checkPermission($superAdmin, $table, $op);
            expect($perm['allowed'])->toBeFalse()
                ->and($perm['domain_service_required'] ?? false)->toBeTrue()
                ->and($perm['required_permission'])->toBe('domain.service_required');

            $preview = $crud->previewAction($superAdmin, [
                'operation' => $op,
                'table' => $table,
                'allow_all' => true,
            ]);
            expect($preview['ok'])->toBeFalse()
                ->and($preview['status'])->toBe(403)
                ->and($preview['permission_denied'])->toBeTrue()
                ->and($preview['domain_service_required'] ?? false)->toBeTrue();

            $exec = $crud->executeAction($superAdmin, [
                'operation' => $op,
                'table' => $table,
                'allow_all' => true,
            ]);
            expect($exec['ok'])->toBeFalse()
                ->and($exec['executed'])->toBeFalse()
                ->and($exec['status'])->toBe(410)
                ->and($exec['code'])->toBe('legacy_crud_retired')
                ->and($exec['legacy_retired'])->toBeTrue();
        }
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. API ROUTE PERMISSION ENFORCEMENT (QUALITY CONTROL, WORKFORCE, SETTINGS)
// ─────────────────────────────────────────────────────────────────────────────

test('Quality Control routes enforce quality_control.* permissions (403 unauthorized, 200/201 authorized)', function () {
    $prodCategory = ProductionCategory::create(['name' => 'QC Prod Cat ' . uniqid()]);
    $production = Production::create([
        'date' => '2026-12-10',
        'production_category_id' => $prodCategory->id,
        'total_weight' => 500,
        'total_price' => 5000,
    ]);
    $existingQc = QualityControl::create([
        'production_id' => $production->id,
        'inspection_date' => '2026-12-10',
        'approval_status' => 'pending',
    ]);

    $unauthorized = p1RoleUser(['charges.view']);
    Sanctum::actingAs($unauthorized);

    $this->getJson("/api/quality-control/{$production->id}")->assertStatus(403);
    $this->postJson('/api/quality-control', [
        'production_id' => $production->id,
        'inspection_date' => '2026-12-11',
    ])->assertStatus(403);
    $this->putJson("/api/quality-control/{$existingQc->id}", [
        'inspection_date' => '2026-12-11',
    ])->assertStatus(403);
    $this->postJson("/api/quality-control/{$existingQc->id}/approve", [
        'approval_status' => 'approved',
    ])->assertStatus(403);
    $this->deleteJson("/api/quality-control/{$existingQc->id}")->assertStatus(403);

    $qcOfficer = p1RoleUser([
        'quality_control.view',
        'quality_control.create',
        'quality_control.edit',
        'quality_control.delete',
    ]);
    Sanctum::actingAs($qcOfficer);

    $this->getJson("/api/quality-control/{$production->id}")->assertStatus(200);

    $createRes = $this->postJson('/api/quality-control', [
        'production_id' => $production->id,
        'inspection_date' => '2026-12-11',
        'species' => 'Sardine',
        'quantity_kg' => 250,
        'skin_grade' => 'extra',
        'eye_grade' => 'extra',
    ])->assertStatus(201);
    $createdId = $createRes->json('quality_control.id');
    expect($createdId)->not->toBeNull();

    $this->putJson("/api/quality-control/{$createdId}", [
        'inspection_date' => '2026-12-12',
        'species' => 'Sardine Updated',
    ])->assertStatus(200);

    $this->postJson("/api/quality-control/{$createdId}/approve", [
        'approval_status' => 'approved',
    ])->assertStatus(200);

    $this->deleteJson("/api/quality-control/{$createdId}")->assertStatus(200);
});

test('Workforce routes enforce workforce.* permissions while allowing operational dropdown GETs for Spare Parts Storekeeper', function () {
    $corporal = Corporal::create(['full_name' => 'Corporal Alpha', 'sex' => 'male']);
    $section = Section::create(['name' => 'Filetage', 'daily_price' => 110]);
    $workforce = Workforce::create(['full_name' => 'Worker One', 'matricule' => 'WF-P1-001', 'sex' => 'male']);
    $team = Team::create(['name' => 'Team Alpha', 'corporal_id' => $corporal->id]);

    // 1. Unrelated role gets 403 across all workforce routes
    $chargesOnly = p1RoleUser(['charges.view']);
    Sanctum::actingAs($chargesOnly);

    $this->getJson('/api/workforces')->assertStatus(403);
    $this->postJson('/api/workforces', ['full_name' => 'Blocked', 'matricule' => 'WF-BLK', 'sex' => 'male'])->assertStatus(403);
    $this->getJson('/api/corporals')->assertStatus(403);
    $this->postJson('/api/corporals', ['full_name' => 'Blocked Corp', 'sex' => 'male'])->assertStatus(403);
    $this->getJson('/api/sections')->assertStatus(403);
    $this->postJson('/api/sections', ['name' => 'Blocked Sec', 'daily_price' => 100])->assertStatus(403);
    $this->getJson('/api/teams')->assertStatus(403);
    $this->postJson('/api/teams', ['name' => 'Blocked Team', 'corporal_id' => $corporal->id])->assertStatus(403);
    $this->getJson('/api/fortnight-activities?year=2026&month=12')->assertStatus(403);
    $this->postJson('/api/fortnight-activities', [
        'workforce_id' => $workforce->id,
        'date' => '2026-12-10',
        'section_id' => $section->id,
        'price' => 110,
    ])->assertStatus(403);
    $this->getJson('/api/workforce-movements/absences')->assertStatus(403);
    $this->postJson("/api/workforce-movements/{$workforce->id}/motif", ['motif' => 'Test'])->assertStatus(403);

    // 2. Spare Parts Storekeeper (spare_parts.view) succeeds on operational dropdown GETs (/sections, /workforces)
    //    but receives 403 on mutations and other workforce sub-modules
    $storekeeper = p1RoleUser(['spare_parts.view']);
    Sanctum::actingAs($storekeeper);

    $this->getJson('/api/sections')->assertStatus(200);
    $this->getJson('/api/workforces')->assertStatus(200);
    $this->postJson('/api/sections', ['name' => 'Should Fail', 'daily_price' => 90])->assertStatus(403);
    $this->postJson('/api/workforces', ['full_name' => 'Should Fail', 'matricule' => 'WF-FAIL', 'sex' => 'male'])->assertStatus(403);
    $this->getJson('/api/corporals')->assertStatus(403);
    $this->getJson('/api/teams')->assertStatus(403);
    $this->getJson('/api/fortnight-activities?year=2026&month=12')->assertStatus(403);
    $this->getJson('/api/workforce-movements/absences')->assertStatus(403);

    // 3. Authorized Workforce Manager gets 200 / 201 across all workforce endpoints
    $wfManager = p1RoleUser([
        'workforce.view',
        'workforce.create',
        'workforce.edit',
        'workforce.delete',
        'workforce.corporals',
        'workforce.sections',
        'workforce.teams',
        'workforce.fortnight',
        'workforce.absence',
    ]);
    Sanctum::actingAs($wfManager);

    $this->getJson('/api/workforces')->assertStatus(200);
    $this->postJson('/api/workforces', [
        'full_name' => 'Worker Two',
        'matricule' => 'WF-P1-002',
        'sex' => 'female',
        'daily_price' => 115,
    ])->assertStatus(201);

    $this->getJson('/api/corporals')->assertStatus(200);
    $this->postJson('/api/corporals', ['full_name' => 'Corporal Beta', 'sex' => 'male'])->assertStatus(201);

    $this->getJson('/api/sections')->assertStatus(200);
    $this->postJson('/api/sections', ['name' => 'Packaging', 'daily_price' => 120])->assertStatus(201);

    $this->getJson('/api/teams')->assertStatus(200);
    $this->getJson("/api/teams/{$team->id}")->assertStatus(200);
    $this->postJson('/api/teams', ['name' => 'Team Beta', 'corporal_id' => $corporal->id])->assertStatus(201);

    $this->getJson("/api/fortnight-activities?year=2026&month=12&workforce_id={$workforce->id}")->assertStatus(200);
    $this->postJson('/api/fortnight-activities', [
        'workforce_id' => $workforce->id,
        'date' => '2026-12-10',
        'section_id' => $section->id,
        'price' => 110,
    ])->assertStatus(201);

    $this->getJson('/api/workforce-movements/absences')->assertStatus(200);
    $this->getJson("/api/workforce-movements/{$workforce->id}/history")->assertStatus(200);
});

test('Settings routes enforce settings and users.manage permissions (403 unauthorized, 200/201 authorized)', function () {
    $family = FishFamily::create(['name_fr' => 'Pelagique P1', 'name_en' => 'Pelagic P1', 'name_es' => 'Pelagico P1']);
    $chargeCat = ChargeCategory::create(['name' => 'Existing Cat']);
    $fish = FishType::create([
        'name_fr' => 'Maquereau P1',
        'name_en' => 'Mackerel P1',
        'name_es' => 'Caballa P1',
        'name_in_invoice' => 'MACKEREL-P1',
        'fish_family_id' => $family->id,
    ]);
    $guano = GuanoType::create([
        'name_fr' => 'Guano P1',
        'name_en' => 'Guano P1',
        'name_es' => 'Guano P1',
        'name_in_invoice' => 'GUANO-P1',
    ]);
    $pkg = PackageType::create([
        'name_fr' => 'Carton P1',
        'name_en' => 'Box P1',
        'name_es' => 'Caja P1',
        'name_in_invoice' => 'BOX-P1',
        'size' => '10kg',
    ]);

    // 1. User with only workforce.view is blocked (403) on settings reads & writes and audit-logs
    $unauthorized = p1RoleUser(['workforce.view']);
    Sanctum::actingAs($unauthorized);

    $this->getJson('/api/charge-categories')->assertStatus(403);
    $this->postJson('/api/charge-categories', ['name' => 'NoAccess'])->assertStatus(403);
    $this->putJson("/api/charge-categories/{$chargeCat->id}", ['name' => 'NoAccess'])->assertStatus(403);

    $this->getJson('/api/fish-types')->assertStatus(403);
    $this->postJson('/api/fish-types', [
        'name_fr' => 'Blocked', 'name_en' => 'Blocked', 'name_es' => 'Blocked', 'name_in_invoice' => 'BLK',
    ])->assertStatus(403);

    $this->getJson('/api/guano-types')->assertStatus(403);
    $this->postJson('/api/guano-types', [
        'name_fr' => 'Blocked', 'name_en' => 'Blocked', 'name_es' => 'Blocked', 'name_in_invoice' => 'BLK',
    ])->assertStatus(403);

    $this->getJson('/api/package-types')->assertStatus(403);
    $this->postJson('/api/package-types', [
        'name_fr' => 'Blocked', 'name_en' => 'Blocked', 'name_es' => 'Blocked', 'name_in_invoice' => 'BLK',
    ])->assertStatus(403);

    $this->putJson('/api/company-settings', ['company_name' => 'Blocked Co'])->assertStatus(403);

    $this->getJson('/api/custom-charts')->assertStatus(403);
    $this->postJson('/api/custom-charts', [
        'title' => 'Blocked Chart',
        'chart_type' => 'bar',
        'date_range_type' => 'all',
        'display_type' => 'chart',
        'series' => [['data_source' => 'charge', 'aggregate_field' => 'total_price', 'aggregate_function' => 'sum']],
    ])->assertStatus(403);

    $this->getJson('/api/cost-configurations')->assertStatus(403);
    $this->postJson('/api/cost-configurations', [
        'name_fr' => 'Blocked Cost',
        'unit' => 'DH/KG',
        'variables' => [['var_name' => 'a', 'data_source' => 'charge', 'value_type' => 'price']],
        'formula' => 'a',
    ])->assertStatus(403);

    $this->getJson('/api/audit-logs?auditable_type=Charge&auditable_id=1')->assertStatus(403);

    // 2. Authorized settings + users.manage user gets 200/201 on all of them
    $settingsAdmin = p1RoleUser([
        'settings.manage',
        'settings.charges',
        'settings.fish',
        'settings.guano',
        'settings.packages',
        'settings.company',
        'settings.charts',
        'settings.cost_configuration',
        'users.manage',
    ]);
    Sanctum::actingAs($settingsAdmin);

    $this->getJson('/api/charge-categories')->assertStatus(200);
    $this->postJson('/api/charge-categories', ['name' => 'Authorized Cat'])->assertStatus(201);

    $this->getJson('/api/fish-types')->assertStatus(200);
    $this->postJson('/api/fish-types', [
        'name_fr' => 'Sardine P1',
        'name_en' => 'Sardine P1',
        'name_es' => 'Sardina P1',
        'name_in_invoice' => 'SARDINE-P1',
        'fish_family_id' => $family->id,
    ])->assertStatus(201);

    $this->getJson('/api/guano-types')->assertStatus(200);
    $this->postJson('/api/guano-types', [
        'name_fr' => 'Farine P1',
        'name_en' => 'Meal P1',
        'name_es' => 'Harina P1',
        'name_in_invoice' => 'MEAL-P1',
    ])->assertStatus(201);

    $this->getJson('/api/package-types')->assertStatus(200);
    $this->postJson('/api/package-types', [
        'name_fr' => 'Sac P1',
        'name_en' => 'Bag P1',
        'name_es' => 'Saco P1',
        'name_in_invoice' => 'BAG-P1',
        'size' => '25kg',
    ])->assertStatus(201);

    $this->getJson('/api/company-settings')->assertStatus(200);
    $this->putJson('/api/company-settings', ['company_name' => 'Jupiter Dakhla SARL'])->assertStatus(200);

    $this->getJson('/api/custom-charts')->assertStatus(200);
    $this->postJson('/api/custom-charts', [
        'title' => 'P1 Revenue Chart',
        'chart_type' => 'bar',
        'date_range_type' => 'all',
        'display_type' => 'chart',
        'series' => [[
            'name' => 'Charges',
            'data_source' => 'charge',
            'aggregate_field' => 'total_price',
            'aggregate_function' => 'sum',
            'group_by' => 'month',
        ]],
    ])->assertStatus(201);

    $this->getJson('/api/cost-configurations')->assertStatus(200);
    $this->postJson('/api/cost-configurations', [
        'name_fr' => 'Cout Unitaire P1',
        'unit' => 'DH/KG',
        'variables' => [[
            'var_name' => 'c_price',
            'data_source' => 'charge',
            'value_type' => 'price',
        ]],
        'formula' => 'c_price',
    ])->assertStatus(201);

    $this->getJson('/api/audit-logs?auditable_type=Charge&auditable_id=1')->assertStatus(200);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. BROADCAST SECURITY (PRIVATE CHANNELS ONLY & /api/broadcasting/auth RBAC)
// ─────────────────────────────────────────────────────────────────────────────

test('ModelChanged broadcastOn never returns a public Channel and isolates sensitive modules to PrivateChannels', function () {
    $sensitiveExpectations = [
        'Charge' => 'private-charges',
        'Production' => 'private-productions',
        'Shipping' => 'private-shippings',
        'SupplierInvoice' => 'private-supplier-invoices',
        'ClientInvoice' => 'private-client-invoices',
        'WarehouseBalance' => 'private-warehouses',
        'SparePartMovement' => 'private-spare-parts',
        'Workforce' => 'private-workforce',
    ];

    foreach ($sensitiveExpectations as $model => $expectedPrivateChannel) {
        $ev = new ModelChanged($model, 'updated', 101, 'Tester', ['id' => 101]);
        $channels = $ev->broadcastOn();
        $names = array_map(fn ($ch) => $ch->name, $channels);

        expect($channels)->not->toBeEmpty();
        foreach ($channels as $ch) {
            expect($ch)->toBeInstanceOf(PrivateChannel::class);
            expect(get_class($ch))->not->toBe(Channel::class);
        }

        expect($names)->toBe([$expectedPrivateChannel])
            ->not->toContain('model-changes')
            ->not->toContain('private-model-changes');
    }

    // Even if a plain public Channel is passed in extraChannels, ModelChanged upgrades it to PrivateChannel
    $withPublicExtra = new ModelChanged(
        'Charge',
        'updated',
        55,
        'Tester',
        ['warehouse_touched' => true],
        null,
        '',
        [new Channel('audit-leak'), 'custom-topic']
    );
    $extraChannels = $withPublicExtra->broadcastOn();
    $extraNames = array_map(fn ($ch) => $ch->name, $extraChannels);
    foreach ($extraChannels as $ch) {
        expect($ch instanceof PrivateChannel || $ch instanceof PresenceChannel)->toBeTrue();
    }
    expect($extraNames)->toContain('private-charges', 'private-warehouses', 'private-audit-leak', 'private-custom-topic')
        ->not->toContain('model-changes', 'private-model-changes');

    // Reference models broadcast on PrivateChannel('model-changes')
    foreach (['FishType', 'Warehouse', 'ChargeCategory', 'Supplier'] as $refModel) {
        $refEv = new ModelChanged($refModel, 'created', 7, 'Tester', ['id' => 7]);
        $refChannels = $refEv->broadcastOn();
        $refNames = array_map(fn ($ch) => $ch->name, $refChannels);

        expect($refChannels)->toHaveCount(1)
            ->and($refChannels[0])->toBeInstanceOf(PrivateChannel::class)
            ->and($refNames)->toBe(['private-model-changes']);
    }
});

test('/api/broadcasting/auth enforces authentication, active status, and module permissions on private channels', function () {
    // 1. Unauthenticated -> 401
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-model-changes',
        'socket_id' => '1234.5678',
    ])->assertStatus(401);

    // 2. Inactive user -> 403 even on private-model-changes
    $inactive = p1RoleUser(['charges.view'], false);
    Sanctum::actingAs($inactive);
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-model-changes',
        'socket_id' => '1234.5678',
    ])->assertStatus(403);
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-charges',
        'socket_id' => '1234.5678',
    ])->assertStatus(403);

    // 3. Active user without module permissions -> 200 on private-model-changes, 403 on gated channels
    $basicUser = p1RoleUser(['dashboard.view'], true);
    Sanctum::actingAs($basicUser);
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-model-changes',
        'socket_id' => '1234.5678',
    ])->assertStatus(200)->assertJsonStructure(['auth']);

    foreach (['private-charges', 'private-spare-parts', 'private-workforce', 'private-quality-control'] as $gated) {
        $this->postJson('/api/broadcasting/auth', [
            'channel_name' => $gated,
            'socket_id' => '1234.5678',
        ])->assertStatus(403);
    }

    // 4. Module-specific permissions authorize ONLY their corresponding private channels
    $chargesUser = p1RoleUser(['charges.view'], true);
    Sanctum::actingAs($chargesUser);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-charges', 'socket_id' => '1234.5678'])->assertStatus(200);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-spare-parts', 'socket_id' => '1234.5678'])->assertStatus(403);

    $spUser = p1RoleUser(['spare_parts.view'], true);
    Sanctum::actingAs($spUser);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-spare-parts', 'socket_id' => '1234.5678'])->assertStatus(200);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-workforce', 'socket_id' => '1234.5678'])->assertStatus(403);

    $wfUser = p1RoleUser(['workforce.view'], true);
    Sanctum::actingAs($wfUser);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-workforce', 'socket_id' => '1234.5678'])->assertStatus(200);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-quality-control', 'socket_id' => '1234.5678'])->assertStatus(403);

    $qcUser = p1RoleUser(['quality_control.view'], true);
    Sanctum::actingAs($qcUser);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-quality-control', 'socket_id' => '1234.5678'])->assertStatus(200);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-charges', 'socket_id' => '1234.5678'])->assertStatus(403);

    // production.view also grants private-quality-control
    $prodUser = p1RoleUser(['production.view'], true);
    Sanctum::actingAs($prodUser);
    $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-quality-control', 'socket_id' => '1234.5678'])->assertStatus(200);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. AI MODELS, DYNAMIC CAPABILITIES, REASONING EFFORT & TOOL CALLING
// ─────────────────────────────────────────────────────────────────────────────

test('default AI model is Qwen3.8-27B-GGUF while Qwen4-35B-A3B-GGUF remains available, and GET /api/ai/models preserves offline fallback', function () {
    expect(User::DEFAULT_AI_MODEL)->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and(User::ALL_AI_MODELS)->toContain('lmstudio-community/Qwen3.8-27B-GGUF', 'lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and(User::defaultConfiguredAiModel())->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and(config('services.unsloth.model'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and(config('services.unsloth.known_models'))->toContain('lmstudio-community/Qwen3.8-27B-GGUF', 'lmstudio-community/Qwen4-35B-A3B-GGUF');

    $admin = $this->createAdminUser();
    $admin->role->update(['permissions' => ['ai.chat.view']]);
    expect($admin->getDefaultAIModel())->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($admin->isModelAllowed('lmstudio-community/Qwen4-35B-A3B-GGUF'))->toBeTrue();

    // Offline fallback preserves default model with safe false capabilities
    $offlineHistory = [];
    $offlineLm = p1MockUnslothClient([
        new Response(503, [], 'Service Unavailable'),
        new Response(503, [], 'Service Unavailable'),
        new Response(503, [], 'Service Unavailable'),
    ], $offlineHistory);
    $this->app->instance(UnslothClient::class, $offlineLm);

    Sanctum::actingAs($admin);
    $res = $this->getJson('/api/ai/models?refresh=1')->assertOk();

    expect($res->json('ok'))->toBeTrue()
        ->and($res->json('online'))->toBeFalse()
        ->and($res->json('default_model'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($res->json('models'))->toHaveCount(1)
        ->and($res->json('models.0.id'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($res->json('models.0.tag'))->toBe('Fallback')
        ->and($res->json('models.0.capabilities_detected'))->toBeFalse()
        ->and($res->json('models.0.supports_tools'))->toBeFalse()
        ->and($res->json('models.0.supports_vision'))->toBeFalse();
});

test('detectModelCapabilities proves zero hardcoding by returning opposite capabilities for the exact same model ID based on runtime status', function () {
    $sameModelId = 'lmstudio-community/Qwen3.8-27B-GGUF';

    // Case A: Runtime reports full tool + vision + reasoning capabilities
    $histCapable = [];
    $lmCapable = p1MockUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => $sameModelId,
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => $sameModelId,
            'model_identifier' => $sameModelId,
            'loaded' => [$sameModelId],
            'supports_tools' => true,
            'is_vision' => true,
            'supports_reasoning' => true,
            'chat_template' => "{%- if reasoning_effort in ['low', 'medium', 'xhigh'] %}{% endif %}",
            'context_length' => 124672,
            'max_context_length' => 262144,
            'parallel_slots' => 4,
        ])),
    ], $histCapable);

    $capsA = $lmCapable->detectModelCapabilities($sameModelId, true);
    expect($capsA['model'])->toBe($sameModelId)
        ->and($capsA['detected'])->toBeTrue()
        ->and($capsA['supports_tools'])->toBeTrue()
        ->and($capsA['supports_vision'])->toBeTrue()
        ->and($capsA['supports_reasoning'])->toBeTrue()
        ->and($capsA['reasoning_effort_options'])->toBe(['low', 'medium', 'xhigh'])
        ->and($capsA['parallel_slots'])->toBe(4);

    // Case B: Exact SAME model ID, but runtime reports supports_tools=false, is_vision=false, supports_reasoning=false
    $histLimited = [];
    $lmLimited = p1MockUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => $sameModelId,
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => $sameModelId,
            'model_identifier' => $sameModelId,
            'loaded' => [$sameModelId],
            'supports_tools' => false,
            'is_vision' => false,
            'supports_reasoning' => false,
            'chat_template' => '{{ messages[0].content }}',
            'context_length' => 32768,
            'max_context_length' => 32768,
        ])),
    ], $histLimited);

    $capsB = $lmLimited->detectModelCapabilities($sameModelId, true);
    expect($capsB['model'])->toBe($sameModelId)
        ->and($capsB['detected'])->toBeTrue()
        ->and($capsB['supports_tools'])->toBeFalse()
        ->and($capsB['supports_vision'])->toBeFalse()
        ->and($capsB['supports_reasoning'])->toBeFalse()
        ->and($capsB['reasoning_effort_options'])->toBe([]);
});

test('UnslothClient maps reasoning_effort for low, medium, high, off and safely retries multimodal arrays with /no_think', function () {
    $history = [];
    $lm = p1MockUnslothClient([
        // 1. low
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'choices' => [['message' => ['content' => 'ok low'], 'finish_reason' => 'stop']],
        ])),
        // 2. medium
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'choices' => [['message' => ['content' => 'ok medium'], 'finish_reason' => 'stop']],
        ])),
        // 3. high -> xhigh
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'choices' => [['message' => ['content' => 'ok high'], 'finish_reason' => 'stop']],
        ])),
        // 4. off -> enable_thinking:false + chat_template_kwargs (and no reasoning_effort)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'choices' => [['message' => ['content' => 'ok off'], 'finish_reason' => 'stop']],
        ])),
        // 5. off with multimodal image-only user message -> 400 Unknown field enable_thinking triggers retry
        new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['message' => 'Unrecognized field: enable_thinking'],
        ])),
        // 6. Retry succeeds with /no_think appended as text part in multimodal content array
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'choices' => [['message' => ['content' => 'retried ok'], 'finish_reason' => 'stop']],
        ])),
    ], $history);

    $lm->chat([['role' => 'user', 'content' => 'Hi']], null, ['thinking_mode' => 'low']);
    $lm->chat([['role' => 'user', 'content' => 'Hi']], null, ['thinking_mode' => 'medium']);
    $lm->chat([['role' => 'user', 'content' => 'Hi']], null, ['thinking_mode' => 'high']);
    $lm->chat([['role' => 'user', 'content' => 'Hi']], null, ['thinking_mode' => 'off']);

    // Image-only multimodal message (no initial text part) triggers safe retry fallback
    $imageOnlyMsg = UnslothClient::buildMultimodalUserMessage('', ['data:image/png;base64,iVBORw0KGgo=']);
    $retryRes = $lm->chat([$imageOnlyMsg], null, ['thinking_mode' => 'off']);
    expect($retryRes['content'])->toBe('retried ok');

    $pLow = json_decode((string) $history[0]['request']->getBody(), true);
    $pMed = json_decode((string) $history[1]['request']->getBody(), true);
    $pHigh = json_decode((string) $history[2]['request']->getBody(), true);
    $pOff = json_decode((string) $history[3]['request']->getBody(), true);
    $pRetry = json_decode((string) $history[5]['request']->getBody(), true);

    expect($pLow['reasoning_effort'])->toBe('low')
        ->and($pMed['reasoning_effort'])->toBe('medium')
        ->and($pHigh['reasoning_effort'])->toBe('xhigh')
        ->and(array_key_exists('reasoning_effort', $pOff))->toBeFalse()
        ->and($pOff['enable_thinking'])->toBeFalse()
        ->and($pOff['chat_template_kwargs'])->toBe(['enable_thinking' => false]);

    expect(array_key_exists('enable_thinking', $pRetry))->toBeFalse()
        ->and(array_key_exists('chat_template_kwargs', $pRetry))->toBeFalse()
        ->and(array_key_exists('reasoning_effort', $pRetry))->toBeFalse()
        ->and($pRetry['messages'][0]['content'])->toBeArray()
        ->and($pRetry['messages'][0]['content'][0]['type'])->toBe('image_url')
        ->and($pRetry['messages'][0]['content'][1])->toBe(['type' => 'text', 'text' => '/no_think']);
});

test('UnslothClient handles native parallel OpenAI tool_calls in sync chat(), chunked streaming streamChat(), tool-round helpers, and multimodal stream', function () {
    $history = [];
    $tools = [
        [
            'type' => 'function',
            'function' => [
                'name' => 'get_current_server_time',
                'description' => 'Get server time',
                'parameters' => ['type' => 'object', 'properties' => (object) []],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'get_warehouse_summary',
                'description' => 'Get warehouse summary',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['warehouse_id' => ['type' => 'integer']],
                ],
            ],
        ],
    ];

    $parallelSseStream = implode('', [
        p1SseChunk(['reasoning_content' => 'Checking time and warehouse']),
        p1SseChunk(['content' => '<think>Cross-checking</think>Let me call both tools. ']),
        p1SseChunk([
            'tool_calls' => [
                [
                    'index' => 0,
                    'id' => 'call_stream_a',
                    'type' => 'function',
                    'function' => ['name' => 'get_current_server_time', 'arguments' => '{}'],
                ],
                [
                    'index' => 1,
                    'id' => 'call_stream_b',
                    'type' => 'function',
                    'function' => ['name' => 'get_warehouse_summary', 'arguments' => '{"warehouse_'],
                ],
            ],
        ]),
        p1SseChunk([
            'tool_calls' => [[
                'index' => 1,
                'function' => ['arguments' => 'id":7}'],
            ]],
        ], 'tool_calls'),
        "data: [DONE]\n\n",
    ]);

    $lm = p1MockUnslothClient([
        // 1. Sync chat() returning 3 parallel tool calls (2 with duplicate/blank IDs to test unique ID normalization)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        [
                            'id' => 'call_dup',
                            'type' => 'function',
                            'function' => ['name' => 'get_current_server_time', 'arguments' => '{}'],
                        ],
                        [
                            'id' => 'call_dup',
                            'type' => 'function',
                            'function' => ['name' => 'get_warehouse_summary', 'arguments' => '{"warehouse_id":12}'],
                        ],
                        [
                            'id' => '',
                            'type' => 'function',
                            'function' => ['name' => 'get_warehouse_summary', 'arguments' => '{"warehouse_id":99}'],
                        ],
                    ],
                ],
            ]],
        ])),
        // 2. Streaming streamChat() with thinking_delta + answer_delta + chunked parallel delta.tool_calls
        new Response(200, ['Content-Type' => 'text/event-stream'], $parallelSseStream),
    ], $history);

    $multimodalUserMsg = UnslothClient::buildMultimodalUserMessage(
        'Analyze image and fetch warehouse 12',
        ['data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=']
    );

    // 1. Sync parallel tool_calls
    $sync = $lm->chat([$multimodalUserMsg], null, [
        'thinking_mode' => 'low',
        'tools' => $tools,
        'tool_choice' => 'auto',
    ]);

    expect($sync['has_tool_calls'])->toBeTrue()
        ->and($sync['tool_calls'])->toHaveCount(3);

    $ids = array_column($sync['tool_calls'], 'id');
    expect(count(array_unique($ids)))->toBe(3)
        ->and($ids[0])->toBe('call_dup')
        ->and($ids[1])->toBe('call_dup_2')
        ->and($ids[2])->toStartWith('call_3_')
        ->and($sync['tool_calls'][0]['arguments_valid'])->toBeTrue()
        ->and($sync['tool_calls'][0]['arguments_decoded'])->toBe([])
        ->and($sync['tool_calls'][1]['arguments_valid'])->toBeTrue()
        ->and($sync['tool_calls'][1]['arguments_decoded'])->toBe(['warehouse_id' => 12])
        ->and($sync['tool_calls'][2]['arguments_decoded'])->toBe(['warehouse_id' => 99]);

    // Check helper message builders
    $assistantMsg = UnslothClient::buildAssistantToolCallMessage($sync['tool_calls']);
    expect($assistantMsg['role'])->toBe('assistant')
        ->and($assistantMsg['content'])->toBeNull()
        ->and($assistantMsg['tool_calls'])->toHaveCount(3);

    $toolResultMsg = UnslothClient::buildToolResultMessage($ids[1], 'get_warehouse_summary', ['total_kg' => 1500]);
    expect($toolResultMsg)->toBe([
        'role' => 'tool',
        'tool_call_id' => $ids[1],
        'content' => '{"total_kg":1500}',
        'name' => 'get_warehouse_summary',
    ]);

    $roundMessages = UnslothClient::appendToolRoundMessages(
        [$multimodalUserMsg],
        $sync['tool_calls'],
        [
            $ids[0] => ['now' => '2026-12-16T15:00:00Z'],
            $ids[1] => ['total_kg' => 1500],
            $ids[2] => ['total_kg' => 420],
        ]
    );
    expect($roundMessages)->toHaveCount(5)
        ->and($roundMessages[1]['role'])->toBe('assistant')
        ->and($roundMessages[2]['role'])->toBe('tool')
        ->and($roundMessages[3]['role'])->toBe('tool')
        ->and($roundMessages[4]['role'])->toBe('tool');

    // 2. Streaming parallel tool_calls + thinking_delta + answer_delta + multimodal payload
    $thinkingDeltas = [];
    $answerDeltas = [];
    $toolCallDeltas = [];
    $completedToolCalls = [];

    $stream = $lm->streamChat($roundMessages, null, [
        'thinking_mode' => 'medium',
        'tools' => $tools,
    ], [
        'onThinkingDelta' => function (string $delta) use (&$thinkingDeltas): void {
            $thinkingDeltas[] = $delta;
        },
        'onAnswerDelta' => function (string $delta) use (&$answerDeltas): void {
            $answerDeltas[] = $delta;
        },
        'onToolCallDelta' => function (array $chunk) use (&$toolCallDeltas): void {
            $toolCallDeltas[] = $chunk;
        },
        'onToolCallsComplete' => function (array $calls) use (&$completedToolCalls): void {
            $completedToolCalls = $calls;
        },
    ]);

    expect($thinkingDeltas)->not->toBeEmpty()
        ->and(implode('', $thinkingDeltas))->toContain('Checking time and warehouse')
        ->and($answerDeltas)->not->toBeEmpty()
        ->and(implode('', $answerDeltas))->toContain('Let me call both tools.')
        ->and($toolCallDeltas)->toHaveCount(3)
        ->and($completedToolCalls)->toHaveCount(2)
        ->and($stream['has_tool_calls'])->toBeTrue()
        ->and($stream['tool_calls'][0]['id'])->toBe('call_stream_a')
        ->and($stream['tool_calls'][0]['function']['name'])->toBe('get_current_server_time')
        ->and($stream['tool_calls'][0]['arguments_decoded'])->toBe([])
        ->and($stream['tool_calls'][1]['id'])->toBe('call_stream_b')
        ->and($stream['tool_calls'][1]['function']['name'])->toBe('get_warehouse_summary')
        ->and($stream['tool_calls'][1]['arguments_decoded'])->toBe(['warehouse_id' => 7]);

    // Verify multimodal payload reached both sync and stream requests intact
    $syncReqBody = json_decode((string) $history[0]['request']->getBody(), true);
    $streamReqBody = json_decode((string) $history[1]['request']->getBody(), true);
    expect($syncReqBody['messages'][0]['content'][1]['type'])->toBe('image_url')
        ->and($streamReqBody['messages'][0]['content'][1]['type'])->toBe('image_url')
        ->and($streamReqBody['stream'])->toBeTrue();
});
