<?php

namespace App\Services\QualityControl;

use App\Models\QualityControl;
use App\Models\QualityControlItem;
use App\Models\QualityParameter;
use App\Models\QualitySetting;
use Illuminate\Support\Collection;

class QualityEvaluationService
{
    public const EU_GRADE_RANKS = [
        'extra' => 3,
        'a' => 2,
        'b' => 1,
        'non_admis' => 0,
    ];

    public const EU_DEFAULT_SCORES = [
        'extra' => ['status' => 'pass', 'score' => 100.0],
        'a' => ['status' => 'pass', 'score' => 85.0],
        'b' => ['status' => 'warning', 'score' => 65.0],
        'non_admis' => ['status' => 'fail', 'score' => 0.0],
    ];

    /**
     * Evaluate a single item against its QualityParameter and QualitySetting.
     *
     * @param  QualityParameter|null  $param
     * @param  array<string, mixed>   $rawInput
     * @param  QualitySetting|null    $settings
     * @return array<string, mixed>
     */
    public function evaluateItem(?QualityParameter $param, array $rawInput, ?QualitySetting $settings = null): array
    {
        $settings = $settings ?? QualitySetting::current();

        // Freeform legacy item with no parameter definition
        if ($param === null) {
            return $this->evaluateFreeformItem($rawInput);
        }

        $inputType = $param->input_type;
        $status = 'n_a';
        $score = null;
        $numericValue = null;
        $booleanValue = null;
        $displayValue = null;
        $euRank = null;
        $isNonAdmis = false;

        switch ($inputType) {
            case 'numeric_range':
                $rawNum = $rawInput['numeric_value'] ?? $rawInput['value'] ?? null;
                if ($rawNum !== null && $rawNum !== '' && is_numeric($rawNum)) {
                    $numericValue = round((float) $rawNum, 4);
                    $displayValue = $this->formatNumber($numericValue);
                    [$status, $score] = $this->evaluateNumericRange($numericValue, $param);
                }
                break;

            case 'eu_grade':
                $rawGrade = isset($rawInput['value']) ? strtolower(trim((string) $rawInput['value'])) : '';
                if ($rawGrade !== '' && array_key_exists($rawGrade, self::EU_GRADE_RANKS)) {
                    $displayValue = $rawGrade;
                    $euRank = self::EU_GRADE_RANKS[$rawGrade];
                    $isNonAdmis = ($rawGrade === 'non_admis');
                    $matched = $this->findOption($param->options, $rawGrade);
                    if ($matched !== null) {
                        $status = in_array($matched['status'] ?? '', ['pass', 'warning', 'fail'], true)
                            ? $matched['status']
                            : self::EU_DEFAULT_SCORES[$rawGrade]['status'];
                        $score = isset($matched['score']) && is_numeric($matched['score'])
                            ? (float) $matched['score']
                            : self::EU_DEFAULT_SCORES[$rawGrade]['score'];
                    } else {
                        $status = self::EU_DEFAULT_SCORES[$rawGrade]['status'];
                        $score = self::EU_DEFAULT_SCORES[$rawGrade]['score'];
                    }
                }
                break;

            case 'score_scale':
                $rawNum = $rawInput['numeric_value'] ?? $rawInput['value'] ?? null;
                if ($rawNum !== null && $rawNum !== '' && is_numeric($rawNum)) {
                    $numericValue = round((float) $rawNum, 4);
                    $scaleMin = $param->scale_min ?? 1;
                    $scaleMax = $param->scale_max ?? 5;
                    $displayValue = $this->formatNumber($numericValue);

                    if ($scaleMax <= $scaleMin) {
                        $pct = 100.0;
                    } elseif ($scaleMin <= 0) {
                        $pct = (($numericValue - $scaleMin) / ($scaleMax - $scaleMin)) * 100.0;
                    } else {
                        $pct = ($numericValue / $scaleMax) * 100.0;
                    }
                    $score = round(max(0.0, min(100.0, $pct)), 2);

                    if ($param->min_value !== null || $param->max_value !== null || $param->warning_min !== null || $param->warning_max !== null) {
                        [$status] = $this->evaluateNumericRange($numericValue, $param);
                    } else {
                        $passThreshold = (float) ($settings->min_pass_score_percent ?? 80.0);
                        $warnThreshold = (float) ($settings->min_warning_score_percent ?? 60.0);
                        if ($score >= $passThreshold) {
                            $status = 'pass';
                        } elseif ($score >= $warnThreshold) {
                            $status = 'warning';
                        } else {
                            $status = 'fail';
                        }
                    }
                }
                break;

            case 'boolean':
                $parsedBool = $this->parseNullableBoolean($rawInput['boolean_value'] ?? $rawInput['value'] ?? null);
                if ($parsedBool !== null) {
                    $booleanValue = $parsedBool;
                    $displayValue = $parsedBool ? 'true' : 'false';
                    $expected = $param->expected_boolean ?? true;
                    if ($parsedBool === $expected) {
                        $status = 'pass';
                        $score = 100.0;
                    } else {
                        $status = 'fail';
                        $score = 0.0;
                    }
                }
                break;

            case 'select':
                $rawVal = isset($rawInput['value']) ? trim((string) $rawInput['value']) : '';
                if ($rawVal !== '') {
                    $displayValue = $rawVal;
                    $matched = $this->findOption($param->options, $rawVal);
                    if ($matched !== null) {
                        $status = in_array($matched['status'] ?? '', ['pass', 'warning', 'fail'], true)
                            ? $matched['status']
                            : 'pass';
                        $score = isset($matched['score']) && is_numeric($matched['score'])
                            ? (float) $matched['score']
                            : $this->defaultScoreForStatus($status);
                    } else {
                        $status = 'pass';
                        $score = 100.0;
                    }
                }
                break;

            case 'text':
            default:
                $rawText = isset($rawInput['value']) ? trim((string) $rawInput['value']) : '';
                if ($rawText !== '') {
                    $displayValue = $rawText;
                    $explicitStatus = isset($rawInput['status']) ? strtolower(trim((string) $rawInput['status'])) : '';
                    $status = in_array($explicitStatus, ['pass', 'warning', 'fail'], true) ? $explicitStatus : 'pass';
                    $score = $status === 'fail' ? 0.0 : ($status === 'warning' ? 65.0 : null);
                }
                break;
        }

        $isCriticalBreach = (bool) $param->is_critical && $status === 'fail';
        $legacyResult = $this->mapStatusToLegacyResult($status);

        return [
            'quality_parameter_id' => (int) $param->id,
            'parameter_code' => $param->code,
            'parameter_type' => $param->input_type,
            'check_name' => $rawInput['check_name'] ?? $param->name_fr ?? $param->name_en ?? $param->code,
            'result' => $legacyResult,
            'status' => $status,
            'is_critical_breach' => $isCriticalBreach,
            'value' => $displayValue,
            'numeric_value' => $numericValue,
            'boolean_value' => $booleanValue,
            'unit' => $param->unit,
            'display_order' => isset($rawInput['display_order']) ? (int) $rawInput['display_order'] : (int) $param->display_order,
            'notes' => isset($rawInput['notes']) && trim((string) $rawInput['notes']) !== '' ? trim((string) $rawInput['notes']) : null,
            'threshold_snapshot' => $this->buildThresholdSnapshot($param, $score),
            '_score' => $score,
            '_weight' => max(0.01, (float) ($param->weight_score ?? 1.0)),
            '_eu_rank' => $euRank,
            '_is_non_admis' => $isNonAdmis,
            '_legacy_column' => $param->legacy_column,
            '_category' => $param->category,
        ];
    }

