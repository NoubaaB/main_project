<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessRuleVersion;
use Illuminate\Validation\ValidationException;

/**
 * Validates restricted Business Knowledge rule formulas, variable bindings,
 * runtime allowed_filters, and numerical calculation policies.
 *
 * Rejects any raw SQL, PHP/JS code expressions, unknown AST nodes, unknown
 * operators, or unregistered sources/fields.
 */
class RuleAstValidator
{
    public const MAX_AST_DEPTH = 12;
    public const MAX_AST_NODES = 64;

    public const ALLOWED_NODE_TYPES = [
        'constant',
        'variable',
        'binary',
        'percentage',
        'if',
        'round',
    ];

    public const ALLOWED_BINARY_OPS = [
        'ADD',
        'SUB',
        'MUL',
        'DIV',
    ];

    public const ALLOWED_COMPARATORS = [
        'EQ',
        'NEQ',
        'GT',
        'GTE',
        'LT',
        'LTE',
    ];

    public const ALLOWED_UNITS = [
        '%',
        'kg',
        'MAD',
        'count',
        'ratio',
        'days',
        'boxes',
    ];

    public const STRICT_BOOLEAN_FILTER_FIELDS = [
        'production_has_hgt_fish',
        'production_only_hgt_fish',
        'production_linked_to_eligible_hgt_charge',
        'linked_to_hgt_production',
        'linked_to_pure_hgt_production',
    ];

    private const DISALLOWED_AST_KEYS = [
        'sql',
        'raw',
        'raw_sql',
        'query',
        'expression',
        'expr',
        'formula',
        'code',
        'script',
        'eval',
        'php',
        'js',
        'function',
        'callback',
    ];

    private const INJECTION_PATTERN = '/(\b(?:SELECT|INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|UNION|EXEC|EXECUTE)\b|;|--|\/\*|\*\/|<\?php|\beval\s*\(|\bfunction\s*\(|=>)/i';

    public function __construct(
        private readonly BusinessKnowledgeSourceRegistry $registry
    ) {}

    /**
     * Validate payload and throw ValidationException if any rule structure or policy fails.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> Normalized fields ready for persistence
     * @throws ValidationException
     */
    public function validateOrFail(array $payload): array
    {
        $result = $this->validate($payload);
        if (!$result['valid']) {
            throw ValidationException::withMessages($result['errors']);
        }

        return $result['normalized'];
    }

