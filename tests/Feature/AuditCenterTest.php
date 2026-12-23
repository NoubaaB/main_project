<?php

use App\Models\AccountingEntry;
use App\Models\AccountingJournal;
use App\Models\AiMutationAuditLog;
use App\Models\AiToolCall;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\AppRouteCatalogService;
use App\Services\Ai\Mutations\AiMutationAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * Create a user with an exact role permission array (zero implicit bypass).
 *
 * @param array<int, string> $permissions
 */
function auditUser(
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true,
    string $name = 'Audit User'
): User {
    $role = Role::create([
        'name' => 'AuditRole_' . Str::random(8),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'name' => $name,
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

function assertNoStoreHeaders($response): void
{
    $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
    expect($cacheControl)->toContain('no-store');
    expect($cacheControl)->toContain('private');
    expect(strtolower((string) $response->headers->get('Pragma')))->toBe('no-cache');
}

function seedAccountingEntryRow(User $actor, array $overrides = []): AccountingEntry
{
    $journal = AccountingJournal::firstOrCreate(
        ['code' => $overrides['journal_code'] ?? AccountingJournal::CODE_VT],
        ['label' => 'Journal Ventes', 'is_active' => true]
    );

    unset($overrides['journal_code']);

    return AccountingEntry::create(array_merge([
        'journal_id' => $journal->id,
        'fiscal_year' => 2026,
        'entry_number' => random_int(100, 99999),
        'line_number' => 1,
        'entry_date' => now()->toDateString(),
        'general_account_code' => '3421',
        'general_account_label' => 'Clients',
        'auxiliary_account_code' => '34210001',
        'auxiliary_account_label' => 'Ocean Export',
        'document_ref' => 'FC-2026-001',
        'document_date' => now()->toDateString(),
        'label' => 'Facture client',
        'debit' => '1200.00',
        'credit' => '0.00',
        'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
        'source_id' => 101,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $actor->id,
        'created_by' => $actor->id,
    ], $overrides));
}

function seedToolCallRow(User $actor, array $overrides = []): AiToolCall
{
    return AiToolCall::create(array_merge([
        'agent_run_id' => (string) Str::uuid(),
        'tool_call_id' => 'call_' . Str::random(10),
        'idempotency_key' => 'idem_' . Str::random(10),
        'user_id' => $actor->id,
        'actor_role' => $actor->role?->name ?? 'Analyst',
        'tool_name' => 'query_erp_database',
        'round_number' => 1,
        'status' => AiToolCall::STATUS_SUCCESS,
        'permission_granted' => true,
        'required_permissions' => [],
        'arguments' => ['table' => 'charges', 'limit' => 10],
        'result_summary' => ['row_count' => 2, 'executed_sql' => 'SELECT * FROM charges'],
        'error_message' => null,
        'row_count' => 2,
        'started_at' => now()->subSecond(),
        'finished_at' => now(),
        'duration_ms' => 120,
        'model_id' => 'Qwen3.8-27B',
        'incognito' => false,
    ], $overrides));
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Unauthenticated & Explicit Permission Denial (Zero Super Admin Bypass)
// ─────────────────────────────────────────────────────────────────────────────

test('unauthenticated requests return 401 on all Stage 9C audit endpoints', function () {
    $this->getJson('/api/audit/sources')->assertStatus(401);
    $this->getJson('/api/audit/logs')->assertStatus(401);
    $this->getJson('/api/audit/logs/general_audit/1')->assertStatus(401);
});

test('users without any audit permission are denied 403 on sources, list, filters, search, and detail', function () {
    $user = auditUser(['dashboard.view', 'charges.view', 'production.view'], false);
    $auditRow = AuditLog::create([
        'user_id' => $user->id,
        'user_name' => $user->name,
        'auditable_type' => 'Charge',
        'auditable_id' => 11,
        'action' => 'created',
        'new_values' => ['amount' => 500],
        'created_at' => now(),
    ]);

    Sanctum::actingAs($user);

    $r1 = $this->getJson('/api/audit/sources')->assertStatus(403);
    assertNoStoreHeaders($r1);

    $r2 = $this->getJson('/api/audit/logs?source=general_audit&search=Charge&action=created')->assertStatus(403);
    assertNoStoreHeaders($r2);

    $r3 = $this->getJson("/api/audit/logs/general_audit/{$auditRow->id}")->assertStatus(403);
    assertNoStoreHeaders($r3);
});

test('is_super_admin = true with empty permissions is DENIED 403 on all audit endpoints (zero bypass)', function () {
    $superAdminNoPerms = auditUser([], true, true, 'Super Admin Empty');
    $logRow = AuditLog::create([
        'user_id' => $superAdminNoPerms->id,
        'user_name' => $superAdminNoPerms->name,
        'auditable_type' => 'Charge',
        'auditable_id' => 1,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $mutRow = app(AiMutationAuditService::class)->record('proposal.created', $superAdminNoPerms, [
        'module_key' => 'charges',
        'action_name' => 'create_charge',
        'permission_granted' => true,
        'result_status' => 'ok',
    ]);
    $entryRow = seedAccountingEntryRow($superAdminNoPerms);
    $toolRow = seedToolCallRow($superAdminNoPerms);

    Sanctum::actingAs($superAdminNoPerms);

    assertNoStoreHeaders($this->getJson('/api/audit/sources')->assertStatus(403));
    assertNoStoreHeaders($this->getJson('/api/audit/logs')->assertStatus(403));

    foreach ([
        ['general_audit', $logRow->id],
        ['ai_mutations', $mutRow->id],
        ['accounting_journal', $entryRow->id],
        ['ai_tool_calls', $toolRow->id],
    ] as [$src, $id]) {
        assertNoStoreHeaders($this->getJson("/api/audit/logs?source={$src}")->assertStatus(403));
        assertNoStoreHeaders($this->getJson("/api/audit/logs/{$src}/{$id}")->assertStatus(403));
    }
});

test('is_super_admin = true with users.manage ONLY is allowed ONLY on general_audit and DENIED 403 on other 3 sources', function () {
    $superAdminUsersOnly = auditUser(['users.manage'], true, true, 'Super Admin Users Only');

    $userLog = AuditLog::create([
        'user_id' => $superAdminUsersOnly->id,
        'user_name' => $superAdminUsersOnly->name,
        'auditable_type' => 'User',
        'auditable_id' => $superAdminUsersOnly->id,
        'action' => 'updated',
        'new_values' => ['name' => 'Updated'],
        'created_at' => now(),
    ]);
    $mutRow = app(AiMutationAuditService::class)->record('proposal.created', $superAdminUsersOnly, [
        'module_key' => 'charges',
        'action_name' => 'create_charge',
    ]);
    $entryRow = seedAccountingEntryRow($superAdminUsersOnly);
    $toolRow = seedToolCallRow($superAdminUsersOnly);

    Sanctum::actingAs($superAdminUsersOnly);

    $sourcesRes = $this->getJson('/api/audit/sources')->assertStatus(200);
    assertNoStoreHeaders($sourcesRes);
    expect(collect($sourcesRes->json('sources'))->pluck('key')->all())->toBe(['general_audit']);

    $listRes = $this->getJson('/api/audit/logs?source=general_audit')->assertStatus(200);
    assertNoStoreHeaders($listRes);
    expect($listRes->json('meta.total'))->toBe(1);

    $this->getJson("/api/audit/logs/general_audit/{$userLog->id}")->assertStatus(200);

    // Denied 403 on the other 3 sources despite is_super_admin = true
    $this->getJson('/api/audit/logs?source=ai_mutations')->assertStatus(403);
    $this->getJson("/api/audit/logs/ai_mutations/{$mutRow->id}")->assertStatus(403);

    $this->getJson('/api/audit/logs?source=accounting_journal')->assertStatus(403);
    $this->getJson("/api/audit/logs/accounting_journal/{$entryRow->id}")->assertStatus(403);

    $this->getJson('/api/audit/logs?source=ai_tool_calls')->assertStatus(403);
    $this->getJson("/api/audit/logs/ai_tool_calls/{$toolRow->id}")->assertStatus(403);
});

test('is_super_admin = true missing any individual source permission gets 403 on that missing source', function () {
    $allFour = [
        'users.manage' => 'general_audit',
        'ai.mutations.view_audit' => 'ai_mutations',
        'accounting.fec.view' => 'accounting_journal',
        'ai_prompt.view' => 'ai_tool_calls',
    ];

    foreach ($allFour as $missingPerm => $missingSource) {
        $granted = array_values(array_diff(array_keys($allFour), [$missingPerm]));
        $user = auditUser($granted, true, true, "Missing {$missingPerm}");
        Sanctum::actingAs($user);

        $sourcesRes = $this->getJson('/api/audit/sources')->assertStatus(200);
        $sourceKeys = collect($sourcesRes->json('sources'))->pluck('key')->all();
        expect($sourceKeys)->not->toContain($missingSource);

        $this->getJson("/api/audit/logs?source={$missingSource}")->assertStatus(403);
        $this->getJson("/api/audit/logs/{$missingSource}/1")->assertStatus(403);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Fresh DB Permission Revocation, Deactivation, Soft-Delete & Actor Fallback
// ─────────────────────────────────────────────────────────────────────────────

test('fresh DB permission revocation, deactivation, soft-deleted user, and soft-deleted role take immediate effect without re-login', function () {
    $user = auditUser(['users.manage', 'charges.view'], false, true, 'Live User');
    Sanctum::actingAs($user);

    $this->getJson('/api/audit/sources')->assertStatus(200);

    // 1. Revoke permission directly in DB (without touching Sanctum session/user object in memory)
    Role::whereKey($user->role_id)->update(['permissions' => ['charges.view']]);
    $this->getJson('/api/audit/sources')->assertStatus(403);
    $this->getJson('/api/audit/logs?source=general_audit')->assertStatus(403);

    // Restore permission, then deactivate user
    Role::whereKey($user->role_id)->update(['permissions' => ['users.manage', 'charges.view']]);
    $this->getJson('/api/audit/sources')->assertStatus(200);

    User::whereKey($user->id)->update(['is_active' => false]);
    $this->getJson('/api/audit/sources')->assertStatus(403);

    // Reactivate user, then soft-delete role
    User::whereKey($user->id)->update(['is_active' => true]);
    $this->getJson('/api/audit/sources')->assertStatus(200);

    $user->role->delete();
    $this->getJson('/api/audit/sources')->assertStatus(403);

    // Restore role, then soft-delete user
    $user->role->restore();
    $this->getJson('/api/audit/sources')->assertStatus(200);

    $user->delete();
    $this->getJson('/api/audit/sources')->assertStatus(403);
});

test('soft-deleted actor user in audit rows still renders actor_name cleanly via withTrashed and fallback', function () {
    $viewer = auditUser(['users.manage', 'charges.view', 'accounting.fec.view', 'ai.mutations.view_audit', 'ai_prompt.view']);
    $deletedActor = auditUser(['charges.view'], false, true, 'Deleted Former Employee');

    $generalLog = AuditLog::create([
        'user_id' => $deletedActor->id,
        'user_name' => 'Fallback Name',
        'auditable_type' => 'Charge',
        'auditable_id' => 44,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $mutLog = app(AiMutationAuditService::class)->record('proposal.executed', $deletedActor, [
        'module_key' => 'charges',
        'action_name' => 'create_charge',
        'result_status' => 'ok',
    ]);
    $acctLog = seedAccountingEntryRow($deletedActor);
    $toolLog = seedToolCallRow($deletedActor);

    // Soft-delete the actor
    $deletedActor->delete();

    Sanctum::actingAs($viewer);

    $genList = $this->getJson('/api/audit/logs?source=general_audit')->assertStatus(200);
    expect($genList->json('logs.0.actor_name'))->toBe('Deleted Former Employee');
    $this->getJson("/api/audit/logs/general_audit/{$generalLog->id}")
        ->assertStatus(200)
        ->assertJsonPath('log.actor_name', 'Deleted Former Employee');

    $mutList = $this->getJson('/api/audit/logs?source=ai_mutations')->assertStatus(200);
    expect($mutList->json('logs.0.actor_name'))->toBe('Deleted Former Employee');
    $this->getJson("/api/audit/logs/ai_mutations/{$mutLog->id}")
        ->assertStatus(200)
        ->assertJsonPath('log.actor_name', 'Deleted Former Employee');

    $acctList = $this->getJson('/api/audit/logs?source=accounting_journal')->assertStatus(200);
    expect($acctList->json('logs.0.actor_name'))->toBe('Deleted Former Employee');
    $this->getJson("/api/audit/logs/accounting_journal/{$acctLog->id}")
        ->assertStatus(200)
        ->assertJsonPath('log.actor_name', 'Deleted Former Employee');

    $toolList = $this->getJson('/api/audit/logs?source=ai_tool_calls')->assertStatus(200);
    expect($toolList->json('logs.0.actor_name'))->toBe('Deleted Former Employee');
    $this->getJson("/api/audit/logs/ai_tool_calls/{$toolLog->id}")
        ->assertStatus(200)
        ->assertJsonPath('log.actor_name', 'Deleted Former Employee');

    // Stored name fallback when user_id is null or hard-absent
    $orphanLog = AuditLog::create([
        'user_id' => 999999,
        'user_name' => 'Archived Legacy Actor',
        'auditable_type' => 'Charge',
        'auditable_id' => 45,
        'action' => 'updated',
        'created_at' => now(),
    ]);
    $this->getJson("/api/audit/logs/general_audit/{$orphanLog->id}")
        ->assertStatus(200)
        ->assertJsonPath('log.actor_name', 'Archived Legacy Actor');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Record / Module / FQCN / User Scope Isolation (Zero Leakage)
// ─────────────────────────────────────────────────────────────────────────────

test('general_audit enforces module/FQCN scope isolation, excludes PasswordResetLog/unmapped types, and self-scopes AiProactiveAlert', function () {
    $viewer = auditUser(['users.manage', 'production.view', 'ai_prompt.view'], true, true, 'Scoped Viewer');
    $otherUser = auditUser(['ai_prompt.view'], false, true, 'Other User');

    $allowedProd = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'Production',
        'auditable_id' => 10,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $ownAlert = AuditLog::create([
        'user_id' => $viewer->id,
        'user_name' => $viewer->name,
        'auditable_type' => 'App\\Models\\AiProactiveAlert',
        'auditable_id' => 11,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $otherAlert = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'App\\Models\\AiProactiveAlert',
        'auditable_id' => 12,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $acctShort = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'AccountingEntry',
        'auditable_id' => 13,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $acctFqcn = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'App\\Models\\AccountingEntry',
        'auditable_id' => 14,
        'action' => 'validated',
        'created_at' => now(),
    ]);
    $fecExport = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'FecExport',
        'auditable_id' => 15,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $chargeRow = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'Charge',
        'auditable_id' => 16,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $pwdReset = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'PasswordResetLog',
        'auditable_id' => 17,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $unmapped = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'UnknownInternalSecretModel',
        'auditable_id' => 18,
        'action' => 'created',
        'created_at' => now(),
    ]);

    Sanctum::actingAs($viewer);

    // Filter options must exclude unauthorized/excluded/unmapped types
    $sourcesRes = $this->getJson('/api/audit/sources')->assertStatus(200);
    $entityTypes = $sourcesRes->json('filter_options.entity_types');
    expect($entityTypes)->toContain('Production');
    expect($entityTypes)->toContain('AiProactiveAlert');
    expect($entityTypes)->not->toContain('AccountingEntry');
    expect($entityTypes)->not->toContain('FecExport');
    expect($entityTypes)->not->toContain('Charge');
    expect($entityTypes)->not->toContain('PasswordResetLog');
    expect($entityTypes)->not->toContain('UnknownInternalSecretModel');

    // List & total see ONLY Production + own AiProactiveAlert (2 rows total)
    $listRes = $this->getJson('/api/audit/logs?source=general_audit')->assertStatus(200);
    expect($listRes->json('meta.total'))->toBe(2);
    $returnedIds = collect($listRes->json('logs'))->pluck('id')->all();
    expect($returnedIds)->toEqualCanonicalizing([$allowedProd->id, $ownAlert->id]);

    // Search cannot probe restricted entity types
    $searchRes = $this->getJson('/api/audit/logs?source=general_audit&search=AccountingEntry')->assertStatus(200);
    expect($searchRes->json('meta.total'))->toBe(0);
    expect($searchRes->json('logs'))->toBe([]);

    // Probing restricted entity_type filters returns 403
    $this->getJson('/api/audit/logs?source=general_audit&entity_type=AccountingEntry')->assertStatus(403);
    $this->getJson('/api/audit/logs?source=general_audit&entity_type=App\\Models\\AccountingEntry')->assertStatus(403);
    $this->getJson('/api/audit/logs?source=general_audit&entity_type=FecExport')->assertStatus(403);
    $this->getJson('/api/audit/logs?source=general_audit&entity_type=Charge')->assertStatus(403);
    $this->getJson('/api/audit/logs?source=general_audit&entity_type=PasswordResetLog')->assertStatus(403);
    $this->getJson('/api/audit/logs?source=general_audit&entity_type=UnknownInternalSecretModel')->assertStatus(403);

    // Detail endpoints return 403 for every restricted/other-user-alert/excluded/unmapped record
    $this->getJson("/api/audit/logs/general_audit/{$allowedProd->id}")->assertStatus(200);
    $this->getJson("/api/audit/logs/general_audit/{$ownAlert->id}")->assertStatus(200);
    $this->getJson("/api/audit/logs/general_audit/{$otherAlert->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/general_audit/{$acctShort->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/general_audit/{$acctFqcn->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/general_audit/{$fecExport->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/general_audit/{$chargeRow->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/general_audit/{$pwdReset->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/general_audit/{$unmapped->id}")->assertStatus(403);

    // Without ai_prompt.view, AiConversation is also hidden
    $convRow = AuditLog::create([
        'user_id' => $otherUser->id,
        'user_name' => $otherUser->name,
        'auditable_type' => 'AiConversation',
        'auditable_id' => 99,
        'action' => 'created',
        'created_at' => now(),
    ]);
    $viewerWithoutAi = auditUser(['users.manage', 'charges.view'], false, true, 'No AI Viewer');
    Sanctum::actingAs($viewerWithoutAi);
    $this->getJson("/api/audit/logs/general_audit/{$convRow->id}")->assertStatus(403);
    $this->getJson('/api/audit/logs?source=general_audit&entity_type=AiConversation')->assertStatus(403);
});

test('ai_tool_calls enforces self-scope, cross-user incognito redaction, and SQL/schema stripping without ai.view_sql', function () {
    $selfViewer = auditUser(['ai_prompt.view', 'charges.view'], false, true, 'Self AI Viewer');
    $otherUser = auditUser(['ai_prompt.view'], false, true, 'Other AI User');
    $adminViewer = auditUser(['ai_prompt.view', 'users.manage'], false, true, 'Admin AI Viewer');
    $sqlViewer = auditUser(['ai_prompt.view', 'users.manage', 'ai.view_sql'], false, true, 'SQL AI Viewer');

    $ownToolCall = seedToolCallRow($selfViewer, [
        'tool_name' => 'query_erp_database',
        'required_permissions' => ['charges.view'],
        'arguments' => [
            'table' => 'charges',
            'select' => ['id', 'amount'],
            'joins' => [['table' => 'suppliers']],
            'filters' => [['column' => 'date', 'value' => '2026-06-01']],
            'sql' => 'SELECT id, amount FROM charges',
            'limit' => 25,
        ],
        'result_summary' => [
            'row_count' => 5,
            'executed_sql' => 'SELECT id, amount FROM charges LIMIT 25',
            'tables_referenced' => ['charges', 'suppliers'],
            'columns' => ['id', 'amount'],
        ],
        'error_message' => 'Query failed (Connection: mysql, SQL: select * from charges where secret_col = 1)',
        'incognito' => false,
    ]);

    $otherIncognitoCall = seedToolCallRow($otherUser, [
        'tool_name' => 'query_erp_database',
        'arguments' => ['table' => 'clients', 'limit' => 10, 'prompt' => 'Secret prompt'],
        'result_summary' => ['row_count' => 1, 'note' => 'Confidential client summary'],
        'error_message' => 'Sensitive error message in incognito',
        'incognito' => true,
    ]);

    $otherNormalCall = seedToolCallRow($otherUser, [
        'tool_name' => 'list_shippings',
        'arguments' => ['limit' => 5, 'sql' => 'SELECT * FROM shippings'],
        'result_summary' => ['row_count' => 3, 'sql_summary' => 'SELECT count(*) FROM shippings'],
        'error_message' => 'SELECT * FROM shippings failed',
        'incognito' => false,
    ]);

    // 1. Self-scoped viewer (ai_prompt.view WITHOUT users.manage)
    Sanctum::actingAs($selfViewer);
    $sourcesRes = $this->getJson('/api/audit/sources')->assertStatus(200);
    $actors = $sourcesRes->json('filter_options.actors_by_source.ai_tool_calls');
    expect($actors)->toHaveCount(1);
    expect($actors[0]['id'])->toBe($selfViewer->id);

    $listRes = $this->getJson('/api/audit/logs?source=ai_tool_calls')->assertStatus(200);
    expect($listRes->json('meta.total'))->toBe(1);
    expect($listRes->json('logs.0.id'))->toBe($ownToolCall->id);

    // Denied 403 when probing another actor_id or detail ID
    $this->getJson("/api/audit/logs?source=ai_tool_calls&actor_id={$otherUser->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/ai_tool_calls/{$otherNormalCall->id}")->assertStatus(403);
    $this->getJson("/api/audit/logs/ai_tool_calls/{$otherIncognitoCall->id}")->assertStatus(403);

    // Own detail WITHOUT ai.view_sql strips SQL/schema/table/columns/filters/joins & sanitizes error_message
    $ownDetail = $this->getJson("/api/audit/logs/ai_tool_calls/{$ownToolCall->id}")->assertStatus(200);
    $args = $ownDetail->json('log.arguments');
    expect($args)->toHaveKey('limit', 25);
    expect($args)->not->toHaveKey('table');
    expect($args)->not->toHaveKey('select');
    expect($args)->not->toHaveKey('joins');
    expect($args)->not->toHaveKey('filters');
    expect($args)->not->toHaveKey('sql');

    $summary = $ownDetail->json('log.result_summary');
    expect($summary)->toHaveKey('row_count', 5);
    expect($summary)->not->toHaveKey('executed_sql');
    expect($summary)->not->toHaveKey('tables_referenced');
    expect($summary)->not->toHaveKey('columns');

    $err = (string) $ownDetail->json('log.error_message');
    expect($err)->not->toContain('SELECT');
    expect($err)->not->toContain('select * from charges');
    expect($err)->not->toContain('Connection: mysql');

    // 2. Admin viewer (ai_prompt.view + users.manage, WITHOUT ai.view_sql)
    Sanctum::actingAs($adminViewer);
    $incognitoDetail = $this->getJson("/api/audit/logs/ai_tool_calls/{$otherIncognitoCall->id}")->assertStatus(200);
    expect($incognitoDetail->json('log.arguments'))->toBe('[REDACTED]');
    expect($incognitoDetail->json('log.result_summary'))->toBe('[REDACTED]');
    expect($incognitoDetail->json('log.error_message'))->toBe('[REDACTED]');

    // Also verify ai_mutation_audit_logs.error_message SQL is sanitized when !ai.view_sql
    $mutWithSqlError = AiMutationAuditLog::create([
        'audit_ref' => 'MUT-' . Str::random(10),
        'event_type' => 'execution.failed',
        'actor_user_id' => $otherUser->id,
        'actor_name' => $otherUser->name,
        'module_key' => 'charges',
        'action_name' => 'update_charge',
        'result_status' => 'error',
        'error_message' => 'Failure (Connection: mysql, SQL: UPDATE charges SET price = 10 WHERE id = 5)',
        'entry_hash' => hash('sha256', 'seed'),
        'retention_until' => now()->addYears(7),
        'created_at' => now(),
    ]);
    $mutViewerNoSql = auditUser(['ai.mutations.view_audit'], false, true, 'Mut No SQL');
    Sanctum::actingAs($mutViewerNoSql);
    $mutDetail = $this->getJson("/api/audit/logs/ai_mutations/{$mutWithSqlError->id}")->assertStatus(200);
    expect((string) $mutDetail->json('log.error_message'))->not->toContain('UPDATE charges');
    expect((string) $mutDetail->json('log.error_message'))->not->toContain('Connection: mysql');

    // 3. Viewer WITH ai.view_sql sees non-secret SQL/table/column fields (but cross-user incognito stays redacted)
    Sanctum::actingAs($sqlViewer);
    $ownWithSql = $this->getJson("/api/audit/logs/ai_tool_calls/{$ownToolCall->id}")->assertStatus(200);
    expect($ownWithSql->json('log.arguments.table'))->toBe('charges');
    expect($ownWithSql->json('log.result_summary.executed_sql'))->toBe('SELECT id, amount FROM charges LIMIT 25');
    expect($ownWithSql->json('log.error_message'))->toContain('select * from charges');

    $incogWithSql = $this->getJson("/api/audit/logs/ai_tool_calls/{$otherIncognitoCall->id}")->assertStatus(200);
    expect($incogWithSql->json('log.arguments'))->toBe('[REDACTED]');
    expect($incogWithSql->json('log.result_summary'))->toBe('[REDACTED]');
    expect($incogWithSql->json('log.error_message'))->toBe('[REDACTED]');
});

test('AppRouteCatalogService::getRoutesForUser excludes audit_logs from AI navigation suggestions', function () {
    $unauthorized = auditUser(['dashboard.view', 'charges.view'], true, true, 'Unauthorized AI Route User');
    $catalog = app(AppRouteCatalogService::class);

    $routes = $catalog->getRoutesForUser($unauthorized, true);
    $names = collect($routes)->pluck('name')->all();

    expect($names)->not->toContain('audit_logs');
    expect($catalog->findRouteByName('audit_logs'))->toBeNull();
    expect($catalog->isRoutePermittedForUser($unauthorized, '/audit-logs'))->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Deep Recursive Secret Redaction & Search Oracle Protection
// ─────────────────────────────────────────────────────────────────────────────

test('deep recursive secret redaction replaces secrets with [REDACTED] and search never leaks JSON secrets', function () {
    $viewer = auditUser([
        'users.manage',
        'charges.view',
        'ai.mutations.view_audit',
        'ai_prompt.view',
        'ai.view_sql',
    ]);

    $secretKey = 'sk-proj-supersecretkey1234567890';
    $jwtToken = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.signaturepart123';

    $generalRow = AuditLog::create([
        'user_id' => $viewer->id,
        'user_name' => $viewer->name,
        'auditable_type' => 'Charge',
        'auditable_id' => 777,
        'action' => 'updated',
        'old_values' => [
            'password' => 'OldSecret123!',
            'smtp_password' => 'smtp-pass-999',
            'nested' => [
                'api_key' => $secretKey,
                'email' => 'accountant@villamar.ma',
                'phone' => '+212 661-234567',
                'iban' => 'MA64011519000001205000534921',
                'p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7Dk',
                'ip_address' => '192.168.1.44',
                'note' => "Bearer {$jwtToken} mysql://root:dbpass123@localhost/erp",
            ],
        ],
        'new_values' => [
            'amount' => 1500,
            'vapid_public_key' => 'vapid-secret-xyz',
            'rib' => '011780000001200000123456',
            'headers' => ['Authorization' => 'Bearer top-secret-hdr'],
        ],
        'created_at' => now(),
    ]);

    $mutationRow = AiMutationAuditLog::create([
        'audit_ref' => 'MUT-REDACT-001',
        'event_type' => 'proposal.executed',
        'actor_user_id' => $viewer->id,
        'actor_name' => $viewer->name,
        'module_key' => 'charges',
        'action_name' => 'update_charge',
        'result_status' => 'ok',
        'before_snapshot' => [
            'dsn' => 'smtp://mailer:secretpwd@smtp.example.com:587',
            'client_secret' => 'cs-secret-value',
        ],
        'after_snapshot' => [
            'token' => 'tok-12345',
            'nested' => ['bearer' => 'bearer-abc', 'safe_count' => 3],
        ],
        'result_summary' => [
            'summary' => "Contact ceo@villamar.ma with {$secretKey}",
            'credentials' => ['user' => 'admin', 'pass' => 'hunter2'],
        ],
        'error_message' => "Auth failed Bearer {$jwtToken} for user@example.com",
        'client_ip' => '10.0.0.5',
        'user_agent_hash' => hash('sha256', 'Mozilla'),
        'permission_fingerprint' => hash('sha256', 'perms'),
        'idempotency_key' => 'idem-secret-key',
        'entry_hash' => hash('sha256', 'hash-redact'),
        'retention_until' => now()->addYears(7),
        'created_at' => now(),
    ]);

    $toolRow = seedToolCallRow($viewer, [
        'arguments' => [
            'password' => 'tool-pass',
            'nested' => ['smtp_username' => 'smtpuser', 'jwt' => $jwtToken],
            'safe_flag' => true,
        ],
        'result_summary' => [
            'api_key' => $secretKey,
            'row_count' => 1,
        ],
        'error_message' => 'Failed connecting mysql://erp:superpwd@db.local/jupiter',
    ]);

    Sanctum::actingAs($viewer);

    // Search for secrets inside JSON payloads must return 0 matches (no JSON oracle leak)
    foreach (['OldSecret123', $secretKey, 'smtp-pass-999', 'MA64011519000001205000534921', 'hunter2'] as $needle) {
        $q = urlencode($needle);
        $this->getJson("/api/audit/logs?source=general_audit&search={$q}")
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);
        $this->getJson("/api/audit/logs?source=ai_mutations&search={$q}")
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);
        $this->getJson("/api/audit/logs?source=ai_tool_calls&search={$q}")
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);
    }

    // Verify General Audit detail redaction
    $genRes = $this->getJson("/api/audit/logs/general_audit/{$generalRow->id}")->assertStatus(200);
    $genJson = json_encode($genRes->json());
    expect($genJson)->not->toContain('OldSecret123!');
    expect($genJson)->not->toContain('smtp-pass-999');
    expect($genJson)->not->toContain($secretKey);
    expect($genJson)->not->toContain($jwtToken);
    expect($genJson)->not->toContain('dbpass123');
    expect($genJson)->not->toContain('accountant@villamar.ma');
    expect($genJson)->not->toContain('661-234567');
    expect($genJson)->not->toContain('MA64011519000001205000534921');
    expect($genJson)->not->toContain('011780000001200000123456');
    expect($genJson)->not->toContain('192.168.1.44');
    expect($genJson)->not->toContain('vapid-secret-xyz');
    expect($genJson)->not->toContain('top-secret-hdr');
    expect($genRes->json('log.old_values.password'))->toBe('[REDACTED]');
    expect($genRes->json('log.old_values.nested.api_key'))->toBe('[REDACTED]');
    expect($genRes->json('log.old_values.nested.iban'))->toBe('[REDACTED]');
    expect($genRes->json('log.old_values.nested.p256dh'))->toBe('[REDACTED]');
    expect($genRes->json('log.old_values.nested.ip_address'))->toBe('[REDACTED]');
    expect($genRes->json('log.new_values.amount'))->toBe(1500);
    expect($genRes->json('log.new_values.headers'))->toBe('[REDACTED]');

    // Verify AI Mutations detail redaction
    $mutRes = $this->getJson("/api/audit/logs/ai_mutations/{$mutationRow->id}")->assertStatus(200);
    $mutJson = json_encode($mutRes->json());
    expect($mutJson)->not->toContain('secretpwd');
    expect($mutJson)->not->toContain('cs-secret-value');
    expect($mutJson)->not->toContain('tok-12345');
    expect($mutJson)->not->toContain('bearer-abc');
    expect($mutJson)->not->toContain('hunter2');
    expect($mutJson)->not->toContain('ceo@villamar.ma');
    expect($mutJson)->not->toContain($secretKey);
    expect($mutJson)->not->toContain($jwtToken);
    expect($mutJson)->not->toContain('10.0.0.5');
    expect($mutRes->json('log.client_ip'))->toBe('[REDACTED]');
    expect($mutRes->json('log.user_agent_hash'))->toBe('[REDACTED]');
    expect($mutRes->json('log.permission_fingerprint'))->toBe('[REDACTED]');
    expect($mutRes->json('log.idempotency_key'))->toBe('[REDACTED]');
    expect($mutRes->json('log.before_snapshot.dsn'))->toBe('[REDACTED]');
    expect($mutRes->json('log.after_snapshot.nested.safe_count'))->toBe(3);

    // Verify AI Tool Call detail redaction
    $toolRes = $this->getJson("/api/audit/logs/ai_tool_calls/{$toolRow->id}")->assertStatus(200);
    $toolJson = json_encode($toolRes->json());
    expect($toolJson)->not->toContain('tool-pass');
    expect($toolJson)->not->toContain('smtpuser');
    expect($toolJson)->not->toContain($jwtToken);
    expect($toolJson)->not->toContain($secretKey);
    expect($toolJson)->not->toContain('superpwd');
    expect($toolRes->json('log.arguments.password'))->toBe('[REDACTED]');
    expect($toolRes->json('log.arguments.nested.jwt'))->toBe('[REDACTED]');
    expect($toolRes->json('log.arguments.safe_flag'))->toBeTrue();
    expect($toolRes->json('log.result_summary.api_key'))->toBe('[REDACTED]');
    expect($toolRes->json('log.result_summary.row_count'))->toBe(1);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Read-Only Enforcement, Zero DB Writes & Tamper-Evidence Integrity
// ─────────────────────────────────────────────────────────────────────────────

test('api/audit routes are strictly GET-only with zero mutation or export routes', function () {
    $stage9cRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->uri() === 'api/audit/sources'
            || $route->uri() === 'api/audit/logs'
            || str_starts_with($route->uri(), 'api/audit/logs/'))
        ->values();

    expect($stage9cRoutes->count())->toBe(3);

    foreach ($stage9cRoutes as $route) {
        $methods = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']));
        expect($methods)->toBe(['GET']);
        expect(strtolower($route->uri()))->not->toContain('export');
    }

    // Also verify zero mutating or export routes anywhere under api/audit*
    $mutatingAuditRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(function ($route) {
            if (!str_starts_with($route->uri(), 'api/audit')) {
                return false;
            }
            $methods = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']));
            $hasMutation = !empty(array_intersect($methods, ['POST', 'PUT', 'PATCH', 'DELETE']));
            $isExport = str_contains(strtolower($route->uri()), 'export');
            return $hasMutation || $isExport;
        });

    expect($mutatingAuditRoutes)->toHaveCount(0);
});

test('GET /api/audit/* executes zero DB write queries and leaves hash chains & accounting entries unaltered', function () {
    $viewer = auditUser([
        'users.manage',
        'charges.view',
        'ai.mutations.view_audit',
        'accounting.fec.view',
        'ai_prompt.view',
    ]);

    $generalLog = AuditLog::create([
        'user_id' => $viewer->id,
        'user_name' => $viewer->name,
        'auditable_type' => 'Charge',
        'auditable_id' => 50,
        'action' => 'created',
        'new_values' => ['amount' => 900],
        'created_at' => now(),
    ]);

    $auditService = app(AiMutationAuditService::class);
    $mutLog1 = $auditService->record('proposal.created', $viewer, [
        'module_key' => 'charges',
        'action_name' => 'create_charge',
        'permission_granted' => true,
        'result_status' => 'ok',
    ]);
    $mutLog2 = $auditService->record('proposal.executed', $viewer, [
        'module_key' => 'charges',
        'action_name' => 'create_charge',
        'permission_granted' => true,
        'result_status' => 'ok',
        'after_snapshot' => ['id' => 50, 'amount' => 900],
    ]);

    $entry = seedAccountingEntryRow($viewer, [
        'debit' => '2500.00',
        'credit' => '0.00',
        'label' => 'Immutable line before audit view',
    ]);
    $toolCall = seedToolCallRow($viewer);

    $chainBefore = $auditService->verifyHashChain();
    expect($chainBefore['ok'])->toBeTrue();
    expect($chainBefore['checked'])->toBe(2);
    $entrySnapshotBefore = $entry->fresh()->only([
        'fiscal_year', 'entry_number', 'line_number', 'debit', 'credit', 'status', 'label', 'validated_at',
    ]);

    Sanctum::actingAs($viewer);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->getJson('/api/audit/sources')->assertStatus(200);
    $this->getJson('/api/audit/logs?source=general_audit')->assertStatus(200);
    $this->getJson('/api/audit/logs?source=ai_mutations')->assertStatus(200);
    $this->getJson('/api/audit/logs?source=accounting_journal')->assertStatus(200);
    $this->getJson('/api/audit/logs?source=ai_tool_calls')->assertStatus(200);
    $this->getJson("/api/audit/logs/general_audit/{$generalLog->id}")->assertStatus(200);
    $this->getJson("/api/audit/logs/ai_mutations/{$mutLog2->id}")->assertStatus(200);
    $this->getJson("/api/audit/logs/accounting_journal/{$entry->id}")->assertStatus(200);
    $this->getJson("/api/audit/logs/ai_tool_calls/{$toolCall->id}")->assertStatus(200);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $writeQueries = collect($queries)->filter(function (array $q): bool {
        $sql = strtoupper(ltrim((string) ($q['query'] ?? '')));
        return str_starts_with($sql, 'INSERT')
            || str_starts_with($sql, 'UPDATE')
            || str_starts_with($sql, 'DELETE')
            || str_starts_with($sql, 'REPLACE')
            || str_starts_with($sql, 'TRUNCATE');
    });

    expect($writeQueries)->toHaveCount(0);

    $chainAfter = $auditService->verifyHashChain();
    expect($chainAfter)->toEqual($chainBefore);
    expect($entry->fresh()->only([
        'fiscal_year', 'entry_number', 'line_number', 'debit', 'credit', 'status', 'label', 'validated_at',
    ]))->toEqual($entrySnapshotBefore);
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Pagination, Ordering, Date Bounds, Validation & Query Performance (No N+1)
// ─────────────────────────────────────────────────────────────────────────────

test('pagination bounds, deterministic id DESC ordering, date window clamping/422, and 404/422 no-store headers', function () {
    $viewer = auditUser(['users.manage', 'charges.view']);
    Sanctum::actingAs($viewer);

    // Seed 5 rows
    $ids = [];
    for ($i = 1; $i <= 5; $i++) {
        $ids[] = AuditLog::create([
            'user_id' => $viewer->id,
            'user_name' => $viewer->name,
            'auditable_type' => 'Charge',
            'auditable_id' => $i,
            'action' => 'created',
            'created_at' => now(),
        ])->id;
    }

    // per_page validation: 0 and 101 -> 422 with no-store
    assertNoStoreHeaders($this->getJson('/api/audit/logs?source=general_audit&per_page=0')->assertStatus(422));
    assertNoStoreHeaders($this->getJson('/api/audit/logs?source=general_audit&per_page=101')->assertStatus(422));

    // Deterministic id DESC across pages
    $p1 = $this->getJson('/api/audit/logs?source=general_audit&per_page=2&page=1')->assertStatus(200);
    $p2 = $this->getJson('/api/audit/logs?source=general_audit&per_page=2&page=2')->assertStatus(200);
    $p3 = $this->getJson('/api/audit/logs?source=general_audit&per_page=2&page=3')->assertStatus(200);

    expect(collect($p1->json('logs'))->pluck('id')->all())->toBe([$ids[4], $ids[3]]);
    expect(collect($p2->json('logs'))->pluck('id')->all())->toBe([$ids[2], $ids[1]]);
    expect(collect($p3->json('logs'))->pluck('id')->all())->toBe([$ids[0]]);

    // Date bounds: > 366 days, date_to < date_from, invalid date string -> 422
    assertNoStoreHeaders($this->getJson('/api/audit/logs?source=general_audit&date_from=2025-01-01&date_to=2026-06-01')->assertStatus(422));
    assertNoStoreHeaders($this->getJson('/api/audit/logs?source=general_audit&date_from=2026-06-10&date_to=2026-06-01')->assertStatus(422));
    assertNoStoreHeaders($this->getJson('/api/audit/logs?source=general_audit&date_from=not-a-date&date_to=2026-06-01')->assertStatus(422));

    // Omitted & single-sided bounds clamp to <= 366 days
    $omitted = $this->getJson('/api/audit/logs?source=general_audit')->assertStatus(200);
    $fromOmitted = \Carbon\Carbon::parse($omitted->json('meta.date_from'));
    $toOmitted = \Carbon\Carbon::parse($omitted->json('meta.date_to'));
    expect($fromOmitted->diffInDays($toOmitted))->toBeLessThanOrEqual(366);

    $singleFrom = $this->getJson('/api/audit/logs?source=general_audit&date_from=2024-01-01')->assertStatus(200);
    $fromSingle = \Carbon\Carbon::parse($singleFrom->json('meta.date_from'));
    $toSingle = \Carbon\Carbon::parse($singleFrom->json('meta.date_to'));
    expect($fromSingle->diffInDays($toSingle))->toBeLessThanOrEqual(366);

    $singleTo = $this->getJson('/api/audit/logs?source=general_audit&date_to=2026-06-15')->assertStatus(200);
    $fromSingleTo = \Carbon\Carbon::parse($singleTo->json('meta.date_from'));
    $toSingleTo = \Carbon\Carbon::parse($singleTo->json('meta.date_to'));
    expect($fromSingleTo->diffInDays($toSingleTo))->toBeLessThanOrEqual(366);

    // 404 detail & unknown source also carry no-store headers
    assertNoStoreHeaders($this->getJson('/api/audit/logs/general_audit/999999')->assertStatus(404));
    assertNoStoreHeaders($this->getJson('/api/audit/logs/unknown_source/1')->assertStatus(404));
});

test('query count stays bounded and constant (zero N+1) across 26 audit rows with distinct actors', function () {
    $viewer = auditUser(['users.manage', 'charges.view']);

    for ($i = 1; $i <= 2; $i++) {
        $actor = auditUser(['charges.view'], false, true, "Initial Actor {$i}");
        AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name,
            'auditable_type' => 'Charge',
            'auditable_id' => $i,
            'action' => 'created',
            'new_values' => ['amount' => $i * 10],
            'created_at' => now(),
        ]);
    }

    Sanctum::actingAs($viewer);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/audit/logs?source=general_audit&per_page=30')->assertStatus(200);
    $queriesWith2Rows = count(DB::getQueryLog());
    DB::disableQueryLog();

    for ($i = 3; $i <= 26; $i++) {
        $actor = auditUser(['charges.view'], false, true, "Distinct Actor {$i}");
        AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name,
            'auditable_type' => 'Charge',
            'auditable_id' => 100 + $i,
            'action' => 'created',
            'new_values' => ['amount' => $i * 10],
            'created_at' => now(),
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $res = $this->getJson('/api/audit/logs?source=general_audit&per_page=30')->assertStatus(200);
    $queriesWith26Rows = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($res->json('logs'))->toHaveCount(26);
    // Constant O(1) query count regardless of actor cardinality (proves zero N+1)
    expect($queriesWith26Rows)->toBe($queriesWith2Rows);
    expect($queriesWith26Rows)->toBeLessThanOrEqual(20);
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Empirical Challenger Regression Proofs (SQL, camelCase, Search Oracle)
// ─────────────────────────────────────────────────────────────────────────────

test('regression: nested SQL/schema strings in ai_tool_calls.arguments are stripped when !ai.view_sql', function () {
    $viewer = auditUser(['ai_prompt.view', 'users.manage'], false, true, 'Tool Admin No SQL');
    $targetUser = auditUser(['ai_prompt.view'], false, true, 'Tool Actor');

    $toolRow = seedToolCallRow($targetUser, [
        'tool_name' => 'query_erp_database',
        'arguments' => [
            'error' => 'Bad filter SELECT * FROM users (Connection: mysql, SQL: select * from users)',
            'notes' => 'Failed at SELECT id FROM charges',
            'limit' => 15,
        ],
        'incognito' => false,
    ]);

    Sanctum::actingAs($viewer);

    $res = $this->getJson("/api/audit/logs/ai_tool_calls/{$toolRow->id}")->assertStatus(200);
    $argsJson = json_encode($res->json('log.arguments'));

    expect($argsJson)->not->toContain('SELECT');
    expect($argsJson)->not->toContain('select * from users');
    expect($argsJson)->not->toContain('FROM users');
    expect($argsJson)->not->toContain('FROM charges');
    expect($argsJson)->not->toContain('Connection: mysql');
    expect($res->json('log.arguments.limit'))->toBe(15);
});

test('regression: SQLSTATE, schema/table names, and SQL in ai_mutations result_summary & error_message are stripped when !ai.view_sql', function () {
    $viewer = auditUser(['ai.mutations.view_audit'], false, true, 'Mutation Auditor No SQL');

    $mutRow = AiMutationAuditLog::create([
        'audit_ref' => 'MUT-SQL-REG-001',
        'event_type' => 'execution.failed',
        'actor_user_id' => $viewer->id,
        'actor_name' => $viewer->name,
        'module_key' => 'charges',
        'action_name' => 'update_charge',
        'result_status' => 'error',
        'result_summary' => [
            'message' => 'Failed at SELECT id FROM charges',
            'context' => 'Update charges from last week',
        ],
        'error_message' => "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'erp.users' doesn't exist (Connection: mysql, SQL: select * from users where id = 1)",
        'entry_hash' => hash('sha256', 'sql-reg-001'),
        'retention_until' => now()->addYears(7),
        'created_at' => now(),
    ]);

    Sanctum::actingAs($viewer);

    $res = $this->getJson("/api/audit/logs/ai_mutations/{$mutRow->id}")->assertStatus(200);
    $payloadJson = json_encode($res->json('log'));

    expect($payloadJson)->not->toContain('SELECT id FROM charges');
    expect($payloadJson)->not->toContain('SQLSTATE');
    expect($payloadJson)->not->toContain('erp.users');
    expect($payloadJson)->not->toContain('select * from users');
    expect($res->json('log.result_summary.context'))->toBe('Update charges from last week');
});

test('regression: camelCase sensitive keys are redacted to [REDACTED] while benign camelCase keys remain readable', function () {
    $viewer = auditUser(['users.manage', 'charges.view']);

    $logRow = AuditLog::create([
        'user_id' => $viewer->id,
        'user_name' => $viewer->name,
        'auditable_type' => 'Charge',
        'auditable_id' => 888,
        'action' => 'updated',
        'new_values' => [
            'nested' => [
                'systemPrompt' => 'Internal system instructions',
                'userPrompt' => 'User raw prompt text',
                'clientRib' => '011780000001200000123456',
                'clientCin' => 'SH123456',
                'bankIban' => 'MA64011519000001205000534921',
                'requestBody' => '{"amount": 100}',
                'rawHeaders' => 'Authorization: Bearer xyz',
                'challengePhraseHash' => 'hash-abc',
                'userEmail' => 'client@villamar.ma',
                'vapidPublicKey' => 'vapid-key-123',
                'ipAddress' => '10.20.30.40',
                'clientName' => 'Ocean Export SARL',
                'invoiceAmount' => 4500.5,
            ],
        ],
        'created_at' => now(),
    ]);

    Sanctum::actingAs($viewer);

    $res = $this->getJson("/api/audit/logs/general_audit/{$logRow->id}")->assertStatus(200);
    $nested = $res->json('log.new_values.nested');

    foreach ([
        'systemPrompt',
        'userPrompt',
        'clientRib',
        'clientCin',
        'bankIban',
        'requestBody',
        'rawHeaders',
        'challengePhraseHash',
        'userEmail',
        'vapidPublicKey',
        'ipAddress',
    ] as $sensitiveKey) {
        expect($nested[$sensitiveKey])->toBe('[REDACTED]');
    }

    expect($nested['clientName'])->toBe('Ocean Export SARL');
    expect($nested['invoiceAmount'])->toBe(4500.5);
});

test('regression: accounting_journal search never acts as a secret oracle on label/document_ref while general_account_code search returns scrubbed output', function () {
    $viewer = auditUser(['accounting.fec.view']);

    seedAccountingEntryRow($viewer, [
        'general_account_code' => '4111',
        'general_account_label' => 'Clients Ventes',
        'label' => 'Facture Client A sk-acctOracleSecret99',
        'document_ref' => 'DOC-sk-secretRef99',
    ]);

    Sanctum::actingAs($viewer);

    foreach (['sk-acctOracleSecret99', 'acctOracleSecret99', 'secretRef99'] as $needle) {
        $this->getJson('/api/audit/logs?source=accounting_journal&search=' . urlencode($needle))
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('logs', []);
    }

    $foundRes = $this->getJson('/api/audit/logs?source=accounting_journal&search=4111')
        ->assertStatus(200)
        ->assertJsonPath('meta.total', 1);

    $log = $foundRes->json('logs.0');
    expect($log['general_account_code'])->toBe('4111');
    expect($log['label'])->toContain('[REDACTED]');
    expect($log['label'])->not->toContain('sk-acctOracleSecret99');
    expect($log['document_ref'])->toContain('[REDACTED]');
    expect($log['document_ref'])->not->toContain('sk-secretRef99');
});
