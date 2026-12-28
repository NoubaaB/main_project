<?php

use App\Events\ModelChanged;
use App\Models\AiBusinessKnowledgeNote;
use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleApproval;
use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

/**
 * Create a user backed by a DB role with exact permissions and super-admin flag.
 *
 * @param array<int, string> $permissions
 */
function bk3MakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true, string $namePrefix = 'BK3'): User
{
    $role = Role::create([
        'name' => $namePrefix . ' Role ' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'name' => $namePrefix . ' User ' . uniqid(),
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Build a valid canonical HGT yield rule payload for Teaching API tests.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function bk3HgtPayload(array $overrides = []): array
{
    $base = [
        'code' => 'HGT_YIELD_STAGE3_' . strtoupper(uniqid()),
        'category' => AiBusinessRule::CATEGORY_PRODUCTION_YIELD,
        'scope' => AiBusinessRule::SCOPE_PRODUCTION,
        'rule_type' => AiBusinessRule::TYPE_FORMULA,
        'name_fr' => 'Rendement HGT Production',
        'name_en' => 'HGT Production Yield',
        'name_es' => 'Rendimiento de Producción HGT',
        'name_ar' => 'نسبة إنتاج HGT',
        'description_fr' => 'Rendement poisson + guano HGT sur réception HGT.',
        'description_en' => 'HGT fish + guano production weight divided by HGT reception weight.',
        'description_es' => 'Peso de producción HGT dividido por peso de carga HGT.',
        'keywords' => ['HGT', 'rendement', 'yield', 'نسبة HGT'],
        'formula_human_fr' => '(Production Poisson HGT + Production Guano HGT) / Réception HGT * 100',
        'formula_human_en' => '(HGT Fish Production + HGT Guano Production) / HGT Reception * 100',
        'formula_human_es' => '(Producción Pescado HGT + Producción Guano HGT) / Recepción HGT * 100',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => [
                'type' => 'binary',
                'op' => 'ADD',
                'left' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
                'right' => ['type' => 'variable', 'name' => 'hgt_guano_production_weight'],
            ],
            'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
        ],
        'variables' => [
            [
                'name' => 'hgt_frozen_production_weight',
                'label_en' => 'HGT Fish Production Weight',
                'label_fr' => 'Poids Production Poisson HGT',
                'label_es' => 'Peso Producción Pescado HGT',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
            [
                'name' => 'hgt_guano_production_weight',
                'label_en' => 'HGT Guano Production Weight',
                'label_fr' => 'Poids Production Guano HGT',
                'label_es' => 'Peso Producción Guano HGT',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                    ['field' => 'guano_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                ],
            ],
            [
                'name' => 'hgt_charge_weight',
                'label_en' => 'HGT Charge Weight',
                'label_fr' => 'Poids Charge HGT',
                'label_es' => 'Peso Carga HGT',
                'source_key' => 'charge_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [
                    ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                    ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                    ['field' => 'charge_is_production', 'op' => '=', 'value' => 1],
                ],
            ],
        ],
        'allowed_filters' => ['date_from', 'date_to', 'fish_type_id', 'supplier_id', 'warehouse_id'],
        'unit' => '%',
        'precision' => 2,
        'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
        'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
        'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
        'aliases' => [
            ['locale' => 'fr', 'alias' => 'Rendement HGT', 'is_primary' => true],
            ['locale' => 'en', 'alias' => 'HGT Yield', 'is_primary' => true],
            ['locale' => 'es', 'alias' => 'Rendimiento HGT', 'is_primary' => true],
            ['locale' => 'ar', 'alias' => 'نسبة إنتاج HGT', 'is_primary' => false],
        ],
        'tests' => [
            [
                'name' => 'Baseline 600+100/1000',
                'mock_inputs' => [
                    'hgt_frozen_production_weight' => 600,
                    'hgt_guano_production_weight' => 100,
                    'hgt_charge_weight' => 1000,
                ],
                'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
                'expected_value' => 70.0,
            ],
        ],
    ];

    return array_merge($base, $overrides);
}

/**
 * Create a draft rule via API and return [ruleId, versionId, responseData].
 *
 * @param array<string, mixed> $overrides
 * @return array{rule_id: int, version_id: int, body: array<string, mixed>}
 */
function bk3ApiCreateRule(User $actor, array $overrides = []): array
{
    Sanctum::actingAs($actor);
    $res = test()->postJson('/api/ai/business-knowledge/rules', bk3HgtPayload($overrides));
    $res->assertCreated()->assertJsonPath('ok', true);

    $ruleId = (int) $res->json('rule.id');
    $versionId = (int) $res->json('rule.latest_version.id');

    return [
        'rule_id' => $ruleId,
        'version_id' => $versionId,
        'body' => $res->json(),
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Zero-Bypass API RBAC & Private WebSocket Channel Auth
// ─────────────────────────────────────────────────────────────────────────────

test('zero-bypass API RBAC denies Super Admin without explicit ai.business_knowledge.* and grants authorized users', function () {
    // Seed a rule + note using an authorized author so show/update/submit endpoints have real targets
    $seedAuthor = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_TEST,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ], false, true, 'SeedAuthor');

    $created = bk3ApiCreateRule($seedAuthor);
    $ruleId = $created['rule_id'];
    $versionId = $created['version_id'];

    Sanctum::actingAs($seedAuthor);
    $noteRes = $this->postJson('/api/ai/business-knowledge/notes', [
        'code' => 'NOTE_RBAC_SEED_' . strtoupper(uniqid()),
        'category' => AiBusinessKnowledgeNote::CATEGORY_PROCEDURE,
        'title_fr' => 'Procédure HGT',
        'title_en' => 'HGT Procedure',
        'title_es' => 'Procedimiento HGT',
        'content_en' => 'Standard HGT step.',
    ])->assertCreated();
    $noteId = (int) $noteRes->json('note.id');

    // 1. Unauthenticated requests -> 401
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/ai/business-knowledge/capabilities')->assertUnauthorized();
    $this->getJson('/api/ai/business-knowledge/rules')->assertUnauthorized();
    $this->postJson('/api/ai/business-knowledge/rules', bk3HgtPayload())->assertUnauthorized();

    // 2. Super Admin WITH ai_prompt.view + ai.mutations.* BUT WITHOUT explicit ai.business_knowledge.*
    $bareSuperAdmin = bk3MakeUser([
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'production.view',
        'charges.view',
        'users.manage',
    ], isSuperAdmin: true, isActive: true, namePrefix: 'BareSuperAdmin');

    Sanctum::actingAs($bareSuperAdmin);

    // capabilities returns 200 with ALL business_knowledge flags = false
    $capRes = $this->getJson('/api/ai/business-knowledge/capabilities')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('permissions.view', false)
        ->assertJsonPath('permissions.use', false)
        ->assertJsonPath('permissions.create', false)
        ->assertJsonPath('permissions.edit', false)
        ->assertJsonPath('permissions.test', false)
        ->assertJsonPath('permissions.approve', false)
        ->assertJsonPath('permissions.archive', false);

    $rawPerms = $capRes->json('permissions.raw');
    foreach (BusinessKnowledgePermissionGuard::ALL_PERMISSIONS as $permKey) {
        expect($rawPerms[$permKey] ?? null)->toBeFalse();
    }

    // Non-Super-Admin WITHOUT ai_prompt.view AND WITHOUT ai.business_knowledge.* -> 403 even on /capabilities
    $userWithoutAiPrompt = bk3MakeUser(['charges.view'], isSuperAdmin: false, isActive: true, namePrefix: 'NoAiPromptUser');
    Sanctum::actingAs($userWithoutAiPrompt);
    $this->getJson('/api/ai/business-knowledge/capabilities')->assertForbidden();

    // Super Admin WITHOUT explicit ai.business_knowledge.* still sees all business_knowledge capabilities = false
    $superWithoutExplicitBk = bk3MakeUser(['charges.view'], isSuperAdmin: true, isActive: true, namePrefix: 'NoBkSA');
    Sanctum::actingAs($superWithoutExplicitBk);
    $this->getJson('/api/ai/business-knowledge/capabilities')
        ->assertOk()
        ->assertJsonPath('permissions.view', false)
        ->assertJsonPath('permissions.use', false)
        ->assertJsonPath('permissions.create', false)
        ->assertJsonPath('permissions.edit', false)
        ->assertJsonPath('permissions.test', false)
        ->assertJsonPath('permissions.approve', false)
        ->assertJsonPath('permissions.archive', false);

    // Bare Super Admin gets 403 on every functional Teaching API endpoint
    Sanctum::actingAs($bareSuperAdmin);
    $this->getJson('/api/ai/business-knowledge/sources')->assertForbidden();
    $this->getJson('/api/ai/business-knowledge/rules')->assertForbidden();
    $this->getJson("/api/ai/business-knowledge/rules/{$ruleId}")->assertForbidden();
    $this->postJson('/api/ai/business-knowledge/rules', bk3HgtPayload())->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/versions", [])->assertForbidden();
    $this->putJson("/api/ai/business-knowledge/versions/{$versionId}", ['name_en' => 'Bypass'])->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/submit")->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/approve")->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/reject", ['reason' => 'No'])->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/rollback", ['target_version_id' => $versionId, 'reason' => 'No'])->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/archive", ['reason' => 'No'])->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/tests", ['tests' => []])->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/run-tests")->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/preview-period", [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-27',
    ])->assertForbidden();

    $this->getJson('/api/ai/business-knowledge/notes')->assertForbidden();
    $this->postJson('/api/ai/business-knowledge/notes', [
        'code' => 'NOTE_DENIED_' . uniqid(),
        'category' => 'procedure',
        'title_fr' => 'T', 'title_en' => 'T', 'title_es' => 'T',
    ])->assertForbidden();
    $this->putJson("/api/ai/business-knowledge/notes/{$noteId}", ['title_en' => 'Tamper'])->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/submit")->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/approve")->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/reject", ['reason' => 'No'])->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/archive")->assertForbidden();
    $this->getJson('/api/ai/business-knowledge/usage-logs')->assertForbidden();

    // Private WebSocket channel `private-ai-business-knowledge` also denies bare Super Admin
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-ai-business-knowledge',
        'socket_id' => '1234.5678',
    ])->assertForbidden();

    // 3. Inactive user WITH all explicit ai.business_knowledge.* permissions -> 403 everywhere
    $inactiveUser = bk3MakeUser(BusinessKnowledgePermissionGuard::ALL_PERMISSIONS, false, false, 'InactiveBK');
    Sanctum::actingAs($inactiveUser);
    $this->getJson('/api/ai/business-knowledge/capabilities')->assertForbidden();
    $this->getJson('/api/ai/business-knowledge/rules')->assertForbidden();
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-ai-business-knowledge',
        'socket_id' => '1234.5678',
    ])->assertForbidden();

    // 4. Non-super-admin user WITH explicit ai.business_knowledge.* succeeds across authorized endpoints
    $authorizedUser = bk3MakeUser(BusinessKnowledgePermissionGuard::ALL_PERMISSIONS, false, true, 'FullBK');
    Sanctum::actingAs($authorizedUser);

    $this->getJson('/api/ai/business-knowledge/capabilities')
        ->assertOk()
        ->assertJsonPath('permissions.view', true)
        ->assertJsonPath('permissions.use', true)
        ->assertJsonPath('permissions.create', true)
        ->assertJsonPath('permissions.edit', true)
        ->assertJsonPath('permissions.test', true)
        ->assertJsonPath('permissions.approve', true)
        ->assertJsonPath('permissions.archive', true);

    $this->getJson('/api/ai/business-knowledge/sources')->assertOk()->assertJsonPath('ok', true);
    $this->getJson('/api/ai/business-knowledge/rules')->assertOk()->assertJsonPath('ok', true);
    $this->getJson("/api/ai/business-knowledge/rules/{$ruleId}")->assertOk()->assertJsonPath('ok', true);
    $this->getJson('/api/ai/business-knowledge/notes')->assertOk()->assertJsonPath('ok', true);
    $this->getJson('/api/ai/business-knowledge/usage-logs')->assertOk()->assertJsonPath('ok', true);
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-ai-business-knowledge',
        'socket_id' => '1234.5678',
    ])->assertOk();

    // Granular view-only user cannot create/edit/approve/archive
    $viewerOnly = bk3MakeUser([BusinessKnowledgePermissionGuard::PERM_VIEW], false, true, 'ViewerBK');
    Sanctum::actingAs($viewerOnly);
    $this->getJson('/api/ai/business-knowledge/rules')->assertOk();
    $this->postJson('/api/ai/business-knowledge/rules', bk3HgtPayload())->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/approve")->assertForbidden();
    $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/archive")->assertForbidden();
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Full Rule Lifecycle API + Private WS Channel & Compact Payload Verification
// ─────────────────────────────────────────────────────────────────────────────

