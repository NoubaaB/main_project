<?php

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiMutationProposalJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\AiToolCall;
use App\Models\AiTrigger;
use App\Models\AiTriggerLog;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Section;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\AiTriggerEvaluatorService;
use App\Services\Ai\UnslothClient;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationExecutionService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Mutations\SparePartsMutationCatalog;
use App\Services\Ai\Mutations\SparePartsProposalBuilder;
use App\Services\SpareParts\SparePartsDomainService;
use App\Services\WarehouseCacheService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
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
    Carbon::setTestNow();
});

/**
 * @param array<int, string> $permissions
 */
function p4bRoleUser(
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
 * @return array<int, string>
 */
function p4bFullOperatorPermissions(): array
{
    return [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.view_audit',
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
        'spare_parts.stock_in',
        'spare_parts.stock_out',
    ];
}

/**
 * @return array{
 *   category: SparePartCategory,
 *   supplier: Supplier,
 *   spareWarehouse: Warehouse,
 *   companyWarehouse: Warehouse,
 *   thirdPartyWarehouse: Warehouse,
 *   section: Section,
 *   workforce: Workforce
 * }
 */
function p4bSeedDependencies(): array
{
    $category = SparePartCategory::create([
        'name_fr' => 'Roulements & Filtration ' . Str::random(4),
        'name_en' => 'Bearings & Filtration',
        'name_es' => 'Rodamientos y Filtracion',
        'code' => 'CAT-' . Str::upper(Str::random(5)),
    ]);

    $supplier = Supplier::create([
        'name' => 'SKF Maroc ' . Str::random(5),
        'payment_delay_days' => 30,
    ]);

    $spareWarehouse = Warehouse::create([
        'name' => 'Magasin Technique ' . Str::random(4),
        'stock_type' => 'spare_parts',
    ]);

    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Froide Société ' . Str::random(4),
        'stock_type' => 'company',
    ]);

    $thirdPartyWarehouse = Warehouse::create([
        'name' => 'Chambre Froide Prestation ' . Str::random(4),
        'stock_type' => 'third_party',
    ]);

    $section = Section::create([
        'name' => 'Maintenance Compresseurs ' . Str::random(4),
        'daily_price' => 250,
    ]);

    $workforce = Workforce::create([
        'full_name' => 'Karim Technicien',
        'matricule' => 'TEC-' . rand(1000, 9999),
        'status' => 'active',
    ]);

    return compact(
        'category',
        'supplier',
        'spareWarehouse',
        'companyWarehouse',
        'thirdPartyWarehouse',
        'section',
        'workforce'
    );
}

/**
 * Helper to stage, confirm, and optionally execute a Spare Parts proposal via HTTP endpoints.
 *
 * @param array<string, mixed> $proposeBody
 * @return array{propose: \Illuminate\Testing\TestResponse, confirm: \Illuminate\Testing\TestResponse, execute: ?\Illuminate\Testing\TestResponse, proposal: AiMutationProposal}
 */
function p4bProposeConfirmExecute(
    $testCase,
    array $proposeBody,
    bool $execute = true,
    bool $async = false
): array {
    $proposeRes = $testCase->postJson('/api/ai/mutations/spare-parts/proposals', $proposeBody);
    $proposeRes->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $hash = (string) $proposeRes->json('proposal.proposal_hash');
    $requiresChallenge = (bool) $proposeRes->json('proposal.requires_challenge');
    $challengePhrase = $proposeRes->json('proposal.challenge_phrase');

    $confirmBody = [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Verified Spare Parts operation',
    ];
    if ($requiresChallenge) {
        $confirmBody['challenge_phrase'] = $challengePhrase;
    }

    $confirmRes = $testCase->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", $confirmBody);
    $confirmRes->assertStatus(200);

    $executeRes = null;
    if ($execute) {
        $executeRes = $testCase->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
            'proposal_hash' => $hash,
            'async' => $async,
        ]);
    }

    $proposal = AiMutationProposal::where('uuid', $uuid)->firstOrFail();

    return [
        'propose' => $proposeRes,
        'confirm' => $confirmRes,
        'execute' => $executeRes,
        'proposal' => $proposal,
    ];
}

/**
 * Standard Unsloth Studio /v1/models + /api/inference/status discovery pair.
 *
 * @return array<int, GuzzleResponse>
 */
function p4bUnslothDiscoveryResponses(
    bool $supportsTools = true,
    string $modelId = 'lmstudio-community/Qwen3.8-27B-GGUF'
): array {
    return [
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => $modelId,
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
            ]],
        ])),
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => $modelId,
            'model_identifier' => $modelId,
            'loaded' => [$modelId],
            'supports_tools' => $supportsTools,
            'is_vision' => false,
            'supports_reasoning' => false,
            'context_length' => 124672,
            'max_context_length' => 262144,
            'parallel_slots' => 4,
        ])),
    ];
}

/**
 * @param array<int, GuzzleResponse> $responses
 */
function p4bBindMockLm(array $responses): UnslothClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $guzzle = new GuzzleClient(['handler' => $stack, 'http_errors' => false]);

    $lm = new UnslothClient(
        $guzzle,
        'http://192.168.1.160:8888',
        'http://192.168.1.160:8888/v1',
        'lmstudio-community/Qwen3.8-27B-GGUF',
        60
    );

    app()->instance(UnslothClient::class, $lm);
    app()->forgetInstance(\App\Services\Ai\Agent\AiAgentOrchestrator::class);

    return $lm;
}

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 1: Legacy CRUD path bypass prevention (HTTP 410 + zero writes)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 1: permanently blocks legacy CRUD execute endpoint, AiCrudExecutorService::executeAction(), and chat auto_execute action-json with HTTP 410 and zero writes', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $chargeCat = ChargeCategory::create(['name' => 'Electricite']);
    $part = SparePart::create([
        'name' => 'Courroie SPZ-1250',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 15,
        'min_stock' => 3,
        'unit_price' => 90,
    ]);

    $user = p4bRoleUser('LegacyBypassTester', array_merge(p4bFullOperatorPermissions(), [
        'charges.create',
        'charges.edit',
        'spare_parts.delete',
    ]), isSuperAdmin: true);
    Sanctum::actingAs($user);

    // 1a. POST /api/ai/actions/execute -> 410 + legacy_crud_blocked audit
    $execEndpointRes = $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'operation' => 'insert',
            'table' => 'spare_parts',
            'records' => [['name' => 'Legacy Bypass Part', 'unit_price' => 100]],
        ],
    ]);
    $execEndpointRes->assertStatus(410)
        ->assertJson([
            'ok' => false,
            'executed' => false,
            'status' => 410,
            'code' => 'legacy_crud_retired',
            'legacy_retired' => true,
        ]);

    expect(AiMutationAuditLog::where('event_type', 'legacy_crud_blocked')->count())->toBe(1)
        ->and(SparePart::count())->toBe(1);

    // 1b. Direct AiCrudExecutorService::executeAction() -> 410
    /** @var AiCrudExecutorService $legacyService */
    $legacyService = app(AiCrudExecutorService::class);
    $svcResult = $legacyService->executeAction($user, [
        'operation' => 'insert',
        'table' => 'charges',
        'records' => [['charge_category_id' => $chargeCat->id, 'total_price' => 500, 'date' => '2026-12-17']],
    ]);

    expect($svcResult['ok'])->toBeFalse()
        ->and($svcResult['executed'])->toBeFalse()
        ->and($svcResult['status'])->toBe(410)
        ->and($svcResult['code'])->toBe('legacy_crud_retired')
        ->and($svcResult['legacy_retired'])->toBeTrue()
        ->and(Charge::count())->toBe(0);

    // 1c. /api/ai/chat with auto_execute: true & legacy action-json -> zero DB writes
    $actionJson = json_encode([
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'records' => [[
            'spare_part_id' => $part->id,
            'type' => 'stock_out',
            'quantity' => 5,
            'reason' => 'Legacy chat bypass attempt',
        ]],
    ]);

    p4bBindMockLm(array_merge(p4bUnslothDiscoveryResponses(supportsTools: false), [
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => "Legacy payload:\n```action-json\n{$actionJson}\n```",
                ],
            ]],
        ])),
    ]));

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Sortie 5 pieces courroie',
        'auto_execute' => true,
    ])->assertOk();

    expect(SparePartMovement::count())->toBe(0)
        ->and((float) $part->fresh()->current_stock)->toBe(15.0)
        ->and(Charge::count())->toBe(0)
        ->and(SparePart::count())->toBe(1)
        ->and($chatRes->json('action_payload.executed'))->toBeFalse()
        ->and($chatRes->json('action_payload.legacy_retired'))->toBeTrue()
        ->and($chatRes->json('action_payload.code'))->toBe('legacy_crud_retired');
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 2: Proposal ownership (404) & tampering (409 + verifyIntegrity)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 2: enforces cross-user 404 ownership isolation and rejects proposal_hash / DB payload tampering with 409', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $owner = p4bRoleUser('OwnerUser', p4bFullOperatorPermissions());
    $other = p4bRoleUser('OtherUser', p4bFullOperatorPermissions());

    Sanctum::actingAs($owner);
    $proposeRes = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'Vanne Isolante DN50',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 4,
            'unit_price' => 300,
        ],
    ])->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $validHash = (string) $proposeRes->json('proposal.proposal_hash');

    // Cross-user show / confirm / execute / cancel -> 404
    Sanctum::actingAs($other);
    $this->getJson("/api/ai/mutations/proposals/{$uuid}")->assertStatus(404);
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $validHash,
        'acknowledged' => true,
    ])->assertStatus(404);
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
        'proposal_hash' => $validHash,
    ])->assertStatus(404);
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/cancel", [
        'reason' => 'Hijack attempt',
    ])->assertStatus(404);

    // Owner confirms properly
    Sanctum::actingAs($owner);
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $validHash,
        'acknowledged' => true,
    ])->assertStatus(200);

    // Bad proposal_hash on execute -> 409 + hash_mismatch audit
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
        'proposal_hash' => str_repeat('0', 64),
    ])->assertStatus(409)
        ->assertJson([
            'ok' => false,
            'status' => 409,
            'code' => 'hash_mismatch',
            'executed' => false,
        ]);

    expect(SparePart::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'hash_mismatch')->where('proposal_uuid', $uuid)->exists())->toBeTrue();

    // Tampered DB normalized_payload fails verifyIntegrity() and execute -> 409
    DB::table('ai_mutation_proposals')
        ->where('uuid', $uuid)
        ->update([
            'normalized_payload' => json_encode(['attributes' => ['name' => 'Tampered SKU', 'current_stock' => 9999]]),
        ]);

    $tamperedProposal = AiMutationProposal::where('uuid', $uuid)->firstOrFail();
    expect($tamperedProposal->verifyIntegrity())->toBeFalse();

    $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
        'proposal_hash' => $validHash,
    ])->assertStatus(409)
        ->assertJson([
            'ok' => false,
            'status' => 409,
            'code' => 'hash_mismatch',
            'executed' => false,
        ]);

    expect(SparePart::count())->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 3 & 4: Permission denials, mid-flight revocation, zero SuperAdmin bypass
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 3: denies missing ai.mutations.* and module permissions across propose/confirm/execute and catches revocation between confirm and execute', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $part = SparePart::create([
        'name' => 'Joint Mecanique 32mm',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 20,
        'min_stock' => 5,
        'unit_price' => 100,
    ]);

    // Missing ai.mutations.propose
    $noPropose = p4bRoleUser('NoPropose', ['ai_prompt.view', 'spare_parts.view', 'spare_parts.create']);
    Sanctum::actingAs($noPropose);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'Blocked SKU'],
    ])->assertStatus(403);

    // Missing ai.mutations.bulk
    $noBulk = p4bRoleUser('NoBulk', ['ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'spare_parts.view', 'spare_parts.create']);
    Sanctum::actingAs($noBulk);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => ['items' => [['name' => 'Bulk A'], ['name' => 'Bulk B']]],
    ])->assertStatus(403);

    // Missing ai.mutations.high_impact
    $noHighImpact = p4bRoleUser('NoHighImpact', ['ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'spare_parts.view', 'spare_parts.edit']);
    Sanctum::actingAs($noHighImpact);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 25, 'reason' => 'Count'],
    ])->assertStatus(403);

    // Missing module-specific permissions (create, edit, stock_in, stock_out)
    $viewOnly = p4bRoleUser('ViewerMut', ['ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact', 'spare_parts.view']);
    Sanctum::actingAs($viewOnly);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'No Create Perm'],
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'update_spare_part',
        'payload' => ['spare_part_id' => $part->id, 'changes' => ['bin_location' => 'B1']],
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 5],
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 5],
    ])->assertStatus(403);

    // Missing ai.mutations.execute on confirm
    $proposerOnly = p4bRoleUser('ProposerOnly', ['ai_prompt.view', 'ai.mutations.propose', 'spare_parts.view', 'spare_parts.stock_in']);
    Sanctum::actingAs($proposerOnly);
    $staged = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 5],
    ])->assertStatus(201);

    $this->postJson('/api/ai/mutations/proposals/' . $staged->json('proposal.uuid') . '/confirm', [
        'proposal_hash' => $staged->json('proposal.proposal_hash'),
        'acknowledged' => true,
    ])->assertStatus(403)
        ->assertJsonPath('code', 'missing_permissions');

    expect(AiMutationAuditLog::where('event_type', 'confirmation_denied')->where('proposal_uuid', $staged->json('proposal.uuid'))->exists())->toBeTrue();

    // Role permission revoked BETWEEN confirm and execute -> 403 execution_denied
    $revokableUser = p4bRoleUser('RevokableOperator', p4bFullOperatorPermissions());
    Sanctum::actingAs($revokableUser);
    $confirmed = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 3, 'reason' => 'Maintenance'],
    ], execute: false);

    // Revoke spare_parts.stock_out (and test ai.mutations.execute revocation too)
    $revokableUser->role->update([
        'permissions' => array_values(array_diff(p4bFullOperatorPermissions(), ['spare_parts.stock_out'])),
    ]);

    $execRes = $this->postJson("/api/ai/mutations/proposals/{$confirmed['proposal']->uuid}/execute", [
        'proposal_hash' => $confirmed['proposal']->proposal_hash,
    ]);
    $execRes->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'status' => 403,
            'code' => 'execution_denied',
            'executed' => false,
        ]);

    expect((float) $part->fresh()->current_stock)->toBe(20.0)
        ->and($confirmed['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFIRMED)
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $confirmed['proposal']->uuid)->exists())->toBeTrue();
});

