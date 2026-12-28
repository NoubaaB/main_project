<?php

use App\Models\AiTrigger;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use App\Services\Ai\AiTriggerEvaluatorService;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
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
 * Create a test user with an isolated role and exact explicit permissions.
 *
 * @param array<int, string> $permissions
 */
function segRbacUser(
    string $name,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true
): User {
    $role = Role::create([
        'name' => $name . 'Role_' . Str::random(6),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'name' => $name,
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Bind a localhost-only mocked UnslothClient (zero live network / zero LAN IP).
 *
 * @param array<int, GuzzleResponse> $responses
 */
function segRbacBindMockLm(array $responses = []): UnslothClient
{
    $defaultResponses = !empty($responses) ? $responses : [
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
            ]],
        ])),
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_tools' => false,
            'is_vision' => false,
            'supports_reasoning' => false,
            'context_length' => 124672,
            'max_context_length' => 262144,
        ])),
    ];

    $mock = new MockHandler($defaultResponses);
    $stack = HandlerStack::create($mock);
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

    return $lm;
}

/**
 * Seed a minimal active AiTrigger owned by the given user for route testing.
 */
function segRbacSeedTrigger(User $owner, string $title = 'Seeded Weight Trigger'): AiTrigger
{
    return AiTrigger::create([
        'user_id' => $owner->id,
        'title' => $title,
        'target_table' => 'charges',
        'model_name' => 'Charge',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'date_column' => 'date',
        'operator' => '>=',
        'threshold' => 10000,
        'route_path' => '/charges/list_charge',
        'permission_key' => 'charges.view',
        'is_active' => true,
        'cooldown_minutes' => 60,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Role::isExplicitOptInPermission() & Role::hasPermission() zero-bypass invariants
// ─────────────────────────────────────────────────────────────────────────────

test('Role::isExplicitOptInPermission returns true for all 7 new segment keys and all 7 business knowledge keys, and false for ai_prompt.view and ai.manage', function () {
    $newSegmentKeys = [
        'ai.chat.view',
        'ai.triggers.view',
        'ai.triggers.create',
        'ai.triggers.edit',
        'ai.triggers.delete',
        'ai.proactive.view',
        'ai.proactive.run',
    ];

    $businessKnowledgeKeys = [
        'ai.business_knowledge.view',
        'ai.business_knowledge.use',
        'ai.business_knowledge.create',
        'ai.business_knowledge.edit',
        'ai.business_knowledge.test',
        'ai.business_knowledge.approve',
        'ai.business_knowledge.archive',
    ];

    foreach ($newSegmentKeys as $key) {
        expect(Role::isExplicitOptInPermission($key))->toBeTrue("Expected {$key} to be explicit opt-in")
            ->and(Role::EXPLICIT_OPT_IN_PERMISSIONS)->toContain($key)
            ->and(Role::allPermissionKeys())->toContain($key);
    }

    foreach ($businessKnowledgeKeys as $key) {
        expect(Role::isExplicitOptInPermission($key))->toBeTrue("Expected {$key} to be explicit opt-in")
            ->and(Role::EXPLICIT_OPT_IN_PERMISSIONS)->toContain($key)
            ->and(Role::allPermissionKeys())->toContain($key);
    }

    // Legacy / non-explicit keys must remain false
    expect(Role::isExplicitOptInPermission('ai_prompt.view'))->toBeFalse()
        ->and(Role::isExplicitOptInPermission('ai.manage'))->toBeFalse();

    // Super Admin with empty permissions and role with wildcard *.manage get ZERO bypass on any explicit key
    $bareSuperAdminRole = Role::create([
        'name' => 'BareSuperAdmin_' . Str::random(6),
        'is_super_admin' => true,
        'permissions' => [],
    ]);

    $wildcardRole = Role::create([
        'name' => 'WildcardAiRole_' . Str::random(6),
        'is_super_admin' => true,
        'permissions' => ['ai.manage', 'ai_prompt.manage', 'ai_triggers.manage', 'ai_proactive.manage', 'users.manage'],
    ]);

    foreach (array_merge($newSegmentKeys, $businessKnowledgeKeys) as $key) {
        expect($bareSuperAdminRole->hasPermission($key))->toBeFalse("Super Admin must not bypass {$key}")
            ->and($wildcardRole->hasPermission($key))->toBeFalse("Wildcard *.manage must not bypass {$key}");
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. GET /api/ai/segments/capabilities matrix across every role combination
// ─────────────────────────────────────────────────────────────────────────────

test('GET /api/ai/segments/capabilities returns exact fresh-DB booleans across every role combination with zero Admin bypass', function () {
    // Unauthenticated -> 401
    $this->getJson('/api/ai/segments/capabilities')->assertStatus(401);

    $matrix = [
        [
            'label' => 'Bare Super Admin (permissions: [])',
            'perms' => [],
            'super' => true,
            'active' => true,
            'segments' => ['chat' => false, 'triggers' => false, 'proactive' => false, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Chat only (ai.chat.view)',
            'perms' => ['ai.chat.view'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => true, 'triggers' => false, 'proactive' => false, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => true,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Legacy explicit ai_prompt.view unlocks chat only',
            'perms' => ['ai_prompt.view'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => true, 'triggers' => false, 'proactive' => false, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => true,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Owner example: ai.chat.view + ai.triggers.view',
            'perms' => ['ai.chat.view', 'ai.triggers.view'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => true, 'triggers' => true, 'proactive' => false, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => true,
                'ai.triggers.view' => true,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Triggers-only (ai.triggers.view)',
            'perms' => ['ai.triggers.view'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => false, 'triggers' => true, 'proactive' => false, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => true,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Proactive view only (ai.proactive.view)',
            'perms' => ['ai.proactive.view'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => false, 'triggers' => false, 'proactive' => true, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => true,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Proactive run WITHOUT view -> run remains false',
            'perms' => ['ai.proactive.run'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => false, 'triggers' => false, 'proactive' => false, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Proactive view + run',
            'perms' => ['ai.proactive.view', 'ai.proactive.run'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => false, 'triggers' => false, 'proactive' => true, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => true,
                'ai.proactive.run' => true,
                'ai.business_knowledge.view' => false,
            ],
        ],
        [
            'label' => 'Knowledge only (ai.business_knowledge.view)',
            'perms' => ['ai.business_knowledge.view'],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => false, 'triggers' => false, 'proactive' => false, 'knowledge' => true],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => true,
            ],
        ],
        [
            'label' => 'All segments granted explicitly',
            'perms' => [
                'ai.chat.view',
                'ai.triggers.view',
                'ai.triggers.create',
                'ai.triggers.edit',
                'ai.triggers.delete',
                'ai.proactive.view',
                'ai.proactive.run',
                'ai.business_knowledge.view',
            ],
            'super' => false,
            'active' => true,
            'segments' => ['chat' => true, 'triggers' => true, 'proactive' => true, 'knowledge' => true],
            'permissions' => [
                'ai.chat.view' => true,
                'ai.triggers.view' => true,
                'ai.triggers.create' => true,
                'ai.triggers.edit' => true,
                'ai.triggers.delete' => true,
                'ai.proactive.view' => true,
                'ai.proactive.run' => true,
                'ai.business_knowledge.view' => true,
            ],
        ],
        [
            'label' => 'Inactive user with all permissions -> all false',
            'perms' => [
                'ai.chat.view',
                'ai.triggers.view',
                'ai.triggers.create',
                'ai.triggers.edit',
                'ai.triggers.delete',
                'ai.proactive.view',
                'ai.proactive.run',
                'ai.business_knowledge.view',
            ],
            'super' => true,
            'active' => false,
            'segments' => ['chat' => false, 'triggers' => false, 'proactive' => false, 'knowledge' => false],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ],
    ];

    foreach ($matrix as $case) {
        $user = segRbacUser($case['label'], $case['perms'], $case['super'], $case['active']);
        Sanctum::actingAs($user);

        $this->getJson('/api/ai/segments/capabilities')
            ->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'segments' => $case['segments'],
                'permissions' => $case['permissions'],
            ]);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Exact owner example: user granted ONLY ai.chat.view + ai.triggers.view
// ─────────────────────────────────────────────────────────────────────────────

test('owner example: user granted ONLY ai.chat.view + ai.triggers.view gets 200 on Chat & Triggers view, and 403 on Trigger mutations, Proactive, and Business Knowledge', function () {
    segRbacBindMockLm();
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.daily_report_enabled', true);

    $user = segRbacUser('ChatAndTriggersViewer', ['ai.chat.view', 'ai.triggers.view']);
    $ownTrigger = segRbacSeedTrigger($user, 'Owner View-Only Trigger');
    Sanctum::actingAs($user);

    // Chat endpoints -> 200
    $this->getJson('/api/ai/models')->assertStatus(200);
    $this->getJson('/api/ai/conversations')->assertStatus(200);
    $this->getJson('/api/ai/tools')->assertStatus(200);
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(200);

    // Triggers view -> 200
    $this->getJson('/api/ai/triggers')
        ->assertStatus(200)
        ->assertJsonPath('ok', true);
    $this->getJson("/api/ai/triggers/{$ownTrigger->id}/logs")
        ->assertStatus(200)
        ->assertJsonPath('ok', true);

    // Triggers mutations -> 403
    $this->postJson('/api/ai/triggers', [
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 1000,
    ])->assertStatus(403)->assertJsonPath('required_permission', 'ai.triggers.create');

    $this->patchJson("/api/ai/triggers/{$ownTrigger->id}", ['is_active' => false])
        ->assertStatus(403)->assertJsonPath('required_permission', 'ai.triggers.edit');

    $this->postJson("/api/ai/triggers/{$ownTrigger->id}/evaluate")
        ->assertStatus(403)->assertJsonPath('required_permission', 'ai.triggers.edit');

    $this->deleteJson("/api/ai/triggers/{$ownTrigger->id}")
        ->assertStatus(403)->assertJsonPath('required_permission', 'ai.triggers.delete');

    // Proactive endpoints -> ALL 403
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403)->assertJsonPath('required_permission', 'ai.proactive.view');
    $this->getJson('/api/ai/proactive/reports')->assertStatus(403)->assertJsonPath('required_permission', 'ai.proactive.view');
    $this->getJson('/api/ai/proactive/preferences')->assertStatus(403)->assertJsonPath('required_permission', 'ai.proactive.view');
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403)->assertJsonPath('required_permission', 'ai.proactive.view');
    $this->postJson('/api/ai/proactive/run')->assertStatus(403)->assertJsonPath('required_permission', 'ai.proactive.run');
    $this->postJson('/api/ai/proactive/reports/daily')->assertStatus(403)->assertJsonPath('required_permission', 'ai.proactive.run');

    // Business Knowledge endpoints -> ALL 403
    $this->getJson('/api/ai/business-knowledge/rules')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/sources')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/notes')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/usage-logs')->assertStatus(403);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Triggers-only user (ai.triggers.view ONLY, no Chat)
// ─────────────────────────────────────────────────────────────────────────────

test('triggers-only user (ai.triggers.view ONLY) gets 200 on Triggers view and 403 on Chat, Proactive, and Business Knowledge', function () {
    $user = segRbacUser('TriggersOnlyUser', ['ai.triggers.view']);
    $ownTrigger = segRbacSeedTrigger($user, 'Triggers Only Rule');
    Sanctum::actingAs($user);

    // Triggers view -> 200
    $this->getJson('/api/ai/triggers')->assertStatus(200)->assertJsonPath('ok', true);
    $this->getJson("/api/ai/triggers/{$ownTrigger->id}/logs")->assertStatus(200)->assertJsonPath('ok', true);

    // Chat -> ALL 403
    $this->getJson('/api/ai/models')->assertStatus(403)->assertJsonPath('required_permission', 'ai.chat.view');
    $this->getJson('/api/ai/conversations')->assertStatus(403)->assertJsonPath('required_permission', 'ai.chat.view');
    $this->getJson('/api/ai/tools')->assertStatus(403)->assertJsonPath('required_permission', 'ai.chat.view');
    $this->postJson('/api/ai/chat', ['message' => 'hello'])->assertStatus(403)->assertJsonPath('required_permission', 'ai.chat.view');
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(403)->assertJsonPath('required_permission', 'ai.chat.view');
    $this->getJson('/api/ai/image-extract/modules')->assertStatus(403)->assertJsonPath('required_permission', 'ai.chat.view');

    // Proactive -> ALL 403
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403);
    $this->getJson('/api/ai/proactive/reports')->assertStatus(403);
    $this->getJson('/api/ai/proactive/preferences')->assertStatus(403);
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403);
    $this->postJson('/api/ai/proactive/run')->assertStatus(403);
    $this->postJson('/api/ai/proactive/reports/daily')->assertStatus(403);

    // Business Knowledge -> ALL 403
    $this->getJson('/api/ai/business-knowledge/rules')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/sources')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/notes')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/usage-logs')->assertStatus(403);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Triggers fine-grained CRUD (view / create / edit / delete required individually)
// ─────────────────────────────────────────────────────────────────────────────

test('triggers CRUD enforces ai.triggers.{view,create,edit,delete} individually', function () {
    // 5a. view ONLY: GET /triggers & GET /logs -> 200; create/edit/evaluate/delete -> 403
    $viewer = segRbacUser('TrigViewer', ['ai.triggers.view', 'charges.view']);
    $viewerTrigger = segRbacSeedTrigger($viewer, 'Viewer Trigger');
    Sanctum::actingAs($viewer);

    $this->getJson('/api/ai/triggers')->assertStatus(200);
    $this->getJson("/api/ai/triggers/{$viewerTrigger->id}/logs")->assertStatus(200);
    $this->postJson('/api/ai/triggers', [
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 1000,
    ])->assertStatus(403);
    $this->patchJson("/api/ai/triggers/{$viewerTrigger->id}", ['is_active' => false])->assertStatus(403);
    $this->postJson("/api/ai/triggers/{$viewerTrigger->id}/evaluate")->assertStatus(403);
    $this->deleteJson("/api/ai/triggers/{$viewerTrigger->id}")->assertStatus(403);

    // 5b. create ONLY: POST /triggers -> 201; GET list/logs, PATCH, evaluate, DELETE -> 403
    $creator = segRbacUser('TrigCreator', ['ai.triggers.create', 'charges.view']);
    Sanctum::actingAs($creator);

    $createdResp = $this->postJson('/api/ai/triggers', [
        'title' => 'Creator Only Trigger',
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 5000,
    ])->assertStatus(201);
    $createdId = (int) $createdResp->json('trigger.id');

    $this->getJson('/api/ai/triggers')->assertStatus(403);
    $this->getJson("/api/ai/triggers/{$createdId}/logs")->assertStatus(403);
    $this->patchJson("/api/ai/triggers/{$createdId}", ['is_active' => false])->assertStatus(403);
    $this->postJson("/api/ai/triggers/{$createdId}/evaluate")->assertStatus(403);
    $this->deleteJson("/api/ai/triggers/{$createdId}")->assertStatus(403);

    // 5c. edit + view (NO create, NO delete): PATCH & evaluate -> 200; POST /triggers & DELETE -> 403
    $editor = segRbacUser('TrigEditor', ['ai.triggers.view', 'ai.triggers.edit', 'charges.view']);
    $editorTrigger = segRbacSeedTrigger($editor, 'Editor Trigger');
    Sanctum::actingAs($editor);

    $this->patchJson("/api/ai/triggers/{$editorTrigger->id}", ['title' => 'Updated By Editor'])
        ->assertStatus(200)
        ->assertJsonPath('trigger.title', 'Updated By Editor');
    $this->postJson("/api/ai/triggers/{$editorTrigger->id}/evaluate")
        ->assertStatus(200)
        ->assertJsonPath('ok', true);
    $this->postJson('/api/ai/triggers', [
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 2000,
    ])->assertStatus(403);
    $this->deleteJson("/api/ai/triggers/{$editorTrigger->id}")->assertStatus(403);

    // 5d. edit WITHOUT view: GET /triggers & GET /logs -> 403; evaluate also denied 403 (owner lacks ai.triggers.view)
    $editNoView = segRbacUser('TrigEditNoView', ['ai.triggers.edit', 'charges.view']);
    $editNoViewTrigger = segRbacSeedTrigger($editNoView, 'Edit No View Trigger');
    Sanctum::actingAs($editNoView);

    $this->getJson('/api/ai/triggers')->assertStatus(403);
    $this->getJson("/api/ai/triggers/{$editNoViewTrigger->id}/logs")->assertStatus(403);
    $this->patchJson("/api/ai/triggers/{$editNoViewTrigger->id}", ['is_active' => false])->assertStatus(200);
    $this->patchJson("/api/ai/triggers/{$editNoViewTrigger->id}", ['is_active' => true])->assertStatus(200);
    $this->postJson("/api/ai/triggers/{$editNoViewTrigger->id}/evaluate")
        ->assertStatus(403)
        ->assertJsonPath('permission_denied', true);

    // 5e. delete ONLY: DELETE -> 200; GET list/logs, POST /triggers, PATCH, evaluate -> 403
    $deleter = segRbacUser('TrigDeleter', ['ai.triggers.delete', 'charges.view']);
    $deleterTrigger = segRbacSeedTrigger($deleter, 'Deleter Trigger');
    Sanctum::actingAs($deleter);

    $this->getJson('/api/ai/triggers')->assertStatus(403);
    $this->getJson("/api/ai/triggers/{$deleterTrigger->id}/logs")->assertStatus(403);
    $this->postJson('/api/ai/triggers', [
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 2000,
    ])->assertStatus(403);
    $this->patchJson("/api/ai/triggers/{$deleterTrigger->id}", ['is_active' => false])->assertStatus(403);
    $this->postJson("/api/ai/triggers/{$deleterTrigger->id}/evaluate")->assertStatus(403);
    $this->deleteJson("/api/ai/triggers/{$deleterTrigger->id}")
        ->assertStatus(200)
        ->assertJsonPath('deleted', true);
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Proactive-view-only user & Proactive-run matrix
// ─────────────────────────────────────────────────────────────────────────────

test('proactive-view-only user gets 200 on proactive GET routes and 403 on proactive run, Chat, Triggers, and Knowledge', function () {
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.daily_report_enabled', true);

    $user = segRbacUser('ProactiveViewOnly', ['ai.proactive.view']);
    Sanctum::actingAs($user);

    // Proactive view endpoints -> 200
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(200)->assertJsonPath('ok', true);
    $this->getJson('/api/ai/proactive/reports')->assertStatus(200)->assertJsonPath('ok', true);
    $this->getJson('/api/ai/proactive/preferences')->assertStatus(200)->assertJsonPath('ok', true);
    $this->getJson('/api/ai/proactive/observability')->assertStatus(200);

    // Proactive run endpoints -> 403
    $this->postJson('/api/ai/proactive/run', ['monitor_key' => 'all'])
        ->assertStatus(403)
        ->assertJsonPath('required_permission', 'ai.proactive.run');
    $this->postJson('/api/ai/proactive/reports/daily')
        ->assertStatus(403)
        ->assertJsonPath('required_permission', 'ai.proactive.run');

    // Chat, Triggers, Knowledge -> ALL 403
    $this->getJson('/api/ai/models')->assertStatus(403);
    $this->getJson('/api/ai/conversations')->assertStatus(403);
    $this->getJson('/api/ai/tools')->assertStatus(403);
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(403);
    $this->getJson('/api/ai/image-extract/modules')->assertStatus(403);
    $this->getJson('/api/ai/triggers')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/rules')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/sources')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/notes')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/usage-logs')->assertStatus(403);
});

test('proactive run requires BOTH ai.proactive.view AND ai.proactive.run (ai.proactive.run alone returns 403)', function () {
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.daily_report_enabled', true);

    // Case A: ai.proactive.run WITHOUT ai.proactive.view -> 403 everywhere
    $runOnly = segRbacUser('ProactiveRunOnly', ['ai.proactive.run', 'charges.view']);
    Sanctum::actingAs($runOnly);

    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403);
    $this->postJson('/api/ai/proactive/run', ['monitor_key' => 'all'])->assertStatus(403);
    $this->postJson('/api/ai/proactive/reports/daily')->assertStatus(403);

    // Case B: ai.proactive.view + ai.proactive.run -> allowed (NOT 403)
    $runner = segRbacUser('ProactiveRunner', ['ai.proactive.view', 'ai.proactive.run', 'charges.view', 'spare_parts.view']);
    Sanctum::actingAs($runner);

    $runResp = $this->postJson('/api/ai/proactive/run', ['monitor_key' => 'low_spare_parts']);
    expect($runResp->status())->not->toBe(403)
        ->and($runResp->status())->toBeIn([200, 201]);

    $dailyResp = $this->postJson('/api/ai/proactive/reports/daily');
    expect($dailyResp->status())->not->toBe(403)
        ->and($dailyResp->status())->toBeIn([200, 201]);
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Knowledge-only user (ai.business_knowledge.view ONLY)
// ─────────────────────────────────────────────────────────────────────────────

test('knowledge-only user (ai.business_knowledge.view ONLY) gets 200 on Business Knowledge and 403 on Chat, Triggers, and Proactive', function () {
    $user = segRbacUser('KnowledgeOnlyUser', ['ai.business_knowledge.view']);
    Sanctum::actingAs($user);

    // Business Knowledge -> 200
    $this->getJson('/api/ai/business-knowledge/rules')->assertStatus(200)->assertJsonPath('ok', true);
    $this->getJson('/api/ai/business-knowledge/sources')->assertStatus(200)->assertJsonPath('ok', true);
    $this->getJson('/api/ai/business-knowledge/notes')->assertStatus(200)->assertJsonPath('ok', true);
    $this->getJson('/api/ai/business-knowledge/usage-logs')->assertStatus(200)->assertJsonPath('ok', true);

    // Chat -> ALL 403
    $this->getJson('/api/ai/models')->assertStatus(403);
    $this->getJson('/api/ai/conversations')->assertStatus(403);
    $this->getJson('/api/ai/tools')->assertStatus(403);
    $this->postJson('/api/ai/chat', ['message' => 'hello'])->assertStatus(403);
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(403);
    $this->getJson('/api/ai/image-extract/modules')->assertStatus(403);

    // Triggers -> ALL 403
    $this->getJson('/api/ai/triggers')->assertStatus(403);
    $this->postJson('/api/ai/triggers', [
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 1000,
    ])->assertStatus(403);

    // Proactive -> ALL 403
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403);
    $this->getJson('/api/ai/proactive/reports')->assertStatus(403);
    $this->getJson('/api/ai/proactive/preferences')->assertStatus(403);
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403);
    $this->postJson('/api/ai/proactive/run')->assertStatus(403);
    $this->postJson('/api/ai/proactive/reports/daily')->assertStatus(403);
});

// ─────────────────────────────────────────────────────────────────────────────
// 8. ZERO Super Admin / Admin Bypass across ALL 4 segments
// ─────────────────────────────────────────────────────────────────────────────

test('Super Admin with permissions=[] gets 403 on Chat, Triggers, Proactive, and Knowledge, and all-false capabilities', function () {
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.daily_report_enabled', true);

    $superAdmin = segRbacUser('BareSuperAdmin', [], isSuperAdmin: true);
    $seededTrigger = segRbacSeedTrigger($superAdmin, 'SA Seeded Trigger');
    Sanctum::actingAs($superAdmin);

    // Capabilities -> ALL false
    $this->getJson('/api/ai/segments/capabilities')
        ->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'segments' => [
                'chat' => false,
                'triggers' => false,
                'proactive' => false,
                'knowledge' => false,
            ],
            'permissions' => [
                'ai.chat.view' => false,
                'ai.triggers.view' => false,
                'ai.triggers.create' => false,
                'ai.triggers.edit' => false,
                'ai.triggers.delete' => false,
                'ai.proactive.view' => false,
                'ai.proactive.run' => false,
                'ai.business_knowledge.view' => false,
            ],
        ]);

    // Chat -> ALL 403
    $this->getJson('/api/ai/models')->assertStatus(403);
    $this->getJson('/api/ai/conversations')->assertStatus(403);
    $this->getJson('/api/ai/tools')->assertStatus(403);
    $this->postJson('/api/ai/chat', ['message' => 'List charges'])->assertStatus(403);
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(403);
    $this->getJson('/api/ai/image-extract/modules')->assertStatus(403);

    // Triggers -> ALL 403
    $this->getJson('/api/ai/triggers')->assertStatus(403);
    $this->getJson("/api/ai/triggers/{$seededTrigger->id}/logs")->assertStatus(403);
    $this->postJson('/api/ai/triggers', [
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'operator' => '>=',
        'threshold' => 1000,
    ])->assertStatus(403);
    $this->patchJson("/api/ai/triggers/{$seededTrigger->id}", ['is_active' => false])->assertStatus(403);
    $this->postJson("/api/ai/triggers/{$seededTrigger->id}/evaluate")->assertStatus(403);
    $this->deleteJson("/api/ai/triggers/{$seededTrigger->id}")->assertStatus(403);

    // Proactive -> ALL 403
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403);
    $this->getJson('/api/ai/proactive/reports')->assertStatus(403);
    $this->getJson('/api/ai/proactive/preferences')->assertStatus(403);
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403);
    $this->postJson('/api/ai/proactive/run')->assertStatus(403);
    $this->postJson('/api/ai/proactive/reports/daily')->assertStatus(403);

    // Business Knowledge -> ALL 403
    $this->getJson('/api/ai/business-knowledge/rules')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/sources')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/notes')->assertStatus(403);
    $this->getJson('/api/ai/business-knowledge/usage-logs')->assertStatus(403);
});

// ─────────────────────────────────────────────────────────────────────────────
// 9. Chat-to-Trigger backdoor closed (service + POST /api/ai/chat)
// ─────────────────────────────────────────────────────────────────────────────

test('chat-to-trigger backdoor is closed for users with ai.chat.view + ai.triggers.view (NO ai.triggers.create) including Super Admin', function () {
    $regularUser = segRbacUser('ChatTrigViewOnly', ['ai.chat.view', 'ai.triggers.view', 'charges.view']);
    $superAdminNoCreate = segRbacUser('SuperAdminNoTrigCreate', ['ai.chat.view', 'ai.triggers.view', 'charges.view'], isSuperAdmin: true);

    $spec = [
        'title' => 'Unauthorized Trigger Attempt',
        'target_table' => 'charges',
        'metric_type' => 'sum',
        'metric_column' => 'total_weight',
        'scope' => 'daily',
        'date_column' => 'date',
        'operator' => '>=',
        'threshold' => 50000,
    ];

    /** @var AiTriggerEvaluatorService $evaluator */
    $evaluator = app(AiTriggerEvaluatorService::class);

    // 9a. Direct service guard blocks both regular user and Super Admin without ai.triggers.create
    foreach ([$regularUser, $superAdminNoCreate] as $actor) {
        $result = $evaluator->parseAndCreateTrigger($actor, $spec, false);
        expect($result['ok'])->toBeFalse()
            ->and($result['status'])->toBe(403)
            ->and($result['permission_denied'])->toBeTrue()
            ->and($result['required_permission'])->toBe('ai.triggers.create');
    }
    expect(AiTrigger::count())->toBe(0);

    // 9b. End-to-end POST /api/ai/chat with ```trigger-json fence skips trigger creation cleanly
    $trigSpecJson = json_encode($spec);
    segRbacBindMockLm([
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
            ]],
        ])),
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_tools' => false,
            'is_vision' => false,
            'supports_reasoning' => false,
            'context_length' => 124672,
            'max_context_length' => 262144,
        ])),
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'message' => [
                    'content' => "Attempted trigger.\n```trigger-json\n{$trigSpecJson}\n```",
                ],
            ]],
        ])),
    ]);

    Sanctum::actingAs($regularUser);
    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Alert me when daily charges weight reaches 50000 kg',
    ])->assertStatus(200);

    expect($chatRes->json('trigger_payload'))->toBeNull()
        ->and(AiTrigger::count())->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 10. Cross-user trigger leak closed (GET /api/ai/triggers?all=1 even for Super Admin)
