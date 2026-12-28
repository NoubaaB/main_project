<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleVersion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Authoritative server-side Business Knowledge calculation orchestrator.
 *
 * Execution pipeline:
 * 1. Enforce explicit `ai.business_knowledge.use` (or `.test` for preview) via fresh DB role (zero Admin bypass).
 * 2. Resolve rule & period-applicable approved version (`BusinessKnowledgeSearchService::resolveVersionForCalculation`),
 *    refusing draft/pending/rejected/archived/expired versions and period boundary conflicts.
 * 3. Enforce all-or-nothing per-source RBAC (`BusinessKnowledgePermissionGuard::canAccessRuleSources`, zero Admin bypass).
 * 4. Strictly validate runtime filters against `$version->allowed_filters` and `ALLOWED_RUNTIME_FILTERS`.
 * 5. Validate AST (`RuleAstValidator`) and double-count invariant (`BusinessKnowledgeDomainAggregator`).
 * 6. Aggregate each variable independently and evaluate AST (`SafeFormulaEvaluator`).
 * 7. Record full reproducibility metadata in `ai_business_knowledge_usage_logs` (zero restricted values).
 */
class BusinessKnowledgeCalculatorService
{
    private const RUNTIME_ID_FILTERS = [
        'fish_type_id',
        'guano_type_id',
        'fish_process_type_id',
        'supplier_id',
        'client_id',
        'warehouse_id',
        'production_category_id',
        'charge_category_id',
        'shipping_category_id',
    ];

    public function __construct(
        private readonly BusinessKnowledgePermissionGuard $guard,
        private readonly BusinessKnowledgeSourceRegistry $sourceRegistry,
        private readonly BusinessKnowledgeSearchService $searchService,
        private readonly RuleAstValidator $astValidator,
        private readonly BusinessKnowledgeDomainAggregator $aggregator,
        private readonly SafeFormulaEvaluator $evaluator,
        private readonly BusinessKnowledgeAuditService $auditService
    ) {}