it('Scenario 4: enforces zero Admin / Super Admin / ai_prompt.view / wildcard bypass across propose, confirm, execute, and AiProposalToolRegistry::getAuthorizedTools()', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $part = SparePart::create([
        'name' => 'Sonde Temperature PT100',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'min_stock' => 2,
        'unit_price' => 200,
    ]);

    $superAdmin = p4bRoleUser('Super Admin', [
        'ai_prompt.view',
        'ai.mutations.manage',
        'ai.manage',
        'spare_parts.manage',
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
        'spare_parts.stock_in',
        'spare_parts.stock_out',
    ], isSuperAdmin: true, uniqueSuffix: false);

    /** @var AiProposalToolRegistry $proposalRegistry */
    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect($proposalRegistry->canExposeTools($superAdmin))->toBeFalse()
        ->and($proposalRegistry->getAuthorizedTools($superAdmin))->toBe([])
        ->and($proposalRegistry->getOpenAiToolDefinitions($superAdmin))->toBe([]);

    Sanctum::actingAs($superAdmin);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'SuperAdmin Bypass Part'],
    ])->assertStatus(403);

    // Even if a proposal row existed under superAdmin, confirm and execute must deny via guard
    /** @var AiMutationPermissionGuard $guard */
    $guard = app(AiMutationPermissionGuard::class);
    $dummy = new AiMutationProposal([
        'uuid' => (string) Str::uuid(),
        'user_id' => $superAdmin->id,
        'module_key' => 'spare_parts',
        'action_name' => 'stock_in',
        'operation_type' => 'create',
        'domain_service' => SparePartsDomainService::class,
        'risk_level' => AiMutationProposal::RISK_MEDIUM,
        'status' => AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
        'executable' => true,
        'target_count' => 1,
        'normalized_payload' => ['spare_part_id' => $part->id, 'movement' => ['quantity' => 2]],
        'required_permissions' => ['spare_parts.view', 'spare_parts.stock_in'],
        'expires_at' => now()->addMinutes(10),
    ]);
    $dummy->proposal_hash = $dummy->computeCanonicalHash();
    $dummy->save();

    $this->postJson("/api/ai/mutations/proposals/{$dummy->uuid}/confirm", [
        'proposal_hash' => $dummy->proposal_hash,
        'acknowledged' => true,
    ])->assertStatus(403);

    $canExec = $guard->canExecute($superAdmin, $dummy);
    expect($canExec['allowed'])->toBeFalse()
        ->and($canExec['status'])->toBe(403)
        ->and($canExec['code'])->toBe('execution_denied');
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 5: Kill switch (default false, blocks propose/confirm/execute/job start & mid-chunk)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 5: enforces global kill switch across proposal creation, pending confirmation, confirmed execution, queued job start, and mid-chunk execution', function () {
    // Default config is false for both enabled and execution_allowed
    expect(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse();

    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('KillSwitchFull', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 5a. Default false blocks proposal creation -> 423 + kill_switch_blocked
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'Blocked Kill Switch Part', 'spare_part_category_id' => $deps['category']->id],
    ])->assertStatus(423)->assertJsonPath('code', 'kill_switch_blocked');

    // 5b. Stage while enabled, flip OFF -> blocks pending confirmation -> 423
    config()->set('ai_mutations.enabled', true);
    $staged = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'Pending Confirm KS Part', 'spare_part_category_id' => $deps['category']->id],
    ])->assertStatus(201);
    $uuid1 = (string) $staged->json('proposal.uuid');
    $hash1 = (string) $staged->json('proposal.proposal_hash');

    config()->set('ai_mutations.enabled', false);
    $this->postJson("/api/ai/mutations/proposals/{$uuid1}/confirm", [
        'proposal_hash' => $hash1,
        'acknowledged' => true,
    ])->assertStatus(423)->assertJsonPath('code', 'kill_switch_blocked');

    // 5c. Confirm while enabled, flip OFF -> blocks confirmed execution -> 423
    config()->set('ai_mutations.enabled', true);
    $this->postJson("/api/ai/mutations/proposals/{$uuid1}/confirm", [
        'proposal_hash' => $hash1,
        'acknowledged' => true,
    ])->assertStatus(200);

    config()->set('ai_mutations.enabled', false);
    $this->postJson("/api/ai/mutations/proposals/{$uuid1}/execute", [
        'proposal_hash' => $hash1,
    ])->assertStatus(423)->assertJsonPath('code', 'kill_switch_blocked');
    expect(SparePart::count())->toBe(0);

    // 5d. Blocks queued job start
    config()->set('ai_mutations.enabled', true);
    Queue::fake();
    $bulkRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'KS Job Part 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'KS Job Part 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $bulkRes['execute']->assertStatus(202);
    $queuedProp = $bulkRes['proposal']->fresh();
    expect($queuedProp->status)->toBe(AiMutationProposal::STATUS_QUEUED);

    config()->set('ai_mutations.enabled', false);
    (new ExecuteAiMutationProposalJob((int) $queuedProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(0);

    // 5e. Blocks mid-chunk execution and rolls back chunk 1
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.bulk_chunk_size', 2);

    $midChunkRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'MidChunk Part 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'MidChunk Part 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'MidChunk Part 3', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'MidChunk Part 4', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $midChunkRes['execute']->assertStatus(202);
    $midProp = $midChunkRes['proposal']->fresh();

    $createdInTx = 0;
    SparePart::creating(function () use (&$createdInTx): void {
        $createdInTx++;
        if ($createdInTx === 2) {
            // Flip kill switch OFF at end of chunk 1 so chunk 2 trips assertChunkExecutionGuards
            config()->set('ai_mutations.enabled', false);
        }
    });

    (new ExecuteAiMutationProposalJob((int) $midProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($midProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'kill_switch_blocked')->count())->toBeGreaterThanOrEqual(5);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 6 & 7: Explicit confirmation, challenge, TTL expiry (10m single / 30m bulk)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 6 & 7: requires explicit acknowledgment + challenge for high-impact/bulk, blocks unconfirmed execute, and enforces 10m single / 30m bulk TTL expiry', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $part = SparePart::create([
        'name' => 'Electrovanne Danfoss',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 20,
        'min_stock' => 10,
        'unit_price' => 600,
    ]);

    $user = p4bRoleUser('ConfirmTtlUser', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    // Executing unconfirmed returns 409
    $lowStockOut = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 12, 'reason' => 'Triggers low stock -> high impact'],
    ])->assertStatus(201);

    $uuid = (string) $lowStockOut->json('proposal.uuid');
    $hash = (string) $lowStockOut->json('proposal.proposal_hash');
    $challenge = (string) $lowStockOut->json('proposal.challenge_phrase');

    expect($lowStockOut->json('proposal.risk_level'))->toBe('high')
        ->and($lowStockOut->json('proposal.requires_challenge'))->toBeTrue()
        ->and($challenge)->toStartWith('CONFIRM-');

    $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", ['proposal_hash' => $hash])
        ->assertStatus(409)
        ->assertJsonPath('code', 'invalid_status');

    // Missing acknowledged -> 422 challenge_failed
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $hash,
        'acknowledged' => false,
        'challenge_phrase' => $challenge,
    ])->assertStatus(422)->assertJsonPath('code', 'challenge_failed');

    // Wrong challenge -> 422 challenge_failed
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'challenge_phrase' => 'CONFIRM-WRONG1',
    ])->assertStatus(422)->assertJsonPath('code', 'challenge_failed');

    // Correct confirm works
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'challenge_phrase' => $challenge,
    ])->assertStatus(200)->assertJsonPath('executable', true);

    // Check TTLs: 10m single vs 30m bulk
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));
    $singlePropRes = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 5],
    ])->assertStatus(201);
    $bulkPropRes = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => ['items' => [['name' => 'TTL Bulk A'], ['name' => 'TTL Bulk B']]],
    ])->assertStatus(201);

    $singleProp = AiMutationProposal::where('uuid', $singlePropRes->json('proposal.uuid'))->firstOrFail();
    $bulkProp = AiMutationProposal::where('uuid', $bulkPropRes->json('proposal.uuid'))->firstOrFail();

    expect($singleProp->expires_at->equalTo(Carbon::parse('2026-12-17 10:10:00', 'UTC')))->toBeTrue()
        ->and($bulkProp->expires_at->equalTo(Carbon::parse('2026-12-17 10:30:00', 'UTC')))->toBeTrue();

    // Travel +11 min: single expires BEFORE confirm -> 409 proposal_expired; bulk still valid!
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:11:00', 'UTC'));
    $this->postJson("/api/ai/mutations/proposals/{$singleProp->uuid}/confirm", [
        'proposal_hash' => $singleProp->proposal_hash,
        'acknowledged' => true,
    ])->assertStatus(409)->assertJsonPath('code', 'proposal_expired');
    expect($singleProp->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED);

    // Bulk is still confirmable at +11m
    $this->postJson("/api/ai/mutations/proposals/{$bulkProp->uuid}/confirm", [
        'proposal_hash' => $bulkProp->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $bulkPropRes->json('proposal.challenge_phrase'),
    ])->assertStatus(200);

    // Travel +31m: confirmed bulk expires BETWEEN confirm and execute -> 409 execution_expired
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:31:00', 'UTC'));
    $this->postJson("/api/ai/mutations/proposals/{$bulkProp->uuid}/execute", [
        'proposal_hash' => $bulkProp->proposal_hash,
    ])->assertStatus(409)->assertJsonPath('code', 'execution_expired');

    expect(AiMutationAuditLog::where('event_type', 'execution_expired')->where('proposal_uuid', $bulkProp->uuid)->exists())->toBeTrue()
        ->and(SparePart::count())->toBe(1);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 8: Stale record concurrency (409 conflict on SparePart & SparePartMovement)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 8: detects stale SparePart stock, catalog field, and SparePartMovement concurrency conflicts with 409 and status=conflict', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('ConcurrencyUser', p4bFullOperatorPermissions());
    /** @var SparePartsDomainService $domain */
    $domain = app(SparePartsDomainService::class);

    $part = SparePart::create([
        'name' => 'Compresseur Bitzer',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'bin_location' => 'R1-A1',
        'current_stock' => 10,
        'min_stock' => 2,
        'unit_price' => 1000,
    ]);
    $mvtRes = $domain->recordStockIn($part, ['quantity' => 5, 'reason' => 'Initial receipt'], $user);
    $part = $part->fresh();
    $movement = $mvtRes['movement']->fresh();

    Sanctum::actingAs($user);

    // 8a. Stock modified between confirm and execute
    $p1 = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 3],
    ], execute: false);

    $domain->recordStockIn($part->fresh(), ['quantity' => 2, 'reason' => 'Concurrent stock in'], $user);

    $this->postJson("/api/ai/mutations/proposals/{$p1['proposal']->uuid}/execute", [
        'proposal_hash' => $p1['proposal']->proposal_hash,
    ])->assertStatus(409)->assertJsonPath('code', 'spare_part_version_conflict');

    expect($p1['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFLICT)
        ->and((float) $part->fresh()->current_stock)->toBe(17.0);

    // 8b. Catalog field modified between confirm and execute
    $p2 = p4bProposeConfirmExecute($this, [
        'action_name' => 'update_spare_part',
        'payload' => ['spare_part_id' => $part->id, 'changes' => ['bin_location' => 'R9-Z9']],
    ], execute: false);

    $domain->updatePart($part->fresh(), ['bin_location' => 'R2-B2'], $user);

    $this->postJson("/api/ai/mutations/proposals/{$p2['proposal']->uuid}/execute", [
        'proposal_hash' => $p2['proposal']->proposal_hash,
    ])->assertStatus(409)->assertJsonPath('code', 'spare_part_version_conflict');

    expect($p2['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFLICT)
        ->and($part->fresh()->bin_location)->toBe('R2-B2');

    // 8c. SparePartMovement modified between confirm and execute of reverse_spare_part_movement
    $p3 = p4bProposeConfirmExecute($this, [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $movement->id, 'reason' => 'Undo receipt'],
    ], execute: false);

    $movement->update(['quantity' => 4]);

    $this->postJson("/api/ai/mutations/proposals/{$p3['proposal']->uuid}/execute", [
        'proposal_hash' => $p3['proposal']->proposal_hash,
    ])->assertStatus(409)->assertJsonPath('code', 'spare_part_version_conflict');

    expect($p3['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFLICT)
        ->and(AiMutationAuditLog::where('event_type', 'execution_conflict')->count())->toBe(3);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 9: Idempotency (propose duplicate idempotency_key + execute replay 200)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 9: rejects duplicate idempotency_key on propose and replays already-executed proposals with 200 idempotent_replay without double writes', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('IdempotentUser', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    $key = 'idem-sp-' . Str::random(8);
    $first = p4bProposeConfirmExecute($this, [
        'action_name' => 'create_spare_part',
        'idempotency_key' => $key,
        'payload' => [
            'name' => 'Pompe Centrifuge',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 10,
            'unit_price' => 400,
        ],
    ]);
    $first['execute']->assertStatus(200)->assertJson([
        'ok' => true,
        'executed' => true,
        'idempotent_replay' => false,
    ]);

    $createdPartId = (int) $first['execute']->json('execution_result.spare_part_id');
    expect(SparePart::count())->toBe(1);

    // Duplicate idempotency_key rejected
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'idempotency_key' => $key,
        'payload' => ['name' => 'Another Part', 'spare_part_category_id' => $deps['category']->id],
    ])->assertStatus(422);

    // Replay execute on create_spare_part -> 200 idempotent_replay: true, still 1 part
    $this->postJson("/api/ai/mutations/proposals/{$first['proposal']->uuid}/execute", [
        'proposal_hash' => $first['proposal']->proposal_hash,
    ])->assertStatus(200)->assertJson([
        'ok' => true,
        'executed' => true,
        'idempotent_replay' => true,
    ]);
    expect(SparePart::count())->toBe(1);

    // Stock-out execute + replay -> stock deducted only once
    $stockOut = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $createdPartId, 'quantity' => 4, 'reason' => 'Repair'],
    ]);
    $stockOut['execute']->assertStatus(200)->assertJsonPath('idempotent_replay', false);
    expect((float) SparePart::findOrFail($createdPartId)->current_stock)->toBe(6.0);

    $this->postJson("/api/ai/mutations/proposals/{$stockOut['proposal']->uuid}/execute", [
        'proposal_hash' => $stockOut['proposal']->proposal_hash,
    ])->assertStatus(200)->assertJson([
        'ok' => true,
        'executed' => true,
        'idempotent_replay' => true,
    ]);
    expect((float) SparePart::findOrFail($createdPartId)->current_stock)->toBe(6.0)
        ->and(SparePartMovement::where('spare_part_id', $createdPartId)->where('type', 'stock_out')->count())->toBe(1)
        ->and(AiMutationAuditLog::where('event_type', 'execution_idempotent_replay')->count())->toBe(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 10: Duplicate detection (reject vs skip)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 10: rejects duplicate reference, oem_reference, barcode, and name+category+warehouse by default and skips duplicates cleanly in bulk_create_spare_parts with duplicate_policy=skip', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('DupDetector', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    SparePart::create([
        'reference' => 'PR-9001',
        'oem_reference' => 'OEM-DUP-01',
        'barcode' => '611999000111',
        'name' => 'Roulement SKF 6308',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 5,
        'unit_price' => 150,
    ]);

    // 1. Duplicate reference
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['reference' => 'PR-9001', 'name' => 'Unique Name'],
    ])->assertStatus(422);

    // 2. Duplicate oem_reference
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['oem_reference' => 'OEM-DUP-01', 'name' => 'Unique Name 2'],
    ])->assertStatus(422);

    // 3. Duplicate barcode
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['barcode' => '611999000111', 'name' => 'Unique Name 3'],
    ])->assertStatus(422);

    // 4. Duplicate name + category + warehouse
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'Roulement SKF 6308',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
        ],
    ])->assertStatus(422);

    // 5. bulk_create_spare_parts with default duplicate_policy='reject' -> 422
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'Brand New Part', 'spare_part_category_id' => $deps['category']->id],
                ['oem_reference' => 'OEM-DUP-01', 'name' => 'Dup OEM Part'],
            ],
        ],
    ])->assertStatus(422);

    // 6. bulk_create_spare_parts with duplicate_policy='skip' -> skips duplicate and creates non-duplicate
    $skipRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'duplicate_policy' => 'skip',
        'payload' => [
            'items' => [
                ['name' => 'Brand New Part', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
                ['oem_reference' => 'OEM-DUP-01', 'name' => 'Dup OEM Part'],
            ],
        ],
    ]);

    $skipRes['execute']->assertStatus(200)
        ->assertJsonPath('execution_result.created_count', 1)
        ->assertJsonPath('execution_result.skipped_count', 1);

    expect(SparePart::count())->toBe(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 11: Transaction rollback (all-or-nothing bulk movements)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 11: rolls back entire bulk_spare_part_movements transaction (all-or-nothing) when item 1 succeeds and item 2 fails at execution', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('RollbackTester', p4bFullOperatorPermissions());

    $partA = SparePart::create([
        'name' => 'Part A Rollback',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'unit_price' => 50,
    ]);
    $partB = SparePart::create([
        'name' => 'Part B Rollback',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'unit_price' => 50,
    ]);
    $partC = SparePart::create([
        'name' => 'Part C Marker',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'unit_price' => 50,
    ]);

    Sanctum::actingAs($user);

    // Propose-time insufficient stock on item 2 is also blocked cleanly
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['type' => 'stock_in', 'spare_part_id' => $partA->id, 'quantity' => 5],
                ['type' => 'stock_out', 'spare_part_id' => $partB->id, 'quantity' => 999],
            ],
        ],
    ])->assertStatus(422);
    expect((float) $partA->fresh()->current_stock)->toBe(10.0)
        ->and(SparePartMovement::count())->toBe(0);

    // Stage & confirm valid 2-item bulk movement, then induce execution-time failure on item 2
    $confirmed = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['type' => 'stock_in', 'spare_part_id' => $partA->id, 'quantity' => 5, 'reason' => 'Item 1 valid'],
                ['type' => 'stock_out', 'spare_part_id' => $partB->id, 'quantity' => 3, 'movement_reference' => 'BS-COLLIDE-99'],
            ],
        ],
    ], execute: false);

    // Take BS-COLLIDE-99 on unrelated Part C (Part A & Part B versions remain untouched)
    SparePartMovement::create([
        'reference' => 'BS-COLLIDE-99',
        'spare_part_id' => $partC->id,
        'type' => 'stock_out',
        'quantity' => 1,
        'quantity_delta' => -1,
        'stock_before' => 10,
        'stock_after' => 9,
        'unit_cost' => 50,
        'total_cost' => 50,
        'date' => now()->toDateString(),
    ]);

    $execRes = $this->postJson("/api/ai/mutations/proposals/{$confirmed['proposal']->uuid}/execute", [
        'proposal_hash' => $confirmed['proposal']->proposal_hash,
    ]);
    $execRes->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    // Item 1 stock_in (+5 on Part A) MUST be rolled back!
    expect((float) $partA->fresh()->current_stock)->toBe(10.0)
        ->and((float) $partB->fresh()->current_stock)->toBe(10.0)
        ->and(SparePartMovement::whereIn('spare_part_id', [$partA->id, $partB->id])->count())->toBe(0)
        ->and($confirmed['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 12: Domain-service validation invariants
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 12: enforces domain-service validations (no current_stock edit, spare_parts warehouse scope, no negative/zero deltas, no double or invoiced reversal)', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('DomainGuardUser', p4bFullOperatorPermissions());
    /** @var SparePartsDomainService $domain */
    $domain = app(SparePartsDomainService::class);

    $part = SparePart::create([
        'name' => 'Manometre NH3',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 12,
        'unit_price' => 200,
    ]);

    Sanctum::actingAs($user);

    // 1. Reject current_stock in update_spare_part
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'update_spare_part',
        'payload' => ['spare_part_id' => $part->id, 'changes' => ['current_stock' => 50]],
    ])->assertStatus(422);

    // 2. Reject company and third_party warehouses on create & update
    foreach ([$deps['companyWarehouse']->id, $deps['thirdPartyWarehouse']->id] as $badWhId) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'create_spare_part',
            'payload' => ['name' => 'Wrong WH Part', 'warehouse_id' => $badWhId],
        ])->assertStatus(422);

        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'update_spare_part',
            'payload' => ['spare_part_id' => $part->id, 'changes' => ['warehouse_id' => $badWhId]],
        ])->assertStatus(422);
    }

    // 3. Reject negative / zero stock_out
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => -3],
    ])->assertStatus(422);

    // 4. Reject zero-delta adjustment
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 12],
    ])->assertStatus(422);

    // 5. Reject invoiced movement reversal & double reversal
    $invoice = SupplierInvoice::create([
        'date' => now()->toDateString(),
        'supplier_id' => $deps['supplier']->id,
        'tracking_numbers' => ['FAC-SP-REV-01'],
        'type_invoice' => 'local',
    ]);

    $invoicedMovement = SparePartMovement::create([
        'spare_part_id' => $part->id,
        'type' => 'stock_in',
        'quantity' => 5,
        'quantity_delta' => 5,
        'stock_before' => 7,
        'stock_after' => 12,
        'unit_cost' => 200,
        'total_cost' => 1000,
        'date' => now()->toDateString(),
        'supplier_invoice_id' => $invoice->id,
    ]);

    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $invoicedMovement->id],
    ])->assertStatus(422);

    // Valid movement reversed once -> second reversal rejected
    $normalMvt = $domain->recordStockOut($part->fresh(), ['quantity' => 2, 'reason' => 'Test'], $user)['movement'];
    $rev = p4bProposeConfirmExecute($this, [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $normalMvt->id, 'reason' => 'First reversal'],
    ]);
    $rev['execute']->assertStatus(200);

    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $normalMvt->id, 'reason' => 'Double reversal'],
    ])->assertStatus(422);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 13: Full E2E Spare Parts Lifecycle + Native AI Chat Tool-Calling
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 13: executes full Spare Parts lifecycle (create, update, stock_in, stock_out+low_stock, return, adjust, reverse) AND stages mutation_proposal via native chat tool calling without executing until confirmed', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('LifecycleOperator', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. create_spare_part -> PR-0001 + opening BE-YYYY-0001
    $c = p4bProposeConfirmExecute($this, [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'Compresseur Mycom 6W',
            'spare_part_category_id' => $deps['category']->id,
            'supplier_id' => $deps['supplier']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'bin_location' => 'A1-B2',
            'current_stock' => 10,
            'min_stock' => 5,
            'unit_price' => 500,
        ],
    ]);
    $c['execute']->assertStatus(200)
        ->assertJsonPath('execution_result.spare_part_reference', 'PR-0001');
    $partId = (int) $c['execute']->json('execution_result.spare_part_id');
    expect((string) $c['execute']->json('execution_result.opening_movement_reference'))->toStartWith('BE-');

    // 2. update_spare_part
    $u = p4bProposeConfirmExecute($this, [
        'action_name' => 'update_spare_part',
        'payload' => [
            'spare_part_id' => $partId,
            'changes' => ['bin_location' => 'C4-D9', 'notes' => 'Updated catalog location'],
        ],
    ]);
    $u['execute']->assertStatus(200);
    expect(SparePart::findOrFail($partId)->bin_location)->toBe('C4-D9');

    // 3. stock_in (BE-) -> 10 + 5 = 15
    $in = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $partId, 'quantity' => 5, 'reason' => 'Livraison SKF'],
    ]);
    $in['execute']->assertStatus(200);
    expect((string) $in['execute']->json('execution_result.movement_reference'))->toStartWith('BE-')
        ->and((float) SparePart::findOrFail($partId)->current_stock)->toBe(15.0);

    // 4. stock_out (BS-) -> 15 - 11 = 4 (<= min_stock 5 => low_stock_alert = true)
    $out = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_out',
        'payload' => [
            'spare_part_id' => $partId,
            'quantity' => 11,
            'workforce_id' => $deps['workforce']->id,
            'section_id' => $deps['section']->id,
            'machine_name' => 'Tunnel 1',
            'reason' => 'Maintenance preventive',
        ],
    ]);
    $out['execute']->assertStatus(200)
        ->assertJsonPath('execution_result.low_stock_alert', true);
    $stockOutMvtId = (int) $out['execute']->json('execution_result.movement_id');
    $stockOutMvtRef = (string) $out['execute']->json('execution_result.movement_reference');
    expect($stockOutMvtRef)->toStartWith('BS-')
        ->and((float) SparePart::findOrFail($partId)->current_stock)->toBe(4.0);

    // 5. return_spare_part (BR-) -> 4 + 2 = 6
    $ret = p4bProposeConfirmExecute($this, [
        'action_name' => 'return_spare_part',
        'payload' => ['spare_part_id' => $partId, 'quantity' => 2, 'reason' => 'Unused spare'],
    ]);
    $ret['execute']->assertStatus(200);
    expect((string) $ret['execute']->json('execution_result.movement_reference'))->toStartWith('BR-')
        ->and((float) SparePart::findOrFail($partId)->current_stock)->toBe(6.0);

    // Clear rate limiter window before remaining lifecycle + chat steps (20/min upload throttle)
    Cache::flush();

    // 6. adjust_spare_part_stock (BA-) -> 6 -> 10
    $adj = p4bProposeConfirmExecute($this, [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $partId, 'new_stock' => 10, 'reason' => 'Physical inventory count'],
    ]);
    $adj['execute']->assertStatus(200);
    expect((string) $adj['execute']->json('execution_result.movement_reference'))->toStartWith('BA-')
        ->and((float) SparePart::findOrFail($partId)->current_stock)->toBe(10.0);

    // 7. reverse_spare_part_movement -> compensating inverse movement keeping original intact
    $rev = p4bProposeConfirmExecute($this, [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $stockOutMvtId, 'reason' => 'Wrong machine recorded'],
    ]);
    $rev['execute']->assertStatus(200);
    $revMvtId = (int) $rev['execute']->json('execution_result.movement_id');
    $revMvt = SparePartMovement::findOrFail($revMvtId);
    $origMvt = SparePartMovement::findOrFail($stockOutMvtId);

    expect($origMvt->deleted_at)->toBeNull()
        ->and($revMvt->work_order_ref)->toBe('REV:' . $stockOutMvtRef)
        ->and((float) $revMvt->quantity_delta)->toBe(11.0)
        ->and((float) SparePart::findOrFail($partId)->current_stock)->toBe(21.0);

    // 8. Native AI chat tool calling stages a mutation_proposal WITHOUT executing until confirm + execute
    p4bBindMockLm(array_merge(p4bUnslothDiscoveryResponses(supportsTools: true), [
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_stage_sp_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'propose_spare_part_mutation',
                            'arguments' => json_encode([
                                'action_name' => 'stock_out',
                                'payload' => [
                                    'spare_part_id' => $partId,
                                    'quantity' => 3,
                                    'reason' => 'Staged via AI assistant chat',
                                ],
                                'summary' => 'Issue 3 units from PR-0001',
                            ]),
                        ],
                    ]],
                ],
            ]],
        ])),
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => 'I have prepared a stock-out proposal for 3 units of PR-0001 awaiting your confirmation.',
                ],
            ]],
        ])),
    ]));

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Prepare a stock out of 3 units of PR-0001',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
    ])->assertOk();

    expect($chatRes->json('agent_mode'))->toBe('native_tools')
        ->and($chatRes->json('mutation_proposals'))->toHaveCount(1)
        ->and($chatRes->json('action_payload.kind'))->toBe('mutation_proposal')
        ->and($chatRes->json('action_payload.status'))->toBe('awaiting_confirmation')
        ->and((float) SparePart::findOrFail($partId)->current_stock)->toBe(21.0); // NOT executed yet!

    $stagedUuid = (string) $chatRes->json('action_payload.uuid');
    $stagedHash = (string) $chatRes->json('action_payload.proposal_hash');
    $chatProposal = AiMutationProposal::where('uuid', $stagedUuid)->firstOrFail();

    expect($chatProposal->conversation_id)->toBe($chatRes->json('conversation_id'))
        ->and($chatProposal->ai_message_id)->toBe($chatRes->json('assistant_message_id'));

    // Now confirm & execute the chat-staged proposal
    $this->postJson("/api/ai/mutations/proposals/{$stagedUuid}/confirm", [
        'proposal_hash' => $stagedHash,
        'acknowledged' => true,
    ])->assertStatus(200);

    $this->postJson("/api/ai/mutations/proposals/{$stagedUuid}/execute", [
        'proposal_hash' => $stagedHash,
    ])->assertStatus(200)->assertJsonPath('executed', true);

    expect((float) SparePart::findOrFail($partId)->current_stock)->toBe(18.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 14: Audit integrity, hash chain, timestamps, deep redaction, read-only route
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 14: maintains append-only hash-chained AiMutationAuditLog with confirmed_at/executed_at, deep redaction, and zero write audit routes', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('AuditTester', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    $res = p4bProposeConfirmExecute($this, [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'Capteur Secret Test',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 2,
            'unit_price' => 100,
            'notes' => 'Contact tech@villamar.test or +212 612-345678 with Bearer sk-secret-jwt-999',
        ],
    ]);
    $res['execute']->assertStatus(200);

    $proposal = $res['proposal']->fresh();
    expect($proposal->confirmed_at)->not->toBeNull()
        ->and($proposal->preview_summary['execution_result']['executed_at'] ?? null)->not->toBeNull();

    $execAudit = AiMutationAuditLog::where('event_type', 'mutation_executed')
        ->where('proposal_uuid', $proposal->uuid)
        ->firstOrFail();

    expect($execAudit->result_summary['confirmed_at'] ?? null)->not->toBeNull()
        ->and($execAudit->result_summary['executed_at'] ?? null)->not->toBeNull();

    $serialized = json_encode($execAudit->toArray());
    expect($serialized)->not->toContain('tech@villamar.test')
        ->and($serialized)->not->toContain('+212 612-345678')
        ->and($serialized)->not->toContain('sk-secret-jwt-999');

    // Append-only enforcement
    expect(fn () => $execAudit->update(['error_message' => 'tamper']))->toThrow(LogicException::class)
        ->and(fn () => $execAudit->delete())->toThrow(LogicException::class);

    // Valid hash chain
    /** @var AiMutationAuditService $auditService */
    $auditService = app(AiMutationAuditService::class);
    $chain = $auditService->verifyHashChain();
    expect($chain['ok'])->toBeTrue()
        ->and($chain['checked'])->toBeGreaterThanOrEqual(5)
        ->and($chain['errors'])->toBe([]);

    // Zero write audit routes
    $auditRoutes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/ai/mutations/audit'))
        ->values();
    expect($auditRoutes)->toHaveCount(1)
        ->and($auditRoutes->first()->methods())->not->toContain('POST', 'PUT', 'PATCH', 'DELETE');
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 15: Required side effects for small operations (ModelChanged, Notification, AuditLog, AiTrigger)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 15: dispatches ModelChanged, spare_parts.view-filtered peer Notifications, AuditLog, and real-time AiTriggerEvaluatorService alerts on executed stock_out', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $actor = p4bRoleUser('SideEffectActor', array_merge(p4bFullOperatorPermissions(), [
        'ai.triggers.view',
        'ai.triggers.create',
    ]));
    $peerWithView = p4bRoleUser('PeerWithView', ['spare_parts.view']);
    $peerWithoutView = p4bRoleUser('PeerNoView', ['charges.view']);

    $part = SparePart::create([
        'name' => 'Relais Thermique',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'min_stock' => 5,
        'unit_price' => 250,
    ]);

    Sanctum::actingAs($actor);

    $triggerRes = $this->postJson('/api/ai/triggers', [
        'title' => 'Stock Bas Relais',
        'target_table' => 'spare_parts',
        'metric_type' => 'min',
        'metric_column' => 'current_stock',
        'scope' => 'all_time',
        'operator' => '<=',
        'threshold' => 5,
        'filters' => ['id' => $part->id],
    ])->assertStatus(201);
    $triggerId = (int) $triggerRes->json('trigger.id');

    Event::fake([ModelChanged::class]);

    $exec = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_out',
        'payload' => [
            'spare_part_id' => $part->id,
            'quantity' => 6,
            'reason' => 'Trigger test',
        ],
    ]);
    $exec['execute']->assertStatus(200);

    // ModelChanged dispatched for SparePartMovement, SparePart, and AiTriggerAlert
    $events = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    expect($events->first(fn (ModelChanged $e) => $e->model === 'SparePartMovement' && $e->action === 'created'))->not->toBeNull()
        ->and($events->first(fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'updated'))->not->toBeNull()
        ->and($events->first(fn (ModelChanged $e) => $e->model === 'AiTriggerAlert' && $e->action === 'triggered'))->not->toBeNull();

    // Peer Notifications filtered by spare_parts.view (actor excluded)
    expect(Notification::where('user_id', $peerWithView->id)->where('type', 'SparePartMovement')->count())->toBe(1)
        ->and(Notification::where('user_id', $peerWithoutView->id)->where('type', 'SparePartMovement')->count())->toBe(0)
        ->and(Notification::where('user_id', $actor->id)->where('type', 'SparePartMovement')->count())->toBe(0);

    // AuditLog entries written
    expect(AuditLog::where('auditable_type', 'SparePartMovement')->where('action', 'created')->count())->toBe(1)
        ->and(AuditLog::where('auditable_type', 'SparePart')->where('action', 'updated')->count())->toBe(1);

    // AiTrigger fired in real time
    $trigger = AiTrigger::findOrFail($triggerId);
    expect((float) $trigger->last_value)->toBe(4.0)
        ->and($trigger->trigger_count)->toBe(1)
        ->and(AiTriggerLog::where('ai_trigger_id', $triggerId)->where('matched', true)->exists())->toBeTrue()
        ->and(Notification::where('user_id', $actor->id)->where('type', 'AiTriggerAlert')->count())->toBe(1);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 16: D13 Notification consolidation for bulk operations
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 16: consolidates D13 bulk notifications & ModelChanged into ONE per bulk batch while writing individual AuditLog records', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $actor = p4bRoleUser('BulkActor', p4bFullOperatorPermissions());
    $peerA = p4bRoleUser('BulkPeerA', ['spare_parts.view']);
    $peerB = p4bRoleUser('BulkPeerB', ['spare_parts.view']);
    $noPermPeer = p4bRoleUser('BulkNoPerm', ['charges.view']);

    Sanctum::actingAs($actor);
    Event::fake([ModelChanged::class]);

    // 16a. bulk_create_spare_parts (3 parts with opening stock -> 6 individual AuditLogs, 1 SparePart ModelChanged, 1 Notification per peer)
    $bulkCreate = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'Bulk Part 1', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 5, 'unit_price' => 20],
                ['name' => 'Bulk Part 2', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 5, 'unit_price' => 20],
                ['name' => 'Bulk Part 3', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 5, 'unit_price' => 20],
            ],
        ],
    ]);
    $bulkCreate['execute']->assertStatus(200);

    $spEvents = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $e) => $e->model === 'SparePart');

    expect($spEvents)->toHaveCount(1)
        ->and($spEvents->first()->recordData['is_bulk_summary'] ?? false)->toBeTrue()
        ->and(Notification::where('user_id', $peerA->id)->where('type', 'SparePart')->count())->toBe(1)
        ->and(Notification::where('user_id', $peerB->id)->where('type', 'SparePart')->count())->toBe(1)
        ->and(Notification::where('user_id', $noPermPeer->id)->where('type', 'SparePart')->count())->toBe(0)
        ->and(AuditLog::where('auditable_type', 'SparePart')->where('action', 'created')->count())->toBe(3)
        ->and(AuditLog::where('auditable_type', 'SparePartMovement')->where('action', 'created')->count())->toBe(3);

    // 16b. bulk_spare_part_movements
    $createdPartIds = $bulkCreate['execute']->json('execution_result.spare_part_ids');
    Event::fake([ModelChanged::class]);

    $bulkMov = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['type' => 'stock_in', 'spare_part_id' => $createdPartIds[0], 'quantity' => 2],
                ['type' => 'stock_out', 'spare_part_id' => $createdPartIds[1], 'quantity' => 1],
                ['type' => 'return', 'spare_part_id' => $createdPartIds[2], 'quantity' => 3],
            ],
        ],
    ]);
    $bulkMov['execute']->assertStatus(200);

    $movEvents = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $e) => $e->model === 'SparePartMovement');

    expect($movEvents)->toHaveCount(1)
        ->and($movEvents->first()->recordData['is_bulk_summary'] ?? false)->toBeTrue()
        ->and(Notification::where('user_id', $peerA->id)->where('type', 'SparePartMovement')->count())->toBe(1)
        ->and(Notification::where('user_id', $peerB->id)->where('type', 'SparePartMovement')->count())->toBe(1)
        ->and(AuditLog::where('auditable_type', 'SparePartMovement')->where('action', 'created')->count())->toBe(6);
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 17, 18, 19, 20: Prohibited ops (no hard delete, no raw SQL/generic eloquent, no out-of-scope modules, read-only registry)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 17, 18, 19, 20: blocks hard delete, raw SQL / generic Eloquent, out-of-scope modules, and guarantees AiToolRegistry stays read-only with 13 tools', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $part = SparePart::create([
        'name' => 'Protected Part',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 5,
        'unit_price' => 100,
    ]);

    $user = p4bRoleUser('SafetyBoundaryUser', array_merge(p4bFullOperatorPermissions(), ['ai.mutations.delete', 'spare_parts.delete']));
    Sanctum::actingAs($user);

    // Scenario 17: No hard delete or delete action
    foreach (['hard_delete', 'delete', 'soft_delete'] as $opType) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'delete_spare_part',
            'operation_type' => $opType,
            'payload' => ['spare_part_id' => $part->id],
        ])->assertStatus(422);
    }
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'update_spare_part',
        'payload' => ['spare_part_id' => $part->id, 'hard_delete' => true],
    ])->assertStatus(422);
    expect(SparePart::count())->toBe(1);

    // Scenario 18: No generic Eloquent or raw SQL writes
    foreach (['raw_sql', 'generic_eloquent'] as $badOp) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'create_spare_part',
            'operation_type' => $badOp,
            'payload' => ['name' => 'Bad Op'],
        ])->assertStatus(422);
    }
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'DROP TABLE spare_parts; --', 'raw_sql' => 'DELETE FROM spare_parts'],
    ])->assertStatus(422);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'Valid', 'generic_eloquent' => ['model' => 'SparePart']],
    ])->assertStatus(422);

    // Scenario 19: Out-of-scope modules & tables rejected
    Cache::flush();
    $forbiddenModules = [
        'charges',
        'productions',
        'shippings',
        'supplier_invoices',
        'suppliers',
        'clients',
        'warehouses',
        'fish_types',
        'spare_part_categories',
    ];
    foreach ($forbiddenModules as $mod) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'module_key' => $mod,
            'action_name' => 'create_record',
            'payload' => ['name' => 'Out of scope'],
        ])->assertStatus(422);

        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'module_key' => 'spare_parts',
            'table' => $mod,
            'action_name' => 'create_spare_part',
            'payload' => ['name' => 'Out of scope table'],
        ])->assertStatus(422);
    }
    expect(AiMutationAuditLog::where('event_type', 'scope_violation_blocked')->count())->toBeGreaterThanOrEqual(count($forbiddenModules) * 2);

    // Scenario 20: Read-only Phase 1-3 regression
    /** @var AiToolRegistry $readRegistry */
    $readRegistry = app(AiToolRegistry::class);
    $tools = $readRegistry->all();
    expect($tools)->toHaveCount(13)
        ->and(array_keys($tools))->toEqualCanonicalizing([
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
    foreach ($tools as $tool) {
        expect($tool->isReadOnly())->toBeTrue();
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// SCENARIO 21: Queued bulk execution (Queue::fake + direct job execution guards)
// ─────────────────────────────────────────────────────────────────────────────

it('Scenario 21: dispatches bulk job on database/ai-mutations when exceeding sync_bulk_threshold and enforces cancel and chunk permission revocation inside ExecuteAiMutationProposalJob', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 10);
    config()->set('ai_mutations.bulk_chunk_size', 2);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('QueuedBulkUser', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 21a. Queue::fake() verifies connection 'database' and queue 'ai-mutations' when target_count > sync_bulk_threshold (11 > 10)
    Queue::fake();
    $elevenItems = [];
    for ($i = 1; $i <= 11; $i++) {
        $elevenItems[] = [
            'name' => "Queued Part {$i}",
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 2,
            'unit_price' => 10,
        ];
    }

    $queuedRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => ['items' => $elevenItems],
    ], execute: true, async: false);

    $queuedRes['execute']->assertStatus(202)
        ->assertJson([
            'ok' => true,
            'status' => 202,
            'queued' => true,
            'executed' => false,
        ]);

    $queuedProposal = $queuedRes['proposal']->fresh();
    expect($queuedProposal->status)->toBe(AiMutationProposal::STATUS_QUEUED);

    Queue::assertPushedOn('ai-mutations', ExecuteAiMutationProposalJob::class, function (ExecuteAiMutationProposalJob $job) use ($queuedProposal, $user) {
        return $job->connection === 'database'
            && $job->queue === 'ai-mutations'
            && $job->proposalId === (int) $queuedProposal->id
            && $job->userId === (int) $user->id;
    });

    // 21b. Direct job execution succeeds cleanly
    (new ExecuteAiMutationProposalJob((int) $queuedProposal->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedProposal->fresh()->status)->toBe(AiMutationProposal::STATUS_EXECUTED)
        ->and(SparePart::count())->toBe(11);

    // 21c. Cancelled-proposal stop before job runs & mid-chunk cancellation
    $cancelPropRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'CancelPart 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'CancelPart 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $cancelPropRes['execute']->assertStatus(202);
    $cancelProp = $cancelPropRes['proposal']->fresh();

    $this->postJson("/api/ai/mutations/proposals/{$cancelProp->uuid}/cancel", [
        'reason' => 'Operator cancelled queued batch',
    ])->assertStatus(200);
    expect($cancelProp->fresh()->status)->toBe(AiMutationProposal::STATUS_CANCELLED);

    (new ExecuteAiMutationProposalJob((int) $cancelProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));
    expect($cancelProp->fresh()->status)->toBe(AiMutationProposal::STATUS_CANCELLED)
        ->and(SparePart::count())->toBe(11);

    // 21d. Permission revocation between chunk boundaries (4 items, chunk_size=2) rolls back chunk 1
    $revokeChunkRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'RevokeChunk 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'RevokeChunk 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'RevokeChunk 3', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'RevokeChunk 4', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $revokeChunkRes['execute']->assertStatus(202);
    $revokeProp = $revokeChunkRes['proposal']->fresh();

    $chunkCreates = 0;
    SparePart::creating(function () use (&$chunkCreates, $user): void {
        $chunkCreates++;
        if ($chunkCreates === 2) {
            // Revoke spare_parts.create at end of chunk 1 so chunk 2 fails permission check
            $user->role->update([
                'permissions' => array_values(array_diff(p4bFullOperatorPermissions(), ['spare_parts.create'])),
            ]);
        }
    });

    (new ExecuteAiMutationProposalJob((int) $revokeProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($revokeProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(11) // Chunk 1 rolled back completely!
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $revokeProp->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// Local SSE helpers for Stage 4B legacy closure tests
// ─────────────────────────────────────────────────────────────────────────────

function p4bSseChunk(array $delta, ?string $finishReason = null, string $model = 'lmstudio-community/Qwen3.8-27B-GGUF'): string
{
    return 'data: ' . json_encode([
        'id' => 'chatcmpl-' . Str::random(8),
        'object' => 'chat.completion.chunk',
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'delta' => $delta,
            'finish_reason' => $finishReason,
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
}

/**
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function p4bParseSse(string $raw): array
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

// ─────────────────────────────────────────────────────────────────────────────
// AREA 1: Bulk atomicity, duplicate job delivery, skip-policy totals, immutability
// ─────────────────────────────────────────────────────────────────────────────

it('Area 1a: validates all bulk_create_spare_parts and bulk_spare_part_movements rows BEFORE any write (sync and queued), preventing partial chunks and rolling back mid-chunk exceptions', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.bulk_chunk_size', 2);
    config()->set('ai_mutations.sync_bulk_threshold', 10);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('Area1aBulkUser', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Sync bulk_create_spare_parts late-row (row 4) duplicate reference collision -> 0 partial chunks committed
    $syncCreate = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'Sync Atom 1', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 2, 'unit_price' => 50],
                ['name' => 'Sync Atom 2', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 2, 'unit_price' => 50],
                ['name' => 'Sync Atom 3', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 2, 'unit_price' => 50],
                ['reference' => 'PR-LATE-SYNC-4', 'name' => 'Sync Atom 4', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 2, 'unit_price' => 50],
            ],
        ],
    ], execute: false);

    // Take PR-LATE-SYNC-4 between confirm and execute
    SparePart::create([
        'reference' => 'PR-LATE-SYNC-4',
        'name' => 'Competing Sync Part',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 1,
        'unit_price' => 10,
    ]);

    $this->postJson("/api/ai/mutations/proposals/{$syncCreate['proposal']->uuid}/execute", [
        'proposal_hash' => $syncCreate['proposal']->proposal_hash,
    ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(SparePart::count())->toBe(1)
        ->and(SparePartMovement::count())->toBe(0)
        ->and($syncCreate['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED);

    // 2. Queued bulk_create_spare_parts late-row (row 4) failure -> 0 partial chunks committed
    Queue::fake();
    config()->set('ai_mutations.sync_bulk_threshold', 2);

    $queuedCreate = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'Queued Atom 1', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
                ['name' => 'Queued Atom 2', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
                ['name' => 'Queued Atom 3', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
                ['reference' => 'PR-LATE-Q-4', 'name' => 'Queued Atom 4', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
            ],
        ],
    ], execute: true, async: false);
    $queuedCreate['execute']->assertStatus(202);
    $queuedCreateProp = $queuedCreate['proposal']->fresh();

    SparePart::create([
        'reference' => 'PR-LATE-Q-4',
        'name' => 'Competing Queued Part',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 1,
        'unit_price' => 10,
    ]);

    (new ExecuteAiMutationProposalJob((int) $queuedCreateProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedCreateProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(2)
        ->and(SparePartMovement::count())->toBe(0);

    // 3. Mid-chunk DB exception on chunk 2 rolls back chunk 1 completely
    $midChunkCreate = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'MidEx 1', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 3],
                ['name' => 'MidEx 2', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 3],
                ['name' => 'MidEx 3', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 3],
                ['name' => 'MidEx 4', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 3],
            ],
        ],
    ], execute: true, async: true);
    $midChunkCreate['execute']->assertStatus(202);
    $midChunkProp = $midChunkCreate['proposal']->fresh();

    $createCounter = 0;
    $armFailure = true;
    SparePart::creating(function () use (&$createCounter, &$armFailure): void {
        if (!$armFailure) {
            return;
        }
        $createCounter++;
        if ($createCounter === 3) {
            throw new RuntimeException('Simulated mid-chunk DB failure on chunk 2');
        }
    });

    try {
        (new ExecuteAiMutationProposalJob((int) $midChunkProp->id, (int) $user->id))
            ->handle(app(AiMutationExecutionService::class));
    } finally {
        $armFailure = false;
    }

    expect($midChunkProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(2)
        ->and(SparePartMovement::count())->toBe(0);

    // 4. Sync & queued bulk_spare_part_movements late-row failure + concurrent late-row modification (409)
    Cache::flush();
    $parts = [];
    for ($i = 1; $i <= 5; $i++) {
        $parts[$i] = SparePart::create([
            'name' => "Mvt Atom Part {$i}",
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 10,
            'unit_price' => 50,
        ]);
    }

    // 4a. Sync late-row failure on item 4
    config()->set('ai_mutations.sync_bulk_threshold', 10);
    $syncMvt = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['type' => 'stock_in', 'spare_part_id' => $parts[1]->id, 'quantity' => 4],
                ['type' => 'stock_in', 'spare_part_id' => $parts[2]->id, 'quantity' => 4],
                ['type' => 'stock_in', 'spare_part_id' => $parts[3]->id, 'quantity' => 4],
                ['type' => 'stock_out', 'spare_part_id' => $parts[4]->id, 'quantity' => 2, 'movement_reference' => 'BS-LATE-SYNC-4'],
            ],
        ],
    ], execute: false);

    SparePartMovement::create([
        'reference' => 'BS-LATE-SYNC-4',
        'spare_part_id' => $parts[5]->id,
        'type' => 'stock_out',
        'quantity' => 1,
        'quantity_delta' => -1,
        'stock_before' => 10,
        'stock_after' => 9,
        'unit_cost' => 50,
        'total_cost' => 50,
        'date' => now()->toDateString(),
    ]);

    $this->postJson("/api/ai/mutations/proposals/{$syncMvt['proposal']->uuid}/execute", [
        'proposal_hash' => $syncMvt['proposal']->proposal_hash,
    ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    foreach ([1, 2, 3, 4] as $idx) {
        expect((float) $parts[$idx]->fresh()->current_stock)->toBe(10.0);
    }
    expect(SparePartMovement::whereIn('spare_part_id', [$parts[1]->id, $parts[2]->id, $parts[3]->id, $parts[4]->id])->count())->toBe(0);

    // 4b. Queued late-row concurrent modification on part 4 -> 409 conflict, entire batch rolled back
    config()->set('ai_mutations.sync_bulk_threshold', 2);
    $queuedMvt = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['type' => 'stock_in', 'spare_part_id' => $parts[1]->id, 'quantity' => 3],
                ['type' => 'stock_in', 'spare_part_id' => $parts[2]->id, 'quantity' => 3],
                ['type' => 'stock_in', 'spare_part_id' => $parts[3]->id, 'quantity' => 3],
                ['type' => 'stock_out', 'spare_part_id' => $parts[4]->id, 'quantity' => 2],
            ],
        ],
    ], execute: true, async: false);
    $queuedMvt['execute']->assertStatus(202);
    $queuedMvtProp = $queuedMvt['proposal']->fresh();

    /** @var SparePartsDomainService $domain */
    $domain = app(SparePartsDomainService::class);
    $domain->updatePart($parts[4]->fresh(), ['bin_location' => 'LATE-CONFLICT'], $user);

    (new ExecuteAiMutationProposalJob((int) $queuedMvtProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedMvtProp->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFLICT);
    foreach ([1, 2, 3, 4] as $idx) {
        expect((float) $parts[$idx]->fresh()->current_stock)->toBe(10.0);
    }
    expect(SparePartMovement::whereIn('spare_part_id', [$parts[1]->id, $parts[2]->id, $parts[3]->id, $parts[4]->id])->count())->toBe(0);
});

it('Area 1b: handles duplicate job delivery idempotently, excludes skipped duplicates from bulk totals under duplicate_policy=skip, and enforces post-confirmation immutability & DB tamper detection', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 2);
    config()->set('ai_mutations.bulk_chunk_size', 2);

    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('Area1bBulkUser', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Existing part for skip-policy & duplicate-delivery tests
    SparePart::create([
        'reference' => 'PR-SKIP-EXIST',
        'name' => 'Existing Catalog Part',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 5,
        'unit_price' => 100,
    ]);

    // All-duplicate batch under duplicate_policy=skip -> 422
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'bulk_create_spare_parts',
        'duplicate_policy' => 'skip',
        'payload' => [
            'items' => [
                ['reference' => 'PR-SKIP-EXIST', 'name' => 'Dup 1'],
                ['name' => 'Existing Catalog Part', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
            ],
        ],
    ])->assertStatus(422);

    // Mixed batch under duplicate_policy=skip: skipped rows excluded from normalized_payload.items & totals
    $skipStage = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'bulk_create_spare_parts',
        'duplicate_policy' => 'skip',
        'payload' => [
            'items' => [
                ['reference' => 'PR-SKIP-EXIST', 'name' => 'Ignored Existing', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 50, 'unit_price' => 999],
                ['name' => 'Unique Skip Test Item', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 3, 'unit_price' => 200],
                ['name' => 'Unique Skip Test Item', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 40, 'unit_price' => 500],
            ],
        ],
    ])->assertStatus(201);

    $skipProp = AiMutationProposal::where('uuid', $skipStage->json('proposal.uuid'))->firstOrFail();
    expect($skipProp->normalized_payload['items'] ?? [])->toHaveCount(1)
        ->and($skipProp->preview_summary['totals']['items_count'] ?? null)->toBe(3)
        ->and($skipProp->preview_summary['totals']['will_create_count'] ?? null)->toBe(1)
        ->and($skipProp->preview_summary['totals']['will_skip_count'] ?? null)->toBe(2)
        ->and((float) ($skipProp->preview_summary['totals']['total_opening_stock'] ?? -1))->toBe(3.0)
        ->and((float) ($skipProp->preview_summary['totals']['total_value_mad'] ?? -1))->toBe(600.0);

    $this->postJson("/api/ai/mutations/proposals/{$skipProp->uuid}/confirm", [
        'proposal_hash' => $skipProp->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $skipStage->json('proposal.challenge_phrase'),
    ])->assertStatus(200);

    $execSkip = $this->postJson("/api/ai/mutations/proposals/{$skipProp->uuid}/execute", [
        'proposal_hash' => $skipProp->proposal_hash,
        'async' => false,
    ])->assertStatus(200);

    $execSkip->assertJsonPath('execution_result.created_count', 1)
        ->assertJsonPath('execution_result.skipped_count', 2);
    expect(SparePart::count())->toBe(2);

    // 2. Duplicate job delivery & queue retry on already-executed bulk proposal -> zero duplicate parts/movements
    Queue::fake();
    $dupJobRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'agent_run_id' => 'run-area1-' . Str::random(6),
        'idempotency_key' => 'idem-area1-' . Str::random(6),
        'payload' => [
            'items' => [
                ['name' => 'Retry Part 1', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 2, 'unit_price' => 25],
                ['name' => 'Retry Part 2', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 2, 'unit_price' => 25],
                ['name' => 'Retry Part 3', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id, 'current_stock' => 2, 'unit_price' => 25],
            ],
        ],
    ], execute: true, async: false);
    $dupJobRes['execute']->assertStatus(202);
    $dupJobProp = $dupJobRes['proposal']->fresh();

    (new ExecuteAiMutationProposalJob((int) $dupJobProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($dupJobProp->fresh()->status)->toBe(AiMutationProposal::STATUS_EXECUTED)
        ->and(SparePart::count())->toBe(5)
        ->and(SparePartMovement::count())->toBe(4);

    // Deliver same job twice more (duplicate delivery / retry)
    (new ExecuteAiMutationProposalJob((int) $dupJobProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));
    (new ExecuteAiMutationProposalJob((int) $dupJobProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect(SparePart::count())->toBe(5)
        ->and(SparePartMovement::count())->toBe(4)
        ->and(AiMutationAuditLog::where('event_type', 'execution_idempotent_replay')->where('proposal_uuid', $dupJobProp->uuid)->count())->toBe(2);

    // 3. Post-confirmation immutability of all 9 locked fields + DB tamper detection on executable & requires_challenge
    $otherUser = p4bRoleUser('OtherImmut', p4bFullOperatorPermissions());
    $immutRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_in',
        'agent_run_id' => 'run-immut-' . Str::random(6),
        'idempotency_key' => 'idem-immut-' . Str::random(6),
        'payload' => [
            'spare_part_id' => SparePart::first()->id,
            'quantity' => 1,
        ],
    ], execute: false);

    $confirmedProp = $immutRes['proposal']->fresh();
    $immutFields = [
        'executable' => false,
        'requires_challenge' => true,
        'target_identifiers' => [['table' => 'spare_parts', 'id' => 999]],
        'normalized_payload' => ['tampered' => true],
        'proposal_hash' => str_repeat('b', 64),
        'user_id' => $otherUser->id,
        'action_name' => 'stock_out',
        'agent_run_id' => 'tampered-run-id',
        'idempotency_key' => 'tampered-idem-key',
    ];
    foreach ($immutFields as $field => $val) {
        $copy = AiMutationProposal::findOrFail($confirmedProp->id);
        $copy->{$field} = $val;
        expect(fn () => $copy->save())->toThrow(LogicException::class);
    }

    // DB tamper on executable -> verifyIntegrity() false & /execute blocked (403 execution_blocked_stage_4a)
    DB::table('ai_mutation_proposals')->where('id', $confirmedProp->id)->update(['executable' => 0]);
    expect($confirmedProp->fresh()->verifyIntegrity())->toBeFalse();
    $this->postJson("/api/ai/mutations/proposals/{$confirmedProp->uuid}/execute", [
        'proposal_hash' => $confirmedProp->proposal_hash,
    ])->assertStatus(403)->assertJsonPath('code', 'execution_blocked_stage_4a');

    // Restore executable, tamper requires_challenge -> verifyIntegrity() false & /execute -> 409 hash_mismatch
    DB::table('ai_mutation_proposals')->where('id', $confirmedProp->id)->update([
        'executable' => 1,
        'requires_challenge' => 1,
    ]);
    expect($confirmedProp->fresh()->verifyIntegrity())->toBeFalse();
    $this->postJson("/api/ai/mutations/proposals/{$confirmedProp->uuid}/execute", [
        'proposal_hash' => $confirmedProp->proposal_hash,
    ])->assertStatus(409)->assertJsonPath('code', 'hash_mismatch');
});

// ─────────────────────────────────────────────────────────────────────────────
// AREA 2: Queue execution, execution_allowed=false, production guard, fresh DB perms & expiry
// ─────────────────────────────────────────────────────────────────────────────

it('Area 2: enforces execution_allowed=false, production environment block, kill switch, fresh DB permission recheck, and expiry across sync and queued lifecycle', function () {
    $deps = p4bSeedDependencies();
    $user = p4bRoleUser('Area2QueueUser', p4bFullOperatorPermissions());
    Sanctum::actingAs($user);

    // Default config check
    expect(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse();

    // 1. enabled=true, execution_allowed=false blocks execution before enqueue & sync execute (423 execution_disabled)
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', false);
    config()->set('ai_mutations.sync_bulk_threshold', 2);
    config()->set('ai_mutations.bulk_chunk_size', 2);

    $part = SparePart::create([
        'name' => 'Area2 Valve',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 20,
        'unit_price' => 100,
    ]);

    $syncDisabled = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 5],
    ], execute: true);
    $syncDisabled['execute']->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

    $bulkBeforeEnqueue = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'A2 PreEnq 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'A2 PreEnq 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'A2 PreEnq 3', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true);
    $bulkBeforeEnqueue['execute']->assertStatus(423)->assertJsonPath('code', 'execution_disabled');
    expect($bulkBeforeEnqueue['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFIRMED);

    // 2. Flip execution_allowed=false while queued -> job fails cleanly with execution_disabled_blocked
    Queue::fake();
    config()->set('ai_mutations.execution_allowed', true);
    $queuedDisabledRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'A2 QueuedDis 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'A2 QueuedDis 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'A2 QueuedDis 3', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $queuedDisabledRes['execute']->assertStatus(202);
    $queuedDisabledProp = $queuedDisabledRes['proposal']->fresh();

    config()->set('ai_mutations.execution_allowed', false);
    (new ExecuteAiMutationProposalJob((int) $queuedDisabledProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedDisabledProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(1)
        ->and(AiMutationAuditLog::where('event_type', 'execution_disabled_blocked')->where('proposal_uuid', $queuedDisabledProp->uuid)->exists())->toBeTrue();

    // 3. Flip execution_allowed=false at chunk boundary -> rolls back chunk 1
    config()->set('ai_mutations.execution_allowed', true);
    $chunkDisRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'A2 ChunkDis 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'A2 ChunkDis 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'A2 ChunkDis 3', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'A2 ChunkDis 4', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $chunkDisProp = $chunkDisRes['proposal']->fresh();

    $chunkCount = 0;
    $armExecDisable = true;
    SparePart::creating(function () use (&$chunkCount, &$armExecDisable): void {
        if (!$armExecDisable) {
            return;
        }
        $chunkCount++;
        if ($chunkCount === 2) {
            config()->set('ai_mutations.execution_allowed', false);
        }
    });

    try {
        (new ExecuteAiMutationProposalJob((int) $chunkDisProp->id, (int) $user->id))
            ->handle(app(AiMutationExecutionService::class));
    } finally {
        $armExecDisable = false;
    }

    expect($chunkDisProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(1)
        ->and(AiMutationAuditLog::where('event_type', 'execution_disabled_blocked')->where('proposal_uuid', $chunkDisProp->uuid)->exists())->toBeTrue();

    // 4. Production environment blocks execution even when BOTH enabled=true and execution_allowed=true
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $prodSync = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 2],
    ], execute: false);

    $prodQueued = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'ProdBlk 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'ProdBlk 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'ProdBlk 3', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $prodQueuedProp = $prodQueued['proposal']->fresh();

    $origEnv = app()->environment();
    try {
        app()->detectEnvironment(static fn (): string => 'production');

        expect(app(AiMutationPermissionGuard::class)->isExecutionGloballyAllowed())->toBeFalse();
        $this->getJson('/api/ai/mutations/status')
            ->assertStatus(200)
            ->assertJsonPath('execution_allowed', false);

        $this->postJson("/api/ai/mutations/proposals/{$prodSync['proposal']->uuid}/execute", [
            'proposal_hash' => $prodSync['proposal']->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        (new ExecuteAiMutationProposalJob((int) $prodQueuedProp->id, (int) $user->id))
            ->handle(app(AiMutationExecutionService::class));

        expect($prodQueuedProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
            ->and(SparePart::count())->toBe(1)
            ->and((float) $part->fresh()->current_stock)->toBe(20.0);
    } finally {
        app()->detectEnvironment(static fn (): string => $origEnv);
    }

    // 5. Queued job fresh DB permission recheck (role updated in DB) & expiry check
    Cache::flush();
    Carbon::setTestNow(Carbon::parse('2026-12-17 12:00:00', 'UTC'));
    $expRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'ExpJob 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'ExpJob 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'ExpJob 3', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $expJobProp = $expRes['proposal']->fresh();

    Carbon::setTestNow(Carbon::parse('2026-12-17 12:31:00', 'UTC'));
    (new ExecuteAiMutationProposalJob((int) $expJobProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($expJobProp->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED)
        ->and(AiMutationAuditLog::where('event_type', 'execution_expired')->where('proposal_uuid', $expJobProp->uuid)->exists())->toBeTrue()
        ->and(SparePart::count())->toBe(1);

    // Fresh DB permission revocation before queued job executes
    Carbon::setTestNow();
    $freshPermRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'PermJob 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'PermJob 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'PermJob 3', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $freshPermProp = $freshPermRes['proposal']->fresh();

    DB::table('roles')->where('id', $user->role_id)->update([
        'permissions' => json_encode(array_values(array_diff(p4bFullOperatorPermissions(), ['spare_parts.create']))),
    ]);

    (new ExecuteAiMutationProposalJob((int) $freshPermProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($freshPermProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(1)
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $freshPermProp->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// AREA 3: External side effects, rollback safety, replay silence, actor preservation, trigger non-recursion
// ─────────────────────────────────────────────────────────────────────────────

it('Area 3: emits zero domain ModelChanged/Notification/AiTriggerAlert/cache bump on rollback or idempotent replay, preserves queued actor identity on Auth::logout(), and prevents recursive AI trigger mutations', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 2);
    config()->set('ai_mutations.bulk_chunk_size', 2);

    $deps = p4bSeedDependencies();
    $actor = p4bRoleUser('Area3Actor', array_merge(p4bFullOperatorPermissions(), [
        'ai.triggers.view',
        'ai.triggers.create',
    ]));
    $peer = p4bRoleUser('Area3Peer', ['spare_parts.view']);

    $part = SparePart::create([
        'name' => 'Area3 Pump',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'min_stock' => 5,
        'unit_price' => 300,
    ]);

    Sanctum::actingAs($actor);

    $triggerRes = $this->postJson('/api/ai/triggers', [
        'title' => 'Area3 Low Stock Watch',
        'target_table' => 'spare_parts',
        'metric_type' => 'min',
        'metric_column' => 'current_stock',
        'scope' => 'all_time',
        'operator' => '<=',
        'threshold' => 5,
        'filters' => ['id' => $part->id],
    ])->assertStatus(201);
    $triggerId = (int) $triggerRes->json('trigger.id');

    $initialCacheVersion = WarehouseCacheService::getVersion();
    Event::fake([ModelChanged::class]);

    // 1. Rolled-back single mutation (concurrency conflict) emits ZERO domain ModelChanged/Notification/AiTriggerLog/cache bump
    $failingSingle = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 6, 'reason' => 'Should fail conflict'],
    ], execute: false);

    // Mutate bin_location directly in DB silently so version conflicts without observer noise
    DB::table('spare_parts')->where('id', $part->id)->update(['bin_location' => 'CONFLICT-SILENT']);

    $this->postJson("/api/ai/mutations/proposals/{$failingSingle['proposal']->uuid}/execute", [
        'proposal_hash' => $failingSingle['proposal']->proposal_hash,
    ])->assertStatus(409);

    $dispatchedAfterSingleFail = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $e) => in_array($e->model, ['SparePart', 'SparePartMovement', 'AiTriggerAlert'], true));
    expect($dispatchedAfterSingleFail)->toHaveCount(0)
        ->and(Notification::count())->toBe(0)
        ->and(AiTriggerLog::count())->toBe(0)
        ->and(WarehouseCacheService::getVersion())->toBe($initialCacheVersion);

    // 2. Rolled-back bulk queued mutation (chunk 1 writes movement lowering stock <= 5, chunk 2 throws) -> zero notifications/triggers/events
    Queue::fake();
    $part2 = SparePart::create([
        'name' => 'Area3 Valve 2',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'min_stock' => 5,
        'unit_price' => 100,
    ]);
    $part3 = SparePart::create([
        'name' => 'Area3 Valve 3',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'min_stock' => 5,
        'unit_price' => 100,
    ]);

    $failingBulk = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['type' => 'stock_out', 'spare_part_id' => $part->id, 'quantity' => 6],
                ['type' => 'stock_out', 'spare_part_id' => $part2->id, 'quantity' => 2],
                ['type' => 'stock_out', 'spare_part_id' => $part3->id, 'quantity' => 2],
            ],
        ],
    ], execute: true, async: true);
    $failingBulkProp = $failingBulk['proposal']->fresh();

    Event::fake([ModelChanged::class]);
    $mvtCreates = 0;
    $armMvtBoom = true;
    SparePartMovement::creating(function () use (&$mvtCreates, &$armMvtBoom): void {
        if (!$armMvtBoom) {
            return;
        }
        $mvtCreates++;
        if ($mvtCreates === 3) {
            throw new RuntimeException('Simulated mid-chunk movement failure');
        }
    });

    try {
        (new ExecuteAiMutationProposalJob((int) $failingBulkProp->id, (int) $actor->id))
            ->handle(app(AiMutationExecutionService::class));
    } finally {
        $armMvtBoom = false;
    }

    $dispatchedAfterBulkFail = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $e) => in_array($e->model, ['SparePart', 'SparePartMovement', 'AiTriggerAlert'], true));

    expect($failingBulkProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and($dispatchedAfterBulkFail)->toHaveCount(0)
        ->and(Notification::count())->toBe(0)
        ->and(AiTriggerLog::count())->toBe(0)
        ->and(WarehouseCacheService::getVersion())->toBe($initialCacheVersion);

    // 3. Queued job preserves actor identity in ModelChanged, Notification & AuditLog even with Auth::logout()
    $validBulk = p4bProposeConfirmExecute($this, [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['type' => 'stock_out', 'spare_part_id' => $part->id, 'quantity' => 6, 'reason' => 'Queued actor test'],
                ['type' => 'stock_out', 'spare_part_id' => $part2->id, 'quantity' => 2],
                ['type' => 'stock_out', 'spare_part_id' => $part3->id, 'quantity' => 2],
            ],
        ],
    ], execute: true, async: true);
    $validBulkProp = $validBulk['proposal']->fresh();

    app('auth')->forgetGuards();
    expect(Auth::user())->toBeNull();

    Event::fake([ModelChanged::class]);
    (new ExecuteAiMutationProposalJob((int) $validBulkProp->id, (int) $actor->id))
        ->handle(app(AiMutationExecutionService::class));

    $committedEvents = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    $bulkMvtEvent = $committedEvents->first(fn (ModelChanged $e) => $e->model === 'SparePartMovement');
    expect($bulkMvtEvent)->not->toBeNull()
        ->and($bulkMvtEvent->actorId)->toBe($actor->id)
        ->and($bulkMvtEvent->userName)->toBe($actor->name);

    $peerNotif = Notification::where('user_id', $peer->id)->where('type', 'SparePartMovement')->firstOrFail();
    expect($peerNotif->user_id)->toBe($peer->id)
        ->and((int) $peerNotif->actor_id)->toBe($actor->id)
        ->and((string) $peerNotif->actor_name)->toBe($actor->name);

    $auditEntry = AuditLog::where('auditable_type', 'SparePartMovement')->where('action', 'created')->firstOrFail();
    expect($auditEntry->user_id)->toBe($actor->id)
        ->and($auditEntry->user_name)->toBe($actor->name);

    // 4. Idempotent replay (both HTTP /execute and duplicate Job::handle) emits ZERO duplicate ModelChanged/Notification/AuditLog
    $notifCountBeforeReplay = Notification::count();
    $auditCountBeforeReplay = AuditLog::count();

    Event::fake([ModelChanged::class]);
    (new ExecuteAiMutationProposalJob((int) $validBulkProp->id, (int) $actor->id))
        ->handle(app(AiMutationExecutionService::class));
    expect(Event::dispatched(ModelChanged::class))->toHaveCount(0)
        ->and(Notification::count())->toBe($notifCountBeforeReplay)
        ->and(AuditLog::count())->toBe($auditCountBeforeReplay);

    Sanctum::actingAs($actor);
    $singleExec = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $part2->id, 'quantity' => 1],
    ]);
    $singleExec['execute']->assertStatus(200);

    $notifAfterSingle = Notification::count();
    $auditAfterSingle = AuditLog::count();
    Event::fake([ModelChanged::class]);

    $this->postJson("/api/ai/mutations/proposals/{$singleExec['proposal']->uuid}/execute", [
        'proposal_hash' => $singleExec['proposal']->proposal_hash,
    ])->assertStatus(200)->assertJsonPath('idempotent_replay', true);

    expect(Event::dispatched(ModelChanged::class))->toHaveCount(0)
        ->and(Notification::count())->toBe($notifAfterSingle)
        ->and(AuditLog::count())->toBe($auditAfterSingle);

    // 5. AI trigger firing on committed mutation cannot recursively mutate ERP tables or stage proposals
    $proposalCountBefore = AiMutationProposal::count();
    /** @var AiTriggerEvaluatorService $evaluator */
    $evaluator = app(AiTriggerEvaluatorService::class);
    $evalResult = $evaluator->evaluateForTable('spare_parts');
    expect($evalResult)->toBeArray()
        ->and(AiTriggerLog::where('ai_trigger_id', $triggerId)->where('matched', true)->exists())->toBeTrue()
        ->and(AiMutationProposal::count())->toBe($proposalCountBefore);

    foreach (['ai_mutation_proposals', 'ai_mutation_audit_logs', 'ai_triggers', 'ai_trigger_logs', 'audit_logs', 'notifications'] as $internalTable) {
        expect($evaluator->evaluateForTable($internalTable))->toBe([]);
    }
    expect(AiMutationProposal::count())->toBe($proposalCountBefore);
});

