<?php

use App\Events\ModelChanged;
use App\Http\Middleware\CheckPermission;
use App\Jobs\ExecuteAiMutationProposalJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\Charge;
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
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\UnslothClient;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationExecutionService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Mutations\SparePartsMutationCatalog;
use App\Services\Ai\Tools\ProposeSparePartMutationTool;
use App\Services\SpareParts\SparePartsDomainService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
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
function p4cRoleUser(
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
function p4cFullOperatorPermissions(): array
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

function p4cSparePartsWarehouse(string $stockType = 'spare_parts'): Warehouse
{
    return Warehouse::create([
        'name' => 'WH-' . $stockType . '-' . Str::random(5),
        'stock_type' => $stockType,
    ]);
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
function p4cSeedDependencies(): array
{
    $category = SparePartCategory::create([
        'name_fr' => 'P4C Categorie ' . Str::random(4),
        'name_en' => 'P4C Category',
        'name_es' => 'P4C Categoria',
        'code' => 'P4C-' . Str::upper(Str::random(5)),
    ]);

    $supplier = Supplier::create([
        'name' => 'P4C Supplier ' . Str::random(5),
        'payment_delay_days' => 30,
    ]);

    $spareWarehouse = p4cSparePartsWarehouse('spare_parts');
    $companyWarehouse = p4cSparePartsWarehouse('company');
    $thirdPartyWarehouse = p4cSparePartsWarehouse('third_party');

    $section = Section::create([
        'name' => 'P4C Maintenance ' . Str::random(4),
        'daily_price' => 250,
    ]);

    $workforce = Workforce::create([
        'full_name' => 'P4C Technician ' . Str::random(4),
        'matricule' => 'P4C-' . random_int(10000, 99999),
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
 * @param array<string, mixed> $overrides
 */
function p4cSparePart(array $deps, array $overrides = []): SparePart
{
    return SparePart::create(array_merge([
        'name' => 'P4C Part ' . Str::random(6),
        'spare_part_category_id' => $deps['category']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 25,
        'min_stock' => 5,
        'unit_price' => 120,
    ], $overrides));
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p4cRawProposalInput(array $overrides = []): array
{
    return array_merge([
        'module_key' => 'spare_parts',
        'action_name' => 'create_spare_part',
        'operation_type' => 'create',
        'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
        'risk_level' => AiMutationProposal::RISK_MEDIUM,
        'is_bulk' => false,
        'atomicity_mode' => 'all_or_nothing',
        'duplicate_policy' => 'reject',
        'executable' => true,
        'target_count' => 1,
        'target_identifiers' => [['table' => 'spare_parts', 'id' => null]],
        'target_versions' => [],
        'normalized_payload' => ['attributes' => ['name' => 'P4C Draft Part ' . Str::random(4), 'unit_price' => 100]],
        'required_permissions' => ['spare_parts.create'],
    ], $overrides);
}

/**
 * @param array<string, mixed> $overrides
 */
function p4cSeedProposal(User $user, array $overrides = []): AiMutationProposal
{
    $attrs = array_merge(p4cRawProposalInput(), [
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'status' => AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
        'expires_at' => now()->utc()->addMinutes(10),
    ], $overrides);

    $proposal = new AiMutationProposal($attrs);
    $proposal->proposal_hash = $attrs['proposal_hash'] ?? $proposal->computeCanonicalHash();
    $proposal->save();

    return $proposal->fresh();
}

/**
 * @param array<string, mixed> $proposeBody
 * @return array{propose: \Illuminate\Testing\TestResponse, confirm: \Illuminate\Testing\TestResponse, execute: ?\Illuminate\Testing\TestResponse, proposal: AiMutationProposal}
 */
function p4cProposeConfirmExecute(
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
        'acknowledgment_text' => 'Stage 4C certified confirmation',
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
 * Seed a multi-event hash-chained audit trail and return ordered audit IDs.
 *
 * @return array<int, int>
 */
function p4cSeedChain($testCase, User $actor, array $deps): array
{
    Sanctum::actingAs($actor);

    $flow = p4cProposeConfirmExecute($testCase, [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'P4C Chain Part ' . Str::random(5),
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 10,
            'unit_price' => 80,
        ],
    ], execute: true);

    $flow['execute']->assertStatus(200);

    return AiMutationAuditLog::orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
}

/**
 * @param array<int, GuzzleResponse> $responses
 */
function p4cBindMockLm(array $responses): UnslothClient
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

/**
 * @return array<int, GuzzleResponse>
 */
function p4cUnslothDiscoveryResponses(
    bool $supportsTools = false,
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

function p4cSseChunk(array $delta, ?string $finishReason = null, string $model = 'lmstudio-community/Qwen3.8-27B-GGUF'): string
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

// ─────────────────────────────────────────────────────────────────────────────
// SUITE 1: TTL Bypass & Cross-User Conversation / Message IDOR
// ─────────────────────────────────────────────────────────────────────────────

it('Suite 1a: ignores client-supplied expires_at on HTTP proposals and clamps/validates programmatic expires_at', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.proposal_ttl_minutes', 10);
    config()->set('ai_mutations.bulk_proposal_ttl_minutes', 30);

    $frozenNow = Carbon::parse('2026-12-17 10:00:00', 'UTC');
    Carbon::setTestNow($frozenNow);

    $deps = p4cSeedDependencies();
    $user = p4cRoleUser('S1TtlOperator', p4cFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. HTTP POST with far-future expires_at -> server ignores client TTL and sets ~10 minutes from now()
    $httpRes = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'expires_at' => '2099-12-31T23:59:59Z',
        'payload' => [
            'name' => 'P4C TTL Part',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 2,
            'unit_price' => 50,
        ],
    ])->assertStatus(201);

    $httpProposal = AiMutationProposal::where('uuid', $httpRes->json('proposal.uuid'))->firstOrFail();
    $expectedSingleExpiry = $frozenNow->copy()->addMinutes(10);
    expect($httpProposal->expires_at->utc()->equalTo($expectedSingleExpiry))->toBeTrue()
        ->and($httpProposal->expires_at->year)->toBe(2026);

    // 2. Programmatic createDraft() with expires_at 10 years in future -> clamped to configured TTL
    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    $clampedSingle = $proposalService->createDraft($user, p4cRawProposalInput([
        'expires_at' => $frozenNow->copy()->addYears(10)->toIso8601String(),
    ]));
    expect($clampedSingle->expires_at->utc()->equalTo($expectedSingleExpiry))->toBeTrue();

    $clampedBulk = $proposalService->createDraft($user, p4cRawProposalInput([
        'is_bulk' => true,
        'target_count' => 2,
        'expires_at' => $frozenNow->copy()->addYears(10)->toIso8601String(),
    ]));
    expect($clampedBulk->expires_at->utc()->equalTo($frozenNow->copy()->addMinutes(30)))->toBeTrue();

    // 3. Programmatic createDraft() with malformed expires_at throws InvalidArgumentException
    expect(fn () => $proposalService->createDraft($user, p4cRawProposalInput([
        'expires_at' => 'not-a-valid-date',
    ])))->toThrow(InvalidArgumentException::class);
});

it('Suite 1b: rejects cross-user conversation_id and ai_message_id IDOR with HTTP 403, proposal_denied audit, and zero proposal rows', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4cSeedDependencies();
    $attacker = p4cRoleUser('S1Attacker', p4cFullOperatorPermissions());
    $victim = p4cRoleUser('S1Victim', p4cFullOperatorPermissions());

    $attackerConv = AiConversation::create([
        'user_id' => $attacker->id,
        'title' => 'Attacker thread',
    ]);
    $victimConv = AiConversation::create([
        'user_id' => $victim->id,
        'title' => 'Victim thread',
    ]);
    $victimMsg = AiMessage::create([
        'conversation_id' => $victimConv->id,
        'user_id' => $victim->id,
        'role' => 'user',
        'content' => 'Private victim message',
    ]);
    // Even an attacker-authored message inside victim's conversation, or victim message paired with attacker's conversation
    $msgInVictimConv = AiMessage::create([
        'conversation_id' => $victimConv->id,
        'user_id' => $attacker->id,
        'role' => 'user',
        'content' => 'Cross conversation check',
    ]);

    Sanctum::actingAs($attacker);

    $basePayload = [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'P4C IDOR Attempt Part',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 1,
            'unit_price' => 45,
        ],
    ];

    // Case 1: Victim's conversation_id
    $this->postJson('/api/ai/mutations/spare-parts/proposals', array_merge($basePayload, [
        'conversation_id' => $victimConv->id,
    ]))->assertStatus(403)->assertJsonPath('code', 'proposal_denied');

    // Case 2: Victim's ai_message_id alone
    $this->postJson('/api/ai/mutations/spare-parts/proposals', array_merge($basePayload, [
        'ai_message_id' => $victimMsg->id,
    ]))->assertStatus(403)->assertJsonPath('code', 'proposal_denied');

    // Case 3: Victim's conversation_id + message inside victim's conversation
    $this->postJson('/api/ai/mutations/spare-parts/proposals', array_merge($basePayload, [
        'conversation_id' => $victimConv->id,
        'ai_message_id' => $msgInVictimConv->id,
    ]))->assertStatus(403)->assertJsonPath('code', 'proposal_denied');

    // Case 4: Attacker's own conversation_id paired with victim's ai_message_id (mismatched message vs conversation)
    $this->postJson('/api/ai/mutations/spare-parts/proposals', array_merge($basePayload, [
        'conversation_id' => $attackerConv->id,
        'ai_message_id' => $victimMsg->id,
    ]))->assertStatus(403)->assertJsonPath('code', 'proposal_denied');

    expect(AiMutationProposal::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'proposal_denied')->where('actor_user_id', $attacker->id)->count())->toBe(4);
});

// ─────────────────────────────────────────────────────────────────────────────
// SUITE 2: Complete Permission & Scope Matrix (Zero Bypass)
// ─────────────────────────────────────────────────────────────────────────────

it('Suite 2a: enforces zero implicit access to all 6 ai.mutations.* permissions across Role, User, middleware, Guard, and HTTP routes', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4cSeedDependencies();

    $archetypes = [
        'StandardUser' => p4cRoleUser('Standard', [], isSuperAdmin: false),
        'AdminNonSuper' => p4cRoleUser('admin', ['ai_prompt.view', 'spare_parts.manage'], isSuperAdmin: false, uniqueSuffix: false),
        'AdminSuperFlag' => p4cRoleUser('admin-super', ['ai_prompt.view', 'spare_parts.manage'], isSuperAdmin: true, uniqueSuffix: false),
        'SuperAdmin' => p4cRoleUser('super admin', ['ai_prompt.view', 'ai.manage', 'ai.mutations.manage', 'spare_parts.manage'], isSuperAdmin: true, uniqueSuffix: false),
        'AiPromptViewOnly' => p4cRoleUser('PromptViewer', ['ai_prompt.view'], isSuperAdmin: false),
        'WildcardHolder' => p4cRoleUser('WildcardRole', ['*', 'ai.manage', 'ai.mutations.*', 'spare_parts.manage'], isSuperAdmin: false),
    ];

    /** @var AiMutationPermissionGuard $guard */
    $guard = app(AiMutationPermissionGuard::class);
    /** @var CheckPermission $middleware */
    $middleware = app(CheckPermission::class);
    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    $otherActor = p4cRoleUser('AuditOwner', p4cFullOperatorPermissions());
    $otherAudit = app(AiMutationAuditService::class)->record('proposal_draft_created', $otherActor, [
        'module_key' => 'spare_parts',
        'action_name' => 'create_spare_part',
        'permission_granted' => true,
    ]);

    foreach ($archetypes as $label => $user) {
        foreach (Role::AI_MUTATION_PERMISSIONS as $perm) {
            expect($user->role->hasPermission($perm))->toBeFalse("{$label} role leaked {$perm}")
                ->and($user->hasPermission($perm))->toBeFalse("{$label} user leaked {$perm}")
                ->and($user->hasExplicitMutationPermission($perm))->toBeFalse("{$label} explicit check leaked {$perm}")
                ->and($guard->hasMutationPermission($user, $perm))->toBeFalse("{$label} guard leaked {$perm}");

            $req = Request::create('/api/test-s4c-perm', 'GET');
            $req->setUserResolver(fn () => $user);
            $mwResponse = $middleware->handle($req, fn () => response()->json(['ok' => true]), $perm);
            expect($mwResponse->getStatusCode())->toBe(403, "{$label} middleware leaked {$perm}");
        }

        // Seed an own-audit and own-proposal directly to verify confirm/execute/audit HTTP route enforcement
        $ownAudit = app(AiMutationAuditService::class)->record('proposal_denied', $user, [
            'module_key' => 'spare_parts',
            'action_name' => 'create_spare_part',
            'permission_granted' => false,
        ]);

        $seededStaged = p4cSeedProposal($user, [
            'status' => AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
            'expires_at' => now()->utc()->addMinutes(10),
        ]);

        $seededConfirmed = p4cSeedProposal($user, [
            'status' => AiMutationProposal::STATUS_CONFIRMED,
            'confirmed_at' => now()->utc(),
            'acknowledged_at' => now()->utc(),
            'expires_at' => now()->utc()->addMinutes(10),
        ]);

        Sanctum::actingAs($user);

        // /status reports all 6 false
        $this->getJson('/api/ai/mutations/status')
            ->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'permissions' => [
                    'propose' => false,
                    'execute' => false,
                    'bulk' => false,
                    'high_impact' => false,
                    'delete' => false,
                    'view_audit' => false,
                ],
            ]);

        // /spare-parts/proposals -> 403
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'create_spare_part',
            'payload' => [
                'name' => 'Blocked ' . $label,
                'spare_part_category_id' => $deps['category']->id,
                'warehouse_id' => $deps['spareWarehouse']->id,
            ],
        ])->assertStatus(403);

        // /confirm -> 403
        $this->postJson("/api/ai/mutations/proposals/{$seededStaged->uuid}/confirm", [
            'proposal_hash' => $seededStaged->proposal_hash,
            'acknowledged' => true,
        ])->assertStatus(403);

        // /execute -> 403
        $this->postJson("/api/ai/mutations/proposals/{$seededConfirmed->uuid}/execute", [
            'proposal_hash' => $seededConfirmed->proposal_hash,
        ])->assertStatus(403);

        // /audit?actor_user_id=<other> -> can_view_all: false and ONLY own logs
        $auditRes = $this->getJson('/api/ai/mutations/audit?actor_user_id=' . $otherActor->id)->assertStatus(200);
        expect($auditRes->json('can_view_all'))->toBeFalse();
        $returnedActorIds = collect($auditRes->json('logs'))->pluck('actor_user_id')->unique()->values()->all();
        expect($returnedActorIds)->not->toContain($otherActor->id)
            ->and(collect($auditRes->json('logs'))->pluck('id')->all())->toContain($ownAudit->id)
            ->and(collect($auditRes->json('logs'))->pluck('id')->all())->not->toContain($otherAudit->id);

        // Direct guard check on delete permission also false
        expect($guard->canPropose($user, ['operation_type' => 'delete', 'required_permissions' => []])['allowed'])->toBeFalse();
    }

    // Super Admin and Admin WITHOUT view_audit explicitly verified again on audit endpoint
    expect($proposalService)->toBeInstanceOf(AiMutationProposalService::class);
    expect(SparePart::count())->toBe(0);
});