// ─────────────────────────────────────────────────────────────────────────────

test('Super Admin with ai.triggers.view calling GET /api/ai/triggers?all=1 sees ONLY own triggers and NEVER another user triggers', function () {
    $otherUser = segRbacUser('OtherTriggerOwner', ['ai.triggers.view', 'ai.triggers.create', 'charges.view']);
    $superAdmin = segRbacUser(
        'SuperAdminTriggerViewer',
        ['ai.triggers.view', 'ai.triggers.create', 'ai.triggers.edit', 'ai.triggers.delete', 'charges.view'],
        isSuperAdmin: true
    );

    $otherTrigger = segRbacSeedTrigger($otherUser, 'CONFIDENTIAL OTHER USER TRIGGER');
    $ownTrigger = segRbacSeedTrigger($superAdmin, 'Super Admin Own Trigger');

    Sanctum::actingAs($superAdmin);

    $res = $this->getJson('/api/ai/triggers?all=1')->assertStatus(200);
    $returnedIds = collect($res->json('triggers'))->pluck('id')->all();

    expect($returnedIds)->toBe([$ownTrigger->id])
        ->and($returnedIds)->not->toContain($otherTrigger->id)
        ->and($res->getContent())->not->toContain('CONFIDENTIAL OTHER USER TRIGGER');

    // Direct access / mutation of another user's trigger is strictly isolated (404)
    $this->getJson("/api/ai/triggers/{$otherTrigger->id}/logs")->assertStatus(404);
    $this->patchJson("/api/ai/triggers/{$otherTrigger->id}", ['is_active' => false])->assertStatus(404);
    $this->postJson("/api/ai/triggers/{$otherTrigger->id}/evaluate")->assertStatus(404);
    $this->deleteJson("/api/ai/triggers/{$otherTrigger->id}")->assertStatus(404);
});