test('manages full rule lifecycle via API, enforces immutability and separation of duties, and broadcasts compact payloads only to private-ai-business-knowledge', function () {
    Event::fake([ModelChanged::class]);

    $author = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ], isSuperAdmin: true, isActive: true, namePrefix: 'LifecycleAuthor');

    $approver = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: false, isActive: true, namePrefix: 'LifecycleApprover');

    // 1. Create Draft v1
    Sanctum::actingAs($author);
    $createRes = $this->postJson('/api/ai/business-knowledge/rules', bk3HgtPayload([
        'code' => 'RULE_LIFECYCLE_API_01',
        'name_en' => 'Lifecycle HGT Yield V1',
    ]));
    $createRes->assertCreated()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('rule.code', 'RULE_LIFECYCLE_API_01')
        ->assertJsonPath('rule.latest_version.status', 'draft')
        ->assertJsonPath('rule.latest_version.version_number', 1)
        ->assertJsonPath('snackbar.action', 'created')
        ->assertJsonPath('snackbar.code', 'RULE_LIFECYCLE_API_01');

    $ruleId = (int) $createRes->json('rule.id');
    $v1Id = (int) $createRes->json('rule.latest_version.id');

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) use ($ruleId): bool {
        if ($ev->model !== 'AiBusinessRule' || $ev->action !== 'created' || $ev->recordId !== $ruleId) {
            return false;
        }
        $channels = array_map(fn ($ch) => $ch instanceof PrivateChannel ? $ch->name : (string) $ch->name, $ev->broadcastOn());
        expect($channels)->toBe(['private-ai-business-knowledge'])
            ->and($channels)->not->toContain('private-model-changes')
            ->and($ev->recordData)->toHaveKeys(['id', 'code', 'status', 'version_number', 'name_en', 'action'])
            ->and($ev->recordData)->not->toHaveKey('formula_ast')
            ->and($ev->recordData)->not->toHaveKey('variables')
            ->and($ev->recordData)->not->toHaveKey('description_en');

        return true;
    });

    // 2. Edit Draft v1
    $this->putJson("/api/ai/business-knowledge/versions/{$v1Id}", [
        'name_en' => 'Lifecycle HGT Yield V1 Edited',
        'change_reason' => 'Clarified English title',
    ])->assertOk()
        ->assertJsonPath('version.status', 'draft')
        ->assertJsonPath('version.name_en', 'Lifecycle HGT Yield V1 Edited');

    // 3. Submit Draft v1 (`draft -> pending`)
    $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/submit")
        ->assertOk()
        ->assertJsonPath('version.status', 'pending');

    // 4. Self-approval blocked (`422`) even for Super Admin with approve perm
    $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/approve", [
        'comment' => 'Self-approve attempt',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['approved_by']);

    // 5. Independent approver approves v1 (`pending -> active`)
    Sanctum::actingAs($approver);
    $approveV1 = $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/approve", [
        'comment' => 'Independent sign-off',
        'effective_from' => '2026-01-01',
    ]);
    $approveV1->assertOk()
        ->assertJsonPath('version.status', 'active')
        ->assertJsonPath('rule.active_version_id', $v1Id);

    expect($approveV1->json('version.immutable_hash'))->not->toBeEmpty();

    // 6. Editing Active v1 is blocked (`422`)
    Sanctum::actingAs($author);
    $this->putJson("/api/ai/business-knowledge/versions/{$v1Id}", [
        'name_en' => 'Illegal Active Edit',
    ])->assertStatus(422);

    // 7. Branching creates Draft v2 without modifying Active v1
    $branchRes = $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/versions", [
        'base_version_id' => $v1Id,
        'name_en' => 'Lifecycle HGT Yield V2 Draft',
        'change_reason' => 'Testing v2 revision',
    ]);
    $branchRes->assertCreated()
        ->assertJsonPath('version.version_number', 2)
        ->assertJsonPath('version.status', 'draft')
        ->assertJsonPath('version.supersedes_version_id', $v1Id)
        ->assertJsonPath('rule.active_version_id', $v1Id);

    $v2Id = (int) $branchRes->json('version.id');
    expect(AiBusinessRuleVersion::findOrFail($v1Id)->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and(AiBusinessRuleVersion::findOrFail($v1Id)->name_en)->toBe('Lifecycle HGT Yield V1 Edited');

    // 8. Submit v2, reject requires non-empty reason, then reject with reason
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/submit")->assertOk();

    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/reject", [
        'reason' => '',
    ])->assertStatus(422)->assertJsonValidationErrors(['reason']);

    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/reject", [
        'reason' => 'Update Spanish label before activation',
    ])->assertOk()
        ->assertJsonPath('version.status', 'rejected')
        ->assertJsonPath('version.rejection_reason', 'Update Spanish label before activation');

    // Confirm BroadcastPayloadHelper::compact never leaks rejection_reason
    $compactedReject = BroadcastPayloadHelper::compact('AiBusinessRule', [
        'id' => $ruleId,
        'code' => 'RULE_LIFECYCLE_API_01',
        'status' => 'rejected',
        'version_number' => 2,
        'rejection_reason' => 'Sensitive internal rejection note',
        'formula_ast' => ['type' => 'constant', 'value' => 1],
        'variables' => [['name' => 'x']],
    ]);
    expect($compactedReject)->not->toHaveKey('rejection_reason')
        ->and($compactedReject)->not->toHaveKey('formula_ast')
        ->and($compactedReject)->not->toHaveKey('variables');

    // Update rejected v2 -> submit -> independent approve v2
    Sanctum::actingAs($author);
    $this->putJson("/api/ai/business-knowledge/versions/{$v2Id}", [
        'name_es' => 'Rendimiento HGT V2 Corregido',
    ])->assertOk()->assertJsonPath('version.status', 'draft');
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/submit")->assertOk();

    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/approve", [
        'comment' => 'V2 approved',
        'effective_from' => '2026-06-01',
    ])->assertOk()
        ->assertJsonPath('version.status', 'active')
        ->assertJsonPath('rule.active_version_id', $v2Id);

    expect(AiBusinessRuleVersion::findOrFail($v1Id)->status)->toBe(AiBusinessRuleVersion::STATUS_SUPERSEDED);

    // 9. Rollback by re-approval creates pending clone v3 requiring an independent approver
    Sanctum::actingAs($author);
    $rollbackRes = $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/rollback", [
        'target_version_id' => $v1Id,
        'reason' => 'Revert to proven V1 formula',
    ]);
    $rollbackRes->assertOk()
        ->assertJsonPath('version.version_number', 3)
        ->assertJsonPath('version.status', 'pending')
        ->assertJsonPath('version.supersedes_version_id', $v2Id)
        ->assertJsonPath('version.name_en', 'Lifecycle HGT Yield V1 Edited');

    $v3Id = (int) $rollbackRes->json('version.id');

    // Author cannot self-approve rollback
    $this->postJson("/api/ai/business-knowledge/versions/{$v3Id}/approve")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['approved_by']);

    // Independent approver activates rollback v3
    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/versions/{$v3Id}/approve", [
        'comment' => 'Rollback confirmed',
        'effective_from' => '2026-07-01',
    ])->assertOk()
        ->assertJsonPath('version.status', 'active')
        ->assertJsonPath('rule.active_version_id', $v3Id);

    expect(AiBusinessRuleVersion::findOrFail($v2Id)->status)->toBe(AiBusinessRuleVersion::STATUS_SUPERSEDED);

    // Show endpoint includes versions & approval ledger
    $this->getJson("/api/ai/business-knowledge/rules/{$ruleId}")
        ->assertOk()
        ->assertJsonPath('rule.versions_count', 3);

    expect(AiBusinessRuleApproval::where('rule_id', $ruleId)->count())->toBeGreaterThanOrEqual(6);

    // 10. Archive rule
    Sanctum::actingAs($author);
    $archiveRes = $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/archive", [
        'reason' => 'End of lifecycle test',
    ]);
    $archiveRes->assertOk()
        ->assertJsonPath('rule.is_archived', true)
        ->assertJsonPath('rule.active_version_id', null);

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) use ($ruleId): bool {
        if ($ev->model !== 'AiBusinessRule' || $ev->recordId !== $ruleId || ($ev->recordData['action'] ?? null) !== 'archived') {
            return false;
        }
        $channels = array_map(fn ($ch) => $ch instanceof PrivateChannel ? $ch->name : (string) $ch->name, $ev->broadcastOn());

        return $channels === ['private-ai-business-knowledge'] && ($ev->recordData['is_archived'] ?? false) === true;
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Fixtures & SafeFormulaEvaluator via API
// ─────────────────────────────────────────────────────────────────────────────

test('saves fixtures only on draft/rejected versions, passes all 5 HGT fixtures, evaluates AST policies (if/round/missing_refuses/explicit_warning/return_null), and logs test usage safely', function () {
    $author = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_TEST,
    ], false, true, 'FixtureAuthor');

    $approver = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], false, true, 'FixtureApprover');

    $created = bk3ApiCreateRule($author, [
        'code' => 'HGT_FIXTURE_SUITE',
        'tests' => [],
    ]);
    $ruleId = $created['rule_id'];
    $v1Id = $created['version_id'];

    // Save all 5 canonical HGT fixtures on Draft v1
    Sanctum::actingAs($author);
    $fiveHgtFixtures = [
        [
            'name' => 'HGT 1: 600 + 100 / 1000 = 70%',
            'mock_inputs' => [
                'hgt_frozen_production_weight' => 600,
                'hgt_guano_production_weight' => 100,
                'hgt_charge_weight' => 1000,
            ],
            'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
            'expected_value' => 70.0,
        ],
        [
            'name' => 'HGT 2: 700 + 0 / 1000 = 70%',
            'mock_inputs' => [
                'hgt_frozen_production_weight' => 700,
                'hgt_guano_production_weight' => 0,
                'hgt_charge_weight' => 1000,
            ],
            'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
            'expected_value' => 70.0,
        ],
        [
            'name' => 'HGT 3: 0 + 300 / 1000 = 30%',
            'mock_inputs' => [
                'hgt_frozen_production_weight' => 0,
                'hgt_guano_production_weight' => 300,
                'hgt_charge_weight' => 1000,
            ],
            'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
            'expected_value' => 30.0,
        ],
        [
            'name' => 'HGT 4: denom 0 = cannot_calculate',
            'mock_inputs' => [
                'hgt_frozen_production_weight' => 250,
                'hgt_guano_production_weight' => 50,
                'hgt_charge_weight' => 0,
            ],
            'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_CANNOT_CALCULATE,
            'expected_value' => null,
        ],
        [
            'name' => 'HGT 5: 0 + 0 / 1000 = 0%',
            'mock_inputs' => [
                'hgt_frozen_production_weight' => 0,
                'hgt_guano_production_weight' => 0,
                'hgt_charge_weight' => 1000,
            ],
            'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
            'expected_value' => 0.0,
        ],
    ];

    $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/tests", [
        'mode' => 'replace',
        'tests' => $fiveHgtFixtures,
    ])->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(5, 'tests');

    // Run all 5 fixtures + ad-hoc sample_inputs
    $runRes = $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/run-tests", [
        'sample_inputs' => [
            'hgt_frozen_production_weight' => 455.55,
            'hgt_guano_production_weight' => 144.45,
            'hgt_charge_weight' => 800,
        ],
    ]);
    $runRes->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('summary.total', 5)
        ->assertJsonPath('summary.passed', 5)
        ->assertJsonPath('summary.failed', 0)
        ->assertJsonPath('summary.all_passed', true)
        ->assertJsonPath('sample_evaluation.ok', true)
        ->assertJsonPath('sample_evaluation.status', 'ok')
        ->assertJsonPath('sample_evaluation.value', 75);

    // Check usage log recorded action = 'test' without restricted data
    $testLog = AiBusinessKnowledgeUsageLog::query()
        ->where('rule_version_id', $v1Id)
        ->where('action', AiBusinessKnowledgeUsageLog::ACTION_TEST)
        ->latest('id')
        ->first();
    expect($testLog)->not->toBeNull()
        ->and($testLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS)
        ->and($testLog->channel)->toBe(AiBusinessKnowledgeUsageLog::CHANNEL_UI_TEST)
        ->and((float) $testLog->result_value)->toBe(75.0);

    // Explicit warning policy on missing variable
    $warnRun = $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/run-tests", [
        'run_fixtures' => false,
        'sample_inputs' => [
            'hgt_frozen_production_weight' => 500,
            // hgt_guano_production_weight omitted -> explicit_warning treats as 0 + emits warning
            'hgt_charge_weight' => 1000,
        ],
    ]);
    $warnRun->assertOk()
        ->assertJsonPath('sample_evaluation.ok', true)
        ->assertJsonPath('sample_evaluation.value', 50);
    expect($warnRun->json('sample_evaluation.warnings'))->not->toBeEmpty();

    // Submit & approve v1 -> saving tests on ACTIVE version must be blocked (`422`)
    $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/submit")->assertOk();
    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/approve", [
        'effective_from' => '2026-01-01',
    ])->assertOk();

    Sanctum::actingAs($author);
    $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/tests", [
        'mode' => 'replace',
        'tests' => [$fiveHgtFixtures[0]],
    ])->assertStatus(422)->assertJsonValidationErrors(['status']);

    // Branch v2, reject v2 -> saving tests on REJECTED version works; after v2 supersedes v1, saving on SUPERSEDED v1 is blocked (`422`)
    $v2Id = (int) $this->postJson("/api/ai/business-knowledge/rules/{$ruleId}/versions", [
        'base_version_id' => $v1Id,
    ])->assertCreated()->json('version.id');
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/submit")->assertOk();
    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/reject", ['reason' => 'Check tests'])->assertOk();

    Sanctum::actingAs($author);
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/tests", [
        'mode' => 'replace',
        'tests' => [$fiveHgtFixtures[0]],
    ])->assertOk()->assertJsonCount(1, 'tests');

    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/submit")->assertOk();
    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/versions/{$v2Id}/approve", [
        'effective_from' => '2026-02-01',
    ])->assertOk();

    // v1 is now superseded -> saving tests blocked (`422`)
    Sanctum::actingAs($author);
    $this->postJson("/api/ai/business-knowledge/versions/{$v1Id}/tests", [
        'mode' => 'replace',
        'tests' => [$fiveHgtFixtures[0]],
    ])->assertStatus(422)->assertJsonValidationErrors(['status']);

    // Rule testing missing_refuses + return_null + `if` + `round` AST nodes
    $advancedRule = bk3ApiCreateRule($author, [
        'code' => 'ADV_IF_ROUND_POLICY_' . strtoupper(uniqid()),
        'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_RETURN_NULL,
        'null_policy' => AiBusinessRuleVersion::NULL_MISSING_REFUSES,
        'precision' => 2,
        'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
        'formula_ast' => [
            'type' => 'if',
            'condition' => [
                'left' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
                'op' => 'GT',
                'right' => ['type' => 'constant', 'value' => 100],
            ],
            'then' => [
                'type' => 'round',
                'value' => [
                    'type' => 'percentage',
                    'numerator' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
                    'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
                ],
                'precision' => 1,
                'mode' => AiBusinessRuleVersion::ROUND_CEIL,
            ],
            'else' => [
                'type' => 'percentage',
                'numerator' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
                'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
            ],
        ],
        'variables' => [
            [
                'name' => 'hgt_frozen_production_weight',
                'source_key' => 'production_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType']],
            ],
            [
                'name' => 'hgt_charge_weight',
                'source_key' => 'charge_details',
                'aggregate' => 'SUM',
                'field' => 'weight',
                'filters' => [['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType']],
            ],
        ],
        'tests' => [],
    ]);
    $advVerId = $advancedRule['version_id'];

    // 1) `if` true branch + `round` (ceil to 1 decimal): 200 / 300 * 100 = 66.666... -> ceil 1 dec = 66.7
    $this->postJson("/api/ai/business-knowledge/versions/{$advVerId}/run-tests", [
        'run_fixtures' => false,
        'sample_inputs' => [
            'hgt_frozen_production_weight' => 200,
            'hgt_charge_weight' => 300,
        ],
    ])->assertOk()
        ->assertJsonPath('sample_evaluation.ok', true)
        ->assertJsonPath('sample_evaluation.value', 66.7);

    // 2) `else` branch with zero denominator -> `return_null` policy returns status 'null'
    $this->postJson("/api/ai/business-knowledge/versions/{$advVerId}/run-tests", [
        'run_fixtures' => false,
        'sample_inputs' => [
            'hgt_frozen_production_weight' => 50,
            'hgt_charge_weight' => 0,
        ],
    ])->assertOk()
        ->assertJsonPath('sample_evaluation.ok', false)
        ->assertJsonPath('sample_evaluation.status', 'null')
        ->assertJsonPath('sample_evaluation.value', null);

    // 3) `missing_refuses` policy refuses missing/null input
    $this->postJson("/api/ai/business-knowledge/versions/{$advVerId}/run-tests", [
        'run_fixtures' => false,
        'sample_inputs' => [
            'hgt_charge_weight' => 500,
        ],
    ])->assertOk()
        ->assertJsonPath('sample_evaluation.ok', false)
        ->assertJsonPath('sample_evaluation.status', 'missing_input')
        ->assertJsonPath('sample_evaluation.value', null);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Live Period Preview Per-Source RBAC (Zero Admin Bypass)