    /**
     * Execute an approved, period-applicable Business Rule on real ERP data.
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function calculateRule(
        User $user,
        ?int $ruleId = null,
        ?string $ruleCode = null,
        array $filters = [],
        ?int $requestedVersionNumber = null,
        array $options = []
    ): array {
        $startedAt = microtime(true);
        $channel = $this->resolveChannel($options['channel'] ?? AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL);
        $agentRunId = isset($options['agent_run_id']) && is_string($options['agent_run_id'])
            ? $options['agent_run_id']
            : null;
        $allowOpenPeriod = ($options['allow_open_period'] ?? false) === true;

        // 1. Enforce explicit ai.business_knowledge.use (zero Admin bypass)
        try {
            $freshUser = $this->guard->assertPermission(
                $user,
                BusinessKnowledgePermissionGuard::PERM_USE,
                'Forbidden: explicit ai.business_knowledge.use permission is required.'
            );
        } catch (AuthorizationException $e) {
            $this->auditService->logCalculation(
                user: $user,
                rule: null,
                version: null,
                periodStart: null,
                periodEnd: null,
                filters: [],
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                resultValue: null,
                resultUnit: null,
                deniedReason: $e->getMessage(),
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                'status' => 'permission_denied',
                'permission_denied' => true,
                'error' => $e->getMessage(),
            ];
        }

        // 2. Resolve rule by rule_id or LOWER(code) = ?
        $cleanCode = $ruleCode !== null ? trim($ruleCode) : '';
        if (($ruleId === null || $ruleId <= 0) && $cleanCode === '') {
            $msg = 'Either rule_id or rule_code is required for calculation.';
            $this->auditService->logCalculation(
                user: $freshUser,
                rule: null,
                version: null,
                periodStart: null,
                periodEnd: null,
                filters: [],
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                resultValue: null,
                resultUnit: null,
                deniedReason: $msg,
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                'status' => 'validation_error',
                'error' => $msg,
            ];
        }

        $ruleQuery = AiBusinessRule::query()->with('activeVersion');
        if ($ruleId !== null && $ruleId > 0) {
            $ruleQuery->where('id', $ruleId);
            if ($cleanCode !== '') {
                $ruleQuery->whereRaw('LOWER(code) = ?', [mb_strtolower($cleanCode, 'UTF-8')]);
            }
        } else {
            $ruleQuery->whereRaw('LOWER(code) = ?', [mb_strtolower($cleanCode, 'UTF-8')]);
        }

        /** @var AiBusinessRule|null $rule */
        $rule = $ruleQuery->first();
        if ($rule === null || $rule->is_archived) {
            $msg = $rule === null
                ? 'Business rule not found.'
                : "Business rule '{$rule->code}' is archived and cannot be executed.";

            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: null,
                periodStart: null,
                periodEnd: null,
                filters: [],
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_NOT_FOUND,
                resultValue: null,
                resultUnit: null,
                deniedReason: $msg,
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_NOT_FOUND,
                'status' => 'not_found',
                'error' => $msg,
            ];
        }

        // 3. Parse period inputs & Owner Decision #1 clarification check
        $periodInfo = $this->extractPeriodFromInputs($filters, $options);
        if (!$periodInfo['ok']) {
            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: null,
                periodStart: null,
                periodEnd: null,
                filters: [],
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                resultValue: null,
                resultUnit: null,
                deniedReason: $periodInfo['error'],
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                'status' => 'validation_error',
                'rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'error' => $periodInfo['error'],
            ];
        }

        $periodStart = $periodInfo['period_start'];
        $periodEnd = $periodInfo['period_end'];
        $hasPeriodInput = $periodInfo['has_period'];

        if (!$hasPeriodInput && !$allowOpenPeriod) {
            $inspectVersion = $this->findInspectableApprovedVersion($rule, $requestedVersionNumber);
            if ($inspectVersion !== null && $this->versionAcceptsPeriodFilters($inspectVersion)) {
                $clarificationMsg = 'Please specify a calculation period (date_from and date_to).';
                $this->auditService->logCalculation(
                    user: $freshUser,
                    rule: $rule,
                    version: $inspectVersion,
                    periodStart: null,
                    periodEnd: null,
                    filters: [],
                    outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                    resultValue: null,
                    resultUnit: $inspectVersion->unit,
                    deniedReason: 'clarification_required: missing calculation period',
                    channel: $channel,
                    agentRunId: $agentRunId,
                    durationMs: $this->elapsedMs($startedAt)
                );

                return [
                    'ok' => false,
                    'outcome' => 'clarification_required',
                    'status' => 'clarification_required',
                    'clarification_required' => true,
                    'rule_id' => $rule->id,
                    'rule_code' => $rule->code,
                    'error' => $clarificationMsg,
                ];
            }
        }

        // 4. Resolve period-applicable approved version (Correction A)
        $resolution = $this->searchService->resolveVersionForCalculation(
            $rule,
            $periodStart,
            $periodEnd,
            $requestedVersionNumber
        );

        if (!($resolution['ok'] ?? false) || !isset($resolution['version']) || !$resolution['version'] instanceof AiBusinessRuleVersion) {
            $resOutcome = match ($resolution['outcome'] ?? 'validation_error') {
                'conflict' => AiBusinessKnowledgeUsageLog::OUTCOME_CONFLICT,
                'not_found' => AiBusinessKnowledgeUsageLog::OUTCOME_NOT_FOUND,
                default => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
            };
            $errMsg = (string) ($resolution['error'] ?? 'Unable to resolve an approved rule version.');

            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: null,
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                filters: [],
                outcome: $resOutcome,
                resultValue: null,
                resultUnit: null,
                deniedReason: $errMsg,
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => $resOutcome,
                'status' => $resOutcome,
                'period_version_conflict' => (bool) ($resolution['period_version_conflict'] ?? false),
                'conflicting_versions' => $resolution['conflicting_versions'] ?? [],
                'reason' => $resolution['reason'] ?? null,
                'rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'error' => $errMsg,
            ];
        }

        /** @var AiBusinessRuleVersion $version */
        $version = $resolution['version'];
        $resolvedStart = $resolution['period_start'] ?? $periodStart;
        $resolvedEnd = $resolution['period_end'] ?? $periodEnd;

        if (!$hasPeriodInput && !$allowOpenPeriod && $this->versionAcceptsPeriodFilters($version)) {
            $clarificationMsg = 'Please specify a calculation period (date_from and date_to).';
            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: $version,
                periodStart: null,
                periodEnd: null,
                filters: [],
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                resultValue: null,
                resultUnit: $version->unit,
                deniedReason: 'clarification_required: missing calculation period',
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => 'clarification_required',
                'status' => 'clarification_required',
                'clarification_required' => true,
                'rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'error' => $clarificationMsg,
            ];
        }

        // 5. Enforce all-or-nothing per-source RBAC (zero Admin bypass)
        $sourceAccess = $this->guard->canAccessRuleSources($freshUser, $version, $this->sourceRegistry);
        if (!$sourceAccess['allowed']) {
            $missingDesc = !empty($sourceAccess['missing_permissions'])
                ? implode(', ', $sourceAccess['missing_permissions'])
                : implode(', ', $sourceAccess['missing_sources']);
            $deniedReason = 'Missing source permission(s): ' . $missingDesc;

            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: $version,
                periodStart: $hasPeriodInput ? $resolvedStart : null,
                periodEnd: $hasPeriodInput ? $resolvedEnd : null,
                filters: [],
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                resultValue: null,
                resultUnit: $version->unit,
                deniedReason: $deniedReason,
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                'status' => 'permission_denied',
                'permission_denied' => true,
                'source_access' => $sourceAccess,
                'rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'error' => 'Forbidden: explicit permission is required for every referenced data source.',
            ];
        }

        // 6. Validate runtime filters strictly against version.allowed_filters & ALLOWED_RUNTIME_FILTERS
        $filterValidation = $this->validateRuntimeFilters($version, $filters, false);
        if (!$filterValidation['ok']) {
            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: $version,
                periodStart: $hasPeriodInput ? $resolvedStart : null,
                periodEnd: $hasPeriodInput ? $resolvedEnd : null,
                filters: [],
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                resultValue: null,
                resultUnit: $version->unit,
                deniedReason: $filterValidation['error'],
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                'status' => 'validation_error',
                'rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'error' => $filterValidation['error'],
            ];
        }

        $validatedFilters = $filterValidation['filters'];
        $auditPeriodStart = $validatedFilters['date_from'] ?? ($hasPeriodInput ? $resolvedStart : null);
        $auditPeriodEnd = $validatedFilters['date_to'] ?? ($hasPeriodInput ? $resolvedEnd : null);

        // 7. Validate AST & double-count invariant
        $validationCheck = $this->validateVersionForExecution($version);
        if (!$validationCheck['ok']) {
            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: $version,
                periodStart: $auditPeriodStart,
                periodEnd: $auditPeriodEnd,
                filters: $validatedFilters,
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                resultValue: null,
                resultUnit: $version->unit,
                deniedReason: $validationCheck['error'],
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                'status' => 'validation_error',
                'rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'error' => $validationCheck['error'],
            ];
        }

        // 8. Aggregate variables independently & evaluate AST
        $aggResult = $this->aggregator->aggregateVersionVariables($version, $validatedFilters);
        if (!$aggResult['ok']) {
            $aggOutcome = match ($aggResult['status']) {
                'validation_error', 'missing_input' => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                default => AiBusinessKnowledgeUsageLog::OUTCOME_ERROR,
            };

            $this->auditService->logCalculation(
                user: $freshUser,
                rule: $rule,
                version: $version,
                periodStart: $auditPeriodStart,
                periodEnd: $auditPeriodEnd,
                filters: $validatedFilters,
                outcome: $aggOutcome,
                resultValue: null,
                resultUnit: $version->unit,
                deniedReason: $aggResult['error'],
                channel: $channel,
                agentRunId: $agentRunId,
                durationMs: $this->elapsedMs($startedAt)
            );

            return [
                'ok' => false,
                'outcome' => $aggOutcome,
                'status' => $aggResult['status'],
                'rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'immutable_hash' => $version->immutable_hash,
                'inputs' => $aggResult['values'],
                'variable_details' => $aggResult['details'],
                'warnings' => $aggResult['warnings'],
                'period_start' => $auditPeriodStart,
                'period_end' => $auditPeriodEnd,
                'applied_filters' => $validatedFilters,
                'error' => $aggResult['error'],
            ];
        }

        $eval = $this->evaluator->evaluate($version, $aggResult['values'], [
            'warnings' => $aggResult['warnings'],
        ]);

        $auditOutcome = $this->mapEvaluationStatusToAuditOutcome($eval['status'], $eval['error']);
        $durationMs = $this->elapsedMs($startedAt);

        $this->auditService->logCalculation(
            user: $freshUser,
            rule: $rule,
            version: $version,
            periodStart: $auditPeriodStart,
            periodEnd: $auditPeriodEnd,
            filters: $validatedFilters,
            outcome: $auditOutcome,
            resultValue: $eval['value'],
            resultUnit: $eval['unit'],
            deniedReason: $eval['ok'] ? null : $eval['error'],
            channel: $channel,
            agentRunId: $agentRunId,
            durationMs: $durationMs
        );

        return [
            'ok' => $eval['ok'],
            'outcome' => $auditOutcome,
            'status' => $eval['status'],
            'rule_id' => $rule->id,
            'rule_code' => $rule->code,
            'version_id' => $version->id,
            'version_number' => $version->version_number,
            'immutable_hash' => $version->immutable_hash,
            'names' => [
                'fr' => $version->name_fr,
                'en' => $version->name_en,
                'es' => $version->name_es,
                'ar' => $version->name_ar,
            ],
            'formula_human' => [
                'fr' => $version->formula_human_fr,
                'en' => $version->formula_human_en,
                'es' => $version->formula_human_es,
            ],
            'value' => $eval['value'],
            'raw_value' => $eval['raw_value'],
            'unit' => $eval['unit'],
            'precision' => $eval['precision'],
            'rounding_mode' => $eval['rounding_mode'],
            'inputs' => $eval['inputs'],
            'variable_details' => $aggResult['details'],
            'warnings' => $eval['warnings'],
            'period_start' => $auditPeriodStart,
            'period_end' => $auditPeriodEnd,
            'applied_filters' => $validatedFilters,
            'executed_at' => now()->toIso8601String(),
            'duration_ms' => $durationMs,
            'error' => $eval['error'],
        ];
    }

    /**
     * Preview a rule version (draft, pending, rejected, active, or superseded) against real ERP data
     * for a sample period, enforcing `ai.business_knowledge.test` and all per-source permissions.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function previewVersion(User $user, AiBusinessRuleVersion $version, array $filters = []): array
    {
        $startedAt = microtime(true);

        // 1. Enforce explicit ai.business_knowledge.test (zero Admin bypass)
        try {
            $freshUser = $this->guard->assertPermission(
                $user,
                BusinessKnowledgePermissionGuard::PERM_TEST,
                'Forbidden: explicit ai.business_knowledge.test permission is required.'
            );
        } catch (AuthorizationException $e) {
            $this->auditService->logTest(
                user: $user,
                version: $version,
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                resultValue: null,
                deniedReason: $e->getMessage(),
                durationMs: $this->elapsedMs($startedAt),
                channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
                filters: []
            );

            return [
                'ok' => false,
                'status' => 'permission_denied',
                'permission_denied' => true,
                'value' => null,
                'raw_value' => null,
                'unit' => (string) ($version->unit ?: '%'),
                'precision' => (int) ($version->precision ?? 2),
                'rounding_mode' => (string) ($version->rounding_mode ?: AiBusinessRuleVersion::ROUND_HALF_UP),
                'inputs' => [],
                'variable_details' => [],
                'warnings' => [],
                'applied_filters' => [],
                'error' => $e->getMessage(),
            ];
        }

        // 2. Enforce all-or-nothing per-source RBAC (zero Admin bypass)
        $sourceAccess = $this->guard->canAccessRuleSources($freshUser, $version, $this->sourceRegistry);
        if (!$sourceAccess['allowed']) {
            $missingDesc = !empty($sourceAccess['missing_permissions'])
                ? implode(', ', $sourceAccess['missing_permissions'])
                : implode(', ', $sourceAccess['missing_sources']);

            $this->auditService->logTest(
                user: $freshUser,
                version: $version,
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_DENIED,
                resultValue: null,
                deniedReason: 'Missing source permission(s): ' . $missingDesc,
                durationMs: $this->elapsedMs($startedAt),
                channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
                filters: []
            );

            return [
                'ok' => false,
                'status' => 'permission_denied',
                'permission_denied' => true,
                'source_access' => $sourceAccess,
                'value' => null,
                'raw_value' => null,
                'unit' => (string) ($version->unit ?: '%'),
                'precision' => (int) ($version->precision ?? 2),
                'rounding_mode' => (string) ($version->rounding_mode ?: AiBusinessRuleVersion::ROUND_HALF_UP),
                'inputs' => [],
                'variable_details' => [],
                'warnings' => [],
                'applied_filters' => [],
                'error' => 'Forbidden: explicit permission is required for every referenced data source.',
            ];
        }

        // 3. Validate filters strictly against allowed_filters & ALLOWED_RUNTIME_FILTERS
        $filterValidation = $this->validateRuntimeFilters($version, $filters, true);
        if (!$filterValidation['ok']) {
            $this->auditService->logTest(
                user: $freshUser,
                version: $version,
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                resultValue: null,
                deniedReason: $filterValidation['error'],
                durationMs: $this->elapsedMs($startedAt),
                channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
                filters: []
            );

            return [
                'ok' => false,
                'status' => 'validation_error',
                'value' => null,
                'raw_value' => null,
                'unit' => (string) ($version->unit ?: '%'),
                'precision' => (int) ($version->precision ?? 2),
                'rounding_mode' => (string) ($version->rounding_mode ?: AiBusinessRuleVersion::ROUND_HALF_UP),
                'inputs' => [],
                'variable_details' => [],
                'warnings' => [],
                'applied_filters' => [],
                'error' => $filterValidation['error'],
            ];
        }

        $validatedFilters = $filterValidation['filters'];

        // 4. Validate AST & double-count invariant
        $validationCheck = $this->validateVersionForExecution($version);
        if (!$validationCheck['ok']) {
            $this->auditService->logTest(
                user: $freshUser,
                version: $version,
                outcome: AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                resultValue: null,
                deniedReason: $validationCheck['error'],
                durationMs: $this->elapsedMs($startedAt),
                channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
                filters: $validatedFilters
            );

            return [
                'ok' => false,
                'status' => 'validation_error',
                'value' => null,
                'raw_value' => null,
                'unit' => (string) ($version->unit ?: '%'),
                'precision' => (int) ($version->precision ?? 2),
                'rounding_mode' => (string) ($version->rounding_mode ?: AiBusinessRuleVersion::ROUND_HALF_UP),
                'inputs' => [],
                'variable_details' => [],
                'warnings' => [],
                'applied_filters' => $validatedFilters,
                'error' => $validationCheck['error'],
            ];
        }

        // 5. Aggregate independently & evaluate AST
        $aggResult = $this->aggregator->aggregateVersionVariables($version, $validatedFilters);
        if (!$aggResult['ok']) {
            $aggOutcome = match ($aggResult['status']) {
                'validation_error', 'missing_input' => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
                default => AiBusinessKnowledgeUsageLog::OUTCOME_ERROR,
            };

            $this->auditService->logTest(
                user: $freshUser,
                version: $version,
                outcome: $aggOutcome,
                resultValue: null,
                deniedReason: $aggResult['error'],
                durationMs: $this->elapsedMs($startedAt),
                channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
                filters: $validatedFilters
            );

            return [
                'ok' => false,
                'status' => $aggResult['status'],
                'value' => null,
                'raw_value' => null,
                'unit' => (string) ($version->unit ?: '%'),
                'precision' => (int) ($version->precision ?? 2),
                'rounding_mode' => (string) ($version->rounding_mode ?: AiBusinessRuleVersion::ROUND_HALF_UP),
                'inputs' => $aggResult['values'],
                'variable_details' => $aggResult['details'],
                'warnings' => $aggResult['warnings'],
                'applied_filters' => $validatedFilters,
                'error' => $aggResult['error'],
            ];
        }

        $eval = $this->evaluator->evaluate($version, $aggResult['values'], [
            'warnings' => $aggResult['warnings'],
        ]);

        $auditOutcome = $this->mapEvaluationStatusToAuditOutcome($eval['status'], $eval['error']);
        $this->auditService->logTest(
            user: $freshUser,
            version: $version,
            outcome: $auditOutcome,
            resultValue: $eval['value'],
            deniedReason: $eval['ok'] ? null : $eval['error'],
            durationMs: $this->elapsedMs($startedAt),
            channel: AiBusinessKnowledgeUsageLog::CHANNEL_UI_PREVIEW,
            filters: $validatedFilters
        );

        return [
            'ok' => $eval['ok'],
            'status' => $eval['status'],
            'value' => $eval['value'],
            'raw_value' => $eval['raw_value'],
            'unit' => $eval['unit'],
            'precision' => $eval['precision'],
            'rounding_mode' => $eval['rounding_mode'],
            'inputs' => $eval['inputs'],
            'variable_details' => $aggResult['details'],
            'warnings' => $eval['warnings'],
            'applied_filters' => $validatedFilters,
            'error' => $eval['error'],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $options
     * @return array{ok: bool, has_period: bool, period_start: ?string, period_end: ?string, error?: string}
     */
    private function extractPeriodFromInputs(array $filters, array $options): array
    {
        $rawFrom = $filters['date_from'] ?? $options['date_from'] ?? null;
        $rawTo = $filters['date_to'] ?? $options['date_to'] ?? null;
        $rawAsOf = $filters['as_of_date'] ?? $options['as_of_date'] ?? null;

        $from = $this->parseDateValue($rawFrom, 'date_from');
        if ($from === false) {
            return ['ok' => false, 'has_period' => false, 'period_start' => null, 'period_end' => null, 'error' => 'date_from must be a valid YYYY-MM-DD date.'];
        }

        $to = $this->parseDateValue($rawTo, 'date_to');
        if ($to === false) {
            return ['ok' => false, 'has_period' => false, 'period_start' => null, 'period_end' => null, 'error' => 'date_to must be a valid YYYY-MM-DD date.'];
        }

        $asOf = $this->parseDateValue($rawAsOf, 'as_of_date');
        if ($asOf === false) {
            return ['ok' => false, 'has_period' => false, 'period_start' => null, 'period_end' => null, 'error' => 'as_of_date must be a valid YYYY-MM-DD date.'];
        }

        if ($from === null && $to === null && $asOf === null) {
            return ['ok' => true, 'has_period' => false, 'period_start' => null, 'period_end' => null];
        }

        if ($from !== null || $to !== null) {
            $start = $from ?? $to;
            $end = $to ?? $from;
        } else {
            $start = $asOf;
            $end = $asOf;
        }

        if ($start !== null && $end !== null && $start > $end) {
            return ['ok' => false, 'has_period' => true, 'period_start' => null, 'period_end' => null, 'error' => 'date_from cannot be after date_to.'];
        }

        return [
            'ok' => true,
            'has_period' => true,
            'period_start' => $start,
            'period_end' => $end,
        ];
    }

    private function parseDateValue(mixed $raw, string $field): string|false|null
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) && !is_numeric($raw)) {
            return false;
        }
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }

        try {
            return Carbon::parse($trimmed)->toDateString();
        } catch (Throwable) {
            return false;
        }
    }

    private function findInspectableApprovedVersion(AiBusinessRule $rule, ?int $requestedVersionNumber): ?AiBusinessRuleVersion
    {
        if ($requestedVersionNumber !== null) {
            return AiBusinessRuleVersion::query()
                ->where('rule_id', $rule->id)
                ->where('version_number', $requestedVersionNumber)
                ->executable()
                ->first();
        }

        if ($rule->activeVersion !== null && $rule->activeVersion->isExecutable()) {
            return $rule->activeVersion;
        }

        return AiBusinessRuleVersion::query()
            ->where('rule_id', $rule->id)
            ->executable()
            ->orderByDesc('version_number')
            ->first();
    }

    private function versionAcceptsPeriodFilters(AiBusinessRuleVersion $version): bool
    {
        $allowed = is_array($version->allowed_filters) ? $version->allowed_filters : [];

        return in_array('date_from', $allowed, true) || in_array('date_to', $allowed, true);
    }

    /**
     * Validate runtime filters strictly against `$version->allowed_filters` and
     * `BusinessKnowledgeSourceRegistry::ALLOWED_RUNTIME_FILTERS`.
     *
     * @param array<string, mixed> $filters
     * @return array{ok: bool, filters: array<string, mixed>, error?: string}
     */
    private function validateRuntimeFilters(
        AiBusinessRuleVersion $version,
        array $filters,
        bool $allowPreviewDates
    ): array {
        $versionAllowed = is_array($version->allowed_filters) ? $version->allowed_filters : [];
        $registryAllowed = $this->sourceRegistry->allowedRuntimeFilters();
        $dateFiltersAllowed = in_array('date_from', $versionAllowed, true) || in_array('date_to', $versionAllowed, true);

        $normalized = [];

        foreach ($filters as $rawKey => $rawVal) {
            if (!is_string($rawKey) || trim($rawKey) === '') {
                return ['ok' => false, 'filters' => [], 'error' => 'Runtime filter keys must be non-empty strings.'];
            }

            $key = trim($rawKey);

            // Allow `as_of_date` as a period specifier only when date filters are allowed
            if ($key === 'as_of_date') {
                if (!$dateFiltersAllowed && !$allowPreviewDates) {
                    return ['ok' => false, 'filters' => [], 'error' => "Filter 'as_of_date' is not permitted for this rule version."];
                }
                if ($rawVal === null || $rawVal === '') {
                    continue;
                }
                $parsed = $this->parseDateValue($rawVal, 'as_of_date');
                if ($parsed === false) {
                    return ['ok' => false, 'filters' => [], 'error' => 'as_of_date must be a valid YYYY-MM-DD date.'];
                }
                if (!isset($filters['date_from']) && !isset($filters['date_to']) && $parsed !== null) {
                    $normalized['date_from'] = $parsed;
                    $normalized['date_to'] = $parsed;
                }
                continue;
            }

            if (!in_array($key, $registryAllowed, true)) {
                return ['ok' => false, 'filters' => [], 'error' => "Runtime filter '{$key}' is not registered."];
            }

            $isPreviewDate = $allowPreviewDates && in_array($key, ['date_from', 'date_to'], true);
            if (!$isPreviewDate && !in_array($key, $versionAllowed, true)) {
                return ['ok' => false, 'filters' => [], 'error' => "Filter '{$key}' is not allowed on rule version v{$version->version_number}."];
            }

            if ($rawVal === null || $rawVal === '') {
                continue;
            }

            if (in_array($key, ['date_from', 'date_to'], true)) {
                $parsedDate = $this->parseDateValue($rawVal, $key);
                if ($parsedDate === false) {
                    return ['ok' => false, 'filters' => [], 'error' => "{$key} must be a valid YYYY-MM-DD date."];
                }
                if ($parsedDate !== null) {
                    $normalized[$key] = $parsedDate;
                }
                continue;
            }

            if (in_array($key, self::RUNTIME_ID_FILTERS, true)) {
                if (is_bool($rawVal) || (!is_int($rawVal) && !(is_string($rawVal) && ctype_digit(trim($rawVal))))) {
                    return ['ok' => false, 'filters' => [], 'error' => "Filter '{$key}' must be a positive integer ID."];
                }
                $intVal = (int) $rawVal;
                if ($intVal <= 0) {
                    return ['ok' => false, 'filters' => [], 'error' => "Filter '{$key}' must be a positive integer ID."];
                }
                $normalized[$key] = $intVal;
                continue;
            }
        }

        if (isset($normalized['date_from']) && !isset($normalized['date_to'])) {
            $normalized['date_to'] = $normalized['date_from'];
        } elseif (isset($normalized['date_to']) && !isset($normalized['date_from'])) {
            $normalized['date_from'] = $normalized['date_to'];
        }

        if (isset($normalized['date_from'], $normalized['date_to']) && $normalized['date_from'] > $normalized['date_to']) {
            return ['ok' => false, 'filters' => [], 'error' => 'date_from cannot be after date_to.'];
        }

        // Verify non-date runtime filters apply to at least one variable source in this rule
        $variables = is_array($version->variables) ? $version->variables : [];
        foreach ($normalized as $k => $v) {
            if (in_array($k, ['date_from', 'date_to'], true)) {
                continue;
            }

            $supportedByAny = false;
            foreach ($variables as $var) {
                $src = is_array($var) ? trim((string) ($var['source_key'] ?? '')) : '';
                if ($src !== '' && $this->sourceRegistry->isFilterFieldAllowed($src, $k)) {
                    $supportedByAny = true;
                    break;
                }
            }

            if (!$supportedByAny) {
                return [
                    'ok' => false,
                    'filters' => [],
                    'error' => "Runtime filter '{$k}' is not supported by any data source in this rule version.",
                ];
            }
        }

        return [
            'ok' => true,
            'filters' => $normalized,
        ];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    private function validateVersionForExecution(AiBusinessRuleVersion $version): array
    {
        $astResult = $this->astValidator->validate([
            'formula_ast' => $version->formula_ast,
            'variables' => $version->variables,
            'allowed_filters' => $version->allowed_filters ?? [],
            'unit' => $version->unit,
            'precision' => $version->precision,
            'rounding_mode' => $version->rounding_mode,
            'zero_denominator_policy' => $version->zero_denominator_policy,
            'null_policy' => $version->null_policy,
        ]);

        if (!$astResult['valid']) {
            $firstErrors = [];
            foreach ($astResult['errors'] as $msgs) {
                foreach ($msgs as $m) {
                    $firstErrors[] = $m;
                }
            }

            return [
                'ok' => false,
                'error' => !empty($firstErrors) ? implode(' ', $firstErrors) : 'Rule AST validation failed.',
            ];
        }

        $doubleCountResult = $this->aggregator->validateNoDoubleCounting($version);
        if (!$doubleCountResult['valid']) {
            return [
                'ok' => false,
                'error' => implode(' ', $doubleCountResult['errors']),
            ];
        }

        return ['ok' => true];
    }

    private function mapEvaluationStatusToAuditOutcome(string $evalStatus, ?string $evalError = null): string
    {
        return match ($evalStatus) {
            'ok' => AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS,
            'cannot_calculate' => AiBusinessKnowledgeUsageLog::OUTCOME_ZERO_DENOMINATOR,
            'null' => ($evalError !== null && str_contains(strtolower($evalError), 'zero'))
                ? AiBusinessKnowledgeUsageLog::OUTCOME_ZERO_DENOMINATOR
                : AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
            'missing_input' => AiBusinessKnowledgeUsageLog::OUTCOME_VALIDATION_ERROR,
            default => AiBusinessKnowledgeUsageLog::OUTCOME_ERROR,
        };
    }

    private function resolveChannel(mixed $rawChannel): string
    {
        $channel = is_string($rawChannel) ? trim($rawChannel) : '';

        return in_array($channel, AiBusinessKnowledgeUsageLog::CHANNELS, true)
            ? $channel
            : AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL;
    }

    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }
}
