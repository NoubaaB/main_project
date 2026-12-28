<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;
use Carbon\Carbon;
use Database\Seeders\BusinessKnowledgeHgtPilotSeeder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Strictly READ-ONLY reconciliation service for PRODUCTION_HGT_YIELD.
 *
 * Guarantees:
 * - Executes SELECT queries only (ZERO inserts, updates, deletes, or migrations).
 * - Instantiates an unsaved in-memory AiBusinessRuleVersion from BusinessKnowledgeHgtPilotSeeder::definition()
 *   so it works cleanly even on databases where `ai_business_*` tables are not migrated.
 * - Cross-checks BusinessKnowledgeDomainAggregator + SafeFormulaEvaluator against an independent
 *   parameterized Query Builder reference calculation, verifies all 5 isolated fixtures in memory,
 *   and reports read-only catalog & data-quality diagnostics for owner sign-off.
 */
class BusinessKnowledgeHgtReconciliationService
{
    private const FISH_TYPES = ['FishType', 'App\\Models\\FishType'];
    private const GUANO_TYPES = ['GuanoType', 'App\\Models\\GuanoType'];

    public function __construct(
        private readonly BusinessKnowledgeDomainAggregator $aggregator,
        private readonly SafeFormulaEvaluator $evaluator
    ) {}

