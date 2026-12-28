<?php

use App\Models\AiBusinessKnowledgeNote;
use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleAlias;
use App\Models\AiBusinessRuleApproval;
use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;
use App\Models\AiToolCall;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\Agent\AiPermissionGuard;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeAuditService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeNoteService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSearchService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSourceRegistry;
use App\Services\Ai\BusinessKnowledge\RuleAstValidator;
use App\Services\Ai\ErpSchemaInspector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

/**
 * Create a user backed by a DB role with exact permissions and super-admin flag.
 *
 * @param array<int, string> $permissions
 */
function bkMakeUser(array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true): User
{
    $role = Role::create([
        'name' => 'BK Role ' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Build a valid canonical HGT yield rule payload.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function bkHgtPayload(array $overrides = []): array
{
    $base = [
        'code' => 'PRODUCTION_HGT_YIELD_' . strtoupper(uniqid()),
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
 * Helper to create, submit, and approve a rule using two distinct users.
 *
 * @param array<string, mixed> $overrides
 * @return array{rule: AiBusinessRule, version: AiBusinessRuleVersion}
 */
function bkCreateAndApproveRule(
    User $author,
    User $approver,
    array $overrides = [],
    ?string $effectiveFrom = null
): array {
    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    $rule = $ruleService->createDraft($author, bkHgtPayload($overrides));
    $draft = $rule->versions->firstOrFail();
    $ruleService->submitForApproval($author, $draft);
    $active = $ruleService->approveVersion($approver, $draft, 'Approved in test', $effectiveFrom);

    return [
        'rule' => $rule->fresh(['activeVersion', 'versions']),
        'version' => $active,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Scoped Reversible Migration
// ─────────────────────────────────────────────────────────────────────────────

it('creates all 7 ai_business_* tables with expected columns and indexes and reverses cleanly via down() and up()', function () {
    $expectedTables = [
        'ai_business_rules' => [
            'columns' => ['id', 'code', 'category', 'scope', 'rule_type', 'active_version_id', 'latest_version_number', 'is_archived', 'created_by'],
            'indexes' => ['ai_bk_rules_code_uq', 'ai_bk_rules_cat_idx', 'ai_bk_rules_active_ver_idx', 'ai_bk_rules_archived_idx'],
        ],
        'ai_business_rule_versions' => [
            'columns' => ['id', 'rule_id', 'version_number', 'status', 'name_fr', 'name_en', 'name_es', 'formula_ast', 'variables', 'immutable_hash', 'effective_from', 'effective_to', 'supersedes_version_id'],
            'indexes' => ['ai_bk_rv_rule_ver_uq', 'ai_bk_rv_status_idx', 'ai_bk_rv_status_eff_idx', 'ai_bk_rv_supersedes_idx'],
        ],
        'ai_business_rule_aliases' => [
            'columns' => ['id', 'rule_id', 'rule_version_id', 'locale', 'alias', 'normalized_alias', 'is_primary'],
            'indexes' => ['ai_bk_ra_ver_loc_norm_uq', 'ai_bk_ra_locale_idx', 'ai_bk_ra_norm_idx'],
        ],
        'ai_business_rule_tests' => [
            'columns' => ['id', 'rule_version_id', 'name', 'mock_inputs', 'expected_status', 'expected_value', 'tolerance', 'created_by'],
            'indexes' => ['ai_bk_rt_ver_idx'],
        ],
        'ai_business_rule_approvals' => [
            'columns' => ['id', 'rule_id', 'rule_version_id', 'action', 'actor_id', 'actor_role', 'comment', 'created_at'],
            'indexes' => ['ai_bk_rap_action_idx', 'ai_bk_rap_rule_created_idx', 'ai_bk_rap_ver_idx'],
        ],
        'ai_business_knowledge_notes' => [
            'columns' => ['id', 'code', 'category', 'status', 'title_fr', 'title_en', 'title_es', 'linked_rule_id', 'created_by'],
            'indexes' => ['ai_bk_notes_code_uq', 'ai_bk_notes_cat_idx', 'ai_bk_notes_status_idx'],
        ],
        'ai_business_knowledge_usage_logs' => [
            'columns' => ['id', 'rule_id', 'rule_version_id', 'version_number', 'immutable_hash', 'user_id', 'channel', 'action', 'period_start', 'period_end', 'filters', 'outcome', 'result_value', 'created_at'],
            'indexes' => ['ai_bk_ul_outcome_idx', 'ai_bk_ul_run_idx', 'ai_bk_ul_rule_created_idx', 'ai_bk_ul_user_created_idx'],
        ],
    ];

    foreach ($expectedTables as $table => $spec) {
        expect(Schema::hasTable($table))->toBeTrue("Expected table {$table} to exist.")
            ->and(Schema::hasColumns($table, $spec['columns']))->toBeTrue("Missing expected columns on {$table}.");

        $indexNames = collect(Schema::getIndexes($table))->pluck('name')->all();
        foreach ($spec['indexes'] as $idxName) {
            expect($indexNames)->toContain($idxName);
        }
    }

    $migration = require database_path('migrations/2026_12_27_100001_create_ai_business_knowledge_tables.php');
    $migration->down();

    foreach (array_keys($expectedTables) as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Expected down() to drop {$table}.");
    }

    $migration->up();

    foreach ($expectedTables as $table => $spec) {
        expect(Schema::hasTable($table))->toBeTrue("Expected up() to recreate {$table}.")
            ->and(Schema::hasColumns($table, $spec['columns']))->toBeTrue("Missing expected columns on recreated {$table}.");

        $indexNames = collect(Schema::getIndexes($table))->pluck('name')->all();
        foreach ($spec['indexes'] as $idxName) {
            expect($indexNames)->toContain($idxName);
        }
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Draft / Pending / Rejected / Archived / Expired Non-Executable
// ─────────────────────────────────────────────────────────────────────────────

it('never returns draft, pending, rejected, archived, or expired rules as executable in search or calculation resolution', function () {
    $author = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ]);
    $approver = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ]);

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);

    // 1. Draft rule
    $draftRule = $ruleService->createDraft($author, bkHgtPayload([
        'code' => 'RULE_NON_EXEC_DRAFT',
        'aliases' => [['locale' => 'en', 'alias' => 'nonexec_draft_token', 'is_primary' => true]],
    ]));
    expect($searchService->search('nonexec_draft_token')['methodology_defined'])->toBeFalse();
    $resDraft = $searchService->resolveVersionForCalculation($draftRule, '2026-06-01', '2026-06-30', 1);
    expect($resDraft['ok'])->toBeFalse()->and($resDraft['reason'])->toBe('unapproved_version');
    expect($searchService->resolveVersionForCalculation($draftRule, '2026-06-01', '2026-06-30')['ok'])->toBeFalse();

    // 2. Pending rule
    $pendingRule = $ruleService->createDraft($author, bkHgtPayload([
        'code' => 'RULE_NON_EXEC_PENDING',
        'aliases' => [['locale' => 'en', 'alias' => 'nonexec_pending_token', 'is_primary' => true]],
    ]));
    $ruleService->submitForApproval($author, $pendingRule->versions->first());
    expect($searchService->search('nonexec_pending_token')['methodology_defined'])->toBeFalse();
    $resPending = $searchService->resolveVersionForCalculation($pendingRule, '2026-06-01', '2026-06-30', 1);
    expect($resPending['ok'])->toBeFalse()->and($resPending['reason'])->toBe('unapproved_version');

    // 3. Rejected rule
    $rejectedRule = $ruleService->createDraft($author, bkHgtPayload([
        'code' => 'RULE_NON_EXEC_REJECTED',
        'aliases' => [['locale' => 'en', 'alias' => 'nonexec_rejected_token', 'is_primary' => true]],
    ]));
    $rejectedV1 = $rejectedRule->versions->first();
    $ruleService->submitForApproval($author, $rejectedV1);
    $ruleService->rejectVersion($approver, $rejectedV1, 'Formula scope needs refinement.');
    expect($searchService->search('nonexec_rejected_token')['methodology_defined'])->toBeFalse();
    $resRejected = $searchService->resolveVersionForCalculation($rejectedRule, '2026-06-01', '2026-06-30', 1);
    expect($resRejected['ok'])->toBeFalse()->and($resRejected['reason'])->toBe('unapproved_version');

    // 4. Archived rule
    $archivedCreated = bkCreateAndApproveRule($author, $approver, [
        'code' => 'RULE_NON_EXEC_ARCHIVED',
        'aliases' => [['locale' => 'en', 'alias' => 'nonexec_archived_token', 'is_primary' => true]],
    ], '2026-01-01');
    $archivedRule = $ruleService->archiveRule($author, $archivedCreated['rule'], 'Retired policy');
    expect($searchService->search('nonexec_archived_token', asOfDate: '2026-06-01')['methodology_defined'])->toBeFalse();
    $resArchived = $searchService->resolveVersionForCalculation($archivedRule, '2026-06-01', '2026-06-30');
    expect($resArchived['ok'])->toBeFalse()->and($resArchived['reason'])->toBe('rule_archived');

    // 5. Expired effective window (active v1 effective_from 2026-01-01, then superseded/expired before 2026-06-01)
    $expiredCreated = bkCreateAndApproveRule($author, $approver, [
        'code' => 'RULE_NON_EXEC_EXPIRED',
        'aliases' => [['locale' => 'en', 'alias' => 'nonexec_expired_token', 'is_primary' => true]],
    ], '2026-01-01');
    // Force an approved window that ended on 2026-03-31 via v2 or test boundary
    // Branch v2 and approve starting 2026-04-01 with a different alias, then test v1 explicit request in May
    $v2Draft = $ruleService->branchNewDraftVersion($author, $expiredCreated['rule'], $expiredCreated['version'], [
        'aliases' => [['locale' => 'en', 'alias' => 'nonexec_v2_only_token', 'is_primary' => true]],
    ]);
    $ruleService->submitForApproval($author, $v2Draft);
    $ruleService->approveVersion($approver, $v2Draft, 'V2 effective April', '2026-04-01');

    // Searching old v1-only alias in May 2026 (after v1 expired on 2026-03-31) must return nothing
    expect($searchService->search('nonexec_expired_token', periodStart: '2026-05-01', periodEnd: '2026-05-31')['methodology_defined'])->toBeFalse();
    $resExpiredV1 = $searchService->resolveVersionForCalculation($expiredCreated['rule'], '2026-05-01', '2026-05-31', 1);
    expect($resExpiredV1['ok'])->toBeFalse()->and($resExpiredV1['reason'])->toBe('version_not_effective_for_period');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Immutable Approved Versioning & Active Edit
// ─────────────────────────────────────────────────────────────────────────────

it('enforces immutable approved versions, blocks active/superseded edits, branches new drafts, and scopes aliases per version', function () {
    $author = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
    ]);
    $approver = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ]);

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);

    $created = bkCreateAndApproveRule($author, $approver, [
        'code' => 'RULE_IMMUTABLE_V1',
        'aliases' => [
            ['locale' => 'en', 'alias' => 'alpha_v1_alias', 'is_primary' => true],
        ],
    ], '2026-01-01');

    $rule = $created['rule'];
    $v1 = $created['version'];
    $originalHash = $v1->immutable_hash;

    expect($v1->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($originalHash)->not->toBeNull()
        ->and(strlen((string) $originalHash))->toBe(64);

    // 1. updateDraft() on active version must throw ValidationException
    expect(fn () => $ruleService->updateDraft($author, $v1, ['name_en' => 'Tampered Name']))
        ->toThrow(ValidationException::class);

    // 2. Direct Eloquent mutation on immutable fields of approved version must throw LogicException
    expect(function () use ($v1) {
        $v1->formula_ast = ['type' => 'constant', 'value' => 42];
        $v1->save();
    })->toThrow(LogicException::class);

    $v1->refresh();
    expect(function () use ($v1) {
        $v1->variables = [['name' => 'tampered', 'source_key' => 'charge_details', 'aggregate' => 'SUM', 'field' => 'weight', 'filters' => []]];
        $v1->save();
    })->toThrow(LogicException::class);

    $v1->refresh();
    expect(function () use ($v1) {
        $v1->zero_denominator_policy = AiBusinessRuleVersion::ZERO_DENOM_RETURN_ZERO;
        $v1->save();
    })->toThrow(LogicException::class);

    // 3. Branching creates Draft v2 with supersedes_version_id without altering v1
    $v2Draft = $ruleService->branchNewDraftVersion($author, $rule, $v1, [
        'name_en' => 'HGT Production Yield V2 Draft',
        'aliases' => [
            ['locale' => 'en', 'alias' => 'alpha_v1_alias', 'is_primary' => true],
            ['locale' => 'en', 'alias' => 'beta_v2_draft_only_alias', 'is_primary' => false],
        ],
    ], 'Adding second draft alias');

    $v1->refresh();
    expect($v2Draft->version_number)->toBe(2)
        ->and($v2Draft->status)->toBe(AiBusinessRuleVersion::STATUS_DRAFT)
        ->and($v2Draft->supersedes_version_id)->toBe($v1->id)
        ->and($v1->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($v1->immutable_hash)->toBe($originalHash);

    // 4. Version-scoped aliases: Draft v2 alias does NOT pollute live search for Active v1
    $draftAliasSearch = $searchService->search('beta_v2_draft_only_alias', asOfDate: '2026-06-01');
    expect($draftAliasSearch['methodology_defined'])->toBeFalse();

    $liveAliasSearch = $searchService->search('alpha_v1_alias', asOfDate: '2026-06-01');
    expect($liveAliasSearch['methodology_defined'])->toBeTrue()
        ->and($liveAliasSearch['selected_rule']['version_number'])->toBe(1);

    // 5. Approve v2 -> v1 becomes superseded and updateDraft() on superseded v1 also fails
    $ruleService->submitForApproval($author, $v2Draft);
    $ruleService->approveVersion($approver, $v2Draft, 'Activate v2', '2026-07-01');
    $v1->refresh();

    expect($v1->status)->toBe(AiBusinessRuleVersion::STATUS_SUPERSEDED);
    expect(fn () => $ruleService->updateDraft($author, $v1, ['name_en' => 'Edit Superseded']))
        ->toThrow(ValidationException::class);
});

it('blocks deleting/forceDeleting approved versions, mutating approved metadata/submission fields, and invalid effective_to changes while preserving supersession and archive transitions', function () {
    $author = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ]);
    $approver = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ]);

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);

    $created = bkCreateAndApproveRule($author, $approver, [
        'code' => 'RULE_IMMUTABILITY_PATCH_REGRESSION',
    ], '2026-01-01');

    $rule = $created['rule'];
    $v1 = $created['version'];

    // 1. Mutating metadata/display/submission fields on an active approved version throws LogicException
    $immutableMetaMutations = [
        'name_en' => 'Tampered English Name',
        'formula_human_en' => 'Tampered Formula Text',
        'keywords' => ['tampered_kw'],
        'submitted_by' => $approver->id,
        'change_reason' => 'Tampered Reason',
    ];

    foreach ($immutableMetaMutations as $field => $value) {
        $v1->refresh();
        expect(function () use ($v1, $field, $value) {
            $v1->{$field} = $value;
            $v1->save();
        })->toThrow(LogicException::class);
    }

    // 2. Mutating effective_to while version remains active throws LogicException
    $v1->refresh();
    expect(function () use ($v1) {
        $v1->effective_to = '2026-12-31';
        $v1->save();
    })->toThrow(LogicException::class);

    // 3. delete() and forceDelete() on an active version throw LogicException
    $v1->refresh();
    expect(fn () => $v1->delete())->toThrow(LogicException::class);
    expect(fn () => $v1->forceDelete())->toThrow(LogicException::class);
    expect(AiBusinessRuleVersion::find($v1->id))->not->toBeNull();

    // 4. approveVersion() superseding v1 (active -> superseded with effective_to) still succeeds
    $v2Draft = $ruleService->branchNewDraftVersion($author, $rule, $v1, [
        'name_en' => 'HGT Yield V2',
    ], 'Supersede v1');
    $ruleService->submitForApproval($author, $v2Draft);
    $v2 = $ruleService->approveVersion($approver, $v2Draft, 'Approve v2', '2026-07-01');

    $v1->refresh();
    expect($v1->status)->toBe(AiBusinessRuleVersion::STATUS_SUPERSEDED)
        ->and($v1->effective_to?->format('Y-m-d'))->toBe('2026-06-30');

    // Mutating effective_to, delete(), or forceDelete() on a superseded version throws LogicException
    expect(function () use ($v1) {
        $v1->effective_to = '2026-08-01';
        $v1->save();
    })->toThrow(LogicException::class);
    $v1->refresh();
    expect(fn () => $v1->delete())->toThrow(LogicException::class);
    expect(fn () => $v1->forceDelete())->toThrow(LogicException::class);

    // 5. archiveRule() archiving v2 (active -> archived with effective_to) still succeeds
    $ruleService->archiveRule($author, $rule->fresh(), 'Archive rule test');
    $v2->refresh();
    expect($v2->status)->toBe(AiBusinessRuleVersion::STATUS_ARCHIVED)
        ->and($v2->effective_to)->not->toBeNull();

    // Mutating effective_to, delete(), or forceDelete() on an archived approved version throws LogicException
    expect(function () use ($v2) {
        $v2->effective_to = '2027-01-01';
        $v2->save();
    })->toThrow(LogicException::class);
    $v2->refresh();
    expect(fn () => $v2->delete())->toThrow(LogicException::class);
    expect(fn () => $v2->forceDelete())->toThrow(LogicException::class);
    expect(AiBusinessRuleVersion::find($v2->id))->not->toBeNull();
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Approval Workflow, Self-Approval Blocked & Rollback by Re-Approval
// ─────────────────────────────────────────────────────────────────────────────

it('blocks self-approval even for super admins, enforces append-only approvals with mandatory rejection reason, and supports rollback by re-approval', function () {
    $superSubmitter = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: true);

    $independentApprover = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ], isSuperAdmin: false);

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);

    // 1. Create and submit v1 as superSubmitter
    $rule = $ruleService->createDraft($superSubmitter, bkHgtPayload([
        'code' => 'RULE_APPROVAL_FLOW',
        'name_en' => 'HGT Yield V1',
    ]));
    $v1 = $rule->versions->first();
    $ruleService->submitForApproval($superSubmitter, $v1);

    // Self-approval MUST fail even when user is_super_admin = true and holds approve permission
    expect(fn () => $ruleService->approveVersion($superSubmitter, $v1, 'Self approve attempt'))
        ->toThrow(ValidationException::class);

    // Independent approver approves v1
    $v1Active = $ruleService->approveVersion($independentApprover, $v1, 'Independent sign-off', '2026-01-01');
    expect($v1Active->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE);

    // 2. Branch v2, submit, test rejectVersion empty vs non-empty reason
    $v2 = $ruleService->branchNewDraftVersion($superSubmitter, $rule, $v1Active, [
        'name_en' => 'HGT Yield V2',
    ], 'Trying v2');
    $ruleService->submitForApproval($superSubmitter, $v2);

    expect(fn () => $ruleService->rejectVersion($independentApprover, $v2, '   '))
        ->toThrow(ValidationException::class);

    $v2Rejected = $ruleService->rejectVersion($independentApprover, $v2, 'Missing guano validation');
    expect($v2Rejected->status)->toBe(AiBusinessRuleVersion::STATUS_REJECTED)
        ->and($v2Rejected->rejection_reason)->toBe('Missing guano validation');

    $rejectedLedger = AiBusinessRuleApproval::query()
        ->where('rule_version_id', $v2->id)
        ->where('action', AiBusinessRuleApproval::ACTION_REJECTED)
        ->first();
    expect($rejectedLedger)->not->toBeNull()
        ->and($rejectedLedger->comment)->toBe('Missing guano validation');

    // Append-only ledger: update or delete throws LogicException
    expect(function () use ($rejectedLedger) {
        $rejectedLedger->comment = 'Tampered';
        $rejectedLedger->save();
    })->toThrow(LogicException::class);

    expect(fn () => $rejectedLedger->delete())
        ->toThrow(LogicException::class);

    // Re-submit & approve v2 so v2 is active before rollback
    $ruleService->updateDraft($superSubmitter, $v2Rejected, ['name_en' => 'HGT Yield V2 Fixed']);
    $ruleService->submitForApproval($superSubmitter, $v2Rejected);
    $v2Active = $ruleService->approveVersion($independentApprover, $v2Rejected, 'V2 approved', '2026-06-01');
    expect($v2Active->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE);

    // 3. Rollback to v1 by re-approval
    $v3RollbackPending = $ruleService->requestRollbackByReapproval(
        $superSubmitter,
        $rule->fresh(),
        $v1Active->fresh(),
        'Revert to v1 methodology'
    );

    expect($v3RollbackPending->version_number)->toBe(3)
        ->and($v3RollbackPending->status)->toBe(AiBusinessRuleVersion::STATUS_PENDING)
        ->and($v3RollbackPending->supersedes_version_id)->toBe($v2Active->id)
        ->and($v3RollbackPending->name_en)->toBe('HGT Yield V1');

    $rollbackLedger = AiBusinessRuleApproval::query()
        ->where('rule_version_id', $v3RollbackPending->id)
        ->where('action', AiBusinessRuleApproval::ACTION_ROLLED_BACK)
        ->first();
    expect($rollbackLedger)->not->toBeNull()
        ->and($rollbackLedger->comment)->toBe('Revert to v1 methodology');

    // Requester cannot self-approve the rollback
    expect(fn () => $ruleService->approveVersion($superSubmitter, $v3RollbackPending))
        ->toThrow(ValidationException::class);

    // Different approver activates v3 rollback
    $v3Active = $ruleService->approveVersion($independentApprover, $v3RollbackPending, 'Rollback approved', '2026-07-01');
    $rule->refresh();
    $v2Active->refresh();

    expect($v3Active->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($rule->active_version_id)->toBe($v3Active->id)
        ->and($v2Active->status)->toBe(AiBusinessRuleVersion::STATUS_SUPERSEDED);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Correction A — Historical Version Resolution by Effective Period
// ─────────────────────────────────────────────────────────────────────────────

it('resolves historical approved versions by effective period, refuses out-of-period explicit versions, and detects period boundary conflicts', function () {
    $author = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
    ]);
    $approver = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ]);

    /** @var BusinessKnowledgeRuleService $ruleService */
    $ruleService = app(BusinessKnowledgeRuleService::class);
    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);

    $created = bkCreateAndApproveRule($author, $approver, [
        'code' => 'RULE_HIST_PERIOD',
        'aliases' => [['locale' => 'en', 'alias' => 'hist_period_alias', 'is_primary' => true]],
    ], '2026-01-01');

    $rule = $created['rule'];
    $v1 = $created['version'];

    $v2Draft = $ruleService->branchNewDraftVersion($author, $rule, $v1, [
        'name_en' => 'HGT Yield Revised July',
    ]);
    $ruleService->submitForApproval($author, $v2Draft);
    $v2 = $ruleService->approveVersion($approver, $v2Draft, 'V2 effective July 1', '2026-07-01');

    $v1->refresh();
    expect($v1->status)->toBe(AiBusinessRuleVersion::STATUS_SUPERSEDED)
        ->and($v1->effective_from?->format('Y-m-d'))->toBe('2026-01-01')
        ->and($v1->effective_to?->format('Y-m-d'))->toBe('2026-06-30')
        ->and($v2->status)->toBe(AiBusinessRuleVersion::STATUS_ACTIVE)
        ->and($v2->effective_from?->format('Y-m-d'))->toBe('2026-07-01')
        ->and($v2->effective_to)->toBeNull();

    // 1. Historical period 2026-03-01..2026-03-31 resolves v1 (never silently substitutes v2)
    $marchRes = $searchService->resolveVersionForCalculation($rule, '2026-03-01', '2026-03-31');
    expect($marchRes['ok'])->toBeTrue()
        ->and($marchRes['period_version_conflict'])->toBeFalse()
        ->and($marchRes['version']->id)->toBe($v1->id)
        ->and($marchRes['version']->version_number)->toBe(1);

    // Search in March also selects v1
    $marchSearch = $searchService->search('hist_period_alias', periodStart: '2026-03-01', periodEnd: '2026-03-31');
    expect($marchSearch['methodology_defined'])->toBeTrue()
        ->and($marchSearch['selected_rule']['version_number'])->toBe(1);

    // 2. Requesting v2 explicitly for March 2026 is refused as non-applicable to that period
    $explicitV2InMarch = $searchService->resolveVersionForCalculation($rule, '2026-03-01', '2026-03-31', 2);
    expect($explicitV2InMarch['ok'])->toBeFalse()
        ->and($explicitV2InMarch['reason'])->toBe('version_not_effective_for_period');

    // 3. Period spanning 2026-06-15..2026-07-15 detects period_version_conflict
    $spanningRes = $searchService->resolveVersionForCalculation($rule, '2026-06-15', '2026-07-15');
    expect($spanningRes['ok'])->toBeFalse()
        ->and($spanningRes['outcome'])->toBe('conflict')
        ->and($spanningRes['period_version_conflict'])->toBeTrue()
        ->and($spanningRes['conflicting_versions'])->toHaveCount(2);

    $spanningSearch = $searchService->search('hist_period_alias', periodStart: '2026-06-15', periodEnd: '2026-07-15');
    expect($spanningSearch['rules'][0]['period_version_conflict'])->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Correction B — Deterministic Conflict Handling
