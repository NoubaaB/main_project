<?php

namespace App\Http\Controllers;

use App\Models\Charge;
use App\Models\FiscalYearClosing;
use App\Models\Fishery;
use App\Models\Origin;
use App\Models\Supplier;
use App\Models\DetailCharge;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Services\MoroccanTaxService;
use App\Services\PlafondService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ChargeController extends Controller
{
    use BroadcastsModelChanges;
    /**
     * Store a new charge with detail charges and warehouse operations.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'charge_category_id' => 'required|exists:charge_categories,id',
            'reception_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'description' => 'nullable|string|max:1000',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'truck_ids' => 'nullable|array',
            'truck_ids.*' => 'exists:trucks,id',
            'total_price' => 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'total_weight_invoice' => 'nullable|numeric|min:0',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'details' => 'required|array|min:1',
            'details.*.detail_charge_category_id' => 'required|exists:detail_charge_categories,id',
            'details.*.article_description' => 'nullable|string',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.unit_price' => 'nullable|numeric|min:0',
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.weight_invoice' => 'nullable|numeric|min:0',
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.warehouse_id' => 'nullable|exists:warehouses,id',
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'details.*.supplier_id' => 'nullable|exists:suppliers,id',
        ]);

        // Auto-calculate missing line item prices and defaults
        foreach ($data['details'] as &$detail) {
            $w = isset($detail['weight']) ? (float) $detail['weight'] : 0;
            $up = isset($detail['unit_price']) ? (float) $detail['unit_price'] : 0;
            $nbr = isset($detail['nbr_box']) ? (float) $detail['nbr_box'] : 0;

            if (empty($detail['total_price']) || (float) $detail['total_price'] == 0) {
                if ($w > 0 && $up > 0) {
                    $detail['total_price'] = round($w * $up, 2);
                } elseif ($nbr > 0 && $up > 0) {
                    $detail['total_price'] = round($nbr * $up, 2);
                }
            }
            if (!isset($detail['weight_invoice']) || $detail['weight_invoice'] === null || $detail['weight_invoice'] === '') {
                $detail['weight_invoice'] = $w > 0 ? $w : null;
            }
        }
        unset($detail);

        // Calculate totals
        $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
        $totalWeight = collect($data['details'])->sum('weight') ?? 0;
        $totalWeightInvoice = collect($data['details'])->sum(function ($d) {
            return isset($d['weight_invoice']) && $d['weight_invoice'] !== null ? (float) $d['weight_invoice'] : (float) ($d['weight'] ?? 0);
        }) ?? 0;

        if (!empty($data['supplier_id'])) {
            $supplier = Supplier::find($data['supplier_id']);
            if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                $plafondCheck = app(PlafondService::class)->checkSupplierPlafond($supplier, $data['date'], (float)$totalPrice);
                if ($plafondCheck['is_blocked']) {
                    return response()->json([
                        'message' => $plafondCheck['message'] ?: "Le plafond fournisseur a été atteint. Création bloquée.",
                        'plafond_details' => $plafondCheck,
                    ], 422);
                }
            }
        }

        $charge = $this->withoutObserverBroadcast(['Charge', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $totalPrice, $totalWeight, $totalWeightInvoice) {
            return DB::transaction(function () use ($data, $totalPrice, $totalWeight, $totalWeightInvoice) {
                // Create charge
                $charge = Charge::create([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_weight_invoice' => $totalWeightInvoice,
                    'charge_category_id' => $data['charge_category_id'],
                    'reception_tracking_number' => $data['reception_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'description' => $data['description'] ?? null,
                    'supplier_id' => $data['supplier_id'] ?? null,
                ]);

                $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
                    (float) $totalPrice,
                    'charge',
                    'local',
                    isset($data['tva_rate']) ? (float) $data['tva_rate'] : null
                );
                $charge->forceFill([
                    'tva_rate' => $tax['tva_rate'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                ])->save();

                // Attach trucks
                if (!empty($data['truck_ids'])) {
                    $charge->trucks()->sync($data['truck_ids']);
                }

                // Create detail charges + warehouse operations
                foreach ($data['details'] as $detail) {
                    $dc = $charge->detailCharges()->create($detail);
                    $this->processWarehouseOperation($dc, $charge);
                }

                return $charge;
            });
        });

        $charge->load($this->chargeBroadcastRelations($charge));
        $this->broadcastChange('Charge', 'created', $charge->id, $charge->toArray());
        $this->broadcastChange('WarehouseBalance', 'updated', $charge->id);

        return response()->json(['charge' => $charge], 201);
    }

    public function show(Charge $charge)
    {
        $charge->load(
            'detailCharges.detailChargeCategory',
            'detailCharges.packageType',
            'detailCharges.warehouse',
            'detailCharges.truck',
            'supplier',
            'trucks',
            'chargeCategory',
            'fishery',
            'ship',
            'origin',
            'production',
            'supplierInvoice'
        );
        return response()->json(['charge' => $charge]);
    }

    public function update(Request $request, Charge $charge)
    {
        // Block modification if charge is linked to a supplier invoice
        if ($charge->invoice_id) {
            return response()->json([
                'message' => 'This charge is linked to a supplier invoice and cannot be modified.'
            ], 403);
        }

        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'charge_category_id' => 'required|exists:charge_categories,id',
            'reception_tracking_number' => 'nullable|array',
            'tracking_onp_numbers' => 'nullable|array',
            'fishery_id' => 'nullable|exists:fisheries,id',
            'ship_id' => 'nullable|exists:ships,id',
            'origin_id' => 'nullable|exists:origins,id',
            'description' => 'nullable|string|max:1000',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'truck_ids' => 'nullable|array',
            'total_price' => 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'total_weight_invoice' => 'nullable|numeric|min:0',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'details' => 'required|array|min:1',
            'details.*.detail_charge_category_id' => 'required|exists:detail_charge_categories,id',
            'details.*.article_description' => 'nullable|string',
            'details.*.stockable_type' => 'nullable|string',
            'details.*.stockable_id' => 'nullable|integer',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.unit_price' => 'nullable|numeric|min:0',
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.weight_invoice' => 'nullable|numeric|min:0',
            'details.*.package_type_id' => 'nullable|exists:package_types,id',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.warehouse_id' => 'nullable|exists:warehouses,id',
            'details.*.warehouse_operation' => 'nullable|string|in:stock_in,stock_out',
            'details.*.truck_id' => 'nullable|exists:trucks,id',
            'details.*.supplier_id' => 'nullable|exists:suppliers,id',
        ]);

        // Auto-calculate missing line item prices and defaults
        foreach ($data['details'] as &$detail) {
            $w = isset($detail['weight']) ? (float) $detail['weight'] : 0;
            $up = isset($detail['unit_price']) ? (float) $detail['unit_price'] : 0;
            $nbr = isset($detail['nbr_box']) ? (float) $detail['nbr_box'] : 0;

            if (empty($detail['total_price']) || (float) $detail['total_price'] == 0) {
                if ($w > 0 && $up > 0) {
                    $detail['total_price'] = round($w * $up, 2);
                } elseif ($nbr > 0 && $up > 0) {
                    $detail['total_price'] = round($nbr * $up, 2);
                }
            }
            if (!isset($detail['weight_invoice']) || $detail['weight_invoice'] === null || $detail['weight_invoice'] === '') {
                $detail['weight_invoice'] = $w > 0 ? $w : null;
            }
        }
        unset($detail);

        // Capture old state for audit trail
        $oldData = $charge->toArray();

        $charge = $this->withoutObserverBroadcast(['Charge', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($data, $charge) {
            return DB::transaction(function () use ($data, $charge) {
                // Reverse existing warehouse operations
                $this->reverseWarehouseOperations($charge);

                // Delete old detail charges
                $charge->detailCharges()->delete();

                // Recalculate totals
                $totalPrice = collect($data['details'])->sum('total_price') ?? 0;
                $totalWeight = collect($data['details'])->sum('weight') ?? 0;
                $totalWeightInvoice = collect($data['details'])->sum(function ($d) {
                    return isset($d['weight_invoice']) && $d['weight_invoice'] !== null ? (float) $d['weight_invoice'] : (float) ($d['weight'] ?? 0);
                }) ?? 0;

                $charge->update([
                    'date' => $data['date'],
                    'total_price' => $totalPrice,
                    'total_weight' => $totalWeight,
                    'total_weight_invoice' => $totalWeightInvoice,
                    'charge_category_id' => $data['charge_category_id'],
                    'reception_tracking_number' => $data['reception_tracking_number'] ?? null,
                    'tracking_onp_numbers' => $data['tracking_onp_numbers'] ?? null,
                    'fishery_id' => $data['fishery_id'] ?? null,
                    'ship_id' => $data['ship_id'] ?? null,
                    'origin_id' => $data['origin_id'] ?? null,
                    'description' => $data['description'] ?? null,
                    'supplier_id' => $data['supplier_id'] ?? null,
                ]);

                $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
                    (float) $totalPrice,
                    'charge',
                    'local',
                    isset($data['tva_rate']) ? (float) $data['tva_rate'] : null
                );
                $charge->forceFill([
                    'tva_rate' => $tax['tva_rate'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                ])->save();

                $charge->trucks()->sync($data['truck_ids'] ?? []);

                foreach ($data['details'] as $detail) {
                    $dc = $charge->detailCharges()->create($detail);
                    $this->processWarehouseOperation($dc, $charge);
                }

                return $charge;
            });
        });

        $charge->load($this->chargeBroadcastRelations($charge));
        $this->broadcastChange('Charge', 'updated', $charge->id, $charge->toArray(), $oldData);
        $this->broadcastChange('WarehouseBalance', 'updated', $charge->id);

        return response()->json(['charge' => $charge]);
    }

    /**
     * Bulk update allowed fields across multiple un-invoiced charges.
     */
    public function bulkUpdate(Request $request)
    {
        $base = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:charges,id',
            'field' => 'nullable|string',
            'fields' => 'nullable|array',
        ]);

        $rawFields = is_array($request->input('fields'))
            ? $request->input('fields')
            : ($request->filled('field') ? [$request->input('field') => $request->input('value')] : []);

        if (empty($rawFields)) {
            return response()->json(['message' => 'No fields provided for bulk update.'], 422);
        }

        $allowedFields = [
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
        ];

        $unknownFields = array_diff(array_keys($rawFields), $allowedFields);
        if (!empty($unknownFields)) {
            return response()->json([
                'message' => 'Unsupported field(s) for bulk update: ' . implode(', ', $unknownFields),
            ], 422);
        }

        $validatedFields = Validator::make($rawFields, [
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
        ])->validate();

        if (array_key_exists('date', $validatedFields)) {
            $targetYear = (int) date('Y', strtotime($validatedFields['date']));
            if (FiscalYearClosing::where('year', $targetYear)->where('is_closed', true)->exists()) {
                return response()->json([
                    'message' => "Fiscal year {$targetYear} is closed. Cannot update charge date.",
                ], 403);
            }
        }

        $ids = array_values(array_unique(array_map('intval', $base['ids'])));
        $charges = Charge::with(['detailCharges'])->whereIn('id', $ids)->get();

        $skippedInvoicedIds = [];
        $updatable = collect();
        foreach ($charges as $charge) {
            if (!empty($charge->invoice_id)) {
                $skippedInvoicedIds[] = (int) $charge->id;
                continue;
            }
            $updatable->push($charge);
        }

        if ($updatable->isEmpty()) {
            return response()->json([
                'message' => 'Selected charges are linked to supplier invoices and cannot be modified.',
                'skipped_invoiced_ids' => $skippedInvoicedIds,
                'updated_count' => 0,
            ], 422);
        }

        $oldDataById = [];
        $taxService = app(MoroccanTaxService::class);
        $supplierNameOverride = array_key_exists('supplier_id', $validatedFields)
            ? ($validatedFields['supplier_id'] ? (Supplier::find($validatedFields['supplier_id'])?->name ?: null) : null)
            : null;
        $originNameOverride = array_key_exists('origin_id', $validatedFields)
            ? ($validatedFields['origin_id'] ? (Origin::find($validatedFields['origin_id'])?->name ?: null) : null)
            : null;
        $fisheryNameOverride = array_key_exists('fishery_id', $validatedFields)
            ? ($validatedFields['fishery_id'] ? (Fishery::find($validatedFields['fishery_id'])?->name ?: null) : null)
            : null;

        $this->withoutObserverBroadcast(['Charge', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use (
            $updatable,
            $validatedFields,
            &$oldDataById,
            $taxService,
            $supplierNameOverride,
            $originNameOverride,
            $fisheryNameOverride
        ) {
            DB::transaction(function () use (
                $updatable,
                $validatedFields,
                &$oldDataById,
                $taxService,
                $supplierNameOverride,
                $originNameOverride,
                $fisheryNameOverride
            ) {
                $scalarUpdates = array_diff_key($validatedFields, array_flip(['truck_ids', 'tva_rate']));

                foreach ($updatable as $charge) {
                    $oldDataById[$charge->id] = $charge->toArray();

                    if (!empty($scalarUpdates)) {
                        $charge->fill($scalarUpdates);
                    }

                    if (array_key_exists('tva_rate', $validatedFields)) {
                        $tax = $taxService->calculateTaxForAmount(
                            (float) $charge->total_price,
                            'charge',
                            'local',
                            $validatedFields['tva_rate'] !== null ? (float) $validatedFields['tva_rate'] : null
                        );
                        $charge->forceFill([
                            'tva_rate' => $tax['tva_rate'],
                            'tva_amount' => $tax['tva_amount'],
                            'total_ttc' => $tax['total_ttc'],
                        ]);
                    }

                    $charge->save();

                    if (array_key_exists('truck_ids', $validatedFields)) {
                        $charge->trucks()->sync($validatedFields['truck_ids'] ?? []);
                    }

                    $detailIds = $charge->detailCharges->pluck('id')->all();
                    if (!empty($detailIds)) {
                        $balanceUpdates = [];
                        if (array_key_exists('date', $validatedFields)) {
                            $balanceUpdates['date'] = $validatedFields['date'];
                            WarehouseBalanceOperation::where('source_type', 'DetailCharge')
                                ->whereIn('source_id', $detailIds)
                                ->update(['date' => $validatedFields['date']]);
                        }
                        if (array_key_exists('supplier_id', $validatedFields)) {
                            $balanceUpdates['supplier_name'] = $supplierNameOverride;
                        }
                        if (array_key_exists('origin_id', $validatedFields)) {
                            $balanceUpdates['origin_name'] = $originNameOverride;
                        }
                        if (array_key_exists('fishery_id', $validatedFields)) {
                            $balanceUpdates['fishery_name'] = $fisheryNameOverride;
                        }
                        if (array_key_exists('reception_tracking_number', $validatedFields)) {
                            $tn = $validatedFields['reception_tracking_number'];
                            $balanceUpdates['reception_tracking_number'] = is_array($tn) ? ($tn[0] ?? null) : null;
                        }
                        if (!empty($balanceUpdates)) {
                            WarehouseBalance::where('source_type', 'DetailCharge')
                                ->whereIn('source_id', $detailIds)
                                ->update($balanceUpdates);
                        }
                    }
                }
            });
        });

        foreach ($updatable as $charge) {
            $charge->load($this->chargeBroadcastRelations($charge));
            $this->broadcastChange('Charge', 'updated', $charge->id, $charge->toArray(), $oldDataById[$charge->id] ?? []);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json([
            'updated_count' => $updatable->count(),
            'skipped_invoiced_ids' => $skippedInvoicedIds,
            'charges' => $updatable->values(),
        ]);
    }

    public function destroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids))
            return response()->json(['message' => 'No IDs provided'], 400);

        // Filter out charges that are linked to invoices
        $invoicedCount = Charge::whereIn('id', $ids)->whereNotNull('invoice_id')->count();
        if ($invoicedCount > 0) {
            return response()->json([
                'message' => 'Some charges are linked to supplier invoices and cannot be deleted.',
                'invoiced_count' => $invoicedCount,
            ], 403);
        }

        $this->withoutObserverBroadcast(['Charge', 'WarehouseBalance', 'WarehouseBalanceOperation'], function () use ($ids) {
            DB::transaction(function () use ($ids) {
                $charges = Charge::whereIn('id', $ids)->get();
                foreach ($charges as $charge) {
                    $this->reverseWarehouseOperations($charge);
                    $charge->delete();
                }
            });
        });

        foreach ($ids as $id) {
            $this->broadcastChange('Charge', 'deleted', (int) $id);
        }
        $this->broadcastChange('WarehouseBalance', 'updated', 0);

        return response()->json(['message' => 'Deleted', 'count' => count($ids)]);
    }

    private function chargeBroadcastRelations(Charge $charge): array
    {
        $relations = [
            'chargeCategory',
            'supplier',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'production.qualityControls',
            'supplierInvoice',
            'detailCharges.detailChargeCategory',
            'detailCharges.stockable',
            'detailCharges.warehouse',
            'detailCharges.packageType',
        ];
        if (method_exists($charge, 'qualityControl')) {
            $relations[] = 'qualityControl';
        }
        return $relations;
    }

    public function get_charges(Request $request)
    {
        $query = Charge::with([
            'chargeCategory',
            'supplier',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'production',
            'supplierInvoice',
            'detailCharges.detailChargeCategory',
            'detailCharges.stockable',
            'detailCharges.warehouse',
            'detailCharges.packageType',
        ]);

        if ($request->has('date_start') && $request->has('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        } elseif ($request->has('per_page') || $request->has('page')) {
            $perPage = (int) $request->input('per_page', 50);
            return response()->json(['charges' => $query->orderBy('date', 'desc')->paginate($perPage)->items()]);
        } elseif (!$request->has('all')) {
            $query->where('date', '>=', now()->startOfYear()->toDateString());
        }

        $charges = $query->orderBy('date', 'desc')->get();
        return response()->json(['charges' => $charges]);
    }

    /**
     * Get charges with is_production=true that have NO production linked yet.
     * Used by the Charge-Production Management page.
     */
    public function get_production_charges(Request $request)
    {
        $charges = Charge::with([
            'chargeCategory',
            'supplier',
            'trucks',
            'fishery',
            'ship',
            'origin',
            'detailCharges.detailChargeCategory',
            'detailCharges.stockable',
            'detailCharges.warehouse',
            'detailCharges.packageType',
        ])
            ->whereHas('chargeCategory', function ($q) {
                $q->where('is_production', true);
            })
            ->whereDoesntHave('production')
            ->orderBy('date', 'desc')
            ->get();

        return response()->json(['charges' => $charges]);
    }

    public function checkTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
            'charge_category_id' => 'required|exists:charge_categories,id',
        ]);

        $exists = Charge::where('charge_category_id', $data['charge_category_id'])
            ->whereJsonContains('reception_tracking_number', $data['tracking_number'])
            ->first();

        if ($exists) {
            $supplierName = $exists->supplier?->name ?? '—';
            return response()->json([
                'exists' => true,
                'charge' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'provider' => $supplierName,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    public function checkOnpTrackingNumberUniqueness(Request $request)
    {
        $data = $request->validate([
            'tracking_number' => 'required|string',
            'charge_category_id' => 'required|exists:charge_categories,id',
        ]);

        $exists = Charge::where('charge_category_id', $data['charge_category_id'])
            ->whereJsonContains('tracking_onp_numbers', $data['tracking_number'])
            ->first();

        if ($exists) {
            $supplierName = $exists->supplier?->name ?? '—';
            return response()->json([
                'exists' => true,
                'charge' => [
                    'date' => $exists->date->format('Y-m-d'),
                    'provider' => $supplierName,
                    'weight' => $exists->total_weight,
                    'price' => $exists->total_price,
                ]
            ]);
        }

        return response()->json(['exists' => false]);
    }

    /**
     * Process warehouse balance for a detail charge.
     *
     * stock_in  → creates a WarehouseBalance row
     * stock_out → finds matching balance by tracking number and creates a WarehouseBalanceOperation
     */
    private function processWarehouseOperation(DetailCharge $dc, Charge $charge): void
    {
        if (!$dc->warehouse_id || !$dc->warehouse_operation || !$dc->stockable_type || !$dc->stockable_id) {
            return;
        }

        $weight = $dc->weight ?? 0;
        $totalPrice = $dc->total_price ?? 0;
        $packages = $dc->nbr_box ?? 0;
        $supplierName = $charge->supplier?->name ?? '';
        $trackingNumber = $charge->reception_tracking_number[0] ?? null;

        if ($dc->warehouse_operation === 'stock_in') {
            $unitPrice = $dc->unit_price ?? 0;
            if (str_contains($dc->stockable_type ?? '', 'FishType')) {
                $wap = \App\Models\FishTypeWap::getWapForFishType($dc->stockable_id, $dc->warehouse_id, $charge->date);
                if ($wap !== null) {
                    $unitPrice = $wap;
                    $totalPrice = round($wap * (float)$weight, 2);
                }
            }

            // Create a new warehouse balance entry
            WarehouseBalance::create([
                'warehouse_id' => $dc->warehouse_id,
                'stockable_type' => $dc->stockable_type,
                'stockable_id' => $dc->stockable_id,
                'reception_tracking_number' => $trackingNumber,
                'warehouse_operation' => 'stock_in',
                'date' => $charge->date,
                'total_weight' => $weight,
                'remaining_weight' => $weight,
                'total_price' => $totalPrice,
                'unit_price' => $unitPrice,
                'package_count' => $packages,
                'package_type_id' => $dc->package_type_id,
                'supplier_name' => $supplierName ?: null,
                'origin_name' => $charge->origin?->name,
                'fishery_name' => $charge->fishery?->name,
                'source_type' => 'DetailCharge',
                'source_id' => $dc->id,
                'is_finished' => false,
            ]);
        } else {
            // stock_out: find matching balance and create operation
            $balance = WarehouseBalance::where('warehouse_id', $dc->warehouse_id)
                ->where('stockable_type', $dc->stockable_type)
                ->where('stockable_id', $dc->stockable_id)
                ->where('warehouse_operation', 'stock_in')
                ->where('is_finished', false)
                ->when($trackingNumber, fn($q) => $q->where('reception_tracking_number', $trackingNumber))
                ->orderBy('date', 'asc')
                ->first();

            if ($balance) {
                WarehouseBalanceOperation::create([
                    'warehouse_balance_id' => $balance->id,
                    'date' => $charge->date,
                    'weight' => $weight,
                    'unit_price' => $dc->unit_price ?? 0,
                    'total_price' => $totalPrice,
                    'package_count' => $packages,
                    'source_type' => 'DetailCharge',
                    'source_id' => $dc->id,
                    'client_name' => null,
                ]);
                $balance->recalculateRemaining();
            }
        }
    }

    /**
     * Reverse all warehouse operations for a charge's detail charges.
     */
    private function reverseWarehouseOperations(Charge $charge): void
    {
        foreach ($charge->detailCharges as $dc) {
            if (!$dc->warehouse_id || !$dc->stockable_type || !$dc->stockable_id)
                continue;

            if ($dc->warehouse_operation === 'stock_in') {
                // Delete the balance record (cascade deletes operations)
                WarehouseBalance::where('source_type', 'DetailCharge')
                    ->where('source_id', $dc->id)
                    ->delete();
            } else {
                // Delete the operation and recalculate parent balance
                $ops = WarehouseBalanceOperation::where('source_type', 'DetailCharge')
                    ->where('source_id', $dc->id)
                    ->get();

                foreach ($ops as $op) {
                    $balance = $op->warehouseBalance;
                    $op->delete();
                    if ($balance) {
                        $balance->recalculateRemaining();
                    }
                }
            }
        }
    }
}