    /**
     * Reconcile PRODUCTION_HGT_YIELD over [$dateFrom, $dateTo] and verify all 5 isolated fixtures.
     *
     * @return array<string, mixed>
     */
    public function reconcile(string $dateFrom, string $dateTo): array
    {
        $from = $this->validateDate($dateFrom, 'date_from');
        $to = $this->validateDate($dateTo, 'date_to');

        if ($from > $to) {
            throw new InvalidArgumentException("date_from ({$from}) cannot be after date_to ({$to}).");
        }

        $definitionV1 = BusinessKnowledgeHgtPilotSeeder::definition();
        $referenceV1 = $this->runIndependentReferenceCrossCheck($from, $to);
        $v1Outcome = $this->evaluateAndReconcileVersion($definitionV1, 1, $from, $to, $referenceV1);

        $definitionV2 = BusinessKnowledgeHgtPilotSeeder::revisedDefinitionV2();
        $referenceV2 = $this->runIndependentReferenceCrossCheckV2($from, $to);
        $v2Outcome = $this->evaluateAndReconcileVersion($definitionV2, 2, $from, $to, $referenceV2);
        $v2FishOnlyRatio = $this->computeFishOnlyRatio($v2Outcome['engine'], $referenceV2);

        $definitionV3 = BusinessKnowledgeHgtPilotSeeder::revisedDefinitionV3();
        $referenceV3 = $this->runIndependentReferenceCrossCheckV3($from, $to);
        $v3Outcome = $this->evaluateAndReconcileVersion($definitionV3, 3, $from, $to, $referenceV3);
        $v3FishOnlyRatio = $this->computeFishOnlyRatio($v3Outcome['engine'], $referenceV3);

        // 5. Read-only Catalog & Data-Quality Diagnostics
        $diagnostics = $this->collectDiagnostics(
            $from,
            $to,
            $v1Outcome['engine']['warnings'] ?? [],
            $referenceV1
        );

        $v1Inputs = $v1Outcome['engine']['inputs'] ?? [];
        $v2Inputs = $v2Outcome['engine']['inputs'] ?? [];
        $v3Inputs = $v3Outcome['engine']['inputs'] ?? [];
        $v1Val = $v1Outcome['engine']['value'];
        $v2Val = $v2Outcome['engine']['value'];
        $v3Val = $v3Outcome['engine']['value'];

        $comparison = [
            'v1' => [
                'version_number' => 1,
                'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                'engine_status' => $v1Outcome['engine']['status'],
                'engine_value' => $v1Val,
                'reference_value' => $referenceV1['value'],
                'reconciliation_delta' => $v1Outcome['reconciliation']['reconciliation_delta'],
                'matched' => $v1Outcome['reconciliation']['matched'],
                'fixtures_passed' => (int) ($v1Outcome['fixtures']['summary']['passed'] ?? 0),
                'fixtures_total' => (int) ($v1Outcome['fixtures']['summary']['total'] ?? 0),
                'inputs' => $v1Inputs,
            ],
            'v2' => [
                'version_number' => 2,
                'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                'engine_status' => $v2Outcome['engine']['status'],
                'engine_value' => $v2Val,
                'reference_value' => $referenceV2['value'],
                'reconciliation_delta' => $v2Outcome['reconciliation']['reconciliation_delta'],
                'matched' => $v2Outcome['reconciliation']['matched'],
                'fixtures_passed' => (int) ($v2Outcome['fixtures']['summary']['passed'] ?? 0),
                'fixtures_total' => (int) ($v2Outcome['fixtures']['summary']['total'] ?? 0),
                'inputs' => $v2Inputs,
                'fish_only_ratio_percent' => $v2FishOnlyRatio['value'],
            ],
            'v3' => [
                'version_number' => 3,
                'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                'engine_status' => $v3Outcome['engine']['status'],
                'engine_value' => $v3Val,
                'reference_value' => $referenceV3['value'],
                'reconciliation_delta' => $v3Outcome['reconciliation']['reconciliation_delta'],
                'matched' => $v3Outcome['reconciliation']['matched'],
                'fixtures_passed' => (int) ($v3Outcome['fixtures']['summary']['passed'] ?? 0),
                'fixtures_total' => (int) ($v3Outcome['fixtures']['summary']['total'] ?? 0),
                'inputs' => $v3Inputs,
                'fish_only_ratio_percent' => $v3FishOnlyRatio['value'],
            ],
            'deltas' => [
                'hgt_fish_production_weight' => round((float) ($v2Inputs['hgt_fish_production_weight'] ?? 0.0) - (float) ($v1Inputs['hgt_fish_production_weight'] ?? 0.0), 2),
                'hgt_guano_production_weight' => round((float) ($v2Inputs['hgt_guano_production_weight'] ?? 0.0) - (float) ($v1Inputs['hgt_guano_production_weight'] ?? 0.0), 2),
                'hgt_charge_weight' => round((float) ($v2Inputs['hgt_charge_weight'] ?? 0.0) - (float) ($v1Inputs['hgt_charge_weight'] ?? 0.0), 2),
                'yield_percent' => ($v1Val !== null && $v2Val !== null) ? round((float) $v2Val - (float) $v1Val, 2) : null,
            ],
            'deltas_v3_vs_v2' => [
                'hgt_fish_production_weight' => round((float) ($v3Inputs['hgt_fish_production_weight'] ?? 0.0) - (float) ($v2Inputs['hgt_fish_production_weight'] ?? 0.0), 2),
                'hgt_guano_production_weight' => round((float) ($v3Inputs['hgt_guano_production_weight'] ?? 0.0) - (float) ($v2Inputs['hgt_guano_production_weight'] ?? 0.0), 2),
                'hgt_charge_weight' => round((float) ($v3Inputs['hgt_charge_weight'] ?? 0.0) - (float) ($v2Inputs['hgt_charge_weight'] ?? 0.0), 2),
                'yield_percent' => ($v2Val !== null && $v3Val !== null) ? round((float) $v3Val - (float) $v2Val, 2) : null,
                'fish_only_ratio_percent' => ($v2FishOnlyRatio['value'] !== null && $v3FishOnlyRatio['value'] !== null)
                    ? round((float) $v3FishOnlyRatio['value'] - (float) $v2FishOnlyRatio['value'], 2)
                    : null,
            ],
            'both_reconciled' => $v1Outcome['ok'] && $v2Outcome['ok'],
            'all_reconciled' => $v1Outcome['ok'] && $v2Outcome['ok'] && $v3Outcome['ok'],
        ];

        $v1Version = $v1Outcome['version'];
        $v2Version = $v2Outcome['version'];
        $v3Version = $v3Outcome['version'];

        return [
            'ok' => $v1Outcome['ok'] && $v2Outcome['ok'] && $v3Outcome['ok'],
            'read_only' => true,
            'rule' => [
                'code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
                'version_number' => 1,
                'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                'unit' => $v1Version->unit,
                'precision' => (int) $v1Version->precision,
                'rounding_mode' => $v1Version->rounding_mode,
                'zero_denominator_policy' => $v1Version->zero_denominator_policy,
                'null_policy' => $v1Version->null_policy,
            ],
            'period' => [
                'date_from' => $from,
                'date_to' => $to,
            ],
            'double_count_check' => $v1Outcome['double_count_check'],
            'fixtures' => $v1Outcome['fixtures'],
            'engine' => $v1Outcome['engine'],
            'reference' => $referenceV1,
            'reconciliation' => $v1Outcome['reconciliation'],
            'revised_v2' => [
                'ok' => $v2Outcome['ok'],
                'rule' => [
                    'code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
                    'version_number' => 2,
                    'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                    'unit' => $v2Version->unit,
                    'precision' => (int) $v2Version->precision,
                    'rounding_mode' => $v2Version->rounding_mode,
                    'zero_denominator_policy' => $v2Version->zero_denominator_policy,
                    'null_policy' => $v2Version->null_policy,
                    'change_reason' => $definitionV2['change_reason'] ?? null,
                ],
                'double_count_check' => $v2Outcome['double_count_check'],
                'fixtures' => $v2Outcome['fixtures'],
                'engine' => $v2Outcome['engine'],
                'reference' => $referenceV2,
                'reconciliation' => $v2Outcome['reconciliation'],
                'fish_only_ratio' => $v2FishOnlyRatio,
            ],
            'revised_v3' => [
                'ok' => $v3Outcome['ok'],
                'rule' => [
                    'code' => BusinessKnowledgeHgtPilotSeeder::RULE_CODE,
                    'version_number' => 3,
                    'status' => AiBusinessRuleVersion::STATUS_DRAFT,
                    'unit' => $v3Version->unit,
                    'precision' => (int) $v3Version->precision,
                    'rounding_mode' => $v3Version->rounding_mode,
                    'zero_denominator_policy' => $v3Version->zero_denominator_policy,
                    'null_policy' => $v3Version->null_policy,
                    'change_reason' => $definitionV3['change_reason'] ?? null,
                ],
                'double_count_check' => $v3Outcome['double_count_check'],
                'fixtures' => $v3Outcome['fixtures'],
                'engine' => $v3Outcome['engine'],
                'reference' => $referenceV3,
                'reconciliation' => $v3Outcome['reconciliation'],
                'fish_only_ratio' => $v3FishOnlyRatio,
            ],
            'comparison' => $comparison,
            'diagnostics' => $diagnostics,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Evaluate fixtures, run engine aggregation + evaluation, and reconcile against reference.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $reference
     * @return array<string, mixed>
     */
    private function evaluateAndReconcileVersion(
        array $definition,
        int $versionNumber,
        string $from,
        string $to,
        array $reference
    ): array {
        $inMemoryVersion = $this->makeInMemoryVersion($definition, $versionNumber);

        // 1. Verify all 5 isolated fixtures purely in memory (zero DB writes)
        $fixturesReport = $this->verifyFixturesInMemory($inMemoryVersion, $definition['tests'] ?? []);

        // 2. Engine path: double-count guard + BusinessKnowledgeDomainAggregator + SafeFormulaEvaluator
        $doubleCountCheck = $this->aggregator->validateNoDoubleCounting($inMemoryVersion);
        $aggResult = $this->aggregator->aggregateVersionVariables($inMemoryVersion, [
            'date_from' => $from,
            'date_to' => $to,
        ]);

        if (!$doubleCountCheck['valid']) {
            $engineEval = [
                'ok' => false,
                'status' => 'validation_error',
                'value' => null,
                'raw_value' => null,
                'unit' => (string) $inMemoryVersion->unit,
                'precision' => (int) $inMemoryVersion->precision,
                'rounding_mode' => (string) $inMemoryVersion->rounding_mode,
                'inputs' => [],
                'warnings' => $aggResult['warnings'] ?? [],
                'error' => implode(' ', $doubleCountCheck['errors']),
            ];
        } elseif (!$aggResult['ok']) {
            $engineEval = [
                'ok' => false,
                'status' => $aggResult['status'],
                'value' => null,
                'raw_value' => null,
                'unit' => (string) $inMemoryVersion->unit,
                'precision' => (int) $inMemoryVersion->precision,
                'rounding_mode' => (string) $inMemoryVersion->rounding_mode,
                'inputs' => $aggResult['values'],
                'warnings' => $aggResult['warnings'],
                'error' => $aggResult['error'],
            ];
        } else {
            $engineEval = $this->evaluator->evaluate($inMemoryVersion, $aggResult['values'], [
                'warnings' => $aggResult['warnings'],
            ]);
        }

        // 3. Compute reconciliation deltas
        $engineInputs = $engineEval['inputs'] ?? [];
        $refInputs = $reference['inputs'];
        $variableDeltas = [];
        $maxVariableDelta = 0.0;

        foreach (['hgt_fish_production_weight', 'hgt_guano_production_weight', 'hgt_charge_weight'] as $varName) {
            $engVal = isset($engineInputs[$varName]) && $engineInputs[$varName] !== null ? (float) $engineInputs[$varName] : 0.0;
            $refVal = (float) ($refInputs[$varName] ?? 0.0);
            $delta = round(abs($engVal - $refVal), 6);
            $variableDeltas[$varName] = $delta;
            if ($delta > $maxVariableDelta) {
                $maxVariableDelta = $delta;
            }
        }

        $engineStatus = (string) ($engineEval['status'] ?? 'error');
        $refStatus = (string) $reference['status'];
        $engineValue = $engineEval['value'] !== null ? (float) $engineEval['value'] : null;
        $refValue = $reference['value'] !== null ? (float) $reference['value'] : null;

        $statusMatches = $engineStatus === $refStatus;
        $reconciliationDelta = null;
        if ($statusMatches && $engineValue !== null && $refValue !== null) {
            $reconciliationDelta = round(abs($engineValue - $refValue), 6);
        } elseif ($statusMatches && $engineValue === null && $refValue === null) {
            $reconciliationDelta = 0.0;
        }

        $reconciliationMatched = $doubleCountCheck['valid']
            && $aggResult['ok']
            && $statusMatches
            && $maxVariableDelta <= 1e-6
            && $reconciliationDelta !== null
            && $reconciliationDelta <= 1e-9;

        return [
            'ok' => ($fixturesReport['summary']['all_passed'] ?? false) && $reconciliationMatched,
            'version' => $inMemoryVersion,
            'double_count_check' => $doubleCountCheck,
            'fixtures' => $fixturesReport,
            'engine' => [
                'ok' => (bool) ($engineEval['ok'] ?? false),
                'status' => $engineStatus,
                'value' => $engineValue,
                'raw_value' => $engineEval['raw_value'] ?? null,
                'inputs' => $engineInputs,
                'variable_details' => $aggResult['details'] ?? [],
                'warnings' => $engineEval['warnings'] ?? [],
                'error' => $engineEval['error'] ?? null,
            ],
            'reconciliation' => [
                'matched' => $reconciliationMatched,
                'status_matched' => $statusMatches,
                'reconciliation_delta' => $reconciliationDelta,
                'variable_deltas' => $variableDeltas,
                'max_variable_delta' => $maxVariableDelta,
            ],
        ];
    }

    /**
     * Diagnostic HGT Fish-Only Ratio = (hgt_fish_production_weight / hgt_charge_weight) * 100.
     *
     * @param array<string, mixed> $engine
     * @param array<string, mixed> $reference
     * @return array<string, mixed>
     */
    private function computeFishOnlyRatio(array $engine, array $reference): array
    {
        $engInputs = $engine['inputs'] ?? [];
        $engFish = (float) ($engInputs['hgt_fish_production_weight'] ?? 0.0);
        $engCharge = (float) ($engInputs['hgt_charge_weight'] ?? 0.0);

        $refInputs = $reference['inputs'] ?? [];
        $refFish = (float) ($refInputs['hgt_fish_production_weight'] ?? 0.0);
        $refCharge = (float) ($refInputs['hgt_charge_weight'] ?? 0.0);

        if (abs($engCharge) <= SafeFormulaEvaluator::ZERO_EPSILON) {
            return [
                'status' => 'cannot_calculate',
                'value' => null,
                'raw_value' => null,
                'reference_value' => abs($refCharge) <= SafeFormulaEvaluator::ZERO_EPSILON
                    ? null
                    : round(($refFish / $refCharge) * 100.0, 2, PHP_ROUND_HALF_UP),
                'unit' => '%',
            ];
        }

        $raw = ($engFish / $engCharge) * 100.0;

        return [
            'status' => 'ok',
            'value' => round($raw, 2, PHP_ROUND_HALF_UP),
            'raw_value' => $raw,
            'reference_value' => abs($refCharge) <= SafeFormulaEvaluator::ZERO_EPSILON
                ? null
                : round(($refFish / $refCharge) * 100.0, 2, PHP_ROUND_HALF_UP),
            'unit' => '%',
        ];
    }

    /**
     * Build an unsaved in-memory AiBusinessRuleVersion from the pilot definition.
     *
     * @param array<string, mixed> $definition
     */
    public function makeInMemoryVersion(array $definition, int $versionNumber = 1): AiBusinessRuleVersion
    {
        return new AiBusinessRuleVersion([
            'rule_id' => 0,
            'version_number' => $versionNumber,
            'status' => AiBusinessRuleVersion::STATUS_DRAFT,
            'name_en' => $definition['name_en'] ?? 'HGT Production Yield (%)',
            'name_fr' => $definition['name_fr'] ?? 'Rendement Production HGT (%)',
            'name_es' => $definition['name_es'] ?? 'Rendimiento de Producción HGT (%)',
            'name_ar' => $definition['name_ar'] ?? null,
            'formula_human_en' => $definition['formula_human_en'] ?? null,
            'formula_human_fr' => $definition['formula_human_fr'] ?? null,
            'formula_human_es' => $definition['formula_human_es'] ?? null,
            'formula_ast' => $definition['formula_ast'] ?? [],
            'variables' => $definition['variables'] ?? [],
            'allowed_filters' => $definition['allowed_filters'] ?? [],
            'unit' => $definition['unit'] ?? '%',
            'precision' => (int) ($definition['precision'] ?? 2),
            'rounding_mode' => $definition['rounding_mode'] ?? AiBusinessRuleVersion::ROUND_HALF_UP,
            'zero_denominator_policy' => $definition['zero_denominator_policy'] ?? AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
            'null_policy' => $definition['null_policy'] ?? AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
        ]);
    }

    /**
     * Evaluate all isolated fixtures purely in memory (zero DB writes).
     *
     * @param array<int, array<string, mixed>> $tests
     * @return array<string, mixed>
     */
    private function verifyFixturesInMemory(AiBusinessRuleVersion $version, array $tests): array
    {
        $results = [];
        $passedCount = 0;
        $failedCount = 0;

        foreach ($tests as $idx => $test) {
            $mockInputs = is_array($test['mock_inputs'] ?? null) ? $test['mock_inputs'] : [];
            $expectedStatus = (string) ($test['expected_status'] ?? AiBusinessRuleTest::EXPECTED_STATUS_OK);
            $expectedValue = isset($test['expected_value']) && is_numeric($test['expected_value'])
                ? (float) $test['expected_value']
                : null;
            $tolerance = isset($test['tolerance']) && is_numeric($test['tolerance'])
                ? max(0.0, (float) $test['tolerance'])
                : 0.0001;

            $eval = $this->evaluator->evaluate($version, $mockInputs);

            if ($expectedStatus === AiBusinessRuleTest::EXPECTED_STATUS_OK) {
                $passed = $eval['status'] === 'ok'
                    && $eval['value'] !== null
                    && $expectedValue !== null
                    && abs($eval['value'] - $expectedValue) <= $tolerance;
            } else {
                $passed = $eval['status'] === $expectedStatus;
            }

            if ($passed) {
                $passedCount++;
            } else {
                $failedCount++;
            }

            $results[] = [
                'index' => $idx + 1,
                'name' => (string) ($test['name'] ?? 'Fixture #' . ($idx + 1)),
                'mock_inputs' => $mockInputs,
                'expected_status' => $expectedStatus,
                'expected_value' => $expectedValue,
                'actual_status' => $eval['status'],
                'actual_value' => $eval['value'],
                'passed' => $passed,
                'warnings' => $eval['warnings'],
                'error' => $eval['error'],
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
     * Independent parameterized reference Query Builder calculation over
     * detail_productions and detail_charges for [$from, $to].
     *
     * @return array<string, mixed>
     */
    private function runIndependentReferenceCrossCheck(string $from, string $to): array
    {
        $nextDay = Carbon::createFromFormat('Y-m-d', $to)->addDay()->format('Y-m-d');

        $fishProdRow = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dp.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dp.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $guanoProdRow = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('guano_types as gt', 'gt.id', '=', 'dp.stockable_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::GUANO_TYPES)
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(gt.name_fr)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_en)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_es)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_in_invoice)) = ?', ['hgt']);
            })
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dp.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $chargeRow = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->join('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dc.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->whereNull('dc.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('cc.is_production', '=', 1)
            ->whereIn('dc.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('c.date', '>=', $from)
            ->where('c.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dc.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dc.weight), 0) as total_weight')
            ->first();

        $fishProdWeight = (float) ($fishProdRow->total_weight ?? 0.0);
        $guanoProdWeight = (float) ($guanoProdRow->total_weight ?? 0.0);
        $chargeWeight = (float) ($chargeRow->total_weight ?? 0.0);

        if (abs($chargeWeight) <= SafeFormulaEvaluator::ZERO_EPSILON) {
            $status = 'cannot_calculate';
            $rawValue = null;
            $value = null;
        } else {
            $status = 'ok';
            $rawValue = (($fishProdWeight + $guanoProdWeight) / $chargeWeight) * 100.0;
            $value = round($rawValue, 2, PHP_ROUND_HALF_UP);
        }

        return [
            'status' => $status,
            'value' => $value,
            'raw_value' => $rawValue,
            'inputs' => [
                'hgt_fish_production_weight' => $fishProdWeight,
                'hgt_guano_production_weight' => $guanoProdWeight,
                'hgt_charge_weight' => $chargeWeight,
            ],
            'details' => [
                'hgt_fish_production_weight' => [
                    'row_count' => (int) ($fishProdRow->row_count ?? 0),
                    'null_field_count' => (int) ($fishProdRow->null_field_count ?? 0),
                    'weight' => $fishProdWeight,
                ],
                'hgt_guano_production_weight' => [
                    'row_count' => (int) ($guanoProdRow->row_count ?? 0),
                    'null_field_count' => (int) ($guanoProdRow->null_field_count ?? 0),
                    'weight' => $guanoProdWeight,
                ],
                'hgt_charge_weight' => [
                    'row_count' => (int) ($chargeRow->row_count ?? 0),
                    'null_field_count' => (int) ($chargeRow->null_field_count ?? 0),
                    'weight' => $chargeWeight,
                ],
            ],
        ];
    }

    /**
     * Independent parameterized reference Query Builder calculation for Revised Draft v3:
     * - pure-HGT production batches (production_only_hgt_fish)
     * - AND linked via productions.charge_id to an eligible non-deleted fresh production charge (is_production = 1, ft.type = 'fresh')
     * - Guano Entier on those same eligible charge-linked pure-HGT production batches
     * - Fresh production receptions/charges (is_production = 1, ft.type = 'fresh') linked via productions.charge_id to pure-HGT batches.
     *
     * @return array<string, mixed>
     */
    private function runIndependentReferenceCrossCheckV3(string $from, string $to): array
    {
        $nextDay = Carbon::createFromFormat('Y-m-d', $to)->addDay()->format('Y-m-d');

        $pureHgtScope = function ($query, string $prodIdCol = 'p.id'): void {
            $query->whereExists(function ($dpSub) use ($prodIdCol): void {
                $dpSub->selectRaw('1')
                    ->from('detail_productions as dp2')
                    ->join('fish_types as ft2', 'ft2.id', '=', 'dp2.stockable_id')
                    ->join('fish_process_types as fpt2', 'fpt2.id', '=', 'ft2.fish_process_type_id')
                    ->whereColumn('dp2.production_id', $prodIdCol)
                    ->whereNull('dp2.deleted_at')
                    ->whereIn('dp2.stockable_type', self::FISH_TYPES)
                    ->whereRaw('LOWER(TRIM(fpt2.name)) = ?', ['hgt']);
            })->whereNotExists(function ($dpSub3) use ($prodIdCol): void {
                $dpSub3->selectRaw('1')
                    ->from('detail_productions as dp3')
                    ->leftJoin('fish_types as ft3', 'ft3.id', '=', 'dp3.stockable_id')
                    ->leftJoin('fish_process_types as fpt3', 'fpt3.id', '=', 'ft3.fish_process_type_id')
                    ->whereColumn('dp3.production_id', $prodIdCol)
                    ->whereNull('dp3.deleted_at')
                    ->whereIn('dp3.stockable_type', self::FISH_TYPES)
                    ->where(function ($fptQ): void {
                        $fptQ->whereNull('fpt3.name')
                            ->orWhereRaw('LOWER(TRIM(fpt3.name)) != ?', ['hgt']);
                    });
            });
        };

        $eligibleLinkedChargeScope = function ($query, string $chargeIdCol = 'p.charge_id'): void {
            $query->whereNotNull($chargeIdCol)
                ->whereExists(function ($cSub) use ($chargeIdCol): void {
                    $cSub->selectRaw('1')
                        ->from('charges as c_elig')
                        ->join('charge_categories as cc_elig', 'cc_elig.id', '=', 'c_elig.charge_category_id')
                        ->whereColumn('c_elig.id', $chargeIdCol)
                        ->whereNull('c_elig.deleted_at')
                        ->where('cc_elig.is_production', '=', 1)
                        ->whereExists(function ($dcSub): void {
                            $dcSub->selectRaw('1')
                                ->from('detail_charges as dc_elig')
                                ->join('fish_types as ft_elig', 'ft_elig.id', '=', 'dc_elig.stockable_id')
                                ->whereColumn('dc_elig.charge_id', 'c_elig.id')
                                ->whereNull('dc_elig.deleted_at')
                                ->whereIn('dc_elig.stockable_type', self::FISH_TYPES)
                                ->where('ft_elig.type', '=', 'fresh');
                        });
                });
        };

        $fishProdQuery = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dp.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $pureHgtScope($fishProdQuery, 'p.id');
        $eligibleLinkedChargeScope($fishProdQuery, 'p.charge_id');
        $fishProdRow = $fishProdQuery
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dp.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $guanoProdQuery = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('guano_types as gt', 'gt.id', '=', 'dp.stockable_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::GUANO_TYPES)
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(gt.name_fr)) = ?', ['guano entier'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_en)) = ?', ['guano entier'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_es)) = ?', ['guano entier'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_in_invoice)) = ?', ['guano entier']);
            })
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $pureHgtScope($guanoProdQuery, 'p.id');
        $eligibleLinkedChargeScope($guanoProdQuery, 'p.charge_id');
        $guanoProdRow = $guanoProdQuery
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dp.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $chargeRow = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->join('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dc.stockable_id')
            ->whereNull('dc.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('cc.is_production', '=', 1)
            ->whereIn('dc.stockable_type', self::FISH_TYPES)
            ->where('ft.type', '=', 'fresh')
            ->whereExists(function ($pSub) use ($pureHgtScope): void {
                $pSub->selectRaw('1')
                    ->from('productions as p2')
                    ->whereColumn('p2.charge_id', 'c.id')
                    ->whereNull('p2.deleted_at');
                $pureHgtScope($pSub, 'p2.id');
            })
            ->where('c.date', '>=', $from)
            ->where('c.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dc.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dc.weight), 0) as total_weight')
            ->first();

        $fishProdWeight = (float) ($fishProdRow->total_weight ?? 0.0);
        $guanoProdWeight = (float) ($guanoProdRow->total_weight ?? 0.0);
        $chargeWeight = (float) ($chargeRow->total_weight ?? 0.0);

        if (abs($chargeWeight) <= SafeFormulaEvaluator::ZERO_EPSILON) {
            $status = 'cannot_calculate';
            $rawValue = null;
            $value = null;
        } else {
            $status = 'ok';
            $rawValue = (($fishProdWeight + $guanoProdWeight) / $chargeWeight) * 100.0;
            $value = round($rawValue, 2, PHP_ROUND_HALF_UP);
        }

        return [
            'status' => $status,
            'value' => $value,
            'raw_value' => $rawValue,
            'inputs' => [
                'hgt_fish_production_weight' => $fishProdWeight,
                'hgt_guano_production_weight' => $guanoProdWeight,
                'hgt_charge_weight' => $chargeWeight,
            ],
            'details' => [
                'hgt_fish_production_weight' => [
                    'row_count' => (int) ($fishProdRow->row_count ?? 0),
                    'null_field_count' => (int) ($fishProdRow->null_field_count ?? 0),
                    'weight' => $fishProdWeight,
                ],
                'hgt_guano_production_weight' => [
                    'row_count' => (int) ($guanoProdRow->row_count ?? 0),
                    'null_field_count' => (int) ($guanoProdRow->null_field_count ?? 0),
                    'weight' => $guanoProdWeight,
                ],
                'hgt_charge_weight' => [
                    'row_count' => (int) ($chargeRow->row_count ?? 0),
                    'null_field_count' => (int) ($chargeRow->null_field_count ?? 0),
                    'weight' => $chargeWeight,
                ],
            ],
        ];
    }

    /**
     * Independent parameterized reference Query Builder calculation for Revised Draft v2:
     * - pure-HGT production batches (production_only_hgt_fish)
     * - Guano Entier on pure-HGT production batches
     * - Fresh production receptions/charges (is_production = 1, ft.type = 'fresh') linked via productions.charge_id to pure-HGT batches.
     *
     * @return array<string, mixed>
     */
    private function runIndependentReferenceCrossCheckV2(string $from, string $to): array
    {
        $nextDay = Carbon::createFromFormat('Y-m-d', $to)->addDay()->format('Y-m-d');

        $pureHgtScope = function ($query, string $prodIdCol = 'p.id'): void {
            $query->whereExists(function ($dpSub) use ($prodIdCol): void {
                $dpSub->selectRaw('1')
                    ->from('detail_productions as dp2')
                    ->join('fish_types as ft2', 'ft2.id', '=', 'dp2.stockable_id')
                    ->join('fish_process_types as fpt2', 'fpt2.id', '=', 'ft2.fish_process_type_id')
                    ->whereColumn('dp2.production_id', $prodIdCol)
                    ->whereNull('dp2.deleted_at')
                    ->whereIn('dp2.stockable_type', self::FISH_TYPES)
                    ->whereRaw('LOWER(TRIM(fpt2.name)) = ?', ['hgt']);
            })->whereNotExists(function ($dpSub3) use ($prodIdCol): void {
                $dpSub3->selectRaw('1')
                    ->from('detail_productions as dp3')
                    ->leftJoin('fish_types as ft3', 'ft3.id', '=', 'dp3.stockable_id')
                    ->leftJoin('fish_process_types as fpt3', 'fpt3.id', '=', 'ft3.fish_process_type_id')
                    ->whereColumn('dp3.production_id', $prodIdCol)
                    ->whereNull('dp3.deleted_at')
                    ->whereIn('dp3.stockable_type', self::FISH_TYPES)
                    ->where(function ($fptQ): void {
                        $fptQ->whereNull('fpt3.name')
                            ->orWhereRaw('LOWER(TRIM(fpt3.name)) != ?', ['hgt']);
                    });
            });
        };

        $fishProdQuery = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dp.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $pureHgtScope($fishProdQuery, 'p.id');
        $fishProdRow = $fishProdQuery
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dp.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $guanoProdQuery = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('guano_types as gt', 'gt.id', '=', 'dp.stockable_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::GUANO_TYPES)
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(gt.name_fr)) = ?', ['guano entier'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_en)) = ?', ['guano entier'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_es)) = ?', ['guano entier'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_in_invoice)) = ?', ['guano entier']);
            })
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $pureHgtScope($guanoProdQuery, 'p.id');
        $guanoProdRow = $guanoProdQuery
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dp.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $chargeRow = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->join('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dc.stockable_id')
            ->whereNull('dc.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('cc.is_production', '=', 1)
            ->whereIn('dc.stockable_type', self::FISH_TYPES)
            ->where('ft.type', '=', 'fresh')
            ->whereExists(function ($pSub) use ($pureHgtScope): void {
                $pSub->selectRaw('1')
                    ->from('productions as p2')
                    ->whereColumn('p2.charge_id', 'c.id')
                    ->whereNull('p2.deleted_at');
                $pureHgtScope($pSub, 'p2.id');
            })
            ->where('c.date', '>=', $from)
            ->where('c.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, SUM(CASE WHEN dc.weight IS NULL THEN 1 ELSE 0 END) as null_field_count, COALESCE(SUM(dc.weight), 0) as total_weight')
            ->first();

        $fishProdWeight = (float) ($fishProdRow->total_weight ?? 0.0);
        $guanoProdWeight = (float) ($guanoProdRow->total_weight ?? 0.0);
        $chargeWeight = (float) ($chargeRow->total_weight ?? 0.0);

        if (abs($chargeWeight) <= SafeFormulaEvaluator::ZERO_EPSILON) {
            $status = 'cannot_calculate';
            $rawValue = null;
            $value = null;
        } else {
            $status = 'ok';
            $rawValue = (($fishProdWeight + $guanoProdWeight) / $chargeWeight) * 100.0;
            $value = round($rawValue, 2, PHP_ROUND_HALF_UP);
        }

        return [
            'status' => $status,
            'value' => $value,
            'raw_value' => $rawValue,
            'inputs' => [
                'hgt_fish_production_weight' => $fishProdWeight,
                'hgt_guano_production_weight' => $guanoProdWeight,
                'hgt_charge_weight' => $chargeWeight,
            ],
            'details' => [
                'hgt_fish_production_weight' => [
                    'row_count' => (int) ($fishProdRow->row_count ?? 0),
                    'null_field_count' => (int) ($fishProdRow->null_field_count ?? 0),
                    'weight' => $fishProdWeight,
                ],
                'hgt_guano_production_weight' => [
                    'row_count' => (int) ($guanoProdRow->row_count ?? 0),
                    'null_field_count' => (int) ($guanoProdRow->null_field_count ?? 0),
                    'weight' => $guanoProdWeight,
                ],
                'hgt_charge_weight' => [
                    'row_count' => (int) ($chargeRow->row_count ?? 0),
                    'null_field_count' => (int) ($chargeRow->null_field_count ?? 0),
                    'weight' => $chargeWeight,
                ],
            ],
        ];
    }

    /**
     * Collect strictly read-only catalog & data-quality diagnostics for owner review.
     *
     * @param array<int, string> $engineWarnings
     * @param array<string, mixed> $reference
     * @return array<string, mixed>
     */
    private function collectDiagnostics(string $from, string $to, array $engineWarnings, array $reference): array
    {
        $nextDay = Carbon::createFromFormat('Y-m-d', $to)->addDay()->format('Y-m-d');

        // 1. Soft-deleted records excluded in period
        $softDeletedFishProd = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dp.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->where(function ($q): void {
                $q->whereNotNull('dp.deleted_at')
                    ->orWhereNotNull('p.deleted_at');
            })
            ->whereIn('dp.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $softDeletedGuanoProd = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('guano_types as gt', 'gt.id', '=', 'dp.stockable_id')
            ->where(function ($q): void {
                $q->whereNotNull('dp.deleted_at')
                    ->orWhereNotNull('p.deleted_at');
            })
            ->whereIn('dp.stockable_type', self::GUANO_TYPES)
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(gt.name_fr)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_en)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_es)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_in_invoice)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.process)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(gt.name_fr) LIKE ?', ['%hgt%'])
                    ->orWhereRaw('LOWER(gt.name_en) LIKE ?', ['%hgt%']);
            })
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $softDeletedCharges = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dc.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->where(function ($q): void {
                $q->whereNotNull('dc.deleted_at')
                    ->orWhereNotNull('c.deleted_at');
            })
            ->whereIn('dc.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('c.date', '>=', $from)
            ->where('c.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dc.weight), 0) as total_weight')
            ->first();

        // 2. Guano catalog & period diagnostics: exact 'hgt' vs 'Guano HGT' / guano_types.process = 'HGT'
        $guanoCatalogRows = DB::table('guano_types')
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(name_fr)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(name_en)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(name_es)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(name_in_invoice)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(process)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(name_fr) LIKE ?', ['%hgt%'])
                    ->orWhereRaw('LOWER(name_en) LIKE ?', ['%hgt%'])
                    ->orWhereRaw('LOWER(name_es) LIKE ?', ['%hgt%'])
                    ->orWhereRaw('LOWER(name_in_invoice) LIKE ?', ['%hgt%']);
            })
            ->orderBy('id')
            ->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'process', 'deleted_at']);

        $guanoCatalogSummary = [];
        foreach ($guanoCatalogRows as $gt) {
            $isExactNameMatch = mb_strtolower(trim((string) ($gt->name_fr ?? '')), 'UTF-8') === 'hgt'
                || mb_strtolower(trim((string) ($gt->name_en ?? '')), 'UTF-8') === 'hgt'
                || mb_strtolower(trim((string) ($gt->name_es ?? '')), 'UTF-8') === 'hgt'
                || mb_strtolower(trim((string) ($gt->name_in_invoice ?? '')), 'UTF-8') === 'hgt';
            $isProcessHgt = mb_strtolower(trim((string) ($gt->process ?? '')), 'UTF-8') === 'hgt';

            $guanoCatalogSummary[] = [
                'id' => (int) $gt->id,
                'name_fr' => $gt->name_fr,
                'name_en' => $gt->name_en,
                'name_es' => $gt->name_es,
                'name_in_invoice' => $gt->name_in_invoice,
                'process' => $gt->process,
                'soft_deleted' => $gt->deleted_at !== null,
                'exact_name_hgt_match' => $isExactNameMatch,
                'process_hgt_match' => $isProcessHgt,
            ];
        }

        $guanoExactPeriod = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('guano_types as gt', 'gt.id', '=', 'dp.stockable_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::GUANO_TYPES)
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(gt.name_fr)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_en)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_es)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(TRIM(gt.name_in_invoice)) = ?', ['hgt']);
            })
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $guanoProcessOrNameHgtNotExact = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('guano_types as gt', 'gt.id', '=', 'dp.stockable_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::GUANO_TYPES)
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(gt.name_fr)) != ?', ['hgt'])
                    ->whereRaw('LOWER(TRIM(gt.name_en)) != ?', ['hgt'])
                    ->whereRaw('LOWER(TRIM(gt.name_es)) != ?', ['hgt'])
                    ->whereRaw('LOWER(TRIM(gt.name_in_invoice)) != ?', ['hgt']);
            })
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(gt.process)) = ?', ['hgt'])
                    ->orWhereRaw('LOWER(gt.name_fr) LIKE ?', ['%hgt%'])
                    ->orWhereRaw('LOWER(gt.name_en) LIKE ?', ['%hgt%'])
                    ->orWhereRaw('LOWER(gt.name_es) LIKE ?', ['%hgt%'])
                    ->orWhereRaw('LOWER(gt.name_in_invoice) LIKE ?', ['%hgt%']);
            })
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        $guanoProcessExactOnly = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('guano_types as gt', 'gt.id', '=', 'dp.stockable_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::GUANO_TYPES)
            ->whereRaw('LOWER(TRIM(gt.process)) = ?', ['hgt'])
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->first();

        // 3. detail_charges (FishType HGT) by charge_categories.is_production = 1 vs 0
        $chargesIsProd1 = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->join('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dc.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->whereNull('dc.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('cc.is_production', '=', 1)
            ->whereIn('dc.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('c.date', '>=', $from)
            ->where('c.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dc.weight), 0) as total_weight')
            ->first();

        $chargesIsProd0 = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->leftJoin('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dc.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->whereNull('dc.deleted_at')
            ->whereNull('c.deleted_at')
            ->where(function ($q): void {
                $q->where('cc.is_production', '=', 0)
                    ->orWhereNull('cc.is_production');
            })
            ->whereIn('dc.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('c.date', '>=', $from)
            ->where('c.date', '<', $nextDay)
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(dc.weight), 0) as total_weight')
            ->first();

        // 4. Null-field warnings
        $nullFieldCounts = [
            'hgt_fish_production_weight' => (int) ($reference['details']['hgt_fish_production_weight']['null_field_count'] ?? 0),
            'hgt_guano_production_weight' => (int) ($reference['details']['hgt_guano_production_weight']['null_field_count'] ?? 0),
            'hgt_charge_weight' => (int) ($reference['details']['hgt_charge_weight']['null_field_count'] ?? 0),
        ];

        $nullWarnings = array_values(array_filter(
            $engineWarnings,
            static fn (string $w): bool => stripos($w, 'NULL') !== false
        ));

        // 5. Helpful production breakdown by warehouse_operation & fish_types.type
        $prodByOpRows = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->join('fish_types as ft', 'ft.id', '=', 'dp.stockable_id')
            ->join('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
            ->whereNull('dp.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('dp.stockable_type', self::FISH_TYPES)
            ->whereRaw('LOWER(TRIM(fpt.name)) = ?', ['hgt'])
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay)
            ->groupBy('dp.warehouse_operation', 'ft.type')
            ->selectRaw('dp.warehouse_operation, ft.type as fish_type_type, COUNT(*) as row_count, COALESCE(SUM(dp.weight), 0) as total_weight')
            ->get();

        $prodBreakdown = [];
        foreach ($prodByOpRows as $row) {
            $prodBreakdown[] = [
                'warehouse_operation' => $row->warehouse_operation,
                'fish_type_type' => $row->fish_type_type,
                'row_count' => (int) $row->row_count,
                'weight' => (float) $row->total_weight,
            ];
        }

        // 6. Stage 7 Batch-Scope & Linkage Diagnostics (Read-Only)
        $hasHgtBatchFilter = function ($q, string $prodIdCol = 'p.id'): void {
            $q->whereExists(function ($dpSub) use ($prodIdCol): void {
                $dpSub->selectRaw('1')
                    ->from('detail_productions as dp2')
                    ->join('fish_types as ft2', 'ft2.id', '=', 'dp2.stockable_id')
                    ->join('fish_process_types as fpt2', 'fpt2.id', '=', 'ft2.fish_process_type_id')
                    ->whereColumn('dp2.production_id', $prodIdCol)
                    ->whereNull('dp2.deleted_at')
                    ->whereIn('dp2.stockable_type', self::FISH_TYPES)
                    ->whereRaw('LOWER(TRIM(fpt2.name)) = ?', ['hgt']);
            });
        };

        $hasNonHgtBatchFilter = function ($q, string $prodIdCol = 'p.id'): void {
            $q->whereExists(function ($dpSub3) use ($prodIdCol): void {
                $dpSub3->selectRaw('1')
                    ->from('detail_productions as dp3')
                    ->leftJoin('fish_types as ft3', 'ft3.id', '=', 'dp3.stockable_id')
                    ->leftJoin('fish_process_types as fpt3', 'fpt3.id', '=', 'ft3.fish_process_type_id')
                    ->whereColumn('dp3.production_id', $prodIdCol)
                    ->whereNull('dp3.deleted_at')
                    ->whereIn('dp3.stockable_type', self::FISH_TYPES)
                    ->where(function ($fptQ): void {
                        $fptQ->whereNull('fpt3.name')
                            ->orWhereRaw('LOWER(TRIM(fpt3.name)) != ?', ['hgt']);
                    });
            });
        };

        $totalHgtProductionsQuery = DB::table('productions as p')
            ->whereNull('p.deleted_at')
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $hasHgtBatchFilter($totalHgtProductionsQuery, 'p.id');
        $totalHgtBatchCount = (int) $totalHgtProductionsQuery->count();

        $pureHgtProductionsQuery = DB::table('productions as p')
            ->whereNull('p.deleted_at')
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $hasHgtBatchFilter($pureHgtProductionsQuery, 'p.id');
        $pureHgtProductionsQuery->whereNotExists(function ($dpSub3): void {
            $dpSub3->selectRaw('1')
                ->from('detail_productions as dp3')
                ->leftJoin('fish_types as ft3', 'ft3.id', '=', 'dp3.stockable_id')
                ->leftJoin('fish_process_types as fpt3', 'fpt3.id', '=', 'ft3.fish_process_type_id')
                ->whereColumn('dp3.production_id', 'p.id')
                ->whereNull('dp3.deleted_at')
                ->whereIn('dp3.stockable_type', self::FISH_TYPES)
                ->where(function ($fptQ): void {
                    $fptQ->whereNull('fpt3.name')
                        ->orWhereRaw('LOWER(TRIM(fpt3.name)) != ?', ['hgt']);
                });
        });
        $pureHgtBatchCount = (int) $pureHgtProductionsQuery->count();

        $mixedHgtProductionsQuery = DB::table('productions as p')
            ->whereNull('p.deleted_at')
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $hasHgtBatchFilter($mixedHgtProductionsQuery, 'p.id');
        $hasNonHgtBatchFilter($mixedHgtProductionsQuery, 'p.id');
        $mixedHgtBatchCount = (int) $mixedHgtProductionsQuery->count();

        $pureHgtLinkedCountQuery = DB::table('productions as p')
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.charge_id')
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $hasHgtBatchFilter($pureHgtLinkedCountQuery, 'p.id');
        $pureHgtLinkedCountQuery->whereNotExists(function ($dpSub3): void {
            $dpSub3->selectRaw('1')
                ->from('detail_productions as dp3')
                ->leftJoin('fish_types as ft3', 'ft3.id', '=', 'dp3.stockable_id')
                ->leftJoin('fish_process_types as fpt3', 'fpt3.id', '=', 'ft3.fish_process_type_id')
                ->whereColumn('dp3.production_id', 'p.id')
                ->whereNull('dp3.deleted_at')
                ->whereIn('dp3.stockable_type', self::FISH_TYPES)
                ->where(function ($fptQ): void {
                    $fptQ->whereNull('fpt3.name')
                        ->orWhereRaw('LOWER(TRIM(fpt3.name)) != ?', ['hgt']);
                });
        });
        $pureHgtLinkedToChargeCount = (int) $pureHgtLinkedCountQuery->count();

        $pureHgtLinkedToEligibleChargeQuery = DB::table('productions as p')
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.charge_id')
            ->where('p.date', '>=', $from)
            ->where('p.date', '<', $nextDay);
        $hasHgtBatchFilter($pureHgtLinkedToEligibleChargeQuery, 'p.id');
        $pureHgtLinkedToEligibleChargeQuery->whereNotExists(function ($dpSub3): void {
            $dpSub3->selectRaw('1')
                ->from('detail_productions as dp3')
                ->leftJoin('fish_types as ft3', 'ft3.id', '=', 'dp3.stockable_id')
                ->leftJoin('fish_process_types as fpt3', 'fpt3.id', '=', 'ft3.fish_process_type_id')
                ->whereColumn('dp3.production_id', 'p.id')
                ->whereNull('dp3.deleted_at')
                ->whereIn('dp3.stockable_type', self::FISH_TYPES)
                ->where(function ($fptQ): void {
                    $fptQ->whereNull('fpt3.name')
                        ->orWhereRaw('LOWER(TRIM(fpt3.name)) != ?', ['hgt']);
                });
        })->whereExists(function ($cSub): void {
            $cSub->selectRaw('1')
                ->from('charges as c_elig')
                ->join('charge_categories as cc_elig', 'cc_elig.id', '=', 'c_elig.charge_category_id')
                ->whereColumn('c_elig.id', 'p.charge_id')
                ->whereNull('c_elig.deleted_at')
                ->where('cc_elig.is_production', '=', 1)
                ->whereExists(function ($dcSub): void {
                    $dcSub->selectRaw('1')
                        ->from('detail_charges as dc_elig')
                        ->join('fish_types as ft_elig', 'ft_elig.id', '=', 'dc_elig.stockable_id')
                        ->whereColumn('dc_elig.charge_id', 'c_elig.id')
                        ->whereNull('dc_elig.deleted_at')
                        ->whereIn('dc_elig.stockable_type', self::FISH_TYPES)
                        ->where('ft_elig.type', '=', 'fresh');
                });
        });
        $pureHgtLinkedToEligibleChargeCount = (int) $pureHgtLinkedToEligibleChargeQuery->count();

        return [
            'soft_deleted_excluded' => [
                'production_fish_hgt' => [
                    'row_count' => (int) ($softDeletedFishProd->row_count ?? 0),
                    'weight' => (float) ($softDeletedFishProd->total_weight ?? 0.0),
                ],
                'production_guano_hgt' => [
                    'row_count' => (int) ($softDeletedGuanoProd->row_count ?? 0),
                    'weight' => (float) ($softDeletedGuanoProd->total_weight ?? 0.0),
                ],
                'charge_fish_hgt' => [
                    'row_count' => (int) ($softDeletedCharges->row_count ?? 0),
                    'weight' => (float) ($softDeletedCharges->total_weight ?? 0.0),
                ],
            ],
            'guano_hgt_catalog_and_period' => [
                'catalog_matches' => $guanoCatalogSummary,
                'period_exact_name_hgt' => [
                    'row_count' => (int) ($guanoExactPeriod->row_count ?? 0),
                    'weight' => (float) ($guanoExactPeriod->total_weight ?? 0.0),
                ],
                'period_process_hgt_all' => [
                    'row_count' => (int) ($guanoProcessExactOnly->row_count ?? 0),
                    'weight' => (float) ($guanoProcessExactOnly->total_weight ?? 0.0),
                ],
                'period_guano_hgt_substring_or_process_excluded_by_exact_name' => [
                    'row_count' => (int) ($guanoProcessOrNameHgtNotExact->row_count ?? 0),
                    'weight' => (float) ($guanoProcessOrNameHgtNotExact->total_weight ?? 0.0),
                ],
            ],
            'charge_fish_hgt_by_is_production' => [
                'is_production_1' => [
                    'row_count' => (int) ($chargesIsProd1->row_count ?? 0),
                    'weight' => (float) ($chargesIsProd1->total_weight ?? 0.0),
                ],
                'is_production_0_or_null' => [
                    'row_count' => (int) ($chargesIsProd0->row_count ?? 0),
                    'weight' => (float) ($chargesIsProd0->total_weight ?? 0.0),
                ],
            ],
            'stage7_batch_scope_summary' => [
                'productions_with_hgt_fish' => $totalHgtBatchCount,
                'pure_hgt_productions' => $pureHgtBatchCount,
                'mixed_hgt_and_non_hgt_productions' => $mixedHgtBatchCount,
                'pure_hgt_productions_linked_to_charge' => $pureHgtLinkedToChargeCount,
                'pure_hgt_productions_linked_to_eligible_charge' => $pureHgtLinkedToEligibleChargeCount,
            ],
            'null_field_counts' => $nullFieldCounts,
            'null_warnings' => $nullWarnings,
            'production_fish_hgt_breakdown' => $prodBreakdown,
        ];
    }

    private function validateDate(string $raw, string $field): string
    {
        $trimmed = trim($raw);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            throw new InvalidArgumentException("{$field} must be in YYYY-MM-DD format (got '{$raw}').");
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $trimmed);
            if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
                throw new InvalidArgumentException("{$field} is not a valid calendar date (got '{$raw}').");
            }
        } catch (Throwable) {
            throw new InvalidArgumentException("{$field} is not a valid calendar date (got '{$raw}').");
        }

        return $trimmed;
    }
}