// ─────────────────────────────────────────────────────────────────────────────
// 11. Live mid-session DB revocation takes effect immediately on the next request
// ─────────────────────────────────────────────────────────────────────────────

test('revoking ai.triggers.view, ai.proactive.view, ai.chat.view, or ai.business_knowledge.view in DB immediately returns 403 on the next request', function () {
    segRbacBindMockLm();

    $user = segRbacUser('LiveRevocationUser', [
        'ai.chat.view',
        'ai.triggers.view',
        'ai.proactive.view',
        'ai.business_knowledge.view',
        'charges.view',
    ]);
    $trigger = segRbacSeedTrigger($user, 'Revocation Check Trigger');

    Sanctum::actingAs($user);

    // Baseline: all 4 segments return 200
    $this->getJson('/api/ai/models')->assertStatus(200);
    $this->getJson('/api/ai/triggers')->assertStatus(200);
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(200);
    $this->getJson('/api/ai/business-knowledge/rules')->assertStatus(200);

    // 1. Revoke ai.triggers.view directly in DB (do NOT re-authenticate or refresh in-memory $user)
    $user->role->update([
        'permissions' => ['ai.chat.view', 'ai.proactive.view', 'ai.business_knowledge.view', 'charges.view'],
    ]);

    $this->getJson('/api/ai/triggers')->assertStatus(403);
    $this->getJson("/api/ai/triggers/{$trigger->id}/logs")->assertStatus(403);
    $this->getJson('/api/ai/segments/capabilities')
        ->assertStatus(200)
        ->assertJsonPath('segments.triggers', false)
        ->assertJsonPath('segments.chat', true)
        ->assertJsonPath('segments.proactive', true)
        ->assertJsonPath('segments.knowledge', true);

    // Also verify AiTriggerEvaluatorService::evaluateTrigger() immediately refuses firing on revoked owner
    $evalResult = app(AiTriggerEvaluatorService::class)->evaluateTrigger($trigger->fresh(), true);
    expect($evalResult['ok'])->toBeFalse()
        ->and($evalResult['permission_denied'])->toBeTrue()
        ->and($evalResult['required_permission'])->toBe('ai.triggers.view');

    // 2. Revoke ai.proactive.view directly in DB
    $user->role->update([
        'permissions' => ['ai.chat.view', 'ai.business_knowledge.view', 'charges.view'],
    ]);

    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403);
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403);
    $this->getJson('/api/ai/segments/capabilities')
        ->assertStatus(200)
        ->assertJsonPath('segments.proactive', false)
        ->assertJsonPath('segments.chat', true)
        ->assertJsonPath('segments.knowledge', true);

    // 3. Revoke ai.chat.view directly in DB
    $user->role->update([
        'permissions' => ['ai.business_knowledge.view', 'charges.view'],
    ]);

    $this->getJson('/api/ai/models')->assertStatus(403);
    $this->getJson('/api/ai/conversations')->assertStatus(403);
    $this->getJson('/api/ai/tools')->assertStatus(403);
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(403);
    $this->getJson('/api/ai/image-extract/modules')->assertStatus(403);
    $this->getJson('/api/ai/segments/capabilities')
        ->assertStatus(200)
        ->assertJsonPath('segments.chat', false)
        ->assertJsonPath('segments.knowledge', true);

    // 4. Revoke ai.business_knowledge.view directly in DB
    $user->role->update([
        'permissions' => ['charges.view'],
    ]);

    $this->getJson('/api/ai/business-knowledge/rules')->assertStatus(403);
    $this->getJson('/api/ai/segments/capabilities')
        ->assertStatus(200)
        ->assertJsonPath('segments.chat', false)
        ->assertJsonPath('segments.triggers', false)
        ->assertJsonPath('segments.proactive', false)
        ->assertJsonPath('segments.knowledge', false);
});
