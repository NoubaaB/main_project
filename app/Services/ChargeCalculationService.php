<?php

namespace App\Services;

use App\Models\Charge;
use App\Models\DetailCharge;
use App\Models\FishTypeWap;
use App\Models\WarehouseBalance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ChargeCalculationService
{
    /**
     * Recalculate totals (total_weight, total_weight_invoice, total_price), TVA fields,
     * and linked WarehouseBalance prices for all charges or a specific subset.
     *
     * @param array $options [
     *   'charge_ids' => int[]|null,
     *   'dry_run'    => bool,
     *   'fix_details'=> bool (whether to sync unit_price/total_price on details first),
     * ]
     * @return array Summary of the recalculation process
     */
    public function recalculate(array $options = []): array
    {
        $start = microtime(true);
        $dryRun = !empty($options['dry_run']);
        $chargeIds = !empty($options['charge_ids']) ? array_values(array_filter(array_map('intval', (array) $options['charge_ids']))) : null;
        $fixDetails = $options['fix_details'] ?? true;

        $hasWeightInvoiceCol = Schema::hasColumn('charges', 'total_weight_invoice');
        $hasTvaCols = Schema::hasColumn('charges', 'tva_amount') && Schema::hasColumn('charges', 'total_ttc');

        $detailsFixed = [
            'total_price_fixed' => 0,
            'unit_price_fixed'  => 0,
        ];
        $detailTouchedChargeIds = [];

        // Step 1: Ensure detail charges arithmetic integrity
        if ($fixDetails && !$dryRun) {
            $resTotal = $this->fixDetailTotalPrices($chargeIds);
            $resUnit  = $this->fixDetailUnitPrices($chargeIds);
            $detailsFixed['total_price_fixed'] = $resTotal['count'];
            $detailsFixed['unit_price_fixed']  = $resUnit['count'];
            $detailTouchedChargeIds = array_values(array_unique(array_merge(
                $resTotal['charge_ids'],
                $resUnit['charge_ids']
            )));
        }

        // Step 2: Query charges that have detail charges and check total discrepancies
        $selectCols = [
            'c.id',
            'c.date',
            'c.total_weight as old_weight',
            'c.total_price as old_price',
            DB::raw('ROUND(COALESCE(SUM(d.weight), 0), 2) as calculated_weight'),
            DB::raw('ROUND(COALESCE(SUM(COALESCE(d.weight_invoice, d.weight, 0)), 0), 2) as calculated_weight_invoice'),
            DB::raw('ROUND(COALESCE(SUM(d.total_price), 0), 2) as calculated_price'),
            DB::raw('COUNT(d.id) as detail_count'),
        ];
        $groupByCols = ['c.id', 'c.date', 'c.total_weight', 'c.total_price'];
        $havingParts = [
            'ABS(c.total_weight - calculated_weight) > 0.009',
            'ABS(c.total_price - calculated_price) > 0.009',
        ];

        if ($hasWeightInvoiceCol) {
            $selectCols[] = 'c.total_weight_invoice as old_weight_invoice';
            $groupByCols[] = 'c.total_weight_invoice';
            $havingParts[] = 'ABS(COALESCE(c.total_weight_invoice, 0) - calculated_weight_invoice) > 0.009';
        } else {
            $selectCols[] = DB::raw('0 as old_weight_invoice');
        }

        $query = DB::table('charges as c')
            ->join('detail_charges as d', function ($join) {
                $join->on('d.charge_id', '=', 'c.id')
                    ->whereNull('d.deleted_at');
            })
            ->whereNull('c.deleted_at')
            ->select($selectCols)
            ->groupBy($groupByCols)
            ->havingRaw('(' . implode(' OR ', $havingParts) . ')');

        if (!empty($chargeIds)) {
            $query->whereIn('c.id', $chargeIds);
        }

        $discrepancies = $query->get();
        $discrepantCount = $discrepancies->count();

        // Calculate differences
        $totalOldWeight = 0.0;
        $totalNewWeight = 0.0;
        $totalOldPrice  = 0.0;
        $totalNewPrice  = 0.0;
        $affectedIds    = [];
        $sampleChanges  = [];

        foreach ($discrepancies as $row) {
            $affectedIds[] = (int) $row->id;
            $oldW = (float) $row->old_weight;
            $newW = (float) $row->calculated_weight;
            $oldP = (float) $row->old_price;
            $newP = (float) $row->calculated_price;

            $totalOldWeight += $oldW;
            $totalNewWeight += $newW;
            $totalOldPrice  += $oldP;
            $totalNewPrice  += $newP;

            if (count($sampleChanges) < 15) {
                $sampleChanges[] = [
                    'id'             => (int) $row->id,
                    'date'           => $row->date,
                    'detail_count'   => (int) $row->detail_count,
                    'old_weight'     => $oldW,
                    'new_weight'     => $newW,
                    'diff_weight'    => round($newW - $oldW, 2),
                    'old_price'      => $oldP,
                    'new_price'      => $newP,
                    'diff_price'     => round($newP - $oldP, 2),
                ];
            }
        }

        // Also detect charges with null/stale TVA in scope when TVA columns exist
        $tvaOutOfSyncIds = [];
        if ($hasTvaCols) {
            $tvaQuery = DB::table('charges')
                ->whereNull('deleted_at')
                ->where(function ($q) {
                    $q->whereNull('tva_amount')
                      ->orWhereNull('total_ttc')
                      ->orWhereRaw('ABS(COALESCE(total_ttc, 0) - (COALESCE(total_price, 0) + COALESCE(tva_amount, 0))) > 0.01')
                      ->orWhereRaw('ABS(COALESCE(tva_amount, 0) - ROUND(COALESCE(total_price, 0) * COALESCE(tva_rate, 0) / 100, 2)) > 0.01');
                });
            if (!empty($chargeIds)) {
                $tvaQuery->whereIn('id', $chargeIds);
            }
            $tvaOutOfSyncIds = $tvaQuery->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $syncChargeIds = array_values(array_unique(array_merge(
            $affectedIds,
            $detailTouchedChargeIds,
            $tvaOutOfSyncIds
        )));

        $updatedCount = 0;
        $tvaSyncedCount = 0;
        $balancesSyncedCount = 0;

        // Step 3: Perform updates if not a dry-run
        if (!$dryRun && !empty($syncChargeIds)) {
            $syncMetrics = DB::transaction(function () use ($syncChargeIds, $affectedIds) {
                $affectedSet = array_flip($affectedIds);
                $totalsUpdated = 0;
                $tvaUpdated = 0;

                foreach (array_chunk($syncChargeIds, 200) as $chunkIds) {
                    $charges = Charge::whereIn('id', $chunkIds)->get();
                    foreach ($charges as $charge) {
                        $beforeTva = (float) ($charge->tva_amount ?? -1);
                        $beforeTtc = (float) ($charge->total_ttc ?? -1);
                        $beforeRate = (float) ($charge->tva_rate ?? -1);

                        $changed = $charge->recalculateTotals();
                        if ($changed && isset($affectedSet[(int) $charge->id])) {
                            $totalsUpdated++;
                        }
                        if (
                            abs($beforeTva - (float) ($charge->tva_amount ?? 0)) > 0.009
                            || abs($beforeTtc - (float) ($charge->total_ttc ?? 0)) > 0.009
                            || abs($beforeRate - (float) ($charge->tva_rate ?? 0)) > 0.009
                        ) {
                            $tvaUpdated++;
                        }
                    }
                }

                $balancesSynced = $this->syncWarehouseBalancesForCharges($syncChargeIds);

                return [
                    'totals_updated'  => $totalsUpdated,
                    'tva_updated'     => $tvaUpdated,
                    'balances_synced' => $balancesSynced,
                ];
            });

            $updatedCount = $syncMetrics['totals_updated'];
            $tvaSyncedCount = $syncMetrics['tva_updated'];
            $balancesSyncedCount = $syncMetrics['balances_synced'];

            Log::info("[ChargeCalculationService] Recalculated {$updatedCount} charges (TVA synced: {$tvaSyncedCount}, WarehouseBalances synced: {$balancesSyncedCount}). Weight diff: " . ($totalNewWeight - $totalOldWeight) . " Kg, Price diff: " . ($totalNewPrice - $totalOldPrice) . " MAD.");
        } elseif (!$dryRun && !empty($chargeIds)) {
            // Even if no charge header discrepancy was detected, ensure linked WarehouseBalances match details/WAP
            $balancesSyncedCount = $this->syncWarehouseBalancesForCharges($chargeIds);
        }

        // Global metrics
        $globalTotals = DB::table('charges')
            ->whereNull('deleted_at')
            ->selectRaw('COUNT(*) as total_charges, ROUND(SUM(total_weight), 2) as global_weight, ROUND(SUM(total_price), 2) as global_price')
            ->first();

        $duration = round(microtime(true) - $start, 3);

        return [
            'success'               => true,
            'dry_run'               => $dryRun,
            'duration_seconds'      => $duration,
            'total_charges_in_db'   => (int) ($globalTotals->total_charges ?? 0),
            'global_total_weight'   => (float) ($globalTotals->global_weight ?? 0.0),
            'global_total_price'    => (float) ($globalTotals->global_price ?? 0.0),
            'discrepant_count'      => $discrepantCount,
            'updated_count'         => $dryRun ? 0 : $updatedCount,
            'tva_synced_count'      => $dryRun ? 0 : $tvaSyncedCount,
            'balances_synced_count' => $dryRun ? 0 : $balancesSyncedCount,
            'affected_charge_ids'   => $affectedIds,
            'total_old_weight'      => round($totalOldWeight, 2),
            'total_new_weight'      => round($totalNewWeight, 2),
            'diff_weight'           => round($totalNewWeight - $totalOldWeight, 2),
            'total_old_price'       => round($totalOldPrice, 2),
            'total_new_price'       => round($totalNewPrice, 2),
            'diff_price'            => round($totalNewPrice - $totalOldPrice, 2),
            'details_fixed'         => $detailsFixed,
            'sample_changes'        => $sampleChanges,
        ];
    }

    /**
     * Recalculate a single charge by ID or model instance, including TVA and linked WarehouseBalances.
     */
    public function recalculateSingle(int|Charge $charge): array
    {
        $chargeModel = is_numeric($charge) ? Charge::with('detailCharges')->find($charge) : $charge;
        if (!$chargeModel) {
            return ['success' => false, 'message' => 'Charge not found'];
        }

        $this->fixDetailTotalPrices([$chargeModel->id]);
        $this->fixDetailUnitPrices([$chargeModel->id]);

        $activeDetails = $chargeModel->detailCharges()->whereNull('deleted_at')->get();
        if ($activeDetails->isEmpty()) {
            return [
                'success' => true,
                'updated' => false,
                'message' => 'Charge has no active detail lines; preserved stored values.',
                'total_weight' => (float) $chargeModel->total_weight,
                'total_price'  => (float) $chargeModel->total_price,
                'tva_rate'     => (float) ($chargeModel->tva_rate ?? 0),
                'tva_amount'   => (float) ($chargeModel->tva_amount ?? 0),
                'total_ttc'    => (float) ($chargeModel->total_ttc ?? $chargeModel->total_price),
                'balances_synced_count' => 0,
            ];
        }

        $hasWeightInvoiceCol = Schema::hasColumn('charges', 'total_weight_invoice');
        $calculatedWeight = round((float) $activeDetails->sum('weight'), 2);
        $calculatedWeightInvoice = round((float) $activeDetails->sum(function ($dc) {
            return $dc->weight_invoice !== null ? (float) $dc->weight_invoice : (float) $dc->weight;
        }), 2);
        $calculatedPrice  = round((float) $activeDetails->sum('total_price'), 2);

        $oldWeight = (float) $chargeModel->total_weight;
        $oldWeightInvoice = $hasWeightInvoiceCol ? (float) $chargeModel->total_weight_invoice : 0.0;
        $oldPrice  = (float) $chargeModel->total_price;

        $saved = DB::transaction(function () use ($chargeModel) {
            $changed = $chargeModel->recalculateTotals();
            $balancesSynced = $this->syncWarehouseBalancesForCharges([$chargeModel->id]);
            return ['changed' => $changed, 'balances_synced' => $balancesSynced];
        });

        $chargeModel->refresh();

        return [
            'success'               => true,
            'updated'               => (bool) ($saved['changed'] || $saved['balances_synced'] > 0),
            'charge_id'             => $chargeModel->id,
            'old_weight'            => $oldWeight,
            'new_weight'            => $calculatedWeight,
            'old_weight_invoice'    => $oldWeightInvoice,
            'new_weight_invoice'    => $calculatedWeightInvoice,
            'diff_weight'           => round($calculatedWeight - $oldWeight, 2),
            'old_price'             => $oldPrice,
            'new_price'             => $calculatedPrice,
            'diff_price'            => round($calculatedPrice - $oldPrice, 2),
            'tva_rate'              => (float) ($chargeModel->tva_rate ?? 0),
            'tva_amount'            => (float) ($chargeModel->tva_amount ?? 0),
            'total_ttc'             => (float) ($chargeModel->total_ttc ?? $calculatedPrice),
            'balances_synced_count' => $saved['balances_synced'],
            'detail_count'          => $activeDetails->count(),
        ];
    }

    /**
     * Re-synchronize linked WarehouseBalance stock_in rows when DetailCharge weights/prices change.
     */
    public function syncWarehouseBalancesForCharges(array $chargeIds): int
    {
        $chargeIds = array_values(array_filter(array_map('intval', $chargeIds)));
        if (empty($chargeIds)) {
            return 0;
        }

        $details = DetailCharge::whereIn('charge_id', $chargeIds)
            ->whereNull('deleted_at')
            ->where('warehouse_operation', 'stock_in')
            ->whereNotNull('warehouse_id')
            ->get()
            ->keyBy('id');

        if ($details->isEmpty()) {
            return 0;
        }

        $balances = WarehouseBalance::whereIn('source_type', ['DetailCharge', 'App\\Models\\DetailCharge'])
            ->whereIn('source_id', $details->keys()->all())
            ->where('warehouse_operation', 'stock_in')
            ->get();

        $syncedCount = 0;

        foreach ($balances as $balance) {
            $dc = $details->get((int) $balance->source_id);
            if (!$dc) {
                continue;
            }

            $targetWeight = round((float) ($dc->weight ?? $balance->total_weight ?? 0), 2);
            $targetUnitPrice = round((float) ($dc->unit_price ?? 0), 2);
            $targetTotalPrice = round((float) ($dc->total_price ?? 0), 2);

            if ($targetTotalPrice <= 0 && $targetUnitPrice > 0 && $targetWeight > 0) {
                $targetTotalPrice = round($targetUnitPrice * $targetWeight, 2);
            } elseif ($targetUnitPrice <= 0 && $targetTotalPrice > 0 && $targetWeight > 0) {
                $targetUnitPrice = round($targetTotalPrice / $targetWeight, 2);
            }

            if ($balance->stockable_type && str_contains($balance->stockable_type, 'FishType')) {
                $wap = FishTypeWap::getWapForFishType($balance->stockable_id, $balance->warehouse_id, $balance->date ?? now());
                if ($wap !== null) {
                    $targetUnitPrice = round((float) $wap, 2);
                    $targetTotalPrice = round($targetUnitPrice * $targetWeight, 2);
                }
            }

            $dirty = abs((float) $balance->total_weight - $targetWeight) > 0.009
                || abs((float) $balance->unit_price - $targetUnitPrice) > 0.009
                || abs((float) $balance->total_price - $targetTotalPrice) > 0.009;

            if ($dirty) {
                $balance->total_weight = $targetWeight;
                $balance->unit_price = $targetUnitPrice;
                $balance->total_price = $targetTotalPrice;
                $balance->recalculateRemaining();
                $syncedCount++;
            }
        }

        return $syncedCount;
    }

    /**
     * Fix detail charges where weight and unit_price are set, but total_price is missing or zero.
     *
     * @return array{count: int, charge_ids: int[]}
     */
    protected function fixDetailTotalPrices(?array $chargeIds = null): array
    {
        $queryWeight = DB::table('detail_charges')
            ->whereNull('deleted_at')
            ->where('weight', '>', 0)
            ->where('unit_price', '>', 0)
            ->where(function ($q) {
                $q->whereNull('total_price')->orWhere('total_price', 0);
            });

        if (!empty($chargeIds)) {
            $queryWeight->whereIn('charge_id', $chargeIds);
        }

        $touchedChargeIds = $queryWeight->pluck('charge_id')->map(fn ($id) => (int) $id)->all();
        $c1 = $queryWeight->update([
            'total_price' => DB::raw('ROUND(weight * unit_price, 2)'),
            'updated_at'  => now(),
        ]);

        $queryBox = DB::table('detail_charges')
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('weight')->orWhere('weight', 0);
            })
            ->where('nbr_box', '>', 0)
            ->where('unit_price', '>', 0)
            ->where(function ($q) {
                $q->whereNull('total_price')->orWhere('total_price', 0);
            });

        if (!empty($chargeIds)) {
            $queryBox->whereIn('charge_id', $chargeIds);
        }

        $touchedChargeIds = array_merge($touchedChargeIds, $queryBox->pluck('charge_id')->map(fn ($id) => (int) $id)->all());
        $c2 = $queryBox->update([
            'total_price' => DB::raw('ROUND(nbr_box * unit_price, 2)'),
            'updated_at'  => now(),
        ]);

        // Fix missing weight_invoice
        $queryWi = DB::table('detail_charges')
            ->whereNull('deleted_at')
            ->where('weight', '>', 0)
            ->whereNull('weight_invoice');

        if (!empty($chargeIds)) {
            $queryWi->whereIn('charge_id', $chargeIds);
        }

        $touchedChargeIds = array_merge($touchedChargeIds, $queryWi->pluck('charge_id')->map(fn ($id) => (int) $id)->all());
        $queryWi->update([
            'weight_invoice' => DB::raw('weight'),
            'updated_at'     => now(),
        ]);

        return [
            'count'      => $c1 + $c2,
            'charge_ids' => array_values(array_unique($touchedChargeIds)),
        ];
    }

    /**
     * Fix detail charges where weight and total_price are set, but unit_price is missing or zero.
     *
     * @return array{count: int, charge_ids: int[]}
     */
    protected function fixDetailUnitPrices(?array $chargeIds = null): array
    {
        $query = DB::table('detail_charges')
            ->whereNull('deleted_at')
            ->where('weight', '>', 0)
            ->where('total_price', '>', 0)
            ->where(function ($q) {
                $q->whereNull('unit_price')->orWhere('unit_price', 0);
            });

        if (!empty($chargeIds)) {
            $query->whereIn('charge_id', $chargeIds);
        }

        $touchedChargeIds = $query->pluck('charge_id')->map(fn ($id) => (int) $id)->all();
        $count = $query->update([
            'unit_price' => DB::raw('ROUND(total_price / weight, 2)'),
            'updated_at' => now(),
        ]);

        return [
            'count'      => $count,
            'charge_ids' => array_values(array_unique($touchedChargeIds)),
        ];
    }
}

