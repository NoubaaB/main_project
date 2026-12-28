<?php

namespace App\Console\Commands;

use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeHgtReconciliationService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Strictly read-only Artisan command to reconcile PRODUCTION_HGT_YIELD
 * against real ERP data and its 5 isolated fixtures.
 */
class ReconcileBusinessKnowledgeRule extends Command
{
    protected $signature = 'ai:reconcile-hgt
        {--from=2026-01-01 : Inclusive start date (YYYY-MM-DD)}
        {--to=2026-11-30 : Inclusive end date (YYYY-MM-DD)}
        {--json : Output machine-readable JSON}';

    protected $description = 'Read-only side-by-side reconciliation of PRODUCTION_HGT_YIELD (Old Draft v1 vs Draft v2 vs Revised Draft v3) against real DB data and isolated fixtures.';

    public function handle(BusinessKnowledgeHgtReconciliationService $reconciliationService): int
    {
        $fromOpt = $this->option('from');
        $toOpt = $this->option('to');
        $asJson = (bool) $this->option('json');

        $dateFrom = is_string($fromOpt) && trim($fromOpt) !== '' ? trim($fromOpt) : '2026-01-01';
        $dateTo = is_string($toOpt) && trim($toOpt) !== '' ? trim($toOpt) : '2026-11-30';

        try {
            $report = $reconciliationService->reconcile($dateFrom, $dateTo);
        } catch (Throwable $e) {
            if ($asJson) {
                $this->line(json_encode([
                    'ok' => false,
                    'read_only' => true,
                    'error' => $e->getMessage(),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
            } else {
                $this->error('Reconciliation failed: ' . $e->getMessage());
            }

            return self::FAILURE;
        }

        if ($asJson) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->renderHumanReport($report);
        }

        return ($report['ok'] ?? false) === true ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param array<string, mixed> $report
     */
    private function renderHumanReport(array $report): void
    {
        $rule = $report['rule'] ?? [];
        $period = $report['period'] ?? [];
        $fixtures = $report['fixtures'] ?? [];
        $engine = $report['engine'] ?? [];
        $reference = $report['reference'] ?? [];
        $reconciliation = $report['reconciliation'] ?? [];
        $revisedV2 = $report['revised_v2'] ?? [];
        $revisedV3 = $report['revised_v3'] ?? [];
        $comparison = $report['comparison'] ?? [];
        $diagnostics = $report['diagnostics'] ?? [];
        $doubleCount = $report['double_count_check'] ?? [];
        $v2DoubleCount = $revisedV2['double_count_check'] ?? [];
        $v3DoubleCount = $revisedV3['double_count_check'] ?? [];

        $this->info('=== Business Knowledge Pilot Reconciliation: Old Draft v1 vs Draft v2 vs Revised Draft v3 (READ-ONLY) ===');
        $this->line(sprintf(
            'Rule: %s | Unit: %s | Precision: %s | Rounding: %s | Zero Denom: %s',
            (string) ($rule['code'] ?? 'PRODUCTION_HGT_YIELD'),
            (string) ($rule['unit'] ?? '%'),
            (string) ($rule['precision'] ?? 2),
            (string) ($rule['rounding_mode'] ?? 'half_up'),
            (string) ($rule['zero_denominator_policy'] ?? 'cannot_calculate')
        ));
        $this->line(sprintf(
            'Period: %s .. %s | Double-Count Guard (v1 / v2 / v3): %s / %s / %s',
            (string) ($period['date_from'] ?? ''),
            (string) ($period['date_to'] ?? ''),
            ($doubleCount['valid'] ?? false) ? 'PASS' : 'FAIL',
            ($v2DoubleCount['valid'] ?? false) ? 'PASS' : 'FAIL',
            ($v3DoubleCount['valid'] ?? false) ? 'PASS' : 'FAIL'
        ));
        $this->newLine();

        // 0. Side-by-Side Old Draft v1 vs Draft v2 vs Revised Draft v3 Comparison Table
        $compV1 = $comparison['v1'] ?? [];
        $compV2 = $comparison['v2'] ?? [];
        $compV3 = $comparison['v3'] ?? [];
        $compDeltasV3V2 = $comparison['deltas_v3_vs_v2'] ?? [];
        $v1InputsComp = $compV1['inputs'] ?? [];
        $v2InputsComp = $compV2['inputs'] ?? [];
        $v3InputsComp = $compV3['inputs'] ?? [];

        $formatVal = static function (mixed $val, mixed $status): string {
            if ($val !== null) {
                return number_format((float) $val, 2, '.', '') . '%';
            }

            return (string) ($status ?? 'n/a');
        };

        $this->info('0. Side-by-Side Comparison: Old Draft v1 vs Draft v2 vs Revised Draft v3');
        $this->table(
            ['Metric / Variable', 'Old Draft v1', 'Draft v2', 'Revised Draft v3', 'Delta (v3 - v2)'],
            [
                [
                    'hgt_fish_production_weight (kg)',
                    number_format((float) ($v1InputsComp['hgt_fish_production_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($v2InputsComp['hgt_fish_production_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($v3InputsComp['hgt_fish_production_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($compDeltasV3V2['hgt_fish_production_weight'] ?? 0.0), 2, '.', ''),
                ],
                [
                    'hgt_guano_production_weight (kg)',
                    number_format((float) ($v1InputsComp['hgt_guano_production_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($v2InputsComp['hgt_guano_production_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($v3InputsComp['hgt_guano_production_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($compDeltasV3V2['hgt_guano_production_weight'] ?? 0.0), 2, '.', ''),
                ],
                [
                    'hgt_charge_weight (kg)',
                    number_format((float) ($v1InputsComp['hgt_charge_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($v2InputsComp['hgt_charge_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($v3InputsComp['hgt_charge_weight'] ?? 0.0), 2, '.', ''),
                    number_format((float) ($compDeltasV3V2['hgt_charge_weight'] ?? 0.0), 2, '.', ''),
                ],
                [
                    'Yield Result (Engine)',
                    $formatVal($compV1['engine_value'] ?? null, $compV1['engine_status'] ?? null),
                    $formatVal($compV2['engine_value'] ?? null, $compV2['engine_status'] ?? null),
                    $formatVal($compV3['engine_value'] ?? null, $compV3['engine_status'] ?? null),
                    $compDeltasV3V2['yield_percent'] !== null ? number_format((float) $compDeltasV3V2['yield_percent'], 2, '.', '') . '%' : 'n/a',
                ],
                [
                    'Yield Result (Reference)',
                    $formatVal($compV1['reference_value'] ?? null, $compV1['engine_status'] ?? null),
                    $formatVal($compV2['reference_value'] ?? null, $compV2['engine_status'] ?? null),
                    $formatVal($compV3['reference_value'] ?? null, $compV3['engine_status'] ?? null),
                    '—',
                ],
                [
                    'HGT Fish-Only Ratio (%)',
                    '—',
                    ($compV2['fish_only_ratio_percent'] ?? null) !== null
                        ? number_format((float) $compV2['fish_only_ratio_percent'], 2, '.', '') . '%'
                        : 'cannot_calculate',
                    ($compV3['fish_only_ratio_percent'] ?? null) !== null
                        ? number_format((float) $compV3['fish_only_ratio_percent'], 2, '.', '') . '%'
                        : 'cannot_calculate',
                    ($compDeltasV3V2['fish_only_ratio_percent'] ?? null) !== null
                        ? number_format((float) $compDeltasV3V2['fish_only_ratio_percent'], 2, '.', '') . '%'
                        : 'n/a',
                ],
                [
                    'Engine vs Ref Delta',
                    $compV1['reconciliation_delta'] !== null ? number_format((float) $compV1['reconciliation_delta'], 6, '.', '') : 'MISMATCH',
                    $compV2['reconciliation_delta'] !== null ? number_format((float) $compV2['reconciliation_delta'], 6, '.', '') : 'MISMATCH',
                    $compV3['reconciliation_delta'] !== null ? number_format((float) $compV3['reconciliation_delta'], 6, '.', '') : 'MISMATCH',
                    '—',
                ],
                [
                    'Isolated Fixtures Passed',
                    sprintf('%d/%d', (int) ($compV1['fixtures_passed'] ?? 0), (int) ($compV1['fixtures_total'] ?? 0)),
                    sprintf('%d/%d', (int) ($compV2['fixtures_passed'] ?? 0), (int) ($compV2['fixtures_total'] ?? 0)),
                    sprintf('%d/%d', (int) ($compV3['fixtures_passed'] ?? 0), (int) ($compV3['fixtures_total'] ?? 0)),
                    '—',
                ],
                [
                    'Reconciliation Matched',
                    ($compV1['matched'] ?? false) ? 'YES' : 'NO',
                    ($compV2['matched'] ?? false) ? 'YES' : 'NO',
                    ($compV3['matched'] ?? false) ? 'YES' : 'NO',
                    ($comparison['all_reconciled'] ?? false) ? 'ALL PASS' : 'CHECK',
                ],
            ]
        );
        $this->newLine();

        // 1. Isolated Fixtures (Draft v1, Draft v2 & Draft v3)
        $fixSummary = $fixtures['summary'] ?? [];
        $v2FixSummary = $revisedV2['fixtures']['summary'] ?? [];
        $v3FixSummary = $revisedV3['fixtures']['summary'] ?? [];
        $this->info(sprintf(
            '1. Isolated Fixtures Verification — Draft v1 (%d/%d passed) | Draft v2 (%d/%d passed) | Draft v3 (%d/%d passed)',
            (int) ($fixSummary['passed'] ?? 0),
            (int) ($fixSummary['total'] ?? 0),
            (int) ($v2FixSummary['passed'] ?? 0),
            (int) ($v2FixSummary['total'] ?? 0),
            (int) ($v3FixSummary['passed'] ?? 0),
            (int) ($v3FixSummary['total'] ?? 0)
        ));
        $fixtureRows = [];
        foreach (($fixtures['results'] ?? []) as $fx) {
            $inputs = $fx['mock_inputs'] ?? [];
            $fixtureRows[] = [
                (string) ($fx['index'] ?? ''),
                (string) ($fx['name'] ?? ''),
                sprintf(
                    'fish=%s, guano=%s, charge=%s',
                    (string) ($inputs['hgt_fish_production_weight'] ?? 0),
                    (string) ($inputs['hgt_guano_production_weight'] ?? 0),
                    (string) ($inputs['hgt_charge_weight'] ?? 0)
                ),
                $fx['expected_value'] !== null ? number_format((float) $fx['expected_value'], 2) . '%' : (string) ($fx['expected_status'] ?? ''),
                $fx['actual_value'] !== null ? number_format((float) $fx['actual_value'], 2) . '%' : (string) ($fx['actual_status'] ?? ''),
                ($fx['passed'] ?? false) ? 'PASS' : 'FAIL',
            ];
        }
        $this->table(['#', 'Fixture', 'Inputs', 'Expected', 'Actual', 'Result'], $fixtureRows);
        $this->newLine();

        // 2. Real Data Engine vs Reference Cross-Check
        $this->info('2. Real-Data Engine vs Independent Reference Cross-Check');
        $varDeltas = $reconciliation['variable_deltas'] ?? [];
        $engineInputs = $engine['inputs'] ?? [];
        $engineDetails = $engine['variable_details'] ?? [];
        $refInputs = $reference['inputs'] ?? [];
        $refDetails = $reference['details'] ?? [];

        $varRows = [];
        foreach (['hgt_fish_production_weight', 'hgt_guano_production_weight', 'hgt_charge_weight'] as $varName) {
            $varRows[] = [
                $varName,
                number_format((float) ($engineInputs[$varName] ?? 0.0), 2, '.', ''),
                number_format((float) ($refInputs[$varName] ?? 0.0), 2, '.', ''),
                number_format((float) ($varDeltas[$varName] ?? 0.0), 6, '.', ''),
                (string) ($engineDetails[$varName]['row_count'] ?? 0),
                (string) ($refDetails[$varName]['row_count'] ?? 0),
                (string) ($refDetails[$varName]['null_field_count'] ?? 0),
            ];
        }
        $this->table(
            ['Variable', 'Engine (kg)', 'Reference (kg)', 'Delta', 'Engine Rows', 'Ref Rows', 'Null Weights'],
            $varRows
        );

        $engValStr = $engine['value'] !== null
            ? number_format((float) $engine['value'], 2, '.', '') . '%'
            : (string) ($engine['status'] ?? 'n/a');
        $refValStr = $reference['value'] !== null
            ? number_format((float) $reference['value'], 2, '.', '') . '%'
            : (string) ($reference['status'] ?? 'n/a');
        $deltaStr = $reconciliation['reconciliation_delta'] !== null
            ? number_format((float) $reconciliation['reconciliation_delta'], 6, '.', '')
            : 'MISMATCH';

        $this->line(sprintf(
            'Draft v1 Yield Result -> Engine: %s (status=%s) | Reference: %s (status=%s) | Reconciliation Delta: %s | Matched: %s',
            $engValStr,
            (string) ($engine['status'] ?? ''),
            $refValStr,
            (string) ($reference['status'] ?? ''),
            $deltaStr,
            ($reconciliation['matched'] ?? false) ? 'YES' : 'NO'
        ));
        $this->newLine();

        // 2b. Revised Draft v2 Engine vs Reference Cross-Check
        $this->info('2b. Revised Draft v2: Real-Data Engine vs Independent Reference Cross-Check');
        $v2Engine = $revisedV2['engine'] ?? [];
        $v2Ref = $revisedV2['reference'] ?? [];
        $v2Recon = $revisedV2['reconciliation'] ?? [];
        $v2VarDeltas = $v2Recon['variable_deltas'] ?? [];
        $v2EngineInputs = $v2Engine['inputs'] ?? [];
        $v2EngineDetails = $v2Engine['variable_details'] ?? [];
        $v2RefInputs = $v2Ref['inputs'] ?? [];
        $v2RefDetails = $v2Ref['details'] ?? [];

        $v2VarRows = [];
        foreach (['hgt_fish_production_weight', 'hgt_guano_production_weight', 'hgt_charge_weight'] as $varName) {
            $v2VarRows[] = [
                $varName,
                number_format((float) ($v2EngineInputs[$varName] ?? 0.0), 2, '.', ''),
                number_format((float) ($v2RefInputs[$varName] ?? 0.0), 2, '.', ''),
                number_format((float) ($v2VarDeltas[$varName] ?? 0.0), 6, '.', ''),
                (string) ($v2EngineDetails[$varName]['row_count'] ?? 0),
                (string) ($v2RefDetails[$varName]['row_count'] ?? 0),
                (string) ($v2RefDetails[$varName]['null_field_count'] ?? 0),
            ];
        }
        $this->table(
            ['Variable (v2)', 'Engine (kg)', 'Reference (kg)', 'Delta', 'Engine Rows', 'Ref Rows', 'Null Weights'],
            $v2VarRows
        );

        $v2EngValStr = ($v2Engine['value'] ?? null) !== null
            ? number_format((float) $v2Engine['value'], 2, '.', '') . '%'
            : (string) ($v2Engine['status'] ?? 'n/a');
        $v2RefValStr = ($v2Ref['value'] ?? null) !== null
            ? number_format((float) $v2Ref['value'], 2, '.', '') . '%'
            : (string) ($v2Ref['status'] ?? 'n/a');
        $v2DeltaStr = ($v2Recon['reconciliation_delta'] ?? null) !== null
            ? number_format((float) $v2Recon['reconciliation_delta'], 6, '.', '')
            : 'MISMATCH';
        $fishOnlyRatio = $revisedV2['fish_only_ratio'] ?? [];
        $fishOnlyStr = ($fishOnlyRatio['value'] ?? null) !== null
            ? number_format((float) $fishOnlyRatio['value'], 2, '.', '') . '%'
            : (string) ($fishOnlyRatio['status'] ?? 'cannot_calculate');

        $this->line(sprintf(
            'Draft v2 Yield Result -> Engine: %s (status=%s) | Reference: %s (status=%s) | Delta: %s | Matched: %s | HGT Fish-Only Ratio: %s',
            $v2EngValStr,
            (string) ($v2Engine['status'] ?? ''),
            $v2RefValStr,
            (string) ($v2Ref['status'] ?? ''),
            $v2DeltaStr,
            ($v2Recon['matched'] ?? false) ? 'YES' : 'NO',
            $fishOnlyStr
        ));
        $this->newLine();

        // 2c. Revised Draft v3 Engine vs Reference Cross-Check
        $this->info('2c. Revised Draft v3 (Linked Eligible Charge Numerator): Real-Data Engine vs Independent Reference Cross-Check');
        $v3Engine = $revisedV3['engine'] ?? [];
        $v3Ref = $revisedV3['reference'] ?? [];
        $v3Recon = $revisedV3['reconciliation'] ?? [];
        $v3VarDeltas = $v3Recon['variable_deltas'] ?? [];
        $v3EngineInputs = $v3Engine['inputs'] ?? [];
        $v3EngineDetails = $v3Engine['variable_details'] ?? [];
        $v3RefInputs = $v3Ref['inputs'] ?? [];
        $v3RefDetails = $v3Ref['details'] ?? [];

        $v3VarRows = [];
        foreach (['hgt_fish_production_weight', 'hgt_guano_production_weight', 'hgt_charge_weight'] as $varName) {
            $v3VarRows[] = [
                $varName,
                number_format((float) ($v3EngineInputs[$varName] ?? 0.0), 2, '.', ''),
                number_format((float) ($v3RefInputs[$varName] ?? 0.0), 2, '.', ''),
                number_format((float) ($v3VarDeltas[$varName] ?? 0.0), 6, '.', ''),
                (string) ($v3EngineDetails[$varName]['row_count'] ?? 0),
                (string) ($v3RefDetails[$varName]['row_count'] ?? 0),
                (string) ($v3RefDetails[$varName]['null_field_count'] ?? 0),
            ];
        }
        $this->table(
            ['Variable (v3)', 'Engine (kg)', 'Reference (kg)', 'Delta', 'Engine Rows', 'Ref Rows', 'Null Weights'],
            $v3VarRows
        );

        $v3EngValStr = ($v3Engine['value'] ?? null) !== null
            ? number_format((float) $v3Engine['value'], 2, '.', '') . '%'
            : (string) ($v3Engine['status'] ?? 'n/a');
        $v3RefValStr = ($v3Ref['value'] ?? null) !== null
            ? number_format((float) $v3Ref['value'], 2, '.', '') . '%'
            : (string) ($v3Ref['status'] ?? 'n/a');
        $v3DeltaStr = ($v3Recon['reconciliation_delta'] ?? null) !== null
            ? number_format((float) $v3Recon['reconciliation_delta'], 6, '.', '')
            : 'MISMATCH';
        $v3FishOnlyRatio = $revisedV3['fish_only_ratio'] ?? [];
        $v3FishOnlyStr = ($v3FishOnlyRatio['value'] ?? null) !== null
            ? number_format((float) $v3FishOnlyRatio['value'], 2, '.', '') . '%'
            : (string) ($v3FishOnlyRatio['status'] ?? 'cannot_calculate');

        $this->line(sprintf(
            'Draft v3 Yield Result -> Engine: %s (status=%s) | Reference: %s (status=%s) | Delta: %s | Matched: %s | HGT Fish-Only Ratio: %s',
            $v3EngValStr,
            (string) ($v3Engine['status'] ?? ''),
            $v3RefValStr,
            (string) ($v3Ref['status'] ?? ''),
            $v3DeltaStr,
            ($v3Recon['matched'] ?? false) ? 'YES' : 'NO',
            $v3FishOnlyStr
        ));
        $this->newLine();

        // 3. Catalog & Data-Quality Diagnostics
        $this->info('3. Catalog & Data-Quality Diagnostics (Read-Only)');

        $sd = $diagnostics['soft_deleted_excluded'] ?? [];
        $this->line(sprintf(
            'Soft-deleted excluded in period: Prod Fish HGT=%d rows (%.2f kg), Prod Guano HGT=%d rows (%.2f kg), Charge Fish HGT=%d rows (%.2f kg)',
            (int) ($sd['production_fish_hgt']['row_count'] ?? 0),
            (float) ($sd['production_fish_hgt']['weight'] ?? 0.0),
            (int) ($sd['production_guano_hgt']['row_count'] ?? 0),
            (float) ($sd['production_guano_hgt']['weight'] ?? 0.0),
            (int) ($sd['charge_fish_hgt']['row_count'] ?? 0),
            (float) ($sd['charge_fish_hgt']['weight'] ?? 0.0)
        ));

        $guanoDiag = $diagnostics['guano_hgt_catalog_and_period'] ?? [];
        $this->line(sprintf(
            'Guano HGT in period: exact name="hgt"=%d rows (%.2f kg) | process="HGT"=%d rows (%.2f kg) | non-exact "Guano HGT"/substring=%d rows (%.2f kg)',
            (int) ($guanoDiag['period_exact_name_hgt']['row_count'] ?? 0),
            (float) ($guanoDiag['period_exact_name_hgt']['weight'] ?? 0.0),
            (int) ($guanoDiag['period_process_hgt_all']['row_count'] ?? 0),
            (float) ($guanoDiag['period_process_hgt_all']['weight'] ?? 0.0),
            (int) ($guanoDiag['period_guano_hgt_substring_or_process_excluded_by_exact_name']['row_count'] ?? 0),
            (float) ($guanoDiag['period_guano_hgt_substring_or_process_excluded_by_exact_name']['weight'] ?? 0.0)
        ));

        $catalogMatches = $guanoDiag['catalog_matches'] ?? [];
        if (!empty($catalogMatches)) {
            $catRows = [];
            foreach ($catalogMatches as $gm) {
                $catRows[] = [
                    (string) $gm['id'],
                    (string) ($gm['name_fr'] ?? ''),
                    (string) ($gm['name_en'] ?? ''),
                    (string) ($gm['process'] ?? ''),
                    $gm['exact_name_hgt_match'] ? 'YES' : 'NO',
                    $gm['process_hgt_match'] ? 'YES' : 'NO',
                    $gm['soft_deleted'] ? 'YES' : 'NO',
                ];
            }
            $this->table(
                ['Guano ID', 'name_fr', 'name_en', 'process', 'Exact "hgt"', 'process="HGT"', 'Deleted'],
                $catRows
            );
        }

        $chargeSplit = $diagnostics['charge_fish_hgt_by_is_production'] ?? [];
        $this->line(sprintf(
            'Charge Fish HGT in period by charge_categories.is_production: is_production=1 -> %d rows (%.2f kg) | is_production=0/NULL -> %d rows (%.2f kg)',
            (int) ($chargeSplit['is_production_1']['row_count'] ?? 0),
            (float) ($chargeSplit['is_production_1']['weight'] ?? 0.0),
            (int) ($chargeSplit['is_production_0_or_null']['row_count'] ?? 0),
            (float) ($chargeSplit['is_production_0_or_null']['weight'] ?? 0.0)
        ));

        $prodBreakdown = $diagnostics['production_fish_hgt_breakdown'] ?? [];
        if (!empty($prodBreakdown)) {
            $pbRows = [];
            foreach ($prodBreakdown as $pb) {
                $pbRows[] = [
                    (string) ($pb['warehouse_operation'] ?? 'NULL'),
                    (string) ($pb['fish_type_type'] ?? 'NULL'),
                    (string) $pb['row_count'],
                    number_format((float) $pb['weight'], 2, '.', ''),
                ];
            }
            $this->table(['warehouse_operation', 'fish_types.type', 'Rows', 'Weight (kg)'], $pbRows);
        }

        $batchScope = $diagnostics['stage7_batch_scope_summary'] ?? [];
        if (!empty($batchScope)) {
            $this->line(sprintf(
                'Stage 7 Batch Scope in period: Productions w/ HGT=%d | Pure-HGT=%d | Mixed HGT+Non-HGT=%d | Pure-HGT Linked to Charge=%d | Pure-HGT Linked to Eligible Charge=%d',
                (int) ($batchScope['productions_with_hgt_fish'] ?? 0),
                (int) ($batchScope['pure_hgt_productions'] ?? 0),
                (int) ($batchScope['mixed_hgt_and_non_hgt_productions'] ?? 0),
                (int) ($batchScope['pure_hgt_productions_linked_to_charge'] ?? 0),
                (int) ($batchScope['pure_hgt_productions_linked_to_eligible_charge'] ?? 0)
            ));
        }

        $nullWarnings = $diagnostics['null_warnings'] ?? [];
        if (!empty($nullWarnings)) {
            foreach ($nullWarnings as $warn) {
                $this->warn('Warning: ' . $warn);
            }
        } else {
            $this->line('Null weight warnings: none');
        }
    }
}
