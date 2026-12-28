<?php

use App\Http\Middleware\CheckPermission;
use App\Models\AiAttachment;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\ChargeCategory;
use App\Models\Role;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiPermissionGuard;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\Multimodal\AiFileIngestService;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Storage::fake('local');
    ModelChangeObserver::resetMutes();
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * Helper to create a test user with an exact role configuration.
 *
 * @param array<int, string> $permissions
 */
function p4aRoleUser(
    string $roleName,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true,
    bool $uniqueSuffix = true
): User {
    $name = $uniqueSuffix ? ($roleName . ' ' . Str::random(6)) : $roleName;

    $role = Role::create([
        'name' => $name,
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Helper to build valid baseline proposal input.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p4aProposalInput(array $overrides = []): array
{
    return array_merge([
        'module_key' => 'charges',
        'action_name' => 'update_charge_note',
        'operation_type' => 'update',
        'domain_service' => 'App\\Services\\Charges\\ChargeMutationService',
        'risk_level' => AiMutationProposal::RISK_MEDIUM,
        'is_bulk' => false,
        'atomicity_mode' => 'all_or_nothing',
        'duplicate_policy' => 'reject',
        'target_count' => 1,
        'target_identifiers' => [['table' => 'charges', 'id' => 101]],
        'target_versions' => ['101' => '2026-12-17T00:00:00Z'],
        'normalized_payload' => ['description' => 'Updated charge memo'],
        'required_permissions' => ['charges.edit'],
    ], $overrides);
}

/**
 * Helper to construct an in-memory ZIP archive bytes payload.
 *
 * @param array<string, string> $entries
 */
function p4aBuildZipBytes(array $entries): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'p4azip');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    return $bytes;
}

// ─────────────────────────────────────────────────────────────────────────────
// A) Permission foundation
// ─────────────────────────────────────────────────────────────────────────────

it('enforces strict explicit opt-in for ai.mutations.* across Role, User, CheckPermission middleware, AiMutationPermissionGuard, and status endpoint', function () {
    $expectedKeys = [
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.delete',
        'ai.mutations.view_audit',
    ];

    expect(Role::AI_MUTATION_PERMISSIONS)->toBe($expectedKeys)
        ->and(Role::permissionGroups()['ai_mutations'] ?? [])->toBe($expectedKeys)
        ->and(Role::allPermissionKeys())->toContain(...$expectedKeys)
        ->and(Role::isExplicitOptInPermission('ai.mutations.manage'))->toBeTrue()
        ->and(Role::isExplicitOptInPermission('ai_prompt.view'))->toBeFalse()
        ->and(Role::isExplicitOptInPermission('ai.manage'))->toBeFalse();

    // Super Admin & Admin configs with ai_prompt.view + wildcards MUST NOT inherit any ai.mutations.* permission
    $superAdmin = p4aRoleUser(
        'super admin',
        ['ai_prompt.view', 'ai.mutations.manage', 'ai.manage', 'charges.manage'],
        isSuperAdmin: true,
        isActive: true,
        uniqueSuffix: false
    );
    $adminSuperFlag = p4aRoleUser(
        'admin',
        ['ai_prompt.view', 'ai.mutations.manage', 'ai.manage', 'charges.manage'],
        isSuperAdmin: true,
        isActive: true,
        uniqueSuffix: false
    );
    $adminStandardFlag = p4aRoleUser(
        'admin standard',
        ['ai_prompt.view', 'ai.mutations.manage', 'ai.manage', 'charges.manage'],
        isSuperAdmin: false,
        isActive: true
    );

    /** @var AiMutationPermissionGuard $guard */
    $guard = app(AiMutationPermissionGuard::class);
    /** @var CheckPermission $middleware */
    $middleware = app(CheckPermission::class);

    foreach ([$superAdmin, $adminSuperFlag, $adminStandardFlag] as $privilegedUser) {
        expect($privilegedUser->hasPermission('ai_prompt.view'))->toBeTrue()
            ->and($privilegedUser->hasPermission('charges.edit'))->toBeTrue();

        foreach ($expectedKeys as $mutPerm) {
            expect($privilegedUser->role->hasPermission($mutPerm))->toBeFalse()
                ->and($privilegedUser->hasPermission($mutPerm))->toBeFalse()
                ->and($privilegedUser->hasExplicitMutationPermission($mutPerm))->toBeFalse()
                ->and($guard->hasMutationPermission($privilegedUser, $mutPerm))->toBeFalse();

            $req = Request::create('/api/test-mutation-perm', 'GET');
            $req->setUserResolver(fn () => $privilegedUser);
            $mwResp = $middleware->handle($req, fn () => response()->json(['ok' => true]), $mutPerm);
            expect($mwResp->getStatusCode())->toBe(403);
        }

        expect($guard->canViewAllAuditLogs($privilegedUser))->toBeFalse();

        Sanctum::actingAs($privilegedUser);
        $this->getJson('/api/ai/mutations/status')
            ->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'enabled' => false,
                'stage' => '5a_data_entry_enabled',
                'execution_allowed' => false,
                'permissions' => [
                    'propose' => false,
                    'execute' => false,
                    'bulk' => false,
                    'high_impact' => false,
                    'delete' => false,
                    'view_audit' => false,
                ],
            ]);
    }

    // Explicit opt-in grants ONLY the specific opted-in keys
    $partialOptInUser = p4aRoleUser(
        'PartialMutationOperator',
        ['ai.mutations.propose', 'ai.mutations.view_audit', 'charges.edit'],
        isSuperAdmin: false,
        isActive: true
    );

    expect($partialOptInUser->role->hasPermission('ai.mutations.propose'))->toBeTrue()
        ->and($partialOptInUser->hasPermission('ai.mutations.propose'))->toBeTrue()
        ->and($partialOptInUser->hasExplicitMutationPermission('ai.mutations.propose'))->toBeTrue()
        ->and($guard->hasMutationPermission($partialOptInUser, 'ai.mutations.propose'))->toBeTrue()
        ->and($guard->canViewAllAuditLogs($partialOptInUser))->toBeTrue()
        ->and($partialOptInUser->hasPermission('ai.mutations.execute'))->toBeFalse()
        ->and($partialOptInUser->hasPermission('ai.mutations.bulk'))->toBeFalse()
        ->and($partialOptInUser->hasPermission('ai.mutations.high_impact'))->toBeFalse()
        ->and($partialOptInUser->hasPermission('ai.mutations.delete'))->toBeFalse();

    $reqAllowed = Request::create('/api/test-mutation-perm', 'GET');
    $reqAllowed->setUserResolver(fn () => $partialOptInUser);
    expect($middleware->handle($reqAllowed, fn () => response()->json(['ok' => true]), 'ai.mutations.propose')->getStatusCode())->toBe(200)
        ->and($middleware->handle($reqAllowed, fn () => response()->json(['ok' => true]), 'ai.mutations.execute')->getStatusCode())->toBe(403);

    Sanctum::actingAs($partialOptInUser);
    $this->getJson('/api/ai/mutations/status')
        ->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'execution_allowed' => false,
            'permissions' => [
                'propose' => true,
                'execute' => false,
                'bulk' => false,
                'high_impact' => false,
                'delete' => false,
                'view_audit' => true,
            ],
        ]);

    // Inactive user with ALL 6 explicit mutation permissions is ALWAYS denied
    $inactiveUser = p4aRoleUser(
        'InactiveAllPerms',
        $expectedKeys,
        isSuperAdmin: true,
        isActive: false
    );

    foreach ($expectedKeys as $mutPerm) {
        expect($inactiveUser->hasPermission($mutPerm))->toBeFalse()
            ->and($inactiveUser->hasExplicitMutationPermission($mutPerm))->toBeFalse()
            ->and($guard->hasMutationPermission($inactiveUser, $mutPerm))->toBeFalse();

        $reqInactive = Request::create('/api/test-mutation-perm', 'GET');
        $reqInactive->setUserResolver(fn () => $inactiveUser);
        expect($middleware->handle($reqInactive, fn () => response()->json(['ok' => true]), $mutPerm)->getStatusCode())->toBe(403);
    }

    config()->set('ai_mutations.enabled', true);
    $canProposeInactive = $guard->canPropose($inactiveUser, p4aProposalInput());
    expect($canProposeInactive['allowed'])->toBeFalse()
        ->and($canProposeInactive['code'])->toBe('inactive_user');
});

