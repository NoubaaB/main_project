<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessRuleVersion;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Safe, standalone Query Builder aggregator for Business Knowledge rule variables.
 *
 * Security & Domain Invariants:
 * - Zero raw SQL interpolation: all source keys, aggregate functions, aggregate fields,
 *   and filter fields are resolved exclusively through strict PHP `match` whitelists
 *   backed by `BusinessKnowledgeSourceRegistry`, with parameterized query bindings.
 * - Independent per-variable aggregation: each variable runs its own standalone query
 *   against its registered source (never joining `detail_productions` to `detail_charges`).
 * - Soft-deleted transactions (`deleted_at IS NOT NULL`) are excluded on headers, details,
 *   and `warehouse_balances`; historical active transactions referencing later soft-deleted
 *   catalog items (`fish_types`, `fish_process_types`, `guano_types`, `charge_categories`)
 *   remain included per Owner Decision #5.
 * - Polymorphic `stockable_type` matches both canonical (`FishType`, `GuanoType`, `PackageType`)
 *   and legacy FQCN (`App\Models\FishType`, `App\Models\GuanoType`, `App\Models\PackageType`).
 * - Explicit data-quality null checking in a single aggregate query per variable.
 */
class BusinessKnowledgeDomainAggregator
{
    private const WEIGHT_METRIC_FIELDS = [
        'weight',
        'weight_invoice',
        'total_weight',
        'remaining_weight',
        'fresh_reception_weight',
        'frozen_production_weight',
        'guano_production_weight',
        'equilibrium',
    ];

    private const PRICE_METRIC_FIELDS = [
        'total_price',
        'tva_amount',
        'total_ttc',
        'secondary_packaging_cost',
    ];

    private const BOX_METRIC_FIELDS = [
        'nbr_box',
        'package_count',
    ];

    private const PRODUCTION_HEADER_WEIGHT_FIELDS = [
        'total_weight',
        'fresh_reception_weight',
        'frozen_production_weight',
        'guano_production_weight',
        'equilibrium',
    ];

    private const CHARGE_HEADER_WEIGHT_FIELDS = [
        'total_weight',
        'total_weight_invoice',
    ];

    private const BOOLEAN_FILTER_FIELDS = [
        'production_has_hgt_fish',
        'production_only_hgt_fish',
        'production_linked_to_eligible_hgt_charge',
        'linked_to_hgt_production',
        'linked_to_pure_hgt_production',
        'charge_is_production',
        'is_finished',
    ];

    public function __construct(
        private readonly BusinessKnowledgeSourceRegistry $sourceRegistry
    ) {}

