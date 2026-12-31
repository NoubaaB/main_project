<?php

namespace App\Services;

use App\Models\Charge;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\DetailChargeCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailShippingCategory;
use App\Models\FiscalYearClosing;
use App\Models\FishType;
use App\Models\FishTypePrice;
use App\Models\Fishery;
use App\Models\GuanoType;
use App\Models\GuanoTypePrice;
use App\Models\Origin;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\PackageTypePrice;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Shipping;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Observers\ModelChangeObserver;
use App\Rules\WarehouseStockScopeRule;
use App\Services\Stock\StockLotLedgerService;
use App\Support\DetailStockRegimeValidator;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BulkRecordUpdateService
{
    use BroadcastsModelChanges;

    private const MODULE_CONFIG = [
        'Charge' => [
            'model_class' => Charge::class,
            'table' => 'charges',
            'response_key' => 'charges',
            'detail_relation' => 'detailCharges',
            'detail_model' => 'DetailCharge',
            'detail_table' => 'detail_charges',
            'detail_category_fk' => 'detail_charge_category_id',
            'detail_category_table' => 'detail_charge_categories',
            'detail_category_model' => DetailChargeCategory::class,
            'source_type' => 'DetailCharge',
            'allowed_parent_fields' => [
                'date',
                'charge_category_id',
                'supplier_id',
                'fishery_id',
                'ship_id',
                'origin_id',
                'truck_ids',
                'reception_tracking_number',
                'tracking_onp_numbers',
                'description',
                'tva_rate',
                'allow_invoice',
            ],
            'allowed_detail_fields' => [
                'detail_charge_category_id',
                'stockable_type',
                'stockable_id',
                'article_description',
                'package_type_id',
                'nbr_box',
                'weight',
                'weight_invoice',
                'unit_price',
                'total_price',
                'warehouse_id',
                'warehouse_operation',
                'truck_id',
                'supplier_id',
            ],
        ],
        'Production' => [
            'model_class' => Production::class,
            'table' => 'productions',
            'response_key' => 'productions',
            'detail_relation' => 'detailProductions',
            'detail_model' => 'DetailProduction',
            'detail_table' => 'detail_productions',
            'detail_category_fk' => 'detail_production_category_id',
            'detail_category_table' => 'detail_production_categories',
            'detail_category_model' => DetailProductionCategory::class,
            'source_type' => 'DetailProduction',
            'allowed_parent_fields' => [
                'date',
                'production_category_id',
                'production_type',
                'supplier_id',
                'client_id',
                'fishery_id',
                'ship_id',
                'origin_id',
                'charge_id',
                'reception_tracking_number',
                'tracking_onp_numbers',
                'production_tracking_number',
                'observation',
                'description',
                'allow_invoice',
            ],
            'allowed_detail_fields' => [
                'detail_production_category_id',
                'stockable_type',
                'stockable_id',
                'article_description',
                'package_type_id',
                'nbr_box',
                'weight',
                'unit_price',
                'total_price',
                'warehouse_id',
                'warehouse_operation',
                'truck_id',
            ],
        ],
        'Shipping' => [
            'model_class' => Shipping::class,
            'table' => 'shippings',
            'response_key' => 'shippings',
            'detail_relation' => 'detailShippings',
            'detail_model' => 'DetailShipping',
            'detail_table' => 'detail_shippings',
            'detail_category_fk' => 'detail_shipping_category_id',
            'detail_category_table' => 'detail_shipping_categories',
            'detail_category_model' => DetailShippingCategory::class,
            'source_type' => 'DetailShipping',
            'allowed_parent_fields' => [
                'date',
                'shipping_category_id',
                'client_id',
                'fishery_id',
                'ship_id',
                'origin_id',
                'truck_ids',
                'shipping_tracking_number',
                'tracking_onp_numbers',
                'direction',
                'description',
                'tva_rate',
                'allow_invoice',
            ],
            'allowed_detail_fields' => [
                'detail_shipping_category_id',
                'stockable_type',
                'stockable_id',
                'article_description',
                'package_type_id',
                'nbr_box',
                'weight',
                'unit_price',
                'total_price',
                'warehouse_id',
                'warehouse_operation',
                'truck_id',
                'selected_balance_id',
            ],
        ],
    ];

    /**
     * Execute multi-field parent + detail bulk update for Charge, Production, or Shipping.
     *
     * @param  string  $module  'Charge'|'Production'|'Shipping'
     * @param  Request $request
     * @param  array{
     *     reverseWarehouse: callable,
     *     processWarehouse: callable,
     *     broadcastRelations: callable,
     *     computeEquilibrium?: callable
     * } $hooks
     */
    public function handle(string $module, Request $request, array $hooks): JsonResponse
    {
        $cfg = self::MODULE_CONFIG[$module] ?? throw new \InvalidArgumentException("Unsupported bulk module: {$module}");

        $base = $request->validate([
            'ids' => 'required_without:record_updates|nullable|array|min:1',
            'ids.*' => "integer|exists:{$cfg['table']},id",
            'field' => 'nullable|string',
            'fields' => 'nullable|array',
            'record_updates' => 'nullable|array',
            'record_updates.*.id' => "required|integer|exists:{$cfg['table']},id",
            'record_updates.*.fields' => 'required|array',
            'detail_operations' => 'nullable|array',
            'details' => 'nullable|array',
            'details.*.warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.source_warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.destination_warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
        ]);

        $rawFields = is_array($request->input('fields'))
            ? $request->input('fields')
            : ($request->filled('field') ? [$request->input('field') => $request->input('value')] : []);
        $rawRecordUpdates = is_array($request->input('record_updates')) ? $request->input('record_updates') : [];
        $rawDetailOps = is_array($request->input('detail_operations')) ? $request->input('detail_operations') : [];

        if (empty($rawFields) && !$this->hasNonEmptyRecordUpdates($rawRecordUpdates) && empty($rawDetailOps)) {
            return response()->json(['message' => 'No fields or detail operations provided for bulk update.'], 422);
        }

        $globalValidatedFields = !empty($rawFields)
            ? $this->validateParentFields($module, $cfg, $rawFields)
            : [];
        if ($globalValidatedFields instanceof JsonResponse) {
            return $globalValidatedFields;
        }

        $perRecordValidatedFields = $this->validateRecordUpdates($module, $cfg, $rawRecordUpdates);
        if ($perRecordValidatedFields instanceof JsonResponse) {
            return $perRecordValidatedFields;
        }

        $detailOps = !empty($rawDetailOps)
            ? $this->validateAndNormalizeDetailOps($module, $cfg, $rawDetailOps)
            : null;

        $ids = !empty($base['ids'])
            ? array_values(array_unique(array_map('intval', $base['ids'])))
            : array_values(array_unique(array_map(fn ($ru) => (int) $ru['id'], $rawRecordUpdates)));

        if (empty($ids)) {
            return response()->json(['message' => 'No records provided for bulk update.'], 422);
        }

        if ($fiscalError = $this->checkClosedFiscalYearsForBatch($module, $ids, $globalValidatedFields, $perRecordValidatedFields)) {
            return $fiscalError;
        }

        $modelClass = $cfg['model_class'];
        $detailRelation = $cfg['detail_relation'];
        $records = $modelClass::with([$detailRelation])->whereIn('id', $ids)->get();

        [$updatable, $skippedInvoicedIds, $effectiveFieldsById] = $this->partitionUpdatableRecords(
            $module,
            $records,
            $globalValidatedFields,
            $perRecordValidatedFields,
            $detailOps !== null
        );

        if ($updatable->isEmpty()) {
            $invoiceLabel = match ($module) {
                'Charge' => 'supplier invoices',
                'Shipping' => 'client invoices',
                default => 'invoices',
            };
            return response()->json([
                'message' => "Selected {$cfg['response_key']} are linked to {$invoiceLabel} and cannot be modified.",
                'skipped_invoiced_ids' => $skippedInvoicedIds,
                'updated_count' => 0,
            ], 422);
        }

        $state = [
            'old_data_by_id' => [],
            'actually_updated' => collect(),
            'detail_updated_count' => 0,
            'detail_added_count' => 0,
            'warehouse_touched' => false,
            'applied_parent_keys' => [],
            'applied_detail_keys' => [],
        ];

        $touchesProdCategory = $module === 'Production'
            && $this->batchTouchesField($updatable, $effectiveFieldsById, 'production_category_id');
        $needsSecMeta = $module === 'Production' && (
            $detailOps !== null
            || $this->batchTouchesField($updatable, $effectiveFieldsById, 'date')
            || $touchesProdCategory
        );
        $secConfigs = $needsSecMeta
            ? PackageSecondaryConfig::orderBy('date_start', 'desc')->orderBy('id', 'desc')->get()
            : null;
        $context = [
            'name_lookup' => $this->preloadNameLookup($effectiveFieldsById),
            'tax_service' => app(MoroccanTaxService::class),
            'sec_service' => $module === 'Production' ? app(SecondaryPackagingService::class) : null,
            'sec_categories' => $needsSecMeta ? DetailProductionCategory::all()->keyBy('id') : null,
            'sec_configs' => $secConfigs,
            'sec_configs_by_pkg' => $secConfigs ? $secConfigs->groupBy('package_type_id') : null,
            'prod_categories' => $touchesProdCategory ? ProductionCategory::all()->keyBy('id') : null,
            'fish_price_rules' => FishTypePrice::getAllRulesCached(),
            'guano_price_rules' => GuanoTypePrice::getAllRulesCached(),
            'package_price_rules' => PackageTypePrice::getAllRulesCached(),
        ];

        ModelChangeObserver::withoutBroadcast(
            [$module, $cfg['detail_model'], 'DetailProductionPackage', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($module, $cfg, $updatable, $effectiveFieldsById, $detailOps, $hooks, $context, &$state) {
                DB::transaction(function () use ($module, $cfg, $updatable, $effectiveFieldsById, $detailOps, $hooks, $context, &$state) {
                    foreach ($updatable as $record) {
                        $this->processSingleRecordInBatch(
                            $module,
                            $cfg,
                            $record,
                            $effectiveFieldsById[(int) $record->id] ?? [],
                            $detailOps,
                            $hooks,
                            $context,
                            $state
                        );
                    }
                });
            }
        );

        $actuallyUpdated = $state['actually_updated'];
        $updatedCount = $actuallyUpdated->count();
        $updatedIds = $actuallyUpdated->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $changedFields = $this->collectChangedFieldNames(
            $cfg['detail_category_fk'],
            $state['applied_parent_keys'],
            $state['applied_detail_keys']
        );

        if ($updatedCount > 0) {
            $this->dispatchBulkBroadcasts(
                $module,
                $actuallyUpdated,
                $hooks,
                $state['old_data_by_id'],
                $updatedIds,
                $skippedInvoicedIds,
                $changedFields,
                $state['detail_updated_count'],
                $state['detail_added_count'],
                $detailOps['mode'] ?? null,
                $state['warehouse_touched']
            );
        }

        return response()->json([
            'message' => "{$updatedCount} {$module} record(s) updated successfully.",
            'updated_count' => $updatedCount,
            'updated_ids' => $updatedIds,
            'detail_updated_count' => $state['detail_updated_count'],
            'detail_added_count' => $state['detail_added_count'],
            'skipped_invoiced_ids' => $skippedInvoicedIds,
            'changed_fields' => $changedFields,
            'warehouse_touched' => $state['warehouse_touched'],
            $cfg['response_key'] => $actuallyUpdated->values(),
            'records' => $actuallyUpdated->values(),
        ]);
    }

    private function hasNonEmptyRecordUpdates(array $rawRecordUpdates): bool
    {
        foreach ($rawRecordUpdates as $ru) {
            if (!empty($ru['fields']) && is_array($ru['fields'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate each per-record fields payload using validateParentFields and merge duplicates by ID.
     */
    private function validateRecordUpdates(string $module, array $cfg, array $rawRecordUpdates): array|JsonResponse
    {
        $perRecord = [];
        foreach ($rawRecordUpdates as $ru) {
            $rid = (int) $ru['id'];
            $rowRawFields = $ru['fields'] ?? [];
            if (empty($rowRawFields)) {
                continue;
            }
            $validatedRow = $this->validateParentFields($module, $cfg, $rowRawFields);
            if ($validatedRow instanceof JsonResponse) {
                return $validatedRow;
            }
            $perRecord[$rid] = array_merge($perRecord[$rid] ?? [], $validatedRow);
        }
        return $perRecord;
    }

    private function checkClosedFiscalYearsForBatch(
        string $module,
        array $ids,
        array $globalFields,
        array $perRecordFields
    ): ?JsonResponse {
        if ($fiscalError = $this->checkClosedFiscalYears($module, $globalFields)) {
            return $fiscalError;
        }
        foreach ($ids as $rid) {
            if (!empty($perRecordFields[$rid])) {
                if ($fiscalError = $this->checkClosedFiscalYears($module, $perRecordFields[$rid])) {
                    return $fiscalError;
                }
            }
        }
        return null;
    }

    /**
     * Merge global + per-record parent fields and separate updatable vs invoice-locked records.
     *
     * @return array{0: Collection, 1: array<int, int>, 2: array<int, array<string, mixed>>}
     */
    private function partitionUpdatableRecords(
        string $module,
        Collection $records,
        array $globalFields,
        array $perRecordFields,
        bool $hasDetailOps
    ): array {
        $effectiveFieldsById = [];
        $skippedInvoicedIds = [];
        $updatable = collect();

        foreach ($records as $rec) {
            $rid = (int) $rec->id;
            $recOverride = $perRecordFields[$rid] ?? [];
            $recFields = array_merge($globalFields, $recOverride);

            // Preserve per-record Production note override regardless of observation vs description alias
            if ($module === 'Production') {
                if (array_key_exists('observation', $recOverride) && !array_key_exists('description', $recOverride)) {
                    unset($recFields['description']);
                } elseif (array_key_exists('description', $recOverride) && !array_key_exists('observation', $recOverride)) {
                    unset($recFields['observation']);
                }
            }

            $effectiveFieldsById[$rid] = $recFields;

            $onlyNoteUpdate = !$hasDetailOps
                && !empty($recFields)
                && empty(array_diff(array_keys($recFields), ['observation', 'description']));

            if ($this->isRecordLockedByInvoice($module, $rec, $onlyNoteUpdate)) {
                $skippedInvoicedIds[] = $rid;
                continue;
            }
            $updatable->push($rec);
        }

        return [$updatable, $skippedInvoicedIds, $effectiveFieldsById];
    }

    private function batchTouchesField(Collection $updatable, array $effectiveFieldsById, string $field): bool
    {
        foreach ($updatable as $rec) {
            if (array_key_exists($field, $effectiveFieldsById[(int) $rec->id] ?? [])) {
                return true;
            }
        }
        return false;
    }

    private function processSingleRecordInBatch(
        string $module,
        array $cfg,
        Model $record,
        array $recFields,
        ?array $detailOps,
        array $hooks,
        array $context,
        array &$state
    ): void {
        $detailRelation = $cfg['detail_relation'];
        $mode = $detailOps['mode'] ?? null;
        $hasParentChanges = !empty($recFields);

        $matchedDetails = collect();
        if ($mode === 'update_matching') {
            $matchedDetails = $this->filterMatchingDetails(
                $record->{$detailRelation},
                $detailOps['filter'] ?? [],
                $cfg['detail_category_fk'],
                $detailOps['detail_ids'] ?? null
            );
            if (empty($detailOps['updates']) && !empty($detailOps['detail_updates'])) {
                $detailUpdatesMap = $detailOps['detail_updates'];
                $matchedDetails = $matchedDetails
                    ->filter(fn ($d) => isset($detailUpdatesMap[(int) $d->id]))
                    ->values();
            }
        }

        $willModifyDetails = ($mode === 'add_line') || ($mode === 'update_matching' && $matchedDetails->isNotEmpty());
        if (!$hasParentChanges && !$willModifyDetails) {
            return;
        }

        // Validate allowed_stock_regimes on matched detail updates before mutating state
        if ($mode === 'update_matching' && $matchedDetails->isNotEmpty()) {
            $catFk = $cfg['detail_category_fk'];
            $catModel = $cfg['detail_category_model'];
            $baseDetailUpdates = $detailOps['updates'] ?? [];
            $perDetailUpdates = $detailOps['detail_updates'] ?? [];

            foreach ($matchedDetails as $detail) {
                $rowUpdates = array_merge($baseDetailUpdates, $perDetailUpdates[(int) $detail->id] ?? []);
                if (empty($rowUpdates)) {
                    continue;
                }
                $origCatId = $detail->{$catFk} !== null ? (int) $detail->{$catFk} : null;
                $origWhId = $detail->warehouse_id !== null ? (int) $detail->warehouse_id : null;
                $effectiveCatId = array_key_exists($catFk, $rowUpdates)
                    ? ($rowUpdates[$catFk] !== null ? (int) $rowUpdates[$catFk] : null)
                    : $origCatId;
                $effectiveWhId = array_key_exists('warehouse_id', $rowUpdates)
                    ? ($rowUpdates['warehouse_id'] !== null && $rowUpdates['warehouse_id'] !== '' ? (int) $rowUpdates['warehouse_id'] : null)
                    : $origWhId;

                $grandfathered = ($origCatId && $origWhId) ? ["{$origCatId}:{$origWhId}" => true] : [];
                DetailStockRegimeValidator::validateSingle(
                    $effectiveCatId,
                    $effectiveWhId,
                    $catModel,
                    $grandfathered,
                    'detail_operations.updates.warehouse_id'
                );
            }
        }

        // Enforce active is_readonly FishTypePrice, GuanoTypePrice & PackageTypePrice rules before mutating record or reversing stock
        $this->assertBulkReadonlyFishPrices(
            $module,
            $cfg,
            $record,
            $recFields,
            $mode,
            $matchedDetails,
            $detailOps,
            $context['fish_price_rules'] ?? null
        );
        $this->assertBulkReadonlyGuanoPrices(
            $module,
            $cfg,
            $record,
            $recFields,
            $mode,
            $matchedDetails,
            $detailOps,
            $context['guano_price_rules'] ?? null
        );
        $this->assertBulkReadonlyPackagePrices(
            $module,
            $cfg,
            $record,
            $recFields,
            $mode,
            $matchedDetails,
            $detailOps,
            $context['package_price_rules'] ?? null
        );

        $state['old_data_by_id'][$record->id] = $record->toArray();

        if ($willModifyDetails) {
            if ($this->hasWarehouseImpact($module, $record->{$detailRelation})) {
                $state['warehouse_touched'] = true;
            }
            ($hooks['reverseWarehouse'])($record);
        }

        $directionChanged = false;
        if ($hasParentChanges) {
            foreach (array_keys($recFields) as $pfk) {
                $state['applied_parent_keys'][$pfk] = true;
            }
            $oldDirection = $module === 'Shipping' ? $record->direction : null;
            $directionChanged = $module === 'Shipping'
                && array_key_exists('direction', $recFields)
                && ($recFields['direction'] ?? null) !== $oldDirection;
            $this->applyParentFields($module, $record, $recFields, $context['tax_service'], !$willModifyDetails, $directionChanged);
        }

        $packagesCleaned = false;
        if ($module === 'Production' && array_key_exists('production_category_id', $recFields)) {
            $newProdCatId = (int) $recFields['production_category_id'];
            $newProdCat = $context['prod_categories']?->get($newProdCatId) ?? ProductionCategory::find($newProdCatId);
            if ($newProdCat && !(bool) $newProdCat->enable_detail_package) {
                /** @var Production $record */
                $packagesCleaned = $this->cleanupDisabledDetailPackages($record);
                if ($packagesCleaned) {
                    $state['warehouse_touched'] = true;
                }
            }
        }

        if ($willModifyDetails) {
            $recordDateStr = $record->date instanceof \DateTimeInterface
                ? $record->date->format('Y-m-d')
                : substr((string) $record->date, 0, 10);

            $detailExtraById = [];
            if ($mode === 'update_matching') {
                $state['detail_updated_count'] += $this->applyMatchingDetailUpdates(
                    $module,
                    $matchedDetails,
                    $detailOps['updates'] ?? [],
                    $detailOps['detail_updates'] ?? [],
                    $detailOps['recalculate_prices'],
                    $recordDateStr,
                    $context['sec_service'],
                    $context['sec_categories'],
                    $context['sec_configs'],
                    $state['applied_detail_keys'],
                    $detailExtraById
                );
            } elseif ($mode === 'add_line') {
                $createdDetail = $this->createNewDetailLine(
                    $module,
                    $record,
                    $detailRelation,
                    $detailOps['new_detail'],
                    $detailOps['recalculate_prices'],
                    $recordDateStr,
                    $context['sec_service'],
                    $context['sec_categories'],
                    $context['sec_configs']
                );
                foreach (array_keys($detailOps['new_detail']) as $dk) {
                    $state['applied_detail_keys'][$dk] = true;
                }
                if (array_key_exists('selected_balance_id', $detailOps['new_detail'])) {
                    $detailExtraById[(int) $createdDetail->id] = [
                        'selected_balance_id' => $detailOps['new_detail']['selected_balance_id'],
                    ];
                }
                $state['detail_added_count']++;
            }

            $this->recomputeParentTotals(
                $module,
                $record,
                $detailRelation,
                $recFields,
                $context['tax_service'],
                $directionChanged,
                $context['sec_configs_by_pkg']
            );
            $this->reloadRecordForWarehouse($module, $record, $detailRelation);

            if ($module === 'Production' && isset($hooks['computeEquilibrium'])) {
                ($hooks['computeEquilibrium'])($record);
            }

            foreach ($record->{$detailRelation} as $detail) {
                // Pass selected_balance_id strictly to the detail row(s) that requested it
                $extra = $detailExtraById[(int) $detail->id] ?? [];
                ($hooks['processWarehouse'])($detail, $record, $extra);
            }

            if ($this->hasWarehouseImpact($module, $record->{$detailRelation})) {
                $state['warehouse_touched'] = true;
            }
        } else {
            if ($module === 'Production') {
                if (array_key_exists('charge_id', $recFields) && isset($hooks['computeEquilibrium'])) {
                    $this->reloadRecordForWarehouse($module, $record, $detailRelation);
                    ($hooks['computeEquilibrium'])($record);
                }
                if ((array_key_exists('date', $recFields) || $packagesCleaned) && $context['sec_service']) {
                    /** @var Production $record */
                    $record->load(['productionCategory', 'detailProductions.detailProductionCategory', 'detailProductionPackages.packageType']);
                    SecondaryPackagingService::recalculateProduction($record, $context['sec_configs_by_pkg']);
                }
            }

            $recOverrides = $this->resolveNameOverrides($recFields, $context['name_lookup']);
            if ($this->syncWarehouseMetadata($module, $cfg['source_type'], $record, $detailRelation, $recFields, $recOverrides)) {
                $state['warehouse_touched'] = true;
            }
        }

        $state['actually_updated']->push($record);
    }

    private function collectChangedFieldNames(string $catFk, array $appliedParentKeys, array $appliedDetailKeys): array
    {
        $detailFieldKeys = [];
        foreach (array_keys($appliedDetailKeys) as $dk) {
            if ($dk === 'selected_balance_id') {
                continue;
            }
            $detailFieldKeys[] = ($dk === $catFk) ? 'detail_category_id' : $dk;
        }

        return array_values(array_unique(array_merge(array_keys($appliedParentKeys), $detailFieldKeys)));
    }

    /**
     * Enforce active is_readonly FishTypePrice rules on bulk add_line, update_matching,
     * and parent date / category changes while grandfathering untouched legacy lines whose
     * active rule ID did not change.
     */
    private function assertBulkReadonlyFishPrices(
        string $module,
        array $cfg,
        Model $record,
        array $recFields,
        ?string $mode,
        Collection $matchedDetails,
        ?array $detailOps,
        ?Collection $fishRules
    ): void {
        $priceModule = strtolower($module);
        $parentCatFk = match ($module) {
            'Charge' => 'charge_category_id',
            'Production' => 'production_category_id',
            'Shipping' => 'shipping_category_id',
            default => null,
        };
        if ($parentCatFk === null) {
            return;
        }

        $oldCategoryId = $record->{$parentCatFk} !== null ? (int) $record->{$parentCatFk} : null;
        $oldDateYmd = $record->date instanceof \DateTimeInterface
            ? $record->date->format('Y-m-d')
            : ($record->date !== null ? substr((string) $record->date, 0, 10) : null);

        $newCategoryId = array_key_exists($parentCatFk, $recFields)
            ? ($recFields[$parentCatFk] !== null ? (int) $recFields[$parentCatFk] : null)
            : $oldCategoryId;
        $newDateYmd = array_key_exists('date', $recFields) && $recFields['date'] !== null
            ? \Carbon\Carbon::parse((string) $recFields['date'])->toDateString()
            : $oldDateYmd;

        $parentContextChanged = ($oldCategoryId !== $newCategoryId) || ($oldDateYmd !== $newDateYmd);
        $detailRelation = $cfg['detail_relation'];
        $activeExistingDetails = $record->{$detailRelation}
            ->filter(static fn ($d): bool => $d->deleted_at === null)
            ->values();

        if ($mode === 'add_line' && !empty($detailOps['new_detail'])) {
            $newLine = $detailOps['new_detail'];
            $newUnitPrice = $newLine['unit_price'] ?? null;
            if (
                ($newUnitPrice === null || $newUnitPrice === '')
                && isset($newLine['weight'], $newLine['total_price'])
                && (float) $newLine['weight'] > 0
                && (float) $newLine['total_price'] > 0
            ) {
                $newUnitPrice = round((float) $newLine['total_price'] / (float) $newLine['weight'], 2);
            }

            FishPriceService::assertReadonlyFishPrices(
                [[
                    'stockable_type' => $newLine['stockable_type'] ?? null,
                    'stockable_id' => $newLine['stockable_id'] ?? null,
                    'unit_price' => $newUnitPrice,
                ]],
                $priceModule,
                $newCategoryId,
                $newDateYmd,
                [],
                $fishRules,
                'detail_operations.new_detail'
            );
        }

        $baseDetailUpdates = $mode === 'update_matching' ? ($detailOps['updates'] ?? []) : [];
        $perDetailUpdates = $mode === 'update_matching' ? ($detailOps['detail_updates'] ?? []) : [];
        $matchedById = $mode === 'update_matching' ? $matchedDetails->keyBy('id') : collect();

        $detailsToCheck = [];
        $existingForGrandfather = [];

        foreach ($activeExistingDetails as $detail) {
            $isMatched = $matchedById->has($detail->id);
            $rowUpdates = $isMatched
                ? array_merge($baseDetailUpdates, $perDetailUpdates[(int) $detail->id] ?? [])
                : [];

            $touchesFishOrPrice = array_key_exists('unit_price', $rowUpdates)
                || array_key_exists('stockable_type', $rowUpdates)
                || array_key_exists('stockable_id', $rowUpdates);

            if (!$parentContextChanged && !$touchesFishOrPrice) {
                continue;
            }

            $origType = $this->normalizeExistingMorph($detail->stockable_type);
            $origId = $detail->stockable_id !== null ? (int) $detail->stockable_id : null;

            $effType = array_key_exists('stockable_type', $rowUpdates)
                ? ($rowUpdates['stockable_type'] !== null ? (string) $rowUpdates['stockable_type'] : '')
                : $origType;
            $effId = array_key_exists('stockable_id', $rowUpdates)
                ? ($rowUpdates['stockable_id'] !== null ? (int) $rowUpdates['stockable_id'] : null)
                : ($effType === '' ? null : $origId);
            $effUnitPrice = array_key_exists('unit_price', $rowUpdates)
                ? $rowUpdates['unit_price']
                : $detail->unit_price;

            $existingForGrandfather[] = $detail;
            $detailsToCheck[] = [
                'stockable_type' => $effType !== '' ? $effType : null,
                'stockable_id' => $effType !== '' ? $effId : null,
                'unit_price' => $effUnitPrice,
            ];
        }

        if (!empty($detailsToCheck)) {
            $grandfathered = FishPriceService::buildGrandfatheredFishPriceMultiset(
                $existingForGrandfather,
                $priceModule,
                $oldCategoryId,
                $oldDateYmd,
                $newCategoryId,
                $newDateYmd,
                $fishRules
            );

            $errorPrefix = $mode === 'update_matching'
                ? 'detail_operations.updates'
                : 'fields';

            FishPriceService::assertReadonlyFishPrices(
                $detailsToCheck,
                $priceModule,
                $newCategoryId,
                $newDateYmd,
                $grandfathered,
                $fishRules,
                $errorPrefix
            );
        }
    }

    /**
     * Enforce active is_readonly GuanoTypePrice rules on bulk add_line, update_matching,
     * and parent date / category changes while grandfathering untouched legacy lines whose
     * active rule ID did not change.
     */
    private function assertBulkReadonlyGuanoPrices(
        string $module,
        array $cfg,
        Model $record,
        array $recFields,
        ?string $mode,
        Collection $matchedDetails,
        ?array $detailOps,
        ?Collection $guanoRules
    ): void {
        $priceModule = strtolower($module);
        $parentCatFk = match ($module) {
            'Charge' => 'charge_category_id',
            'Production' => 'production_category_id',
            'Shipping' => 'shipping_category_id',
            default => null,
        };
        if ($parentCatFk === null) {
            return;
        }

        $oldCategoryId = $record->{$parentCatFk} !== null ? (int) $record->{$parentCatFk} : null;
        $oldDateYmd = $record->date instanceof \DateTimeInterface
            ? $record->date->format('Y-m-d')
            : ($record->date !== null ? substr((string) $record->date, 0, 10) : null);

        $newCategoryId = array_key_exists($parentCatFk, $recFields)
            ? ($recFields[$parentCatFk] !== null ? (int) $recFields[$parentCatFk] : null)
            : $oldCategoryId;
        $newDateYmd = array_key_exists('date', $recFields) && $recFields['date'] !== null
            ? \Carbon\Carbon::parse((string) $recFields['date'])->toDateString()
            : $oldDateYmd;

        $parentContextChanged = ($oldCategoryId !== $newCategoryId) || ($oldDateYmd !== $newDateYmd);
        $detailRelation = $cfg['detail_relation'];
        $activeExistingDetails = $record->{$detailRelation}
            ->filter(static fn ($d): bool => $d->deleted_at === null)
            ->values();

        if ($mode === 'add_line' && !empty($detailOps['new_detail'])) {
            $newLine = $detailOps['new_detail'];
            $newUnitPrice = $newLine['unit_price'] ?? null;
            if (
                ($newUnitPrice === null || $newUnitPrice === '')
                && isset($newLine['weight'], $newLine['total_price'])
                && (float) $newLine['weight'] > 0
                && (float) $newLine['total_price'] > 0
            ) {
                $newUnitPrice = round((float) $newLine['total_price'] / (float) $newLine['weight'], 2);
            }

            GuanoPriceService::assertReadonlyGuanoPrices(
                [[
                    'stockable_type' => $newLine['stockable_type'] ?? null,
                    'stockable_id' => $newLine['stockable_id'] ?? null,
                    'unit_price' => $newUnitPrice,
                ]],
                $priceModule,
                $newCategoryId,
                $newDateYmd,
                [],
                $guanoRules,
                'detail_operations.new_detail'
            );
        }

        $baseDetailUpdates = $mode === 'update_matching' ? ($detailOps['updates'] ?? []) : [];
        $perDetailUpdates = $mode === 'update_matching' ? ($detailOps['detail_updates'] ?? []) : [];
        $matchedById = $mode === 'update_matching' ? $matchedDetails->keyBy('id') : collect();

        $detailsToCheck = [];
        $existingForGrandfather = [];

        foreach ($activeExistingDetails as $detail) {
            $isMatched = $matchedById->has($detail->id);
            $rowUpdates = $isMatched
                ? array_merge($baseDetailUpdates, $perDetailUpdates[(int) $detail->id] ?? [])
                : [];

            $touchesGuanoOrPrice = array_key_exists('unit_price', $rowUpdates)
                || array_key_exists('stockable_type', $rowUpdates)
                || array_key_exists('stockable_id', $rowUpdates);

            if (!$parentContextChanged && !$touchesGuanoOrPrice) {
                continue;
            }

            $origType = $this->normalizeExistingMorph($detail->stockable_type);
            $origId = $detail->stockable_id !== null ? (int) $detail->stockable_id : null;

            $effType = array_key_exists('stockable_type', $rowUpdates)
                ? ($rowUpdates['stockable_type'] !== null ? (string) $rowUpdates['stockable_type'] : '')
                : $origType;
            $effId = array_key_exists('stockable_id', $rowUpdates)
                ? ($rowUpdates['stockable_id'] !== null ? (int) $rowUpdates['stockable_id'] : null)
                : ($effType === '' ? null : $origId);
            $effUnitPrice = array_key_exists('unit_price', $rowUpdates)
                ? $rowUpdates['unit_price']
                : $detail->unit_price;

            $existingForGrandfather[] = $detail;
            $detailsToCheck[] = [
                'stockable_type' => $effType !== '' ? $effType : null,
                'stockable_id' => $effType !== '' ? $effId : null,
                'unit_price' => $effUnitPrice,
            ];
        }

        if (!empty($detailsToCheck)) {
            $grandfathered = GuanoPriceService::buildGrandfatheredGuanoPriceMultiset(
                $existingForGrandfather,
                $priceModule,
                $oldCategoryId,
                $oldDateYmd,
                $newCategoryId,
                $newDateYmd,
                $guanoRules
            );

            $errorPrefix = $mode === 'update_matching'
                ? 'detail_operations.updates'
                : 'fields';

            GuanoPriceService::assertReadonlyGuanoPrices(
                $detailsToCheck,
                $priceModule,
                $newCategoryId,
                $newDateYmd,
                $grandfathered,
                $guanoRules,
                $errorPrefix
            );
        }
    }

    /**
     * Enforce active is_readonly PackageTypePrice rules on Charge ('purchase_unit_price') and
     * Shipping ('selling_unit_price') bulk add_line, update_matching, and parent date changes
     * while grandfathering untouched legacy lines whose active rule ID did not change.
     */
    private function assertBulkReadonlyPackagePrices(
        string $module,
        array $cfg,
        Model $record,
        array $recFields,
        ?string $mode,
        Collection $matchedDetails,
        ?array $detailOps,
        ?Collection $packageRules
    ): void {
        $priceField = match ($module) {
            'Charge' => 'purchase_unit_price',
            'Shipping' => 'selling_unit_price',
            default => null,
        };
        if ($priceField === null) {
            return;
        }

        $oldDateYmd = $record->date instanceof \DateTimeInterface
            ? $record->date->format('Y-m-d')
            : ($record->date !== null ? substr((string) $record->date, 0, 10) : null);

        $newDateYmd = array_key_exists('date', $recFields) && $recFields['date'] !== null
            ? \Carbon\Carbon::parse((string) $recFields['date'])->toDateString()
            : $oldDateYmd;

        $dateChanged = ($oldDateYmd !== $newDateYmd);
        $detailRelation = $cfg['detail_relation'];
        $activeExistingDetails = $record->{$detailRelation}
            ->filter(static fn ($d): bool => $d->deleted_at === null)
            ->values();

        if ($mode === 'add_line' && !empty($detailOps['new_detail'])) {
            $newLine = $detailOps['new_detail'];
            $newUnitPrice = $newLine['unit_price'] ?? null;
            if (
                ($newUnitPrice === null || $newUnitPrice === '')
                && isset($newLine['weight'], $newLine['total_price'])
                && (float) $newLine['weight'] > 0
                && (float) $newLine['total_price'] > 0
            ) {
                $newUnitPrice = round((float) $newLine['total_price'] / (float) $newLine['weight'], 2);
            }

            PackagePriceService::assertReadonlyPackagePrices(
                [[
                    'stockable_type' => $newLine['stockable_type'] ?? null,
                    'stockable_id' => $newLine['stockable_id'] ?? null,
                    'unit_price' => $newUnitPrice,
                ]],
                $priceField,
                $newDateYmd,
                [],
                $packageRules,
                'detail_operations.new_detail'
            );
        }

        $baseDetailUpdates = $mode === 'update_matching' ? ($detailOps['updates'] ?? []) : [];
        $perDetailUpdates = $mode === 'update_matching' ? ($detailOps['detail_updates'] ?? []) : [];
        $matchedById = $mode === 'update_matching' ? $matchedDetails->keyBy('id') : collect();

        $detailsToCheck = [];
        $existingForGrandfather = [];

        foreach ($activeExistingDetails as $detail) {
            $isMatched = $matchedById->has($detail->id);
            $rowUpdates = $isMatched
                ? array_merge($baseDetailUpdates, $perDetailUpdates[(int) $detail->id] ?? [])
                : [];

            $touchesPackageOrPrice = array_key_exists('unit_price', $rowUpdates)
                || array_key_exists('stockable_type', $rowUpdates)
                || array_key_exists('stockable_id', $rowUpdates);

            if (!$dateChanged && !$touchesPackageOrPrice) {
                continue;
            }

            $origType = $this->normalizeExistingMorph($detail->stockable_type);
            $origId = $detail->stockable_id !== null ? (int) $detail->stockable_id : null;

            $effType = array_key_exists('stockable_type', $rowUpdates)
                ? ($rowUpdates['stockable_type'] !== null ? (string) $rowUpdates['stockable_type'] : '')
                : $origType;
            $effId = array_key_exists('stockable_id', $rowUpdates)
                ? ($rowUpdates['stockable_id'] !== null ? (int) $rowUpdates['stockable_id'] : null)
                : ($effType === '' ? null : $origId);
            $effUnitPrice = array_key_exists('unit_price', $rowUpdates)
                ? $rowUpdates['unit_price']
                : $detail->unit_price;

            $existingForGrandfather[] = $detail;
            $detailsToCheck[] = [
                'stockable_type' => $effType !== '' ? $effType : null,
                'stockable_id' => $effType !== '' ? $effId : null,
                'unit_price' => $effUnitPrice,
            ];
        }

        if (!empty($detailsToCheck)) {
            $grandfathered = PackagePriceService::buildGrandfatheredPackagePriceMultiset(
                $existingForGrandfather,
                $priceField,
                $oldDateYmd,
                $newDateYmd,
                $packageRules
            );

            $errorPrefix = $mode === 'update_matching'
                ? 'detail_operations.updates'
                : 'fields';

            PackagePriceService::assertReadonlyPackagePrices(
                $detailsToCheck,
                $priceField,
                $newDateYmd,
                $grandfathered,
                $packageRules,
                $errorPrefix
            );
        }
    }

    private function dispatchBulkBroadcasts(
        string $module,
        Collection $actuallyUpdated,
        array $hooks,
        array $oldDataById,
        array $updatedIds,
        array $skippedInvoicedIds,
        array $changedFields,
        int $detailUpdatedCount,
        int $detailAddedCount,
        ?string $detailMode,
        bool $warehouseTouched
    ): void {
        $isBulkBatch = $actuallyUpdated->count() > 1 || ($detailUpdatedCount + $detailAddedCount) > 1;

        foreach ($actuallyUpdated as $rec) {
            $rec->load(($hooks['broadcastRelations'])($rec));
        }

        if ($module === 'Production') {
            SecondaryPackagingService::attachBreakdownToProductions($actuallyUpdated);
            FishPriceService::attachProductionMismatches($actuallyUpdated);
        } elseif ($module === 'Charge') {
            PackagePriceService::attachChargeMismatches($actuallyUpdated);
        } elseif ($module === 'Shipping') {
            PackagePriceService::attachShippingMismatches($actuallyUpdated);
        }

        foreach ($actuallyUpdated as $rec) {
            $recData = $rec->toArray();
            if ($isBulkBatch) {
                $recData['_is_bulk_part'] = true;
            }
            $this->broadcastChange($module, 'updated', (int) $rec->id, $recData, $oldDataById[$rec->id] ?? []);
        }

        if ($warehouseTouched) {
            $this->broadcastChange('WarehouseBalance', 'updated', 0, [
                'warehouse_touched' => true,
                'source_model' => $module,
                'updated_ids' => $updatedIds,
            ]);
        }

        if ($isBulkBatch) {
            $this->broadcastBulkSummary($module, 'updated', [
                'updated_ids' => $updatedIds,
                'updated_count' => $actuallyUpdated->count(),
                'skipped_invoiced_ids' => $skippedInvoicedIds,
                'changed_fields' => $changedFields,
                'detail_updated_count' => $detailUpdatedCount,
                'detail_added_count' => $detailAddedCount,
                'detail_mode' => $detailMode,
            ], $warehouseTouched);
        }
    }

    /**
     * Normalize incoming morph names to short AppServiceProvider morph keys.
     */
    public function normalizeMorphType(?string $raw, bool $forFilter = false): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (strtolower($trimmed) === 'text') {
            return $forFilter ? '__TEXT__' : null;
        }

        $clean = ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $trimmed), '\\/');
        return match (strtolower($clean)) {
            'fishtype', 'fish_type', 'fish' => 'FishType',
            'guanotype', 'guano_type', 'guano' => 'GuanoType',
            'packagetype', 'package_type', 'package' => 'PackageType',
            default => throw ValidationException::withMessages([
                'stockable_type' => ["Unsupported stockable_type: {$raw}"],
            ]),
        };
    }

    private function normalizeExistingMorph(?string $raw): string
    {
        $trimmed = trim((string) ($raw ?? ''));
        if ($trimmed === '' || strtolower($trimmed) === 'text') {
            return '';
        }
        if (str_contains($trimmed, 'FishType')) return 'FishType';
        if (str_contains($trimmed, 'GuanoType')) return 'GuanoType';
        if (str_contains($trimmed, 'PackageType')) return 'PackageType';
        return ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $trimmed), '\\/');
    }

    private function validateParentFields(string $module, array $cfg, array $rawFields): array|JsonResponse
    {
        $unknownFields = array_diff(array_keys($rawFields), $cfg['allowed_parent_fields']);
        if (!empty($unknownFields)) {
            return response()->json([
                'message' => 'Unsupported field(s) for bulk update: ' . implode(', ', $unknownFields),
            ], 422);
        }

        $rules = match ($module) {
            'Charge' => [
                'date' => 'sometimes|required|date|before_or_equal:today',
                'charge_category_id' => 'sometimes|required|exists:charge_categories,id',
                'supplier_id' => 'sometimes|nullable|exists:suppliers,id',
                'fishery_id' => 'sometimes|nullable|exists:fisheries,id',
                'ship_id' => 'sometimes|nullable|exists:ships,id',
                'origin_id' => 'sometimes|nullable|exists:origins,id',
                'truck_ids' => 'sometimes|nullable|array',
                'truck_ids.*' => 'integer|exists:trucks,id',
                'reception_tracking_number' => 'sometimes|nullable|array',
                'tracking_onp_numbers' => 'sometimes|nullable|array',
                'description' => 'sometimes|nullable|string|max:1000',
                'tva_rate' => 'sometimes|nullable|numeric|min:0|max:100',
                'allow_invoice' => 'sometimes|boolean',
            ],
            'Production' => [
                'date' => 'sometimes|required|date|before_or_equal:today',
                'production_category_id' => 'sometimes|required|exists:production_categories,id',
                'production_type' => 'sometimes|nullable|string|in:intern,extern,standard,sous_traitance,guano',
                'supplier_id' => 'sometimes|nullable|exists:suppliers,id',
                'client_id' => 'sometimes|nullable|exists:clients,id',
                'fishery_id' => 'sometimes|nullable|exists:fisheries,id',
                'ship_id' => 'sometimes|nullable|exists:ships,id',
                'origin_id' => 'sometimes|nullable|exists:origins,id',
                'charge_id' => 'sometimes|nullable|exists:charges,id',
                'reception_tracking_number' => 'sometimes|nullable|array',
                'tracking_onp_numbers' => 'sometimes|nullable|array',
                'production_tracking_number' => 'sometimes|nullable|array',
                'observation' => 'sometimes|nullable|string|max:1000',
                'description' => 'sometimes|nullable|string|max:1000',
                'allow_invoice' => 'sometimes|boolean',
            ],
            'Shipping' => [
                'date' => 'sometimes|required|date|before_or_equal:today',
                'shipping_category_id' => 'sometimes|required|exists:shipping_categories,id',
                'client_id' => 'sometimes|nullable|exists:clients,id',
                'fishery_id' => 'sometimes|nullable|exists:fisheries,id',
                'ship_id' => 'sometimes|nullable|exists:ships,id',
                'origin_id' => 'sometimes|nullable|exists:origins,id',
                'truck_ids' => 'sometimes|nullable|array',
                'truck_ids.*' => 'integer|exists:trucks,id',
                'shipping_tracking_number' => 'sometimes|nullable|array',
                'tracking_onp_numbers' => 'sometimes|nullable|array',
                'direction' => 'sometimes|nullable|string|in:local,export',
                'description' => 'sometimes|nullable|string|max:1000',
                'tva_rate' => 'sometimes|nullable|numeric|min:0|max:100',
                'allow_invoice' => 'sometimes|boolean',
            ],
        };

        $validated = Validator::make($rawFields, $rules)->validate();

        foreach (['reception_tracking_number', 'tracking_onp_numbers', 'production_tracking_number', 'shipping_tracking_number'] as $trkKey) {
            if (array_key_exists($trkKey, $validated) && is_array($validated[$trkKey])) {
                $validated[$trkKey] = array_values(array_filter(
                    array_map(fn ($v) => trim((string) $v), $validated[$trkKey]),
                    fn ($v) => $v !== ''
                ));
            }
        }

        return $validated;
    }

    private function validateAndNormalizeDetailOps(string $module, array $cfg, array $rawOps): array
    {
        $detailTable = $cfg['detail_table'];
        $envelope = Validator::make($rawOps, [
            'mode' => 'required|string|in:update_matching,add_line',
            'recalculate_prices' => 'sometimes|boolean',
            'filter' => 'sometimes|nullable|array',
            'detail_ids' => 'sometimes|nullable|array',
            'detail_ids.*' => 'integer|min:1',
            'updates' => 'sometimes|nullable|array',
            'detail_updates' => 'sometimes|nullable|array',
            'detail_updates.*.id' => "required|integer|exists:{$detailTable},id,deleted_at,NULL",
            'detail_updates.*.updates' => 'required|array',
            'new_detail' => 'sometimes|nullable|array',
        ])->validate();

        $mode = $envelope['mode'];
        $recalculatePrices = array_key_exists('recalculate_prices', $envelope)
            ? (bool) $envelope['recalculate_prices']
            : true;

        $catFk = $cfg['detail_category_fk'];
        $catTable = $cfg['detail_category_table'];

        $detailRules = [
            $catFk => "sometimes|required|integer|exists:{$catTable},id",
            'stockable_type' => 'sometimes|nullable|string',
            'stockable_id' => 'sometimes|nullable|integer',
            'article_description' => 'sometimes|nullable|string|max:1000',
            'package_type_id' => 'sometimes|nullable|integer|exists:package_types,id',
            'nbr_box' => 'sometimes|nullable|numeric|min:0',
            'weight' => 'sometimes|nullable|numeric|min:0',
            'unit_price' => 'sometimes|nullable|numeric|min:0',
            'total_price' => 'sometimes|nullable|numeric|min:0',
            'warehouse_id' => ['sometimes', 'nullable', 'integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'source_warehouse_id' => ['sometimes', 'nullable', 'integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'destination_warehouse_id' => ['sometimes', 'nullable', 'integer', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'warehouse_operation' => 'sometimes|nullable|string|in:stock_in,stock_out',
            'truck_id' => 'sometimes|nullable|integer|exists:trucks,id',
        ];
        if ($module === 'Charge') {
            $detailRules['weight_invoice'] = 'sometimes|nullable|numeric|min:0';
            $detailRules['supplier_id'] = 'sometimes|nullable|integer|exists:suppliers,id';
        }
        if ($module === 'Shipping') {
            $detailRules['selected_balance_id'] = 'sometimes|nullable|integer';
        }

        if ($mode === 'update_matching') {
            $rawFilter = is_array($envelope['filter'] ?? null) ? $envelope['filter'] : [];
            if (array_key_exists($catFk, $rawFilter) && !array_key_exists('detail_category_id', $rawFilter)) {
                $rawFilter['detail_category_id'] = $rawFilter[$catFk];
            }
            $validatedFilter = Validator::make($rawFilter, [
                'detail_category_id' => 'sometimes|nullable|integer',
                'stockable_type' => 'sometimes|nullable|string',
                'stockable_id' => 'sometimes|nullable|integer',
                'warehouse_id' => 'sometimes|nullable|integer',
                'warehouse_operation' => 'sometimes|nullable|string|in:stock_in,stock_out',
            ])->validate();

            if (array_key_exists('stockable_type', $validatedFilter)) {
                $validatedFilter['stockable_type'] = $this->normalizeMorphType($validatedFilter['stockable_type'], true);
            }

            $detailIds = (array_key_exists('detail_ids', $envelope) && $envelope['detail_ids'] !== null)
                ? array_values(array_unique(array_map('intval', $envelope['detail_ids'])))
                : null;

            $rawUpdates = $envelope['updates'] ?? [];
            $validatedUpdates = (is_array($rawUpdates) && !empty($rawUpdates))
                ? $this->validateDetailPayload($rawUpdates, $cfg, $detailRules, 'detail_operations.updates')
                : [];

            $detailUpdatesById = [];
            $rawDetailUpdates = is_array($envelope['detail_updates'] ?? null) ? $envelope['detail_updates'] : [];
            foreach ($rawDetailUpdates as $idx => $item) {
                $rowRawUpdates = $item['updates'] ?? [];
                if (empty($rowRawUpdates)) {
                    continue;
                }
                $validatedRow = $this->validateDetailPayload(
                    $rowRawUpdates,
                    $cfg,
                    $detailRules,
                    "detail_operations.detail_updates.{$idx}.updates"
                );
                $did = (int) $item['id'];
                $detailUpdatesById[$did] = array_merge($detailUpdatesById[$did] ?? [], $validatedRow);
            }

            if (empty($validatedUpdates) && empty($detailUpdatesById)) {
                throw ValidationException::withMessages([
                    'detail_operations.updates' => ['At least one detail field must be provided in detail_operations.updates or detail_operations.detail_updates.'],
                ]);
            }

            return [
                'mode' => 'update_matching',
                'recalculate_prices' => $recalculatePrices,
                'filter' => $validatedFilter,
                'detail_ids' => $detailIds,
                'updates' => $validatedUpdates,
                'detail_updates' => $detailUpdatesById,
            ];
        }

        // mode === 'add_line'
        $rawNew = $envelope['new_detail'] ?? [];
        if (!is_array($rawNew) || empty($rawNew)) {
            throw ValidationException::withMessages([
                'detail_operations.new_detail' => ['detail_operations.new_detail is required when mode is add_line.'],
            ]);
        }

        $addRules = $detailRules;
        $addRules[$catFk] = "required|integer|exists:{$catTable},id";
        $validatedNew = $this->validateDetailPayload($rawNew, $cfg, $addRules, 'detail_operations.new_detail', true);

        DetailStockRegimeValidator::validateSingle(
            isset($validatedNew[$catFk]) ? (int) $validatedNew[$catFk] : null,
            isset($validatedNew['warehouse_id']) && $validatedNew['warehouse_id'] !== '' ? (int) $validatedNew['warehouse_id'] : null,
            $cfg['detail_category_model'],
            [],
            'detail_operations.new_detail.warehouse_id'
        );

        return [
            'mode' => 'add_line',
            'recalculate_prices' => $recalculatePrices,
            'filter' => [],
            'new_detail' => $validatedNew,
        ];
    }

    /**
     * Validate a single detail payload (updates, per-detail override, or new_detail) uniformly.
     */
    private function validateDetailPayload(
        array $rawDetail,
        array $cfg,
        array $rules,
        string $errorPrefix,
        bool $isCreate = false
    ): array {
        $catFk = $cfg['detail_category_fk'];
        if (array_key_exists('detail_category_id', $rawDetail)) {
            if (!array_key_exists($catFk, $rawDetail)) {
                $rawDetail[$catFk] = $rawDetail['detail_category_id'];
            }
            unset($rawDetail['detail_category_id']);
        }

        $unknownDetailFields = array_diff(array_keys($rawDetail), $cfg['allowed_detail_fields']);
        if (!empty($unknownDetailFields)) {
            throw ValidationException::withMessages([
                $errorPrefix => ['Unsupported detail field(s): ' . implode(', ', $unknownDetailFields)],
            ]);
        }

        $validated = Validator::make($rawDetail, $rules)->validate();

        $this->assertMerchandiseWarehouses($validated, $errorPrefix);

        return $this->normalizeAndVerifyStockable($validated, $errorPrefix, $isCreate);
    }

    /**
     * Explicit lookup guard ensuring no warehouse reference or selected balance targets a spare_parts warehouse.
     *
     * @throws ValidationException
     */
    private function assertMerchandiseWarehouses(array $data, string $prefix): void
    {
        foreach (['warehouse_id', 'source_warehouse_id', 'destination_warehouse_id'] as $col) {
            if (!array_key_exists($col, $data) || $data[$col] === null || $data[$col] === '') {
                continue;
            }

            $wh = Warehouse::whereNull('deleted_at')->find((int) $data[$col]);
            if (!$wh || !$wh->isMerchandiseStock()) {
                throw ValidationException::withMessages([
                    "{$prefix}.{$col}" => [
                        $wh
                            ? "Warehouse \"{$wh->name}\" is a Spare Parts warehouse and cannot be used for merchandise operations."
                            : "Selected warehouse (#{$data[$col]}) does not exist.",
                    ],
                ]);
            }
        }

        if (array_key_exists('selected_balance_id', $data) && $data['selected_balance_id'] !== null && $data['selected_balance_id'] !== '') {
            $balance = WarehouseBalance::with('warehouse')->find((int) $data['selected_balance_id']);
            if ($balance && (!$balance->warehouse || !$balance->warehouse->isMerchandiseStock())) {
                throw ValidationException::withMessages([
                    "{$prefix}.selected_balance_id" => [
                        'Selected balance belongs to a Spare Parts or archived warehouse and cannot be used for merchandise operations.',
                    ],
                ]);
            }
        }
    }

    private function normalizeAndVerifyStockable(array $data, string $prefix, bool $isCreate = false): array
    {
        if (array_key_exists('stockable_type', $data)) {
            $norm = $this->normalizeMorphType($data['stockable_type'], false);
            $data['stockable_type'] = $norm;
            if ($norm === null) {
                $data['stockable_id'] = null;
            }
        }

        $type = $data['stockable_type'] ?? null;
        $id = $data['stockable_id'] ?? null;

        if ($id !== null) {
            if ($type !== null) {
                $this->assertStockableExists($type, (int) $id, $prefix);
            } elseif ($isCreate) {
                throw ValidationException::withMessages([
                    "{$prefix}.stockable_type" => ['stockable_type is required when stockable_id is provided.'],
                ]);
            }
        }

        return $data;
    }

    private function assertStockableExists(string $morphType, int $id, string $prefix): void
    {
        $exists = match ($morphType) {
            'FishType' => FishType::where('id', $id)->exists(),
            'GuanoType' => GuanoType::where('id', $id)->exists(),
            'PackageType' => PackageType::where('id', $id)->exists(),
            default => false,
        };

        if (!$exists) {
            throw ValidationException::withMessages([
                "{$prefix}.stockable_id" => ["Selected {$morphType} (#{$id}) does not exist."],
            ]);
        }
    }

    private function checkClosedFiscalYears(string $module, array $validatedFields): ?JsonResponse
    {
        if (!array_key_exists('date', $validatedFields)) {
            return null;
        }

        $targetYear = (int) date('Y', strtotime($validatedFields['date']));
        $supplierClosed = in_array($module, ['Charge', 'Production'], true)
            && FiscalYearClosing::where('year', $targetYear)->where('is_closed', true)->exists();
        $clientClosed = in_array($module, ['Shipping', 'Production'], true)
            && ClientFiscalYearClosing::where('year', $targetYear)->where('is_closed', true)->exists();

        if ($supplierClosed || $clientClosed) {
            $label = strtolower($module);
            return response()->json([
                'message' => "Fiscal year {$targetYear} is closed. Cannot update {$label} date.",
            ], 403);
        }

        return null;
    }

    private function isRecordLockedByInvoice(string $module, Model $record, bool $onlyNoteUpdate): bool
    {
        if ($module === 'Production') {
            return (!empty($record->supplier_invoice_id) || !empty($record->client_invoice_id)) && !$onlyNoteUpdate;
        }

        return !empty($record->invoice_id);
    }

    /**
     * Batch-load partner/origin/fishery display names for all parent field sets in the request.
     */
    private function preloadNameLookup(array $fieldSets): array
    {
        $supplierIds = [];
        $clientIds = [];
        $originIds = [];
        $fisheryIds = [];

        foreach ($fieldSets as $fields) {
            if (!empty($fields['supplier_id'])) {
                $supplierIds[(int) $fields['supplier_id']] = true;
            }
            if (!empty($fields['client_id'])) {
                $clientIds[(int) $fields['client_id']] = true;
            }
            if (!empty($fields['origin_id'])) {
                $originIds[(int) $fields['origin_id']] = true;
            }
            if (!empty($fields['fishery_id'])) {
                $fisheryIds[(int) $fields['fishery_id']] = true;
            }
        }

        return [
            'supplier' => !empty($supplierIds) ? Supplier::whereIn('id', array_keys($supplierIds))->pluck('name', 'id')->all() : [],
            'client' => !empty($clientIds) ? Client::whereIn('id', array_keys($clientIds))->pluck('name', 'id')->all() : [],
            'origin' => !empty($originIds) ? Origin::whereIn('id', array_keys($originIds))->pluck('name', 'id')->all() : [],
            'fishery' => !empty($fisheryIds) ? Fishery::whereIn('id', array_keys($fisheryIds))->pluck('name', 'id')->all() : [],
        ];
    }

    private function resolveNameOverrides(array $validatedFields, array $nameLookup): array
    {
        return [
            'supplier_name' => array_key_exists('supplier_id', $validatedFields)
                ? ($validatedFields['supplier_id'] ? ($nameLookup['supplier'][(int) $validatedFields['supplier_id']] ?? null) : null)
                : null,
            'client_name' => array_key_exists('client_id', $validatedFields)
                ? ($validatedFields['client_id'] ? ($nameLookup['client'][(int) $validatedFields['client_id']] ?? null) : null)
                : null,
            'origin_name' => array_key_exists('origin_id', $validatedFields)
                ? ($validatedFields['origin_id'] ? ($nameLookup['origin'][(int) $validatedFields['origin_id']] ?? null) : null)
                : null,
            'fishery_name' => array_key_exists('fishery_id', $validatedFields)
                ? ($validatedFields['fishery_id'] ? ($nameLookup['fishery'][(int) $validatedFields['fishery_id']] ?? null) : null)
                : null,
        ];
    }

    private function filterMatchingDetails(
        Collection $details,
        array $filter,
        string $catFk,
        ?array $detailIds = null
    ): Collection {
        if ($detailIds !== null) {
            $idSet = array_flip($detailIds);
            $details = $details->filter(fn ($d) => isset($idSet[(int) $d->id]));
        }

        if (empty($filter)) {
            return $details->values();
        }

        return $details->filter(function ($detail) use ($filter, $catFk) {
            if (!empty($filter['detail_category_id']) && (int) $detail->{$catFk} !== (int) $filter['detail_category_id']) {
                return false;
            }
            if (array_key_exists('stockable_type', $filter) && $filter['stockable_type'] !== null) {
                $existingType = $this->normalizeExistingMorph($detail->stockable_type);
                if ($filter['stockable_type'] === '__TEXT__') {
                    if ($existingType !== '') {
                        return false;
                    }
                } elseif ($existingType !== $filter['stockable_type']) {
                    return false;
                }
            }
            if (!empty($filter['stockable_id']) && (int) $detail->stockable_id !== (int) $filter['stockable_id']) {
                return false;
            }
            if (!empty($filter['warehouse_id']) && (int) $detail->warehouse_id !== (int) $filter['warehouse_id']) {
                return false;
            }
            if (!empty($filter['warehouse_operation']) && (string) $detail->warehouse_operation !== (string) $filter['warehouse_operation']) {
                return false;
            }
            return true;
        })->values();
    }

    private function applyParentFields(
        string $module,
        Model $record,
        array $validatedFields,
        MoroccanTaxService $taxService,
        bool $recomputeTaxImmediately,
        bool $directionChanged = false
    ): void {
        $scalarUpdates = array_diff_key($validatedFields, array_flip(['truck_ids', 'tva_rate', 'observation', 'description']));
        if (!empty($scalarUpdates)) {
            $record->fill($scalarUpdates);
        }

        if ($module === 'Production') {
            if (array_key_exists('description', $validatedFields) || array_key_exists('observation', $validatedFields)) {
                $desc = array_key_exists('description', $validatedFields)
                    ? $validatedFields['description']
                    : $validatedFields['observation'];
                $record->forceFill(['description' => $desc]);
            }
        } elseif (array_key_exists('description', $validatedFields)) {
            $record->description = $validatedFields['description'];
        }

        if (in_array($module, ['Charge', 'Shipping'], true)) {
            $hasTaxChange = array_key_exists('tva_rate', $validatedFields)
                || ($module === 'Shipping' && array_key_exists('direction', $validatedFields));

            if ($hasTaxChange) {
                if ($recomputeTaxImmediately) {
                    $this->applyTaxFields($module, $record, $validatedFields, $taxService, $directionChanged);
                } elseif (array_key_exists('tva_rate', $validatedFields) && $validatedFields['tva_rate'] !== null) {
                    $record->forceFill([
                        'tva_rate' => (float) $validatedFields['tva_rate'],
                    ]);
                }
            }
        }

        $record->save();

        if (in_array($module, ['Charge', 'Shipping'], true) && array_key_exists('truck_ids', $validatedFields)) {
            $record->trucks()->sync($validatedFields['truck_ids'] ?? []);
        }

        // Clear potentially stale belongsTo relations before warehouse operations read them
        $relationsToRefresh = array_values(array_intersect(
            ['supplier', 'client', 'origin', 'fishery', 'charge'],
            array_keys($record->getRelations())
        ));
        if (!empty($relationsToRefresh)) {
            $record->load($relationsToRefresh);
        }
    }

    private function applyTaxFields(
        string $module,
        Model $record,
        array $validatedFields,
        MoroccanTaxService $taxService,
        bool $directionChanged = false
    ): void {
        $table = $module === 'Charge' ? 'charges' : 'shippings';
        if (!Schema::hasColumn($table, 'tva_amount') || !Schema::hasColumn($table, 'total_ttc')) {
            return;
        }

        if (array_key_exists('tva_rate', $validatedFields)) {
            $explicitRate = $validatedFields['tva_rate'] !== null ? (float) $validatedFields['tva_rate'] : null;
        } elseif ($directionChanged) {
            // When Shipping direction flips (local <-> export) without an explicit tva_rate, let MoroccanTaxService derive the regime rate
            $explicitRate = null;
        } else {
            $explicitRate = $record->tva_rate !== null ? (float) $record->tva_rate : null;
        }

        $direction = $module === 'Shipping'
            ? ($validatedFields['direction'] ?? ($record->direction ?: 'local'))
            : 'local';

        $tax = $taxService->calculateTaxForAmount(
            (float) ($record->total_price ?? 0),
            strtolower($module),
            $direction,
            $explicitRate
        );

        $record->forceFill([
            'tva_rate' => $tax['tva_rate'],
            'tva_amount' => $tax['tva_amount'],
            'total_ttc' => $tax['total_ttc'],
        ]);
    }

    private function applyMatchingDetailUpdates(
        string $module,
        Collection $matchedDetails,
        array $baseUpdates,
        array $perDetailUpdates,
        bool $recalculatePrices,
        string $recordDateStr,
        ?SecondaryPackagingService $secService,
        ?Collection $secCategories,
        ?Collection $secConfigs,
        array &$appliedDetailFieldKeys = [],
        array &$detailExtraById = []
    ): int {
        $count = 0;
        foreach ($matchedDetails as $detail) {
            $rowUpdates = array_merge($baseUpdates, $perDetailUpdates[(int) $detail->id] ?? []);
            if (empty($rowUpdates)) {
                continue;
            }

            foreach (array_keys($rowUpdates) as $dk) {
                $appliedDetailFieldKeys[$dk] = true;
            }
            if (array_key_exists('selected_balance_id', $rowUpdates)) {
                $detailExtraById[(int) $detail->id] = [
                    'selected_balance_id' => $rowUpdates['selected_balance_id'],
                ];
            }

            $fillUpdates = array_diff_key($rowUpdates, ['selected_balance_id' => true]);
            if (empty($fillUpdates)) {
                // Only selected_balance_id was updated -> still triggers warehouse reprocess on this row
                $count++;
                continue;
            }

            $priceDriversUpdated = array_key_exists('weight', $rowUpdates)
                || array_key_exists('nbr_box', $rowUpdates)
                || array_key_exists('unit_price', $rowUpdates);
            $explicitTotalSupplied = array_key_exists('total_price', $rowUpdates) && $rowUpdates['total_price'] !== null;

            $oldWeight = (float) ($detail->weight ?? 0);
            $oldWeightInvoice = $detail->weight_invoice;

            // If stockable_id is updated without stockable_type, verify against existing row's morph type
            if (array_key_exists('stockable_id', $fillUpdates) && $fillUpdates['stockable_id'] !== null && !array_key_exists('stockable_type', $fillUpdates)) {
                $existingType = $this->normalizeExistingMorph($detail->stockable_type);
                if ($existingType === '') {
                    throw ValidationException::withMessages([
                        'detail_operations.updates.stockable_type' => ['stockable_type is required when setting stockable_id on a free-text detail.'],
                    ]);
                }
                $this->assertStockableExists($existingType, (int) $fillUpdates['stockable_id'], 'detail_operations.updates');
                $detail->stockable_type = $existingType;
            }

            // If stockable_type switches to a different non-null morph without stockable_id, ensure existing stockable_id isn't silently paired with the wrong model
            if (
                array_key_exists('stockable_type', $fillUpdates)
                && $fillUpdates['stockable_type'] !== null
                && !array_key_exists('stockable_id', $fillUpdates)
                && $detail->stockable_id !== null
                && $this->normalizeExistingMorph($detail->stockable_type) !== $fillUpdates['stockable_type']
            ) {
                throw ValidationException::withMessages([
                    'detail_operations.updates.stockable_id' => ['stockable_id is required when changing stockable_type.'],
                ]);
            }

            $detail->fill($fillUpdates);

            // Normalize stored stockable_type on touched detail to AppServiceProvider short morph
            if ($detail->stockable_type !== null && $detail->stockable_type !== '') {
                $norm = $this->normalizeExistingMorph($detail->stockable_type);
                $detail->stockable_type = $norm !== '' ? $norm : null;
            }

            if ($recalculatePrices && !$explicitTotalSupplied) {
                $needsRecalc = $priceDriversUpdated || !$detail->total_price || (float) $detail->total_price == 0;
                if ($needsRecalc) {
                    $zeroedByExplicitUnitPrice = array_key_exists('unit_price', $rowUpdates)
                        && $rowUpdates['unit_price'] !== null
                        && (float) $rowUpdates['unit_price'] == 0.0;
                    $detail->total_price = $zeroedByExplicitUnitPrice
                        ? 0.0
                        : $this->computeLineTotalPrice(
                            $detail->weight,
                            $detail->nbr_box,
                            $detail->unit_price,
                            $detail->total_price
                        );
                }
            }

            if ($module === 'Charge') {
                $weightWasNullOrMatched = $oldWeightInvoice === null
                    || $oldWeightInvoice === ''
                    || abs((float) $oldWeightInvoice - $oldWeight) < 0.009;
                if (
                    array_key_exists('weight', $fillUpdates)
                    && !array_key_exists('weight_invoice', $fillUpdates)
                    && $weightWasNullOrMatched
                ) {
                    // Sync weight_invoice only when it wasn't customized away from weight
                    $detail->weight_invoice = (float) ($detail->weight ?? 0) > 0 ? $detail->weight : null;
                } elseif (($detail->weight_invoice === null || $detail->weight_invoice === '') && (float) ($detail->weight ?? 0) > 0) {
                    $detail->weight_invoice = $detail->weight;
                }
            }

            if ($module === 'Production' && $secService) {
                $enriched = $secService->enrichDetail([
                    'detail_production_category_id' => $detail->detail_production_category_id,
                    'stockable_type' => $detail->stockable_type,
                    'warehouse_operation' => $detail->warehouse_operation,
                    'package_type_id' => $detail->package_type_id,
                    'nbr_box' => $detail->nbr_box,
                ], $recordDateStr, $secCategories, $secConfigs);
                $detail->secondary_packaging_cost = $enriched['secondary_packaging_cost'];
                $detail->secondary_packaging_details = $enriched['secondary_packaging_details'];
            }

            $detail->save();
            $count++;
        }

        return $count;
    }

    private function createNewDetailLine(
        string $module,
        Model $record,
        string $detailRelation,
        array $newDetail,
        bool $recalculatePrices,
        string $recordDateStr,
        ?SecondaryPackagingService $secService,
        ?Collection $secCategories,
        ?Collection $secConfigs
    ): Model {
        $line = array_diff_key($newDetail, ['selected_balance_id' => true]);

        $w = isset($line['weight']) ? (float) $line['weight'] : 0.0;
        $nbr = isset($line['nbr_box']) ? (float) $line['nbr_box'] : 0.0;
        $up = isset($line['unit_price']) ? (float) $line['unit_price'] : 0.0;
        $tp = isset($line['total_price']) ? (float) $line['total_price'] : 0.0;

        if ($recalculatePrices && (!array_key_exists('total_price', $line) || $line['total_price'] === null)) {
            if ($w > 0 && $up > 0) {
                $line['total_price'] = round($w * $up, 2);
            } elseif ($nbr > 0 && $up > 0) {
                $line['total_price'] = round($nbr * $up, 2);
            }
        }
        if ((!array_key_exists('unit_price', $line) || $line['unit_price'] === null) && $w > 0 && $tp > 0) {
            $line['unit_price'] = round($tp / $w, 2);
        }

        if ($module === 'Charge') {
            if ((!array_key_exists('weight_invoice', $line) || $line['weight_invoice'] === null || $line['weight_invoice'] === '') && $w > 0) {
                $line['weight_invoice'] = $w;
            }
        }

        if ($module === 'Production' && $secService) {
            $line = $secService->enrichDetail($line, $recordDateStr, $secCategories, $secConfigs);
        }

        return $record->{$detailRelation}()->create($line);
    }

    private function computeLineTotalPrice(mixed $weight, mixed $nbrBox, mixed $unitPrice, mixed $fallbackTotal): mixed
    {
        $w = (float) ($weight ?? 0);
        $nbr = (float) ($nbrBox ?? 0);
        $up = (float) ($unitPrice ?? 0);

        if ($w > 0 && $up > 0) {
            return round($w * $up, 2);
        }
        if ($nbr > 0 && $up > 0) {
            return round($nbr * $up, 2);
        }
        return $fallbackTotal;
    }

    private function recomputeParentTotals(
        string $module,
        Model $record,
        string $detailRelation,
        array $validatedFields,
        MoroccanTaxService $taxService,
        bool $directionChanged = false,
        ?Collection $secConfigsByPkg = null
    ): void {
        $details = $record->{$detailRelation}()->whereNull('deleted_at')->get();

        $totalWeight = $details->isEmpty() ? 0.0 : round((float) $details->sum('weight'), 2);
        $totalPrice = $details->isEmpty() ? 0.0 : round((float) $details->sum('total_price'), 2);

        $record->total_weight = $totalWeight;
        $record->total_price = $totalPrice;

        if ($module === 'Charge') {
            if (Schema::hasColumn('charges', 'total_weight_invoice')) {
                $totalWeightInvoice = $details->isEmpty() ? 0.0 : round((float) $details->sum(function ($dc) {
                    return $dc->weight_invoice !== null ? (float) $dc->weight_invoice : (float) $dc->weight;
                }), 2);
                $record->total_weight_invoice = $totalWeightInvoice;
            }
            $this->applyTaxFields('Charge', $record, $validatedFields, $taxService);
            $record->save();
        } elseif ($module === 'Production') {
            $record->save();
            /** @var Production $record */
            $record->load(['productionCategory', 'detailProductions.detailProductionCategory', 'detailProductionPackages.packageType']);
            SecondaryPackagingService::recalculateProduction($record, $secConfigsByPkg);
        } elseif ($module === 'Shipping') {
            $this->applyTaxFields('Shipping', $record, $validatedFields, $taxService, $directionChanged);
            $record->save();
        } else {
            $record->save();
        }
    }

    /**
     * Reverse DetailProductionPackage warehouse exits, delete orphaned detail_production_packages,
     * and reset total_packaging_consumed = 0 when a Production moves to a category with enable_detail_package = false.
     */
    private function cleanupDisabledDetailPackages(Production $production): bool
    {
        $pkgRows = $production->detailProductionPackages()->whereNull('deleted_at')->get();
        $hadConsumed = (float) ($production->total_packaging_consumed ?? 0) > 0;

        if ($pkgRows->isEmpty() && !$hadConsumed) {
            return false;
        }

        $ledger = app(StockLotLedgerService::class);
        $actor = auth()->user();

        foreach ($pkgRows as $pkg) {
            $reversals = $ledger->reverseBySource(
                'DetailProductionPackage',
                (int) $pkg->id,
                "Production #{$production->id} category disabled detail packages",
                $actor
            );

            if (empty($reversals)) {
                $ops = WarehouseBalanceOperation::where('source_type', 'DetailProductionPackage')
                    ->where('source_id', $pkg->id)
                    ->get();
                foreach ($ops as $op) {
                    $balance = $op->warehouseBalance;
                    $op->delete();
                    if ($balance) {
                        $balance->recalculateRemaining();
                    }
                }
            }

            $pkg->delete();
        }

        if ((float) ($production->total_packaging_consumed ?? 0) !== 0.0) {
            $production->forceFill(['total_packaging_consumed' => 0])->save();
        }

        $production->unsetRelation('detailProductionPackages');

        return true;
    }

    private function reloadRecordForWarehouse(string $module, Model $record, string $detailRelation): void
    {
        $with = match ($module) {
            'Charge' => [$detailRelation, 'supplier', 'origin', 'fishery'],
            'Production' => [
                'productionCategory',
                "{$detailRelation}.stockable",
                "{$detailRelation}.detailProductionCategory",
                "{$detailRelation}.warehouse",
                'detailProductionPackages.packageType',
                'supplier',
                'client',
                'origin',
                'fishery',
                'charge.detailCharges.stockable',
                'charge.supplier',
                'charge.origin',
                'charge.fishery',
            ],
            'Shipping' => ["{$detailRelation}.warehouse", 'client', 'origin', 'fishery'],
        };

        $record->load($with);
    }

    private function hasWarehouseImpact(string $module, Collection $details): bool
    {
        foreach ($details as $d) {
            if ($d->warehouse_id && $d->warehouse_operation && $d->stockable_type && $d->stockable_id) {
                return true;
            }
            if (in_array($module, ['Production', 'Shipping'], true) && $d->package_type_id && (float) ($d->nbr_box ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    private function syncWarehouseMetadata(
        string $module,
        string $sourceType,
        Model $record,
        string $detailRelation,
        array $validatedFields,
        array $overrides
    ): bool {
        $detailIds = $record->{$detailRelation}->pluck('id')->all();
        if (empty($detailIds)) {
            return false;
        }

        $balanceUpdates = [];
        $opUpdates = [];

        if (array_key_exists('date', $validatedFields)) {
            if ($module !== 'Production' || !$record->charge_id) {
                $balanceUpdates['date'] = $validatedFields['date'];
            }
            $opUpdates['date'] = $validatedFields['date'];
        }
        if (in_array($module, ['Charge', 'Production'], true) && array_key_exists('supplier_id', $validatedFields)) {
            $balanceUpdates['supplier_name'] = $overrides['supplier_name'];
        }
        if (in_array($module, ['Production', 'Shipping'], true) && array_key_exists('client_id', $validatedFields)) {
            $balanceUpdates['client_name'] = $overrides['client_name'];
            $opUpdates['client_name'] = $overrides['client_name'];
        }
        if (array_key_exists('origin_id', $validatedFields)) {
            $balanceUpdates['origin_name'] = $overrides['origin_name'];
        }
        if (in_array($module, ['Charge', 'Production'], true) && array_key_exists('fishery_id', $validatedFields)) {
            $balanceUpdates['fishery_name'] = $overrides['fishery_name'];
        }
        if (in_array($module, ['Charge', 'Production'], true) && array_key_exists('reception_tracking_number', $validatedFields)) {
            $tn = $validatedFields['reception_tracking_number'];
            $balanceUpdates['reception_tracking_number'] = is_array($tn) ? ($tn[0] ?? null) : null;
        }

        $affected = 0;
        if (!empty($balanceUpdates)) {
            $affected += WarehouseBalance::where('source_type', $sourceType)
                ->whereIn('source_id', $detailIds)
                ->update($balanceUpdates);
        }
        if (!empty($opUpdates)) {
            $affected += WarehouseBalanceOperation::where('source_type', $sourceType)
                ->whereIn('source_id', $detailIds)
                ->update($opUpdates);
        }

        return $affected > 0;
    }
}