// ─────────────────────────────────────────────────────────────────────────────
// AREA 4: Complete audit lifecycle coverage, hash chain tampering detection & redaction
// ─────────────────────────────────────────────────────────────────────────────

it('Area 4: records all lifecycle audit events, detects all 5 hash-chain tamper scenarios, and redacts challenge_phrase/file_content/base64/tokens/PII', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $owner = p4bRoleUser('Area4Owner', p4bFullOperatorPermissions());
    $other = p4bRoleUser('Area4Other', p4bFullOperatorPermissions());

    $part = SparePart::create([
        'name' => 'Area4 Sensor',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'unit_price' => 100,
    ]);

    // 1. Validation failure (proposal_validation_failed)
    Sanctum::actingAs($owner);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 999],
    ])->assertStatus(422);
    expect(AiMutationAuditLog::where('event_type', 'proposal_validation_failed')->exists())->toBeTrue();

    // 2. Stage high-impact proposal -> draft, validated, previewed, awaiting_confirmation
    $staged = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 15, 'reason' => 'Audit check'],
    ])->assertStatus(201);
    $uuid = (string) $staged->json('proposal.uuid');
    $hash = (string) $staged->json('proposal.proposal_hash');
    $phrase = (string) $staged->json('proposal.challenge_phrase');

    expect(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'proposal_draft_created')->exists())->toBeTrue()
        ->and(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'proposal_validated')->exists())->toBeTrue()
        ->and(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'proposal_previewed')->exists())->toBeTrue()
        ->and(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'proposal_awaiting_confirmation')->exists())->toBeTrue();

    // 3. Cross-user UUID probe -> HTTP 404 + ownership_access_denied audit
    Sanctum::actingAs($other);
    $this->getJson("/api/ai/mutations/proposals/{$uuid}")->assertStatus(404);
    expect(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'ownership_access_denied')->where('actor_user_id', $other->id)->exists())->toBeTrue();

    // 4. Confirm + confirm rejection (confirming already confirmed) + cancellation rejection (cancelling confirmed)
    Sanctum::actingAs($owner);
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'challenge_phrase' => $phrase,
    ])->assertStatus(200);
    expect(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'proposal_confirmed')->exists())->toBeTrue();

    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'challenge_phrase' => $phrase,
    ])->assertStatus(409);
    expect(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'confirmation_rejected')->exists())->toBeTrue();

    $this->postJson("/api/ai/mutations/proposals/{$uuid}/cancel", ['reason' => 'Too late'])->assertStatus(409);
    expect(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'cancellation_rejected')->exists())->toBeTrue();

    // 5. Execute + idempotent replay
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", ['proposal_hash' => $hash])->assertStatus(200);
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", ['proposal_hash' => $hash])->assertStatus(200);
    expect(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'mutation_executed')->exists())->toBeTrue()
        ->and(AiMutationAuditLog::where('proposal_uuid', $uuid)->where('event_type', 'execution_idempotent_replay')->exists())->toBeTrue();

    // 6. Cancel + execution rejection on cancelled + execution_failed with rolled_back: true
    $toCancel = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_in',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 2],
    ])->assertStatus(201);
    $cancelUuid = (string) $toCancel->json('proposal.uuid');
    $cancelHash = (string) $toCancel->json('proposal.proposal_hash');

    $this->postJson("/api/ai/mutations/proposals/{$cancelUuid}/cancel", ['reason' => 'Abort'])->assertStatus(200);
    $this->postJson("/api/ai/mutations/proposals/{$cancelUuid}/execute", ['proposal_hash' => $cancelHash])->assertStatus(409);
    expect(AiMutationAuditLog::where('proposal_uuid', $cancelUuid)->where('event_type', 'proposal_cancelled')->exists())->toBeTrue()
        ->and(AiMutationAuditLog::where('proposal_uuid', $cancelUuid)->where('event_type', 'execution_rejected')->exists())->toBeTrue();

    // Trigger execution_failed with rolled_back: true
    $failExec = p4bProposeConfirmExecute($this, [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 14],
    ], execute: false);
    app(SparePartsDomainService::class)->recordStockOut($part->fresh(), ['quantity' => 10, 'reason' => 'Drain'], $owner);
    DB::table('ai_mutation_proposals')->where('id', $failExec['proposal']->id)->update([
        'target_versions' => json_encode(['part:' . $part->id => app(SparePartsDomainService::class)->computePartVersion($part->fresh())]),
    ]);
    // Recompute canonical hash after adjusting target_versions to test runtime stock failure
    $refreshedFail = $failExec['proposal']->fresh();
    DB::table('ai_mutation_proposals')->where('id', $refreshedFail->id)->update([
        'proposal_hash' => $refreshedFail->computeCanonicalHash(),
    ]);
    $refreshedFail = $refreshedFail->fresh();
    $this->postJson("/api/ai/mutations/proposals/{$refreshedFail->uuid}/execute", [
        'proposal_hash' => $refreshedFail->proposal_hash,
    ])->assertStatus(422);

    $failedAudit = AiMutationAuditLog::where('proposal_uuid', $refreshedFail->uuid)
        ->where('event_type', 'execution_failed')
        ->firstOrFail();
    expect($failedAudit->result_summary['rolled_back'] ?? false)->toBeTrue();

    // 7. Redaction of challenge_phrase, file_content, base64, tokens, emails, phones
    /** @var AiMutationAuditService $auditService */
    $auditService = app(AiMutationAuditService::class);
    $redactedRow = $auditService->record('proposal_previewed', $owner, [
        'proposal_uuid' => $uuid,
        'result_summary' => [
            'challenge_phrase' => 'CONFIRM-SECRET1',
            'file_content' => 'SECRET_RAW_FILE_BODY',
            'base64' => 'JVBERi0xLjQKBASE64PAYLOAD',
            'api_token' => 'tok_live_secret_xyz',
            'note' => 'Reach admin@villamar.ma or +212 661-000111 with Bearer jwt-abc-123',
        ],
    ]);
    $serialized = json_encode($redactedRow->toArray());
    expect($serialized)->not->toContain('CONFIRM-SECRET1')
        ->and($serialized)->not->toContain('SECRET_RAW_FILE_BODY')
        ->and($serialized)->not->toContain('JVBERi0xLjQKBASE64PAYLOAD')
        ->and($serialized)->not->toContain('tok_live_secret_xyz')
        ->and($serialized)->not->toContain('admin@villamar.ma')
        ->and($serialized)->not->toContain('+212 661-000111')
        ->and($serialized)->not->toContain('jwt-abc-123');

    // 8. Hash-chain verification detects all 5 tamper modes
    expect($auditService->verifyHashChain(500)['ok'])->toBeTrue();

    $orderedIds = AiMutationAuditLog::orderBy('id')->pluck('id')->values();
    $firstId = (int) $orderedIds->first();
    $midId = (int) $orderedIds->get((int) floor($orderedIds->count() / 2));
    $lastId = (int) $orderedIds->last();

    // (a) Field alteration -> entry_hash_mismatch
    $origMsg = DB::table('ai_mutation_audit_logs')->where('id', $lastId)->value('error_message');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['error_message' => 'DBA TAMPERED']);
    $resA = $auditService->verifyHashChain(500);
    expect($resA['ok'])->toBeFalse()
        ->and(collect($resA['errors'])->pluck('issue')->all())->toContain('entry_hash_mismatch');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['error_message' => $origMsg]);
    expect($auditService->verifyHashChain(500)['ok'])->toBeTrue();

    // (d) Timestamp regression -> timestamp_order_anomaly
    $origCreated = DB::table('ai_mutation_audit_logs')->where('id', $lastId)->value('created_at');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['created_at' => '2020-01-01 00:00:00']);
    $resD = $auditService->verifyHashChain(500);
    expect($resD['ok'])->toBeFalse()
        ->and(collect($resD['errors'])->pluck('issue')->all())->toContain('timestamp_order_anomaly');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['created_at' => $origCreated]);

    // (e) Broken prev_hash link -> prev_hash_mismatch
    $origPrev = DB::table('ai_mutation_audit_logs')->where('id', $lastId)->value('prev_hash');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['prev_hash' => str_repeat('f', 64)]);
    $resE = $auditService->verifyHashChain(500);
    expect($resE['ok'])->toBeFalse()
        ->and(collect($resE['errors'])->pluck('issue')->all())->toContain('prev_hash_mismatch');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['prev_hash' => $origPrev]);

    // (b) Middle-row deletion -> prev_hash_mismatch
    DB::table('ai_mutation_audit_logs')->where('id', $midId)->delete();
    $resB = $auditService->verifyHashChain(500);
    expect($resB['ok'])->toBeFalse()
        ->and(collect($resB['errors'])->pluck('issue')->all())->toContain('prev_hash_mismatch');

    // (c) First-row deletion -> prev_hash_expected_null
    DB::table('ai_mutation_audit_logs')->where('id', $firstId)->delete();
    $resC = $auditService->verifyHashChain(500);
    expect($resC['ok'])->toBeFalse()
        ->and(collect($resC['errors'])->pluck('issue')->all())->toContain('prev_hash_expected_null');
});