    /**
     * Validate rule AST, variables, allowed_filters, and calculation policies without throwing.
     *
     * @param array<string, mixed> $payload
     * @return array{valid: bool, errors: array<string, array<int, string>>, normalized: array<string, mixed>}
     */
    public function validate(array $payload): array
    {
        $errors = [];

        $unit = trim((string) ($payload['unit'] ?? '%'));
        if (!in_array($unit, self::ALLOWED_UNITS, true)) {
            $errors['unit'][] = "Unsupported unit '{$unit}'. Allowed units: " . implode(', ', self::ALLOWED_UNITS) . '.';
        }

        $precisionRaw = $payload['precision'] ?? 2;
        if (!is_numeric($precisionRaw) || (int) $precisionRaw != $precisionRaw) {
            $errors['precision'][] = 'Precision must be an integer between 0 and 6.';
            $precision = 2;
        } else {
            $precision = (int) $precisionRaw;
            if ($precision < 0 || $precision > 6) {
                $errors['precision'][] = 'Precision must be between 0 and 6.';
            }
        }

        $roundingMode = trim((string) ($payload['rounding_mode'] ?? AiBusinessRuleVersion::ROUND_HALF_UP));
        if (!in_array($roundingMode, AiBusinessRuleVersion::ROUNDING_MODES, true)) {
            $errors['rounding_mode'][] = "Unsupported rounding_mode '{$roundingMode}'.";
        }

        $zeroDenomPolicy = trim((string) (
            $payload['zero_denominator_policy'] ?? AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE
        ));
        if (!in_array($zeroDenomPolicy, AiBusinessRuleVersion::ZERO_DENOMINATOR_POLICIES, true)) {
            $errors['zero_denominator_policy'][] = "Unsupported zero_denominator_policy '{$zeroDenomPolicy}'.";
        }

        $nullPolicy = trim((string) ($payload['null_policy'] ?? AiBusinessRuleVersion::NULL_EXPLICIT_WARNING));
        if (!in_array($nullPolicy, AiBusinessRuleVersion::NULL_POLICIES, true)) {
            $errors['null_policy'][] = "Unsupported null_policy '{$nullPolicy}'.";
        }

        // Validate allowed_filters
        $allowedFiltersRaw = $payload['allowed_filters'] ?? [];
        $normalizedAllowedFilters = [];
        if (!is_array($allowedFiltersRaw)) {
            $errors['allowed_filters'][] = 'allowed_filters must be an array of whitelisted filter names.';
        } else {
            foreach ($allowedFiltersRaw as $idx => $filterKey) {
                if (!is_string($filterKey) || trim($filterKey) === '') {
                    $errors['allowed_filters'][] = "allowed_filters[{$idx}] must be a non-empty string.";
                    continue;
                }
                $cleanFilterKey = trim($filterKey);
                if (!in_array($cleanFilterKey, $this->registry->allowedRuntimeFilters(), true)) {
                    $errors['allowed_filters'][] = "Runtime filter '{$cleanFilterKey}' is not registered.";
                    continue;
                }
                $normalizedAllowedFilters[] = $cleanFilterKey;
            }
            $normalizedAllowedFilters = array_values(array_unique($normalizedAllowedFilters));
        }

        // Validate variables[]
        $variablesRaw = $payload['variables'] ?? null;
        $normalizedVariables = [];
        $declaredVariableNames = [];

        if (!is_array($variablesRaw) || empty($variablesRaw)) {
            $errors['variables'][] = 'At least one whitelisted variable definition is required.';
        } else {
            foreach (array_values($variablesRaw) as $idx => $var) {
                if (!is_array($var)) {
                    $errors['variables'][] = "variables[{$idx}] must be an object.";
                    continue;
                }

                $varName = trim((string) ($var['name'] ?? ''));
                if ($varName === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $varName)) {
                    $errors['variables'][] = "variables[{$idx}].name '{$varName}' must be lowercase snake_case (max 64 chars).";
                    continue;
                }

                if (in_array($varName, $declaredVariableNames, true)) {
                    $errors['variables'][] = "Duplicate variable name '{$varName}'.";
                    continue;
                }

                $sourceKey = trim((string) ($var['source_key'] ?? ''));
                if ($sourceKey === '' || !$this->registry->hasSource($sourceKey)) {
                    $errors['variables'][] = "variables[{$idx}] ('{$varName}') references unregistered source_key '{$sourceKey}'.";
                    continue;
                }

                $aggregate = strtoupper(trim((string) ($var['aggregate'] ?? '')));
                if (!$this->registry->isAggregateAllowed($sourceKey, $aggregate)) {
                    $errors['variables'][] = "variables[{$idx}] ('{$varName}') uses disallowed aggregate '{$aggregate}' for source '{$sourceKey}'.";
                    continue;
                }

                $field = trim((string) ($var['field'] ?? ''));
                if ($field === '' || !$this->registry->isFieldAllowedForAggregate($sourceKey, $field, $aggregate)) {
                    $errors['variables'][] = "variables[{$idx}] ('{$varName}') field '{$field}' is not allowed for aggregate '{$aggregate}' on source '{$sourceKey}'.";
                    continue;
                }

                $filters = $var['filters'] ?? [];
                $normalizedFilters = [];
                if (!is_array($filters)) {
                    $errors['variables'][] = "variables[{$idx}].filters must be an array.";
                } else {
                    foreach (array_values($filters) as $fIdx => $filter) {
                        if (!is_array($filter)) {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] must be an object.";
                            continue;
                        }

                        $filterField = trim((string) ($filter['field'] ?? ''));
                        $filterOp = trim((string) ($filter['op'] ?? ''));

                        if ($filterField === '' || !$this->registry->isFilterFieldAllowed($sourceKey, $filterField)) {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] field '{$filterField}' is not registered for source '{$sourceKey}'.";
                            continue;
                        }

                        if ($filterOp === '' || !$this->registry->isFilterOperatorAllowed($filterOp)) {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] operator '{$filterOp}' is not allowed.";
                            continue;
                        }

                        $isStrictBoolField = in_array($filterField, self::STRICT_BOOLEAN_FILTER_FIELDS, true);
                        if ($isStrictBoolField && !in_array($filterOp, [BusinessKnowledgeSourceRegistry::OP_EQ, BusinessKnowledgeSourceRegistry::OP_NEQ], true)) {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] field '{$filterField}' only supports '=' or '!=' operators.";
                            continue;
                        }

                        $hasValueKey = array_key_exists('value', $filter);
                        $filterValue = $filter['value'] ?? null;

                        if (in_array($filterOp, [BusinessKnowledgeSourceRegistry::OP_IS_NULL, BusinessKnowledgeSourceRegistry::OP_IS_NOT_NULL], true)) {
                            $normalizedFilters[] = [
                                'field' => $filterField,
                                'op' => $filterOp,
                                'value' => null,
                            ];
                            continue;
                        }

