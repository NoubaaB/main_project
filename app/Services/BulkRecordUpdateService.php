<?php

namespace App\Services;

use App\Models\Charge;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\DetailProductionCategory;
use App\Models\FiscalYearClosing;
use App\Models\FishType;
use App\Models\Fishery;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\Shipping;
use App\Models\Supplier;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Observers\ModelChangeObserver;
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
            'detail_category_fk' => 'detail_charge_category_id',
            'detail_category_table' => 'detail_charge_categories',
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
            'detail_category_fk' => 'detail_production_category_id',
            'detail_category_table' => 'detail_production_categories',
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
            'detail_category_fk' => 'detail_shipping_category_id',
            'detail_category_table' => 'detail_shipping_categories',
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
            'ids' => 'required|array|min:1',
            'ids.*' => "integer|exists:{$cfg['table']},id",
            'field' => 'nullable|string',
            'fields' => 'nullable|array',
            'detail_operations' => 'nullable|array',
        ]);

        $rawFields = is_array($request->input('fields'))
            ? $request->input('fields')
            : ($request->filled('field') ? [$request->input('field') => $request->input('value')] : []);

        $rawDetailOps = is_array($request->input('detail_operations')) ? $request->input('detail_operations') : [];

        if (empty($rawFields) && empty($rawDetailOps)) {
            return response()->json(['message' => 'No fields or detail operations provided for bulk update.'], 422);
        }

        $validatedFields = !empty($rawFields)
            ? $this->validateParentFields($module, $cfg, $rawFields)
            : [];

        $detailOps = !empty($rawDetailOps)
            ? $this->validateAndNormalizeDetailOps($module, $cfg, $rawDetailOps)
            : null;

        if ($validatedFields instanceof JsonResponse) {
            return $validatedFields;
        }

        if ($fiscalError = $this->checkClosedFiscalYears($module, $validatedFields)) {
            return $fiscalError;
        }

        $ids = array_values(array_unique(array_map('intval', $base['ids'])));
        $modelClass = $cfg['model_class'];
        $detailRelation = $cfg['detail_relation'];

        $records = $modelClass::with([$detailRelation])->whereIn('id', $ids)->get();

        $onlyNoteUpdate = ($detailOps === null)
            && !empty($validatedFields)
            && empty(array_diff(array_keys($validatedFields), ['observation', 'description']));

        $skippedInvoicedIds = [];
        $updatable = collect();
        foreach ($records as $rec) {
            if ($this->isRecordLockedByInvoice($module, $rec, $onlyNoteUpdate)) {
                $skippedInvoicedIds[] = (int) $rec->id;
                continue;
            }
            $updatable->push($rec);
        }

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

        $oldDataById = [];
        $actuallyUpdated = collect();
        $detailUpdatedCount = 0;
        $detailAddedCount = 0;
        $warehouseTouched = false;

        $overrides = $this->resolveNameOverrides($validatedFields);
        $taxService = app(MoroccanTaxService::class);
        $secService = $module === 'Production' ? app(SecondaryPackagingService::class) : null;
        $secCategories = ($module === 'Production' && ($detailOps !== null || array_key_exists('date', $validatedFields)))
            ? DetailProductionCategory::all()->keyBy('id')
            : null;
        $secConfigs = ($module === 'Production' && ($detailOps !== null || array_key_exists('date', $validatedFields)))
            ? PackageSecondaryConfig::orderBy('date_start', 'desc')->orderBy('id', 'desc')->get()
            : null;

        ModelChangeObserver::withoutBroadcast(
            [$module, $cfg['detail_model'], 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use (
                $module,
                $cfg,
                $updatable,
                $validatedFields,
                $detailOps,
                $hooks,
                $overrides,
                $taxService,
                $secService,
                $secCategories,
                $secConfigs,
                &$oldDataById,
                &$actuallyUpdated,
                &$detailUpdatedCount,
                &$detailAddedCount,
                &$warehouseTouched
            ) {
                DB::transaction(function () use (
                    $module,
                    $cfg,
                    $updatable,
                    $validatedFields,
                    $detailOps,
                    $hooks,
                    $overrides,
                    $taxService,
                    $secService,
                    $secCategories,
                    $secConfigs,
                    &$oldDataById,
                    &$actuallyUpdated,
                    &$detailUpdatedCount,
                    &$detailAddedCount,
                    &$warehouseTouched
                ) {
                    $detailRelation = $cfg['detail_relation'];
                    $mode = $detailOps['mode'] ?? null;
                    $hasParentChanges = !empty($validatedFields);

                    foreach ($updatable as $record) {
                        $matchedDetails = ($mode === 'update_matching')
                            ? $this->filterMatchingDetails($record->{$detailRelation}, $detailOps['filter'] ?? [], $cfg['detail_category_fk'])
                            : collect();

                        $willModifyDetails = ($mode === 'add_line') || ($mode === 'update_matching' && $matchedDetails->isNotEmpty());

                        if (!$hasParentChanges && !$willModifyDetails) {
                            continue;
                        }

                        $oldDataById[$record->id] = $record->toArray();

                        if ($willModifyDetails) {
                            if ($this->hasWarehouseImpact($module, $record->{$detailRelation})) {
                                $warehouseTouched = true;
                            }
                            ($hooks['reverseWarehouse'])($record);
                        }

                        if ($hasParentChanges) {
                            $this->applyParentFields($module, $record, $validatedFields, $taxService, !$willModifyDetails);
                        }

                        if ($willModifyDetails) {
                            $recordDateStr = $record->date instanceof \DateTimeInterface
                                ? $record->date->format('Y-m-d')
                                : substr((string) $record->date, 0, 10);

                            if ($mode === 'update_matching') {
                                $detailUpdatedCount += $this->applyMatchingDetailUpdates(
                                    $module,
                                    $matchedDetails,
                                    $detailOps['updates'],
                                    $detailOps['recalculate_prices'],
                                    $recordDateStr,
                                    $secService,
                                    $secCategories,
                                    $secConfigs
                                );
                            } elseif ($mode === 'add_line') {
                                $this->createNewDetailLine(
                                    $module,
                                    $record,
                                    $detailRelation,
                                    $detailOps['new_detail'],
                                    $detailOps['recalculate_prices'],
                                    $recordDateStr,
                                    $secService,
                                    $secCategories,
                                    $secConfigs
                                );
                                $detailAddedCount++;
                            }

                            $this->recomputeParentTotals($module, $record, $detailRelation, $validatedFields, $taxService);

                            // Reload fresh details and parent relations before equilibrium & warehouse reprocessing
                            $this->reloadRecordForWarehouse($module, $record, $detailRelation);

                            if ($module === 'Production' && isset($hooks['computeEquilibrium'])) {
                                ($hooks['computeEquilibrium'])($record);
                            }

                            $newDetailExtra = $mode === 'add_line'
                                ? array_intersect_key($detailOps['new_detail'], ['selected_balance_id' => true])
                                : array_intersect_key($detailOps['updates'] ?? [], ['selected_balance_id' => true]);

                            foreach ($record->{$detailRelation} as $detail) {
                                ($hooks['processWarehouse'])($detail, $record, $newDetailExtra);
                            }

                            if ($this->hasWarehouseImpact($module, $record->{$detailRelation})) {
                                $warehouseTouched = true;
                            }
                        } else {
                            if ($module === 'Production') {
                                if (array_key_exists('charge_id', $validatedFields) && isset($hooks['computeEquilibrium'])) {
                                    $this->reloadRecordForWarehouse($module, $record, $detailRelation);
                                    ($hooks['computeEquilibrium'])($record);
                                }
                                if (array_key_exists('date', $validatedFields) && $secService && $record->{$detailRelation}->isNotEmpty()) {
                                    $secService->recalculateProduction($record, $secCategories, $secConfigs);
                                }
                            }

                            if ($this->syncWarehouseMetadata($module, $cfg['source_type'], $record, $detailRelation, $validatedFields, $overrides)) {
                                $warehouseTouched = true;
                            }
                        }

                        $actuallyUpdated->push($record);
                    }
                });
            }
        );

        $updatedCount = $actuallyUpdated->count();
        $updatedIds = $actuallyUpdated->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $detailFieldKeys = [];
        if ($detailOps !== null) {
            $detailPayload = ($detailOps['mode'] === 'add_line')
                ? ($detailOps['new_detail'] ?? [])
                : ($detailOps['updates'] ?? []);
            $catFk = $cfg['detail_category_fk'];
            foreach (array_keys($detailPayload) as $dk) {
                if ($dk === 'selected_balance_id') {
                    continue;
                }
                $detailFieldKeys[] = ($dk === $catFk) ? 'detail_category_id' : $dk;
            }
        }
        $changedFields = array_values(array_unique(array_merge(array_keys($validatedFields), $detailFieldKeys)));

        if ($updatedCount > 0) {
            $isBulkBatch = $updatedCount > 1;
            foreach ($actuallyUpdated as $rec) {
                $rec->load(($hooks['broadcastRelations'])($rec));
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
                    'updated_count' => $updatedCount,
                    'skipped_invoiced_ids' => $skippedInvoicedIds,
                    'changed_fields' => $changedFields,
                    'detail_updated_count' => $detailUpdatedCount,
                    'detail_added_count' => $detailAddedCount,
                    'detail_mode' => $detailOps['mode'] ?? null,
                ], $warehouseTouched);
            }
        }

        return response()->json([
            'message' => "{$updatedCount} {$module} record(s) updated successfully.",
            'updated_count' => $updatedCount,
            'updated_ids' => $updatedIds,
            'detail_updated_count' => $detailUpdatedCount,
            'detail_added_count' => $detailAddedCount,
            'skipped_invoiced_ids' => $skippedInvoicedIds,
            'changed_fields' => $changedFields,
            'warehouse_touched' => $warehouseTouched,
            $cfg['response_key'] => $actuallyUpdated->values(),
            'records' => $actuallyUpdated->values(),
        ]);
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
        $envelope = Validator::make($rawOps, [
            'mode' => 'required|string|in:update_matching,add_line',
            'recalculate_prices' => 'sometimes|boolean',
            'filter' => 'sometimes|nullable|array',
            'updates' => 'sometimes|nullable|array',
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
            'warehouse_id' => 'sometimes|nullable|integer|exists:warehouses,id',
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

        $filter = [];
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
            $filter = $validatedFilter;

            $rawUpdates = $envelope['updates'] ?? [];
            if (!is_array($rawUpdates) || empty($rawUpdates)) {
                throw ValidationException::withMessages([
                    'detail_operations.updates' => ['At least one detail field must be provided in detail_operations.updates.'],
                ]);
            }

            if (array_key_exists('detail_category_id', $rawUpdates)) {
                if (!array_key_exists($catFk, $rawUpdates)) {
                    $rawUpdates[$catFk] = $rawUpdates['detail_category_id'];
                }
                unset($rawUpdates['detail_category_id']);
            }

            $unknownDetailFields = array_diff(array_keys($rawUpdates), $cfg['allowed_detail_fields']);
            if (!empty($unknownDetailFields)) {
                throw ValidationException::withMessages([
                    'detail_operations.updates' => ['Unsupported detail field(s): ' . implode(', ', $unknownDetailFields)],
                ]);
            }

            $validatedUpdates = Validator::make($rawUpdates, $detailRules)->validate();
            $validatedUpdates = $this->normalizeAndVerifyStockable($validatedUpdates, 'detail_operations.updates');

            return [
                'mode' => 'update_matching',
                'recalculate_prices' => $recalculatePrices,
                'filter' => $filter,
                'updates' => $validatedUpdates,
            ];
        }

        // mode === 'add_line'
        $rawNew = $envelope['new_detail'] ?? [];
        if (!is_array($rawNew) || empty($rawNew)) {
            throw ValidationException::withMessages([
                'detail_operations.new_detail' => ['detail_operations.new_detail is required when mode is add_line.'],
            ]);
        }

        if (array_key_exists('detail_category_id', $rawNew)) {
            if (!array_key_exists($catFk, $rawNew)) {
                $rawNew[$catFk] = $rawNew['detail_category_id'];
            }
            unset($rawNew['detail_category_id']);
        }

        $unknownNewFields = array_diff(array_keys($rawNew), $cfg['allowed_detail_fields']);
        if (!empty($unknownNewFields)) {
            throw ValidationException::withMessages([
                'detail_operations.new_detail' => ['Unsupported detail field(s): ' . implode(', ', $unknownNewFields)],
            ]);
        }

        $addRules = $detailRules;
        $addRules[$catFk] = "required|integer|exists:{$catTable},id";

        $validatedNew = Validator::make($rawNew, $addRules)->validate();
        $validatedNew = $this->normalizeAndVerifyStockable($validatedNew, 'detail_operations.new_detail', true);

        return [
            'mode' => 'add_line',
            'recalculate_prices' => $recalculatePrices,
            'filter' => [],
            'new_detail' => $validatedNew,
        ];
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

    private function resolveNameOverrides(array $validatedFields): array
    {
        return [
            'supplier_name' => array_key_exists('supplier_id', $validatedFields)
                ? ($validatedFields['supplier_id'] ? (Supplier::find($validatedFields['supplier_id'])?->name ?: null) : null)
                : null,
            'client_name' => array_key_exists('client_id', $validatedFields)
                ? ($validatedFields['client_id'] ? (Client::find($validatedFields['client_id'])?->name ?: null) : null)
                : null,
            'origin_name' => array_key_exists('origin_id', $validatedFields)
                ? ($validatedFields['origin_id'] ? (Origin::find($validatedFields['origin_id'])?->name ?: null) : null)
                : null,
            'fishery_name' => array_key_exists('fishery_id', $validatedFields)
                ? ($validatedFields['fishery_id'] ? (Fishery::find($validatedFields['fishery_id'])?->name ?: null) : null)
                : null,
        ];
    }

    private function filterMatchingDetails(Collection $details, array $filter, string $catFk): Collection
    {
        if (empty($filter)) {
            return $details;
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
        bool $recomputeTaxImmediately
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
                    $this->applyTaxFields($module, $record, $validatedFields, $taxService);
                } elseif (array_key_exists('tva_rate', $validatedFields)) {
                    $record->forceFill([
                        'tva_rate' => $validatedFields['tva_rate'] !== null ? (float) $validatedFields['tva_rate'] : null,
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

    private function applyTaxFields(string $module, Model $record, array $validatedFields, MoroccanTaxService $taxService): void
    {
        $table = $module === 'Charge' ? 'charges' : 'shippings';
        if (!Schema::hasColumn($table, 'tva_amount') || !Schema::hasColumn($table, 'total_ttc')) {
            return;
        }

        $explicitRate = array_key_exists('tva_rate', $validatedFields)
            ? ($validatedFields['tva_rate'] !== null ? (float) $validatedFields['tva_rate'] : null)
            : ($record->tva_rate !== null ? (float) $record->tva_rate : null);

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
        array $updates,
        bool $recalculatePrices,
        string $recordDateStr,
        ?SecondaryPackagingService $secService,
        ?Collection $secCategories,
        ?Collection $secConfigs
    ): int {
        $fillUpdates = array_diff_key($updates, ['selected_balance_id' => true]);
        $priceDriversUpdated = array_key_exists('weight', $updates)
            || array_key_exists('nbr_box', $updates)
            || array_key_exists('unit_price', $updates);
        $explicitTotalSupplied = array_key_exists('total_price', $updates) && $updates['total_price'] !== null;

        $count = 0;
        foreach ($matchedDetails as $detail) {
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

            $detail->fill($fillUpdates);

            // Normalize stored stockable_type on touched detail to AppServiceProvider short morph
            if ($detail->stockable_type !== null && $detail->stockable_type !== '') {
                $norm = $this->normalizeExistingMorph($detail->stockable_type);
                $detail->stockable_type = $norm !== '' ? $norm : null;
            }

            if ($recalculatePrices && !$explicitTotalSupplied) {
                $needsRecalc = $priceDriversUpdated || !$detail->total_price || (float) $detail->total_price == 0;
                if ($needsRecalc) {
                    $detail->total_price = $this->computeLineTotalPrice(
                        $detail->weight,
                        $detail->nbr_box,
                        $detail->unit_price,
                        $detail->total_price
                    );
                }
            }

            if ($module === 'Charge') {
                if (($detail->weight_invoice === null || $detail->weight_invoice === '') && (float) ($detail->weight ?? 0) > 0) {
                    $detail->weight_invoice = $detail->weight;
                }
            }

            if ($module === 'Production' && $secService) {
                $enriched = $secService->enrichDetail([
                    'detail_production_category_id' => $detail->detail_production_category_id,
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
        MoroccanTaxService $taxService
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
        } elseif ($module === 'Production') {
            $totalSec = $details->isEmpty() ? 0.0 : round((float) $details->sum('secondary_packaging_cost'), 2);
            $record->total_secondary_packaging_cost = $totalSec;
        } elseif ($module === 'Shipping') {
            $this->applyTaxFields('Shipping', $record, $validatedFields, $taxService);
        }

        $record->save();
    }

    private function reloadRecordForWarehouse(string $module, Model $record, string $detailRelation): void
    {
        $with = match ($module) {
            'Charge' => [$detailRelation, 'supplier', 'origin', 'fishery'],
            'Production' => [
                "{$detailRelation}.stockable",
                "{$detailRelation}.detailProductionCategory",
                "{$detailRelation}.warehouse",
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