// ─────────────────────────────────────────────────────────────────────────────
// AREA 5: Bound single-use challenge security & tamper rejection
// ─────────────────────────────────────────────────────────────────────────────

it('Area 5: enforces bound single-use challenge against altered targets, changed hash, wrong user, replay, expiry, permission drift, rePreview rotation, sequential double confirm, and unconsumed challenge execution', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $owner = p4bRoleUser('Area5Owner', p4bFullOperatorPermissions());
    $other = p4bRoleUser('Area5Other', p4bFullOperatorPermissions());
    $part = SparePart::create([
        'name' => 'Area5 Compressor',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 20,
        'min_stock' => 5,
        'unit_price' => 500,
    ]);

    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);
    Sanctum::actingAs($owner);

    // 1. rePreview() rotates challenge_phrase and invalidates old phrase
    $staged = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 12, 'reason' => 'Challenge rotation'],
    ])->assertStatus(201);
    $prop = AiMutationProposal::where('uuid', $staged->json('proposal.uuid'))->firstOrFail();
    $oldPhrase = (string) $prop->challenge_phrase;

    $rotated = $proposalService->rePreview($prop, ['summary_text' => 'Refreshed preview'], $owner);
    $newPhrase = (string) $rotated->challenge_phrase;
    expect($newPhrase)->not->toBe($oldPhrase);

    // Old phrase fails (422)
    $this->postJson("/api/ai/mutations/proposals/{$prop->uuid}/confirm", [
        'proposal_hash' => $rotated->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $oldPhrase,
    ])->assertStatus(422)->assertJsonPath('code', 'challenge_failed');

    // Checkbox alone without challenge -> 422
    $this->postJson("/api/ai/mutations/proposals/{$prop->uuid}/confirm", [
        'proposal_hash' => $rotated->proposal_hash,
        'acknowledged' => true,
    ])->assertStatus(422)->assertJsonPath('code', 'challenge_failed');

    // Changed proposal_hash -> 409
    $this->postJson("/api/ai/mutations/proposals/{$prop->uuid}/confirm", [
        'proposal_hash' => str_repeat('1', 64),
        'acknowledged' => true,
        'challenge_phrase' => $newPhrase,
    ])->assertStatus(409)->assertJsonPath('code', 'hash_mismatch');

    // Another user -> 404 HTTP & 403 service
    Sanctum::actingAs($other);
    $this->postJson("/api/ai/mutations/proposals/{$prop->uuid}/confirm", [
        'proposal_hash' => $rotated->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $newPhrase,
    ])->assertStatus(404);
    $svcWrongUser = $proposalService->confirmProposal($other, $rotated->fresh(), [
        'proposal_hash' => $rotated->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $newPhrase,
    ]);
    expect($svcWrongUser['status'])->toBe(403)->and($svcWrongUser['code'])->toBe('ownership_mismatch');

    // 2. Permission change between staging and confirmation invalidates bound challenge (422)
    Sanctum::actingAs($owner);
    DB::table('roles')->where('id', $owner->role_id)->update([
        'permissions' => json_encode(array_merge(p4bFullOperatorPermissions(), ['charges.view'])),
    ]);
    $this->postJson("/api/ai/mutations/proposals/{$prop->uuid}/confirm", [
        'proposal_hash' => $rotated->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $newPhrase,
    ])->assertStatus(422)->assertJsonPath('code', 'challenge_failed');

    // Restore permissions -> now rotated phrase succeeds, and sequential second confirm fails (409)
    DB::table('roles')->where('id', $owner->role_id)->update([
        'permissions' => json_encode(p4bFullOperatorPermissions()),
    ]);
    $this->postJson("/api/ai/mutations/proposals/{$prop->uuid}/confirm", [
        'proposal_hash' => $rotated->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $newPhrase,
    ])->assertStatus(200);
    expect($prop->fresh()->challenge_phrase)->toBeNull();

    // Replay / sequential double confirmation -> 409 invalid_status
    $this->postJson("/api/ai/mutations/proposals/{$prop->uuid}/confirm", [
        'proposal_hash' => $rotated->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $newPhrase,
    ])->assertStatus(409)->assertJsonPath('code', 'invalid_status');

    // 3. Altered target_identifiers in DB invalidates proposal/challenge -> 409 hash_mismatch
    $alteredTarget = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 14, 'reason' => 'Target tamper'],
    ])->assertStatus(201);
    $alteredProp = AiMutationProposal::where('uuid', $alteredTarget->json('proposal.uuid'))->firstOrFail();
    DB::table('ai_mutation_proposals')->where('id', $alteredProp->id)->update([
        'target_identifiers' => json_encode([['table' => 'spare_parts', 'id' => 99999]]),
    ]);
    $this->postJson("/api/ai/mutations/proposals/{$alteredProp->uuid}/confirm", [
        'proposal_hash' => $alteredProp->proposal_hash,
        'acknowledged' => true,
        'challenge_phrase' => $alteredTarget->json('proposal.challenge_phrase'),
    ])->assertStatus(409)->assertJsonPath('code', 'hash_mismatch');

    // 4. Expired challenge -> 409 proposal_expired
    Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00', 'UTC'));
    $expChallenge = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 11, 'reason' => 'Expiry test'],
    ])->assertStatus(201);
    Carbon::setTestNow(Carbon::parse('2026-12-17 09:11:00', 'UTC'));
    $this->postJson('/api/ai/mutations/proposals/' . $expChallenge->json('proposal.uuid') . '/confirm', [
        'proposal_hash' => $expChallenge->json('proposal.proposal_hash'),
        'acknowledged' => true,
        'challenge_phrase' => $expChallenge->json('proposal.challenge_phrase'),
    ])->assertStatus(409)->assertJsonPath('code', 'proposal_expired');
    Carbon::setTestNow();

    // 5. Executing confirmed high-impact proposal whose challenge_phrase was NOT consumed -> 409 confirmation_incomplete
    $unconsumed = p4bProposeConfirmExecute($this, [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 18, 'reason' => 'Unconsumed challenge test'],
    ], execute: false);
    DB::table('ai_mutation_proposals')->where('id', $unconsumed['proposal']->id)->update([
        'challenge_phrase' => 'CONFIRM-UNCONSUMED',
    ]);
    $this->postJson("/api/ai/mutations/proposals/{$unconsumed['proposal']->uuid}/execute", [
        'proposal_hash' => $unconsumed['proposal']->proposal_hash,
    ])->assertStatus(409)->assertJsonPath('code', 'confirmation_incomplete');
});