                        if (!$hasValueKey || $filterValue === null || $filterValue === '') {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] requires a non-empty value for operator '{$filterOp}'.";
                            continue;
                        }

                        if (in_array($filterOp, [BusinessKnowledgeSourceRegistry::OP_IN, BusinessKnowledgeSourceRegistry::OP_NOT_IN], true)) {
                            if (!is_array($filterValue) || empty($filterValue)) {
                                $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] operator '{$filterOp}' requires a non-empty array value.";
                                continue;
                            }
                            $cleanList = [];
                            foreach ($filterValue as $item) {
                                if (!is_scalar($item)) {
                                    $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] array values must be scalar.";
                                    continue 2;
                                }
                                if (is_string($item) && $this->containsInjectionAttempt($item)) {
                                    $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] value contains disallowed expression syntax.";
                                    continue 2;
                                }
                                $cleanList[] = $item;
                            }
                            $normalizedFilters[] = [
                                'field' => $filterField,
                                'op' => $filterOp,
                                'value' => array_values($cleanList),
                            ];
                            continue;
                        }

                        if (!is_scalar($filterValue)) {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] value must be scalar.";
                            continue;
                        }

                        if (is_string($filterValue) && $this->containsInjectionAttempt($filterValue)) {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] value contains disallowed expression syntax.";
                            continue;
                        }

                        if ($isStrictBoolField && !$this->isStrictBooleanValue($filterValue)) {
                            $errors['variables'][] = "variables[{$idx}].filters[{$fIdx}] field '{$filterField}' requires a strict boolean value (true/false/1/0).";
                            continue;
                        }

                        $normalizedFilters[] = [
                            'field' => $filterField,
                            'op' => $filterOp,
                            'value' => $filterValue,
                        ];
                    }
                }

                $declaredVariableNames[] = $varName;

                $cleanVar = [
                    'name' => $varName,
                    'source_key' => $sourceKey,
                    'aggregate' => $aggregate,
                    'field' => $field,
                    'filters' => $normalizedFilters,
                ];

                foreach (['label_en', 'label_fr', 'label_es', 'label_ar'] as $labelKey) {
                    if (isset($var[$labelKey]) && is_string($var[$labelKey])) {
                        $labelVal = trim($var[$labelKey]);
                        if ($this->containsInjectionAttempt($labelVal)) {
                            $errors['variables'][] = "variables[{$idx}].{$labelKey} contains disallowed expression syntax.";
                        } else {
                            $cleanVar[$labelKey] = $labelVal;
                        }
                    }
                }

                $normalizedVariables[] = $cleanVar;
            }
        }

        // Validate formula_ast
        $ast = $payload['formula_ast'] ?? null;
        $nodeCount = 0;
        if (!is_array($ast) || empty($ast)) {
            $errors['formula_ast'][] = 'formula_ast must be a non-empty restricted AST object.';
        } else {
            $this->validateAstNode($ast, 1, $nodeCount, $declaredVariableNames, $errors, 'formula_ast');
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'normalized' => [
                'formula_ast' => is_array($ast) ? $ast : [],
                'variables' => $normalizedVariables,
                'allowed_filters' => $normalizedAllowedFilters,
                'unit' => $unit,
                'precision' => $precision,
                'rounding_mode' => $roundingMode,
                'zero_denominator_policy' => $zeroDenomPolicy,
                'null_policy' => $nullPolicy,
            ],
        ];
    }

    /**
     * Recursively validate an AST node against strict type, depth, node-count, and key whitelists.
     *
     * @param array<string, mixed> $node
     * @param array<int, string> $declaredVariables
     * @param array<string, array<int, string>> $errors
     */
    private function validateAstNode(
        mixed $node,
        int $depth,
        int &$nodeCount,
        array $declaredVariables,
        array &$errors,
        string $path
    ): void {
        if (!is_array($node)) {
            $errors['formula_ast'][] = "{$path} must be an AST node object (raw strings/expressions are forbidden).";
            return;
        }

        if ($depth > self::MAX_AST_DEPTH) {
            $errors['formula_ast'][] = "{$path} exceeds maximum AST depth of " . self::MAX_AST_DEPTH . '.';
            return;
        }

        $nodeCount++;
        if ($nodeCount > self::MAX_AST_NODES) {
            $errors['formula_ast'][] = "formula_ast exceeds maximum AST node limit of " . self::MAX_AST_NODES . '.';
            return;
        }

        foreach (array_keys($node) as $key) {
            if (in_array(strtolower((string) $key), self::DISALLOWED_AST_KEYS, true)) {
                $errors['formula_ast'][] = "{$path} contains forbidden expression key '{$key}'.";
                return;
            }
        }

        $type = $node['type'] ?? null;
        if (!is_string($type) || !in_array($type, self::ALLOWED_NODE_TYPES, true)) {
            $typeLabel = is_scalar($type) ? (string) $type : get_debug_type($type);
            $errors['formula_ast'][] = "{$path}.type '{$typeLabel}' is not an allowed AST node type.";
            return;
        }

        $allowedKeysByType = [
            'constant' => ['type', 'value'],
            'variable' => ['type', 'name'],
            'binary' => ['type', 'op', 'left', 'right'],
            'percentage' => ['type', 'numerator', 'denominator'],
            'if' => ['type', 'condition', 'then', 'else'],
            'round' => ['type', 'value', 'precision', 'mode'],
        ];

        $unexpectedKeys = array_diff(array_keys($node), $allowedKeysByType[$type]);
        if (!empty($unexpectedKeys)) {
            $errors['formula_ast'][] = "{$path} ({$type}) has unexpected keys: " . implode(', ', $unexpectedKeys) . '.';
            return;
        }

        switch ($type) {
            case 'constant':
                $val = $node['value'] ?? null;
                if ((!is_int($val) && !is_float($val)) || (is_float($val) && !is_finite($val))) {
                    $errors['formula_ast'][] = "{$path}.value must be a finite numeric constant.";
                }
                break;

            case 'variable':
                $name = $node['name'] ?? null;
                if (!is_string($name) || trim($name) === '') {
                    $errors['formula_ast'][] = "{$path}.name must be a non-empty variable name.";
                    break;
                }
                if ($this->containsInjectionAttempt($name)) {
                    $errors['formula_ast'][] = "{$path}.name contains disallowed syntax.";
                    break;
                }
                if (!in_array($name, $declaredVariables, true)) {
                    $errors['formula_ast'][] = "{$path}.name '{$name}' is not declared in variables[].";
                }
                break;

            case 'binary':
                $op = $node['op'] ?? null;
                if (!is_string($op) || !in_array($op, self::ALLOWED_BINARY_OPS, true)) {
                    $opLabel = is_scalar($op) ? (string) $op : get_debug_type($op);
                    $errors['formula_ast'][] = "{$path}.op '{$opLabel}' is not an allowed binary operator.";
                }
                $this->validateAstNode($node['left'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.left");
                $this->validateAstNode($node['right'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.right");
                break;

            case 'percentage':
                $this->validateAstNode($node['numerator'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.numerator");
                $this->validateAstNode($node['denominator'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.denominator");
                break;

            case 'if':
                $cond = $node['condition'] ?? null;
                if (!is_array($cond)) {
                    $errors['formula_ast'][] = "{$path}.condition must be a comparison object.";
                } else {
                    $unexpectedCondKeys = array_diff(array_keys($cond), ['left', 'op', 'right']);
                    if (!empty($unexpectedCondKeys)) {
                        $errors['formula_ast'][] = "{$path}.condition has unexpected keys: " . implode(', ', $unexpectedCondKeys) . '.';
                    }
                    $compOp = $cond['op'] ?? null;
                    if (!is_string($compOp) || !in_array($compOp, self::ALLOWED_COMPARATORS, true)) {
                        $compLabel = is_scalar($compOp) ? (string) $compOp : get_debug_type($compOp);
                        $errors['formula_ast'][] = "{$path}.condition.op '{$compLabel}' is not an allowed comparator.";
                    }
                    $this->validateAstNode($cond['left'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.condition.left");
                    $this->validateAstNode($cond['right'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.condition.right");
                }
                $this->validateAstNode($node['then'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.then");
                $this->validateAstNode($node['else'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.else");
                break;

            case 'round':
                $this->validateAstNode($node['value'] ?? null, $depth + 1, $nodeCount, $declaredVariables, $errors, "{$path}.value");
                if (array_key_exists('precision', $node)) {
                    $p = $node['precision'];
                    if (!is_int($p) || $p < 0 || $p > 6) {
                        $errors['formula_ast'][] = "{$path}.precision must be an integer between 0 and 6.";
                    }
                }
                if (array_key_exists('mode', $node)) {
                    $m = $node['mode'];
                    if (!is_string($m) || !in_array($m, AiBusinessRuleVersion::ROUNDING_MODES, true)) {
                        $errors['formula_ast'][] = "{$path}.mode is not a valid rounding mode.";
                    }
                }
                break;
        }
    }

    private function isStrictBooleanValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return true;
        }

        if (is_int($value)) {
            return $value === 0 || $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', 'false', '1', '0'], true);
        }

        return false;
    }

    private function containsInjectionAttempt(string $value): bool
    {
        return (bool) preg_match(self::INJECTION_PATTERN, $value);
    }
}