    /**
     * Evaluate full inspection items + legacy columns, sync both directions, persist items,
     * and update summary metrics on the QualityControl model.
     *
     * @param  QualityControl                  $qc
     * @param  array<int, array<string,mixed>> $submittedItems
     * @param  bool                            $replaceItems
     * @param  bool                            $manualDecisionOverride
     * @param  string|null                     $submittedDecision
     * @return QualityControl
     */
    public function evaluateAndPersist(
        QualityControl $qc,
        array $submittedItems = [],
        bool $replaceItems = false,
        bool $manualDecisionOverride = false,
        ?string $submittedDecision = null
    ): QualityControl {
        $settings = QualitySetting::current();
        $allParams = QualityParameter::withTrashed()->get();
        $paramsById = $allParams->keyBy('id');
        $paramsByCode = $allParams->keyBy('code');

        // Determine raw item list to evaluate
        if ($replaceItems) {
            $rawItems = $submittedItems;
        } else {
            // Preserve existing persisted items when caller didn't send `items` (e.g. partial legacy update)
            $existingItems = $qc->items()->get();
            $rawItems = $existingItems->map(static function (QualityControlItem $item): array {
                return [
                    'quality_parameter_id' => $item->quality_parameter_id,
                    'parameter_code' => $item->parameter_code,
                    'check_name' => $item->check_name,
                    'value' => $item->value,
                    'numeric_value' => $item->numeric_value,
                    'boolean_value' => $item->boolean_value,
                    'result' => $item->result,
                    'status' => $item->status,
                    'display_order' => $item->display_order,
                    'notes' => $item->notes,
                ];
            })->all();
        }

        // Capture legacy columns previously owned by persisted items before replacement
        $previousItemLegacyColumns = [];
        if ($replaceItems) {
            $existingIds = $qc->items()->pluck('quality_parameter_id')->filter()->all();
            foreach ($existingIds as $pid) {
                $p = $paramsById->get((int) $pid);
                if ($p && !empty($p->legacy_column)) {
                    $previousItemLegacyColumns[$p->legacy_column] = true;
                }
            }
        }

        // Index submitted legacy columns, filled legacy values, and parameter IDs
        $submittedLegacyColumns = [];
        $filledLegacyUpdates = [];
        $coveredLegacyColumns = [];
        $evaluatedParamIds = [];
        $evaluatedItems = [];

        foreach ($rawItems as $idx => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $param = $this->resolveParameter($raw, $paramsById, $paramsByCode);
            $evaluated = $this->evaluateItem($param, $raw, $settings);
            if (!isset($raw['display_order']) && $param === null) {
                $evaluated['display_order'] = ($idx + 1) * 10;
            }
            $evaluatedItems[] = $evaluated;

            if (!empty($evaluated['quality_parameter_id'])) {
                $evaluatedParamIds[(int) $evaluated['quality_parameter_id']] = true;
            }

            $legacyCol = $evaluated['_legacy_column'] ?? null;
            if (!empty($legacyCol)) {
                $submittedLegacyColumns[$legacyCol] = true;
                if ($evaluated['status'] !== 'n_a') {
                    $coveredLegacyColumns[$legacyCol] = true;
                    if (in_array($legacyCol, QualityControl::CRITERIA, true)) {
                        if ($evaluated['value'] !== null && array_key_exists($evaluated['value'], self::EU_GRADE_RANKS)) {
                            $filledLegacyUpdates[$legacyCol] = $evaluated['value'];
                        }
                    } elseif ($legacyCol === 'temperature' && $evaluated['numeric_value'] !== null) {
                        $filledLegacyUpdates['temperature'] = round((float) $evaluated['numeric_value'], 2);
                    }
                }
            }
        }

        // Direction 1: Sync evaluated items -> legacy columns on QualityControl (including explicit clears!)
        $legacyUpdates = [];
        if ($replaceItems) {
            foreach (array_keys($submittedLegacyColumns) as $legacyCol) {
                $coveredLegacyColumns[$legacyCol] = true;
                if (!array_key_exists($legacyCol, $filledLegacyUpdates)) {
                    $legacyUpdates[$legacyCol] = null;
                }
            }

            // If replacing with a non-empty checklist (e.g., switching fresh -> frozen), clear any
            // legacy column previously owned by removed checklist items unless explicitly changed in this request.
            if (!empty($submittedItems)) {
                foreach (array_keys($previousItemLegacyColumns) as $prevCol) {
                    if (!isset($submittedLegacyColumns[$prevCol]) && !$qc->wasChanged($prevCol)) {
                        $coveredLegacyColumns[$prevCol] = true;
                        $legacyUpdates[$prevCol] = null;
                    }
                }
            }
        }
        foreach ($filledLegacyUpdates as $col => $val) {
            $legacyUpdates[$col] = $val;
        }

        // Direction 2: Sync filled legacy columns on QualityControl -> items if not covered in items[]
        $shouldPersistSyntheticItems = !$replaceItems || empty($submittedItems);
        $syntheticItems = [];

        foreach (QualityControl::CRITERIA as $criterion) {
            if (isset($coveredLegacyColumns[$criterion])) {
                continue;
            }
            $val = array_key_exists($criterion, $legacyUpdates) ? $legacyUpdates[$criterion] : $qc->{$criterion};
            if ($val !== null && $val !== '') {
                $param = $allParams->first(fn (QualityParameter $p) => $p->legacy_column === $criterion && !$p->trashed())
                    ?? $allParams->first(fn (QualityParameter $p) => $p->legacy_column === $criterion);
                if ($param && !isset($evaluatedParamIds[(int) $param->id])) {
                    $eval = $this->evaluateItem($param, ['value' => $val], $settings);
                    $syntheticItems[] = $eval;
                    $evaluatedParamIds[(int) $param->id] = true;
                    $coveredLegacyColumns[$criterion] = true;
                }
            }
        }

        // Also check legacy `temperature` column when no thermal item was provided
        if (!isset($coveredLegacyColumns['temperature'])) {
            $tempVal = array_key_exists('temperature', $legacyUpdates) ? $legacyUpdates['temperature'] : $qc->temperature;
            if ($tempVal !== null && $tempVal !== '') {
                $storageType = strtolower((string) ($qc->storage_type ?? 'fresh'));
                $preferredCode = $storageType === 'frozen' ? 'core_temp_frozen' : 'core_temp_fresh';
                $tempParam = $paramsByCode->get($preferredCode)
                    ?? $allParams->first(fn (QualityParameter $p) => $p->legacy_column === 'temperature' && !$p->trashed());

                if ($tempParam && !isset($evaluatedParamIds[(int) $tempParam->id])) {
                    $eval = $this->evaluateItem($tempParam, ['numeric_value' => (float) $tempVal], $settings);
                    $syntheticItems[] = $eval;
                    $evaluatedParamIds[(int) $tempParam->id] = true;
                    $coveredLegacyColumns['temperature'] = true;
                }
            }
        }

        $allEvaluated = array_merge($evaluatedItems, $syntheticItems);

        // Persist items if replacing OR if we synthesized items for a brand-new legacy QC with no items yet
        if ($replaceItems || ($shouldPersistSyntheticItems && !empty($syntheticItems) && $qc->items()->count() === 0)) {
            $qc->items()->delete();
            foreach ($allEvaluated as $item) {
                $qc->items()->create([
                    'quality_parameter_id' => $item['quality_parameter_id'],
                    'parameter_code' => $item['parameter_code'],
                    'parameter_type' => $item['parameter_type'],
                    'check_name' => $item['check_name'],
                    'result' => $item['result'],
                    'status' => $item['status'],
                    'is_critical_breach' => $item['is_critical_breach'],
                    'value' => $item['value'],
                    'numeric_value' => $item['numeric_value'],
                    'boolean_value' => $item['boolean_value'],
                    'unit' => $item['unit'],
                    'threshold_snapshot' => $item['threshold_snapshot'],
                    'display_order' => $item['display_order'],
                    'notes' => $item['notes'],
                ]);
            }
        } elseif (!$replaceItems && !empty($syntheticItems)) {
            // Legacy update modified a legacy column not yet in items; upsert matching parameter rows
            foreach ($syntheticItems as $item) {
                if ($item['quality_parameter_id']) {
                    $qc->items()->updateOrCreate(
                        ['quality_parameter_id' => $item['quality_parameter_id']],
                        [
                            'parameter_code' => $item['parameter_code'],
                            'parameter_type' => $item['parameter_type'],
                            'check_name' => $item['check_name'],
                            'result' => $item['result'],
                            'status' => $item['status'],
                            'is_critical_breach' => $item['is_critical_breach'],
                            'value' => $item['value'],
                            'numeric_value' => $item['numeric_value'],
                            'boolean_value' => $item['boolean_value'],
                            'unit' => $item['unit'],
                            'threshold_snapshot' => $item['threshold_snapshot'],
                            'display_order' => $item['display_order'],
                            'notes' => $item['notes'],
                        ]
                    );
                }
            }
        }

        // Compute aggregate conformity metrics
        $summary = $this->aggregateEvaluation($allEvaluated, $qc, $legacyUpdates, $settings, $manualDecisionOverride, $submittedDecision);

        $updatePayload = array_merge($legacyUpdates, [
            'overall_grade' => $summary['overall_grade'],
            'decision' => $summary['decision'],
            'conformity_status' => $summary['conformity_status'],
            'conformity_score' => $summary['conformity_score'],
            'evaluated_params_count' => $summary['evaluated_params_count'],
            'failed_params_count' => $summary['failed_params_count'],
            'warning_params_count' => $summary['warning_params_count'],
            'critical_failed' => $summary['critical_failed'],
            'evaluation_summary' => $summary['evaluation_summary'],
        ]);

        if ($summary['reinspection_required']) {
            $updatePayload['reinspection_required'] = true;
        }

        $qc->update($updatePayload);

        return $qc;
    }

