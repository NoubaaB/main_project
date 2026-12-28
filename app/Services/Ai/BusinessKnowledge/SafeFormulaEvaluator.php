<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;

/**
 * Pure, deterministic server-side formula evaluator for validated Business Knowledge ASTs.
 *
 * Security invariants:
 * - Operates ONLY on restricted, validated AST node arrays and numeric/null variable maps.
 * - ZERO SQL, ZERO DB access inside `evaluate()`, ZERO `eval()`, ZERO dynamic code execution.
 * - Intermediate arithmetic remains unrounded until explicit `round` nodes or final rounding step.
 */
class SafeFormulaEvaluator
{
    public const FLOAT_TOLERANCE = 1e-9;
    public const ZERO_EPSILON = 1e-12;
    public const MAX_DEPTH = 12;

    /**
     * Evaluate a rule version's restricted AST against a map of variable values.
     *
     * @param array<string, mixed> $variableValues
     * @param array<string, mixed> $options
     * @return array{
     *     ok: bool,
     *     status: string,
     *     value: ?float,
     *     raw_value: ?float,
     *     unit: string,
     *     precision: int,
     *     rounding_mode: string,
     *     inputs: array<string, ?float>,
     *     warnings: array<int, string>,
     *     error: ?string
     * }
     */
    public function evaluate(AiBusinessRuleVersion $version, array $variableValues, array $options = []): array
    {
        $unit = (string) ($version->unit ?: '%');
        $precision = max(0, min(6, (int) ($version->precision ?? 2)));
        $roundingMode = in_array((string) $version->rounding_mode, AiBusinessRuleVersion::ROUNDING_MODES, true)
            ? (string) $version->rounding_mode
            : AiBusinessRuleVersion::ROUND_HALF_UP;
        $zeroDenomPolicy = in_array((string) $version->zero_denominator_policy, AiBusinessRuleVersion::ZERO_DENOMINATOR_POLICIES, true)
            ? (string) $version->zero_denominator_policy
            : AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE;
        $nullPolicy = in_array((string) $version->null_policy, AiBusinessRuleVersion::NULL_POLICIES, true)
            ? (string) $version->null_policy
            : AiBusinessRuleVersion::NULL_EXPLICIT_WARNING;

        $warnings = [];
        if (!empty($options['warnings']) && is_array($options['warnings'])) {
            foreach ($options['warnings'] as $warning) {
                if (is_string($warning) && trim($warning) !== '') {
                    $warnings[] = trim($warning);
                }
            }
        }

        $inputs = [];
        if (is_array($version->variables)) {
            foreach ($version->variables as $varDef) {
                if (!is_array($varDef)) {
                    continue;
                }
                $varName = trim((string) ($varDef['name'] ?? ''));
                if ($varName === '') {
                    continue;
                }
                if (array_key_exists($varName, $variableValues) && $variableValues[$varName] !== null && is_numeric($variableValues[$varName])) {
                    $inputs[$varName] = (float) $variableValues[$varName];
                } else {
                    $inputs[$varName] = null;
                }
            }
        }

        $ast = $version->formula_ast;
        if (!is_array($ast) || empty($ast)) {
            return $this->buildResult(
                ok: false,
                status: 'error',
                value: null,
                rawValue: null,
                unit: $unit,
                precision: $precision,
                roundingMode: $roundingMode,
                inputs: $inputs,
                warnings: $warnings,
                error: 'Rule version has an empty or invalid formula_ast.'
            );
        }

        $eval = $this->evalNode(
            node: $ast,
            variableValues: $variableValues,
            nullPolicy: $nullPolicy,
            zeroDenomPolicy: $zeroDenomPolicy,
            defaultPrecision: $precision,
            defaultRoundingMode: $roundingMode,
            inputs: $inputs,
            warnings: $warnings,
            depth: 1
        );

        $outcome = $eval['outcome'];
        if ($outcome !== 'value') {
            return $this->buildResult(
                ok: false,
                status: $outcome,
                value: null,
                rawValue: null,
                unit: $unit,
                precision: $precision,
                roundingMode: $roundingMode,
                inputs: $inputs,
                warnings: $warnings,
                error: $eval['error'] ?? null
            );
        }

        $rawValue = $eval['value'];
        if ($rawValue === null) {
            return $this->buildResult(
                ok: false,
                status: 'null',
                value: null,
                rawValue: null,
                unit: $unit,
                precision: $precision,
                roundingMode: $roundingMode,
                inputs: $inputs,
                warnings: $warnings,
                error: null
            );
        }

        $finalValue = $this->roundResult((float) $rawValue, $precision, $roundingMode);

        return $this->buildResult(
            ok: true,
            status: 'ok',
            value: $finalValue,
            rawValue: (float) $rawValue,
            unit: $unit,
            precision: $precision,
            roundingMode: $roundingMode,
            inputs: $inputs,
            warnings: $warnings,
            error: null
        );
    }