    /**
     * Owner Decision #6: Validate before execution that variables sharing the same `source_key`
     * do not silently overlap/double-count additive metrics, and refuse mixing header totals
     * with detail weights on the same rule.
     *
     * @return array{valid: bool, errors: array<int, string>}
     */
    public function validateNoDoubleCounting(AiBusinessRuleVersion $version): array
    {
        $variables = is_array($version->variables) ? $version->variables : [];
        $errors = [];

        $hasProdHeaderWeights = false;
        $hasProdDetailWeights = false;
        $hasChargeHeaderWeights = false;
        $hasChargeDetailWeights = false;

        $bySource = [];

        foreach ($variables as $var) {
            if (!is_array($var)) {
                continue;
            }

            $sourceKey = trim((string) ($var['source_key'] ?? ''));
            $field = trim((string) ($var['field'] ?? ''));
            $aggregate = strtoupper(trim((string) ($var['aggregate'] ?? '')));

            if ($sourceKey === 'productions_header' && in_array($field, self::PRODUCTION_HEADER_WEIGHT_FIELDS, true)) {
                $hasProdHeaderWeights = true;
            }
            if ($sourceKey === 'production_details' && $field === 'weight') {
                $hasProdDetailWeights = true;
            }
            if ($sourceKey === 'charges_header' && in_array($field, self::CHARGE_HEADER_WEIGHT_FIELDS, true)) {
                $hasChargeHeaderWeights = true;
            }
            if ($sourceKey === 'charge_details' && in_array($field, ['weight', 'weight_invoice'], true)) {
                $hasChargeDetailWeights = true;
            }

            if ($sourceKey !== '') {
                $bySource[$sourceKey][] = [
                    'name' => trim((string) ($var['name'] ?? '')),
                    'source_key' => $sourceKey,
                    'field' => $field,
                    'aggregate' => $aggregate,
                    'family' => $this->metricFamilyForField($field),
                    'filters' => is_array($var['filters'] ?? null) ? $var['filters'] : [],
                ];
            }
        }

        if ($hasProdHeaderWeights && $hasProdDetailWeights) {
            $errors[] = 'Double-count guard: cannot mix productions_header weight totals with production_details weights in the same rule.';
        }

        if ($hasChargeHeaderWeights && $hasChargeDetailWeights) {
            $errors[] = 'Double-count guard: cannot mix charges_header weight totals with charge_details weights in the same rule.';
        }

        foreach ($bySource as $sourceKey => $vars) {
            $count = count($vars);
            if ($count < 2) {
                continue;
            }

            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $a = $vars[$i];
                    $b = $vars[$j];

                    if (!$this->isPotentiallyDoubleCountingPair($a, $b)) {
                        continue;
                    }

                    if (!$this->areFilterSetsDisjoint($a['filters'], $b['filters'])) {
                        $errors[] = "Double-count guard: variables '{$a['name']}' and '{$b['name']}' share source '{$sourceKey}' and metric '{$a['family']}' without mutually exclusive filters.";
                    }
                }
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => array_values(array_unique($errors)),
        ];
    }

    /**
     * Aggregate every declared variable independently against its registered data source.
     *
     * @param array<string, mixed> $runtimeFilters Validated runtime filters (date_from, date_to, etc.)
     * @return array{
     *     ok: bool,
     *     status: string,
     *     values: array<string, ?float>,
     *     details: array<string, array<string, mixed>>,
     *     warnings: array<int, string>,
     *     error: ?string
     * }
     */
    public function aggregateVersionVariables(AiBusinessRuleVersion $version, array $runtimeFilters = []): array
    {
        $variables = is_array($version->variables) ? $version->variables : [];
        $nullPolicy = in_array((string) $version->null_policy, AiBusinessRuleVersion::NULL_POLICIES, true)
            ? (string) $version->null_policy
            : AiBusinessRuleVersion::NULL_EXPLICIT_WARNING;

        $values = [];
        $details = [];
        $warnings = [];

        foreach ($variables as $varDef) {
            if (!is_array($varDef)) {
                return [
                    'ok' => false,
                    'status' => 'validation_error',
                    'values' => [],
                    'details' => [],
                    'warnings' => [],
                    'error' => 'Malformed variable definition in rule version.',
                ];
            }

            $varName = trim((string) ($varDef['name'] ?? ''));
            $sourceKey = trim((string) ($varDef['source_key'] ?? ''));
            $aggregate = strtoupper(trim((string) ($varDef['aggregate'] ?? '')));
            $field = trim((string) ($varDef['field'] ?? ''));
            $varFilters = is_array($varDef['filters'] ?? null) ? $varDef['filters'] : [];

            if (
                $varName === ''
                || !$this->sourceRegistry->hasSource($sourceKey)
                || !$this->sourceRegistry->isFieldAllowedForAggregate($sourceKey, $field, $aggregate)
            ) {
                return [
                    'ok' => false,
                    'status' => 'validation_error',
                    'values' => [],
                    'details' => [],
                    'warnings' => [],
                    'error' => "Variable '{$varName}' references an unregistered source, field, or aggregate.",
                ];
            }

            try {
                $varOutcome = $this->aggregateSingleVariable(
                    varName: $varName,
                    sourceKey: $sourceKey,
                    aggregate: $aggregate,
                    field: $field,
                    variableFilters: $varFilters,
                    runtimeFilters: $runtimeFilters,
                    nullPolicy: $nullPolicy
                );
            } catch (InvalidArgumentException $e) {
                return [
                    'ok' => false,
                    'status' => 'validation_error',
                    'values' => [],
                    'details' => [],
                    'warnings' => $warnings,
                    'error' => $e->getMessage(),
                ];
            } catch (Throwable $e) {
                return [
                    'ok' => false,
                    'status' => 'error',
                    'values' => [],
                    'details' => [],
                    'warnings' => $warnings,
                    'error' => "Data aggregation failed for variable '{$varName}'.",
                ];
            }

            foreach ($varOutcome['warnings'] as $w) {
                $warnings[] = $w;
            }

            $details[$varName] = $varOutcome['detail'];
            $values[$varName] = $varOutcome['value'];

            if (!$varOutcome['ok']) {
                return [
                    'ok' => false,
                    'status' => $varOutcome['status'],
                    'values' => $values,
                    'details' => $details,
                    'warnings' => array_values(array_unique($warnings)),
                    'error' => $varOutcome['error'],
                ];
            }
        }

        return [
            'ok' => true,
            'status' => 'ok',
            'values' => $values,
            'details' => $details,
            'warnings' => array_values(array_unique($warnings)),
            'error' => null,
        ];
    }

    /**
     * Execute one standalone Query Builder aggregation for a single rule variable.
     *
     * @param array<int, array<string, mixed>> $variableFilters
     * @param array<string, mixed> $runtimeFilters
     * @return array{
     *     ok: bool,
     *     status: string,
     *     value: ?float,
     *     detail: array<string, mixed>,
     *     warnings: array<int, string>,
     *     error: ?string
     * }
     */
    private function aggregateSingleVariable(
        string $varName,
        string $sourceKey,
        string $aggregate,
        string $field,
        array $variableFilters,
        array $runtimeFilters,
        string $nullPolicy
    ): array {
        $query = $this->buildBaseSourceQuery($sourceKey);

        foreach ($variableFilters as $filter) {
            if (!is_array($filter)) {
                continue;
            }
            $filterField = trim((string) ($filter['field'] ?? ''));
            $filterOp = trim((string) ($filter['op'] ?? ''));
            $filterValue = $filter['value'] ?? null;

            if (
                !$this->sourceRegistry->isFilterFieldAllowed($sourceKey, $filterField)
                || !$this->sourceRegistry->isFilterOperatorAllowed($filterOp)
            ) {
                return [
                    'ok' => false,
                    'status' => 'validation_error',
                    'value' => null,
                    'detail' => [],
                    'warnings' => [],
                    'error' => "Disallowed filter '{$filterField}' or operator '{$filterOp}' on source '{$sourceKey}'.",
                ];
            }

            $this->applyWhitelistedFilter($query, $sourceKey, $filterField, $filterOp, $filterValue);
        }

        $warnings = [];
        $dateCol = $this->resolveDateColumn($sourceKey);

        if (!empty($runtimeFilters['date_from'])) {
            $from = $this->validateDate((string) $runtimeFilters['date_from'], 'date_from');
            $query->where($dateCol, '>=', $from);
        }
        if (!empty($runtimeFilters['date_to'])) {
            $to = $this->validateDate((string) $runtimeFilters['date_to'], 'date_to');
            $nextDay = Carbon::createFromFormat('Y-m-d', $to)->addDay()->format('Y-m-d');
            $query->where($dateCol, '<', $nextDay);
        }

        foreach ($runtimeFilters as $rtKey => $rtValue) {
            if (in_array($rtKey, ['date_from', 'date_to'], true) || $rtValue === null || $rtValue === '') {
                continue;
            }

            if (!$this->sourceRegistry->isFilterFieldAllowed($sourceKey, $rtKey)) {
                $warnings[] = "Runtime filter '{$rtKey}' does not apply to source '{$sourceKey}' on variable '{$varName}'.";
                continue;
            }

            $this->applyWhitelistedFilter(
                $query,
                $sourceKey,
                $rtKey,
                BusinessKnowledgeSourceRegistry::OP_EQ,
                $rtValue
            );
        }

        $aggCol = $this->resolveAggregateColumn($sourceKey, $field);
        $aggExpr = match ($aggregate) {
            BusinessKnowledgeSourceRegistry::AGG_SUM => "SUM({$aggCol})",
            BusinessKnowledgeSourceRegistry::AGG_AVG => "AVG({$aggCol})",
            BusinessKnowledgeSourceRegistry::AGG_COUNT => "COUNT({$aggCol})",
        };

        $row = $query
            ->selectRaw("COUNT(*) as row_count, SUM(CASE WHEN {$aggCol} IS NULL THEN 1 ELSE 0 END) as null_field_count, {$aggExpr} as agg_value")
            ->first();

        $rowCount = (int) ($row->row_count ?? 0);
        $nullFieldCount = (int) ($row->null_field_count ?? 0);
        $rawAgg = $row->agg_value ?? null;

        if ($rowCount === 0) {
            $value = match ($aggregate) {
                BusinessKnowledgeSourceRegistry::AGG_COUNT => 0.0,
                BusinessKnowledgeSourceRegistry::AGG_SUM => 0.0,
                BusinessKnowledgeSourceRegistry::AGG_AVG => null,
            };

            return [
                'ok' => true,
                'status' => 'ok',
                'value' => $value,
                'detail' => [
                    'source_key' => $sourceKey,
                    'aggregate' => $aggregate,
                    'field' => $field,
                    'row_count' => 0,
                    'null_field_count' => 0,
                    'value' => $value,
                ],
                'warnings' => $warnings,
                'error' => null,
            ];
        }

        if ($nullFieldCount > 0) {
            $warnings[] = "Variable '{$varName}': {$nullFieldCount} matching row(s) have NULL '{$field}'.";

            if ($nullPolicy === AiBusinessRuleVersion::NULL_MISSING_REFUSES) {
                return [
                    'ok' => false,
                    'status' => 'missing_input',
                    'value' => null,
                    'detail' => [
                        'source_key' => $sourceKey,
                        'aggregate' => $aggregate,
                        'field' => $field,
                        'row_count' => $rowCount,
                        'null_field_count' => $nullFieldCount,
                        'value' => null,
                    ],
                    'warnings' => $warnings,
                    'error' => "Variable '{$varName}' refused under missing_refuses policy: {$nullFieldCount} matching row(s) have NULL '{$field}'.",
                ];
            }
        }

        if ($rawAgg === null) {
            // All matching rows had NULL in the aggregated column
            if ($aggregate === BusinessKnowledgeSourceRegistry::AGG_SUM) {
                $value = 0.0;
            } elseif ($aggregate === BusinessKnowledgeSourceRegistry::AGG_COUNT) {
                $value = 0.0;
            } else {
                // AVG of all-NULL rows
                $value = $nullPolicy === AiBusinessRuleVersion::NULL_TREAT_AS_ZERO ? 0.0 : null;
            }
        } else {
            $value = (float) $rawAgg;
        }

        return [
            'ok' => true,
            'status' => 'ok',
            'value' => $value,
            'detail' => [
                'source_key' => $sourceKey,
                'aggregate' => $aggregate,
                'field' => $field,
                'row_count' => $rowCount,
                'null_field_count' => $nullFieldCount,
                'value' => $value,
            ],
            'warnings' => $warnings,
            'error' => null,
        ];
    }

    /**
     * Build a standalone Query Builder for a whitelisted source.
     * Excludes soft-deleted transaction rows while keeping historical transactions whose
     * catalog items (`fish_types`, `fish_process_types`, `guano_types`, `charge_categories`)
     * were soft-deleted later (Owner Decision #5).
     */
    private function buildBaseSourceQuery(string $sourceKey): Builder
    {
        return match ($sourceKey) {
            'production_details' => DB::table('detail_productions as dp')
                ->join('productions as p', 'p.id', '=', 'dp.production_id')
                ->leftJoin('fish_types as ft', function ($join): void {
                    $join->on('ft.id', '=', 'dp.stockable_id')
                        ->whereIn('dp.stockable_type', ['FishType', 'App\\Models\\FishType']);
                })
                ->leftJoin('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
                ->leftJoin('guano_types as gt', function ($join): void {
                    $join->on('gt.id', '=', 'dp.stockable_id')
                        ->whereIn('dp.stockable_type', ['GuanoType', 'App\\Models\\GuanoType']);
                })
                ->whereNull('dp.deleted_at')
                ->whereNull('p.deleted_at'),

            'productions_header' => DB::table('productions as p')
                ->whereNull('p.deleted_at'),

            'charge_details' => DB::table('detail_charges as dc')
                ->join('charges as c', 'c.id', '=', 'dc.charge_id')
                ->leftJoin('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
                ->leftJoin('fish_types as ft', function ($join): void {
                    $join->on('ft.id', '=', 'dc.stockable_id')
                        ->whereIn('dc.stockable_type', ['FishType', 'App\\Models\\FishType']);
                })
                ->leftJoin('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
                ->leftJoin('guano_types as gt', function ($join): void {
                    $join->on('gt.id', '=', 'dc.stockable_id')
                        ->whereIn('dc.stockable_type', ['GuanoType', 'App\\Models\\GuanoType']);
                })
                ->whereNull('dc.deleted_at')
                ->whereNull('c.deleted_at'),

            'charges_header' => DB::table('charges as c')
                ->leftJoin('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
                ->whereNull('c.deleted_at'),

            'shipping_details' => DB::table('detail_shippings as ds')
                ->join('shippings as s', 's.id', '=', 'ds.shipping_id')
                ->leftJoin('fish_types as ft', function ($join): void {
                    $join->on('ft.id', '=', 'ds.stockable_id')
                        ->whereIn('ds.stockable_type', ['FishType', 'App\\Models\\FishType']);
                })
                ->leftJoin('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
                ->leftJoin('guano_types as gt', function ($join): void {
                    $join->on('gt.id', '=', 'ds.stockable_id')
                        ->whereIn('ds.stockable_type', ['GuanoType', 'App\\Models\\GuanoType']);
                })
                ->whereNull('ds.deleted_at')
                ->whereNull('s.deleted_at'),

            'warehouse_balances' => DB::table('warehouse_balances as wb')
                ->leftJoin('fish_types as ft', function ($join): void {
                    $join->on('ft.id', '=', 'wb.stockable_id')
                        ->whereIn('wb.stockable_type', ['FishType', 'App\\Models\\FishType']);
                })
                ->leftJoin('fish_process_types as fpt', 'fpt.id', '=', 'ft.fish_process_type_id')
                ->leftJoin('guano_types as gt', function ($join): void {
                    $join->on('gt.id', '=', 'wb.stockable_id')
                        ->whereIn('wb.stockable_type', ['GuanoType', 'App\\Models\\GuanoType']);
                })
                ->whereNull('wb.deleted_at'),
        };
    }

    private function resolveDateColumn(string $sourceKey): string
    {
        return match ($sourceKey) {
            'production_details', 'productions_header' => 'p.date',
            'charge_details', 'charges_header' => 'c.date',
            'shipping_details' => 's.date',
            'warehouse_balances' => 'wb.date',
        };
    }

    private function resolveAggregateColumn(string $sourceKey, string $field): string
    {
        return match ($sourceKey) {
            'production_details' => match ($field) {
                'weight' => 'dp.weight',
                'total_price' => 'dp.total_price',
                'nbr_box' => 'dp.nbr_box',
                'secondary_packaging_cost' => 'dp.secondary_packaging_cost',
                'id' => 'dp.id',
            },
            'productions_header' => match ($field) {
                'total_weight' => 'p.total_weight',
                'total_price' => 'p.total_price',
                'fresh_reception_weight' => 'p.fresh_reception_weight',
                'frozen_production_weight' => 'p.frozen_production_weight',
                'guano_production_weight' => 'p.guano_production_weight',
                'equilibrium' => 'p.equilibrium',
                'id' => 'p.id',
            },
            'charge_details' => match ($field) {
                'weight' => 'dc.weight',
                'weight_invoice' => 'dc.weight_invoice',
                'total_price' => 'dc.total_price',
                'nbr_box' => 'dc.nbr_box',
                'id' => 'dc.id',
            },
            'charges_header' => match ($field) {
                'total_weight' => 'c.total_weight',
                'total_weight_invoice' => 'c.total_weight_invoice',
                'total_price' => 'c.total_price',
                'tva_amount' => 'c.tva_amount',
                'total_ttc' => 'c.total_ttc',
                'id' => 'c.id',
            },
            'shipping_details' => match ($field) {
                'weight' => 'ds.weight',
                'total_price' => 'ds.total_price',
                'nbr_box' => 'ds.nbr_box',
                'id' => 'ds.id',
            },
            'warehouse_balances' => match ($field) {
                'total_weight' => 'wb.total_weight',
                'remaining_weight' => 'wb.remaining_weight',
                'total_price' => 'wb.total_price',
                'package_count' => 'wb.package_count',
                'id' => 'wb.id',
            },
        };
    }

    private function applyWhitelistedFilter(
        Builder $query,
        string $sourceKey,
        string $filterField,
        string $op,
        mixed $value
    ): void {
        $this->applySingleFilter($query, $sourceKey, $filterField, $op, $value);
    }

    private function applySingleFilter(
        Builder $query,
        string $sourceKey,
        string $filterField,
        string $op,
        mixed $value
    ): void {
        if (
            $sourceKey === 'production_details'
            && in_array($filterField, ['production_has_hgt_fish', 'production_only_hgt_fish', 'production_linked_to_eligible_hgt_charge'], true)
        ) {
            $expected = $this->parseStrictBooleanFilter($filterField, $op, $value);
            if ($filterField === 'production_has_hgt_fish') {
                $this->applyProductionHasHgtFishFilter($query, 'p.id', $expected);
            } elseif ($filterField === 'production_only_hgt_fish') {
                $this->applyProductionOnlyHgtFishFilter($query, 'p.id', $expected);
            } else {
                $this->applyProductionLinkedToEligibleHgtChargeFilter($query, 'p.charge_id', $expected);
            }
            return;
        }

        if (
            $sourceKey === 'charge_details'
            && in_array($filterField, ['linked_to_hgt_production', 'linked_to_pure_hgt_production'], true)
        ) {
            $expected = $this->parseStrictBooleanFilter($filterField, $op, $value);
            $pureOnly = $filterField === 'linked_to_pure_hgt_production';
            $this->applyLinkedToHgtProductionFilter($query, $pureOnly, $expected);
            return;
        }

        if ($filterField === 'stockable_type') {
            $col = $this->resolveStockableTypeColumn($sourceKey);
            $this->applyStockableTypeFilter($query, $col, $op, $value);
            return;
        }

        if ($filterField === 'guano_type_name') {
            $this->applyMultiColumnFilter(
                $query,
                ['gt.name_fr', 'gt.name_en', 'gt.name_es', 'gt.name_in_invoice'],
                $op,
                $value
            );
            return;
        }

        if ($filterField === 'fish_type_id') {
            $typeCol = $this->resolveStockableTypeColumn($sourceKey);
            $idCol = $this->resolveStockableIdColumn($sourceKey);
            $this->applyPolymorphicIdFilter($query, $typeCol, $idCol, ['FishType', 'App\\Models\\FishType'], $op, $value);
            return;
        }

        if ($filterField === 'guano_type_id') {
            $typeCol = $this->resolveStockableTypeColumn($sourceKey);
            $idCol = $this->resolveStockableIdColumn($sourceKey);
            $this->applyPolymorphicIdFilter($query, $typeCol, $idCol, ['GuanoType', 'App\\Models\\GuanoType'], $op, $value);
            return;
        }

        if (in_array($filterField, ['charge_is_production', 'is_finished'], true) && is_scalar($value)) {
            $boolVal = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolVal !== null) {
                $value = $boolVal ? 1 : 0;
            }
        }

        $colExpr = $this->resolveFilterColumnExpression($sourceKey, $filterField);
        $this->applyColumnCondition($query, $colExpr, $op, $value);
    }

    private function parseStrictBooleanFilter(string $filterField, string $op, mixed $value): bool
    {
        if (!in_array($op, [BusinessKnowledgeSourceRegistry::OP_EQ, BusinessKnowledgeSourceRegistry::OP_NEQ], true)) {
            throw new InvalidArgumentException("Filter '{$filterField}' only supports '=' or '!=' operators.");
        }

        if (is_bool($value)) {
            $parsed = $value;
        } elseif (is_int($value) && ($value === 0 || $value === 1)) {
            $parsed = $value === 1;
        } elseif (is_string($value)) {
            $norm = strtolower(trim($value));
            if ($norm === 'true' || $norm === '1') {
                $parsed = true;
            } elseif ($norm === 'false' || $norm === '0') {
                $parsed = false;
            } else {
                throw new InvalidArgumentException("Filter '{$filterField}' requires a boolean value (true/false/1/0).");
            }
        } else {
            throw new InvalidArgumentException("Filter '{$filterField}' requires a boolean value (true/false/1/0).");
        }

        return $op === BusinessKnowledgeSourceRegistry::OP_NEQ ? !$parsed : $parsed;
    }

    private function applyProductionHasHgtFishFilter(Builder $query, string $outerProductionIdColumn, bool $expected): void
    {
        $hasHgtFish = function (Builder $sub) use ($outerProductionIdColumn): void {
            $sub->selectRaw('1')
                ->from('detail_productions as dp2')
                ->join('fish_types as ft2', 'ft2.id', '=', 'dp2.stockable_id')
                ->join('fish_process_types as fpt2', 'fpt2.id', '=', 'ft2.fish_process_type_id')
                ->whereColumn('dp2.production_id', $outerProductionIdColumn)
                ->whereNull('dp2.deleted_at')
                ->whereIn('dp2.stockable_type', ['FishType', 'App\\Models\\FishType'])
                ->whereRaw('LOWER(TRIM(fpt2.name)) = ?', ['hgt']);
        };

        if ($expected) {
            $query->whereExists($hasHgtFish);
        } else {
            $query->whereNotExists($hasHgtFish);
        }
    }

    private function applyProductionOnlyHgtFishFilter(Builder $query, string $outerProductionIdColumn, bool $expected): void
    {
        $hasHgtFish = function (Builder $sub) use ($outerProductionIdColumn): void {
            $sub->selectRaw('1')
                ->from('detail_productions as dp2')
                ->join('fish_types as ft2', 'ft2.id', '=', 'dp2.stockable_id')
                ->join('fish_process_types as fpt2', 'fpt2.id', '=', 'ft2.fish_process_type_id')
                ->whereColumn('dp2.production_id', $outerProductionIdColumn)
                ->whereNull('dp2.deleted_at')
                ->whereIn('dp2.stockable_type', ['FishType', 'App\\Models\\FishType'])
                ->whereRaw('LOWER(TRIM(fpt2.name)) = ?', ['hgt']);
        };

        $hasNonHgtFish = function (Builder $sub) use ($outerProductionIdColumn): void {
            $sub->selectRaw('1')
                ->from('detail_productions as dp3')
                ->leftJoin('fish_types as ft3', 'ft3.id', '=', 'dp3.stockable_id')
                ->leftJoin('fish_process_types as fpt3', 'fpt3.id', '=', 'ft3.fish_process_type_id')
                ->whereColumn('dp3.production_id', $outerProductionIdColumn)
                ->whereNull('dp3.deleted_at')
                ->whereIn('dp3.stockable_type', ['FishType', 'App\\Models\\FishType'])
                ->where(function (Builder $q): void {
                    $q->whereNull('fpt3.name')
                        ->orWhereRaw('LOWER(TRIM(fpt3.name)) != ?', ['hgt']);
                });
        };

        if ($expected) {
            $query->whereExists($hasHgtFish)
                ->whereNotExists($hasNonHgtFish);
        } else {
            $query->where(function (Builder $q) use ($hasHgtFish, $hasNonHgtFish): void {
                $q->whereNotExists($hasHgtFish)
                    ->orWhereExists($hasNonHgtFish);
            });
        }
    }

    private function applyProductionLinkedToEligibleHgtChargeFilter(Builder $query, string $outerChargeIdColumn, bool $expected): void
    {
        $hasEligibleCharge = function (Builder $sub) use ($outerChargeIdColumn): void {
            $sub->selectRaw('1')
                ->from('charges as c_elig')
                ->join('charge_categories as cc_elig', 'cc_elig.id', '=', 'c_elig.charge_category_id')
                ->whereColumn('c_elig.id', $outerChargeIdColumn)
                ->whereNull('c_elig.deleted_at')
                ->where('cc_elig.is_production', '=', 1)
                ->whereExists(function (Builder $dcSub): void {
                    $dcSub->selectRaw('1')
                        ->from('detail_charges as dc_elig')
                        ->join('fish_types as ft_elig', 'ft_elig.id', '=', 'dc_elig.stockable_id')
                        ->whereColumn('dc_elig.charge_id', 'c_elig.id')
                        ->whereNull('dc_elig.deleted_at')
                        ->whereIn('dc_elig.stockable_type', ['FishType', 'App\\Models\\FishType'])
                        ->where('ft_elig.type', '=', 'fresh');
                });
        };

        if ($expected) {
            $query->whereNotNull($outerChargeIdColumn)
                ->whereExists($hasEligibleCharge);
        } else {
            $query->where(function (Builder $q) use ($outerChargeIdColumn, $hasEligibleCharge): void {
                $q->whereNull($outerChargeIdColumn)
                    ->orWhereNotExists($hasEligibleCharge);
            });
        }
    }

    private function applyLinkedToHgtProductionFilter(Builder $query, bool $pureOnly, bool $expected): void
    {
        $linkedProduction = function (Builder $sub) use ($pureOnly): void {
            $sub->selectRaw('1')
                ->from('productions as p2')
                ->whereColumn('p2.charge_id', 'c.id')
                ->whereNull('p2.deleted_at');

            if ($pureOnly) {
                $this->applyProductionOnlyHgtFishFilter($sub, 'p2.id', true);
            } else {
                $this->applyProductionHasHgtFishFilter($sub, 'p2.id', true);
            }
        };

        if ($expected) {
            $query->whereExists($linkedProduction);
        } else {
            $query->whereNotExists($linkedProduction);
        }
    }

    private function resolveStockableTypeColumn(string $sourceKey): string
    {
        return match ($sourceKey) {
            'production_details' => 'dp.stockable_type',
            'charge_details' => 'dc.stockable_type',
            'shipping_details' => 'ds.stockable_type',
            'warehouse_balances' => 'wb.stockable_type',
        };
    }

    private function resolveStockableIdColumn(string $sourceKey): string
    {
        return match ($sourceKey) {
            'production_details' => 'dp.stockable_id',
            'charge_details' => 'dc.stockable_id',
            'shipping_details' => 'ds.stockable_id',
            'warehouse_balances' => 'wb.stockable_id',
        };
    }

    private function resolveFilterColumnExpression(string $sourceKey, string $filterField): string
    {
        return match ($sourceKey) {
            'production_details' => match ($filterField) {
                'fish_process_type_name' => 'fpt.name',
                'fish_process_type_id' => 'ft.fish_process_type_id',
                'fish_process_legacy' => 'ft.process',
                'fish_type_type' => 'ft.type',
                'fish_family_id' => 'ft.fish_family_id',
                'guano_process' => 'gt.process',
                'production_category_id' => 'p.production_category_id',
                'detail_production_category_id' => 'dp.detail_production_category_id',
                'production_type' => 'p.production_type',
                'warehouse_id' => 'dp.warehouse_id',
                'warehouse_operation' => 'dp.warehouse_operation',
                'supplier_id' => 'p.supplier_id',
                'client_id' => 'p.client_id',
            },
            'productions_header' => match ($filterField) {
                'production_category_id' => 'p.production_category_id',
                'production_type' => 'p.production_type',
                'supplier_id' => 'p.supplier_id',
                'client_id' => 'p.client_id',
                'fishery_id' => 'p.fishery_id',
                'ship_id' => 'p.ship_id',
                'origin_id' => 'p.origin_id',
            },
            'charge_details' => match ($filterField) {
                'fish_process_type_name' => 'fpt.name',
                'fish_process_type_id' => 'ft.fish_process_type_id',
                'fish_process_legacy' => 'ft.process',
                'fish_type_type' => 'ft.type',
                'fish_family_id' => 'ft.fish_family_id',
                'guano_process' => 'gt.process',
                'charge_category_id' => 'c.charge_category_id',
                'charge_is_production' => 'cc.is_production',
                'detail_charge_category_id' => 'dc.detail_charge_category_id',
                'warehouse_id' => 'dc.warehouse_id',
                'warehouse_operation' => 'dc.warehouse_operation',
                'supplier_id' => 'COALESCE(dc.supplier_id, c.supplier_id)',
            },
            'charges_header' => match ($filterField) {
                'charge_category_id' => 'c.charge_category_id',
                'charge_is_production' => 'cc.is_production',
                'supplier_id' => 'c.supplier_id',
                'fishery_id' => 'c.fishery_id',
                'ship_id' => 'c.ship_id',
                'origin_id' => 'c.origin_id',
            },
            'shipping_details' => match ($filterField) {
                'fish_process_type_name' => 'fpt.name',
                'fish_process_legacy' => 'ft.process',
                'guano_process' => 'gt.process',
                'shipping_category_id' => 's.shipping_category_id',
                'direction' => 's.direction',
                'client_id' => 's.client_id',
                'warehouse_id' => 'ds.warehouse_id',
            },
            'warehouse_balances' => match ($filterField) {
                'fish_process_type_name' => 'fpt.name',
                'fish_process_legacy' => 'ft.process',
                'guano_process' => 'gt.process',
                'warehouse_id' => 'wb.warehouse_id',
                'is_finished' => 'wb.is_finished',
            },
        };
    }

    private function applyStockableTypeFilter(Builder $query, string $col, string $op, mixed $value): void
    {
        switch ($op) {
            case BusinessKnowledgeSourceRegistry::OP_EQ:
            case BusinessKnowledgeSourceRegistry::OP_EQ_CI:
                $variants = $this->expandStockableTypeVariants((string) $value);
                $query->whereIn($col, $variants);
                break;

            case BusinessKnowledgeSourceRegistry::OP_NEQ:
                $variants = $this->expandStockableTypeVariants((string) $value);
                $query->where(function (Builder $q) use ($col, $variants): void {
                    $q->whereNull($col)->orWhereNotIn($col, $variants);
                });
                break;

            case BusinessKnowledgeSourceRegistry::OP_IN:
                $all = [];
                foreach ((array) $value as $item) {
                    foreach ($this->expandStockableTypeVariants((string) $item) as $v) {
                        $all[] = $v;
                    }
                }
                $query->whereIn($col, array_values(array_unique($all)));
                break;

            case BusinessKnowledgeSourceRegistry::OP_NOT_IN:
                $all = [];
                foreach ((array) $value as $item) {
                    foreach ($this->expandStockableTypeVariants((string) $item) as $v) {
                        $all[] = $v;
                    }
                }
                $all = array_values(array_unique($all));
                $query->where(function (Builder $q) use ($col, $all): void {
                    $q->whereNull($col)->orWhereNotIn($col, $all);
                });
                break;

            default:
                $this->applyColumnCondition($query, $col, $op, $value);
                break;
        }
    }

    /**
     * @param array<int, string> $typeVariants
     */
    private function applyPolymorphicIdFilter(
        Builder $query,
        string $typeCol,
        string $idCol,
        array $typeVariants,
        string $op,
        mixed $value
    ): void {
        switch ($op) {
            case BusinessKnowledgeSourceRegistry::OP_EQ:
            case BusinessKnowledgeSourceRegistry::OP_EQ_CI:
                $query->whereIn($typeCol, $typeVariants)
                    ->where($idCol, '=', (int) $value);
                break;

            case BusinessKnowledgeSourceRegistry::OP_NEQ:
                $query->where(function (Builder $q) use ($typeCol, $idCol, $typeVariants, $value): void {
                    $q->whereNull($typeCol)
                        ->orWhereNotIn($typeCol, $typeVariants)
                        ->orWhereNull($idCol)
                        ->orWhere($idCol, '!=', (int) $value);
                });
                break;

            case BusinessKnowledgeSourceRegistry::OP_IN:
                $ids = array_values(array_map('intval', (array) $value));
                $query->whereIn($typeCol, $typeVariants)
                    ->whereIn($idCol, $ids);
                break;

            case BusinessKnowledgeSourceRegistry::OP_NOT_IN:
                $ids = array_values(array_map('intval', (array) $value));
                $query->where(function (Builder $q) use ($typeCol, $idCol, $typeVariants, $ids): void {
                    $q->whereNull($typeCol)
                        ->orWhereNotIn($typeCol, $typeVariants)
                        ->orWhereNull($idCol)
                        ->orWhereNotIn($idCol, $ids);
                });
                break;

            case BusinessKnowledgeSourceRegistry::OP_IS_NULL:
                $query->where(function (Builder $q) use ($typeCol, $idCol, $typeVariants): void {
                    $q->whereNull($typeCol)
                        ->orWhereNotIn($typeCol, $typeVariants)
                        ->orWhereNull($idCol);
                });
                break;

            case BusinessKnowledgeSourceRegistry::OP_IS_NOT_NULL:
                $query->whereIn($typeCol, $typeVariants)
                    ->whereNotNull($idCol);
                break;

            default:
                $query->whereIn($typeCol, $typeVariants);
                $this->applyColumnCondition($query, $idCol, $op, $value);
                break;
        }
    }

    /**
     * @param array<int, string> $columns
     */
    private function applyMultiColumnFilter(Builder $query, array $columns, string $op, mixed $value): void
    {
        if (in_array($op, [
            BusinessKnowledgeSourceRegistry::OP_NEQ,
            BusinessKnowledgeSourceRegistry::OP_NOT_IN,
            BusinessKnowledgeSourceRegistry::OP_IS_NULL,
        ], true)) {
            $query->where(function (Builder $q) use ($columns, $op, $value): void {
                foreach ($columns as $col) {
                    if ($op === BusinessKnowledgeSourceRegistry::OP_IS_NULL) {
                        $q->whereNull($col);
                    } elseif ($op === BusinessKnowledgeSourceRegistry::OP_NEQ) {
                        $normalized = $this->normalizeLowerTrim($value);
                        $q->where(function (Builder $inner) use ($col, $normalized): void {
                            $inner->whereNull($col)
                                ->orWhereRaw("LOWER(TRIM({$col})) != ?", [$normalized]);
                        });
                    } else {
                        $list = array_values(array_map('strval', (array) $value));
                        $q->where(function (Builder $inner) use ($col, $list): void {
                            $inner->whereNull($col)
                                ->orWhereNotIn($col, $list);
                        });
                    }
                }
            });
            return;
        }

        $query->where(function (Builder $q) use ($columns, $op, $value): void {
            foreach ($columns as $idx => $col) {
                $method = $idx === 0 ? 'where' : 'orWhere';
                $q->{$method}(function (Builder $sub) use ($col, $op, $value): void {
                    $this->applyColumnCondition($sub, $col, $op, $value);
                });
            }
        });
    }

    private function applyColumnCondition(Builder $query, string $colExpr, string $op, mixed $value): void
    {
        switch ($op) {
            case BusinessKnowledgeSourceRegistry::OP_EQ:
                if (is_bool($value)) {
                    $query->whereRaw("{$colExpr} = ?", [$value ? 1 : 0]);
                } elseif (is_int($value) || is_float($value)) {
                    $query->whereRaw("{$colExpr} = ?", [$value]);
                } else {
                    $query->whereRaw("{$colExpr} = ?", [(string) $value]);
                }
                break;

            case BusinessKnowledgeSourceRegistry::OP_NEQ:
                $bound = is_bool($value) ? ($value ? 1 : 0) : $value;
                $query->where(function (Builder $q) use ($colExpr, $bound): void {
                    $q->whereRaw("{$colExpr} IS NULL")
                        ->orWhereRaw("{$colExpr} != ?", [$bound]);
                });
                break;

            case BusinessKnowledgeSourceRegistry::OP_EQ_CI:
                $query->whereRaw("LOWER(TRIM({$colExpr})) = ?", [$this->normalizeLowerTrim($value)]);
                break;

            case BusinessKnowledgeSourceRegistry::OP_CONTAINS_CI:
                $pattern = '%' . $this->escapeLikeValue(mb_strtolower((string) $value, 'UTF-8')) . '%';
                $query->whereRaw("LOWER({$colExpr}) LIKE ? ESCAPE '!'", [$pattern]);
                break;

            case BusinessKnowledgeSourceRegistry::OP_IN:
                $list = array_values(array_map(
                    static fn (mixed $item): mixed => is_bool($item) ? ($item ? 1 : 0) : $item,
                    (array) $value
                ));
                $placeholders = implode(', ', array_fill(0, count($list), '?'));
                $query->whereRaw("{$colExpr} IN ({$placeholders})", $list);
                break;

            case BusinessKnowledgeSourceRegistry::OP_NOT_IN:
                $list = array_values(array_map(
                    static fn (mixed $item): mixed => is_bool($item) ? ($item ? 1 : 0) : $item,
                    (array) $value
                ));
                $placeholders = implode(', ', array_fill(0, count($list), '?'));
                $query->where(function (Builder $q) use ($colExpr, $placeholders, $list): void {
                    $q->whereRaw("{$colExpr} IS NULL")
                        ->orWhereRaw("{$colExpr} NOT IN ({$placeholders})", $list);
                });
                break;

            case BusinessKnowledgeSourceRegistry::OP_IS_NULL:
                $query->whereRaw("{$colExpr} IS NULL");
                break;

            case BusinessKnowledgeSourceRegistry::OP_IS_NOT_NULL:
                $query->whereRaw("{$colExpr} IS NOT NULL");
                break;
        }
    }

    /**
     * @return array<int, string>
     */
    private function expandStockableTypeVariants(string $raw): array
    {
        $clean = trim($raw);
        $short = ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $clean), '\\/');

        return match (strtolower($short)) {
            'fishtype' => ['FishType', 'App\\Models\\FishType'],
            'guanotype' => ['GuanoType', 'App\\Models\\GuanoType'],
            'packagetype' => ['PackageType', 'App\\Models\\PackageType'],
            default => [$clean],
        };
    }

    private function normalizeLowerTrim(mixed $value): string
    {
        return mb_strtolower(trim((string) $value), 'UTF-8');
    }

    private function escapeLikeValue(string $value): string
    {
        // Escape LIKE wildcards and the explicit ESCAPE '!' character safely for MySQL & SQLite.
        // Backslashes remain literal under ESCAPE '!' in both engines.
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private function metricFamilyForField(string $field): string
    {
        if (in_array($field, self::WEIGHT_METRIC_FIELDS, true)) {
            return 'weight';
        }
        if (in_array($field, self::PRICE_METRIC_FIELDS, true)) {
            return 'price';
        }
        if (in_array($field, self::BOX_METRIC_FIELDS, true)) {
            return 'box';
        }

        return $field !== '' ? $field : 'unknown';
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function isPotentiallyDoubleCountingPair(array $a, array $b): bool
    {
        if ($a['family'] !== $b['family']) {
            return false;
        }

        $additiveAggs = [
            BusinessKnowledgeSourceRegistry::AGG_SUM,
            BusinessKnowledgeSourceRegistry::AGG_COUNT,
        ];

        return in_array($a['aggregate'], $additiveAggs, true)
            && in_array($b['aggregate'], $additiveAggs, true);
    }

    /**
     * @param array<int, mixed> $filtersA
     * @param array<int, mixed> $filtersB
     */
    private function areFilterSetsDisjoint(array $filtersA, array $filtersB): bool
    {
        $byFieldA = $this->groupFiltersByField($filtersA);
        $byFieldB = $this->groupFiltersByField($filtersB);

        foreach ($byFieldA as $field => $listA) {
            if (!isset($byFieldB[$field])) {
                continue;
            }
            foreach ($listA as $fA) {
                foreach ($byFieldB[$field] as $fB) {
                    if ($this->areTwoFieldFiltersDisjoint($field, $fA, $fB)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $filters
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function groupFiltersByField(array $filters): array
    {
        $out = [];
        foreach ($filters as $f) {
            if (!is_array($f)) {
                continue;
            }
            $field = trim((string) ($f['field'] ?? ''));
            if ($field !== '') {
                $out[$field][] = $f;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $fA
     * @param array<string, mixed> $fB
     */
    private function areTwoFieldFiltersDisjoint(string $field, array $fA, array $fB): bool
    {
        $opA = trim((string) ($fA['op'] ?? ''));
        $opB = trim((string) ($fB['op'] ?? ''));

        $nonNullOps = [
            BusinessKnowledgeSourceRegistry::OP_IS_NOT_NULL,
            BusinessKnowledgeSourceRegistry::OP_EQ,
            BusinessKnowledgeSourceRegistry::OP_EQ_CI,
            BusinessKnowledgeSourceRegistry::OP_CONTAINS_CI,
            BusinessKnowledgeSourceRegistry::OP_IN,
        ];

        if ($opA === BusinessKnowledgeSourceRegistry::OP_IS_NULL && in_array($opB, $nonNullOps, true)) {
            return true;
        }
        if ($opB === BusinessKnowledgeSourceRegistry::OP_IS_NULL && in_array($opA, $nonNullOps, true)) {
            return true;
        }

        $positiveOps = [
            BusinessKnowledgeSourceRegistry::OP_EQ,
            BusinessKnowledgeSourceRegistry::OP_EQ_CI,
            BusinessKnowledgeSourceRegistry::OP_IN,
        ];
        $negativeOps = [
            BusinessKnowledgeSourceRegistry::OP_NEQ,
            BusinessKnowledgeSourceRegistry::OP_NOT_IN,
        ];

        if (in_array($opA, $positiveOps, true) && in_array($opB, $positiveOps, true)) {
            $setA = $this->normalizeComparableSet($field, $opA, $fA['value'] ?? null);
            $setB = $this->normalizeComparableSet($field, $opB, $fB['value'] ?? null);

            return !empty($setA) && !empty($setB) && empty(array_intersect($setA, $setB));
        }

        if (in_array($opA, $positiveOps, true) && in_array($opB, $negativeOps, true)) {
            $pos = $this->normalizeComparableSet($field, $opA, $fA['value'] ?? null);
            $neg = $this->normalizeComparableSet($field, $opB, $fB['value'] ?? null);

            return !empty($pos) && !empty($neg) && empty(array_diff($pos, $neg));
        }

        if (in_array($opB, $positiveOps, true) && in_array($opA, $negativeOps, true)) {
            $pos = $this->normalizeComparableSet($field, $opB, $fB['value'] ?? null);
            $neg = $this->normalizeComparableSet($field, $opA, $fA['value'] ?? null);

            return !empty($pos) && !empty($neg) && empty(array_diff($pos, $neg));
        }

        return false;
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

    /**
     * @return array<int, string>
     */
    private function normalizeComparableSet(string $field, string $op, mixed $value): array
    {
        $items = in_array($op, [BusinessKnowledgeSourceRegistry::OP_IN, BusinessKnowledgeSourceRegistry::OP_NOT_IN], true)
            ? (is_array($value) ? $value : [$value])
            : [$value];

        $isBooleanField = in_array($field, self::BOOLEAN_FILTER_FIELDS, true);
        $out = [];
        foreach ($items as $item) {
            if ($item === null || !is_scalar($item)) {
                continue;
            }
            if (is_bool($item)) {
                $out[] = $item ? '1' : '0';
                continue;
            }

            $str = mb_strtolower(trim((string) $item), 'UTF-8');
            if ($isBooleanField) {
                if ($str === 'true' || $str === '1') {
                    $out[] = '1';
                    continue;
                }
                if ($str === 'false' || $str === '0') {
                    $out[] = '0';
                    continue;
                }
            }
            if ($field === 'stockable_type') {
                $str = ltrim(str_replace(['app\\models\\', 'app/models/'], '', $str), '\\/');
            }
            if ($str !== '') {
                $out[] = $str;
            }
        }

        return array_values(array_unique($out));
    }
}