it('Suite 2b: enforces each of the 6 ai.mutations.* permissions individually and rejects prohibited operations even when all permissions are granted', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4cSeedDependencies();
    $part = p4cSparePart($deps, ['current_stock' => 30]);

    /** @var AiMutationPermissionGuard $guard */
    $guard = app(AiMutationPermissionGuard::class);
    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    $allSparePerms = ['spare_parts.view', 'spare_parts.create', 'spare_parts.edit', 'spare_parts.stock_in', 'spare_parts.stock_out', 'spare_parts.delete'];

    // 1. Missing ai.mutations.propose (has other 5) -> 403 on propose
    $noPropose = p4cRoleUser('NoPropose', array_merge($allSparePerms, [
        'ai.mutations.execute', 'ai.mutations.bulk', 'ai.mutations.high_impact', 'ai.mutations.delete', 'ai.mutations.view_audit',
    ]));
    Sanctum::actingAs($noPropose);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'NoPropose Part', 'spare_part_category_id' => $deps['category']->id],
    ])->assertStatus(403);

    // 2. Missing ai.mutations.execute (has propose + other 4) -> propose 201, confirm 403
    $noExecute = p4cRoleUser('NoExecute', array_merge($allSparePerms, [
        'ai.mutations.propose', 'ai.mutations.bulk', 'ai.mutations.high_impact', 'ai.mutations.delete', 'ai.mutations.view_audit',
    ]));
    Sanctum::actingAs($noExecute);
    $stagedNoExec = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'NoExecute Part', 'spare_part_category_id' => $deps['category']->id],
    ])->assertStatus(201);
    $this->postJson('/api/ai/mutations/proposals/' . $stagedNoExec->json('proposal.uuid') . '/confirm', [
        'proposal_hash' => $stagedNoExec->json('proposal.proposal_hash'),
        'acknowledged' => true,
    ])->assertStatus(403)->assertJsonPath('missing_permissions', ['ai.mutations.execute']);

    // 3. Missing ai.mutations.bulk -> 403 on bulk propose
    $noBulk = p4cRoleUser('NoBulk', array_merge($allSparePerms, [
        'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact', 'ai.mutations.delete', 'ai.mutations.view_audit',
    ]));
    Sanctum::actingAs($noBulk);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'BulkDeny 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'BulkDeny 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ])->assertStatus(403);

    // 4. Missing ai.mutations.high_impact -> 403 on high_impact proposal (adjust_spare_part_stock)
    $noHighImpact = p4cRoleUser('NoHighImpact', array_merge($allSparePerms, [
        'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.bulk', 'ai.mutations.delete', 'ai.mutations.view_audit',
    ]));
    Sanctum::actingAs($noHighImpact);
    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'adjust_spare_part_stock',
        'payload' => ['spare_part_id' => $part->id, 'new_stock' => 25, 'reason' => 'High impact gate'],
    ])->assertStatus(403);

    // 5. Missing ai.mutations.delete -> denied on guard for delete operation; granted only with explicit ai.mutations.delete
    $noDelete = p4cRoleUser('NoDelete', array_merge($allSparePerms, [
        'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.bulk', 'ai.mutations.high_impact', 'ai.mutations.view_audit',
    ]));
    $delDenyCheck = $guard->canPropose($noDelete, ['operation_type' => 'delete', 'required_permissions' => []]);
    expect($delDenyCheck['allowed'])->toBeFalse()
        ->and($delDenyCheck['missing_permissions'])->toContain('ai.mutations.delete');

    // 6. Missing ai.mutations.view_audit vs granted ai.mutations.view_audit
    $noViewAudit = p4cRoleUser('NoViewAudit', array_merge($allSparePerms, [
        'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.bulk', 'ai.mutations.high_impact', 'ai.mutations.delete',
    ]));
    $hasViewAudit = p4cRoleUser('HasViewAudit', array_merge($allSparePerms, Role::AI_MUTATION_PERMISSIONS));

    Sanctum::actingAs($noViewAudit);
    $auditDeniedRes = $this->getJson('/api/ai/mutations/audit?actor_user_id=' . $noExecute->id)->assertStatus(200);
    expect($auditDeniedRes->json('can_view_all'))->toBeFalse()
        ->and(collect($auditDeniedRes->json('logs'))->pluck('actor_user_id')->unique()->all())->not->toContain($noExecute->id);

    Sanctum::actingAs($hasViewAudit);
    $auditAllowedRes = $this->getJson('/api/ai/mutations/audit?actor_user_id=' . $noExecute->id)->assertStatus(200);
    expect($auditAllowedRes->json('can_view_all'))->toBeTrue()
        ->and(collect($auditAllowedRes->json('logs'))->pluck('actor_user_id')->unique()->all())->toBe([$noExecute->id]);

    // 7. Even WITH all 6 ai.mutations.* + spare_parts.*, prohibited operations are ALL rejected with zero deletions
    Sanctum::actingAs($hasViewAudit);
    foreach (['hard_delete', 'raw_sql', 'generic_eloquent'] as $prohibitedOp) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'update_spare_part',
            'operation_type' => $prohibitedOp,
            'payload' => ['spare_part_id' => $part->id, 'bin_location' => 'X9'],
        ])->assertStatus(422);

        expect(fn () => $proposalService->createDraft($hasViewAudit, p4cRawProposalInput([
            'operation_type' => $prohibitedOp,
        ])))->toThrow(InvalidArgumentException::class);
    }

    foreach (['delete', 'soft_delete'] as $disallowedDeleteOp) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'update_spare_part',
            'operation_type' => $disallowedDeleteOp,
            'payload' => ['spare_part_id' => $part->id, 'bin_location' => 'X9'],
        ])->assertStatus(422);
    }

    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'force_delete',
        'payload' => ['spare_part_id' => $part->id],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'update_spare_part',
        'payload' => ['spare_part_id' => $part->id, 'force_delete' => true],
    ])->assertStatus(422);

    expect(AiMutationAuditLog::where('event_type', 'prohibited_operation_blocked')->count())->toBeGreaterThanOrEqual(6)
        ->and(SparePart::count())->toBe(1)
        ->and(SparePart::withTrashed()->whereNotNull('deleted_at')->count())->toBe(0);
});

