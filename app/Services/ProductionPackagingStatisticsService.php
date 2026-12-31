<?php

namespace App\Services;

use App\Models\PackageTypePrice;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ProductionPackagingStatisticsService
{
    public const VALID_GRANULARITIES = ['daily', 'weekly', 'monthly', 'yearly'];
    public const VALID_PARTNER_TYPES = ['all', 'supplier', 'client', 'internal'];
    public const VALID_PRODUCTION_TYPES = ['intern', 'extern', 'standard', 'sous_traitance', 'guano'];
    public const DEFAULT_TOP_LIMIT = 10;
    public const MAX_TOP_LIMIT = 50;
    public const DEFAULT_ROWS_LIMIT = 500;

    /**
     * Normalize incoming filter array into a canonical deterministic shape for caching & execution.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function normalizeFilters(array $raw): array
    {
        $all = !empty($raw['all']) && filter_var($raw['all'], FILTER_VALIDATE_BOOLEAN);

        $dateStart = isset($raw['date_start']) && trim((string) $raw['date_start']) !== ''
            ? substr(trim((string) $raw['date_start']), 0, 10)
            : null;
        $dateEnd = isset($raw['date_end']) && trim((string) $raw['date_end']) !== ''
            ? substr(trim((string) $raw['date_end']), 0, 10)
            : null;

        if ($all) {
            $dateStart = null;
            $dateEnd = null;
        } else {
            if ($dateStart === null && $dateEnd === null) {
                $dateStart = now()->startOfYear()->format('Y-m-d');
                $dateEnd = now()->format('Y-m-d');
            } elseif ($dateStart !== null && $dateEnd === null) {
                $today = now()->format('Y-m-d');
                $dateEnd = $dateStart > $today ? $dateStart : $today;
            } elseif ($dateStart === null && $dateEnd !== null) {
                $dateStart = substr($dateEnd, 0, 4) . '-01-01';
            }
        }

        $granularity = isset($raw['granularity']) ? strtolower(trim((string) $raw['granularity'])) : '';
        if (!in_array($granularity, self::VALID_GRANULARITIES, true)) {
            if ($dateStart !== null && $dateEnd !== null) {
                try {
                    $spanDays = Carbon::parse($dateStart)->diffInDays(Carbon::parse($dateEnd));
                    $granularity = $spanDays > 60 ? 'monthly' : 'daily';
                } catch (\Throwable $e) {
                    $granularity = 'monthly';
                }
            } else {
                $granularity = 'monthly';
            }
        }

        $partnerType = isset($raw['partner_type']) ? strtolower(trim((string) $raw['partner_type'])) : 'all';
        if (!in_array($partnerType, self::VALID_PARTNER_TYPES, true)) {
            $partnerType = 'all';
        }

        $supplierId = isset($raw['supplier_id']) && (int) $raw['supplier_id'] > 0
            ? (int) $raw['supplier_id']
            : null;
        $clientId = isset($raw['client_id']) && (int) $raw['client_id'] > 0
            ? (int) $raw['client_id']
            : null;

        $packageTypeIds = self::normalizeIntList($raw['package_type_ids'] ?? []);
        $warehouseIds = self::normalizeIntList($raw['warehouse_ids'] ?? []);
        $productionCategoryIds = self::normalizeIntList($raw['production_category_ids'] ?? []);

        $productionType = isset($raw['production_type']) && trim((string) $raw['production_type']) !== ''
            ? strtolower(trim((string) $raw['production_type']))
            : null;

        $topLimit = isset($raw['top_limit']) && (int) $raw['top_limit'] > 0
            ? min(self::MAX_TOP_LIMIT, max(1, (int) $raw['top_limit']))
            : self::DEFAULT_TOP_LIMIT;

        $rowsLimit = isset($raw['rows_limit']) && (int) $raw['rows_limit'] > 0
            ? min(1000, max(1, (int) $raw['rows_limit']))
            : self::DEFAULT_ROWS_LIMIT;

        return [
            'all' => $all,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'granularity' => $granularity,
            'partner_type' => $partnerType,
            'supplier_id' => $supplierId,
            'client_id' => $clientId,
            'package_type_ids' => $packageTypeIds,
            'warehouse_ids' => $warehouseIds,
            'production_category_ids' => $productionCategoryIds,
            'production_type' => $productionType,
            'top_limit' => $topLimit,
            'rows_limit' => $rowsLimit,
        ];
    }

    /**
     * Compute full Production Packaging Consumption Statistics payload.
     *
     * 100% SQLite + MySQL portable: single slim SQL join + single unit price map lookup
     * + optional single fallback query for detail_productions third-party custody + PHP aggregation.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function compute(array $filters): array
    {
        $f = self::normalizeFilters($filters);
        $locale = app()->getLocale();
        $valuationService = app(WarehouseValuationService::class);

        $query = DB::table('detail_production_packages as dpp')
            ->join('productions as p', 'p.id', '=', 'dpp.production_id')
            ->leftJoin('package_types as pt', 'pt.id', '=', 'dpp.package_type_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'dpp.warehouse_id')
            ->leftJoin('clients as w_cl', 'w_cl.id', '=', 'w.client_id')
            ->leftJoin('suppliers as w_sup', 'w_sup.id', '=', 'w.supplier_id')
            ->leftJoin('production_categories as pc', 'pc.id', '=', 'p.production_category_id')
            ->leftJoin('suppliers as p_sup', 'p_sup.id', '=', 'p.supplier_id')
            ->leftJoin('clients as p_cl', 'p_cl.id', '=', 'p.client_id')
            ->leftJoin('charges as ch', function ($join) {
                $join->on('ch.id', '=', 'p.charge_id')
                    ->whereNull('ch.deleted_at');
            })
            ->leftJoin('suppliers as ch_sup', 'ch_sup.id', '=', 'ch.supplier_id')
            ->whereNull('dpp.deleted_at')
            ->whereNull('p.deleted_at')
            ->where(function ($q) {
                $q->whereNull('dpp.warehouse_id')
                    ->orWhereNull('w.stock_type')
                    ->orWhere('w.stock_type', '!=', Warehouse::STOCK_TYPE_SPARE_PARTS);
            });

        if ($f['date_start'] !== null) {
            $query->where('p.date', '>=', $f['date_start']);
        }
        if ($f['date_end'] !== null) {
            $query->where('p.date', '<=', $valuationService->dateUpperBound($f['date_end']));
        }
        if (!empty($f['package_type_ids'])) {
            $query->whereIn('dpp.package_type_id', $f['package_type_ids']);
        }
        if (!empty($f['warehouse_ids'])) {
            $query->whereIn('dpp.warehouse_id', $f['warehouse_ids']);
        }
        if (!empty($f['production_category_ids'])) {
            $query->whereIn('p.production_category_id', $f['production_category_ids']);
        }
        if ($f['production_type'] !== null) {
            $query->where('p.production_type', $f['production_type']);
        }

        $rawRows = $query
            ->orderBy('p.date', 'desc')
            ->orderBy('dpp.id', 'desc')
            ->get([
                'dpp.id',
                'dpp.production_id',
                'dpp.package_type_id',
                'dpp.nbr_box',
                'dpp.multiplier',
                'dpp.consumed_quantity',
                'dpp.warehouse_id',
                'dpp.notes',
                'p.date as prod_date',
                'p.production_tracking_number',
                'p.production_category_id',
                'p.production_type',
                'p.supplier_id as prod_supplier_id',
                'p.client_id as prod_client_id',
                'p.charge_id as prod_charge_id',
                'p_sup.name as prod_supplier_name',
                'p_cl.name as prod_client_name',
                'ch.supplier_id as charge_supplier_id',
                'ch_sup.name as charge_supplier_name',
                'pc.name as category_name',
                'pc.name_fr as category_name_fr',
                'pc.name_en as category_name_en',
                'pc.name_es as category_name_es',
                'pt.name_fr as pkg_name_fr',
                'pt.name_en as pkg_name_en',
                'pt.name_es as pkg_name_es',
                'pt.name_in_invoice as pkg_name_in_invoice',
                'pt.type_emballage as pkg_type_emballage',
                'pt.size as pkg_size',
                'w.name as warehouse_name',
                'w.stock_type as warehouse_stock_type',
                'w.client_id as warehouse_client_id',
                'w.supplier_id as warehouse_supplier_id',
                'w_cl.name as warehouse_client_name',
                'w_sup.name as warehouse_supplier_name',
            ]);

        // Pass 1: collect package_type_ids for batch pricing & detect productions needing Step 6 fallback
        $pkgTypeIdsMap = [];
        $step6CandidateProductionIds = [];
        $directPartners = [];

        foreach ($rawRows as $idx => $row) {
            $pkgTypeId = (int) ($row->package_type_id ?? 0);
            if ($pkgTypeId > 0) {
                $pkgTypeIdsMap[$pkgTypeId] = true;
            }

            $resolved = $this->resolveDirectPartner($row);
            if ($resolved !== null) {
                $directPartners[$idx] = $resolved;
            } else {
                $step6CandidateProductionIds[(int) $row->production_id] = true;
            }
        }

        // Single batch unit-price preload (zero N+1)
        $pkgUnitPrices = !empty($pkgTypeIdsMap)
            ? SecondaryPackagingService::loadPackagingUnitPricesMap(array_keys($pkgTypeIdsMap))
            : [];
        $priceRules = PackageTypePrice::getAllRulesCached();

        // Optional single batch fallback query for Step 6 (detail_productions third-party custody)
        $detailWarehousePartners = !empty($step6CandidateProductionIds)
            ? $this->loadDetailWarehousePartnersMap(array_keys($step6CandidateProductionIds))
            : [];

        // Aggregation accumulators
        $totalConsumed = 0.0;
        $totalBoxes = 0.0;
        $totalCost = 0.0;
        $packageRowsCount = 0;
        $distinctProductionIds = [];

        $periodTotals = [];          // period => [consumed_quantity, nbr_box, total_cost, production_ids => []]
        $partnerAgg = [];            // partner_key => [...]
        $partnerPeriodAgg = [];      // partner_key => [period => [consumed_quantity, total_cost]]
        $partnerPkgAgg = [];         // partner_key => [pkg_id => [...]]
        $pkgAgg = [];                // pkg_id => [...]
        $pkgPeriodAgg = [];          // pkg_id => [period => [consumed_quantity, total_cost]]
        $pkgPartnerAgg = [];         // pkg_id => [partner_key => [partner_name, partner_type, consumed_quantity, total_cost]]
        $warehouseAgg = [];          // wh_key => [...]

        $ledgerRows = [];
        $rowsTotalCount = 0;
        $dateBucketCache = [];

        foreach ($rawRows as $idx => $row) {
            $pkgTypeId = (int) ($row->package_type_id ?? 0);
            if ($pkgTypeId <= 0) {
                continue;
            }

            $nbrBox = round(max(0.0, (float) ($row->nbr_box ?? 0)), 2);
            $multiplier = (float) ($row->multiplier ?? 1);
            if ($multiplier <= 0) {
                $multiplier = 1.0;
            }
            $consumedQty = (float) ($row->consumed_quantity ?? 0);
            if ($consumedQty <= 0 && $nbrBox > 0) {
                $consumedQty = round($nbrBox * $multiplier, 2);
            } else {
                $consumedQty = round(max(0.0, $consumedQty), 2);
            }
            if ($consumedQty <= 0) {
                continue;
            }

            // Deterministic 7-step Primary Partner Resolution
            $prodId = (int) $row->production_id;
            $partner = $directPartners[$idx]
                ?? $detailWarehousePartners[$prodId]
                ?? [
                    'partner_key' => 'internal:0',
                    'partner_type' => 'internal',
                    'partner_id' => null,
                    'partner_name' => 'Internal',
                    'partner_source' => 'internal',
                ];

            // Apply partner filters AFTER full 7-step partner resolution so charge/warehouse-attributed rows match
            if (!$this->matchesPartnerFilters($partner, $f)) {
                continue;
            }

            $ymd = substr((string) ($row->prod_date ?? ''), 0, 10);
            if ($ymd === '') {
                $ymd = '1970-01-01';
            }

            $warehouseId = !empty($row->warehouse_id) ? (int) $row->warehouse_id : null;
            $unitPrice = SecondaryPackagingService::resolvePackagingUnitPrice(
                $pkgTypeId,
                $warehouseId,
                $pkgUnitPrices,
                $ymd,
                $priceRules
            );
            $rowTotalCost = round($consumedQty * $unitPrice, 2);
            if (!isset($dateBucketCache[$ymd])) {
                $dateBucketCache[$ymd] = $this->resolvePeriodKey($ymd, $f['granularity']);
            }
            $period = $dateBucketCache[$ymd];

            $pkgName = $this->resolvePackageLocalizedName($row, $locale, $pkgTypeId);
            $catName = $this->resolveCategoryLocalizedName($row, $locale);

            // Global summary accumulators
            $totalConsumed = round($totalConsumed + $consumedQty, 2);
            $totalBoxes = round($totalBoxes + $nbrBox, 2);
            $totalCost = round($totalCost + $rowTotalCost, 2);
            $packageRowsCount++;
            $distinctProductionIds[$prodId] = true;

            // Period totals accumulator
            if (!isset($periodTotals[$period])) {
                $periodTotals[$period] = [
                    'period' => $period,
                    'consumed_quantity' => 0.0,
                    'nbr_box' => 0.0,
                    'total_cost' => 0.0,
                    'production_ids' => [],
                ];
            }
            $periodTotals[$period]['consumed_quantity'] = round($periodTotals[$period]['consumed_quantity'] + $consumedQty, 2);
            $periodTotals[$period]['nbr_box'] = round($periodTotals[$period]['nbr_box'] + $nbrBox, 2);
            $periodTotals[$period]['total_cost'] = round($periodTotals[$period]['total_cost'] + $rowTotalCost, 2);
            $periodTotals[$period]['production_ids'][$prodId] = true;

            // Partner accumulator
            $pKey = $partner['partner_key'];
            if (!isset($partnerAgg[$pKey])) {
                $partnerAgg[$pKey] = [
                    'partner_key' => $pKey,
                    'partner_type' => $partner['partner_type'],
                    'partner_id' => $partner['partner_id'],
                    'partner_name' => $partner['partner_name'],
                    'production_ids' => [],
                    'package_rows_count' => 0,
                    'total_boxes' => 0.0,
                    'total_consumed_quantity' => 0.0,
                    'total_cost' => 0.0,
                    'first_date' => $ymd,
                    'last_date' => $ymd,
                ];
            }
            $partnerAgg[$pKey]['production_ids'][$prodId] = true;
            $partnerAgg[$pKey]['package_rows_count']++;
            $partnerAgg[$pKey]['total_boxes'] = round($partnerAgg[$pKey]['total_boxes'] + $nbrBox, 2);
            $partnerAgg[$pKey]['total_consumed_quantity'] = round($partnerAgg[$pKey]['total_consumed_quantity'] + $consumedQty, 2);
            $partnerAgg[$pKey]['total_cost'] = round($partnerAgg[$pKey]['total_cost'] + $rowTotalCost, 2);
            if ($ymd < $partnerAgg[$pKey]['first_date']) {
                $partnerAgg[$pKey]['first_date'] = $ymd;
            }
            if ($ymd > $partnerAgg[$pKey]['last_date']) {
                $partnerAgg[$pKey]['last_date'] = $ymd;
            }

            if (!isset($partnerPeriodAgg[$pKey][$period])) {
                $partnerPeriodAgg[$pKey][$period] = ['consumed_quantity' => 0.0, 'total_cost' => 0.0];
            }
            $partnerPeriodAgg[$pKey][$period]['consumed_quantity'] = round($partnerPeriodAgg[$pKey][$period]['consumed_quantity'] + $consumedQty, 2);
            $partnerPeriodAgg[$pKey][$period]['total_cost'] = round($partnerPeriodAgg[$pKey][$period]['total_cost'] + $rowTotalCost, 2);

            if (!isset($partnerPkgAgg[$pKey][$pkgTypeId])) {
                $partnerPkgAgg[$pKey][$pkgTypeId] = [
                    'package_type_id' => $pkgTypeId,
                    'name' => $pkgName,
                    'name_fr' => $row->pkg_name_fr,
                    'name_en' => $row->pkg_name_en,
                    'name_es' => $row->pkg_name_es,
                    'type_emballage' => $row->pkg_type_emballage,
                    'consumed_quantity' => 0.0,
                    'total_cost' => 0.0,
                ];
            }
            $partnerPkgAgg[$pKey][$pkgTypeId]['consumed_quantity'] = round($partnerPkgAgg[$pKey][$pkgTypeId]['consumed_quantity'] + $consumedQty, 2);
            $partnerPkgAgg[$pKey][$pkgTypeId]['total_cost'] = round($partnerPkgAgg[$pKey][$pkgTypeId]['total_cost'] + $rowTotalCost, 2);

            // Package type accumulator
            if (!isset($pkgAgg[$pkgTypeId])) {
                $pkgAgg[$pkgTypeId] = [
                    'package_type_id' => $pkgTypeId,
                    'name' => $pkgName,
                    'name_fr' => $row->pkg_name_fr,
                    'name_en' => $row->pkg_name_en,
                    'name_es' => $row->pkg_name_es,
                    'type_emballage' => $row->pkg_type_emballage,
                    'size' => $row->pkg_size !== null ? (float) $row->pkg_size : null,
                    'production_ids' => [],
                    'total_boxes' => 0.0,
                    'total_consumed_quantity' => 0.0,
                    'total_cost' => 0.0,
                ];
            }
            $pkgAgg[$pkgTypeId]['production_ids'][$prodId] = true;
            $pkgAgg[$pkgTypeId]['total_boxes'] = round($pkgAgg[$pkgTypeId]['total_boxes'] + $nbrBox, 2);
            $pkgAgg[$pkgTypeId]['total_consumed_quantity'] = round($pkgAgg[$pkgTypeId]['total_consumed_quantity'] + $consumedQty, 2);
            $pkgAgg[$pkgTypeId]['total_cost'] = round($pkgAgg[$pkgTypeId]['total_cost'] + $rowTotalCost, 2);

            if (!isset($pkgPeriodAgg[$pkgTypeId][$period])) {
                $pkgPeriodAgg[$pkgTypeId][$period] = ['consumed_quantity' => 0.0, 'total_cost' => 0.0];
            }
            $pkgPeriodAgg[$pkgTypeId][$period]['consumed_quantity'] = round($pkgPeriodAgg[$pkgTypeId][$period]['consumed_quantity'] + $consumedQty, 2);
            $pkgPeriodAgg[$pkgTypeId][$period]['total_cost'] = round($pkgPeriodAgg[$pkgTypeId][$period]['total_cost'] + $rowTotalCost, 2);

            if (!isset($pkgPartnerAgg[$pkgTypeId][$pKey])) {
                $pkgPartnerAgg[$pkgTypeId][$pKey] = [
                    'partner_key' => $pKey,
                    'partner_type' => $partner['partner_type'],
                    'partner_name' => $partner['partner_name'],
                    'consumed_quantity' => 0.0,
                    'total_cost' => 0.0,
                ];
            }
            $pkgPartnerAgg[$pkgTypeId][$pKey]['consumed_quantity'] = round($pkgPartnerAgg[$pkgTypeId][$pKey]['consumed_quantity'] + $consumedQty, 2);
            $pkgPartnerAgg[$pkgTypeId][$pKey]['total_cost'] = round($pkgPartnerAgg[$pkgTypeId][$pKey]['total_cost'] + $rowTotalCost, 2);

            // Warehouse accumulator
            $whKey = $warehouseId !== null ? (string) $warehouseId : 'unassigned';
            if (!isset($warehouseAgg[$whKey])) {
                $warehouseAgg[$whKey] = [
                    'warehouse_id' => $warehouseId,
                    'warehouse_name' => $warehouseId !== null
                        ? ($row->warehouse_name ?: ("Warehouse #{$warehouseId}"))
                        : 'Unassigned',
                    'stock_type' => $warehouseId !== null && $row->warehouse_stock_type !== null
                        ? Warehouse::normalizeStockType((string) $row->warehouse_stock_type)
                        : null,
                    'production_ids' => [],
                    'total_boxes' => 0.0,
                    'total_consumed_quantity' => 0.0,
                    'total_cost' => 0.0,
                ];
            }
            $warehouseAgg[$whKey]['production_ids'][$prodId] = true;
            $warehouseAgg[$whKey]['total_boxes'] = round($warehouseAgg[$whKey]['total_boxes'] + $nbrBox, 2);
            $warehouseAgg[$whKey]['total_consumed_quantity'] = round($warehouseAgg[$whKey]['total_consumed_quantity'] + $consumedQty, 2);
            $warehouseAgg[$whKey]['total_cost'] = round($warehouseAgg[$whKey]['total_cost'] + $rowTotalCost, 2);

            // Detailed consumption ledger row (sorted date DESC, id DESC from SQL)
            $rowsTotalCount++;
            if (count($ledgerRows) < $f['rows_limit']) {
                $ledgerRows[] = [
                    'id' => (int) $row->id,
                    'production_id' => $prodId,
                    'date' => $ymd,
                    'production_tracking_number' => $this->decodeTrackingNumbers($row->production_tracking_number),
                    'production_category_id' => $row->production_category_id !== null ? (int) $row->production_category_id : null,
                    'production_category_name' => $catName,
                    'production_type' => $row->production_type,
                    'partner_key' => $pKey,
                    'partner_type' => $partner['partner_type'],
                    'partner_id' => $partner['partner_id'],
                    'partner_name' => $partner['partner_name'],
                    'partner_source' => $partner['partner_source'],
                    'package_type_id' => $pkgTypeId,
                    'package_type_name' => $pkgName,
                    'package_type_name_fr' => $row->pkg_name_fr,
                    'package_type_name_en' => $row->pkg_name_en,
                    'package_type_name_es' => $row->pkg_name_es,
                    'type_emballage' => $row->pkg_type_emballage,
                    'warehouse_id' => $warehouseId,
                    'warehouse_name' => $row->warehouse_name,
                    'nbr_box' => $nbrBox,
                    'multiplier' => round($multiplier, 4),
                    'consumed_quantity' => $consumedQty,
                    'unit_price' => round($unitPrice, 4),
                    'total_cost' => $rowTotalCost,
                    'notes' => $row->notes,
                ];
            }
        }

        // Chronological periods list (ensure strictly string keys even for numeric years like '2026')
        $periods = array_map('strval', array_keys($periodTotals));
        sort($periods, SORT_STRING);

        $timeSeriesTotals = [];
        foreach ($periods as $period) {
            $pt = $periodTotals[$period];
            $timeSeriesTotals[] = [
                'period' => (string) $period,
                'consumed_quantity' => $pt['consumed_quantity'],
                'nbr_box' => $pt['nbr_box'],
                'total_cost' => $pt['total_cost'],
                'productions_count' => count($pt['production_ids']),
            ];
        }

        // Build sorted partner_rankings (total_consumed_quantity DESC, total_cost DESC, partner_name ASC)
        $partnerList = array_values($partnerAgg);
        usort($partnerList, static function (array $a, array $b): int {
            $cmpQty = $b['total_consumed_quantity'] <=> $a['total_consumed_quantity'];
            if ($cmpQty !== 0) {
                return $cmpQty;
            }
            $cmpCost = $b['total_cost'] <=> $a['total_cost'];
            if ($cmpCost !== 0) {
                return $cmpCost;
            }
            return strcasecmp((string) $a['partner_name'], (string) $b['partner_name']);
        });

        $partnerRankings = [];
        foreach ($partnerList as $rankIdx => $p) {
            $pKey = $p['partner_key'];
            $pProdCount = count($p['production_ids']);
            $pQty = $p['total_consumed_quantity'];
            $pCost = $p['total_cost'];

            $topPkgs = array_values($partnerPkgAgg[$pKey] ?? []);
            usort($topPkgs, static function (array $a, array $b): int {
                $cmp = $b['consumed_quantity'] <=> $a['consumed_quantity'];
                if ($cmp !== 0) {
                    return $cmp;
                }
                return $b['total_cost'] <=> $a['total_cost'];
            });

            $trend = [];
            foreach ($periods as $period) {
                if (isset($partnerPeriodAgg[$pKey][$period])) {
                    $trend[] = [
                        'period' => $period,
                        'consumed_quantity' => $partnerPeriodAgg[$pKey][$period]['consumed_quantity'],
                        'total_cost' => $partnerPeriodAgg[$pKey][$period]['total_cost'],
                    ];
                }
            }

            $partnerRankings[] = [
                'rank' => $rankIdx + 1,
                'partner_key' => $pKey,
                'partner_type' => $p['partner_type'],
                'partner_id' => $p['partner_id'],
                'partner_name' => $p['partner_name'],
                'productions_count' => $pProdCount,
                'package_rows_count' => $p['package_rows_count'],
                'total_boxes' => $p['total_boxes'],
                'total_consumed_quantity' => $pQty,
                'total_cost' => $pCost,
                'avg_consumed_per_production' => $pProdCount > 0 ? round($pQty / $pProdCount, 2) : 0.0,
                'share_quantity_pct' => $totalConsumed > 0 ? round(($pQty / $totalConsumed) * 100, 2) : 0.0,
                'share_cost_pct' => $totalCost > 0 ? round(($pCost / $totalCost) * 100, 2) : 0.0,
                'first_date' => $p['first_date'],
                'last_date' => $p['last_date'],
                'top_package_types' => $topPkgs,
                'period_trend' => $trend,
            ];
        }

        // Build sorted package_type_breakdown (total_consumed_quantity DESC, total_cost DESC, name ASC)
        $pkgList = array_values($pkgAgg);
        usort($pkgList, static function (array $a, array $b): int {
            $cmpQty = $b['total_consumed_quantity'] <=> $a['total_consumed_quantity'];
            if ($cmpQty !== 0) {
                return $cmpQty;
            }
            $cmpCost = $b['total_cost'] <=> $a['total_cost'];
            if ($cmpCost !== 0) {
                return $cmpCost;
            }
            return strcasecmp((string) $a['name'], (string) $b['name']);
        });

        $packageTypeBreakdown = [];
        foreach ($pkgList as $pkg) {
            $pkgId = $pkg['package_type_id'];
            $pQty = $pkg['total_consumed_quantity'];
            $pCost = $pkg['total_cost'];

            $pkgPartners = array_values($pkgPartnerAgg[$pkgId] ?? []);
            usort($pkgPartners, static function (array $a, array $b): int {
                $cmp = $b['consumed_quantity'] <=> $a['consumed_quantity'];
                if ($cmp !== 0) {
                    return $cmp;
                }
                return $b['total_cost'] <=> $a['total_cost'];
            });
            $topPkgPartner = $pkgPartners[0] ?? null;

            $packageTypeBreakdown[] = [
                'package_type_id' => $pkgId,
                'name' => $pkg['name'],
                'name_fr' => $pkg['name_fr'],
                'name_en' => $pkg['name_en'],
                'name_es' => $pkg['name_es'],
                'type_emballage' => $pkg['type_emballage'],
                'size' => $pkg['size'],
                'productions_count' => count($pkg['production_ids']),
                'total_boxes' => $pkg['total_boxes'],
                'total_consumed_quantity' => $pQty,
                'avg_unit_price' => $pQty > 0 ? round($pCost / $pQty, 4) : 0.0,
                'total_cost' => $pCost,
                'share_quantity_pct' => $totalConsumed > 0 ? round(($pQty / $totalConsumed) * 100, 2) : 0.0,
                'share_cost_pct' => $totalCost > 0 ? round(($pCost / $totalCost) * 100, 2) : 0.0,
                'top_partner_name' => $topPkgPartner['partner_name'] ?? null,
                'top_partner_key' => $topPkgPartner['partner_key'] ?? null,
                'top_partner_type' => $topPkgPartner['partner_type'] ?? null,
            ];
        }

        // Build sorted warehouse_breakdown
        $whList = array_values($warehouseAgg);
        usort($whList, static function (array $a, array $b): int {
            $cmpQty = $b['total_consumed_quantity'] <=> $a['total_consumed_quantity'];
            if ($cmpQty !== 0) {
                return $cmpQty;
            }
            return $b['total_cost'] <=> $a['total_cost'];
        });

        $warehouseBreakdown = [];
        foreach ($whList as $wh) {
            $wQty = $wh['total_consumed_quantity'];
            $wCost = $wh['total_cost'];
            $warehouseBreakdown[] = [
                'warehouse_id' => $wh['warehouse_id'],
                'warehouse_name' => $wh['warehouse_name'],
                'stock_type' => $wh['stock_type'],
                'productions_count' => count($wh['production_ids']),
                'total_boxes' => $wh['total_boxes'],
                'total_consumed_quantity' => $wQty,
                'total_cost' => $wCost,
                'share_quantity_pct' => $totalConsumed > 0 ? round(($wQty / $totalConsumed) * 100, 2) : 0.0,
                'share_cost_pct' => $totalCost > 0 ? round(($wCost / $totalCost) * 100, 2) : 0.0,
            ];
        }

        // Build time_series.by_partner (top N + optional 'other' bucket)
        $topLimit = $f['top_limit'];
        $byPartnerSeries = [];
        $topPartners = array_slice($partnerRankings, 0, $topLimit);
        $overflowPartners = array_slice($partnerRankings, $topLimit);

        foreach ($topPartners as $p) {
            $pKey = $p['partner_key'];
            $dataQty = [];
            $dataCost = [];
            foreach ($periods as $period) {
                $dataQty[] = $partnerPeriodAgg[$pKey][$period]['consumed_quantity'] ?? 0.0;
                $dataCost[] = $partnerPeriodAgg[$pKey][$period]['total_cost'] ?? 0.0;
            }
            $byPartnerSeries[] = [
                'partner_key' => $pKey,
                'partner_type' => $p['partner_type'],
                'partner_id' => $p['partner_id'],
                'partner_name' => $p['partner_name'],
                'is_other' => false,
                'total_consumed_quantity' => $p['total_consumed_quantity'],
                'total_cost' => $p['total_cost'],
                'data_quantity' => $dataQty,
                'data_cost' => $dataCost,
            ];
        }

        if (!empty($overflowPartners)) {
            $otherQtyTotal = 0.0;
            $otherCostTotal = 0.0;
            $otherDataQty = array_fill(0, count($periods), 0.0);
            $otherDataCost = array_fill(0, count($periods), 0.0);

            foreach ($overflowPartners as $p) {
                $pKey = $p['partner_key'];
                $otherQtyTotal = round($otherQtyTotal + $p['total_consumed_quantity'], 2);
                $otherCostTotal = round($otherCostTotal + $p['total_cost'], 2);
                foreach ($periods as $pIdx => $period) {
                    if (isset($partnerPeriodAgg[$pKey][$period])) {
                        $otherDataQty[$pIdx] = round($otherDataQty[$pIdx] + $partnerPeriodAgg[$pKey][$period]['consumed_quantity'], 2);
                        $otherDataCost[$pIdx] = round($otherDataCost[$pIdx] + $partnerPeriodAgg[$pKey][$period]['total_cost'], 2);
                    }
                }
            }

            $byPartnerSeries[] = [
                'partner_key' => 'other',
                'partner_type' => 'other',
                'partner_id' => null,
                'partner_name' => 'Others',
                'is_other' => true,
                'total_consumed_quantity' => $otherQtyTotal,
                'total_cost' => $otherCostTotal,
                'data_quantity' => $otherDataQty,
                'data_cost' => $otherDataCost,
            ];
        }

        // Build time_series.by_package_type (top N + optional 'other' bucket)
        $byPackageTypeSeries = [];
        $topPkgTypes = array_slice($packageTypeBreakdown, 0, $topLimit);
        $overflowPkgTypes = array_slice($packageTypeBreakdown, $topLimit);

        foreach ($topPkgTypes as $pkg) {
            $pkgId = $pkg['package_type_id'];
            $dataQty = [];
            $dataCost = [];
            foreach ($periods as $period) {
                $dataQty[] = $pkgPeriodAgg[$pkgId][$period]['consumed_quantity'] ?? 0.0;
                $dataCost[] = $pkgPeriodAgg[$pkgId][$period]['total_cost'] ?? 0.0;
            }
            $byPackageTypeSeries[] = [
                'package_type_id' => $pkgId,
                'name' => $pkg['name'],
                'name_fr' => $pkg['name_fr'],
                'name_en' => $pkg['name_en'],
                'name_es' => $pkg['name_es'],
                'type_emballage' => $pkg['type_emballage'],
                'is_other' => false,
                'total_consumed_quantity' => $pkg['total_consumed_quantity'],
                'total_cost' => $pkg['total_cost'],
                'data_quantity' => $dataQty,
                'data_cost' => $dataCost,
            ];
        }

        if (!empty($overflowPkgTypes)) {
            $otherQtyTotal = 0.0;
            $otherCostTotal = 0.0;
            $otherDataQty = array_fill(0, count($periods), 0.0);
            $otherDataCost = array_fill(0, count($periods), 0.0);

            foreach ($overflowPkgTypes as $pkg) {
                $pkgId = $pkg['package_type_id'];
                $otherQtyTotal = round($otherQtyTotal + $pkg['total_consumed_quantity'], 2);
                $otherCostTotal = round($otherCostTotal + $pkg['total_cost'], 2);
                foreach ($periods as $pIdx => $period) {
                    if (isset($pkgPeriodAgg[$pkgId][$period])) {
                        $otherDataQty[$pIdx] = round($otherDataQty[$pIdx] + $pkgPeriodAgg[$pkgId][$period]['consumed_quantity'], 2);
                        $otherDataCost[$pIdx] = round($otherDataCost[$pIdx] + $pkgPeriodAgg[$pkgId][$period]['total_cost'], 2);
                    }
                }
            }

            $byPackageTypeSeries[] = [
                'package_type_id' => null,
                'name' => 'Others',
                'name_fr' => 'Autres',
                'name_en' => 'Others',
                'name_es' => 'Otros',
                'type_emballage' => null,
                'is_other' => true,
                'total_consumed_quantity' => $otherQtyTotal,
                'total_cost' => $otherCostTotal,
                'data_quantity' => $otherDataQty,
                'data_cost' => $otherDataCost,
            ];
        }

        // Executive summary
        $productionsCount = count($distinctProductionIds);
        $topPartnerRow = $partnerRankings[0] ?? null;
        $topPartnerSummary = $topPartnerRow !== null ? [
            'partner_key' => $topPartnerRow['partner_key'],
            'partner_type' => $topPartnerRow['partner_type'],
            'partner_id' => $topPartnerRow['partner_id'],
            'partner_name' => $topPartnerRow['partner_name'],
            'total_consumed_quantity' => $topPartnerRow['total_consumed_quantity'],
            'total_boxes' => $topPartnerRow['total_boxes'],
            'total_cost' => $topPartnerRow['total_cost'],
            'share_quantity_pct' => $topPartnerRow['share_quantity_pct'],
            'share_cost_pct' => $topPartnerRow['share_cost_pct'],
            'productions_count' => $topPartnerRow['productions_count'],
        ] : null;

        $topPkgRow = $packageTypeBreakdown[0] ?? null;
        $topPackageSummary = $topPkgRow !== null ? [
            'package_type_id' => $topPkgRow['package_type_id'],
            'name' => $topPkgRow['name'],
            'name_fr' => $topPkgRow['name_fr'],
            'name_en' => $topPkgRow['name_en'],
            'name_es' => $topPkgRow['name_es'],
            'type_emballage' => $topPkgRow['type_emballage'],
            'total_consumed_quantity' => $topPkgRow['total_consumed_quantity'],
            'total_cost' => $topPkgRow['total_cost'],
            'share_quantity_pct' => $topPkgRow['share_quantity_pct'],
        ] : null;

        return [
            'filters' => [
                'all' => $f['all'],
                'date_start' => $f['date_start'],
                'date_end' => $f['date_end'],
                'granularity' => $f['granularity'],
                'partner_type' => $f['partner_type'],
                'supplier_id' => $f['supplier_id'],
                'client_id' => $f['client_id'],
                'package_type_ids' => $f['package_type_ids'],
                'warehouse_ids' => $f['warehouse_ids'],
                'production_category_ids' => $f['production_category_ids'],
                'production_type' => $f['production_type'],
                'top_limit' => $f['top_limit'],
            ],
            'filter_options' => $this->loadFilterOptions($locale),
            'summary' => [
                'total_consumed_quantity' => $totalConsumed,
                'total_boxes' => $totalBoxes,
                'total_cost' => $totalCost,
                'productions_count' => $productionsCount,
                'package_rows_count' => $packageRowsCount,
                'distinct_package_types_count' => count($packageTypeBreakdown),
                'distinct_partners_count' => count($partnerRankings),
                'avg_consumed_per_production' => $productionsCount > 0 ? round($totalConsumed / $productionsCount, 2) : 0.0,
                'avg_cost_per_production' => $productionsCount > 0 ? round($totalCost / $productionsCount, 2) : 0.0,
                'top_partner' => $topPartnerSummary,
                'top_package_type' => $topPackageSummary,
            ],
            'time_series' => [
                'periods' => $periods,
                'totals' => $timeSeriesTotals,
                'by_partner' => $byPartnerSeries,
                'by_package_type' => $byPackageTypeSeries,
            ],
            'partner_rankings' => $partnerRankings,
            'package_type_breakdown' => $packageTypeBreakdown,
            'warehouse_breakdown' => $warehouseBreakdown,
            'rows' => $ledgerRows,
            'rows_total_count' => $rowsTotalCount,
        ];
    }

    /**
     * Steps 1-5 of the Deterministic Primary Partner Resolution Rule.
     * Returns null when Step 6 (`detail_productions` third-party warehouse) or Step 7 (`internal`) must be evaluated.
     *
     * @return array{partner_key: string, partner_type: string, partner_id: ?int, partner_name: string, partner_source: string}|null
     */
    private function resolveDirectPartner(object $row): ?array
    {
        $prodType = strtolower(trim((string) ($row->production_type ?? '')));
        $prodSupplierId = !empty($row->prod_supplier_id) ? (int) $row->prod_supplier_id : null;
        $prodClientId = !empty($row->prod_client_id) ? (int) $row->prod_client_id : null;
        $chargeSupplierId = !empty($row->charge_supplier_id) ? (int) $row->charge_supplier_id : null;

        // Step 1: sous_traitance / extern with production.client_id
        if (in_array($prodType, ['sous_traitance', 'extern'], true) && $prodClientId !== null) {
            return $this->makePartner('client', $prodClientId, $row->prod_client_name, 'production.client');
        }

        // Step 2: production.supplier_id
        if ($prodSupplierId !== null) {
            return $this->makePartner('supplier', $prodSupplierId, $row->prod_supplier_name, 'production.supplier');
        }

        // Step 3: production.client_id
        if ($prodClientId !== null) {
            return $this->makePartner('client', $prodClientId, $row->prod_client_name, 'production.client');
        }

        // Step 4: charge.supplier_id fallback
        if ($chargeSupplierId !== null) {
            return $this->makePartner('supplier', $chargeSupplierId, $row->charge_supplier_name, 'charge.supplier');
        }

        // Step 5: dpp.warehouse is third_party with client_id or supplier_id
        if ($row->warehouse_stock_type !== null
            && Warehouse::normalizeStockType((string) $row->warehouse_stock_type) === Warehouse::STOCK_TYPE_THIRD_PARTY) {
            $whClientId = !empty($row->warehouse_client_id) ? (int) $row->warehouse_client_id : null;
            if ($whClientId !== null) {
                return $this->makePartner('client', $whClientId, $row->warehouse_client_name, 'package_warehouse');
            }
            $whSupplierId = !empty($row->warehouse_supplier_id) ? (int) $row->warehouse_supplier_id : null;
            if ($whSupplierId !== null) {
                return $this->makePartner('supplier', $whSupplierId, $row->warehouse_supplier_name, 'package_warehouse');
            }
        }

        return null;
    }

    /**
     * Step 6 batch lookup: resolve unambiguous third-party warehouse custody from detail_productions
     * (prefer stock_in outputs, else any detail row).
     *
     * @param  array<int>  $productionIds
     * @return array<int, array{partner_key: string, partner_type: string, partner_id: ?int, partner_name: string, partner_source: string}>
     */
    private function loadDetailWarehousePartnersMap(array $productionIds): array
    {
        $dpRows = DB::table('detail_productions as dp')
            ->join('warehouses as w', 'w.id', '=', 'dp.warehouse_id')
            ->leftJoin('clients as cl', 'cl.id', '=', 'w.client_id')
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'w.supplier_id')
            ->whereIn('dp.production_id', $productionIds)
            ->whereNull('dp.deleted_at')
            ->where('w.stock_type', Warehouse::STOCK_TYPE_THIRD_PARTY)
            ->where(function ($q) {
                $q->whereNotNull('w.client_id')
                    ->orWhereNotNull('w.supplier_id');
            })
            ->get([
                'dp.production_id',
                'dp.warehouse_operation',
                'w.client_id',
                'w.supplier_id',
                'cl.name as client_name',
                'sup.name as supplier_name',
            ]);

        $byProd = [];
        foreach ($dpRows as $dp) {
            $byProd[(int) $dp->production_id][] = $dp;
        }

        $resolved = [];
        foreach ($byProd as $prodId => $rows) {
            $stockInPartners = [];
            $allPartners = [];

            foreach ($rows as $dp) {
                $partner = null;
                if (!empty($dp->client_id)) {
                    $partner = $this->makePartner('client', (int) $dp->client_id, $dp->client_name, 'detail_warehouse');
                } elseif (!empty($dp->supplier_id)) {
                    $partner = $this->makePartner('supplier', (int) $dp->supplier_id, $dp->supplier_name, 'detail_warehouse');
                }

                if ($partner === null) {
                    continue;
                }

                $allPartners[$partner['partner_key']] = $partner;
                if (($dp->warehouse_operation ?? '') === 'stock_in') {
                    $stockInPartners[$partner['partner_key']] = $partner;
                }
            }

            if (count($stockInPartners) === 1) {
                $resolved[$prodId] = reset($stockInPartners);
            } elseif (count($stockInPartners) === 0 && count($allPartners) === 1) {
                $resolved[$prodId] = reset($allPartners);
            }
        }

        return $resolved;
    }

    /**
     * @return array{partner_key: string, partner_type: string, partner_id: ?int, partner_name: string, partner_source: string}
     */
    private function makePartner(string $type, int $id, ?string $name, string $source): array
    {
        $cleanName = trim((string) ($name ?? ''));
        if ($cleanName === '') {
            $cleanName = ($type === 'client' ? 'Client' : 'Supplier') . " #{$id}";
        }

        return [
            'partner_key' => "{$type}:{$id}",
            'partner_type' => $type,
            'partner_id' => $id,
            'partner_name' => $cleanName,
            'partner_source' => $source,
        ];
    }

    /**
     * @param  array{partner_key: string, partner_type: string, partner_id: ?int, partner_name: string, partner_source: string}  $partner
     * @param  array<string, mixed>  $filters
     */
    private function matchesPartnerFilters(array $partner, array $filters): bool
    {
        if ($filters['partner_type'] !== 'all' && $partner['partner_type'] !== $filters['partner_type']) {
            return false;
        }

        $supplierId = $filters['supplier_id'];
        $clientId = $filters['client_id'];

        if ($supplierId !== null && $clientId !== null) {
            $matchesSupplier = $partner['partner_type'] === 'supplier' && $partner['partner_id'] === $supplierId;
            $matchesClient = $partner['partner_type'] === 'client' && $partner['partner_id'] === $clientId;
            return $matchesSupplier || $matchesClient;
        }

        if ($supplierId !== null) {
            return $partner['partner_type'] === 'supplier' && $partner['partner_id'] === $supplierId;
        }

        if ($clientId !== null) {
            return $partner['partner_type'] === 'client' && $partner['partner_id'] === $clientId;
        }

        return true;
    }

    /**
     * Bucket a normalized YYYY-MM-DD date string into daily/weekly/monthly/yearly keys identically across SQLite & MySQL.
     */
    private function resolvePeriodKey(string $ymd, string $granularity): string
    {
        return match ($granularity) {
            'yearly' => substr($ymd, 0, 4),
            'monthly' => substr($ymd, 0, 7),
            'weekly' => (static function (string $date): string {
                $ts = strtotime($date . ' 00:00:00 UTC');
                if ($ts === false) {
                    return substr($date, 0, 7);
                }
                return gmdate('o', $ts) . '-W' . gmdate('W', $ts);
            })($ymd),
            default => $ymd,
        };
    }

    private function resolvePackageLocalizedName(object $row, string $locale, int $pkgTypeId): string
    {
        $name = match ($locale) {
            'en' => $row->pkg_name_en ?: ($row->pkg_name_fr ?: ($row->pkg_name_es ?: $row->pkg_name_in_invoice)),
            'es' => $row->pkg_name_es ?: ($row->pkg_name_fr ?: ($row->pkg_name_en ?: $row->pkg_name_in_invoice)),
            default => $row->pkg_name_fr ?: ($row->pkg_name_en ?: ($row->pkg_name_es ?: $row->pkg_name_in_invoice)),
        };

        $clean = trim((string) ($name ?? ''));
        if ($clean !== '') {
            return $clean;
        }

        if (!empty($row->pkg_size)) {
            return (string) $row->pkg_size;
        }

        return "Package #{$pkgTypeId}";
    }

    private function resolveCategoryLocalizedName(object $row, string $locale): ?string
    {
        $name = match ($locale) {
            'en' => $row->category_name_en ?: ($row->category_name ?: ($row->category_name_fr ?: $row->category_name_es)),
            'es' => $row->category_name_es ?: ($row->category_name ?: ($row->category_name_fr ?: $row->category_name_en)),
            default => $row->category_name_fr ?: ($row->category_name ?: ($row->category_name_en ?: $row->category_name_es)),
        };

        $clean = trim((string) ($name ?? ''));
        return $clean !== '' ? $clean : null;
    }

    /**
     * @return array<int, string>
     */
    private function decodeTrackingNumbers($raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('strval', $raw), fn ($v) => trim($v) !== ''));
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return array_values(array_filter(array_map('strval', $decoded), fn ($v) => trim($v) !== ''));
            }
            return [trim($raw)];
        }
        return [];
    }

    /**
     * Load clean filter options for dropdowns/autocompletes (strictly excluding spare_parts warehouses).
     *
     * @return array<string, array<int, mixed>>
     */
    private function loadFilterOptions(string $locale): array
    {
        $suppliers = DB::table('suppliers')
            ->whereNull('deleted_at')
            ->orderBy('name', 'asc')
            ->get(['id', 'name'])
            ->map(fn ($s) => [
                'id' => (int) $s->id,
                'name' => (string) $s->name,
            ])
            ->values()
            ->all();

        $clients = DB::table('clients')
            ->whereNull('deleted_at')
            ->orderBy('name', 'asc')
            ->get(['id', 'name'])
            ->map(fn ($c) => [
                'id' => (int) $c->id,
                'name' => (string) $c->name,
            ])
            ->values()
            ->all();

        $packageTypes = DB::table('package_types')
            ->whereNull('deleted_at')
            ->orderBy('id', 'asc')
            ->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'type_emballage', 'size'])
            ->map(function ($pt) use ($locale) {
                $name = match ($locale) {
                    'en' => $pt->name_en ?: ($pt->name_fr ?: ($pt->name_es ?: $pt->name_in_invoice)),
                    'es' => $pt->name_es ?: ($pt->name_fr ?: ($pt->name_en ?: $pt->name_in_invoice)),
                    default => $pt->name_fr ?: ($pt->name_en ?: ($pt->name_es ?: $pt->name_in_invoice)),
                };
                return [
                    'id' => (int) $pt->id,
                    'name' => trim((string) ($name ?? '')) ?: "Package #{$pt->id}",
                    'name_fr' => $pt->name_fr,
                    'name_en' => $pt->name_en,
                    'name_es' => $pt->name_es,
                    'type_emballage' => $pt->type_emballage,
                    'size' => $pt->size !== null ? (float) $pt->size : null,
                ];
            })
            ->values()
            ->all();

        $usedWhIds = DB::table('detail_production_packages')
            ->whereNull('deleted_at')
            ->whereNotNull('warehouse_id')
            ->distinct()
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $warehouses = DB::table('warehouses')
            ->whereNull('deleted_at')
            ->whereIn('stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->where(function ($q) use ($usedWhIds) {
                $q->where('is_carton_source', true)
                    ->orWhere('warehouse_type', 'PackageType');
                if (!empty($usedWhIds)) {
                    $q->orWhereIn('id', $usedWhIds);
                }
            })
            ->orderBy('name', 'asc')
            ->get(['id', 'name', 'stock_type'])
            ->map(fn ($w) => [
                'id' => (int) $w->id,
                'name' => (string) $w->name,
                'stock_type' => Warehouse::normalizeStockType((string) $w->stock_type),
            ])
            ->values()
            ->all();

        $productionCategories = DB::table('production_categories')
            ->whereNull('deleted_at')
            ->orderBy('id', 'asc')
            ->get(['id', 'name', 'name_fr', 'name_en', 'name_es'])
            ->map(function ($pc) use ($locale) {
                $localized = match ($locale) {
                    'en' => $pc->name_en ?: ($pc->name ?: ($pc->name_fr ?: $pc->name_es)),
                    'es' => $pc->name_es ?: ($pc->name ?: ($pc->name_fr ?: $pc->name_en)),
                    default => $pc->name_fr ?: ($pc->name ?: ($pc->name_en ?: $pc->name_es)),
                };
                return [
                    'id' => (int) $pc->id,
                    'name' => trim((string) ($localized ?? '')) ?: "Category #{$pc->id}",
                    'name_fr' => $pc->name_fr,
                    'name_en' => $pc->name_en,
                    'name_es' => $pc->name_es,
                ];
            })
            ->values()
            ->all();

        return [
            'suppliers' => $suppliers,
            'clients' => $clients,
            'package_types' => $packageTypes,
            'warehouses' => $warehouses,
            'production_categories' => $productionCategories,
            'production_types' => self::VALID_PRODUCTION_TYPES,
        ];
    }

    /**
     * @param  mixed  $raw
     * @return array<int>
     */
    private static function normalizeIntList($raw): array
    {
        if (is_string($raw)) {
            $raw = trim($raw) === '' ? [] : explode(',', $raw);
        } elseif (is_numeric($raw)) {
            $raw = [$raw];
        } elseif (!is_array($raw)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $raw),
            static fn (int $id): bool => $id > 0
        )));
        sort($ids);

        return $ids;
    }
}
