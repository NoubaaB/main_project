<?php

namespace App\Services\Ai\Tools;

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiToolCall;
use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSourceRegistry;
use App\Services\Ai\ErpSchemaInspector;
use Carbon\Carbon;
use Throwable;

/**
 * Deterministic server-side calculation tool for approved Business Knowledge rules.
 *
 * Accepts ONLY `rule_code`/`rule_id`, optional `version_number`, and validated runtime `filters`.
 * Enforces `ai.business_knowledge.use` and all-or-nothing per-source RBAC (zero Super Admin bypass),
 * resolves historical/current versions by effective period, and never exposes raw SQL or DB internals.
 */
class CalculateBusinessRuleTool implements AiToolInterface
{
    private const ID_FILTERS = [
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
        private BusinessKnowledgeCalculatorService $calculator,
        private BusinessKnowledgePermissionGuard $guard
    ) {}

    public function name(): string
    {
        return 'calculate_business_rule';
    }

    public function description(): string
    {
        return 'Execute an approved Business Knowledge calculation rule deterministically on the server using `rule_code` or `rule_id`, optional `version_number`, and validated `filters` (`date_from`, `date_to`, entity IDs). Always call `search_business_knowledge` first to find the approved rule code and allowed filters.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'rule_code' => [
                    'type' => 'string',
                    'pattern' => '^[A-Za-z0-9_-]{1,80}$',
                    'description' => 'Unique code of the approved business rule (e.g. PRODUCTION_HGT_YIELD).',
                ],
                'rule_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Numeric ID of the approved business rule (alternative to rule_code).',
                ],
                'version_number' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Optional explicit approved version number (must still be applicable to the requested period).',
                ],
                'filters' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'description' => 'Validated runtime filters permitted by the rule (date_from, date_to, and optional entity IDs).',
                    'properties' => [
                        'date_from' => [
                            'type' => 'string',
                            'description' => 'Inclusive period start date (YYYY-MM-DD).',
                        ],
                        'date_to' => [
                            'type' => 'string',
                            'description' => 'Inclusive period end date (YYYY-MM-DD).',
                        ],
                        'fish_type_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'guano_type_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'fish_process_type_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'supplier_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'client_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'warehouse_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'production_category_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'charge_category_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                        'shipping_category_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                    ],
                ],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return [BusinessKnowledgePermissionGuard::PERM_USE];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $ruleCode = null;
        if (array_key_exists('rule_code', $arguments) && $arguments['rule_code'] !== null && $arguments['rule_code'] !== '') {
            if (!is_string($arguments['rule_code'])) {
                $errors[] = 'rule_code must be a string.';
            } else {
                $trimmedCode = trim($arguments['rule_code']);
                if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/', $trimmedCode)) {
                    $errors[] = 'rule_code must match /^[A-Za-z0-9_-]{1,80}$/.';
                } else {
                    $ruleCode = $trimmedCode;
                }
            }
        }

        $ruleId = null;
        if (array_key_exists('rule_id', $arguments) && $arguments['rule_id'] !== null && $arguments['rule_id'] !== '') {
            $parsedId = $this->parsePositiveInt($arguments['rule_id']);
            if ($parsedId === null) {
                $errors[] = 'rule_id must be a positive integer (>= 1).';
            } else {
                $ruleId = $parsedId;
            }
        }

        if ($ruleCode === null && $ruleId === null) {
            $errors[] = 'At least one of rule_code or rule_id is required.';
        }

        $versionNumber = null;
        if (array_key_exists('version_number', $arguments) && $arguments['version_number'] !== null && $arguments['version_number'] !== '') {
            $parsedVersion = $this->parsePositiveInt($arguments['version_number']);
            if ($parsedVersion === null) {
                $errors[] = 'version_number must be a positive integer (>= 1).';
            } else {
                $versionNumber = $parsedVersion;
            }
        }

        $validatedFilters = [];
        if (array_key_exists('filters', $arguments) && $arguments['filters'] !== null) {
            if (!is_array($arguments['filters'])) {
                $errors[] = 'filters must be an object/associative array.';
            } else {
                foreach ($arguments['filters'] as $rawKey => $rawVal) {
                    if (!is_string($rawKey) || trim($rawKey) === '') {
                        $errors[] = 'All filter keys must be non-empty strings.';
                        continue;
                    }

                    $key = trim($rawKey);
                    if (!in_array($key, BusinessKnowledgeSourceRegistry::ALLOWED_RUNTIME_FILTERS, true)) {
                        $errors[] = "Unsupported filter key '{$key}'.";
                        continue;
                    }

                    if ($rawVal === null || $rawVal === '') {
                        continue;
                    }

                    if ($key === 'date_from' || $key === 'date_to') {
                        $parsedDate = $this->parseStrictDate($rawVal, $key, $errors);
                        if ($parsedDate !== null) {
                            $validatedFilters[$key] = $parsedDate;
                        }
                        continue;
                    }

                    if (in_array($key, self::ID_FILTERS, true)) {
                        $parsedInt = $this->parsePositiveInt($rawVal);
                        if ($parsedInt === null) {
                            $errors[] = "filters.{$key} must be a positive integer (>= 1).";
                        } else {
                            $validatedFilters[$key] = $parsedInt;
                        }
                    }
                }

                if (
                    isset($validatedFilters['date_from'], $validatedFilters['date_to'])
                    && $validatedFilters['date_from'] > $validatedFilters['date_to']
                ) {
                    $errors[] = 'filters.date_from cannot be after filters.date_to.';
                }
            }
        }

        return [
            'valid' => empty($errors),
            'arguments' => [
                'rule_code' => $ruleCode,
                'rule_id' => $ruleId,
                'version_number' => $versionNumber,
                'filters' => $validatedFilters,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $freshUser = $this->guard->resolveFreshActiveUser($user) ?? $user;

        $ruleId = isset($validatedArguments['rule_id']) ? (int) $validatedArguments['rule_id'] : null;
        $ruleCode = isset($validatedArguments['rule_code']) ? (string) $validatedArguments['rule_code'] : null;
        $versionNumber = isset($validatedArguments['version_number']) ? (int) $validatedArguments['version_number'] : null;
        $filters = is_array($validatedArguments['filters'] ?? null) ? $validatedArguments['filters'] : [];
        $agentRunId = isset($context['agent_run_id']) && is_string($context['agent_run_id'])
            ? $context['agent_run_id']
            : null;

        if ($agentRunId !== null && $agentRunId !== '') {
            $hasSuccessfulSearch = AiToolCall::query()
                ->where('agent_run_id', $agentRunId)
                ->where('tool_name', 'search_business_knowledge')
                ->where('status', AiToolCall::STATUS_SUCCESS)
                ->exists();

            if (!$hasSuccessfulSearch) {
                return [
                    'ok' => false,
                    'tool_kind' => 'business_knowledge_calculation',
                    'search_first_required' => true,
                    'error' => 'Search-first policy: search_business_knowledge must succeed in this agent run before calculate_business_rule can be invoked.',
                ];
            }
        }

        $result = $this->calculator->calculateRule(
            user: $freshUser,
            ruleId: $ruleId,
            ruleCode: $ruleCode,
            filters: $filters,
            requestedVersionNumber: $versionNumber,
            options: [
                'channel' => AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL,
                'agent_run_id' => $agentRunId,
            ]
        );

        if (!empty($result['permission_denied'])) {
            $sourceAccess = is_array($result['source_access'] ?? null) ? $result['source_access'] : [];
            $missingSources = array_values(array_map(
                'strval',
                is_array($result['missing_sources'] ?? null)
                    ? $result['missing_sources']
                    : ($sourceAccess['missing_sources'] ?? [])
            ));
            $missingPermissions = array_values(array_map(
                'strval',
                is_array($result['missing_permissions'] ?? null)
                    ? $result['missing_permissions']
                    : ($sourceAccess['missing_permissions'] ?? [])
            ));

            return [
                'ok' => false,
                'tool_kind' => 'business_knowledge_calculation',
                'permission_denied' => true,
                'denied_tables' => $missingSources,
                'missing_permissions' => $missingPermissions,
                'error' => $this->scrubMessage((string) ($result['error'] ?? 'Permission denied.')),
            ];
        }

        $isClarification = !empty($result['clarification_required'])
            || !empty($result['period_version_conflict'])
            || ($result['status'] ?? null) === 'conflict';

        if ($isClarification) {
            $reason = !empty($result['period_version_conflict'])
                ? 'period_version_conflict'
                : (string) ($result['reason'] ?? 'clarification_required');

            return [
                'ok' => false,
                'tool_kind' => 'business_knowledge_calculation',
                'clarification_required' => true,
                'reason' => $reason,
                'conflicting_versions' => is_array($result['conflicting_versions'] ?? null)
                    ? $result['conflicting_versions']
                    : [],
                'error' => $this->scrubMessage((string) ($result['error'] ?? 'Clarification required.')),
            ];
        }

        $warnings = array_values(array_map(
            fn (mixed $w): string => $this->scrubMessage((string) $w),
            is_array($result['warnings'] ?? null) ? $result['warnings'] : []
        ));

        $error = isset($result['error']) && is_string($result['error']) && trim($result['error']) !== ''
            ? $this->scrubMessage($result['error'])
            : null;

        return [
            'ok' => (bool) ($result['ok'] ?? false),
            'status' => (string) ($result['status'] ?? 'error'),
            'tool_kind' => 'business_knowledge_calculation',
            'rule_id' => $result['rule_id'] ?? $ruleId,
            'rule_code' => $result['rule_code'] ?? $ruleCode,
            'version_number' => $result['version_number'] ?? $versionNumber,
            'immutable_hash' => $result['immutable_hash'] ?? null,
            'names' => is_array($result['names'] ?? null) ? $result['names'] : [],
            'formula_human' => is_array($result['formula_human'] ?? null) ? $result['formula_human'] : [],
            'unit' => $result['unit'] ?? null,
            'precision' => $result['precision'] ?? null,
            'rounding_mode' => $result['rounding_mode'] ?? null,
            'period_start' => $result['period_start'] ?? null,
            'period_end' => $result['period_end'] ?? null,
            'applied_filters' => is_array($result['applied_filters'] ?? null) ? $result['applied_filters'] : [],
            'inputs' => is_array($result['inputs'] ?? null) ? $result['inputs'] : [],
            'warnings' => $warnings,
            'value' => $result['value'] ?? null,
            'executed_at' => $result['executed_at'] ?? now()->toIso8601String(),
            'error' => $error,
        ];
    }

    private function parsePositiveInt(mixed $raw): ?int
    {
        if (is_bool($raw) || is_float($raw) || is_array($raw) || is_object($raw)) {
            return null;
        }
        if (is_int($raw)) {
            return $raw >= 1 ? $raw : null;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || !ctype_digit($trimmed)) {
                return null;
            }
            $val = (int) $trimmed;
            return $val >= 1 ? $val : null;
        }

        return null;
    }

    private function parseStrictDate(mixed $raw, string $field, array &$errors): ?string
    {
        if (!is_string($raw)) {
            $errors[] = "filters.{$field} must be a valid YYYY-MM-DD date string.";
            return null;
        }

        $trimmed = trim($raw);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            $errors[] = "filters.{$field} must match YYYY-MM-DD format.";
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $trimmed);
            if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
                $errors[] = "filters.{$field} is not a valid calendar date.";
                return null;
            }
            return $trimmed;
        } catch (Throwable) {
            $errors[] = "filters.{$field} is not a valid calendar date.";
            return null;
        }
    }

    private function scrubMessage(string $message): string
    {
        $clean = ErpSchemaInspector::scrubDatabaseError(trim($message), true);

        return $clean !== '' ? $clean : 'Operation could not be completed.';
    }
}