it('Suite 2c: catches permission revocation between propose->confirm, confirm->enqueue, and enqueue->worker execution', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 1);

    $deps = p4cSeedDependencies();
    $part = p4cSparePart($deps, ['current_stock' => 50]);

    // (a) Revoke ai.mutations.execute between propose -> confirm
    $userA = p4cRoleUser('RevokeUserA', p4cFullOperatorPermissions());
    Sanctum::actingAs($userA);
    $stagedA = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'stock_out',
        'payload' => ['spare_part_id' => $part->id, 'quantity' => 5, 'reason' => 'Revoke confirm test'],
    ])->assertStatus(201);

    DB::table('roles')->where('id', $userA->role_id)->update([
        'permissions' => json_encode(array_values(array_diff(p4cFullOperatorPermissions(), ['ai.mutations.execute']))),
    ]);

    $this->postJson('/api/ai/mutations/proposals/' . $stagedA->json('proposal.uuid') . '/confirm', [
        'proposal_hash' => $stagedA->json('proposal.proposal_hash'),
        'acknowledged' => true,
    ])->assertStatus(403)->assertJsonPath('missing_permissions', ['ai.mutations.execute']);

    // (b) Revoke spare_parts.stock_out between confirm -> enqueue
    $userB = p4cRoleUser('RevokeUserB', p4cFullOperatorPermissions());
    Sanctum::actingAs($userB);
    $bulkBody = [
        'action_name' => 'bulk_spare_part_movements',
        'payload' => [
            'items' => [
                ['spare_part_id' => $part->id, 'type' => 'stock_out', 'quantity' => 2, 'reason' => 'Enqueue revoke 1'],
                ['spare_part_id' => $part->id, 'type' => 'stock_out', 'quantity' => 3, 'reason' => 'Enqueue revoke 2'],
            ],
        ],
    ];
    $confirmedB = p4cProposeConfirmExecute($this, $bulkBody, execute: false);

    DB::table('roles')->where('id', $userB->role_id)->update([
        'permissions' => json_encode(array_values(array_diff(p4cFullOperatorPermissions(), ['spare_parts.stock_out']))),
    ]);

    $this->postJson("/api/ai/mutations/proposals/{$confirmedB['proposal']->uuid}/execute", [
        'proposal_hash' => $confirmedB['proposal']->proposal_hash,
        'async' => true,
    ])->assertStatus(403)->assertJsonPath('code', 'execution_denied');

    // (c) Revoke ai.mutations.execute AND spare_parts.stock_out between enqueue -> worker execution
    Queue::fake();
    $userC1 = p4cRoleUser('RevokeUserC1', p4cFullOperatorPermissions());
    Sanctum::actingAs($userC1);
    $queuedC1 = p4cProposeConfirmExecute($this, $bulkBody, execute: true, async: true);
    $queuedC1['execute']->assertStatus(202);

    DB::table('roles')->where('id', $userC1->role_id)->update([
        'permissions' => json_encode(array_values(array_diff(p4cFullOperatorPermissions(), ['ai.mutations.execute']))),
    ]);

    (new ExecuteAiMutationProposalJob((int) $queuedC1['proposal']->id, (int) $userC1->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedC1['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(AiMutationAuditLog::where('proposal_uuid', $queuedC1['proposal']->uuid)->where('event_type', 'execution_denied')->exists())->toBeTrue();

    $userC2 = p4cRoleUser('RevokeUserC2', p4cFullOperatorPermissions());
    Sanctum::actingAs($userC2);
    $queuedC2 = p4cProposeConfirmExecute($this, $bulkBody, execute: true, async: true);
    $queuedC2['execute']->assertStatus(202);

    DB::table('roles')->where('id', $userC2->role_id)->update([
        'permissions' => json_encode(array_values(array_diff(p4cFullOperatorPermissions(), ['spare_parts.stock_out']))),
    ]);

    (new ExecuteAiMutationProposalJob((int) $queuedC2['proposal']->id, (int) $userC2->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedC2['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(AiMutationAuditLog::where('proposal_uuid', $queuedC2['proposal']->uuid)->where('event_type', 'execution_denied')->exists())->toBeTrue()
        ->and((float) $part->fresh()->current_stock)->toBe(50.0)
        ->and(SparePartMovement::count())->toBe(0);
});

it('Suite 2d: rejects all 13 forbidden business modules, enforces spare_parts-only warehouse scope, and verifies read-only tools non-escalation', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = p4cSeedDependencies();
    $part = p4cSparePart($deps);
    $user = p4cRoleUser('ScopeMatrixUser', array_merge(p4cFullOperatorPermissions(), ['charges.create', 'charges.edit']));
    Sanctum::actingAs($user);

    // 1. All 13 forbidden business modules rejected with zero business writes
    $forbiddenModules = [
        'charges',
        'production',
        'shippings',
        'supplier_invoices',
        'client_invoices',
        'supplier_payments',
        'client_payments',
        'warehouse_transfers',
        'suppliers',
        'clients',
        'fish_types',
        'inventories',
        'workforce',
    ];

    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    foreach ($forbiddenModules as $mod) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'module_key' => $mod,
            'action_name' => 'create_spare_part',
            'payload' => ['name' => "Forbidden {$mod}", 'spare_part_category_id' => $deps['category']->id],
        ])->assertStatus(422);

        // Even if a proposal record exists for a forbidden module, attemptExecute blocks it with 403
        $nonPilotProp = $proposalService->proposeAndStage($user, p4cRawProposalInput([
            'module_key' => $mod,
            'action_name' => 'update_' . $mod,
            'executable' => true,
            'required_permissions' => [],
        ]), ['summary' => "Test {$mod}"]);
        $confirmNonPilot = $proposalService->confirmProposal($user, $nonPilotProp, [
            'proposal_hash' => $nonPilotProp->proposal_hash,
            'acknowledged' => true,
        ]);
        expect($confirmNonPilot['ok'])->toBeTrue();

        $execBlock = $proposalService->attemptExecute($user, $nonPilotProp->fresh());
        expect($execBlock['ok'])->toBeFalse()
            ->and($execBlock['status'])->toBe(403)
            ->and($execBlock['executed'])->toBeFalse();
    }

    expect(Charge::count())->toBe(0);

    // 2. Warehouse scope: company & third_party rejected on single create, single update, and bulk create
    foreach ([$deps['companyWarehouse']->id, $deps['thirdPartyWarehouse']->id] as $badWhId) {
        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'create_spare_part',
            'payload' => [
                'name' => 'Bad WH Single Create',
                'spare_part_category_id' => $deps['category']->id,
                'warehouse_id' => $badWhId,
            ],
        ])->assertStatus(422);

        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'update_spare_part',
            'payload' => [
                'spare_part_id' => $part->id,
                'warehouse_id' => $badWhId,
            ],
        ])->assertStatus(422);

        $this->postJson('/api/ai/mutations/spare-parts/proposals', [
            'action_name' => 'bulk_create_spare_parts',
            'payload' => [
                'items' => [
                    ['name' => 'Bad WH Bulk 1', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $badWhId],
                    ['name' => 'Bad WH Bulk 2', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
                ],
            ],
        ])->assertStatus(422);
    }

    // Only spare_parts warehouse accepted on single create, update, and bulk create
    Cache::flush();
    $goodCreate = p4cProposeConfirmExecute($this, [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'Good WH Single Part',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'current_stock' => 4,
            'unit_price' => 90,
        ],
    ]);
    $goodCreate['execute']->assertStatus(200);

    $goodUpdate = p4cProposeConfirmExecute($this, [
        'action_name' => 'update_spare_part',
        'payload' => [
            'spare_part_id' => $part->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'bin_location' => 'R4-B2',
        ],
    ]);
    $goodUpdate['execute']->assertStatus(200);

    $goodBulk = p4cProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'Good WH Bulk 1', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
                ['name' => 'Good WH Bulk 2', 'spare_part_category_id' => $deps['category']->id, 'warehouse_id' => $deps['spareWarehouse']->id],
            ],
        ],
    ]);
    $goodBulk['execute']->assertStatus(200);

    // 3. Read-only tools non-escalation
    /** @var AiToolRegistry $readOnlyRegistry */
    $readOnlyRegistry = app(AiToolRegistry::class);
    $allReadOnlyTools = $readOnlyRegistry->all();
    expect(count($allReadOnlyTools))->toBe(13)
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

    /** @var ProposeSparePartMutationTool $proposalTool */
    $proposalTool = app(ProposeSparePartMutationTool::class);
    expect($proposalTool->isReadOnly())->toBeFalse()
        ->and(fn () => $readOnlyRegistry->register($proposalTool))->toThrow(LogicException::class);

    /** @var AiProposalToolRegistry $proposalRegistry */
    $proposalRegistry = app(AiProposalToolRegistry::class);

    config()->set('ai_mutations.enabled', false);
    expect($proposalRegistry->canExposeTools($user))->toBeFalse();

    config()->set('ai_mutations.enabled', true);
    expect($proposalRegistry->canExposeTools($user))->toBeTrue();

    $withoutPropose = p4cRoleUser('NoProposeTool', ['ai_prompt.view', 'spare_parts.view']);
    expect($proposalRegistry->canExposeTools($withoutPropose))->toBeFalse();

    // ProposeSparePartMutationTool::execute() NEVER directly mutates spare_parts or spare_part_movements
    $partsBeforeTool = SparePart::count();
    $movementsBeforeTool = SparePartMovement::count();

    $toolOut = $proposalTool->execute($user, [
        'action_name' => 'stock_out',
        'payload' => [
            'spare_part_id' => $part->id,
            'quantity' => 5,
            'reason' => 'Tool proposal only',
        ],
        'duplicate_policy' => 'reject',
        'summary' => 'Stage stock out via tool',
    ]);

    expect($toolOut['ok'])->toBeTrue()
        ->and($toolOut['executed'])->toBeFalse()
        ->and($toolOut['awaiting_confirmation'])->toBeTrue()
        ->and(SparePart::count())->toBe($partsBeforeTool)
        ->and(SparePartMovement::count())->toBe($movementsBeforeTool);

    $stagedToolProp = AiMutationProposal::where('uuid', $toolOut['proposal_uuid'])->firstOrFail();
    expect($stagedToolProp->status)->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);
});