    /**
     * Pure aggregation helper (also directly callable for unit/preview evaluation without persistence).
     *
     * @param  array<int, array<string, mixed>>  $evaluatedItems
     * @param  QualityControl|null               $qc
     * @param  array<string, mixed>              $legacyUpdates
     * @param  QualitySetting|null               $settings
     * @return array<string, mixed>
     */
    public function aggregateEvaluation(
        array $evaluatedItems,
        ?QualityControl $qc = null,
        array $legacyUpdates = [],
        ?QualitySetting $settings = null,
        bool $manualDecisionOverride = false,
        ?string $submittedDecision = null
    ): array {
        $settings = $settings ?? QualitySetting::current();

        $evaluatedCount = 0;
        $passedCount = 0;
        $warningCount = 0;
        $failedCount = 0;
        $criticalFailed = false;
        $hasNonAdmis = false;
        $weightedSum = 0.0;
        $totalWeight = 0.0;
        $euRanks = [];
        $byCategory = [];
        $failedCodes = [];
        $warningCodes = [];
        $criticalCodes = [];

        foreach ($evaluatedItems as $item) {
            $status = $item['status'] ?? 'n_a';
            if ($status === 'n_a') {
                continue;
            }

            $evaluatedCount++;
            $cat = $item['_category'] ?? 'custom';
            if (!isset($byCategory[$cat])) {
                $byCategory[$cat] = ['evaluated' => 0, 'pass' => 0, 'warning' => 0, 'fail' => 0];
            }
            $byCategory[$cat]['evaluated']++;

            if ($status === 'pass') {
                $passedCount++;
                $byCategory[$cat]['pass']++;
            } elseif ($status === 'warning') {
                $warningCount++;
                $byCategory[$cat]['warning']++;
                if (!empty($item['parameter_code'])) {
                    $warningCodes[] = $item['parameter_code'];
                }
            } elseif ($status === 'fail') {
                $failedCount++;
                $byCategory[$cat]['fail']++;
                if (!empty($item['parameter_code'])) {
                    $failedCodes[] = $item['parameter_code'];
                }
            }

            if (!empty($item['is_critical_breach'])) {
                $criticalFailed = true;
                if (!empty($item['parameter_code'])) {
                    $criticalCodes[] = $item['parameter_code'];
                }
            }

            if (!empty($item['_is_non_admis'])) {
                $hasNonAdmis = true;
            }

            if (isset($item['_eu_rank']) && $item['_eu_rank'] !== null) {
                $euRanks[] = (int) $item['_eu_rank'];
            }

            if (isset($item['_score']) && $item['_score'] !== null) {
                $weight = max(0.01, (float) ($item['_weight'] ?? 1.0));
                $weightedSum += ((float) $item['_score']) * $weight;
                $totalWeight += $weight;
            }
        }

        // Also include any direct legacy EU grades on $qc if not already counted via items
        if ($qc !== null && empty($euRanks)) {
            foreach (QualityControl::CRITERIA as $criterion) {
                $val = array_key_exists($criterion, $legacyUpdates) ? $legacyUpdates[$criterion] : $qc->{$criterion};
                if ($val !== null && array_key_exists($val, self::EU_GRADE_RANKS)) {
                    $euRanks[] = self::EU_GRADE_RANKS[$val];
                    if ($val === 'non_admis') {
                        $hasNonAdmis = true;
                    }
                }
            }
        }

        $conformityScore = $totalWeight > 0 ? round($weightedSum / $totalWeight, 2) : null;

        // Compute EU overall grade if any EU grades exist
        $overallGrade = null;
        if (!empty($euRanks)) {
            $minRank = min($euRanks);
            $overallGrade = match ($minRank) {
                3 => QualityControl::GRADE_EXTRA,
                2 => QualityControl::GRADE_A,
                1 => QualityControl::GRADE_B,
                0 => QualityControl::GRADE_NON_ADMIS,
                default => null,
            };
        }

        // Compute conformity_status
        if ($evaluatedCount === 0) {
            $conformityStatus = 'pending';
        } elseif ($criticalFailed && (bool) $settings->auto_reject_on_critical_fail) {
            $conformityStatus = 'fail';
        } elseif ($hasNonAdmis && (bool) $settings->auto_reject_on_non_admis) {
            $conformityStatus = 'fail';
        } elseif ($settings->evaluation_mode === 'weighted_score' && $conformityScore !== null) {
            $passMin = (float) ($settings->min_pass_score_percent ?? 80.0);
            $warnMin = (float) ($settings->min_warning_score_percent ?? 60.0);
            if ($conformityScore < $warnMin) {
                $conformityStatus = 'fail';
            } elseif ($conformityScore < $passMin) {
                $conformityStatus = 'warning';
            } else {
                $conformityStatus = 'pass';
            }
        } else {
            // strict_worst (default HACCP mode)
            if ($failedCount > 0) {
                $conformityStatus = 'fail';
            } elseif ($warningCount > 0) {
                $conformityStatus = 'warning';
            } else {
                $conformityStatus = 'pass';
            }
        }

        // Compute decision
        $computedDecision = null;
        if ($overallGrade !== null) {
            $computedDecision = match ($overallGrade) {
                QualityControl::GRADE_EXTRA => 'accepted_premium',
                QualityControl::GRADE_A => 'accepted',
                QualityControl::GRADE_B => 'accepted_restricted',
                QualityControl::GRADE_NON_ADMIS => 'rejected',
                default => null,
            };

            if ($conformityStatus === 'fail') {
                $computedDecision = 'rejected';
            } elseif ($conformityStatus === 'warning' && in_array($computedDecision, ['accepted_premium', 'accepted'], true)) {
                $computedDecision = 'accepted_restricted';
            }
        } elseif ($conformityStatus !== 'pending') {
            $computedDecision = match ($conformityStatus) {
                'fail' => 'rejected',
                'warning' => 'accepted_restricted',
                'pass' => ($conformityScore !== null && $conformityScore >= 95.0) ? 'accepted_premium' : 'accepted',
                default => null,
            };
        }

        // Respect policy flags for auto-evaluation & manual override
        $decision = $computedDecision;
        $validDecisions = ['accepted_premium', 'accepted', 'accepted_restricted', 'rejected'];
        if (
            $submittedDecision !== null
            && in_array($submittedDecision, $validDecisions, true)
            && (
                !(bool) $settings->auto_evaluate_decision
                || ((bool) $settings->allow_manual_decision_override && $manualDecisionOverride)
            )
        ) {
            $decision = $submittedDecision;
        }

        $reinspectionRequired = (bool) ($qc?->reinspection_required ?? false);
        if ((bool) $settings->auto_reinspection_on_warning && in_array($conformityStatus, ['warning', 'fail'], true)) {
            $reinspectionRequired = true;
        }

        return [
            'overall_grade' => $overallGrade,
            'decision' => $decision,
            'conformity_status' => $conformityStatus,
            'conformity_score' => $conformityScore,
            'evaluated_params_count' => $evaluatedCount,
            'failed_params_count' => $failedCount,
            'warning_params_count' => $warningCount,
            'critical_failed' => $criticalFailed,
            'reinspection_required' => $reinspectionRequired,
            'evaluation_summary' => [
                'evaluation_mode' => $settings->evaluation_mode ?? 'strict_worst',
                'passed_count' => $passedCount,
                'warning_count' => $warningCount,
                'failed_count' => $failedCount,
                'evaluated_count' => $evaluatedCount,
                'critical_failed' => $criticalFailed,
                'critical_codes' => array_values(array_unique($criticalCodes)),
                'failed_codes' => array_values(array_unique($failedCodes)),
                'warning_codes' => array_values(array_unique($warningCodes)),
                'by_category' => $byCategory,
            ],
        ];
    }

