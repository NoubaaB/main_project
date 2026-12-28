<?php

namespace App\Services\Ai\Tools;

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRuleVersion;
use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeAuditService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSearchService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSourceRegistry;
use App\Services\Ai\ErpSchemaInspector;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Mandatory search-first read-only AI tool for the Business Knowledge & Rules Center.
 *
 * Searches ONLY approved, non-archived, period-applicable rule versions and active
 * non-executable knowledge notes across EN, FR, ES, Arabic, and Darija aliases.
 * Enforces explicit `ai.business_knowledge.use` or `ai.business_knowledge.view`
 * with zero Super Admin bypass and never leaks raw AST internals or DB table names.
 */
class SearchBusinessKnowledgeTool implements AiToolInterface
{
    public const MAX_QUERY_LENGTH = 300;

    public function __construct(
        private BusinessKnowledgeSearchService $searchService,
        private BusinessKnowledgePermissionGuard $guard,
        private BusinessKnowledgeSourceRegistry $registry,
        private BusinessKnowledgeAuditService $auditService
    ) {}

    public function name(): string
    {
        return 'search_business_knowledge';
    }

    public function description(): string
    {
        return 'Search approved company calculation rules, formulas, KPIs, and business procedures/terminology across English, French, Spanish, Arabic, and Darija keywords/aliases. MUST be called FIRST before calculating any company KPI, yield, ratio, or quoting official business definitions.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'maxLength' => self::MAX_QUERY_LENGTH,
                    'description' => 'Keywords, rule name, code, or aliases in EN, FR, ES, Arabic, or Darija (max 300 chars).',
                ],
                'category' => [
                    'type' => 'string',
                    'description' => 'Optional rule or note category filter (e.g. production_yield, costing, stock, invoicing, quality, general, procedure, terminology, policy, faq).',
                ],
                'scope' => [
                    'type' => 'string',
                    'description' => 'Optional rule scope filter (e.g. company, production, charges, warehouse).',
                ],
                'as_of_date' => [
                    'type' => 'string',
                    'description' => 'Optional target effective date (YYYY-MM-DD) for historical or point-in-time rule lookup.',
                ],
                'period_start' => [
                    'type' => 'string',
                    'description' => 'Optional calculation period start date (YYYY-MM-DD).',
                ],
                'period_end' => [
                    'type' => 'string',
                    'description' => 'Optional calculation period end date (YYYY-MM-DD).',
                ],
                'include_notes' => [
                    'type' => 'boolean',
                    'description' => 'Whether to include matching active non-executable knowledge notes (default true).',
                ],
            ],
            'required' => ['query'],
        ];
    }

    public function requiredPermissions(): array
    {
        return [
            BusinessKnowledgePermissionGuard::PERM_USE,
            BusinessKnowledgePermissionGuard::PERM_VIEW,
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 15;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $rawQuery = $arguments['query'] ?? null;
        if (!is_string($rawQuery)) {
            $errors[] = 'query is required and must be a non-empty string.';
            $query = '';
        } else {
            $query = trim($rawQuery);
            if ($query === '') {
                $errors[] = 'query cannot be empty.';
            } elseif (mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH) {
                $errors[] = 'query cannot exceed ' . self::MAX_QUERY_LENGTH . ' characters.';
            }
        }

        $category = null;
        if (array_key_exists('category', $arguments) && $arguments['category'] !== null) {
            if (!is_string($arguments['category'])) {
                $errors[] = 'category must be a string.';
            } else {
                $trimmed = trim($arguments['category']);
                if ($trimmed !== '') {
                    if (mb_strlen($trimmed, 'UTF-8') > 64) {
                        $errors[] = 'category cannot exceed 64 characters.';
                    } else {
                        $category = $trimmed;
                    }
                }
            }
        }

        $scope = null;
        if (array_key_exists('scope', $arguments) && $arguments['scope'] !== null) {
            if (!is_string($arguments['scope'])) {
                $errors[] = 'scope must be a string.';
            } else {
                $trimmed = trim($arguments['scope']);
                if ($trimmed !== '') {
                    if (mb_strlen($trimmed, 'UTF-8') > 64) {
                        $errors[] = 'scope cannot exceed 64 characters.';
                    } else {
                        $scope = $trimmed;
                    }
                }
            }
        }

        $asOfDate = $this->parseStrictDate($arguments['as_of_date'] ?? null, 'as_of_date', $errors);
        $periodStart = $this->parseStrictDate($arguments['period_start'] ?? null, 'period_start', $errors);
        $periodEnd = $this->parseStrictDate($arguments['period_end'] ?? null, 'period_end', $errors);

        if ($periodStart !== null && $periodEnd !== null && $periodStart > $periodEnd) {
            $errors[] = 'period_start cannot be after period_end.';
        }

        $includeNotes = true;
        if (array_key_exists('include_notes', $arguments) && $arguments['include_notes'] !== null) {
            if (!is_bool($arguments['include_notes'])) {
                $errors[] = 'include_notes must be a boolean.';
            } else {
                $includeNotes = $arguments['include_notes'];
            }
        }

        return [
            'valid' => empty($errors),
            'arguments' => [
                'query' => $query,
                'category' => $category,
                'scope' => $scope,
                'as_of_date' => $asOfDate,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'include_notes' => $includeNotes,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $startedAt = microtime(true);
        $agentRunId = isset($context['agent_run_id']) && is_string($context['agent_run_id'])
            ? $context['agent_run_id']
            : null;

        $query = (string) ($validatedArguments['query'] ?? '');
        $category = $validatedArguments['category'] ?? null;
        $scope = $validatedArguments['scope'] ?? null;
        $asOfDate = $validatedArguments['as_of_date'] ?? null;
        $periodStart = $validatedArguments['period_start'] ?? null;
        $periodEnd = $validatedArguments['period_end'] ?? null;
        $includeNotes = (bool) ($validatedArguments['include_notes'] ?? true);

        $auditFilters = array_filter([
            'category' => $category,
            'scope' => $scope,
            'as_of_date' => $asOfDate,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'include_notes' => $includeNotes,
        ], static fn (mixed $v): bool => $v !== null);

        try {
            $freshUser = $this->guard->assertPermission(
                $user,
                [BusinessKnowledgePermissionGuard::PERM_USE, BusinessKnowledgePermissionGuard::PERM_VIEW],
                'Forbidden: explicit ai.business_knowledge.use or ai.business_knowledge.view permission is required.'
            );
        } catch (AuthorizationException $e) {
            $this->auditService->logSearch(
                user: $user,
                queryText: $query,
                filters: $auditFilters,
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                durationMs: $this->elapsedMs($startedAt),
                channel: AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL,
                agentRunId: $agentRunId,
                deniedReason: $e->getMessage()
            );

            return [
                'ok' => false,
                'tool_kind' => 'business_knowledge_search',
                'permission_denied' => true,
                'error' => ErpSchemaInspector::scrubDatabaseError($e->getMessage(), true),
            ];
        }

        $result = $this->searchService->search(
            query: $query,
            category: $category,
            scope: $scope,
            asOfDate: $asOfDate,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            includeNotes: $includeNotes,
            user: $freshUser
        );

        $versionIds = [];
        foreach (($result['rules'] ?? []) as $r) {
            if (!empty($r['version_id'])) {
                $versionIds[] = (int) $r['version_id'];
            }
        }
        $versionsById = !empty($versionIds)
            ? AiBusinessRuleVersion::query()->whereIn('id', array_values(array_unique($versionIds)))->get()->keyBy('id')
            : collect();

        $sanitizedRules = array_values(array_map(
            fn (array $r): array => $this->sanitizeRuleEntry($r, $freshUser, $versionsById),
            $result['rules'] ?? []
        ));

        $sanitizedConflicts = array_values(array_map(
            fn (array $r): array => $this->sanitizeRuleEntry($r, $freshUser, $versionsById),
            $result['conflicting_rules'] ?? []
        ));

        $sanitizedSelected = is_array($result['selected_rule'] ?? null)
            ? $this->sanitizeRuleEntry($result['selected_rule'], $freshUser, $versionsById)
            : null;

        $sanitizedNotes = array_values(array_map(
            static fn (array $n): array => [
                'note_id' => $n['note_id'] ?? null,
                'code' => $n['code'] ?? null,
                'category' => $n['category'] ?? null,
                'linked_rule_id' => $n['linked_rule_id'] ?? null,
                'titles' => $n['titles'] ?? [],
                'contents' => $n['contents'] ?? [],
                'score' => $n['score'] ?? null,
            ],
            $result['notes'] ?? []
        ));

        $methodologyDefined = (bool) ($result['methodology_defined'] ?? false);
        $conflictDetected = (bool) ($result['conflict_detected'] ?? false);
        $periodVersionConflict = (bool) ($sanitizedSelected['period_version_conflict'] ?? false);
        $clarificationRequired = $conflictDetected || $periodVersionConflict;

        $guidance = $this->resolveGuidance(
            $methodologyDefined,
            $conflictDetected,
            $periodVersionConflict,
            $sanitizedSelected
        );

        $auditOutcome = AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS;
        if ($clarificationRequired) {
            $auditOutcome = AiBusinessKnowledgeUsageLog::OUTCOME_CONFLICT;
        } elseif (!$methodologyDefined && empty($sanitizedNotes)) {
            $auditOutcome = AiBusinessKnowledgeUsageLog::OUTCOME_NOT_FOUND;
        }

        $this->auditService->logSearch(
            user: $freshUser,
            queryText: $query,
            filters: $auditFilters,
            outcome: $auditOutcome,
            durationMs: $this->elapsedMs($startedAt),
            channel: AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL,
            agentRunId: $agentRunId
        );

        return [
            'ok' => true,
            'tool_kind' => 'business_knowledge_search',
            'period_start' => $result['period_start'] ?? null,
            'period_end' => $result['period_end'] ?? null,
            'methodology_defined' => $methodologyDefined,
            'conflict_detected' => $conflictDetected,
            'clarification_required' => $clarificationRequired,
            'selected_rule' => $sanitizedSelected,
            'conflicting_rules' => $sanitizedConflicts,
            'rules' => $sanitizedRules,
            'notes' => $sanitizedNotes,
            'guidance' => $guidance,
            'row_count' => count($sanitizedRules) + count($sanitizedNotes),
        ];
    }

    /**
     * @param \Illuminate\Support\Collection<int, AiBusinessRuleVersion> $versionsById
     * @param array<string, mixed> $ruleEntry
     * @return array<string, mixed>
     */
    private function sanitizeRuleEntry(array $ruleEntry, User $freshUser, $versionsById): array
    {
        $versionId = isset($ruleEntry['version_id']) ? (int) $ruleEntry['version_id'] : 0;
        /** @var AiBusinessRuleVersion|null $version */
        $version = $versionId > 0 ? $versionsById->get($versionId) : null;

        $missingSourcePermissions = [];
        $userAuthorizedToCalculate = (bool) ($ruleEntry['user_authorized_to_calculate'] ?? false);

        if ($version !== null) {
            $hasUse = $this->guard->hasExplicitPermission($freshUser, BusinessKnowledgePermissionGuard::PERM_USE);
            $sourceAccess = $this->guard->canAccessRuleSources($freshUser, $version, $this->registry);
            $missingSourcePermissions = array_values($sourceAccess['missing_permissions'] ?? []);
            $userAuthorizedToCalculate = $hasUse && ($sourceAccess['allowed'] ?? false);
        }

        return [
            'rule_id' => $ruleEntry['rule_id'] ?? null,
            'code' => $ruleEntry['code'] ?? null,
            'category' => $ruleEntry['category'] ?? null,
            'scope' => $ruleEntry['scope'] ?? null,
            'rule_type' => $ruleEntry['rule_type'] ?? null,
            'version_id' => $ruleEntry['version_id'] ?? null,
            'version_number' => $ruleEntry['version_number'] ?? null,
            'status' => $ruleEntry['status'] ?? null,
            'immutable_hash' => $ruleEntry['immutable_hash'] ?? null,
            'effective_from' => $ruleEntry['effective_from'] ?? null,
            'effective_to' => $ruleEntry['effective_to'] ?? null,
            'names' => $ruleEntry['names'] ?? [],
            'formula_human' => $ruleEntry['formula_human'] ?? [],
            'unit' => $ruleEntry['unit'] ?? null,
            'precision' => $ruleEntry['precision'] ?? null,
            'rounding_mode' => $ruleEntry['rounding_mode'] ?? null,
            'allowed_filters' => $ruleEntry['allowed_filters'] ?? [],
            'user_authorized_to_calculate' => $userAuthorizedToCalculate,
            'missing_source_permissions' => $missingSourcePermissions,
            'period_version_conflict' => (bool) ($ruleEntry['period_version_conflict'] ?? false),
            'matched_via' => $ruleEntry['matched_via'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed>|null $selectedRule
     */
    private function resolveGuidance(
        bool $methodologyDefined,
        bool $conflictDetected,
        bool $periodVersionConflict,
        ?array $selectedRule
    ): string {
        if ($conflictDetected || $periodVersionConflict) {
            return 'ask_clarification_conflict';
        }

        if (!$methodologyDefined || $selectedRule === null) {
            return 'methodology_undefined_never_invent';
        }

        if (($selectedRule['user_authorized_to_calculate'] ?? false) !== true) {
            return 'missing_source_permissions';
        }

        return 'use_calculate_tool';
    }

    private function parseStrictDate(mixed $raw, string $field, array &$errors): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw)) {
            $errors[] = "{$field} must be a valid YYYY-MM-DD date string.";
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            $errors[] = "{$field} must match YYYY-MM-DD format.";
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $trimmed);
            if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
                $errors[] = "{$field} is not a valid calendar date.";
                return null;
            }
            return $trimmed;
        } catch (Throwable) {
            $errors[] = "{$field} is not a valid calendar date.";
            return null;
        }
    }

    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }
}
