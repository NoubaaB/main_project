<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleAlias;
use App\Models\AiBusinessRuleApproval;
use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Manages the full immutable versioning & approval lifecycle of Business Knowledge rules:
 * createDraft -> updateDraft -> branchNewDraftVersion -> submitForApproval ->
 * approveVersion / rejectVersion -> requestRollbackByReapproval -> archiveRule.
 */
class BusinessKnowledgeRuleService
{
    public function __construct(
        private readonly BusinessKnowledgePermissionGuard $guard,
        private readonly RuleAstValidator $astValidator
    ) {}

    /**
     * Create a new Business Rule together with Draft v1, version-scoped aliases, and test fixtures.
     *
     * @param array<string, mixed> $payload
     * @throws ValidationException
     */
    public function createDraft(User $actor, array $payload): AiBusinessRule
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_CREATE,
            'Forbidden: ai.business_knowledge.create permission is required.'
        );

        $code = trim((string) ($payload['code'] ?? ''));
        $category = trim((string) ($payload['category'] ?? AiBusinessRule::CATEGORY_GENERAL));
        $scope = trim((string) ($payload['scope'] ?? AiBusinessRule::SCOPE_COMPANY));
        $ruleType = trim((string) ($payload['rule_type'] ?? AiBusinessRule::TYPE_FORMULA));

        $headerErrors = [];
        if ($code === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-]{1,79}$/', $code)) {
            $headerErrors['code'][] = 'Rule code must be 2-80 alphanumeric/underscore/hyphen characters.';
        } elseif (AiBusinessRule::withTrashed()->whereRaw('LOWER(code) = ?', [mb_strtolower($code, 'UTF-8')])->exists()) {
            $headerErrors['code'][] = "Rule code '{$code}' already exists.";
        }

        if (!in_array($category, AiBusinessRule::CATEGORIES, true)) {
            $headerErrors['category'][] = "Invalid category '{$category}'.";
        }
        if (!in_array($scope, AiBusinessRule::SCOPES, true)) {
            $headerErrors['scope'][] = "Invalid scope '{$scope}'.";
        }
        if (!in_array($ruleType, AiBusinessRule::RULE_TYPES, true)) {
            $headerErrors['rule_type'][] = "Invalid rule_type '{$ruleType}'.";
        }

        $names = $this->validateMultilingualNames($payload, $headerErrors);
        $dates = $this->validateEffectiveDates($payload['effective_from'] ?? null, $payload['effective_to'] ?? null, $headerErrors);

        if (!empty($headerErrors)) {
            throw ValidationException::withMessages($headerErrors);
        }

        $validatedFormula = $this->astValidator->validateOrFail($payload);

        return DB::transaction(function () use (
            $freshActor,
            $code,
            $category,
            $scope,
            $ruleType,
            $names,
            $dates,
            $payload,
            $validatedFormula
        ): AiBusinessRule {
            $rule = AiBusinessRule::create([
                'code' => $code,
                'category' => $category,
                'scope' => $scope,
                'rule_type' => $ruleType,
                'active_version_id' => null,
                'latest_version_number' => 1,
                'is_archived' => false,
                'created_by' => $freshActor->id,
                'updated_by' => $freshActor->id,
            ]);

            $version = AiBusinessRuleVersion::create([
                'rule_id' => $rule->id,
                'version_number' => 1,
                'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                'name_fr' => $names['name_fr'],
                'name_en' => $names['name_en'],
                'name_es' => $names['name_es'],
                'name_ar' => $names['name_ar'],
                'description_fr' => $this->nullableTrimmed($payload['description_fr'] ?? null),
                'description_en' => $this->nullableTrimmed($payload['description_en'] ?? null),
                'description_es' => $this->nullableTrimmed($payload['description_es'] ?? null),
                'keywords' => $this->normalizeKeywords($payload['keywords'] ?? null),
                'formula_ast' => $validatedFormula['formula_ast'],
                'formula_human_fr' => $this->nullableTrimmed($payload['formula_human_fr'] ?? null),
                'formula_human_en' => $this->nullableTrimmed($payload['formula_human_en'] ?? null),
                'formula_human_es' => $this->nullableTrimmed($payload['formula_human_es'] ?? null),
                'variables' => $validatedFormula['variables'],
                'allowed_filters' => $validatedFormula['allowed_filters'],
                'unit' => $validatedFormula['unit'],
                'precision' => $validatedFormula['precision'],
                'rounding_mode' => $validatedFormula['rounding_mode'],
                'zero_denominator_policy' => $validatedFormula['zero_denominator_policy'],
                'null_policy' => $validatedFormula['null_policy'],
                'effective_from' => $dates['effective_from'],
                'effective_to' => $dates['effective_to'],
                'supersedes_version_id' => null,
                'change_reason' => $this->nullableTrimmed($payload['change_reason'] ?? null),
                'created_by' => $freshActor->id,
            ]);

            $this->syncAliases($rule, $version, is_array($payload['aliases'] ?? null) ? $payload['aliases'] : []);
            $this->syncTests($version, $freshActor, is_array($payload['tests'] ?? null) ? $payload['tests'] : []);

            return $rule->load(['versions.aliases', 'versions.tests', 'activeVersion']);
        });
    }

    /**
     * Update an editable (`draft` or `rejected`) rule version in place.
     * Never allows overwriting `active`, `superseded`, `pending`, or `archived` versions.
     *
     * @param array<string, mixed> $payload
     * @throws ValidationException
     */
    public function updateDraft(User $actor, AiBusinessRuleVersion $version, array $payload): AiBusinessRuleVersion
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_EDIT,
            'Forbidden: ai.business_knowledge.edit permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $version, $payload): AiBusinessRuleVersion {
            /** @var AiBusinessRuleVersion $lockedVersion */
            $lockedVersion = AiBusinessRuleVersion::with('rule')->findOrFail($version->id);
            $rule = $lockedVersion->rule;

            if ($rule === null || $rule->is_archived) {
                throw ValidationException::withMessages([
                    'rule_id' => ['Archived rules cannot be modified.'],
                ]);
            }

            if (!in_array($lockedVersion->status, [AiBusinessRuleVersion::STATUS_DRAFT, AiBusinessRuleVersion::STATUS_REJECTED], true)) {
                throw ValidationException::withMessages([
                    'status' => [
                        "Rule version status '{$lockedVersion->status}' is immutable and cannot be edited directly. Branch a new draft version instead.",
                    ],
                ]);
            }

            $merged = [
                'name_fr' => $payload['name_fr'] ?? $lockedVersion->name_fr,
                'name_en' => $payload['name_en'] ?? $lockedVersion->name_en,
                'name_es' => $payload['name_es'] ?? $lockedVersion->name_es,
                'name_ar' => array_key_exists('name_ar', $payload) ? $payload['name_ar'] : $lockedVersion->name_ar,
                'formula_ast' => $payload['formula_ast'] ?? $lockedVersion->formula_ast,
                'variables' => $payload['variables'] ?? $lockedVersion->variables,
                'allowed_filters' => array_key_exists('allowed_filters', $payload) ? $payload['allowed_filters'] : $lockedVersion->allowed_filters,
                'unit' => $payload['unit'] ?? $lockedVersion->unit,
                'precision' => $payload['precision'] ?? $lockedVersion->precision,
                'rounding_mode' => $payload['rounding_mode'] ?? $lockedVersion->rounding_mode,
                'zero_denominator_policy' => $payload['zero_denominator_policy'] ?? $lockedVersion->zero_denominator_policy,
                'null_policy' => $payload['null_policy'] ?? $lockedVersion->null_policy,
            ];

            $errors = [];
            $names = $this->validateMultilingualNames($merged, $errors);
            $effFromRaw = array_key_exists('effective_from', $payload)
                ? $payload['effective_from']
                : $lockedVersion->effective_from?->format('Y-m-d');
            $effToRaw = array_key_exists('effective_to', $payload)
                ? $payload['effective_to']
                : $lockedVersion->effective_to?->format('Y-m-d');
            $dates = $this->validateEffectiveDates($effFromRaw, $effToRaw, $errors);

            $ruleUpdates = ['updated_by' => $freshActor->id];
            if (array_key_exists('category', $payload)) {
                $cat = trim((string) $payload['category']);
                if (!in_array($cat, AiBusinessRule::CATEGORIES, true)) {
                    $errors['category'][] = "Invalid category '{$cat}'.";
                } else {
                    $ruleUpdates['category'] = $cat;
                }
            }
            if (array_key_exists('scope', $payload)) {
                $sc = trim((string) $payload['scope']);
                if (!in_array($sc, AiBusinessRule::SCOPES, true)) {
                    $errors['scope'][] = "Invalid scope '{$sc}'.";
                } else {
                    $ruleUpdates['scope'] = $sc;
                }
            }
            if (array_key_exists('rule_type', $payload)) {
                $rt = trim((string) $payload['rule_type']);
                if (!in_array($rt, AiBusinessRule::RULE_TYPES, true)) {
                    $errors['rule_type'][] = "Invalid rule_type '{$rt}'.";
                } else {
                    $ruleUpdates['rule_type'] = $rt;
                }
            }

            if (!empty($errors)) {
                throw ValidationException::withMessages($errors);
            }

            $validatedFormula = $this->astValidator->validateOrFail($merged);

            $lockedVersion->update([
                'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                'name_fr' => $names['name_fr'],
                'name_en' => $names['name_en'],
                'name_es' => $names['name_es'],
                'name_ar' => $names['name_ar'],
                'description_fr' => array_key_exists('description_fr', $payload)
                    ? $this->nullableTrimmed($payload['description_fr'])
                    : $lockedVersion->description_fr,
                'description_en' => array_key_exists('description_en', $payload)
                    ? $this->nullableTrimmed($payload['description_en'])
                    : $lockedVersion->description_en,
                'description_es' => array_key_exists('description_es', $payload)
                    ? $this->nullableTrimmed($payload['description_es'])
                    : $lockedVersion->description_es,
                'keywords' => array_key_exists('keywords', $payload)
                    ? $this->normalizeKeywords($payload['keywords'])
                    : $lockedVersion->keywords,
                'formula_ast' => $validatedFormula['formula_ast'],
                'formula_human_fr' => array_key_exists('formula_human_fr', $payload)
                    ? $this->nullableTrimmed($payload['formula_human_fr'])
                    : $lockedVersion->formula_human_fr,
                'formula_human_en' => array_key_exists('formula_human_en', $payload)
                    ? $this->nullableTrimmed($payload['formula_human_en'])
                    : $lockedVersion->formula_human_en,
                'formula_human_es' => array_key_exists('formula_human_es', $payload)
                    ? $this->nullableTrimmed($payload['formula_human_es'])
                    : $lockedVersion->formula_human_es,
                'variables' => $validatedFormula['variables'],
                'allowed_filters' => $validatedFormula['allowed_filters'],
                'unit' => $validatedFormula['unit'],
                'precision' => $validatedFormula['precision'],
                'rounding_mode' => $validatedFormula['rounding_mode'],
                'zero_denominator_policy' => $validatedFormula['zero_denominator_policy'],
                'null_policy' => $validatedFormula['null_policy'],
                'effective_from' => $dates['effective_from'],
                'effective_to' => $dates['effective_to'],
                'change_reason' => array_key_exists('change_reason', $payload)
                    ? $this->nullableTrimmed($payload['change_reason'])
                    : $lockedVersion->change_reason,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            $rule->update($ruleUpdates);

            if (array_key_exists('aliases', $payload) && is_array($payload['aliases'])) {
                $lockedVersion->aliases()->delete();
                $this->syncAliases($rule, $lockedVersion, $payload['aliases']);
            }

            if (array_key_exists('tests', $payload) && is_array($payload['tests'])) {
                $lockedVersion->tests()->delete();
                $this->syncTests($lockedVersion, $freshActor, $payload['tests']);
            }

            return $lockedVersion->fresh(['aliases', 'tests', 'rule']);
        });
    }

    /**
     * Branch a new immutable Draft version (`latest_version_number + 1`) from an existing version
     * (defaulting to the active version or latest version) without modifying any approved version.
     *
     * @param array<string, mixed> $overrides
     * @throws ValidationException
     */
    public function branchNewDraftVersion(
        User $actor,
        AiBusinessRule $rule,
        ?AiBusinessRuleVersion $baseVersion = null,
        array $overrides = [],
        ?string $changeReason = null
    ): AiBusinessRuleVersion {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_EDIT,
            'Forbidden: ai.business_knowledge.edit permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $rule, $baseVersion, $overrides, $changeReason): AiBusinessRuleVersion {
            /** @var AiBusinessRule $freshRule */
            $freshRule = AiBusinessRule::findOrFail($rule->id);
            if ($freshRule->is_archived) {
                throw ValidationException::withMessages([
                    'rule_id' => ['Cannot branch a draft version on an archived rule.'],
                ]);
            }

            $base = $baseVersion;
            if ($base !== null) {
                if ((int) $base->rule_id !== (int) $freshRule->id) {
                    throw ValidationException::withMessages([
                        'base_version_id' => ['Base version does not belong to the specified rule.'],
                    ]);
                }
                $base = AiBusinessRuleVersion::with(['aliases', 'tests'])->findOrFail($base->id);
            } else {
                $base = $freshRule->activeVersion()->with(['aliases', 'tests'])->first()
                    ?? $freshRule->versions()->with(['aliases', 'tests'])->orderByDesc('version_number')->first();
            }

            if ($base === null) {
                throw ValidationException::withMessages([
                    'rule_id' => ['Rule has no base version to branch from.'],
                ]);
            }

            $merged = [
                'name_fr' => $overrides['name_fr'] ?? $base->name_fr,
                'name_en' => $overrides['name_en'] ?? $base->name_en,
                'name_es' => $overrides['name_es'] ?? $base->name_es,
                'name_ar' => array_key_exists('name_ar', $overrides) ? $overrides['name_ar'] : $base->name_ar,
                'formula_ast' => $overrides['formula_ast'] ?? $base->formula_ast,
                'variables' => $overrides['variables'] ?? $base->variables,
                'allowed_filters' => array_key_exists('allowed_filters', $overrides) ? $overrides['allowed_filters'] : $base->allowed_filters,
                'unit' => $overrides['unit'] ?? $base->unit,
                'precision' => $overrides['precision'] ?? $base->precision,
                'rounding_mode' => $overrides['rounding_mode'] ?? $base->rounding_mode,
                'zero_denominator_policy' => $overrides['zero_denominator_policy'] ?? $base->zero_denominator_policy,
                'null_policy' => $overrides['null_policy'] ?? $base->null_policy,
            ];

            $errors = [];
            $names = $this->validateMultilingualNames($merged, $errors);
            $dates = $this->validateEffectiveDates(
                $overrides['effective_from'] ?? null,
                $overrides['effective_to'] ?? null,
                $errors
            );
            if (!empty($errors)) {
                throw ValidationException::withMessages($errors);
            }

            $validatedFormula = $this->astValidator->validateOrFail($merged);

            $maxExisting = (int) $freshRule->versions()->withTrashed()->max('version_number');
            $nextVersionNumber = max((int) $freshRule->latest_version_number, $maxExisting) + 1;

            $newVersion = AiBusinessRuleVersion::create([
                'rule_id' => $freshRule->id,
                'version_number' => $nextVersionNumber,
                'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                'name_fr' => $names['name_fr'],
                'name_en' => $names['name_en'],
                'name_es' => $names['name_es'],
                'name_ar' => $names['name_ar'],
                'description_fr' => array_key_exists('description_fr', $overrides)
                    ? $this->nullableTrimmed($overrides['description_fr'])
                    : $base->description_fr,
                'description_en' => array_key_exists('description_en', $overrides)
                    ? $this->nullableTrimmed($overrides['description_en'])
                    : $base->description_en,
                'description_es' => array_key_exists('description_es', $overrides)
                    ? $this->nullableTrimmed($overrides['description_es'])
                    : $base->description_es,
                'keywords' => array_key_exists('keywords', $overrides)
                    ? $this->normalizeKeywords($overrides['keywords'])
                    : $base->keywords,
                'formula_ast' => $validatedFormula['formula_ast'],
                'formula_human_fr' => array_key_exists('formula_human_fr', $overrides)
                    ? $this->nullableTrimmed($overrides['formula_human_fr'])
                    : $base->formula_human_fr,
                'formula_human_en' => array_key_exists('formula_human_en', $overrides)
                    ? $this->nullableTrimmed($overrides['formula_human_en'])
                    : $base->formula_human_en,
                'formula_human_es' => array_key_exists('formula_human_es', $overrides)
                    ? $this->nullableTrimmed($overrides['formula_human_es'])
                    : $base->formula_human_es,
                'variables' => $validatedFormula['variables'],
                'allowed_filters' => $validatedFormula['allowed_filters'],
                'unit' => $validatedFormula['unit'],
                'precision' => $validatedFormula['precision'],
                'rounding_mode' => $validatedFormula['rounding_mode'],
                'zero_denominator_policy' => $validatedFormula['zero_denominator_policy'],
                'null_policy' => $validatedFormula['null_policy'],
                'effective_from' => $dates['effective_from'],
                'effective_to' => $dates['effective_to'],
                'supersedes_version_id' => $base->id,
                'change_reason' => $this->nullableTrimmed($changeReason ?? ($overrides['change_reason'] ?? null)),
                'created_by' => $freshActor->id,
            ]);

            if (array_key_exists('aliases', $overrides) && is_array($overrides['aliases'])) {
                $this->syncAliases($freshRule, $newVersion, $overrides['aliases']);
            } else {
                $this->cloneAliases($freshRule, $base, $newVersion);
            }

            if (array_key_exists('tests', $overrides) && is_array($overrides['tests'])) {
                $this->syncTests($newVersion, $freshActor, $overrides['tests']);
            } else {
                $this->cloneTests($base, $newVersion, $freshActor);
            }

            $freshRule->update([
                'latest_version_number' => $nextVersionNumber,
                'updated_by' => $freshActor->id,
            ]);

            return $newVersion->load(['aliases', 'tests', 'rule']);
        });
    }

    /**
     * Submit a `draft` or `rejected` rule version for approval (`pending`).
     *
     * @throws ValidationException
     */
    public function submitForApproval(User $actor, AiBusinessRuleVersion $version): AiBusinessRuleVersion
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            [
                BusinessKnowledgePermissionGuard::PERM_CREATE,
                BusinessKnowledgePermissionGuard::PERM_EDIT,
            ],
            'Forbidden: ai.business_knowledge.create or ai.business_knowledge.edit permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $version): AiBusinessRuleVersion {
            /** @var AiBusinessRuleVersion $lockedVersion */
            $lockedVersion = AiBusinessRuleVersion::with('rule')->findOrFail($version->id);
            $rule = $lockedVersion->rule;

            if ($rule === null || $rule->is_archived) {
                throw ValidationException::withMessages([
                    'rule_id' => ['Archived rules cannot be submitted for approval.'],
                ]);
            }

            if (!in_array($lockedVersion->status, [AiBusinessRuleVersion::STATUS_DRAFT, AiBusinessRuleVersion::STATUS_REJECTED], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Only draft or rejected versions can be submitted (current status: '{$lockedVersion->status}')."],
                ]);
            }

            $this->astValidator->validateOrFail([
                'formula_ast' => $lockedVersion->formula_ast,
                'variables' => $lockedVersion->variables,
                'allowed_filters' => $lockedVersion->allowed_filters ?? [],
                'unit' => $lockedVersion->unit,
                'precision' => $lockedVersion->precision,
                'rounding_mode' => $lockedVersion->rounding_mode,
                'zero_denominator_policy' => $lockedVersion->zero_denominator_policy,
                'null_policy' => $lockedVersion->null_policy,
            ]);

            $lockedVersion->update([
                'status' => AiBusinessRuleVersion::STATUS_PENDING,
                'submitted_by' => $freshActor->id,
                'submitted_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            $rule->update(['updated_by' => $freshActor->id]);

            AiBusinessRuleApproval::create([
                'rule_id' => $rule->id,
                'rule_version_id' => $lockedVersion->id,
                'action' => AiBusinessRuleApproval::ACTION_SUBMITTED,
                'actor_id' => $freshActor->id,
                'actor_role' => $freshActor->role?->name,
                'comment' => $lockedVersion->change_reason,
                'created_at' => now(),
            ]);

            return $lockedVersion->fresh(['aliases', 'tests', 'approvals', 'rule']);
        });
    }

    /**
     * Approve a `pending` rule version, enforcing strict separation of duties
     * (`submitted_by != approved_by` and `created_by != approved_by` when `submitted_by` is null),
     * setting `effective_from`, safely closing the prior active version (`superseded`),
     * computing `immutable_hash`, and recording an append-only approval ledger entry.
     *
     * @throws ValidationException
     */
    public function approveVersion(
        User $actor,
        AiBusinessRuleVersion $version,
        ?string $comment = null,
        ?string $effectiveFrom = null
    ): AiBusinessRuleVersion {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_APPROVE,
            'Forbidden: ai.business_knowledge.approve permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $version, $comment, $effectiveFrom): AiBusinessRuleVersion {
            /** @var AiBusinessRuleVersion $lockedVersion */
            $lockedVersion = AiBusinessRuleVersion::with('rule')->findOrFail($version->id);
            $rule = $lockedVersion->rule;

            if ($rule === null || $rule->is_archived) {
                throw ValidationException::withMessages([
                    'rule_id' => ['Archived rules cannot be approved.'],
                ]);
            }

            if ($lockedVersion->status !== AiBusinessRuleVersion::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => ["Only pending versions can be approved (current status: '{$lockedVersion->status}')."],
                ]);
            }

            if ($lockedVersion->submitted_by !== null && (int) $lockedVersion->submitted_by === (int) $freshActor->id) {
                throw ValidationException::withMessages([
                    'approved_by' => ['Self-approval is prohibited: the approver cannot be the same user who submitted the version.'],
                ]);
            }

            if ($lockedVersion->submitted_by === null && (int) $lockedVersion->created_by === (int) $freshActor->id) {
                throw ValidationException::withMessages([
                    'approved_by' => ['Self-approval is prohibited: the approver cannot be the creator when no separate submitter is recorded.'],
                ]);
            }

            $this->astValidator->validateOrFail([
                'formula_ast' => $lockedVersion->formula_ast,
                'variables' => $lockedVersion->variables,
                'allowed_filters' => $lockedVersion->allowed_filters ?? [],
                'unit' => $lockedVersion->unit,
                'precision' => $lockedVersion->precision,
                'rounding_mode' => $lockedVersion->rounding_mode,
                'zero_denominator_policy' => $lockedVersion->zero_denominator_policy,
                'null_policy' => $lockedVersion->null_policy,
            ]);

            $resolvedEffectiveFrom = $this->parseDateOrFail($effectiveFrom, 'effective_from')
                ?? now()->toDateString();

            // Supersede any currently active version on this rule with safe effective_to >= effective_from
            $priorActiveVersions = AiBusinessRuleVersion::query()
                ->where('rule_id', $rule->id)
                ->where('id', '!=', $lockedVersion->id)
                ->where('status', AiBusinessRuleVersion::STATUS_ACTIVE)
                ->get();

            $candidateEnd = Carbon::parse($resolvedEffectiveFrom)->subDay()->toDateString();
            foreach ($priorActiveVersions as $prior) {
                $priorFrom = $prior->effective_from?->format('Y-m-d');
                $safeEffectiveTo = ($priorFrom !== null && $candidateEnd < $priorFrom)
                    ? $priorFrom
                    : $candidateEnd;

                $prior->update([
                    'status' => AiBusinessRuleVersion::STATUS_SUPERSEDED,
                    'effective_to' => $safeEffectiveTo,
                ]);
            }

            $lockedVersion->status = AiBusinessRuleVersion::STATUS_ACTIVE;
            $lockedVersion->approved_by = $freshActor->id;
            $lockedVersion->approved_at = now();
            $lockedVersion->effective_from = $resolvedEffectiveFrom;
            $lockedVersion->effective_to = null;
            $lockedVersion->immutable_hash = $lockedVersion->computeImmutableHash();
            $lockedVersion->save();

            $rule->update([
                'active_version_id' => $lockedVersion->id,
                'updated_by' => $freshActor->id,
            ]);

            AiBusinessRuleApproval::create([
                'rule_id' => $rule->id,
                'rule_version_id' => $lockedVersion->id,
                'action' => AiBusinessRuleApproval::ACTION_APPROVED,
                'actor_id' => $freshActor->id,
                'actor_role' => $freshActor->role?->name,
                'comment' => $this->nullableTrimmed($comment),
                'created_at' => now(),
            ]);

            return $lockedVersion->fresh(['aliases', 'tests', 'approvals', 'rule']);
        });
    }

    /**
     * Reject a `pending` rule version with a mandatory non-empty reason.
     *
     * @throws ValidationException
     */
    public function rejectVersion(User $actor, AiBusinessRuleVersion $version, string $reason): AiBusinessRuleVersion
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_APPROVE,
            'Forbidden: ai.business_knowledge.approve permission is required.'
        );

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A rejection reason is required.'],
            ]);
        }

        return DB::transaction(function () use ($freshActor, $version, $cleanReason): AiBusinessRuleVersion {
            /** @var AiBusinessRuleVersion $lockedVersion */
            $lockedVersion = AiBusinessRuleVersion::with('rule')->findOrFail($version->id);
            $rule = $lockedVersion->rule;

            if ($rule === null || $rule->is_archived) {
                throw ValidationException::withMessages([
                    'rule_id' => ['Archived rules cannot be rejected.'],
                ]);
            }

            if ($lockedVersion->status !== AiBusinessRuleVersion::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => ["Only pending versions can be rejected (current status: '{$lockedVersion->status}')."],
                ]);
            }

            $lockedVersion->update([
                'status' => AiBusinessRuleVersion::STATUS_REJECTED,
                'rejected_by' => $freshActor->id,
                'rejected_at' => now(),
                'rejection_reason' => $cleanReason,
            ]);

            $rule->update(['updated_by' => $freshActor->id]);

            AiBusinessRuleApproval::create([
                'rule_id' => $rule->id,
                'rule_version_id' => $lockedVersion->id,
                'action' => AiBusinessRuleApproval::ACTION_REJECTED,
                'actor_id' => $freshActor->id,
                'actor_role' => $freshActor->role?->name,
                'comment' => $cleanReason,
                'created_at' => now(),
            ]);

            return $lockedVersion->fresh(['aliases', 'tests', 'approvals', 'rule']);
        });
    }

    /**
     * Request a rollback to a prior approved version by cloning it into a new `pending` version
     * (`supersedes_version_id = active_version_id`), preserving full version immutability and
     * requiring a DIFFERENT approver to activate it via `approveVersion()`.
     *
     * @throws ValidationException
     */
    public function requestRollbackByReapproval(
        User $actor,
        AiBusinessRule $rule,
        AiBusinessRuleVersion $targetVersion,
        string $reason
    ): AiBusinessRuleVersion {
        $freshActor = $this->guard->assertPermission(
            $actor,
            [
                BusinessKnowledgePermissionGuard::PERM_EDIT,
                BusinessKnowledgePermissionGuard::PERM_APPROVE,
            ],
            'Forbidden: ai.business_knowledge.edit or ai.business_knowledge.approve permission is required.'
        );

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A rollback reason is required.'],
            ]);
        }

        return DB::transaction(function () use ($freshActor, $rule, $targetVersion, $cleanReason): AiBusinessRuleVersion {
            /** @var AiBusinessRule $freshRule */
            $freshRule = AiBusinessRule::findOrFail($rule->id);
            if ($freshRule->is_archived) {
                throw ValidationException::withMessages([
                    'rule_id' => ['Cannot rollback an archived rule.'],
                ]);
            }

            /** @var AiBusinessRuleVersion $freshTarget */
            $freshTarget = AiBusinessRuleVersion::with(['aliases', 'tests'])->findOrFail($targetVersion->id);
            if ((int) $freshTarget->rule_id !== (int) $freshRule->id) {
                throw ValidationException::withMessages([
                    'target_version_id' => ['Target version does not belong to the specified rule.'],
                ]);
            }

            if ($freshTarget->approved_at === null) {
                throw ValidationException::withMessages([
                    'target_version_id' => ['Rollback target must be a previously approved version.'],
                ]);
            }

            $this->astValidator->validateOrFail([
                'formula_ast' => $freshTarget->formula_ast,
                'variables' => $freshTarget->variables,
                'allowed_filters' => $freshTarget->allowed_filters ?? [],
                'unit' => $freshTarget->unit,
                'precision' => $freshTarget->precision,
                'rounding_mode' => $freshTarget->rounding_mode,
                'zero_denominator_policy' => $freshTarget->zero_denominator_policy,
                'null_policy' => $freshTarget->null_policy,
            ]);

            $maxExisting = (int) $freshRule->versions()->withTrashed()->max('version_number');
            $nextVersionNumber = max((int) $freshRule->latest_version_number, $maxExisting) + 1;

            $pendingRollback = AiBusinessRuleVersion::create([
                'rule_id' => $freshRule->id,
                'version_number' => $nextVersionNumber,
                'status' => AiBusinessRuleVersion::STATUS_PENDING,
                'name_fr' => $freshTarget->name_fr,
                'name_en' => $freshTarget->name_en,
                'name_es' => $freshTarget->name_es,
                'name_ar' => $freshTarget->name_ar,
                'description_fr' => $freshTarget->description_fr,
                'description_en' => $freshTarget->description_en,
                'description_es' => $freshTarget->description_es,
                'keywords' => $freshTarget->keywords,
                'formula_ast' => $freshTarget->formula_ast,
                'formula_human_fr' => $freshTarget->formula_human_fr,
                'formula_human_en' => $freshTarget->formula_human_en,
                'formula_human_es' => $freshTarget->formula_human_es,
                'variables' => $freshTarget->variables,
                'allowed_filters' => $freshTarget->allowed_filters,
                'unit' => $freshTarget->unit,
                'precision' => $freshTarget->precision,
                'rounding_mode' => $freshTarget->rounding_mode,
                'zero_denominator_policy' => $freshTarget->zero_denominator_policy,
                'null_policy' => $freshTarget->null_policy,
                'effective_from' => null,
                'effective_to' => null,
                'supersedes_version_id' => $freshRule->active_version_id,
                'change_reason' => $cleanReason,
                'created_by' => $freshActor->id,
                'submitted_by' => $freshActor->id,
                'submitted_at' => now(),
            ]);

            $this->cloneAliases($freshRule, $freshTarget, $pendingRollback);
            $this->cloneTests($freshTarget, $pendingRollback, $freshActor);

            $freshRule->update([
                'latest_version_number' => $nextVersionNumber,
                'updated_by' => $freshActor->id,
            ]);

            AiBusinessRuleApproval::create([
                'rule_id' => $freshRule->id,
                'rule_version_id' => $pendingRollback->id,
                'action' => AiBusinessRuleApproval::ACTION_ROLLED_BACK,
                'actor_id' => $freshActor->id,
                'actor_role' => $freshActor->role?->name,
                'comment' => $cleanReason,
                'created_at' => now(),
            ]);

            return $pendingRollback->load(['aliases', 'tests', 'approvals', 'rule']);
        });
    }

    /**
     * Archive a rule, clearing its `active_version_id`, transitioning any active version
     * (and open draft/pending versions) to `archived`, and recording an approval ledger entry.
     *
     * @throws ValidationException
     */
    public function archiveRule(User $actor, AiBusinessRule $rule, ?string $reason = null): AiBusinessRule
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
            'Forbidden: ai.business_knowledge.archive permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $rule, $reason): AiBusinessRule {
            /** @var AiBusinessRule $freshRule */
            $freshRule = AiBusinessRule::findOrFail($rule->id);
            if ($freshRule->is_archived) {
                throw ValidationException::withMessages([
                    'is_archived' => ['Rule is already archived.'],
                ]);
            }

            $activeVersionId = $freshRule->active_version_id;

            $activeVersions = AiBusinessRuleVersion::query()
                ->where('rule_id', $freshRule->id)
                ->where('status', AiBusinessRuleVersion::STATUS_ACTIVE)
                ->get();

            foreach ($activeVersions as $activeVersion) {
                $activeVersion->update([
                    'status' => AiBusinessRuleVersion::STATUS_ARCHIVED,
                    'effective_to' => $activeVersion->effective_to ?? now()->toDateString(),
                ]);
            }

            // Retire unapproved open draft/pending versions as archived as well
            AiBusinessRuleVersion::query()
                ->where('rule_id', $freshRule->id)
                ->whereIn('status', [AiBusinessRuleVersion::STATUS_DRAFT, AiBusinessRuleVersion::STATUS_PENDING])
                ->update(['status' => AiBusinessRuleVersion::STATUS_ARCHIVED]);

            $freshRule->update([
                'is_archived' => true,
                'archived_by' => $freshActor->id,
                'archived_at' => now(),
                'active_version_id' => null,
                'updated_by' => $freshActor->id,
            ]);

            $logVersionId = $activeVersionId
                ?? $freshRule->versions()->orderByDesc('version_number')->value('id');

            if ($logVersionId !== null) {
                AiBusinessRuleApproval::create([
                    'rule_id' => $freshRule->id,
                    'rule_version_id' => (int) $logVersionId,
                    'action' => AiBusinessRuleApproval::ACTION_ARCHIVED,
                    'actor_id' => $freshActor->id,
                    'actor_role' => $freshActor->role?->name,
                    'comment' => $this->nullableTrimmed($reason),
                    'created_at' => now(),
                ]);
            }

            return $freshRule->fresh(['versions', 'approvals']);
        });
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, array<int, string>> $errors
     * @return array{name_fr: string, name_en: string, name_es: string, name_ar: ?string}
     */
    private function validateMultilingualNames(array $payload, array &$errors): array
    {
        $out = [];
        foreach (['name_fr', 'name_en', 'name_es'] as $field) {
            $val = trim((string) ($payload[$field] ?? ''));
            if ($val === '') {
                $errors[$field][] = "{$field} is required.";
            } elseif (mb_strlen($val, 'UTF-8') > 180) {
                $errors[$field][] = "{$field} must not exceed 180 characters.";
            }
            $out[$field] = $val;
        }

        $nameAr = $this->nullableTrimmed($payload['name_ar'] ?? null);
        if ($nameAr !== null && mb_strlen($nameAr, 'UTF-8') > 180) {
            $errors['name_ar'][] = 'name_ar must not exceed 180 characters.';
        }
        $out['name_ar'] = $nameAr;

        return $out;
    }

    /**
     * @param array<string, array<int, string>> $errors
     * @return array{effective_from: ?string, effective_to: ?string}
     */
    private function validateEffectiveDates(mixed $fromRaw, mixed $toRaw, array &$errors): array
    {
        $from = null;
        $to = null;

        if ($fromRaw !== null && trim((string) $fromRaw) !== '') {
            try {
                $from = Carbon::parse((string) $fromRaw)->toDateString();
            } catch (Throwable) {
                $errors['effective_from'][] = 'effective_from must be a valid date (YYYY-MM-DD).';
            }
        }

        if ($toRaw !== null && trim((string) $toRaw) !== '') {
            try {
                $to = Carbon::parse((string) $toRaw)->toDateString();
            } catch (Throwable) {
                $errors['effective_to'][] = 'effective_to must be a valid date (YYYY-MM-DD).';
            }
        }

        if ($from !== null && $to !== null && $to < $from) {
            $errors['effective_to'][] = 'effective_to must be greater than or equal to effective_from.';
        }

        return [
            'effective_from' => $from,
            'effective_to' => $to,
        ];
    }

    private function parseDateOrFail(mixed $raw, string $field): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $raw)->toDateString();
        } catch (Throwable) {
            throw ValidationException::withMessages([
                $field => ["{$field} must be a valid date (YYYY-MM-DD)."],
            ]);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $aliases
     */
    private function syncAliases(AiBusinessRule $rule, AiBusinessRuleVersion $version, array $aliases): void
    {
        $seen = [];
        foreach ($aliases as $idx => $entry) {
            if (!is_array($entry)) {
                throw ValidationException::withMessages([
                    "aliases.{$idx}" => ['Each alias entry must be an object.'],
                ]);
            }

            $locale = trim((string) ($entry['locale'] ?? AiBusinessRuleAlias::LOCALE_ANY));
            if (!in_array($locale, AiBusinessRuleAlias::LOCALES, true)) {
                throw ValidationException::withMessages([
                    "aliases.{$idx}.locale" => ["Unsupported alias locale '{$locale}'."],
                ]);
            }

            $aliasText = trim((string) ($entry['alias'] ?? ''));
            if ($aliasText === '') {
                continue;
            }

            $normalized = AiBusinessRuleAlias::normalizeAlias($aliasText);
            if ($normalized === '') {
                continue;
            }

            $dedupeKey = $locale . '|' . $normalized;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            AiBusinessRuleAlias::create([
                'rule_id' => $rule->id,
                'rule_version_id' => $version->id,
                'locale' => $locale,
                'alias' => mb_substr($aliasText, 0, 180, 'UTF-8'),
                'normalized_alias' => mb_substr($normalized, 0, 180, 'UTF-8'),
                'is_primary' => (bool) ($entry['is_primary'] ?? false),
            ]);
        }
    }

    private function cloneAliases(
        AiBusinessRule $rule,
        AiBusinessRuleVersion $sourceVersion,
        AiBusinessRuleVersion $targetVersion
    ): void {
        $seen = [];
        foreach ($sourceVersion->aliases as $alias) {
            $dedupeKey = $alias->locale . '|' . $alias->normalized_alias;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            AiBusinessRuleAlias::create([
                'rule_id' => $rule->id,
                'rule_version_id' => $targetVersion->id,
                'locale' => $alias->locale,
                'alias' => $alias->alias,
                'normalized_alias' => $alias->normalized_alias,
                'is_primary' => (bool) $alias->is_primary,
            ]);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $tests
     */
    private function syncTests(AiBusinessRuleVersion $version, User $actor, array $tests): void
    {
        foreach ($tests as $idx => $entry) {
            if (!is_array($entry)) {
                throw ValidationException::withMessages([
                    "tests.{$idx}" => ['Each test fixture must be an object.'],
                ]);
            }

            $name = trim((string) ($entry['name'] ?? ''));
            if ($name === '') {
                throw ValidationException::withMessages([
                    "tests.{$idx}.name" => ['Test fixture name is required.'],
                ]);
            }

            $expectedStatus = trim((string) ($entry['expected_status'] ?? AiBusinessRuleTest::EXPECTED_STATUS_OK));
            if (!in_array($expectedStatus, AiBusinessRuleTest::EXPECTED_STATUSES, true)) {
                throw ValidationException::withMessages([
                    "tests.{$idx}.expected_status" => ["Unsupported expected_status '{$expectedStatus}'."],
                ]);
            }

            $mockInputs = $entry['mock_inputs'] ?? null;
            if (!is_array($mockInputs)) {
                throw ValidationException::withMessages([
                    "tests.{$idx}.mock_inputs" => ['mock_inputs must be a key-value map.'],
                ]);
            }

            $expectedValue = $entry['expected_value'] ?? null;
            if ($expectedStatus === AiBusinessRuleTest::EXPECTED_STATUS_OK && !is_numeric($expectedValue)) {
                throw ValidationException::withMessages([
                    "tests.{$idx}.expected_value" => ['expected_value is required when expected_status is ok.'],
                ]);
            }

            AiBusinessRuleTest::create([
                'rule_version_id' => $version->id,
                'name' => mb_substr($name, 0, 180, 'UTF-8'),
                'description' => $this->nullableTrimmed($entry['description'] ?? null),
                'mock_inputs' => $mockInputs,
                'expected_status' => $expectedStatus,
                'expected_value' => $expectedValue !== null && is_numeric($expectedValue) ? (float) $expectedValue : null,
                'tolerance' => isset($entry['tolerance']) && is_numeric($entry['tolerance'])
                    ? max(0.0, (float) $entry['tolerance'])
                    : 0.000100,
                'created_by' => $actor->id,
            ]);
        }
    }

    private function cloneTests(
        AiBusinessRuleVersion $sourceVersion,
        AiBusinessRuleVersion $targetVersion,
        User $actor
    ): void {
        foreach ($sourceVersion->tests as $test) {
            AiBusinessRuleTest::create([
                'rule_version_id' => $targetVersion->id,
                'name' => $test->name,
                'description' => $test->description,
                'mock_inputs' => $test->mock_inputs ?? [],
                'expected_status' => $test->expected_status,
                'expected_value' => $test->expected_value,
                'tolerance' => $test->tolerance ?? 0.000100,
                'created_by' => $actor->id,
            ]);
        }
    }

    /**
     * @return array<int, string>|null
     */
    private function normalizeKeywords(mixed $keywords): ?array
    {
        if ($keywords === null) {
            return null;
        }
        if (!is_array($keywords)) {
            return null;
        }

        $out = [];
        foreach ($keywords as $item) {
            if (is_string($item)) {
                $clean = trim($item);
                if ($clean !== '') {
                    $out[] = mb_substr($clean, 0, 120, 'UTF-8');
                }
            }
        }

        return array_values(array_unique($out));
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