    /**
     * Evaluate all stored test fixtures on a rule version and record execution metadata
     * on `AiBusinessRuleTest` rows without mutating `AiBusinessRuleVersion`.
     *
     * @return array{
     *     results: array<int, array<string, mixed>>,
     *     summary: array{total: int, passed: int, failed: int, all_passed: bool}
     * }
     */
    public function runFixtures(AiBusinessRuleVersion $version): array
    {
        $tests = AiBusinessRuleTest::query()
            ->where('rule_version_id', $version->id)
            ->orderBy('id')
            ->get();

        $results = [];
        $passedCount = 0;
        $failedCount = 0;
        $now = now();

        foreach ($tests as $test) {
            $mockInputs = is_array($test->mock_inputs) ? $test->mock_inputs : [];
            $eval = $this->evaluate($version, $mockInputs);

            $expectedStatus = (string) ($test->expected_status ?: AiBusinessRuleTest::EXPECTED_STATUS_OK);
            $expectedValue = $test->expected_value !== null ? (float) $test->expected_value : null;
            $tolerance = max(0.0, (float) ($test->tolerance ?? 0.0001));

            if ($expectedStatus === AiBusinessRuleTest::EXPECTED_STATUS_OK) {
                $passed = $eval['status'] === 'ok'
                    && $eval['value'] !== null
                    && $expectedValue !== null
                    && abs($eval['value'] - $expectedValue) <= $tolerance;
            } else {
                $passed = $eval['status'] === $expectedStatus;
            }

            $test->update([
                'last_run_passed' => $passed,
                'last_run_actual' => $eval['value'],
                'last_run_status' => $eval['status'],
                'last_run_at' => $now,
            ]);

            if ($passed) {
                $passedCount++;
            } else {
                $failedCount++;
            }

            $results[] = [
                'test_id' => $test->id,
                'name' => $test->name,
                'description' => $test->description,
                'mock_inputs' => $mockInputs,
                'expected_status' => $expectedStatus,
                'expected_value' => $expectedValue,
                'tolerance' => $tolerance,
                'actual_status' => $eval['status'],
                'actual_value' => $eval['value'],
                'raw_value' => $eval['raw_value'],
                'passed' => $passed,
                'warnings' => $eval['warnings'],
                'error' => $eval['error'],
                'last_run_at' => $now->toIso8601String(),
            ];
        }

        $total = count($results);

        return [
            'results' => $results,
            'summary' => [
                'total' => $total,
                'passed' => $passedCount,
                'failed' => $failedCount,
                'all_passed' => $total > 0 && $failedCount === 0,
            ],
        ];
    }