    /**
     * Evaluate a numeric value against min/max and warning_min/warning_max.
     * Supports BOTH standard inner-warning bands (min <= warn_min <= warn_max <= max)
     * and outer-warning tolerance bands (warn_min < min or warn_max > max).
     *
     * @return array{0: string, 1: float}
     */
    private function evaluateNumericRange(float $value, QualityParameter $param): array
    {
        $min = $param->min_value !== null ? (float) $param->min_value : null;
        $max = $param->max_value !== null ? (float) $param->max_value : null;
        $warnMin = $param->warning_min !== null ? (float) $param->warning_min : null;
        $warnMax = $param->warning_max !== null ? (float) $param->warning_max : null;

        // Check lower bound
        $lowerFail = false;
        $lowerWarn = false;
        if ($min !== null && $warnMin !== null && $warnMin < $min) {
            // Outer warning band below min
            if ($value < $warnMin) {
                $lowerFail = true;
            } elseif ($value < $min) {
                $lowerWarn = true;
            }
        } else {
            if ($min !== null && $value < $min) {
                $lowerFail = true;
            } elseif ($warnMin !== null && $value < $warnMin) {
                $lowerWarn = true;
            }
        }

        // Check upper bound
        $upperFail = false;
        $upperWarn = false;
        if ($max !== null && $warnMax !== null && $warnMax > $max) {
            // Outer warning band above max
            if ($value > $warnMax) {
                $upperFail = true;
            } elseif ($value > $max) {
                $upperWarn = true;
            }
        } else {
            if ($max !== null && $value > $max) {
                $upperFail = true;
            } elseif ($warnMax !== null && $value > $warnMax) {
                $upperWarn = true;
            }
        }

        if ($lowerFail || $upperFail) {
            return ['fail', 0.0];
        }
        if ($lowerWarn || $upperWarn) {
            return ['warning', 65.0];
        }

        return ['pass', 100.0];
    }