// ─────────────────────────────────────────────────────────────────────────────
// SUITE 3: Queue Failure, Crash, Timeout, Deleted Actor, Concurrency & Kill Switch
// ─────────────────────────────────────────────────────────────────────────────

it('Suite 3a: verifies job timeout/retry properties, worker crash failed() deep redaction, and terminal-status immunity', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $jobProbe = new ExecuteAiMutationProposalJob(1, 1);
    $retryAfter = (int) config('queue.connections.database.retry_after');
    expect($jobProbe->tries)->toBe(1)
        ->and($jobProbe->maxExceptions)->toBe(1)
        ->and($jobProbe->timeout)->toBe(60)
        ->and($jobProbe->failOnTimeout)->toBeTrue()
        ->and($jobProbe->timeout)->toBeLessThan($retryAfter);

    $deps = p4cSeedDependencies();
    $user = p4cRoleUser('WorkerFailUser', p4cFullOperatorPermissions());
    Sanctum::actingAs($user);

    $queuedProp = p4cSeedProposal($user, [
        'is_bulk' => true,
        'target_count' => 3,
        'status' => AiMutationProposal::STATUS_QUEUED,
        'confirmed_at' => now()->utc(),
        'acknowledged_at' => now()->utc(),
        'expires_at' => now()->utc()->addMinutes(30),
    ]);

    $executingProp = p4cSeedProposal($user, [
        'is_bulk' => true,
        'target_count' => 3,
        'status' => AiMutationProposal::STATUS_EXECUTING,
        'confirmed_at' => now()->utc(),
        'acknowledged_at' => now()->utc(),
        'expires_at' => now()->utc()->addMinutes(30),
    ]);

    $executedProp = p4cSeedProposal($user, [
        'status' => AiMutationProposal::STATUS_EXECUTED,
        'expires_at' => now()->utc()->addMinutes(10),
    ]);
    $cancelledProp = p4cSeedProposal($user, [
        'status' => AiMutationProposal::STATUS_CANCELLED,
        'expires_at' => now()->utc()->addMinutes(10),
    ]);
    $expiredProp = p4cSeedProposal($user, [
        'status' => AiMutationProposal::STATUS_EXPIRED,
        'expires_at' => now()->utc()->subMinute(),
    ]);

    Event::fake([ModelChanged::class]);
    NotificationFacade::fake();

    $crashException = new RuntimeException('Worker OOM crash Bearer sk-secret-xyz');

    (new ExecuteAiMutationProposalJob((int) $queuedProp->id, (int) $user->id))->failed($crashException);
    (new ExecuteAiMutationProposalJob((int) $executingProp->id, (int) $user->id))->failed($crashException);

    // Terminal statuses must remain untouched and handleWorkerJobFailure returns null
    /** @var AiMutationExecutionService $execService */
    $execService = app(AiMutationExecutionService::class);
    foreach ([$executedProp, $cancelledProp, $expiredProp] as $terminal) {
        $ret = $execService->handleWorkerJobFailure($terminal, $user, 'worker_job_failed', 'Should noop');
        expect($ret)->toBeNull();
        (new ExecuteAiMutationProposalJob((int) $terminal->id, (int) $user->id))->failed($crashException);
    }

    expect($queuedProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and($executingProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and($executedProp->fresh()->status)->toBe(AiMutationProposal::STATUS_EXECUTED)
        ->and($cancelledProp->fresh()->status)->toBe(AiMutationProposal::STATUS_CANCELLED)
        ->and($expiredProp->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED);

    $workerAudits = AiMutationAuditLog::where('event_type', 'execution_worker_failed')->get();
    expect($workerAudits)->toHaveCount(2);
    foreach ($workerAudits as $auditRow) {
        $serialized = json_encode($auditRow->toArray());
        expect($serialized)->not->toContain('sk-secret-xyz');
    }

    Event::assertNotDispatched(ModelChanged::class);
    NotificationFacade::assertNothingSent();
    expect(Notification::count())->toBe(0)
        ->and(SparePart::count())->toBe(0);
    unset($deps);
});

it('Suite 3b: handles soft-deleted or deactivated actor before queued worker execution cleanly', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 1);

    $deps = p4cSeedDependencies();

    Queue::fake();

    // 1. Deactivated actor between enqueue and ExecuteAiMutationProposalJob::handle()
    $deactivatedUser = p4cRoleUser('DeactivatedActor', p4cFullOperatorPermissions());
    Sanctum::actingAs($deactivatedUser);
    $resDeactivated = p4cProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'Deact Part 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'Deact Part 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $resDeactivated['execute']->assertStatus(202);

    $deactivatedUser->is_active = false;
    $deactivatedUser->save();

    // 2. Soft-deleted actor between enqueue and ExecuteAiMutationProposalJob::handle()
    $deletedUser = p4cRoleUser('SoftDeletedActor', p4cFullOperatorPermissions());
    Sanctum::actingAs($deletedUser);
    $resDeleted = p4cProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'SoftDel Part 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'SoftDel Part 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $resDeleted['execute']->assertStatus(202);

    $deletedUser->delete();

    Event::fake([ModelChanged::class]);

    /** @var AiMutationExecutionService $execService */
    $execService = app(AiMutationExecutionService::class);
    (new ExecuteAiMutationProposalJob((int) $resDeactivated['proposal']->id, (int) $deactivatedUser->id))->handle($execService);
    (new ExecuteAiMutationProposalJob((int) $resDeleted['proposal']->id, (int) $deletedUser->id))->handle($execService);

    expect($resDeactivated['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and($resDeleted['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(AiMutationAuditLog::where('proposal_uuid', $resDeactivated['proposal']->uuid)->where('event_type', 'execution_denied')->exists())->toBeTrue()
        ->and(AiMutationAuditLog::where('proposal_uuid', $resDeleted['proposal']->uuid)->where('event_type', 'execution_denied')->exists())->toBeTrue()
        ->and(SparePart::count())->toBe(0);

    Event::assertNotDispatched(ModelChanged::class);
});

it('Suite 3c: enforces kill switch lifecycle across enqueue, queued worker, sync execute, mid-chunk rollback, and expiry/GET idempotency', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 1);
    config()->set('ai_mutations.bulk_chunk_size', 2);

    $deps = p4cSeedDependencies();
    $user = p4cRoleUser('KillSwitchUser', p4cFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Kill switch OFF before enqueue -> 423
    $confirmForEnqueue = p4cProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'KS Enqueue 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'KS Enqueue 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: false);

    config()->set('ai_mutations.enabled', false);
    $this->postJson("/api/ai/mutations/proposals/{$confirmForEnqueue['proposal']->uuid}/execute", [
        'proposal_hash' => $confirmForEnqueue['proposal']->proposal_hash,
        'async' => true,
    ])->assertStatus(423)->assertJsonPath('code', 'kill_switch_blocked');

    // 2. Kill switch OFF before sync execute -> 423
    config()->set('ai_mutations.enabled', true);
    $confirmForSync = p4cProposeConfirmExecute($this, [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'KS Sync Part',
            'spare_part_category_id' => $deps['category']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
        ],
    ], execute: false);

    Event::fake([ModelChanged::class]);
    config()->set('ai_mutations.enabled', false);
    $this->postJson("/api/ai/mutations/proposals/{$confirmForSync['proposal']->uuid}/execute", [
        'proposal_hash' => $confirmForSync['proposal']->proposal_hash,
    ])->assertStatus(423)->assertJsonPath('code', 'kill_switch_blocked');
    Event::assertNotDispatched(ModelChanged::class);

    // 3. Kill switch OFF while queued -> STATUS_FAILED + kill_switch_blocked, zero writes/broadcasts
    config()->set('ai_mutations.enabled', true);
    Queue::fake();
    $queuedFlow = p4cProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'KS Queued 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'KS Queued 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $queuedFlow['execute']->assertStatus(202);

    Event::fake([ModelChanged::class]);
    config()->set('ai_mutations.enabled', false);
    (new ExecuteAiMutationProposalJob((int) $queuedFlow['proposal']->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(AiMutationAuditLog::where('proposal_uuid', $queuedFlow['proposal']->uuid)->where('event_type', 'kill_switch_blocked')->exists())->toBeTrue()
        ->and(SparePart::count())->toBe(0)
        ->and(Notification::count())->toBe(0);
    Event::assertNotDispatched(ModelChanged::class, fn (ModelChanged $e): bool => $e->model !== 'AiMutationProposal');

    // 4. Kill switch OFF mid-chunk during bulk execution -> atomic rollback, zero partial rows, zero broadcasts
    config()->set('ai_mutations.enabled', true);
    $midChunkFlow = p4cProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'KS Mid 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'KS Mid 2', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'KS Mid 3', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'KS Mid 4', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $midChunkFlow['execute']->assertStatus(202);

    Event::fake([ModelChanged::class]);
    $midArmed = true;
    $midCreatedCount = 0;
    SparePart::creating(function () use (&$midArmed, &$midCreatedCount): void {
        if (!$midArmed) {
            return;
        }
        $midCreatedCount++;
        if ($midCreatedCount === 2) {
            config()->set('ai_mutations.enabled', false);
        }
    });

    try {
        (new ExecuteAiMutationProposalJob((int) $midChunkFlow['proposal']->id, (int) $user->id))
            ->handle(app(AiMutationExecutionService::class));
    } finally {
        $midArmed = false;
    }

    expect($midChunkFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(SparePart::count())->toBe(0)
        ->and(Notification::count())->toBe(0)
        ->and(AiMutationAuditLog::where('proposal_uuid', $midChunkFlow['proposal']->uuid)->where('event_type', 'kill_switch_blocked')->exists())->toBeTrue();
    Event::assertNotDispatched(ModelChanged::class, fn (ModelChanged $e): bool => $e->model !== 'AiMutationProposal');

    // 5. Repeated expireProposal() calls do NOT throw LogicException; GET transitions expired CONFIRMED->EXPIRED, but NOT QUEUED
    config()->set('ai_mutations.enabled', true);
    Carbon::setTestNow(Carbon::parse('2026-12-17 12:00:00', 'UTC'));

    $confirmedExpiring = p4cProposeConfirmExecute($this, [
        'action_name' => 'create_spare_part',
        'payload' => ['name' => 'Expiring Confirmed Part', 'spare_part_category_id' => $deps['category']->id],
    ], execute: false);

    $queuedExpiring = p4cProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_spare_parts',
        'payload' => [
            'items' => [
                ['name' => 'Expiring Queued 1', 'spare_part_category_id' => $deps['category']->id],
                ['name' => 'Expiring Queued 2', 'spare_part_category_id' => $deps['category']->id],
            ],
        ],
    ], execute: true, async: true);
    $queuedExpiring['execute']->assertStatus(202);

    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);
    $draftExp = $proposalService->proposeAndStage($user, p4cRawProposalInput());

    // Advance past both single (10m) and bulk (30m) TTLs
    Carbon::setTestNow(Carbon::parse('2026-12-17 12:45:00', 'UTC'));

    $firstExpAudit = $proposalService->expireProposal($draftExp, $user);
    $secondExpAudit = $proposalService->expireProposal($draftExp->fresh(), $user);
    expect($draftExp->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED)
        ->and($secondExpAudit->id)->toBe($firstExpAudit->id);

    // GET on expired executable CONFIRMED -> transitions to STATUS_EXPIRED
    $getConfirmed = $this->getJson("/api/ai/mutations/proposals/{$confirmedExpiring['proposal']->uuid}")->assertStatus(200);
    expect($getConfirmed->json('proposal.status'))->toBe(AiMutationProposal::STATUS_EXPIRED)
        ->and($confirmedExpiring['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED);

    // GET on expired QUEUED -> NOT auto-expired by GET reads
    $getQueued = $this->getJson("/api/ai/mutations/proposals/{$queuedExpiring['proposal']->uuid}")->assertStatus(200);
    expect($getQueued->json('proposal.status'))->toBe(AiMutationProposal::STATUS_QUEUED)
        ->and($queuedExpiring['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_QUEUED);
});

// ─────────────────────────────────────────────────────────────────────────────
// SUITE 4: Audit Full-Chain Verification, External Signed Anchoring & CLI Commands
// ─────────────────────────────────────────────────────────────────────────────

it('Suite 4a: verifies full hash chain across all 6 tamper modes and signed external anchoring (tail truncation, full DBA rewrite, forged signature)', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.audit_anchor_key', 'p4c-cert-anchor-key-2026');

    $deps = p4cSeedDependencies();
    $actor = p4cRoleUser('ChainAuditUser', p4cFullOperatorPermissions());
    $orderedIds = p4cSeedChain($this, $actor, $deps);

    expect(count($orderedIds))->toBeGreaterThanOrEqual(6);

    /** @var AiMutationAuditService $auditService */
    $auditService = app(AiMutationAuditService::class);

    // Clean full-chain verification with chunkSize: 2
    $cleanCheck = $auditService->verifyFullHashChain(chunkSize: 2);
    expect($cleanCheck['ok'])->toBeTrue()
        ->and($cleanCheck['mode'])->toBe('full')
        ->and($cleanCheck['checked'])->toBe(count($orderedIds))
        ->and($cleanCheck['errors'])->toBeEmpty();

    // Create external signed checkpoint BEFORE tampering
    $checkpoint = $auditService->createChainHeadCheckpoint();
    expect($auditService->verifyCheckpointSignature($checkpoint))->toBeTrue();

    $anchoredImmediate = $auditService->verifyFullHashChain(2, $checkpoint);
    expect($anchoredImmediate['ok'])->toBeTrue()
        ->and($anchoredImmediate['anchor_verified'])->toBeTrue();

    // Append more rows after checkpoint -> checkpoint still verifies cleanly
    $extraAudit = $auditService->record('proposal_previewed', $actor, [
        'module_key' => 'spare_parts',
        'action_name' => 'create_spare_part',
        'permission_granted' => true,
        'result_status' => 'ok',
    ]);
    $anchoredAfterAppend = $auditService->verifyFullHashChain(2, $checkpoint);
    expect($anchoredAfterAppend['ok'])->toBeTrue()
        ->and($anchoredAfterAppend['anchor_verified'])->toBeTrue()
        ->and($anchoredAfterAppend['checked'])->toBe(count($orderedIds) + 1);

    // Tampered checkpoint signature -> anchor_signature_invalid
    $forgedCheckpoint = $checkpoint;
    $forgedCheckpoint['signature'] = str_repeat('a', 64);
    expect($auditService->verifyCheckpointSignature($forgedCheckpoint))->toBeFalse();
    $forgedRes = $auditService->verifyFullHashChain(2, $forgedCheckpoint);
    expect($forgedRes['ok'])->toBeFalse()
        ->and($forgedRes['anchor_verified'])->toBeFalse()
        ->and(collect($forgedRes['errors'])->pluck('issue')->all())->toContain('anchor_signature_invalid');

    // Tail truncation: delete newest rows from checkpoint head onward -> anchor_tail_truncated
    $headIdAtCheckpoint = (int) $checkpoint['head_id'];
    DB::table('ai_mutation_audit_logs')->where('id', '>=', $headIdAtCheckpoint)->delete();
    $truncatedRes = $auditService->verifyFullHashChain(2, $checkpoint);
    expect($truncatedRes['ok'])->toBeFalse()
        ->and($truncatedRes['anchor_verified'])->toBeFalse()
        ->and(collect($truncatedRes['errors'])->pluck('issue')->all())->toContain('anchor_tail_truncated');

    // Fresh DB chain for the 6 tamper modes + DBA full-table rewrite test
    DB::table('ai_mutation_audit_logs')->delete();
    $freshIds = p4cSeedChain($this, $actor, $deps);
    $freshCheckpoint = $auditService->createChainHeadCheckpoint();

    $firstId = $freshIds[0];
    $midId = $freshIds[(int) floor(count($freshIds) / 2)];
    $lastId = $freshIds[count($freshIds) - 1];

    // Mode 1: modified payload -> entry_hash_mismatch
    $origErr = DB::table('ai_mutation_audit_logs')->where('id', $lastId)->value('error_message');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['error_message' => 'TAMPERED PAYLOAD']);
    $m1 = $auditService->verifyFullHashChain(2);
    expect($m1['ok'])->toBeFalse()
        ->and(collect($m1['errors'])->pluck('issue')->all())->toContain('entry_hash_mismatch');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['error_message' => $origErr]);

    // Mode 2: broken prev_hash -> prev_hash_mismatch
    $origPrev = DB::table('ai_mutation_audit_logs')->where('id', $lastId)->value('prev_hash');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['prev_hash' => str_repeat('b', 64)]);
    $m2 = $auditService->verifyFullHashChain(2);
    expect($m2['ok'])->toBeFalse()
        ->and(collect($m2['errors'])->pluck('issue')->all())->toContain('prev_hash_mismatch');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['prev_hash' => $origPrev]);

    // Mode 3: reordered timestamps -> timestamp_order_anomaly
    $origCreated = DB::table('ai_mutation_audit_logs')->where('id', $lastId)->value('created_at');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['created_at' => '2020-01-01 00:00:00']);
    $m3 = $auditService->verifyFullHashChain(2);
    expect($m3['ok'])->toBeFalse()
        ->and(collect($m3['errors'])->pluck('issue')->all())->toContain('timestamp_order_anomaly');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['created_at' => $origCreated]);

    // Mode 4: malformed entry_hash -> invalid_entry_hash
    $origHash = DB::table('ai_mutation_audit_logs')->where('id', $lastId)->value('entry_hash');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['entry_hash' => 'not-a-hex-sha256']);
    $m4 = $auditService->verifyFullHashChain(2);
    expect($m4['ok'])->toBeFalse()
        ->and(collect($m4['errors'])->pluck('issue')->all())->toContain('invalid_entry_hash');
    DB::table('ai_mutation_audit_logs')->where('id', $lastId)->update(['entry_hash' => $origHash]);

    // Mode 5 & 6: DBA full-table rewrite + re-hash -> DB chain passes alone, FAILS against external anchor (anchor_hash_mismatch)
    DB::table('ai_mutation_audit_logs')->where('id', $firstId)->update(['error_message' => 'DBA silent rewrite']);
    $runningPrev = null;
    foreach (AiMutationAuditLog::orderBy('id')->get() as $row) {
        $rehashed = $auditService->computeCanonicalEntryHash([
            'audit_ref' => $row->audit_ref,
            'proposal_id' => $row->proposal_id,
            'proposal_uuid' => $row->proposal_uuid,
            'proposal_hash' => $row->proposal_hash,
            'agent_run_id' => $row->agent_run_id,
            'idempotency_key' => $row->idempotency_key,
            'event_type' => $row->event_type,
            'actor_user_id' => $row->actor_user_id,
            'actor_name' => $row->actor_name,
            'actor_role' => $row->actor_role,
            'permission_fingerprint' => $row->permission_fingerprint,
            'permissions_checked' => $row->permissions_checked,
            'permission_granted' => $row->permission_granted,
            'module_key' => $row->module_key,
            'action_name' => $row->action_name,
            'domain_service' => $row->domain_service,
            'target_type' => $row->target_type,
            'target_id' => $row->target_id,
            'target_count' => $row->target_count,
            'before_snapshot' => $row->before_snapshot,
            'after_snapshot' => $row->after_snapshot,
            'result_status' => $row->result_status,
            'result_summary' => $row->result_summary,
            'error_message' => $row->error_message,
            'client_ip' => $row->client_ip,
            'user_agent_hash' => $row->user_agent_hash,
            'retention_until' => $row->retention_until,
            'prev_hash' => $runningPrev,
            'created_at' => $row->created_at,
        ]);
        DB::table('ai_mutation_audit_logs')->where('id', $row->id)->update([
            'prev_hash' => $runningPrev,
            'entry_hash' => $rehashed,
        ]);
        $runningPrev = $rehashed;
    }

    expect($auditService->verifyFullHashChain(2)['ok'])->toBeTrue();
    $dbaRewriteCheck = $auditService->verifyFullHashChain(2, $freshCheckpoint);
    expect($dbaRewriteCheck['ok'])->toBeFalse()
        ->and($dbaRewriteCheck['anchor_verified'])->toBeFalse()
        ->and(collect($dbaRewriteCheck['errors'])->pluck('issue')->all())->toContain('anchor_hash_mismatch');

    // Deleted middle row -> prev_hash_mismatch
    DB::table('ai_mutation_audit_logs')->where('id', $midId)->delete();
    $mMidDel = $auditService->verifyFullHashChain(2);
    expect($mMidDel['ok'])->toBeFalse()
        ->and(collect($mMidDel['errors'])->pluck('issue')->all())->toContain('prev_hash_mismatch');

    // Deleted first row -> prev_hash_expected_null
    DB::table('ai_mutation_audit_logs')->where('id', $firstId)->delete();
    $mFirstDel = $auditService->verifyFullHashChain(2);
    expect($mFirstDel['ok'])->toBeFalse()
        ->and(collect($mFirstDel['errors'])->pluck('issue')->all())->toContain('prev_hash_expected_null');

    unset($extraAudit);
});