// ─────────────────────────────────────────────────────────────────────────────

it('detects conflict_detected when two equally applicable active rules match with identical specificity instead of choosing by DB id', function () {
    $author = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
    ]);
    $approver = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ]);

    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);

    // Rule A (created first -> lower ID)
    bkCreateAndApproveRule($author, $approver, [
        'code' => 'ZZZ_METHOD_A',
        'category' => AiBusinessRule::CATEGORY_PRODUCTION_YIELD,
        'scope' => AiBusinessRule::SCOPE_PRODUCTION,
        'name_en' => 'Method A Yield',
        'name_fr' => 'Méthode A',
        'name_es' => 'Método A',
        'aliases' => [['locale' => 'en', 'alias' => 'hgt shared metric', 'is_primary' => true]],
    ], '2026-01-01');

    // Rule B (created second -> higher ID, different methodology)
    bkCreateAndApproveRule($author, $approver, [
        'code' => 'AAA_METHOD_B',
        'category' => AiBusinessRule::CATEGORY_PRODUCTION_YIELD,
        'scope' => AiBusinessRule::SCOPE_PRODUCTION,
        'name_en' => 'Method B Yield',
        'name_fr' => 'Méthode B',
        'name_es' => 'Método B',
        'formula_ast' => [
            'type' => 'percentage',
            'numerator' => ['type' => 'variable', 'name' => 'hgt_frozen_production_weight'],
            'denominator' => ['type' => 'variable', 'name' => 'hgt_charge_weight'],
        ],
        'aliases' => [['locale' => 'en', 'alias' => 'hgt shared metric', 'is_primary' => true]],
    ], '2026-01-01');

    $result = $searchService->search('hgt shared metric', asOfDate: '2026-06-01');

    expect($result['methodology_defined'])->toBeTrue()
        ->and($result['conflict_detected'])->toBeTrue()
        ->and($result['selected_rule'])->toBeNull()
        ->and($result['conflicting_rules'])->toHaveCount(2);

    // Verify hierarchy resolves deterministically when one rule genuinely has higher scope specificity
    bkCreateAndApproveRule($author, $approver, [
        'code' => 'EXACT_UNIQUE_RULE',
        'category' => AiBusinessRule::CATEGORY_COSTING,
        'scope' => AiBusinessRule::SCOPE_CHARGES,
        'name_en' => 'Specific Charges Cost Rule',
        'name_fr' => 'Coût Charges Spécifique',
        'name_es' => 'Costo Cargas Específico',
        'aliases' => [['locale' => 'en', 'alias' => 'scoped cost metric', 'is_primary' => true]],
    ], '2026-01-01');

    bkCreateAndApproveRule($author, $approver, [
        'code' => 'GENERIC_COMPANY_RULE',
        'category' => AiBusinessRule::CATEGORY_COSTING,
        'scope' => AiBusinessRule::SCOPE_COMPANY,
        'name_en' => 'Company Cost Rule',
        'name_fr' => 'Coût Entreprise',
        'name_es' => 'Costo Empresa',
        'aliases' => [['locale' => 'en', 'alias' => 'scoped cost metric', 'is_primary' => true]],
    ], '2026-01-01');

    $disambiguated = $searchService->search('scoped cost metric', scope: AiBusinessRule::SCOPE_CHARGES, asOfDate: '2026-06-01');
    expect($disambiguated['conflict_detected'])->toBeFalse()
        ->and($disambiguated['selected_rule']['code'])->toBe('EXACT_UNIQUE_RULE');
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Zero Admin/Super-Admin Bypass & Privacy
// ─────────────────────────────────────────────────────────────────────────────