    private function evaluateFreeformItem(array $rawInput): array
    {
        $rawStatus = strtolower(trim((string) ($rawInput['status'] ?? $rawInput['result'] ?? 'n_a')));
        $status = in_array($rawStatus, ['pass', 'warning', 'fail', 'n_a'], true) ? $rawStatus : 'n_a';
        $score = match ($status) {
            'pass' => 100.0,
            'warning' => 65.0,
            'fail' => 0.0,
            default => null,
        };

        $val = isset($rawInput['value']) && $rawInput['value'] !== '' ? (string) $rawInput['value'] : null;

        return [
            'quality_parameter_id' => null,
            'parameter_code' => isset($rawInput['parameter_code']) ? (string) $rawInput['parameter_code'] : null,
            'parameter_type' => isset($rawInput['parameter_type']) ? (string) $rawInput['parameter_type'] : 'text',
            'check_name' => trim((string) ($rawInput['check_name'] ?? 'Check')),
            'result' => $this->mapStatusToLegacyResult($status),
            'status' => $status,
            'is_critical_breach' => false,
            'value' => $val,
            'numeric_value' => isset($rawInput['numeric_value']) && is_numeric($rawInput['numeric_value']) ? (float) $rawInput['numeric_value'] : null,
            'boolean_value' => $this->parseNullableBoolean($rawInput['boolean_value'] ?? null),
            'unit' => isset($rawInput['unit']) ? (string) $rawInput['unit'] : null,
            'display_order' => isset($rawInput['display_order']) ? (int) $rawInput['display_order'] : 0,
            'notes' => isset($rawInput['notes']) && trim((string) $rawInput['notes']) !== '' ? trim((string) $rawInput['notes']) : null,
            'threshold_snapshot' => null,
            '_score' => $score,
            '_weight' => 1.0,
            '_eu_rank' => null,
            '_is_non_admis' => false,
            '_legacy_column' => null,
            '_category' => 'custom',
        ];
    }