it('Suite 4b: verifies ai:verify-mutation-audit and ai:prune-mutation-exports Artisan CLI commands', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.audit_anchor_key', 'p4c-cli-anchor-key');

    $deps = p4cSeedDependencies();
    $actor = p4cRoleUser('CliAuditUser', p4cFullOperatorPermissions());
    $ids = p4cSeedChain($this, $actor, $deps);

    $tempAnchorPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p4c_anchor_' . Str::random(8) . '.json';
    $forgedAnchorPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p4c_forged_' . Str::random(8) . '.json';

    try {
        // 1. Export anchor via CLI -> exit 0, ok: true
        $exportExit = Artisan::call('ai:verify-mutation-audit', [
            '--json' => true,
            '--export-anchor' => $tempAnchorPath,
        ]);
        $exportJson = json_decode(Artisan::output(), true);
        expect($exportExit)->toBe(0)
            ->and($exportJson['ok'] ?? false)->toBeTrue()
            ->and(is_file($tempAnchorPath))->toBeTrue();

        // 2. Verify against exported anchor -> exit 0, anchor_verified: true
        $verifyExit = Artisan::call('ai:verify-mutation-audit', [
            '--json' => true,
            '--verify-anchor' => $tempAnchorPath,
        ]);
        $verifyJson = json_decode(Artisan::output(), true);
        expect($verifyExit)->toBe(0)
            ->and($verifyJson['ok'] ?? false)->toBeTrue()
            ->and($verifyJson['anchor_verified'] ?? false)->toBeTrue();

        // 3. Forged anchor file -> exit 1
        $forgedData = json_decode((string) file_get_contents($tempAnchorPath), true);
        $forgedData['signature'] = str_repeat('0', 64);
        file_put_contents($forgedAnchorPath, json_encode($forgedData));

        $forgedExit = Artisan::call('ai:verify-mutation-audit', [
            '--json' => true,
            '--verify-anchor' => $forgedAnchorPath,
        ]);
        $forgedJson = json_decode(Artisan::output(), true);
        expect($forgedExit)->toBe(1)
            ->and($forgedJson['ok'] ?? true)->toBeFalse()
            ->and($forgedJson['anchor_verified'] ?? true)->toBeFalse();

        // 4. DB tampering -> exit 1
        DB::table('ai_mutation_audit_logs')->where('id', end($ids))->update(['error_message' => 'CLI TAMPER']);
        $tamperedExit = Artisan::call('ai:verify-mutation-audit', [
            '--json' => true,
            '--verify-anchor' => $tempAnchorPath,
        ]);
        $tamperedJson = json_decode(Artisan::output(), true);
        expect($tamperedExit)->toBe(1)
            ->and($tamperedJson['ok'] ?? true)->toBeFalse();
    } finally {
        @unlink($tempAnchorPath);
        @unlink($forgedAnchorPath);
    }

    // 5. ai:prune-mutation-exports on fake local disk with stale (>24h), fresh, and .gitignore
    Storage::fake('local');
    $diskName = (string) config('ai_mutations.failed_row_export.disk', 'local');
    $exportDir = trim((string) config('ai_mutations.failed_row_export.directory', 'private/ai_mutation_exports'), '/');
    $disk = Storage::disk($diskName);

    $gitignorePath = "{$exportDir}/.gitignore";
    $stalePath = "{$exportDir}/stale_export.csv";
    $freshPath = "{$exportDir}/fresh_export.csv";

    $disk->put($gitignorePath, "*\n!.gitignore\n");
    $disk->put($stalePath, "row,error\n1,stale\n");
    $disk->put($freshPath, "row,error\n2,fresh\n");

    touch($disk->path($stalePath), now()->subHours(30)->getTimestamp());
    touch($disk->path($gitignorePath), now()->subHours(48)->getTimestamp());
    touch($disk->path($freshPath), now()->subHours(2)->getTimestamp());

    $pruneExit = Artisan::call('ai:prune-mutation-exports');
    expect($pruneExit)->toBe(0)
        ->and($disk->exists($stalePath))->toBeFalse()
        ->and($disk->exists($freshPath))->toBeTrue()
        ->and($disk->exists($gitignorePath))->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// SUITE 5: Legacy Path Retirement & Zero-Bypass Inventory
// ─────────────────────────────────────────────────────────────────────────────

it('Suite 5: verifies legacy AI CRUD path retirement, chat/stream zero-write guarantees, manual spare-parts UI parity, and read-only audit routes', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    // 1. ReflectionClass(AiCrudExecutorService): ZERO legacy write methods
    $reflection = new ReflectionClass(AiCrudExecutorService::class);
    $methodNames = array_map(fn (ReflectionMethod $m): string => $m->getName(), $reflection->getMethods());
    $retiredMethods = [
        'executeInsert',
        'executeUpdate',
        'executeDelete',
        'executeSparePartMovements',
        'reverseBalancesBySource',
        'reverseWarehouseForDeletedParents',
    ];
    foreach ($retiredMethods as $retired) {
        expect($methodNames)->not->toContain($retired);
    }

    // 2. Router inspection: exactly 1 route starting with api/ai/mutations/audit and zero write methods on audit routes
    $auditRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/ai/mutations/audit'))
        ->values();

    expect($auditRoutes)->toHaveCount(1);
    foreach ($auditRoutes as $route) {
        $methods = $route->methods();
        expect($methods)->toContain('GET')
            ->and($methods)->not->toContain('POST')
            ->and($methods)->not->toContain('PUT')
            ->and($methods)->not->toContain('PATCH')
            ->and($methods)->not->toContain('DELETE');
    }

    // 3. POST /api/ai/actions/execute -> 410 + /api/ai/chat & /api/ai/chat/stream with auto_execute: true -> zero writes
    $deps = p4cSeedDependencies();
    $part = p4cSparePart($deps, ['current_stock' => 20]);
    $user = p4cRoleUser('LegacySuiteUser', array_merge(p4cFullOperatorPermissions(), [
        'spare_parts.delete',
        'charges.create',
    ]), isSuperAdmin: true);
    Sanctum::actingAs($user);

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'operation' => 'insert',
            'table' => 'spare_parts',
            'records' => [['name' => 'Retired Legacy Part', 'unit_price' => 55]],
        ],
    ])->assertStatus(410)->assertJson([
        'ok' => false,
        'executed' => false,
        'code' => 'legacy_crud_retired',
        'legacy_retired' => true,
    ]);

    $legacyActionJson = json_encode([
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'records' => [[
            'spare_part_id' => $part->id,
            'type' => 'stock_out',
            'quantity' => 5,
            'reason' => 'Suite 5 chat bypass check',
        ]],
    ]);

    // /api/ai/chat with fenced action-json + auto_execute: true
    p4cBindMockLm(array_merge(p4cUnslothDiscoveryResponses(false), [
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => "Legacy:\n```action-json\n{$legacyActionJson}\n```",
                ],
            ]],
        ])),
    ]));

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Sortie 5 pieces courroie',
        'auto_execute' => true,
    ])->assertOk();
    expect($chatRes->json('action_payload.executed'))->toBeFalse()
        ->and($chatRes->json('action_payload.legacy_retired'))->toBeTrue();

    // /api/ai/chat/stream with fenced action-json + auto_execute: true
    Cache::flush();
    p4cBindMockLm(array_merge(p4cUnslothDiscoveryResponses(false), [
        new GuzzleResponse(200, ['Content-Type' => 'text/event-stream'], implode('', [
            p4cSseChunk(['content' => "Fenced stream:\n```action-json\n{$legacyActionJson}\n```"], 'stop'),
            "data: [DONE]\n\n",
        ])),
    ]));
    $streamFenced = $this->post('/api/ai/chat/stream', [
        'message' => 'Sortie 5 pieces courroie fenced',
        'auto_execute' => true,
    ])->assertOk();
    $streamFenced->streamedContent();

    // /api/ai/chat/stream with bare unfenced action-json + auto_execute: true
    Cache::flush();
    p4cBindMockLm(array_merge(p4cUnslothDiscoveryResponses(false), [
        new GuzzleResponse(200, ['Content-Type' => 'text/event-stream'], implode('', [
            p4cSseChunk(['content' => $legacyActionJson], 'stop'),
            "data: [DONE]\n\n",
        ])),
    ]));
    $streamBare = $this->post('/api/ai/chat/stream', [
        'message' => 'Sortie 5 pieces courroie bare',
        'auto_execute' => true,
    ])->assertOk();
    $streamBare->streamedContent();

    expect(SparePart::count())->toBe(1)
        ->and(SparePartMovement::count())->toBe(0)
        ->and((float) $part->fresh()->current_stock)->toBe(20.0);

    // 4. Manual UI POST /api/spare-parts + POST /api/spare-parts/{id}/stock-in still succeeds (201 / 200)
    $manualCreate = $this->postJson('/api/spare-parts', [
        'name' => 'Manual Certified Bearing',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['spareWarehouse']->id,
        'current_stock' => 6,
        'min_stock' => 2,
        'unit_price' => 140,
    ]);
    expect(in_array($manualCreate->getStatusCode(), [200, 201], true))->toBeTrue();

    $createdId = (int) $manualCreate->json('spare_part.id');
    $manualStockIn = $this->postJson("/api/spare-parts/{$createdId}/stock-in", [
        'quantity' => 4,
        'unit_cost' => 145,
        'reason' => 'Manual UI receipt',
    ]);
    expect(in_array($manualStockIn->getStatusCode(), [200, 201], true))->toBeTrue()
        ->and((float) $manualStockIn->json('spare_part.current_stock'))->toBe(10.0);
});