// ─────────────────────────────────────────────────────────────────────────────
// AREA 6: Complete legacy CRUD retirement & reflection closure verification
// ─────────────────────────────────────────────────────────────────────────────

it('Area 6: closes every legacy AI CRUD path (/actions/execute, AiCrudExecutorService, /chat, /chat/stream fenced & unfenced), removes private write methods, and preserves read-only preview helpers', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $part = SparePart::create([
        'name' => 'Legacy Guard Part',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 12,
        'unit_price' => 50,
    ]);

    $user = p4bRoleUser('Area6LegacyUser', array_merge(p4bFullOperatorPermissions(), [
        'charges.view',
        'charges.create',
        'spare_parts.delete',
    ]), isSuperAdmin: true);
    Sanctum::actingAs($user);

    // 1. Reflection proof: zero private write methods exist on AiCrudExecutorService
    $ref = new ReflectionClass(AiCrudExecutorService::class);
    $forbiddenMethods = [
        'executeInsert',
        'executeUpdate',
        'executeDelete',
        'executeSparePartMovements',
        'executeSparePartMovement',
        'reverseWarehouseForDeletedParents',
        'reverseBalancesBySource',
    ];
    foreach ($forbiddenMethods as $method) {
        expect($ref->hasMethod($method))->toBeFalse();
    }

    // 2. Read-only helpers checkPermission() and previewAction() still work cleanly without writing
    /** @var AiCrudExecutorService $legacyService */
    $legacyService = app(AiCrudExecutorService::class);
    expect($legacyService->checkPermission($user, 'spare_parts', 'insert')['allowed'])->toBeTrue();
    $preview = $legacyService->previewAction($user, [
        'operation' => 'insert',
        'table' => 'spare_parts',
        'records' => [['name' => 'Preview Only Part', 'unit_price' => 99]],
    ]);
    expect($preview['ok'])->toBeTrue()
        ->and($preview['executed'])->toBeFalse()
        ->and($preview['estimated_count'])->toBe(1)
        ->and(SparePart::count())->toBe(1);

    // 3. Direct AiCrudExecutorService::executeAction() -> 410 + legacy_crud_blocked audit
    $beforeAudits = AiMutationAuditLog::where('event_type', 'legacy_crud_blocked')->count();
    $directRes = $legacyService->executeAction($user, [
        'operation' => 'insert',
        'table' => 'spare_parts',
        'records' => [['name' => 'Direct Bypass']],
    ]);
    expect($directRes['status'])->toBe(410)
        ->and($directRes['code'])->toBe('legacy_crud_retired')
        ->and($directRes['legacy_retired'])->toBeTrue()
        ->and(AiMutationAuditLog::where('event_type', 'legacy_crud_blocked')->count())->toBe($beforeAudits + 1)
        ->and(SparePart::count())->toBe(1);

    // 4. Bare unfenced JSON action in /api/ai/chat with auto_execute=true -> zero DB writes
    Cache::flush();
    $bareActionJson = json_encode([
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'records' => [['spare_part_id' => $part->id, 'type' => 'stock_out', 'quantity' => 4]],
    ]);
    p4bBindMockLm(array_merge(p4bUnslothDiscoveryResponses(supportsTools: false), [
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => "Executing:\naction-json\n{$bareActionJson}",
                ],
            ]],
        ])),
    ]));

    $chatBare = $this->postJson('/api/ai/chat', [
        'message' => 'Remove 4 units',
        'auto_execute' => true,
    ])->assertOk();
    expect($chatBare->json('action_payload.legacy_retired'))->toBeTrue()
        ->and($chatBare->json('action_payload.executed'))->toBeFalse()
        ->and(SparePartMovement::count())->toBe(0);

    // 5. /api/ai/chat/stream with auto_execute=true (fenced action-json AND bare unfenced JSON) -> zero DB writes
    Cache::flush();
    p4bBindMockLm(array_merge(p4bUnslothDiscoveryResponses(supportsTools: false), [
        new GuzzleResponse(200, ['Content-Type' => 'text/event-stream'], implode('', [
            p4bSseChunk(['content' => "Legacy fenced:\n```action-json\n{$bareActionJson}\n```"], 'stop'),
            "data: [DONE]\n\n",
        ])),
    ]));
    $streamFenced = $this->post('/api/ai/chat/stream', [
        'message' => 'Remove 4 spare parts fenced',
        'auto_execute' => true,
    ])->assertOk();
    $fencedFrames = p4bParseSse($streamFenced->streamedContent());
    $fencedAction = collect($fencedFrames)->firstWhere('event', 'action');
    expect($fencedAction)->not->toBeNull()
        ->and($fencedAction['data']['action_payload']['legacy_retired'] ?? false)->toBeTrue()
        ->and($fencedAction['data']['action_payload']['executed'] ?? true)->toBeFalse()
        ->and(SparePartMovement::count())->toBe(0)
        ->and((float) $part->fresh()->current_stock)->toBe(12.0);
});