    private function resolveParameter(array $raw, Collection $paramsById, Collection $paramsByCode): ?QualityParameter
    {
        if (!empty($raw['quality_parameter_id'])) {
            $found = $paramsById->get((int) $raw['quality_parameter_id']);
            if ($found instanceof QualityParameter) {
                return $found;
            }
        }
        if (!empty($raw['parameter_code'])) {
            $found = $paramsByCode->get((string) $raw['parameter_code']);
            if ($found instanceof QualityParameter) {
                return $found;
            }
        }
        return null;
    }

    private function findOption(?array $options, string $value): ?array
    {
        if (!is_array($options)) {
            return null;
        }
        foreach ($options as $opt) {
            if (is_array($opt) && isset($opt['value']) && strtolower((string) $opt['value']) === strtolower($value)) {
                return $opt;
            }
        }
        return null;
    }

    private function parseNullableBoolean(mixed $val): ?bool
    {
        if ($val === null || $val === '') {
            return null;
        }
        if (is_bool($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val)) {
            return (int) $val !== 0;
        }
        $str = strtolower(trim((string) $val));
        if (in_array($str, ['1', 'true', 'yes', 'oui', 'si', 'pass', 'ok'], true)) {
            return true;
        }
        if (in_array($str, ['0', 'false', 'no', 'non', 'fail', 'ko'], true)) {
            return false;
        }
        return null;
    }