// ─────────────────────────────────────────────────────────────────────────────

test('enforces all-or-nothing per-source RBAC with zero Super Admin bypass on preview-period', function () {
    $author = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
    ], false, true, 'PreviewAuthor');

    $created = bk3ApiCreateRule($author, ['code' => 'PREVIEW_RBAC_HGT']);
    $versionId = $created['version_id'];

    // Super Admin with ai.business_knowledge.test + production.view WITHOUT charges.view -> 403
    $partialSuperAdmin = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'production.view',
        'ai_prompt.view',
    ], isSuperAdmin: true, isActive: true, namePrefix: 'PartialPreviewSA');

    Sanctum::actingAs($partialSuperAdmin);
    $deniedRes = $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/preview-period", [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-27',
    ]);
    $deniedRes->assertForbidden()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('code', 'source_permission_denied')
        ->assertJsonPath('source_access.allowed', false);

    expect($deniedRes->json('source_access.missing_sources'))->toBe(['charge_details'])
        ->and($deniedRes->json('source_access.missing_permissions'))->toBe(['charges.view']);

    // Denial is logged with outcome = 'denied' and null result_value
    $deniedLog = AiBusinessKnowledgeUsageLog::query()
        ->where('rule_version_id', $versionId)
        ->where('user_id', $partialSuperAdmin->id)
        ->latest('id')
        ->first();
    expect($deniedLog)->not->toBeNull()
        ->and($deniedLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_DENIED)
        ->and($deniedLog->channel)->toBe(AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW)
        ->and($deniedLog->result_value)->toBeNull();

    // User WITH ai.business_knowledge.test + production.view + charges.view -> 200 live Stage 4 preview (cannot_calculate on empty DB)
    $authorizedTester = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_TEST,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false, isActive: true, namePrefix: 'FullPreviewTester');

    Sanctum::actingAs($authorizedTester);
    $okRes = $this->postJson("/api/ai/business-knowledge/versions/{$versionId}/preview-period", [
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-27',
    ]);
    $okRes->assertOk()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('status', 'cannot_calculate')
        ->assertJsonPath('source_access.allowed', true)
        ->assertJsonPath('source_access.missing_sources', [])
        ->assertJsonPath('source_access.missing_permissions', []);

    expect($okRes->json())->not->toHaveKey('engine_pending');
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Notes API Lifecycle & Usage Logs Pagination / Filtering
// ─────────────────────────────────────────────────────────────────────────────