// ─────────────────────────────────────────────────────────────────────────────
// B) & F) Scoped migrations, schema, rollback, and table blocklists
// ─────────────────────────────────────────────────────────────────────────────

it('verifies Stage 4A scoped migrations schema, indexes, foreign keys, rollback up/down, and table blocklists', function () {
    expect(Schema::hasTable('ai_mutation_proposals'))->toBeTrue()
        ->and(Schema::hasTable('ai_mutation_audit_logs'))->toBeTrue();

    $proposalColumns = [
        'id', 'uuid', 'user_id', 'actor_role', 'conversation_id', 'ai_message_id',
        'agent_run_id', 'module_key', 'action_name', 'operation_type', 'domain_service',
        'risk_level', 'is_bulk', 'atomicity_mode', 'duplicate_policy', 'status',
        'executable', 'target_count', 'target_identifiers', 'target_versions',
        'normalized_payload', 'preview_summary', 'proposal_hash', 'required_permissions',
        'requires_challenge', 'challenge_phrase', 'challenge_phrase_hash',
        'acknowledgment_text', 'acknowledged_at', 'idempotency_key', 'expires_at',
        'validated_at', 'previewed_at', 'confirmed_at', 'cancelled_at',
        'cancellation_reason', 'created_at', 'updated_at',
    ];
    expect(Schema::hasColumns('ai_mutation_proposals', $proposalColumns))->toBeTrue();

    $auditColumns = [
        'id', 'audit_ref', 'proposal_id', 'proposal_uuid', 'proposal_hash',
        'agent_run_id', 'idempotency_key', 'event_type', 'actor_user_id',
        'actor_name', 'actor_role', 'permission_fingerprint', 'permissions_checked',
        'permission_granted', 'module_key', 'action_name', 'domain_service',
        'target_type', 'target_id', 'target_count', 'before_snapshot', 'after_snapshot',
        'result_status', 'result_summary', 'error_message', 'client_ip',
        'user_agent_hash', 'retention_until', 'prev_hash', 'entry_hash', 'created_at',
    ];
    expect(Schema::hasColumns('ai_mutation_audit_logs', $auditColumns))->toBeTrue()
        ->and(Schema::hasColumn('ai_mutation_audit_logs', 'updated_at'))->toBeFalse()
        ->and(Schema::hasColumn('ai_mutation_audit_logs', 'deleted_at'))->toBeFalse();

    $proposalIndexes = collect(Schema::getIndexes('ai_mutation_proposals'))->pluck('name')->all();
    expect($proposalIndexes)->toContain(
        'ai_mut_prop_user_status_idx',
        'ai_mut_prop_hash_idx',
        'ai_mut_prop_expires_idx',
        'ai_mut_prop_run_idx',
        'ai_mut_prop_user_idem_uq'
    );

    $auditIndexes = collect(Schema::getIndexes('ai_mutation_audit_logs'))->pluck('name')->all();
    expect($auditIndexes)->toContain(
        'ai_mut_audit_event_idx',
        'ai_mut_audit_actor_idx',
        'ai_mut_audit_prop_uuid_idx',
        'ai_mut_audit_run_idx'
    );

    $proposalFks = collect(Schema::getForeignKeys('ai_mutation_proposals'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');
    expect($proposalFks->keys()->all())->toContain('user_id', 'conversation_id', 'ai_message_id')
        ->and($proposalFks['user_id']['foreign_table'])->toBe('users')
        ->and($proposalFks['user_id']['on_delete'])->toBe('restrict')
        ->and($proposalFks['conversation_id']['foreign_table'])->toBe('ai_conversations')
        ->and($proposalFks['conversation_id']['on_delete'])->toBe('set null')
        ->and($proposalFks['ai_message_id']['foreign_table'])->toBe('ai_messages')
        ->and($proposalFks['ai_message_id']['on_delete'])->toBe('set null');

    $auditFks = collect(Schema::getForeignKeys('ai_mutation_audit_logs'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');
    expect($auditFks->keys()->all())->toContain('proposal_id')
        ->and($auditFks['proposal_id']['foreign_table'])->toBe('ai_mutation_proposals')
        ->and($auditFks['proposal_id']['on_delete'])->toBe('restrict');

    // Verify rollback down() and up() cleanly inside Pest test DB ONLY
    $proposalMigration = require base_path('database/migrations/2026_12_17_010000_create_ai_mutation_proposals_table.php');
    $auditMigration = require base_path('database/migrations/2026_12_17_010001_create_ai_mutation_audit_logs_table.php');

    $auditMigration->down();
    $proposalMigration->down();
    expect(Schema::hasTable('ai_mutation_audit_logs'))->toBeFalse()
        ->and(Schema::hasTable('ai_mutation_proposals'))->toBeFalse();

    $proposalMigration->up();
    $auditMigration->up();
    expect(Schema::hasTable('ai_mutation_proposals'))->toBeTrue()
        ->and(Schema::hasTable('ai_mutation_audit_logs'))->toBeTrue()
        ->and(Schema::hasColumns('ai_mutation_proposals', $proposalColumns))->toBeTrue()
        ->and(Schema::hasColumns('ai_mutation_audit_logs', $auditColumns))->toBeTrue();

    // Verify both tables are blocked in ErpSchemaInspector, AiCrudExecutorService, and AiPermissionGuard
    /** @var ErpSchemaInspector $inspector */
    $inspector = app(ErpSchemaInspector::class);
    $forbiddenTables = (new ReflectionClass(AiCrudExecutorService::class))->getConstant('FORBIDDEN_TABLES');
    /** @var AiPermissionGuard $aiPermGuard */
    $aiPermGuard = app(AiPermissionGuard::class);
    $superAdmin = p4aRoleUser('InspectorAdmin', ['ai_prompt.view'], isSuperAdmin: true);

    expect($inspector->isBlockedTable('ai_mutation_proposals'))->toBeTrue()
        ->and($inspector->isBlockedTable('ai_mutation_audit_logs'))->toBeTrue()
        ->and($forbiddenTables)->toBeArray()->toContain('ai_mutation_proposals', 'ai_mutation_audit_logs')
        ->and($aiPermGuard->canQueryTable($superAdmin, 'ai_mutation_proposals'))->toBeFalse()
        ->and($aiPermGuard->canQueryTable($superAdmin, 'ai_mutation_audit_logs'))->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// G) Kill switch (default false, blocks createDraft & pending confirmations)
// ─────────────────────────────────────────────────────────────────────────────

it('enforces global kill switch disabled by default and blocks both new proposals and pending confirmations', function () {
    // 1. Default config must be false & execution_allowed must be false
    expect(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse()
        ->and(config('ai_mutations.stage'))->toBe('5a_data_entry_enabled');

    $user = p4aRoleUser('KillSwitchOperator', [
        'ai.mutations.propose',
        'ai.mutations.execute',
        'charges.edit',
    ]);
    Sanctum::actingAs($user);

    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    // 2. Kill switch blocks creating draft proposals with HTTP 423 + audit log
    try {
        $proposalService->createDraft($user, p4aProposalInput());
        $this->fail('Expected HttpException(423) when kill switch is disabled.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423);
    }

    $blockedCreateLog = AiMutationAuditLog::where('event_type', 'kill_switch_blocked')->latest('id')->first();
    expect($blockedCreateLog)->not->toBeNull()
        ->and($blockedCreateLog->result_status)->toBe('blocked');

    // 3. Stage a proposal while enabled, then flip kill switch OFF and attempt confirmation -> 423 + audit log
    config()->set('ai_mutations.enabled', true);
    $staged = $proposalService->proposeAndStage($user, p4aProposalInput(), [
        'changes' => [['field' => 'description', 'before' => 'Old', 'after' => 'Updated charge memo']],
    ]);
    expect($staged->status)->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);

    config()->set('ai_mutations.enabled', false);
    $this->postJson("/api/ai/mutations/proposals/{$staged->uuid}/confirm", [
        'proposal_hash' => $staged->proposal_hash,
        'acknowledged' => true,
    ])
        ->assertStatus(423)
        ->assertJson([
            'ok' => false,
            'status' => 423,
            'code' => 'kill_switch_blocked',
            'executable' => false,
            'executed' => false,
        ]);

    expect($staged->fresh()->status)->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);
    expect(AiMutationAuditLog::where('event_type', 'kill_switch_blocked')->where('proposal_uuid', $staged->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// C) & D) Lifecycle, immutability, canonical hash, challenge, non-executable
// ─────────────────────────────────────────────────────────────────────────────

it('executes full non-executable Stage 4A proposal lifecycle with zero business record mutations and enforces immutability', function () {
    config()->set('ai_mutations.enabled', true);

    $baselineCategory = ChargeCategory::create(['name' => 'Fuel Baseline']);
    $initialCount = ChargeCategory::count();

    $user = p4aRoleUser('LifecycleOperator', [
        'ai.mutations.propose',
        'ai.mutations.execute',
        'charges.edit',
    ]);
    Sanctum::actingAs($user);

    /** @var AiMutationProposalService $service */
    $service = app(AiMutationProposalService::class);

    // 1. Draft -> Validated -> Previewed -> Awaiting Confirmation
    $draft = $service->createDraft($user, p4aProposalInput(['idempotency_key' => 'idem-lifecycle-1']));
    expect($draft->status)->toBe(AiMutationProposal::STATUS_DRAFT)
        ->and($draft->executable)->toBeFalse()
        ->and($draft->verifyIntegrity())->toBeTrue();

    $validated = $service->validateProposal($draft, $user);
    expect($validated->status)->toBe(AiMutationProposal::STATUS_VALIDATED)
        ->and($validated->validated_at)->not->toBeNull();

    $previewed = $service->buildPreview($validated, [
        'changes' => [['field' => 'description', 'before' => 'Old', 'after' => 'Updated charge memo']],
        'warnings' => [],
    ], $user);
    expect($previewed->status)->toBe(AiMutationProposal::STATUS_PREVIEWED)
        ->and($previewed->previewed_at)->not->toBeNull();

    $staged = $service->markAwaitingConfirmation($previewed, $user);
    expect($staged->status)->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION)
        ->and($staged->executable)->toBeFalse();

    // 2. Attempting to mutate locked fields on awaiting_confirmation throws LogicException
    $immutableCases = [
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id + 999,
        'module_key' => 'shippings',
        'action_name' => 'tampered_action',
        'operation_type' => 'soft_delete',
        'domain_service' => 'TamperedService',
        'risk_level' => AiMutationProposal::RISK_HIGH,
        'is_bulk' => true,
        'atomicity_mode' => 'best_effort',
        'duplicate_policy' => 'skip',
        'target_count' => 99,
        'target_identifiers' => [['table' => 'charges', 'id' => 999]],
        'target_versions' => ['999' => 'v2'],
        'normalized_payload' => ['description' => 'Tampered'],
        'required_permissions' => ['shippings.edit'],
        'proposal_hash' => str_repeat('a', 64),
        'requires_challenge' => true,
        'challenge_phrase_hash' => hash('sha256', 'CONFIRM-TAMPER'),
        'expires_at' => now()->addHours(2),
    ];

    foreach ($immutableCases as $field => $newValue) {
        $lockedCopy = AiMutationProposal::findOrFail($staged->id);
        $lockedCopy->{$field} = $newValue;
        expect(fn () => $lockedCopy->save())->toThrow(LogicException::class);
    }

    // 3. Confirm via HTTP API (non-executable)
    $confirmResp = $this->postJson("/api/ai/mutations/proposals/{$staged->uuid}/confirm", [
        'proposal_hash' => $staged->proposal_hash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Reviewed preview carefully.',
    ]);

    $confirmResp->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'status' => 200,
            'executable' => false,
            'executed' => false,
        ]);

    expect($confirmResp->json('proposal.status'))->toBe(AiMutationProposal::STATUS_CONFIRMED)
        ->and($confirmResp->json('proposal.executable'))->toBeFalse()
        ->and($confirmResp->json('proposal.challenge_phrase_hash'))->toBeNull()
        ->and($confirmResp->json('snackbar.show'))->toBeTrue()
        ->and($confirmResp->json('audit_ref'))->toStartWith('MAUD-');

    // Mutating confirmed proposal or transitioning out of confirmed throws LogicException
    $confirmedModel = AiMutationProposal::findOrFail($staged->id);
    $confirmedModel->normalized_payload = ['tampered' => true];
    expect(fn () => $confirmedModel->save())->toThrow(LogicException::class);

    $confirmedTransition = AiMutationProposal::findOrFail($staged->id);
    $confirmedTransition->status = AiMutationProposal::STATUS_CANCELLED;
    expect(fn () => $confirmedTransition->save())->toThrow(LogicException::class);

    // 4. Execute endpoint ALWAYS returns 403 execution_blocked_stage_4a + logs audit entry
    $execResp = $this->postJson("/api/ai/mutations/proposals/{$staged->uuid}/execute");
    $execResp->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'status' => 403,
            'code' => 'execution_blocked_stage_4a',
            'executable' => false,
            'executed' => false,
        ]);
    expect(AiMutationAuditLog::where('event_type', 'execution_blocked_stage_4a')
        ->where('proposal_uuid', $staged->uuid)
        ->exists())->toBeTrue();

    // 5. Cancel flow on a fresh proposal includes Rule 5 snackbar
    $cancelTarget = $service->proposeAndStage($user, p4aProposalInput(['idempotency_key' => 'idem-cancel-1']));
    $cancelResp = $this->postJson("/api/ai/mutations/proposals/{$cancelTarget->uuid}/cancel", [
        'reason' => 'Operator aborted',
    ]);
    $cancelResp->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'status' => 200,
            'executable' => false,
            'executed' => false,
        ]);
    expect($cancelResp->json('proposal.status'))->toBe(AiMutationProposal::STATUS_CANCELLED)
        ->and($cancelResp->json('snackbar.show'))->toBeTrue();

    // 6. Zero business records modified
    expect(ChargeCategory::count())->toBe($initialCount)
        ->and($baselineCategory->fresh()->name)->toBe('Fuel Baseline');
});

it('rejects tampered hashes (409), expired proposals (409), invalid challenges (422), cross-user access (404), and prohibited operations', function () {
    config()->set('ai_mutations.enabled', true);

    $owner = p4aRoleUser('HighImpactOwner', [
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.delete',
        'charges.edit',
        'charges.delete',
    ]);
    $otherUser = p4aRoleUser('OtherOperator', [
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'charges.edit',
    ]);

    /** @var AiMutationProposalService $service */
    $service = app(AiMutationProposalService::class);
    /** @var AiMutationPermissionGuard $guard */
    $guard = app(AiMutationPermissionGuard::class);

    // 1. Prohibited operations rejected everywhere
    foreach (['hard_delete', 'raw_sql', 'generic_eloquent'] as $badOp) {
        $guardCheck = $guard->canPropose($owner, p4aProposalInput(['operation_type' => $badOp]));
        expect($guardCheck['allowed'])->toBeFalse()
            ->and($guardCheck['code'])->toBe('prohibited_operation_blocked');

        expect(fn () => $service->createDraft($owner, p4aProposalInput(['operation_type' => $badOp])))
            ->toThrow(InvalidArgumentException::class);

        expect(AiMutationAuditLog::where('event_type', 'prohibited_operation_blocked')->exists())->toBeTrue();
    }

    // 2. High-impact bulk proposal requires exact server challenge_phrase + acknowledged: true
    $highImpact = $service->proposeAndStage($owner, p4aProposalInput([
        'risk_level' => AiMutationProposal::RISK_HIGH,
        'is_bulk' => true,
        'target_count' => 12,
        'idempotency_key' => 'idem-high-impact-1',
    ]));

    expect($highImpact->requires_challenge)->toBeTrue()
        ->and($highImpact->challenge_phrase)->toStartWith('CONFIRM-')
        ->and($highImpact->challenge_phrase_hash)->toBe(
            $highImpact->computeBoundChallengeHash(
                $highImpact->challenge_phrase,
                app(AiMutationPermissionGuard::class)->computePermissionFingerprint($owner)
            )
        );

    // Cross-user access on show/confirm/cancel/execute ALWAYS returns 404
    Sanctum::actingAs($otherUser);
    $this->getJson("/api/ai/mutations/proposals/{$highImpact->uuid}")->assertStatus(404);
    $this->postJson("/api/ai/mutations/proposals/{$highImpact->uuid}/confirm", [
        'proposal_hash' => $highImpact->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $highImpact->challenge_phrase,
    ])->assertStatus(404);
    $this->postJson("/api/ai/mutations/proposals/{$highImpact->uuid}/cancel", ['reason' => 'hijack'])->assertStatus(404);
    $this->postJson("/api/ai/mutations/proposals/{$highImpact->uuid}/execute")->assertStatus(404);

    // Owner tests:
    Sanctum::actingAs($owner);

    // Missing/tampered proposal_hash -> 409 + logs hash_mismatch
    $this->postJson("/api/ai/mutations/proposals/{$highImpact->uuid}/confirm", [
        'proposal_hash' => str_repeat('0', 64),
        'acknowledged' => true,
        'challenge_phrase' => $highImpact->challenge_phrase,
    ])
        ->assertStatus(409)
        ->assertJson(['ok' => false, 'code' => 'hash_mismatch']);
    expect(AiMutationAuditLog::where('event_type', 'hash_mismatch')->where('proposal_uuid', $highImpact->uuid)->exists())->toBeTrue();

    // Unchecked acknowledged -> 422 + logs challenge_failed
    $this->postJson("/api/ai/mutations/proposals/{$highImpact->uuid}/confirm", [
        'proposal_hash' => $highImpact->proposal_hash,
        'acknowledged' => false,
        'challenge_phrase' => $highImpact->challenge_phrase,
    ])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'challenge_failed']);

    // Missing / wrong challenge_phrase -> 422 + logs challenge_failed
    $this->postJson("/api/ai/mutations/proposals/{$highImpact->uuid}/confirm", [
        'proposal_hash' => $highImpact->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => 'CONFIRM-WRONG1',
    ])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'challenge_failed']);
    expect(AiMutationAuditLog::where('event_type', 'challenge_failed')->where('proposal_uuid', $highImpact->uuid)->count())->toBe(2);

    // Valid challenge_phrase + acknowledged + proposal_hash -> 200 confirmed (and challenge_phrase scrubbed to null)
    $this->postJson("/api/ai/mutations/proposals/{$highImpact->uuid}/confirm", [
        'proposal_hash' => $highImpact->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $highImpact->challenge_phrase,
    ])
        ->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'executable' => false,
            'executed' => false,
        ]);
    expect($highImpact->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFIRMED)
        ->and($highImpact->fresh()->challenge_phrase)->toBeNull();

    // 3. Expired proposal -> 409 + status transitions to expired + logs confirmation_expired
    $expiring = $service->proposeAndStage($owner, p4aProposalInput([
        'idempotency_key' => 'idem-expire-1',
    ]));
    DB::table('ai_mutation_proposals')
        ->where('id', $expiring->id)
        ->update(['expires_at' => now()->subMinutes(5)]);

    $this->postJson("/api/ai/mutations/proposals/{$expiring->uuid}/confirm", [
        'proposal_hash' => $expiring->proposal_hash,
        'acknowledged' => true,
    ])
        ->assertStatus(409)
        ->assertJson(['ok' => false, 'code' => 'proposal_expired']);

    expect($expiring->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED)
        ->and(AiMutationAuditLog::where('event_type', 'confirmation_expired')->where('proposal_uuid', $expiring->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// F) Append-only audit, deep redaction, hash chain, retention, & read-only routes
// ─────────────────────────────────────────────────────────────────────────────

it('enforces append-only audit logs, deep secret/PII redaction, 7-year retention, valid hash chain, and zero write audit routes', function () {
    $actor = p4aRoleUser('AuditActor', ['ai.mutations.propose']);
    $auditor = p4aRoleUser('AuditViewer', ['ai.mutations.view_audit']);

    /** @var AiMutationAuditService $auditService */
    $auditService = app(AiMutationAuditService::class);

    $log1 = $auditService->record('proposal_draft_created', $actor, [
        'module_key' => 'charges',
        'action_name' => 'update_charge_note',
        'permission_granted' => true,
        'permissions_checked' => ['ai.mutations.propose'],
        'before_snapshot' => [
            'api_token' => 'sk-live-1234567890abcdef',
            'email' => 'secret@villamar.test',
            'phone' => '+212 612-345678',
            'avatar' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJ',
            'note' => 'Contact alice@villamar.test or 0612345678 with Bearer my-jwt-token-xyz',
        ],
        'after_snapshot' => [
            'file_path' => 'C:\\xampp\\htdocs\\main_project\\storage\\app\\private\\ai_attachments\\1\\doc.pdf',
            'rel_path' => 'storage/app/private/ai_attachments/1/sheet.xlsx',
            'jwt' => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.signature123456',
        ],
        'result_summary' => [
            'ok' => true,
            'rows' => [['password' => 'topsecret', 'email' => 'leak@villamar.test']],
            'extra_path' => 'storage/app/private/ai_attachments/9/secret.png',
        ],
        'error_message' => 'Failed at C:\\xampp\\htdocs\\main_project\\storage\\app\\private\\ai_attachments\\1\\doc.pdf for alice@villamar.test Bearer tok_123456789 data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD',
    ]);

    $log2 = $auditService->record('execution_blocked_stage_4a', $auditor, [
        'module_key' => 'charges',
        'action_name' => 'update_charge_note',
        'permission_granted' => false,
        'result_status' => 'blocked',
        'error_message' => 'Blocked in Stage 4A.',
    ]);

    // 1. Append-only: update() and delete() throw LogicException
    expect(fn () => $log1->update(['error_message' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => $log1->delete())->toThrow(LogicException::class);

    // 2. Deep redaction checks
    $serialized = json_encode([
        'before' => $log1->before_snapshot,
        'after' => $log1->after_snapshot,
        'summary' => $log1->result_summary,
        'error' => $log1->error_message,
    ]);

    expect($serialized)->not->toContain('sk-live-1234567890abcdef')
        ->and($serialized)->not->toContain('alice@villamar.test')
        ->and($serialized)->not->toContain('secret@villamar.test')
        ->and($serialized)->not->toContain('leak@villamar.test')
        ->and($serialized)->not->toContain('+212 612-345678')
        ->and($serialized)->not->toContain('0612345678')
        ->and($serialized)->not->toContain('my-jwt-token-xyz')
        ->and($serialized)->not->toContain('eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9')
        ->and($serialized)->not->toContain('iVBORw0KGgoAAAANSUhEUg')
        ->and($serialized)->not->toContain('/9j/4AAQSkZJRgABAQ')
        ->and($serialized)->not->toContain('main_project')
        ->and($serialized)->not->toContain('storage/app/private/ai_attachments')
        ->and($serialized)->not->toContain('topsecret')
        ->and($log1->before_snapshot['api_token'])->toBe('[REDACTED]')
        ->and($log1->before_snapshot['email'])->toBe('[REDACTED]')
        ->and($log1->before_snapshot['phone'])->toBe('[REDACTED]');

    // 3. Retention >= 7 years ahead & valid hash chain
    $minRetention = Carbon::parse($log1->created_at)->addYears(7);
    expect(Carbon::parse($log1->retention_until)->greaterThanOrEqualTo($minRetention))->toBeTrue()
        ->and($log2->prev_hash)->toBe($log1->entry_hash);

    $chain = $auditService->verifyHashChain();
    expect($chain['ok'])->toBeTrue()
        ->and($chain['checked'])->toBe(2)
        ->and($chain['errors'])->toBe([]);

    // 4. Zero PUT/PATCH/DELETE routes exist on /api/ai/mutations/audit
    $auditRoutes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/ai/mutations/audit'))
        ->values();
    expect($auditRoutes)->toHaveCount(1);
    $methods = $auditRoutes->first()->methods();
    expect($methods)->not->toContain('PUT', 'PATCH', 'DELETE', 'POST');

    // Actor without view_audit sees only own entries; auditor with view_audit sees all
    Sanctum::actingAs($actor);
    $actorAuditResp = $this->getJson('/api/ai/mutations/audit')->assertStatus(200);
    expect($actorAuditResp->json('can_view_all'))->toBeFalse()
        ->and(collect($actorAuditResp->json('logs'))->pluck('actor_user_id')->unique()->all())->toBe([$actor->id]);

    Sanctum::actingAs($auditor);
    $auditorResp = $this->getJson('/api/ai/mutations/audit')->assertStatus(200);
    expect($auditorResp->json('can_view_all'))->toBeTrue()
        ->and(count($auditorResp->json('logs')))->toBe(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// Read-only Registry Guarantee
// ─────────────────────────────────────────────────────────────────────────────

it('guarantees AiToolRegistry still contains the exact 10 read-only tools and zero mutation tools', function () {
    /** @var AiToolRegistry $registry */
    $registry = app(AiToolRegistry::class);
    $tools = $registry->all();

    $expectedReadOnlyTools = [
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
    ];

    expect($tools)->toHaveCount(13)
        ->and(array_keys($tools))->toEqualCanonicalizing($expectedReadOnlyTools);

    foreach ($tools as $tool) {
        expect($tool->isReadOnly())->toBeTrue();
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// H) Phase 3 residual-risk regressions
// ─────────────────────────────────────────────────────────────────────────────

it('blocks malformed zip, >500 entries zip, path-traversal zip, external workbook rels, bounds PDF FlateDecode bomb, and enforces 404 on unauthorized/expired attachments', function () {
    $userA = p4aRoleUser('Phase3RegressionA', ['ai_prompt.view']);
    $userB = p4aRoleUser('Phase3RegressionB', ['ai_prompt.view']);
    Sanctum::actingAs($userA);

    // 1. Malformed/corrupted ZIP .xlsx -> 422
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('corrupt.xlsx', 'NOT_A_VALID_ZIP_ARCHIVE_BYTES_12345'),
    ])->assertStatus(422);

    // 2. ZIP > 500 entries .xlsx -> 422
    $manyEntries = [
        '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>',
    ];
    for ($i = 0; $i < 505; $i++) {
        $manyEntries["xl/worksheets/extra_{$i}.xml"] = '<x/>';
    }
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('many_entries.xlsx', p4aBuildZipBytes($manyEntries)),
    ])->assertStatus(422);

    // 3. Path-traversal ../evil.xml ZIP entry -> 422
    $traversalBytes = p4aBuildZipBytes([
        '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>',
        '../evil.xml' => '<evil>pwn</evil>',
    ]);
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('traversal.xlsx', $traversalBytes),
    ])->assertStatus(422);

    // 4. External workbook relationship (TargetMode="External" in xl/_rels/workbook.xml.rels) -> 422
    $externalRelsBytes = p4aBuildZipBytes([
        '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>',
        'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/externalLink" Target="https://evil.example/exfil.xlsx" TargetMode="External"/></Relationships>',
    ]);
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('external_rel.xlsx', $externalRelsBytes),
    ])->assertStatus(422);

    // Zero DB records and zero leftover files from all rejected .xlsx uploads
    expect(AiAttachment::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('ai_attachments'))->toBe([]);

    // 5. PDF FlateDecode stream decompression bomb (> 2MB uncompressed stream) bounded cleanly without OOM
    $hugeStream = gzcompress('BT (' . str_repeat('A', 3 * 1024 * 1024) . ') Tj ET', 9);
    $bombPdf = "%PDF-1.4\n"
        . "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
        . "2 0 obj << /Type /Pages /Count 1 /Kids [3 0 R] >> endobj\n"
        . "3 0 obj << /Type /Page /Parent 2 0 R /Contents 4 0 R >> endobj\n"
        . "4 0 obj << /Length " . strlen($hugeStream) . " /Filter /FlateDecode >>\n"
        . "stream\n" . $hugeStream . "\nendstream\nendobj\n"
        . "%%EOF\n";

    /** @var AiFileIngestService $ingest */
    $ingest = app(AiFileIngestService::class);
    $refMethod = new ReflectionMethod(AiFileIngestService::class, 'extractPdfTextPurePhp');
    $refMethod->setAccessible(true);

    $memBefore = memory_get_usage(true);
    $extracted = $refMethod->invoke($ingest, $bombPdf);
    $memDelta = memory_get_usage(true) - $memBefore;

    // gzuncompress(..., MAX_PDF_STREAM_UNCOMPRESSED_BYTES) refuses >2MB expansion cleanly without OOM
    expect(is_string($extracted))->toBeTrue()
        ->and(strlen($extracted))->toBeLessThanOrEqual(AiFileIngestService::MAX_PDF_STREAM_UNCOMPRESSED_BYTES)
        ->and($memDelta)->toBeLessThan(8 * 1024 * 1024);

    // Uploading the same PDF through the endpoint completes cleanly without OOM
    $pdfUpload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('bomb_stream.pdf', $bombPdf),
    ]);
    expect(in_array($pdfUpload->status(), [201, 422], true))->toBeTrue();

    // 6. Unauthorized & expired attachment access -> 404
    $validUpload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('private_notes.txt', 'Confidential ERP record'),
    ])->assertStatus(201);
    $uuid = (string) $validUpload->json('attachment.uuid');

    // Cross-user access -> 404
    Sanctum::actingAs($userB);
    $this->getJson("/api/ai/attachments/{$uuid}")->assertStatus(404);
    $this->get("/api/ai/attachments/{$uuid}/preview")->assertStatus(404);
    $this->get("/api/ai/attachments/{$uuid}/download")->assertStatus(404);
    $this->deleteJson("/api/ai/attachments/{$uuid}")->assertStatus(404);

    // Owner expired access -> 404
    Sanctum::actingAs($userA);
    AiAttachment::where('uuid', $uuid)->update(['expires_at' => now()->subMinute()]);
    $this->getJson("/api/ai/attachments/{$uuid}")->assertStatus(404);
    $this->get("/api/ai/attachments/{$uuid}/preview")->assertStatus(404);
    $this->get("/api/ai/attachments/{$uuid}/download")->assertStatus(404);
    $this->deleteJson("/api/ai/attachments/{$uuid}")->assertStatus(404);
    $this->postJson('/api/ai/chat', [
        'message' => 'Read expired file',
        'attachment_uuids' => [$uuid],
    ])->assertStatus(404);
});