    private function mapStatusToLegacyResult(string $status): string
    {
        return match ($status) {
            'pass', 'warning' => 'pass',
            'fail' => 'fail',
            default => 'n_a',
        };
    }

    private function defaultScoreForStatus(string $status): float
    {
        return match ($status) {
            'pass' => 100.0,
            'warning' => 65.0,
            default => 0.0,
        };
    }

    private function formatNumber(float $val): string
    {
        return rtrim(rtrim(number_format($val, 4, '.', ''), '0'), '.');
    }

    private function buildThresholdSnapshot(QualityParameter $param, ?float $score): array
    {
        return [
            'code' => $param->code,
            'name_fr' => $param->name_fr,
            'name_en' => $param->name_en,
            'name_es' => $param->name_es,
            'category' => $param->category,
            'input_type' => $param->input_type,
            'unit' => $param->unit,
            'min_value' => $param->min_value !== null ? (float) $param->min_value : null,
            'max_value' => $param->max_value !== null ? (float) $param->max_value : null,
            'warning_min' => $param->warning_min !== null ? (float) $param->warning_min : null,
            'warning_max' => $param->warning_max !== null ? (float) $param->warning_max : null,
            'target_value' => $param->target_value !== null ? (float) $param->target_value : null,
            'scale_min' => $param->scale_min,
            'scale_max' => $param->scale_max,
            'expected_boolean' => $param->expected_boolean,
            'is_critical' => (bool) $param->is_critical,
            'is_required' => (bool) $param->is_required,
            'show_on_certificate' => (bool) $param->show_on_certificate,
            'weight_score' => (float) ($param->weight_score ?? 1.0),
            'score' => $score,
        ];
    }
}