it('Area 6b: closes bare unfenced action-json in /api/ai/chat/stream with auto_execute=true and zero DB writes', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $part = SparePart::create([
        'name' => 'Legacy Stream Bare Part',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 12,
        'unit_price' => 50,
    ]);

    $user = p4bRoleUser('Area6bLegacyUser', array_merge(p4bFullOperatorPermissions(), [
        'charges.view',
        'charges.create',
        'spare_parts.delete',
    ]), isSuperAdmin: true);
    Sanctum::actingAs($user);

    $bareActionJson = json_encode([
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'records' => [['spare_part_id' => $part->id, 'type' => 'stock_out', 'quantity' => 4]],
    ]);

    Cache::flush();
    p4bBindMockLm(array_merge(p4bUnslothDiscoveryResponses(supportsTools: false), [
        new GuzzleResponse(200, ['Content-Type' => 'text/event-stream'], implode('', [
            p4bSseChunk(['content' => "Legacy bare:\naction-json\n{$bareActionJson}"], 'stop'),
            "data: [DONE]\n\n",
        ])),
    ]));
    $streamBare = $this->post('/api/ai/chat/stream', [
        'message' => 'Remove 4 spare parts bare',
        'auto_execute' => true,
    ])->assertOk();
    $bareFrames = p4bParseSse($streamBare->streamedContent());
    $bareAction = collect($bareFrames)->firstWhere('event', 'action');
    expect($bareAction)->not->toBeNull()
        ->and($bareAction['data']['action_payload']['legacy_retired'] ?? false)->toBeTrue()
        ->and($bareAction['data']['action_payload']['executed'] ?? true)->toBeFalse()
        ->and(SparePartMovement::count())->toBe(0)
        ->and((float) $part->fresh()->current_stock)->toBe(12.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// AREA 7: Shared SparePartsDomainService & Manual UI parity
// ─────────────────────────────────────────────────────────────────────────────

it('Area 7: enforces shared SparePartsDomainService invariants, warehouse scope, anti-tampering, and manual UI parity across store/update/stock-in/stock-out/adjust', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $actor = p4bRoleUser('Area7Operator', p4bFullOperatorPermissions());
    $otherUser = p4bRoleUser('Area7Other', p4bFullOperatorPermissions());
    $peer = p4bRoleUser('Area7Peer', ['spare_parts.view']);

    Sanctum::actingAs($actor);

    // 1. Manual UI store rejects non-spare_parts warehouses
    foreach ([$deps['companyWarehouse']->id, $deps['thirdPartyWarehouse']->id] as $badWhId) {
        $this->postJson('/api/spare-parts', [
            'name' => 'Wrong WH Manual',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $badWhId,
            'current_stock' => 5,
            'unit_price' => 100,
        ])->assertStatus(422);
    }

    // 2. Manual UI store ignores spoofed created_by, preserves JSON shape, and emits ModelChanged + Notification + AuditLog
    Event::fake([ModelChanged::class]);
    $createRes = $this->postJson('/api/spare-parts', [
        'name' => 'Manual Parity Bearing',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 8,
        'min_stock' => 2,
        'unit_price' => 150,
        'created_by' => $otherUser->id,
    ])->assertStatus(201);

    $createRes->assertJsonStructure(['spare_part' => ['id', 'reference', 'current_stock', 'created_by'], 'message']);
    $partId = (int) $createRes->json('spare_part.id');
    expect((int) $createRes->json('spare_part.created_by'))->toBe($actor->id)
        ->and((float) $createRes->json('spare_part.current_stock'))->toBe(8.0)
        ->and(Event::dispatched(ModelChanged::class)->count())->toBeGreaterThanOrEqual(2)
        ->and(Notification::where('user_id', $peer->id)->where('type', 'SparePart')->count())->toBe(1)
        ->and(AuditLog::where('auditable_type', 'SparePart')->where('auditable_id', $partId)->where('action', 'created')->exists())->toBeTrue();

    // 3. Manual UI update ignores direct current_stock & created_by tampering and enforces warehouse scope
    $this->putJson("/api/spare-parts/{$partId}", [
        'warehouse_id' => $deps['companyWarehouse']->id,
    ])->assertStatus(422);

    $updateRes = $this->putJson("/api/spare-parts/{$partId}", [
        'bin_location' => 'Z1-Z2',
        'current_stock' => 9999,
        'created_by' => $otherUser->id,
    ])->assertStatus(200);
    $updateRes->assertJsonStructure(['spare_part' => ['id', 'bin_location', 'current_stock'], 'message']);
    $part = SparePart::findOrFail($partId);
    expect($part->bin_location)->toBe('Z1-Z2')
        ->and((float) $part->current_stock)->toBe(8.0)
        ->and((int) $part->created_by)->toBe($actor->id);

    // 4. Manual UI stock-in, stock-out, and adjust preserve exact response shapes and movement ledger
    $inRes = $this->postJson("/api/spare-parts/{$partId}/stock-in", [
        'quantity' => 4,
        'unit_cost' => 150,
        'reason' => 'Manual receipt',
    ])->assertStatus(201);
    $inRes->assertJsonStructure(['spare_part', 'movement' => ['id', 'reference', 'stock_before', 'stock_after'], 'message']);
    expect((float) $inRes->json('spare_part.current_stock'))->toBe(12.0);

    $outRes = $this->postJson("/api/spare-parts/{$partId}/stock-out", [
        'quantity' => 5,
        'reason' => 'Manual issue',
    ])->assertStatus(201);
    $outRes->assertJsonStructure(['spare_part', 'movement', 'low_stock_alert', 'message']);
    expect((float) $outRes->json('spare_part.current_stock'))->toBe(7.0);

    $adjRes = $this->postJson("/api/spare-parts/{$partId}/adjust", [
        'type' => 'adjustment',
        'new_stock' => 10,
        'reason' => 'Manual count',
    ])->assertStatus(201);
    $adjRes->assertJsonStructure(['spare_part', 'movement', 'message']);
    expect((float) $adjRes->json('spare_part.current_stock'))->toBe(10.0);

    // 5. SparePartsDomainService ignores caller-supplied created_by / invoice IDs; AI builder rejects them (422)
    /** @var SparePartsDomainService $domain */
    $domain = app(SparePartsDomainService::class);
    $directCreate = $domain->createPart([
        'name' => 'Domain Hardened Part',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 3,
        'unit_price' => 40,
        'created_by' => $otherUser->id,
        'supplier_invoice_id' => 999,
        'client_invoice_id' => 888,
    ], $actor);
    expect((int) $directCreate['spare_part']->created_by)->toBe($actor->id)
        ->and($directCreate['opening_movement']->supplier_invoice_id)->toBeNull()
        ->and($directCreate['opening_movement']->client_invoice_id)->toBeNull();

    foreach (['created_by', 'supplier_invoice_id', 'client_invoice_id'] as $prohibitedKey) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'create_spare_part',
            'payload' => [
                'name' => 'Rejected Spoof Key',
                $prohibitedKey => 123,
            ],
        ])->assertStatus(422);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// AREA 8: Compensating reversal correctness & edge-case guards
// ─────────────────────────────────────────────────────────────────────────────

it('Area 8: enforces all compensating reversal guards (duplicate after soft-delete, recursive REV:*, direct & pivot invoicing, wrong part, insufficient stock, invalid state, direction permissions, and original preservation)', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4bSeedDependencies();
    $fullUser = p4bRoleUser('Area8Full', p4bFullOperatorPermissions());
    $stockInOnly = p4bRoleUser('Area8InOnly', ['ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact', 'spare_parts.view', 'spare_parts.stock_in']);
    $stockOutOnly = p4bRoleUser('Area8OutOnly', ['ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact', 'spare_parts.view', 'spare_parts.stock_out']);

    /** @var SparePartsDomainService $domain */
    $domain = app(SparePartsDomainService::class);

    $partA = SparePart::create([
        'name' => 'Area8 Part A',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 20,
        'unit_price' => 200,
    ]);
    $partB = SparePart::create([
        'name' => 'Area8 Part B',
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 10,
        'unit_price' => 100,
    ]);

    $stockOutMvt = $domain->recordStockOut($partA->fresh(), ['quantity' => 5, 'reason' => 'Work order 1'], $fullUser)['movement'];
    $stockInMvt = $domain->recordStockIn($partA->fresh(), ['quantity' => 10, 'unit_cost' => 250, 'reason' => 'Supplier delivery'], $fullUser)['movement'];

    // 1. Direction-specific permissions enforced
    Sanctum::actingAs($stockInOnly);
    // Reversing stock_in produces negative delta -> requires spare_parts.stock_out -> 403
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $stockInMvt->id, 'reason' => 'Missing stock_out'],
    ])->assertStatus(403);

    Sanctum::actingAs($stockOutOnly);
    // Reversing stock_out produces positive delta -> requires spare_parts.stock_in -> 403
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $stockOutMvt->id, 'reason' => 'Missing stock_in'],
    ])->assertStatus(403);

    // 2. Reverse stockOutMvt properly -> verify original preserved & recursive REV:* rejected
    Sanctum::actingAs($fullUser);
    $revRes = p4bProposeConfirmExecute($this, [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $stockOutMvt->id, 'reason' => 'Wrong part picked'],
    ]);
    $revRes['execute']->assertStatus(200);
    $revMvt = SparePartMovement::findOrFail((int) $revRes['execute']->json('execution_result.movement_id'));
    $origFresh = $stockOutMvt->fresh();

    expect($origFresh->deleted_at)->toBeNull()
        ->and((float) $origFresh->quantity)->toBe(5.0)
        ->and((float) $origFresh->quantity_delta)->toBe(-5.0)
        ->and((float) $origFresh->unit_cost)->toBe(200.0)
        ->and($revMvt->work_order_ref)->toBe('REV:' . $origFresh->reference)
        ->and((float) $revMvt->quantity)->toBe(5.0)
        ->and((float) $revMvt->quantity_delta)->toBe(5.0)
        ->and((float) $revMvt->unit_cost)->toBe(200.0)
        ->and((float) $revMvt->total_cost)->toBe(1000.0);

    // Recursive reversal of REV:* rejected (422)
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $revMvt->id, 'reason' => 'Recursive test'],
    ])->assertStatus(422);

    // Duplicate reversal rejected EVEN AFTER soft-deleting the first reversal
    $revMvt->delete();
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $stockOutMvt->id, 'reason' => 'Duplicate after soft delete'],
    ])->assertStatus(422);
    expect(fn () => $domain->recordCompensatingReversal($stockOutMvt->fresh(), ['reason' => 'Domain dup check'], $fullUser))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    // 3. Pivot-invoiced movement (spare_part_invoice_items) rejected (422)
    $client = \App\Models\Client::create(['name' => 'Area8 Client']);
    $clientInvoice = \App\Models\ClientInvoice::create([
        'date' => now()->toDateString(),
        'client_id' => $client->id,
        'tracking_numbers' => ['CL-SP-01'],
        'type_invoice' => 'local',
    ]);
    $pivotInvoicedMvt = $domain->recordStockOut($partB->fresh(), ['quantity' => 2, 'reason' => 'Client billed'], $fullUser)['movement'];
    DB::table('spare_part_invoice_items')->insert([
        'client_invoice_id' => $clientInvoice->id,
        'spare_part_id' => $partB->id,
        'spare_part_movement_id' => $pivotInvoicedMvt->id,
        'date' => now()->toDateString(),
        'designation' => 'Area8 Part B',
        'unit' => 'pcs',
        'quantity' => 2,
        'unit_price' => 100,
        'total_price' => 200,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $pivotInvoicedMvt->id],
    ])->assertStatus(422);

    // 4. Wrong spare_part_id target rejected at proposal/execution level
    $otherPartMvt = $domain->recordStockIn($partB->fresh(), ['quantity' => 3, 'reason' => 'Part B receipt'], $fullUser)['movement'];

    // Execution-time wrong spare_part_id check
    $wrongTargetProp = p4bProposeConfirmExecute($this, [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $otherPartMvt->id, 'reason' => 'Wrong target test'],
    ], execute: false);
    $tamperPayload = $wrongTargetProp['proposal']->normalized_payload;
    $tamperPayload['spare_part_id'] = $partA->id;
    DB::table('ai_mutation_proposals')->where('id', $wrongTargetProp['proposal']->id)->update([
        'normalized_payload' => json_encode($tamperPayload),
    ]);
    $reloadedWrong = $wrongTargetProp['proposal']->fresh();
    DB::table('ai_mutation_proposals')->where('id', $reloadedWrong->id)->update([
        'proposal_hash' => $reloadedWrong->computeCanonicalHash(),
    ]);
    $reloadedWrong = $reloadedWrong->fresh();
    $this->postJson("/api/ai/mutations/proposals/{$reloadedWrong->uuid}/execute", [
        'proposal_hash' => $reloadedWrong->proposal_hash,
    ])->assertStatus(422);

    // 5. Insufficient stock on stock_in reversal rejected
    // Part A current stock is 30 (20 - 5 + 10 + 5). Drain 25 so current stock = 5 < 10 needed to reverse $stockInMvt
    $domain->recordStockOut($partA->fresh(), ['quantity' => 25, 'reason' => 'Drain stock'], $fullUser);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $stockInMvt->id, 'reason' => 'Insufficient stock test'],
    ])->assertStatus(422);

    // 6. Invalid movement states (zero delta, mismatched quantity vs delta, soft-deleted movement) rejected
    $zeroDeltaMvt = SparePartMovement::create([
        'reference' => 'BA-ZERO-DELTA',
        'spare_part_id' => $partB->id,
        'type' => 'adjustment',
        'quantity' => 2,
        'quantity_delta' => 0,
        'stock_before' => 11,
        'stock_after' => 11,
        'unit_cost' => 100,
        'total_cost' => 0,
        'date' => now()->toDateString(),
    ]);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $zeroDeltaMvt->id],
    ])->assertStatus(422);

    $mismatchMvt = SparePartMovement::create([
        'reference' => 'BE-MISMATCH-QTY',
        'spare_part_id' => $partB->id,
        'type' => 'stock_in',
        'quantity' => 5,
        'quantity_delta' => 2,
        'stock_before' => 11,
        'stock_after' => 13,
        'unit_cost' => 100,
        'total_cost' => 200,
        'date' => now()->toDateString(),
    ]);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $mismatchMvt->id],
    ])->assertStatus(422);

    $softDeletedMvt = $domain->recordStockIn($partB->fresh(), ['quantity' => 1, 'reason' => 'Will soft delete'], $fullUser)['movement'];
    $softDeletedMvt->delete();
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'reverse_spare_part_movement',
        'payload' => ['movement_id' => $softDeletedMvt->id],
    ])->assertStatus(422);
});