    /**
     * Apply deterministic rounding mode ONLY at explicit round nodes or final output.
     */
    public function roundResult(float $val, int $precision, string $mode): float
    {
        $p = max(0, min(6, $precision));

        $rounded = match ($mode) {
            AiBusinessRuleVersion::ROUND_HALF_DOWN => round($val, $p, PHP_ROUND_HALF_DOWN),
            AiBusinessRuleVersion::ROUND_CEIL => $this->ceilWithPrecision($val, $p),
            AiBusinessRuleVersion::ROUND_FLOOR => $this->floorWithPrecision($val, $p),
            AiBusinessRuleVersion::ROUND_TRUNCATE => $this->truncateWithPrecision($val, $p),
            default => round($val, $p, PHP_ROUND_HALF_UP),
        };

        if (abs($rounded) < 1e-15) {
            return 0.0;
        }

        return (float) $rounded;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $variableValues
     * @param array<string, ?float> $inputs
     * @param array<int, string> $warnings
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function evalNode(
        mixed $node,
        array $variableValues,
        string $nullPolicy,
        string $zeroDenomPolicy,
        int $defaultPrecision,
        string $defaultRoundingMode,
        array &$inputs,
        array &$warnings,
        int $depth
    ): array {
        if ($depth > self::MAX_DEPTH) {
            return ['outcome' => 'error', 'error' => 'Formula AST exceeds maximum evaluation depth.'];
        }

        if (!is_array($node) || !isset($node['type']) || !is_string($node['type'])) {
            return ['outcome' => 'error', 'error' => 'Invalid AST node encountered during evaluation.'];
        }

        return match ($node['type']) {
            'constant' => $this->evalConstant($node),
            'variable' => $this->evalVariable($node, $variableValues, $nullPolicy, $inputs, $warnings),
            'binary' => $this->evalBinary($node, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth),
            'percentage' => $this->evalPercentage($node, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth),
            'if' => $this->evalIf($node, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth),
            'round' => $this->evalRound($node, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth),
            default => ['outcome' => 'error', 'error' => "Unsupported AST node type '{$node['type']}'."],
        };
    }

    /**
     * @param array<string, mixed> $node
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function evalConstant(array $node): array
    {
        $val = $node['value'] ?? null;
        if ((!is_int($val) && !is_float($val) && !is_numeric($val)) || !is_finite((float) $val)) {
            return ['outcome' => 'error', 'error' => 'Constant AST node requires a finite numeric value.'];
        }

        return ['outcome' => 'value', 'value' => (float) $val];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $variableValues
     * @param array<string, ?float> $inputs
     * @param array<int, string> $warnings
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function evalVariable(
        array $node,
        array $variableValues,
        string $nullPolicy,
        array &$inputs,
        array &$warnings
    ): array {
        $name = trim((string) ($node['name'] ?? ''));
        if ($name === '') {
            return ['outcome' => 'error', 'error' => 'Variable AST node is missing a variable name.'];
        }

        $exists = array_key_exists($name, $variableValues);
        $raw = $exists ? $variableValues[$name] : null;

        if ($exists && $raw !== null) {
            if (!is_int($raw) && !is_float($raw) && !is_numeric($raw)) {
                return ['outcome' => 'error', 'error' => "Input for variable '{$name}' must be numeric."];
            }
            $floatVal = (float) $raw;
            if (!is_finite($floatVal)) {
                return ['outcome' => 'error', 'error' => "Input for variable '{$name}' must be finite."];
            }
            $inputs[$name] = $floatVal;

            return ['outcome' => 'value', 'value' => $floatVal];
        }

        $inputs[$name] = null;

        return match ($nullPolicy) {
            AiBusinessRuleVersion::NULL_EXPLICIT_WARNING => (function () use ($name, &$warnings): array {
                $warnings[] = "Missing or null value for variable '{$name}'; treated as 0.0 under explicit_warning policy.";
                return ['outcome' => 'value', 'value' => 0.0];
            })(),
            AiBusinessRuleVersion::NULL_TREAT_AS_ZERO => ['outcome' => 'value', 'value' => 0.0],
            AiBusinessRuleVersion::NULL_MISSING_REFUSES => [
                'outcome' => 'missing_input',
                'error' => "Missing or null input for variable '{$name}'.",
            ],
            AiBusinessRuleVersion::NULL_EXCLUDE => ['outcome' => 'value', 'value' => null],
            default => ['outcome' => 'missing_input', 'error' => "Unsupported null_policy '{$nullPolicy}'."],
        };
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $variableValues
     * @param array<string, ?float> $inputs
     * @param array<int, string> $warnings
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function evalBinary(
        array $node,
        array $variableValues,
        string $nullPolicy,
        string $zeroDenomPolicy,
        int $defaultPrecision,
        string $defaultRoundingMode,
        array &$inputs,
        array &$warnings,
        int $depth
    ): array {
        $left = $this->evalNode($node['left'] ?? null, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
        if ($left['outcome'] !== 'value') {
            return $left;
        }

        $right = $this->evalNode($node['right'] ?? null, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
        if ($right['outcome'] !== 'value') {
            return $right;
        }

        if ($left['value'] === null || $right['value'] === null) {
            return ['outcome' => 'value', 'value' => null];
        }

        $l = (float) $left['value'];
        $r = (float) $right['value'];
        $op = (string) ($node['op'] ?? '');

        if ($op === 'DIV') {
            if (abs($r) <= self::ZERO_EPSILON) {
                return $this->applyZeroDenominatorPolicy($zeroDenomPolicy);
            }
            $result = $l / $r;
        } else {
            $result = match ($op) {
                'ADD' => $l + $r,
                'SUB' => $l - $r,
                'MUL' => $l * $r,
                default => null,
            };
        }

        if ($result === null) {
            return ['outcome' => 'error', 'error' => "Unsupported binary operator '{$op}'."];
        }

        if (!is_finite($result)) {
            return ['outcome' => 'error', 'error' => 'Arithmetic overflow or non-finite result.'];
        }

        return ['outcome' => 'value', 'value' => (float) $result];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $variableValues
     * @param array<string, ?float> $inputs
     * @param array<int, string> $warnings
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function evalPercentage(
        array $node,
        array $variableValues,
        string $nullPolicy,
        string $zeroDenomPolicy,
        int $defaultPrecision,
        string $defaultRoundingMode,
        array &$inputs,
        array &$warnings,
        int $depth
    ): array {
        $numerator = $this->evalNode($node['numerator'] ?? null, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
        if ($numerator['outcome'] !== 'value') {
            return $numerator;
        }

        $denominator = $this->evalNode($node['denominator'] ?? null, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
        if ($denominator['outcome'] !== 'value') {
            return $denominator;
        }

        if ($numerator['value'] === null || $denominator['value'] === null) {
            return ['outcome' => 'value', 'value' => null];
        }

        $n = (float) $numerator['value'];
        $d = (float) $denominator['value'];

        if (abs($d) <= self::ZERO_EPSILON) {
            return $this->applyZeroDenominatorPolicy($zeroDenomPolicy);
        }

        $result = ($n / $d) * 100.0;
        if (!is_finite($result)) {
            return ['outcome' => 'error', 'error' => 'Percentage calculation produced a non-finite result.'];
        }

        return ['outcome' => 'value', 'value' => (float) $result];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $variableValues
     * @param array<string, ?float> $inputs
     * @param array<int, string> $warnings
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function evalIf(
        array $node,
        array $variableValues,
        string $nullPolicy,
        string $zeroDenomPolicy,
        int $defaultPrecision,
        string $defaultRoundingMode,
        array &$inputs,
        array &$warnings,
        int $depth
    ): array {
        $condition = $node['condition'] ?? null;
        if (!is_array($condition)) {
            return ['outcome' => 'error', 'error' => 'IF node requires a condition object.'];
        }

        $condLeft = $this->evalNode($condition['left'] ?? null, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
        if ($condLeft['outcome'] !== 'value') {
            return $condLeft;
        }

        $condRight = $this->evalNode($condition['right'] ?? null, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
        if ($condRight['outcome'] !== 'value') {
            return $condRight;
        }

        if ($condLeft['value'] === null || $condRight['value'] === null) {
            return ['outcome' => 'value', 'value' => null];
        }

        $l = (float) $condLeft['value'];
        $r = (float) $condRight['value'];
        $op = (string) ($condition['op'] ?? '');

        $matched = match ($op) {
            'EQ' => abs($l - $r) <= self::FLOAT_TOLERANCE,
            'NEQ' => abs($l - $r) > self::FLOAT_TOLERANCE,
            'GT' => ($l - $r) > self::FLOAT_TOLERANCE,
            'GTE' => ($l - $r) >= -self::FLOAT_TOLERANCE,
            'LT' => ($r - $l) > self::FLOAT_TOLERANCE,
            'LTE' => ($r - $l) >= -self::FLOAT_TOLERANCE,
            default => null,
        };

        if ($matched === null) {
            return ['outcome' => 'error', 'error' => "Unsupported IF comparator '{$op}'."];
        }

        $branchNode = $matched ? ($node['then'] ?? null) : ($node['else'] ?? null);

        return $this->evalNode($branchNode, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $variableValues
     * @param array<string, ?float> $inputs
     * @param array<int, string> $warnings
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function evalRound(
        array $node,
        array $variableValues,
        string $nullPolicy,
        string $zeroDenomPolicy,
        int $defaultPrecision,
        string $defaultRoundingMode,
        array &$inputs,
        array &$warnings,
        int $depth
    ): array {
        $inner = $this->evalNode($node['value'] ?? null, $variableValues, $nullPolicy, $zeroDenomPolicy, $defaultPrecision, $defaultRoundingMode, $inputs, $warnings, $depth + 1);
        if ($inner['outcome'] !== 'value') {
            return $inner;
        }

        if ($inner['value'] === null) {
            return ['outcome' => 'value', 'value' => null];
        }

        $nodePrecision = isset($node['precision']) && is_int($node['precision'])
            ? max(0, min(6, $node['precision']))
            : $defaultPrecision;
        $nodeMode = isset($node['mode']) && is_string($node['mode']) && in_array($node['mode'], AiBusinessRuleVersion::ROUNDING_MODES, true)
            ? $node['mode']
            : $defaultRoundingMode;

        return [
            'outcome' => 'value',
            'value' => $this->roundResult((float) $inner['value'], $nodePrecision, $nodeMode),
        ];
    }

    /**
     * @return array{outcome: string, value?: ?float, error?: string}
     */
    private function applyZeroDenominatorPolicy(string $zeroDenomPolicy): array
    {
        return match ($zeroDenomPolicy) {
            AiBusinessRuleVersion::ZERO_DENOM_RETURN_ZERO => ['outcome' => 'value', 'value' => 0.0],
            AiBusinessRuleVersion::ZERO_DENOM_RETURN_NULL => [
                'outcome' => 'null',
                'error' => 'Cannot divide by zero (return_null policy).',
            ],
            default => [
                'outcome' => 'cannot_calculate',
                'error' => 'Cannot calculate because denominator is zero.',
            ],
        };
    }

    private function ceilWithPrecision(float $val, int $precision): float
    {
        $factor = 10 ** $precision;

        return ceil(($val * $factor) - 1e-12) / $factor;
    }

    private function floorWithPrecision(float $val, int $precision): float
    {
        $factor = 10 ** $precision;

        return floor(($val * $factor) + 1e-12) / $factor;
    }

    private function truncateWithPrecision(float $val, int $precision): float
    {
        $factor = 10 ** $precision;
        $scaled = $val * $factor;
        $truncated = $val >= 0.0 ? floor($scaled + 1e-12) : ceil($scaled - 1e-12);

        return $truncated / $factor;
    }

    /**
     * @param array<string, ?float> $inputs
     * @param array<int, string> $warnings
     * @return array{
     *     ok: bool,
     *     status: string,
     *     value: ?float,
     *     raw_value: ?float,
     *     unit: string,
     *     precision: int,
     *     rounding_mode: string,
     *     inputs: array<string, ?float>,
     *     warnings: array<int, string>,
     *     error: ?string
     * }
     */
    private function buildResult(
        bool $ok,
        string $status,
        ?float $value,
        ?float $rawValue,
        string $unit,
        int $precision,
        string $roundingMode,
        array $inputs,
        array $warnings,
        ?string $error
    ): array {
        return [
            'ok' => $ok,
            'status' => $status,
            'value' => $value,
            'raw_value' => $rawValue,
            'unit' => $unit,
            'precision' => $precision,
            'rounding_mode' => $roundingMode,
            'inputs' => $inputs,
            'warnings' => array_values(array_unique($warnings)),
            'error' => $error,
        ];
    }
}
