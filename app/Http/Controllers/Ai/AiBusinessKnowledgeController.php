<?php

namespace App\Http\Controllers\Ai;

use App\Events\ModelChanged;
use App\Http\Controllers\Controller;
use App\Models\AiBusinessKnowledgeNote;
use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleAlias;
use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;
use App\Models\User;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeAuditService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeNoteService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSourceRegistry;
use App\Services\Ai\BusinessKnowledge\SafeFormulaEvaluator;
use App\Support\TransactionAfterCommit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class AiBusinessKnowledgeController extends Controller
{
    private readonly AiSegmentPermissionGuard $segmentGuard;

    public function __construct(
        private readonly BusinessKnowledgePermissionGuard $guard,
        private readonly BusinessKnowledgeSourceRegistry $sourceRegistry,
        private readonly BusinessKnowledgeRuleService $ruleService,
        private readonly BusinessKnowledgeNoteService $noteService,
        private readonly SafeFormulaEvaluator $evaluator,
        private readonly BusinessKnowledgeAuditService $auditService,
        ?AiSegmentPermissionGuard $segmentGuard = null
    ) {
        $this->segmentGuard = $segmentGuard ?? app(AiSegmentPermissionGuard::class);
    }

    /**
     * GET /api/ai/business-knowledge/capabilities
     * Accessible to any active authenticated user with `ai_prompt.view`, any authorized AI segment,
     * OR any `ai.business_knowledge.*` key (while all functional Teaching API endpoints enforce
     * strict zero-bypass explicit `ai.business_knowledge.*` permissions).
     */
    public function capabilities(Request $request): JsonResponse
    {
        $freshUser = $this->guard->resolveFreshActiveUser($request->user());
        if ($freshUser === null) {
            return $this->forbiddenResponse('Forbidden: inactive user or missing role.');
        }

        $hasAccess = $freshUser->hasPermission('ai_prompt.view')
            || $this->segmentGuard->canAccessAnySegment($freshUser)
            || $this->guard->hasExplicitPermission($freshUser, BusinessKnowledgePermissionGuard::ALL_PERMISSIONS);

        if (!$hasAccess) {
            return $this->forbiddenResponse('Forbidden: AI segment or ai.business_knowledge.* permission is required.');
        }

        return response()->json([
            'ok' => true,
            'permissions' => $this->guard->permissionsMapForUser($freshUser),
        ]);
    }

    /**
     * GET /api/ai/business-knowledge/sources
     */
    public function sources(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                [
                    BusinessKnowledgePermissionGuard::PERM_VIEW,
                    BusinessKnowledgePermissionGuard::PERM_CREATE,
                    BusinessKnowledgePermissionGuard::PERM_EDIT,
                    BusinessKnowledgePermissionGuard::PERM_TEST,
                ],
                'Forbidden: explicit business knowledge view/create/edit/test permission required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        return response()->json(array_merge(
            ['ok' => true],
            $this->sourceRegistry->catalogForUi($freshUser, $this->guard)
        ));
    }

    /**
     * GET /api/ai/business-knowledge/rules
     */
    public function indexRules(Request $request): JsonResponse
    {
        try {
            $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_VIEW,
                'Forbidden: ai.business_knowledge.view permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'q' => 'nullable|string|max:200',
            'category' => 'nullable|string|max:64',
            'scope' => 'nullable|string|max:64',
            'status' => 'nullable|string|in:' . implode(',', AiBusinessRuleVersion::STATUSES),
            'include_archived' => 'nullable',
        ]);

        $includeArchived = $request->boolean('include_archived', false);
        $category = isset($validated['category']) ? trim((string) $validated['category']) : '';
        $scope = isset($validated['scope']) ? trim((string) $validated['scope']) : '';
        $status = isset($validated['status']) ? trim((string) $validated['status']) : '';
        $searchRaw = isset($validated['q']) ? trim((string) $validated['q']) : '';
        $normalizedSearch = $searchRaw !== '' ? AiBusinessRuleAlias::normalizeAlias($searchRaw) : '';

        $query = AiBusinessRule::query()
            ->with([
                'activeVersion.aliases',
                'activeVersion.tests',
                'versions' => static function ($q): void {
                    $q->with(['aliases', 'tests', 'creator:id,name', 'submitter:id,name', 'approver:id,name', 'rejector:id,name'])
                        ->orderByDesc('version_number');
                },
                'creator:id,name',
                'updater:id,name',
                'archiver:id,name',
            ])
            ->withCount('versions');

        if (!$includeArchived) {
            $query->where('is_archived', false);
        }

        if ($category !== '') {
            $query->where('category', $category);
        }

        if ($scope !== '') {
            $query->where('scope', $scope);
        }

        if ($status !== '') {
            $query->whereHas('versions', static function ($vq) use ($status): void {
                $vq->where('status', $status);
            });
        }

        $rules = $query->orderByDesc('updated_at')->orderByDesc('id')->get();

        if ($normalizedSearch !== '') {
            $tokens = array_values(array_filter(
                preg_split('/[^\p{L}\p{N}_]+/u', $normalizedSearch, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $t): bool => $t !== ''
            ));

            $rules = $rules->filter(function (AiBusinessRule $rule) use ($normalizedSearch, $tokens): bool {
                $parts = [
                    AiBusinessRuleAlias::normalizeAlias((string) $rule->code),
                    AiBusinessRuleAlias::normalizeAlias((string) $rule->category),
                    AiBusinessRuleAlias::normalizeAlias((string) $rule->scope),
                ];

                foreach ($rule->versions as $ver) {
                    $parts[] = AiBusinessRuleAlias::normalizeAlias((string) $ver->name_en);
                    $parts[] = AiBusinessRuleAlias::normalizeAlias((string) $ver->name_fr);
                    $parts[] = AiBusinessRuleAlias::normalizeAlias((string) $ver->name_es);
                    $parts[] = AiBusinessRuleAlias::normalizeAlias((string) ($ver->name_ar ?? ''));

                    if (is_array($ver->keywords)) {
                        foreach ($ver->keywords as $kw) {
                            if (is_string($kw)) {
                                $parts[] = AiBusinessRuleAlias::normalizeAlias($kw);
                            }
                        }
                    }

                    foreach ($ver->aliases as $alias) {
                        $parts[] = $alias->normalized_alias !== ''
                            ? $alias->normalized_alias
                            : AiBusinessRuleAlias::normalizeAlias((string) $alias->alias);
                    }
                }

                $haystack = implode(' ', array_filter($parts));
                if (str_contains($haystack, $normalizedSearch)) {
                    return true;
                }

                if (empty($tokens)) {
                    return false;
                }

                foreach ($tokens as $token) {
                    if (!str_contains($haystack, $token)) {
                        return false;
                    }
                }

                return true;
            })->values();
        }

        $formatted = $rules->map(function (AiBusinessRule $rule): array {
            $latestVersion = $rule->versions->first();
            $arr = $rule->toArray();
            $arr['latest_version'] = $latestVersion?->toArray();
            $arr['versions_count'] = (int) ($rule->versions_count ?? $rule->versions->count());

            return $arr;
        })->values();

        return response()->json([
            'ok' => true,
            'rules' => $formatted,
        ]);
    }

    /**
     * GET /api/ai/business-knowledge/rules/{rule}
     */
    public function showRule(Request $request, AiBusinessRule $rule): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_VIEW,
                'Forbidden: ai.business_knowledge.view permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $rule->load([
            'activeVersion.aliases',
            'activeVersion.tests',
            'versions' => static function ($q): void {
                $q->with([
                    'aliases',
                    'tests',
                    'creator:id,name',
                    'submitter:id,name',
                    'approver:id,name',
                    'rejector:id,name',
                ])->orderByDesc('version_number');
            },
            'approvals' => static function ($q): void {
                $q->with(['actor:id,name', 'version:id,version_number'])
                    ->orderByDesc('created_at')
                    ->orderByDesc('id');
            },
            'creator:id,name',
            'updater:id,name',
            'archiver:id,name',
        ]);

        $targetVersion = $rule->activeVersion ?? $rule->versions->first();
        $sourceAccess = $targetVersion !== null
            ? $this->guard->canAccessRuleSources($freshUser, $targetVersion, $this->sourceRegistry)
            : [
                'allowed' => false,
                'user_active' => true,
                'checked_sources' => [],
                'required_permissions' => [],
                'missing_sources' => [],
                'missing_permissions' => [],
            ];

        $ruleData = $rule->toArray();
        $ruleData['latest_version'] = $rule->versions->first()?->toArray();
        $ruleData['versions_count'] = $rule->versions->count();

        return response()->json([
            'ok' => true,
            'rule' => $ruleData,
            'source_access' => $sourceAccess,
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/rules
     */
    public function storeRule(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_CREATE,
                'Forbidden: ai.business_knowledge.create permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $rule = $this->ruleService->createDraft($freshUser, $request->all());
        $version = $rule->versions()->orderByDesc('version_number')->first();

        $this->broadcastRuleChange($freshUser, $rule, $version, 'created');

        return response()->json([
            'ok' => true,
            'rule' => $this->loadFullRuleArray($rule),
            'snackbar' => $this->buildRuleSnackbar('created', $rule, $version, $freshUser),
        ], 201);
    }

    /**
     * POST /api/ai/business-knowledge/rules/{rule}/versions
     */
    public function storeVersion(Request $request, AiBusinessRule $rule): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_EDIT,
                'Forbidden: ai.business_knowledge.edit permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'base_version_id' => 'nullable|integer',
            'change_reason' => 'nullable|string|max:2000',
        ]);

        $baseVersion = null;
        if (!empty($validated['base_version_id'])) {
            $baseVersion = AiBusinessRuleVersion::findOrFail((int) $validated['base_version_id']);
        }

        $version = $this->ruleService->branchNewDraftVersion(
            $freshUser,
            $rule,
            $baseVersion,
            $request->all(),
            $validated['change_reason'] ?? null
        );

        $freshRule = $rule->fresh();
        $this->broadcastRuleChange($freshUser, $freshRule, $version, 'version_created');

        return response()->json([
            'ok' => true,
            'version' => $version,
            'rule' => $this->loadFullRuleArray($freshRule),
            'snackbar' => $this->buildRuleSnackbar('updated', $freshRule, $version, $freshUser),
        ], 201);
    }

    /**
     * PUT /api/ai/business-knowledge/versions/{version}
     */
    public function updateVersion(Request $request, AiBusinessRuleVersion $version): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_EDIT,
                'Forbidden: ai.business_knowledge.edit permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $updatedVersion = $this->ruleService->updateDraft($freshUser, $version, $request->all());
        $rule = $updatedVersion->rule()->firstOrFail();

        $this->broadcastRuleChange($freshUser, $rule, $updatedVersion, 'updated');

        return response()->json([
            'ok' => true,
            'version' => $updatedVersion,
            'rule' => $this->loadFullRuleArray($rule),
            'snackbar' => $this->buildRuleSnackbar('updated', $rule, $updatedVersion, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/versions/{version}/submit
     */
    public function submitVersion(Request $request, AiBusinessRuleVersion $version): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                [
                    BusinessKnowledgePermissionGuard::PERM_CREATE,
                    BusinessKnowledgePermissionGuard::PERM_EDIT,
                ],
                'Forbidden: ai.business_knowledge.create or ai.business_knowledge.edit permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $submittedVersion = $this->ruleService->submitForApproval($freshUser, $version);
        $rule = $submittedVersion->rule()->firstOrFail();

        $this->broadcastRuleChange($freshUser, $rule, $submittedVersion, 'submitted');

        return response()->json([
            'ok' => true,
            'version' => $submittedVersion,
            'rule' => $this->loadFullRuleArray($rule),
            'snackbar' => $this->buildRuleSnackbar('submitted', $rule, $submittedVersion, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/versions/{version}/approve
     */
    public function approveVersion(Request $request, AiBusinessRuleVersion $version): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_APPROVE,
                'Forbidden: ai.business_knowledge.approve permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'comment' => 'nullable|string|max:2000',
            'effective_from' => 'nullable|date',
        ]);

        $approvedVersion = $this->ruleService->approveVersion(
            $freshUser,
            $version,
            $validated['comment'] ?? null,
            $validated['effective_from'] ?? null
        );
        $rule = $approvedVersion->rule()->firstOrFail();

        $this->broadcastRuleChange($freshUser, $rule, $approvedVersion, 'approved');

        return response()->json([
            'ok' => true,
            'version' => $approvedVersion,
            'rule' => $this->loadFullRuleArray($rule),
            'snackbar' => $this->buildRuleSnackbar('approved', $rule, $approvedVersion, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/versions/{version}/reject
     */
    public function rejectVersion(Request $request, AiBusinessRuleVersion $version): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_APPROVE,
                'Forbidden: ai.business_knowledge.approve permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:2000',
        ]);

        $rejectedVersion = $this->ruleService->rejectVersion($freshUser, $version, (string) $validated['reason']);
        $rule = $rejectedVersion->rule()->firstOrFail();

        $this->broadcastRuleChange($freshUser, $rule, $rejectedVersion, 'rejected');

        return response()->json([
            'ok' => true,
            'version' => $rejectedVersion,
            'rule' => $this->loadFullRuleArray($rule),
            'snackbar' => $this->buildRuleSnackbar('rejected', $rule, $rejectedVersion, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/rules/{rule}/rollback
     */
    public function rollbackRule(Request $request, AiBusinessRule $rule): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                [
                    BusinessKnowledgePermissionGuard::PERM_EDIT,
                    BusinessKnowledgePermissionGuard::PERM_APPROVE,
                ],
                'Forbidden: ai.business_knowledge.edit or ai.business_knowledge.approve permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'target_version_id' => 'required|integer',
            'reason' => 'required|string|max:2000',
        ]);

        $targetVersion = AiBusinessRuleVersion::findOrFail((int) $validated['target_version_id']);
        $pendingRollback = $this->ruleService->requestRollbackByReapproval(
            $freshUser,
            $rule,
            $targetVersion,
            (string) $validated['reason']
        );
        $freshRule = $rule->fresh();

        $this->broadcastRuleChange($freshUser, $freshRule, $pendingRollback, 'rolled_back');

        return response()->json([
            'ok' => true,
            'version' => $pendingRollback,
            'rule' => $this->loadFullRuleArray($freshRule),
            'snackbar' => $this->buildRuleSnackbar('rolled_back', $freshRule, $pendingRollback, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/rules/{rule}/archive
     */
    public function archiveRule(Request $request, AiBusinessRule $rule): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
                'Forbidden: ai.business_knowledge.archive permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:2000',
        ]);

        $archivedRule = $this->ruleService->archiveRule($freshUser, $rule, $validated['reason'] ?? null);
        $latestVersion = $archivedRule->versions()->orderByDesc('version_number')->first();

        $this->broadcastRuleChange($freshUser, $archivedRule, $latestVersion, 'archived');

        return response()->json([
            'ok' => true,
            'rule' => $this->loadFullRuleArray($archivedRule),
            'snackbar' => $this->buildRuleSnackbar('archived', $archivedRule, $latestVersion, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/versions/{version}/tests
     */
    public function saveVersionTests(Request $request, AiBusinessRuleVersion $version): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                [
                    BusinessKnowledgePermissionGuard::PERM_CREATE,
                    BusinessKnowledgePermissionGuard::PERM_EDIT,
                    BusinessKnowledgePermissionGuard::PERM_TEST,
                ],
                'Forbidden: ai.business_knowledge.create, edit, or test permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $version->loadMissing('rule');
        if ($version->rule === null || $version->rule->is_archived) {
            throw ValidationException::withMessages([
                'rule_id' => ['Tests cannot be modified on an archived rule.'],
            ]);
        }

        if (!in_array($version->status, [AiBusinessRuleVersion::STATUS_DRAFT, AiBusinessRuleVersion::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages([
                'status' => ["Test fixtures can only be modified on draft or rejected versions (current status: '{$version->status}')."],
            ]);
        }

        $payload = $request->all();
        $mode = trim((string) ($payload['mode'] ?? ($request->has('tests') ? 'replace' : 'append')));
        if (!in_array($mode, ['replace', 'append'], true)) {
            throw ValidationException::withMessages([
                'mode' => ["Unsupported mode '{$mode}'. Allowed: replace, append."],
            ]);
        }

        $rawTests = $request->has('tests')
            ? $request->input('tests')
            : (isset($payload['name']) ? [$payload] : null);

        if (!is_array($rawTests)) {
            throw ValidationException::withMessages([
                'tests' => ['tests must be an array of fixture definitions.'],
            ]);
        }

        $normalized = [];
        foreach (array_values($rawTests) as $idx => $entry) {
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

            $cleanMockInputs = [];
            foreach ($mockInputs as $varKey => $varVal) {
                $cleanKey = trim((string) $varKey);
                if ($cleanKey === '') {
                    continue;
                }
                if ($varVal !== null && !is_numeric($varVal)) {
                    throw ValidationException::withMessages([
                        "tests.{$idx}.mock_inputs.{$cleanKey}" => ['Mock input values must be numeric or null.'],
                    ]);
                }
                $cleanMockInputs[$cleanKey] = $varVal === null ? null : (float) $varVal;
            }

            $expectedValue = $entry['expected_value'] ?? null;
            if ($expectedStatus === AiBusinessRuleTest::EXPECTED_STATUS_OK && !is_numeric($expectedValue)) {
                throw ValidationException::withMessages([
                    "tests.{$idx}.expected_value" => ['expected_value is required when expected_status is ok.'],
                ]);
            }

            $tolerance = isset($entry['tolerance']) && is_numeric($entry['tolerance'])
                ? max(0.0, (float) $entry['tolerance'])
                : 0.000100;

            $desc = isset($entry['description']) && is_scalar($entry['description'])
                ? trim((string) $entry['description'])
                : null;

            $normalized[] = [
                'name' => mb_substr($name, 0, 180, 'UTF-8'),
                'description' => ($desc !== null && $desc !== '') ? $desc : null,
                'mock_inputs' => $cleanMockInputs,
                'expected_status' => $expectedStatus,
                'expected_value' => ($expectedValue !== null && is_numeric($expectedValue)) ? (float) $expectedValue : null,
                'tolerance' => $tolerance,
            ];
        }

        $savedTests = DB::transaction(function () use ($version, $freshUser, $mode, $normalized) {
            if ($mode === 'replace') {
                $version->tests()->delete();
            }

            foreach ($normalized as $item) {
                AiBusinessRuleTest::create([
                    'rule_version_id' => $version->id,
                    'name' => $item['name'],
                    'description' => $item['description'],
                    'mock_inputs' => $item['mock_inputs'],
                    'expected_status' => $item['expected_status'],
                    'expected_value' => $item['expected_value'],
                    'tolerance' => $item['tolerance'],
                    'created_by' => $freshUser->id,
                ]);
            }

            return $version->tests()->orderBy('id')->get();
        });

        return response()->json([
            'ok' => true,
            'tests' => $savedTests,
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/versions/{version}/run-tests
     */
    public function runVersionTests(Request $request, AiBusinessRuleVersion $version): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_TEST,
                'Forbidden: ai.business_knowledge.test permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'sample_inputs' => 'nullable|array',
            'mock_inputs' => 'nullable|array',
            'run_fixtures' => 'nullable|boolean',
        ]);

        $startedAt = microtime(true);
        $adHocInputs = $validated['sample_inputs'] ?? $validated['mock_inputs'] ?? null;
        $shouldRunFixtures = $request->has('run_fixtures')
            ? $request->boolean('run_fixtures')
            : ($adHocInputs === null || $version->tests()->exists());

        $fixtureRun = [
            'results' => [],
            'summary' => [
                'total' => 0,
                'passed' => 0,
                'failed' => 0,
                'all_passed' => false,
            ],
        ];

        if ($shouldRunFixtures) {
            $fixtureRun = $this->evaluator->runFixtures($version);
        }

        $sampleEvaluation = null;
        if (is_array($adHocInputs)) {
            $sampleEvaluation = $this->evaluator->evaluate($version, $adHocInputs);
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $logOutcome = AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS;
        $logValue = null;
        if ($sampleEvaluation !== null) {
            $logValue = $sampleEvaluation['value'];
            if ($sampleEvaluation['status'] === 'cannot_calculate') {
                $logOutcome = AiBusinessKnowledgeUsageLog::OUTCOME_ZERO_DENOMINATOR;
            } elseif (!$sampleEvaluation['ok'] && $sampleEvaluation['status'] !== 'null') {
                $logOutcome = AiBusinessKnowledgeUsageLog::OUTCOME_ERROR;
            }
        } elseif ($fixtureRun['summary']['total'] > 0 && $fixtureRun['summary']['failed'] > 0) {
            $logOutcome = AiBusinessKnowledgeUsageLog::OUTCOME_ERROR;
        }

        $this->auditService->logTest(
            user: $freshUser,
            version: $version,
            outcome: $logOutcome,
            resultValue: $logValue,
            deniedReason: null,
            durationMs: $durationMs,
            channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_TEST,
            filters: [
                'run_fixtures' => $shouldRunFixtures,
                'has_sample_inputs' => is_array($adHocInputs),
            ]
        );

        return response()->json([
            'ok' => true,
            'results' => $fixtureRun['results'],
            'summary' => $fixtureRun['summary'],
            'sample_evaluation' => $sampleEvaluation,
            'tests' => $version->tests()->orderBy('id')->get(),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/versions/{version}/preview-period
     * Requires BOTH `ai.business_knowledge.test` AND all referenced source permissions (zero Admin bypass).
     */
    public function previewPeriod(Request $request, AiBusinessRuleVersion $version): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_TEST,
                'Forbidden: ai.business_knowledge.test permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $sourceCheck = $this->guard->canAccessRuleSources($freshUser, $version, $this->sourceRegistry);
        if (!$sourceCheck['allowed']) {
            $missingDesc = !empty($sourceCheck['missing_permissions'])
                ? implode(', ', $sourceCheck['missing_permissions'])
                : implode(', ', $sourceCheck['missing_sources']);

            $this->auditService->logTest(
                user: $freshUser,
                version: $version,
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                resultValue: null,
                deniedReason: 'Missing source permission(s): ' . $missingDesc,
                durationMs: 0,
                channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
                filters: []
            );

            return response()->json([
                'ok' => false,
                'success' => false,
                'permission_denied' => true,
                'code' => 'source_permission_denied',
                'source_access' => $sourceCheck,
                'message' => 'Forbidden: explicit permission is required for every referenced data source.',
            ], 403);
        }

        $validated = $request->validate([
            'date_from' => 'required|date',
            'date_to' => 'required|date|after_or_equal:date_from',
            'filters' => 'nullable|array',
        ]);

        $calculatorClass = \App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService::class;
        if (class_exists($calculatorClass) && app()->bound($calculatorClass)) {
            $calculator = app($calculatorClass);
            $filters = array_merge($validated['filters'] ?? [], [
                'date_from' => $validated['date_from'],
                'date_to' => $validated['date_to'],
            ]);

            if (method_exists($calculator, 'previewVersion')) {
                $previewResult = $calculator->previewVersion($freshUser, $version, $filters);

                return response()->json(array_merge(
                    ['source_access' => $sourceCheck],
                    is_array($previewResult) ? $previewResult : ['ok' => false, 'result' => $previewResult]
                ));
            }

            if (method_exists($calculator, 'calculateVersion')) {
                $previewResult = $calculator->calculateVersion($freshUser, $version, $filters, [
                    'preview_mode' => true,
                    'channel' => AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
                ]);

                return response()->json(array_merge(
                    ['source_access' => $sourceCheck],
                    is_array($previewResult) ? $previewResult : ['ok' => false, 'result' => $previewResult]
                ));
            }
        }

        return response()->json([
            'ok' => false,
            'engine_pending' => true,
            'source_access' => $sourceCheck,
            'message' => 'Live period calculation engine will be enabled in Stage 4; unit test fixtures are active.',
        ]);
    }

    /**
     * GET /api/ai/business-knowledge/notes
     */
    public function indexNotes(Request $request): JsonResponse
    {
        try {
            $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_VIEW,
                'Forbidden: ai.business_knowledge.view permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'q' => 'nullable|string|max:200',
            'category' => 'nullable|string|in:' . implode(',', AiBusinessKnowledgeNote::CATEGORIES),
            'status' => 'nullable|string|in:' . implode(',', AiBusinessKnowledgeNote::STATUSES),
        ]);

        $category = isset($validated['category']) ? trim((string) $validated['category']) : '';
        $status = isset($validated['status']) ? trim((string) $validated['status']) : '';
        $searchRaw = isset($validated['q']) ? trim((string) $validated['q']) : '';
        $normalizedSearch = $searchRaw !== '' ? AiBusinessRuleAlias::normalizeAlias($searchRaw) : '';

        $query = AiBusinessKnowledgeNote::query()
            ->with([
                'linkedRule:id,code',
                'creator:id,name',
                'submitter:id,name',
                'approver:id,name',
                'rejector:id,name',
                'archiver:id,name',
            ]);

        if ($category !== '') {
            $query->where('category', $category);
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        $notes = $query->orderByDesc('updated_at')->orderByDesc('id')->get();

        if ($normalizedSearch !== '') {
            $tokens = array_values(array_filter(
                preg_split('/[^\p{L}\p{N}_]+/u', $normalizedSearch, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $t): bool => $t !== ''
            ));

            $notes = $notes->filter(function (AiBusinessKnowledgeNote $note) use ($normalizedSearch, $tokens): bool {
                $parts = [
                    AiBusinessRuleAlias::normalizeAlias((string) $note->code),
                    AiBusinessRuleAlias::normalizeAlias((string) $note->title_en),
                    AiBusinessRuleAlias::normalizeAlias((string) $note->title_fr),
                    AiBusinessRuleAlias::normalizeAlias((string) $note->title_es),
                    AiBusinessRuleAlias::normalizeAlias((string) ($note->title_ar ?? '')),
                    AiBusinessRuleAlias::normalizeAlias((string) ($note->content_en ?? '')),
                    AiBusinessRuleAlias::normalizeAlias((string) ($note->content_fr ?? '')),
                    AiBusinessRuleAlias::normalizeAlias((string) ($note->content_es ?? '')),
                    AiBusinessRuleAlias::normalizeAlias((string) ($note->content_ar ?? '')),
                ];

                if (is_array($note->keywords)) {
                    foreach ($note->keywords as $kw) {
                        if (is_string($kw)) {
                            $parts[] = AiBusinessRuleAlias::normalizeAlias($kw);
                        }
                    }
                }

                $haystack = implode(' ', array_filter($parts));
                if (str_contains($haystack, $normalizedSearch)) {
                    return true;
                }

                if (empty($tokens)) {
                    return false;
                }

                foreach ($tokens as $token) {
                    if (!str_contains($haystack, $token)) {
                        return false;
                    }
                }

                return true;
            })->values();
        }

        return response()->json([
            'ok' => true,
            'notes' => $notes->values(),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/notes
     */
    public function storeNote(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_CREATE,
                'Forbidden: ai.business_knowledge.create permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $note = $this->noteService->createDraft($freshUser, $request->all());
        $note->load(['linkedRule:id,code', 'creator:id,name']);

        $this->broadcastNoteChange($freshUser, $note, 'created');

        return response()->json([
            'ok' => true,
            'note' => $note,
            'snackbar' => $this->buildNoteSnackbar('created', $note, $freshUser),
        ], 201);
    }

    /**
     * PUT /api/ai/business-knowledge/notes/{note}
     */
    public function updateNote(Request $request, AiBusinessKnowledgeNote $note): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_EDIT,
                'Forbidden: ai.business_knowledge.edit permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $updatedNote = $this->noteService->updateDraft($freshUser, $note, $request->all());
        $updatedNote->load(['linkedRule:id,code', 'creator:id,name', 'submitter:id,name', 'approver:id,name', 'rejector:id,name']);

        $this->broadcastNoteChange($freshUser, $updatedNote, 'updated');

        return response()->json([
            'ok' => true,
            'note' => $updatedNote,
            'snackbar' => $this->buildNoteSnackbar('updated', $updatedNote, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/notes/{note}/submit
     */
    public function submitNote(Request $request, AiBusinessKnowledgeNote $note): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                [
                    BusinessKnowledgePermissionGuard::PERM_CREATE,
                    BusinessKnowledgePermissionGuard::PERM_EDIT,
                ],
                'Forbidden: ai.business_knowledge.create or ai.business_knowledge.edit permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $submittedNote = $this->noteService->submitForApproval($freshUser, $note);
        $submittedNote->load(['linkedRule:id,code', 'creator:id,name', 'submitter:id,name']);

        $this->broadcastNoteChange($freshUser, $submittedNote, 'submitted');

        return response()->json([
            'ok' => true,
            'note' => $submittedNote,
            'snackbar' => $this->buildNoteSnackbar('submitted', $submittedNote, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/notes/{note}/approve
     */
    public function approveNote(Request $request, AiBusinessKnowledgeNote $note): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_APPROVE,
                'Forbidden: ai.business_knowledge.approve permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $approvedNote = $this->noteService->approveNote($freshUser, $note);
        $approvedNote->load(['linkedRule:id,code', 'creator:id,name', 'submitter:id,name', 'approver:id,name']);

        $this->broadcastNoteChange($freshUser, $approvedNote, 'approved');

        return response()->json([
            'ok' => true,
            'note' => $approvedNote,
            'snackbar' => $this->buildNoteSnackbar('approved', $approvedNote, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/notes/{note}/reject
     */
    public function rejectNote(Request $request, AiBusinessKnowledgeNote $note): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_APPROVE,
                'Forbidden: ai.business_knowledge.approve permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:2000',
        ]);

        $rejectedNote = $this->noteService->rejectNote($freshUser, $note, (string) $validated['reason']);
        $rejectedNote->load(['linkedRule:id,code', 'creator:id,name', 'submitter:id,name', 'rejector:id,name']);

        $this->broadcastNoteChange($freshUser, $rejectedNote, 'rejected');

        return response()->json([
            'ok' => true,
            'note' => $rejectedNote,
            'snackbar' => $this->buildNoteSnackbar('rejected', $rejectedNote, $freshUser),
        ]);
    }

    /**
     * POST /api/ai/business-knowledge/notes/{note}/archive
     */
    public function archiveNote(Request $request, AiBusinessKnowledgeNote $note): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
                'Forbidden: ai.business_knowledge.archive permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $archivedNote = $this->noteService->archiveNote($freshUser, $note);
        $archivedNote->load(['linkedRule:id,code', 'archiver:id,name']);

        $this->broadcastNoteChange($freshUser, $archivedNote, 'archived');

        return response()->json([
            'ok' => true,
            'note' => $archivedNote,
            'snackbar' => $this->buildNoteSnackbar('archived', $archivedNote, $freshUser),
        ]);
    }

    /**
     * GET /api/ai/business-knowledge/usage-logs
     */
    public function usageLogs(Request $request): JsonResponse
    {
        try {
            $this->guard->assertPermission(
                $request->user(),
                BusinessKnowledgePermissionGuard::PERM_VIEW,
                'Forbidden: ai.business_knowledge.view permission is required.'
            );
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        }

        $validated = $request->validate([
            'rule_id' => 'nullable|integer',
            'outcome' => 'nullable|string|in:' . implode(',', AiBusinessKnowledgeUsageLog::OUTCOMES),
            'action' => 'nullable|string|in:' . implode(',', AiBusinessKnowledgeUsageLog::ACTIONS),
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = AiBusinessKnowledgeUsageLog::query()
            ->select([
                'id',
                'rule_id',
                'rule_version_id',
                'version_number',
                'immutable_hash',
                'user_id',
                'actor_role',
                'channel',
                'action',
                'query_text',
                'period_start',
                'period_end',
                'outcome',
                'denied_reason',
                'result_value',
                'result_unit',
                'duration_ms',
                'created_at',
            ])
            ->with([
                'rule:id,code,category,scope',
                'user:id,name',
            ]);

        if (!empty($validated['rule_id'])) {
            $query->where('rule_id', (int) $validated['rule_id']);
        }
        if (!empty($validated['outcome'])) {
            $query->where('outcome', (string) $validated['outcome']);
        }
        if (!empty($validated['action'])) {
            $query->where('action', (string) $validated['action']);
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'ok' => true,
            'logs' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFullRuleArray(AiBusinessRule $rule): array
    {
        $rule->load([
            'activeVersion.aliases',
            'activeVersion.tests',
            'versions' => static function ($q): void {
                $q->with(['aliases', 'tests', 'creator:id,name', 'submitter:id,name', 'approver:id,name', 'rejector:id,name'])
                    ->orderByDesc('version_number');
            },
            'approvals' => static function ($q): void {
                $q->with(['actor:id,name', 'version:id,version_number'])
                    ->orderByDesc('created_at')
                    ->orderByDesc('id');
            },
            'creator:id,name',
            'updater:id,name',
            'archiver:id,name',
        ]);

        $data = $rule->toArray();
        $data['latest_version'] = $rule->versions->first()?->toArray();
        $data['versions_count'] = $rule->versions->count();

        return $data;
    }

    private function broadcastRuleChange(
        User $actor,
        AiBusinessRule $rule,
        ?AiBusinessRuleVersion $version,
        string $lifecycleAction
    ): void {
        $eventAction = $lifecycleAction === 'created' ? 'created' : 'updated';

        $payload = [
            'id' => $rule->id,
            'code' => $rule->code,
            'category' => $rule->category,
            'scope' => $rule->scope,
            'status' => $version?->status ?? ($rule->is_archived ? AiBusinessRuleVersion::STATUS_ARCHIVED : AiBusinessRuleVersion::STATUS_DRAFT),
            'version_number' => $version?->version_number ?? $rule->latest_version_number,
            'name_en' => $version?->name_en,
            'name_fr' => $version?->name_fr,
            'name_es' => $version?->name_es,
            'is_archived' => (bool) $rule->is_archived,
            'action' => $lifecycleAction,
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];

        TransactionAfterCommit::run(null, function () use ($actor, $rule, $eventAction, $payload): void {
            try {
                broadcast(new ModelChanged(
                    'AiBusinessRule',
                    $eventAction,
                    (int) $rule->id,
                    (string) $actor->name,
                    $payload,
                    (int) $actor->id,
                    BusinessKnowledgePermissionGuard::PERM_VIEW
                ))->toOthers();
            } catch (Throwable $e) {
                Log::warning('[AiBusinessKnowledgeController] Rule broadcast failed: ' . $e->getMessage());
            }
        });
    }

    private function broadcastNoteChange(
        User $actor,
        AiBusinessKnowledgeNote $note,
        string $lifecycleAction
    ): void {
        $eventAction = $lifecycleAction === 'created' ? 'created' : 'updated';

        $payload = [
            'id' => $note->id,
            'code' => $note->code,
            'category' => $note->category,
            'status' => $note->status,
            'title_en' => $note->title_en,
            'title_fr' => $note->title_fr,
            'title_es' => $note->title_es,
            'is_archived' => $note->status === AiBusinessKnowledgeNote::STATUS_ARCHIVED,
            'action' => $lifecycleAction,
            'updated_at' => $note->updated_at?->toIso8601String(),
        ];

        TransactionAfterCommit::run(null, function () use ($actor, $note, $eventAction, $payload): void {
            try {
                broadcast(new ModelChanged(
                    'AiBusinessKnowledgeNote',
                    $eventAction,
                    (int) $note->id,
                    (string) $actor->name,
                    $payload,
                    (int) $actor->id,
                    BusinessKnowledgePermissionGuard::PERM_VIEW
                ))->toOthers();
            } catch (Throwable $e) {
                Log::warning('[AiBusinessKnowledgeController] Note broadcast failed: ' . $e->getMessage());
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRuleSnackbar(
        string $action,
        AiBusinessRule $rule,
        ?AiBusinessRuleVersion $version,
        User $actor
    ): array {
        return [
            'show' => true,
            'model' => 'AiBusinessRule',
            'action' => $action,
            'rule_id' => $rule->id,
            'code' => $rule->code,
            'version_number' => $version?->version_number ?? $rule->latest_version_number,
            'status' => $version?->status ?? ($rule->is_archived ? 'archived' : 'draft'),
            'name_en' => $version?->name_en,
            'name_fr' => $version?->name_fr,
            'name_es' => $version?->name_es,
            'actor_name' => $actor->name,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildNoteSnackbar(
        string $action,
        AiBusinessKnowledgeNote $note,
        User $actor
    ): array {
        return [
            'show' => true,
            'model' => 'AiBusinessKnowledgeNote',
            'action' => $action,
            'note_id' => $note->id,
            'code' => $note->code,
            'status' => $note->status,
            'title_en' => $note->title_en,
            'title_fr' => $note->title_fr,
            'title_es' => $note->title_es,
            'actor_name' => $actor->name,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    private function forbiddenResponse(string $message): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'success' => false,
            'code' => 'permission_denied',
            'message' => $message,
        ], 403);
    }
}