test('supports full Notes API lifecycle with self-approval block and broadcasts, plus paginated/filtered Usage Logs API', function () {
    Event::fake([ModelChanged::class]);

    $author = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_TEST,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ], isSuperAdmin: true, isActive: true, namePrefix: 'NoteAuthor');

    $approver = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: false, isActive: true, namePrefix: 'NoteApprover');

    $createdRule = bk3ApiCreateRule($author, ['code' => 'RULE_FOR_NOTE_LINK']);
    $ruleId = $createdRule['rule_id'];
    $versionId = $createdRule['version_id'];

    Sanctum::actingAs($author);
    $storeNote = $this->postJson('/api/ai/business-knowledge/notes', [
        'code' => 'NOTE_HGT_API_01',
        'category' => AiBusinessKnowledgeNote::CATEGORY_TERMINOLOGY,
        'title_fr' => 'Définition HGT',
        'title_en' => 'HGT Definition',
        'title_es' => 'Definición HGT',
        'title_ar' => 'تعريف HGT',
        'content_fr' => 'Poisson étêté, éviscéré et sans queue.',
        'content_en' => 'Headed, gutted, tailed fish processing.',
        'content_es' => 'Pescado descabezado, eviscerado y sin cola.',
        'keywords' => ['HGT', 'etete', 'headless'],
        'linked_rule_id' => $ruleId,
    ]);
    $storeNote->assertCreated()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('note.code', 'NOTE_HGT_API_01')
        ->assertJsonPath('note.status', 'draft')
        ->assertJsonPath('note.linked_rule_id', $ruleId);

    $noteId = (int) $storeNote->json('note.id');

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) use ($noteId): bool {
        if ($ev->model !== 'AiBusinessKnowledgeNote' || $ev->action !== 'created' || $ev->recordId !== $noteId) {
            return false;
        }
        $channels = array_map(fn ($ch) => $ch instanceof PrivateChannel ? $ch->name : (string) $ch->name, $ev->broadcastOn());
        expect($channels)->toBe(['private-ai-business-knowledge'])
            ->and($channels)->not->toContain('private-model-changes')
            ->and($ev->recordData)->not->toHaveKey('content_en')
            ->and($ev->recordData)->not->toHaveKey('content_fr');

        return true;
    });

    // Update draft note
    $this->putJson("/api/ai/business-knowledge/notes/{$noteId}", [
        'content_en' => 'Headed, gutted, tailed fish processing (updated).',
    ])->assertOk()->assertJsonPath('note.status', 'draft');

    // Submit note -> self-approval blocked
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/submit")
        ->assertOk()
        ->assertJsonPath('note.status', 'pending');

    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/approve")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['approved_by']);

    // Independent approver rejects without reason (422), then rejects with reason
    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/reject", ['reason' => ''])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/reject", [
        'reason' => 'Clarify Arabic title',
    ])->assertOk()
        ->assertJsonPath('note.status', 'rejected')
        ->assertJsonPath('note.rejection_reason', 'Clarify Arabic title');

    // Author updates rejected note, re-submits, independent approver approves
    Sanctum::actingAs($author);
    $this->putJson("/api/ai/business-knowledge/notes/{$noteId}", [
        'title_ar' => 'تعريف عملية الحوت HGT',
    ])->assertOk()->assertJsonPath('note.status', 'draft');
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/submit")->assertOk();

    Sanctum::actingAs($approver);
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/approve")
        ->assertOk()
        ->assertJsonPath('note.status', 'active');

    // Notes list filter by category & status
    $this->getJson('/api/ai/business-knowledge/notes?category=terminology&status=active')
        ->assertOk()
        ->assertJsonCount(1, 'notes')
        ->assertJsonPath('notes.0.id', $noteId);

    // Archive note
    Sanctum::actingAs($author);
    $this->postJson("/api/ai/business-knowledge/notes/{$noteId}/archive")
        ->assertOk()
        ->assertJsonPath('note.status', 'archived');

    // Usage logs pagination & filtering
    AiBusinessKnowledgeUsageLog::create([
        'rule_id' => $ruleId,
        'rule_version_id' => $versionId,
        'version_number' => 1,
        'user_id' => $author->id,
        'channel' => AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL,
        'action' => AiBusinessKnowledgeUsageLog::ACTION_CALCULATE,
        'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS,
        'result_value' => 70.0,
        'result_unit' => '%',
        'created_at' => now(),
    ]);
    AiBusinessKnowledgeUsageLog::create([
        'rule_id' => $ruleId,
        'rule_version_id' => $versionId,
        'version_number' => 1,
        'user_id' => $author->id,
        'channel' => AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
        'action' => AiBusinessKnowledgeUsageLog::ACTION_TEST,
        'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
        'denied_reason' => 'Missing charges.view',
        'result_value' => null,
        'created_at' => now(),
    ]);
    AiBusinessKnowledgeUsageLog::create([
        'rule_id' => $ruleId,
        'rule_version_id' => $versionId,
        'version_number' => 1,
        'user_id' => $author->id,
        'channel' => AiBusinessKnowledgeUsageLog::CHANNEL_UI_TEST,
        'action' => AiBusinessKnowledgeUsageLog::ACTION_TEST,
        'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS,
        'result_value' => 72.5,
        'created_at' => now(),
    ]);

    $paginated = $this->getJson("/api/ai/business-knowledge/usage-logs?rule_id={$ruleId}&per_page=2&page=1");
    $paginated->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(2, 'logs')
        ->assertJsonPath('pagination.per_page', 2)
        ->assertJsonPath('pagination.total', 3)
        ->assertJsonPath('pagination.last_page', 2);

    $filtered = $this->getJson("/api/ai/business-knowledge/usage-logs?rule_id={$ruleId}&outcome=denied&action=test");
    $filtered->assertOk()
        ->assertJsonCount(1, 'logs')
        ->assertJsonPath('logs.0.outcome', 'denied')
        ->assertJsonPath('logs.0.result_value', null);
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Multilingual Search via GET /rules?q=...
// ─────────────────────────────────────────────────────────────────────────────