it('enforces zero super-admin bypass across BusinessKnowledgePermissionGuard, AiPermissionGuard, all-or-nothing per-source checks, immediate DB revocation, blocked ai_business_* schema access, and scrubbed usage audits', function () {
    $author = bkMakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bkMakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);

    $created = bkCreateAndApproveRule($author, $approver, [
        'code' => 'RULE_RBAC_MULTI_SOURCE',
    ], '2026-01-01');
    $version = $created['version'];

    /** @var BusinessKnowledgePermissionGuard $bkGuard */
    $bkGuard = app(BusinessKnowledgePermissionGuard::class);
    /** @var BusinessKnowledgeSourceRegistry $registry */
    $registry = app(BusinessKnowledgeSourceRegistry::class);
    /** @var AiPermissionGuard $aiGuard */
    $aiGuard = app(AiPermissionGuard::class);
    /** @var ErpSchemaInspector $schemaInspector */
    $schemaInspector = app(ErpSchemaInspector::class);
    /** @var BusinessKnowledgeAuditService $auditService */
    $auditService = app(BusinessKnowledgeAuditService::class);

    // 1. Super Admin WITHOUT explicit ai.business_knowledge.* or source permissions is DENIED
    $bareSuperAdmin = bkMakeUser(['ai_prompt.view'], isSuperAdmin: true);

    expect($bkGuard->hasExplicitPermission($bareSuperAdmin, BusinessKnowledgePermissionGuard::PERM_USE))->toBeFalse()
        ->and($bkGuard->hasExplicitPermission($bareSuperAdmin, BusinessKnowledgePermissionGuard::PERM_VIEW))->toBeFalse();

    expect(fn () => $bkGuard->assertPermission($bareSuperAdmin, BusinessKnowledgePermissionGuard::PERM_USE))
        ->toThrow(AuthorizationException::class);

    $bareSourceAccess = $bkGuard->canAccessRuleSources($bareSuperAdmin, $version, $registry);
    expect($bareSourceAccess['allowed'])->toBeFalse()
        ->and($bareSourceAccess['missing_sources'])->toContain('production_details', 'charge_details')
        ->and($bareSourceAccess['missing_permissions'])->toContain('production.view', 'charges.view');

    // Stub read-only AI tool requiring ai.business_knowledge.use
    $bkTool = new class implements AiToolInterface {
        public function name(): string { return 'calculate_business_rule'; }
        public function description(): string { return 'Stub tool'; }
        public function parametersSchema(): array { return ['type' => 'object', 'properties' => []]; }
        public function requiredPermissions(): array { return ['ai.business_knowledge.use']; }
        public function isReadOnly(): bool { return true; }
        public function timeoutSeconds(): int { return 10; }
        public function validateArguments(array $arguments): array { return ['valid' => true, 'arguments' => $arguments, 'errors' => []]; }
        public function execute(User $user, array $validatedArguments, array $context = []): array { return ['ok' => true]; }
    };

    $aiToolDenied = $aiGuard->canExecuteTool($bareSuperAdmin, $bkTool);
    expect($aiToolDenied['allowed'])->toBeFalse();

    // History sanitization must also redact ai.business_knowledge.* tool calls for bare super admin
    $sanitizedHistory = $aiGuard->sanitizeConversationHistory($bareSuperAdmin, [[
        'role' => 'assistant',
        'content' => 'HGT Yield is 70%',
        'tool_calls' => [[
            'tool_name' => 'calculate_business_rule',
            'required_permissions' => ['ai.business_knowledge.use'],
            'result_summary' => ['ok' => true],
        ]],
    ]]);
    expect($sanitizedHistory[0]['content'])->toBe(AiPermissionGuard::REDACTED_HISTORY_NOTICE);

    // 2. Super Admin with production.view + ai.business_knowledge.use WITHOUT charges.view is DENIED all-or-nothing
    $partialSuperAdmin = bkMakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
    ], isSuperAdmin: true);

    $partialAccess = $bkGuard->canAccessRuleSources($partialSuperAdmin, $version, $registry);
    expect($partialAccess['allowed'])->toBeFalse()
        ->and($partialAccess['missing_sources'])->toBe(['charge_details'])
        ->and($partialAccess['missing_permissions'])->toBe(['charges.view']);

    // 3. Authorized user -> immediate effect when DB role permission is revoked (even on cached $user instance)
    $authorizedUser = bkMakeUser([
        'ai_prompt.view',
        BusinessKnowledgePermissionGuard::PERM_USE,
        'production.view',
        'charges.view',
    ], isSuperAdmin: false);
    $authorizedUser->load('role');

    expect($bkGuard->hasExplicitPermission($authorizedUser, BusinessKnowledgePermissionGuard::PERM_USE))->toBeTrue()
        ->and($bkGuard->canAccessRuleSources($authorizedUser, $version, $registry)['allowed'])->toBeTrue()
        ->and($aiGuard->canExecuteTool($authorizedUser, $bkTool)['allowed'])->toBeTrue();

    // Revoke in DB directly without refreshing $authorizedUser
    Role::whereKey($authorizedUser->role_id)->update(['permissions' => json_encode(['ai_prompt.view', 'production.view'])]);

    expect($bkGuard->hasExplicitPermission($authorizedUser, BusinessKnowledgePermissionGuard::PERM_USE))->toBeFalse()
        ->and($bkGuard->canAccessRuleSources($authorizedUser, $version, $registry)['allowed'])->toBeFalse()
        ->and($aiGuard->canExecuteTool($authorizedUser, $bkTool)['allowed'])->toBeFalse();

    // 4. ErpSchemaInspector blocks all 7 ai_business_* tables (including for Super Admin)
    $allBkTables = [
        'ai_business_rules',
        'ai_business_rule_versions',
        'ai_business_rule_aliases',
        'ai_business_rule_tests',
        'ai_business_rule_approvals',
        'ai_business_knowledge_notes',
        'ai_business_knowledge_usage_logs',
    ];
    foreach ($allBkTables as $tbl) {
        expect($schemaInspector->isBlockedTable($tbl))->toBeTrue()
            ->and($schemaInspector->isBlockedTable("villamar.{$tbl}"))->toBeTrue()
            ->and($schemaInspector->canUserViewTable($bareSuperAdmin, $tbl))->toBeFalse();
    }

    // 5. Audit logging records reproducibility metadata and scrubs secrets/DB fingerprints, nulling result_value on denied
    $deniedLog = $auditService->logCalculation(
        user: $partialSuperAdmin,
        rule: $created['rule'],
        version: $version,
        periodStart: '2026-01-01',
        periodEnd: '2026-01-31',
        filters: ['date_from' => '2026-01-01', 'secret_token' => 'sk-supersecret123456'],
        outcome: AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
        resultValue: 70.0,
        resultUnit: '%',
        deniedReason: 'Denied due to mysql://root:pass@localhost/erp SQLSTATE[42S22] sk-abc123456789 password=mysecret',
        channel: AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL
    );

    expect($deniedLog->version_number)->toBe(1)
        ->and($deniedLog->immutable_hash)->toBe($version->immutable_hash)
        ->and($deniedLog->period_start?->format('Y-m-d'))->toBe('2026-01-01')
        ->and($deniedLog->period_end?->format('Y-m-d'))->toBe('2026-01-31')
        ->and($deniedLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_DENIED)
        ->and($deniedLog->result_value)->toBeNull()
        ->and($deniedLog->denied_reason)->not->toContain('sk-abc123456789')
        ->and($deniedLog->denied_reason)->not->toContain('mysql://')
        ->and($deniedLog->denied_reason)->not->toContain('mysecret')
        ->and($deniedLog->denied_reason)->not->toContain('SQLSTATE')
        ->and($deniedLog->filters['secret_token'])->toBe('[REDACTED]');

    $searchLog = $auditService->logSearch(
        user: $partialSuperAdmin,
        queryText: 'search with Bearer secret_token_xyz_1234',
        filters: ['category' => 'production_yield'],
        outcome: AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS
    );

    expect($searchLog->action)->toBe(AiBusinessKnowledgeUsageLog::ACTION_SEARCH)
        ->and($searchLog->outcome)->toBe(AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS)
        ->and($searchLog->query_text)->not->toContain('secret_token_xyz_1234');
});

// ─────────────────────────────────────────────────────────────────────────────
// 8. Multilingual FR/EN/ES/AR/Darija Alias Search & AST Validation
// ─────────────────────────────────────────────────────────────────────────────

it('resolves multilingual FR/EN/ES/AR/Darija aliases with Arabic tashkeel/alef normalization and validates/rejects AST injections and limits', function () {
    $author = bkMakeUser([BusinessKnowledgePermissionGuard::PERM_CREATE]);
    $approver = bkMakeUser([BusinessKnowledgePermissionGuard::PERM_APPROVE]);

    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);
    /** @var RuleAstValidator $validator */
    $validator = app(RuleAstValidator::class);

    bkCreateAndApproveRule($author, $approver, [
        'code' => 'RULE_MULTILINGUAL_HGT',
        'aliases' => [
            ['locale' => 'fr', 'alias' => 'Rendement Équivalent HGT', 'is_primary' => true],
            ['locale' => 'en', 'alias' => 'HGT Yield Ratio', 'is_primary' => true],
            ['locale' => 'es', 'alias' => 'Tasa de Rendimiento HGT', 'is_primary' => true],
            ['locale' => 'ar', 'alias' => 'نسبة إنتاج الحوت أبيض', 'is_primary' => false],
            ['locale' => 'darija', 'alias' => 'نسبة ديال الحوت HGT', 'is_primary' => false],
        ],
    ], '2026-01-01');

    // Arabic with tashkeel & alef hamza variants must normalize & match the stored alias
    $arResult = $searchService->search('نِسْبَةُ إِنْتَاج الحوت ابيض', asOfDate: '2026-06-01');
    expect($arResult['methodology_defined'])->toBeTrue()
        ->and($arResult['selected_rule']['code'])->toBe('RULE_MULTILINGUAL_HGT');

    // Darija search
    $darijaResult = $searchService->search('نسبة ديال الحوت HGT', asOfDate: '2026-06-01');
    expect($darijaResult['methodology_defined'])->toBeTrue()
        ->and($darijaResult['selected_rule']['code'])->toBe('RULE_MULTILINGUAL_HGT');

    // French accent-stripped search
    $frResult = $searchService->search('rendement equivalent hgt', asOfDate: '2026-06-01');
    expect($frResult['methodology_defined'])->toBeTrue()
        ->and($frResult['selected_rule']['code'])->toBe('RULE_MULTILINGUAL_HGT');

    // AST Validator accepts valid HGT AST
    $validPayload = bkHgtPayload();
    $validated = $validator->validate($validPayload);
    expect($validated['valid'])->toBeTrue();

    // Reject raw SQL string as formula_ast
    $sqlAst = bkHgtPayload(['formula_ast' => 'SELECT SUM(weight) FROM detail_productions']);
    expect($validator->validate($sqlAst)['valid'])->toBeFalse();

    // Reject eval(...) inside AST or filter
    $evalAst = bkHgtPayload([
        'formula_ast' => [
            'type' => 'constant',
            'value' => 1,
            'eval' => 'eval("phpinfo()")',
        ],
    ]);
    expect($validator->validate($evalAst)['valid'])->toBeFalse();

    // Reject unknown AST node type
    $unknownNode = bkHgtPayload([
        'formula_ast' => [
            'type' => 'sql_query',
            'value' => 'SELECT 1',
        ],
    ]);
    expect($validator->validate($unknownNode)['valid'])->toBeFalse();

    // Reject unregistered source_key
    $badSource = bkHgtPayload([
        'variables' => [[
            'name' => 'hgt_frozen_production_weight',
            'source_key' => 'users',
            'aggregate' => 'SUM',
            'field' => 'id',
            'filters' => [],
        ]],
    ]);
    expect($validator->validate($badSource)['valid'])->toBeFalse();

    // Reject unregistered field on a valid source (`nbr_box` is NOT allowed on `warehouse_balances`)
    $badField = bkHgtPayload([
        'formula_ast' => ['type' => 'variable', 'name' => 'wb_boxes'],
        'variables' => [[
            'name' => 'wb_boxes',
            'source_key' => 'warehouse_balances',
            'aggregate' => 'SUM',
            'field' => 'nbr_box',
            'filters' => [],
        ]],
    ]);
    expect($validator->validate($badField)['valid'])->toBeFalse();

    // Reject AST exceeding MAX_AST_DEPTH (depth 13 > 12)
    $deepNode = ['type' => 'constant', 'value' => 1];
    for ($i = 0; $i < RuleAstValidator::MAX_AST_DEPTH; $i++) {
        $deepNode = [
            'type' => 'binary',
            'op' => 'ADD',
            'left' => $deepNode,
            'right' => ['type' => 'constant', 'value' => 0],
        ];
    }
    $tooDeep = bkHgtPayload([
        'formula_ast' => $deepNode,
    ]);
    expect($validator->validate($tooDeep)['valid'])->toBeFalse();

    // Reject AST exceeding MAX_AST_NODES (> 64 nodes within depth <= 12)
    $leaves = [];
    for ($i = 0; $i < 40; $i++) {
        $leaves[] = ['type' => 'constant', 'value' => 1];
    }
    while (count($leaves) > 1) {
        $nextLevel = [];
        for ($i = 0; $i < count($leaves); $i += 2) {
            if (isset($leaves[$i + 1])) {
                $nextLevel[] = [
                    'type' => 'binary',
                    'op' => 'ADD',
                    'left' => $leaves[$i],
                    'right' => $leaves[$i + 1],
                ];
            } else {
                $nextLevel[] = $leaves[$i];
            }
        }
        $leaves = $nextLevel;
    }
    $tooManyNodes = bkHgtPayload(['formula_ast' => $leaves[0]]);
    expect($validator->validate($tooManyNodes)['valid'])->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// 9. Knowledge Notes Lifecycle
// ─────────────────────────────────────────────────────────────────────────────

it('manages knowledge notes lifecycle: hides draft/pending/rejected/archived notes from search, returns active notes, and blocks self-approval', function () {
    $author = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_CREATE,
        BusinessKnowledgePermissionGuard::PERM_EDIT,
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
        BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
    ], isSuperAdmin: true);
    $approver = bkMakeUser([
        BusinessKnowledgePermissionGuard::PERM_APPROVE,
    ]);

    /** @var BusinessKnowledgeNoteService $noteService */
    $noteService = app(BusinessKnowledgeNoteService::class);
    /** @var BusinessKnowledgeSearchService $searchService */
    $searchService = app(BusinessKnowledgeSearchService::class);

    $notePayload = [
        'code' => 'NOTE_HGT_DEFINITION',
        'category' => AiBusinessKnowledgeNote::CATEGORY_TERMINOLOGY,
        'title_fr' => 'Définition du processus HGT',
        'title_en' => 'HGT Process Definition',
        'title_es' => 'Definición del proceso HGT',
        'title_ar' => 'تعريف عملية HGT',
        'content_fr' => 'Headed, Gutted, Tailed (étêté, éviscéré, sans queue).',
        'content_en' => 'Headed, Gutted, Tailed fish processing standard.',
        'content_es' => 'Estándar de procesamiento sin cabeza, eviscerado y sin cola.',
        'keywords' => ['hgt_note_unique_key', 'étêté', 'headed gutted tailed'],
    ];

    // 1. Draft -> not returned in search
    $note = $noteService->createDraft($author, $notePayload);
    expect($note->status)->toBe(AiBusinessKnowledgeNote::STATUS_DRAFT);
    expect($searchService->search('hgt_note_unique_key')['notes'])->toBeEmpty();

    // 2. Pending -> not returned in search, self-approval blocked (even for super admin)
    $note = $noteService->submitForApproval($author, $note);
    expect($note->status)->toBe(AiBusinessKnowledgeNote::STATUS_PENDING);
    expect($searchService->search('hgt_note_unique_key')['notes'])->toBeEmpty();

    expect(fn () => $noteService->approveNote($author, $note))
        ->toThrow(ValidationException::class);

    // 3. Rejected -> requires reason, not returned in search
    expect(fn () => $noteService->rejectNote($approver, $note, ''))
        ->toThrow(ValidationException::class);

    $note = $noteService->rejectNote($approver, $note, 'Clarify Spanish translation');
    expect($note->status)->toBe(AiBusinessKnowledgeNote::STATUS_REJECTED);
    expect($searchService->search('hgt_note_unique_key')['notes'])->toBeEmpty();

    // 4. Update rejected draft, re-submit, and approve by distinct approver -> returned in search
    $note = $noteService->updateDraft($author, $note, [
        'content_es' => 'Estándar HGT actualizado: sin cabeza, eviscerado y sin cola.',
    ]);
    $note = $noteService->submitForApproval($author, $note);
    $note = $noteService->approveNote($approver, $note);

    expect($note->status)->toBe(AiBusinessKnowledgeNote::STATUS_ACTIVE);

    $activeSearch = $searchService->search('hgt_note_unique_key');
    expect($activeSearch['notes'])->toHaveCount(1)
        ->and($activeSearch['notes'][0]['code'])->toBe('NOTE_HGT_DEFINITION');

    // Editing an active note directly must fail
    expect(fn () => $noteService->updateDraft($author, $note, ['title_en' => 'Tampered']))
        ->toThrow(ValidationException::class);

    // 5. Archiving hides note from active search
    $note = $noteService->archiveNote($author, $note);
    expect($note->status)->toBe(AiBusinessKnowledgeNote::STATUS_ARCHIVED);
    expect($searchService->search('hgt_note_unique_key')['notes'])->toBeEmpty();
});