test('searches rules cleanly via GET /rules?q=... across FR, EN, ES, Arabic, and Darija keywords and aliases', function () {
    $user = bk3MakeUser([
        BusinessKnowledgePermissionGuard::PERM_VIEW,
        BusinessKnowledgePermissionGuard::PERM_CREATE,
    ], false, true, 'SearchUser');

    bk3ApiCreateRule($user, [
        'code' => 'MULTILINGUAL_SARDINE_HGT',
        'name_fr' => 'Rendement Équivalent Sardine HGT',
        'name_en' => 'Sardine HGT Yield Rate',
        'name_es' => 'Tasa de Rendimiento Sardina HGT',
        'name_ar' => 'نسبة مردود السردين',
        'keywords' => ['rendement_fr_kw', 'yield_en_kw', 'rendimiento_es_kw', 'مردود_عربي', 'nisfia_darija'],
        'aliases' => [
            ['locale' => 'fr', 'alias' => 'Rendement Éviscéré Spécial', 'is_primary' => true],
            ['locale' => 'en', 'alias' => 'Headed Gutted Yield', 'is_primary' => true],
            ['locale' => 'es', 'alias' => 'Rendimiento Descabezado', 'is_primary' => true],
            ['locale' => 'ar', 'alias' => 'نسبة إنتاج الحوت الأبيض', 'is_primary' => false],
            ['locale' => 'darija', 'alias' => 'نسبة ديال الحوت سردين', 'is_primary' => false],
        ],
    ]);

    bk3ApiCreateRule($user, [
        'code' => 'OTHER_FUEL_COST_RULE',
        'category' => AiBusinessRule::CATEGORY_COSTING,
        'name_fr' => 'Coût Carburant Flotte',
        'name_en' => 'Fleet Fuel Cost',
        'name_es' => 'Costo Combustible Flota',
        'name_ar' => 'تكلفة الوقود',
        'keywords' => ['fuel_only_kw'],
        'aliases' => [
            ['locale' => 'en', 'alias' => 'Fleet Fuel Ratio', 'is_primary' => true],
        ],
    ]);

    Sanctum::actingAs($user);

    $queries = [
        'FR accent-folded alias' => 'rendement eviscere special',
        'EN alias' => 'Headed Gutted Yield',
        'ES keyword/alias' => 'Rendimiento Descabezado',
        'Arabic with tashkeel & alef variants' => 'نِسْبَةُ إِنْتَاج الحوت الابيض',
        'Darija alias' => 'نسبة ديال الحوت سردين',
        'Darija Latin keyword' => 'nisfia_darija',
    ];

    foreach ($queries as $label => $q) {
        $res = $this->getJson('/api/ai/business-knowledge/rules?q=' . urlencode($q));
        $res->assertOk()
            ->assertJsonCount(1, 'rules')
            ->assertJsonPath('rules.0.code', 'MULTILINGUAL_SARDINE_HGT');
    }

    // Non-matching query returns empty list cleanly
    $this->getJson('/api/ai/business-knowledge/rules?q=' . urlencode('completely_nonexistent_token_999'))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(0, 'rules');
});
