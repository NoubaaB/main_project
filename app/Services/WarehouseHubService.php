<?php

namespace App\Services;

use App\Http\Controllers\WarehouseController;
use App\Models\FishTypeWap;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class WarehouseHubService
{
    public const VALID_SCOPES = ['company', 'client', 'packaging'];
    public const VALID_SCOPES_WITH_ALL = ['all', 'company', 'client', 'packaging'];
    public const VALID_STATUSES = ['in_stock', 'all', 'partially_out', 'depleted'];
    public const VALID_CATEGORIES = ['all', 'FishType', 'GuanoType', 'PackageType'];
    public const VALID_WAP_DATA_SOURCES = ['all', 'shippings', 'client_warehouses'];
    public const MAX_STATISTICS_OPERATIONS = 500;

    public function __construct(
        protected WarehouseValuationService $valuation
    ) {}

    public function normalizeScope(?string $scope): string
    {
        $val = strtolower(trim((string) $scope));
        return in_array($val, self::VALID_SCOPES, true) ? $val : 'company';
    }

    public function normalizeStatus(?string $status): string
    {
        $val = strtolower(trim((string) $status));
        return in_array($val, self::VALID_STATUSES, true) ? $val : 'in_stock';
    }

    public function normalizeCategory(?string $category): string
    {
        $val = trim((string) $category);
        return in_array($val, self::VALID_CATEGORIES, true) ? $val : 'all';
    }

    /**
     * Parse comma-separated or array warehouse_ids into clean positive integer list.
     *
     * @return array<int, int>
     */
    public function parseWarehouseIds(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = array_filter(explode(',', $raw), static fn ($v) => trim((string) $v) !== '');
        }
        return array_values(array_unique(array_filter(array_map('intval', (array) $raw), static fn (int $id) => $id > 0)));
    }

    public function normalizeDateOrNull(?string $raw): ?string
    {
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return $trimmed;
        }
        try {
            return Carbon::parse($trimmed)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Filter warehouse metadata strictly by scope (company | client | packaging),
     * excluding spare_parts everywhere, and optionally narrowing by warehouse_ids and client_id.
     *
     * @param  array<int, array<string, mixed>> $allMeta
     * @param  array<int, int>                  $warehouseIds
     * @return array<int, array<string, mixed>>
     */
    public function resolveScopedWarehouses(array $allMeta, string $scope, array $warehouseIds = [], ?int $clientId = null): array
    {
        $whLookup = !empty($warehouseIds) ? array_flip($warehouseIds) : null;
        $scoped = [];

        foreach ($allMeta as $id => $wh) {
            $stockType = $wh['stock_type'] ?? Warehouse::STOCK_TYPE_COMPANY;
            if (!in_array($stockType, Warehouse::MERCHANDISE_STOCK_TYPES, true)) {
                continue;
            }

            $isPackaging = (bool) ($wh['is_carton_source'] ?? false)
                || strcasecmp((string) ($wh['warehouse_type'] ?? ''), 'PackageType') === 0;

            $matchesScope = match ($scope) {
                'all' => true,
                'packaging' => $isPackaging,
                'client' => !$isPackaging && $stockType === Warehouse::STOCK_TYPE_THIRD_PARTY,
                default => !$isPackaging && $stockType === Warehouse::STOCK_TYPE_COMPANY,
            };

            if (!$matchesScope) {
                continue;
            }
            if ($whLookup !== null && !isset($whLookup[$id])) {
                continue;
            }
            if ($clientId !== null && (int) ($wh['client_id'] ?? 0) !== $clientId) {
                continue;
            }

            $scoped[$id] = $wh;
        }

        return $scoped;
    }

    /**
     * 1. Inventory Checkpoint Markers for VCalendar dots & "Since Last Inventory" preset.
     */
    public function getInventoryMarkers(string $scope, array $warehouseIds = []): array
    {
        $scope = $this->normalizeScope($scope);
        $warehouseIds = $this->parseWarehouseIds($warehouseIds);

        return WarehouseCacheService::remember('hub_inventory_markers', [
            'scope' => $scope,
            'warehouse_ids' => $warehouseIds,
        ], function () use ($scope, $warehouseIds) {
            $allMeta = $this->valuation->loadWarehousesMeta();
            $scopedMeta = $this->resolveScopedWarehouses($allMeta, $scope, $warehouseIds);
            $scopedWhIds = array_keys($scopedMeta);

            if (empty($scopedWhIds)) {
                return [
                    'scope' => $scope,
                    'markers' => [],
                ];
            }

            $rows = DB::table('detail_inventories as di')
                ->join('inventories as inv', 'inv.id', '=', 'di.inventory_id')
                ->join('warehouses as w', 'w.id', '=', 'di.warehouse_id')
                ->whereNull('di.deleted_at')
                ->whereNull('inv.deleted_at')
                ->whereNull('w.deleted_at')
                ->whereIn('di.warehouse_id', $scopedWhIds)
                ->groupBy('inv.id', 'inv.date', 'inv.inventory_tracking_number', 'di.warehouse_id', 'w.name')
                ->orderBy('inv.date', 'desc')
                ->orderBy('inv.id', 'desc')
                ->selectRaw('inv.id as inventory_id, inv.date as inv_date, inv.inventory_tracking_number, di.warehouse_id, w.name as warehouse_name, COUNT(di.id) as items_count, COALESCE(SUM(di.weight), 0) as total_weight')
                ->get();

            $byDate = [];

            foreach ($rows as $row) {
                $dateStr = $row->inv_date ? substr((string) $row->inv_date, 0, 10) : '';
                if ($dateStr === '') {
                    continue;
                }
                $whId = (int) $row->warehouse_id;
                $invId = (int) $row->inventory_id;
                $tracking = $this->formatInventoryTracking($row->inventory_tracking_number, $invId);

                if (!isset($byDate[$dateStr]['entries_by_wh'][$whId])) {
                    $byDate[$dateStr]['entries_by_wh'][$whId] = [
                        'warehouse_id' => $whId,
                        'warehouse_name' => (string) $row->warehouse_name,
                        'inventory_id' => $invId,
                        'tracking_number' => $tracking,
                        'items_count' => (int) $row->items_count,
                        'total_weight' => round((float) $row->total_weight, 2),
                        '_trackings' => [$tracking => true],
                    ];
                } else {
                    $existing = &$byDate[$dateStr]['entries_by_wh'][$whId];
                    $existing['items_count'] += (int) $row->items_count;
                    $existing['total_weight'] = round($existing['total_weight'] + (float) $row->total_weight, 2);
                    $existing['_trackings'][$tracking] = true;
                    $existing['tracking_number'] = implode(', ', array_keys($existing['_trackings']));
                    unset($existing);
                }

                $byDate[$dateStr]['total_items'] = ($byDate[$dateStr]['total_items'] ?? 0) + (int) $row->items_count;
            }

            // Supplement with warehouse_stock_resets if a reset date has no detail_inventory match for that warehouse
            $resets = DB::table('warehouse_stock_resets')
                ->whereNull('deleted_at')
                ->whereIn('warehouse_id', $scopedWhIds)
                ->orderBy('reset_date', 'desc')
                ->get(['id', 'warehouse_id', 'reset_date', 'reason', 'total_weight_cleared', 'articles_count', 'balances_affected_count']);

            foreach ($resets as $reset) {
                $dateStr = $reset->reset_date ? substr((string) $reset->reset_date, 0, 10) : '';
                $whId = (int) $reset->warehouse_id;
                if ($dateStr === '' || isset($byDate[$dateStr]['entries_by_wh'][$whId])) {
                    continue;
                }

                $itemsCount = max(1, (int) ($reset->balances_affected_count ?: $reset->articles_count ?: 1));
                $byDate[$dateStr]['entries_by_wh'][$whId] = [
                    'warehouse_id' => $whId,
                    'warehouse_name' => $scopedMeta[$whId]['name'] ?? ("Warehouse #{$whId}"),
                    'inventory_id' => null,
                    'tracking_number' => 'RESET-' . $reset->id,
                    'items_count' => $itemsCount,
                    'total_weight' => round((float) $reset->total_weight_cleared, 2),
                ];
                $byDate[$dateStr]['total_items'] = ($byDate[$dateStr]['total_items'] ?? 0) + $itemsCount;
            }

            krsort($byDate);
            $markers = [];
            foreach ($byDate as $dateStr => $bucket) {
                $entries = array_map(static function (array $entry): array {
                    unset($entry['_trackings']);
                    return $entry;
                }, array_values($bucket['entries_by_wh'] ?? []));

                usort($entries, static fn (array $a, array $b) => ($b['items_count'] <=> $a['items_count']) ?: strcmp($a['warehouse_name'], $b['warehouse_name']));

                $markers[] = [
                    'date' => $dateStr,
                    'warehouses' => $entries,
                    'total_warehouses' => count($entries),
                    'total_items' => (int) ($bucket['total_items'] ?? 0),
                ];
            }

            return [
                'scope' => $scope,
                'markers' => $markers,
            ];
        });
    }

    /**
     * 2. Hierarchical Overview (Tier 1 Family/Category -> Tier 2 Species/Article + KPIs).
     */
    public function getOverview(array $params): array
    {
        $scope = $this->normalizeScope($params['scope'] ?? 'company');
        $warehouseIds = $this->parseWarehouseIds($params['warehouse_ids'] ?? []);
        $articleCategory = $this->normalizeCategory($params['article_category'] ?? 'all');
        $clientId = !empty($params['client_id']) ? (int) $params['client_id'] : null;
        $status = $this->normalizeStatus($params['status'] ?? 'in_stock');
        $valuationMode = $this->valuation->normalizeValuationMode($params['valuation_mode'] ?? 'auto');
        $dateStart = $this->normalizeDateOrNull($params['date_start'] ?? null);
        $dateEnd = $this->normalizeDateOrNull($params['date_end'] ?? null);
        $search = trim((string) ($params['search'] ?? ''));

        if ($dateStart !== null && $dateEnd === null) {
            $dateEnd = date('Y-m-d');
        }
        $refDate = $dateEnd ?: date('Y-m-d');
        $hasRange = ($dateStart !== null && $dateEnd !== null);
        $defaultUnit = $scope === 'packaging' ? 'units' : 'Kg';

        return WarehouseCacheService::remember('hub_overview', [
            'scope' => $scope,
            'warehouse_ids' => $warehouseIds,
            'article_category' => $articleCategory,
            'client_id' => $clientId,
            'status' => $status,
            'valuation_mode' => $valuationMode,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'search' => $search,
        ], function () use (
            $scope,
            $warehouseIds,
            $articleCategory,
            $clientId,
            $status,
            $valuationMode,
            $dateStart,
            $dateEnd,
            $refDate,
            $hasRange,
            $search,
            $defaultUnit
        ) {
            $allMeta = $this->valuation->loadWarehousesMeta();
            $scopedMeta = $this->resolveScopedWarehouses($allMeta, $scope, $warehouseIds, $clientId);
            $scopedWhIds = array_keys($scopedMeta);

            if (empty($scopedWhIds)) {
                return $this->emptyOverviewPayload($scope, $refDate, $dateStart, $dateEnd, $defaultUnit);
            }

            $evaluated = $this->loadAndEvaluateBalances(
                $scopedMeta,
                $refDate,
                $hasRange ? $dateStart : null,
                $hasRange ? $dateEnd : null,
                $status,
                $valuationMode,
                $search
            );

            $fishFamilyIdByFishId = DB::table('fish_types')
                ->whereNull('deleted_at')
                ->pluck('fish_family_id', 'id')
                ->all();

            // Build Tier 1 -> Tier 2 across ALL categories first so category_counts is accurate
            $allArticlesSeen = [
                'FishType' => [],
                'GuanoType' => [],
                'PackageType' => [],
            ];
            $groupsMap = [];

            foreach ($evaluated as $item) {
                $cleanType = $item['stockable_type'];
                $stockableId = $item['stockable_id'];
                $articleKey = "{$cleanType}:{$stockableId}";

                if (isset($allArticlesSeen[$cleanType])) {
                    $allArticlesSeen[$cleanType][$articleKey] = true;
                }

                if ($articleCategory !== 'all' && $cleanType !== $articleCategory) {
                    continue;
                }

                if ($cleanType === 'FishType') {
                    $famId = isset($fishFamilyIdByFishId[$stockableId]) && $fishFamilyIdByFishId[$stockableId] !== null
                        ? (int) $fishFamilyIdByFishId[$stockableId]
                        : 0;
                    $groupKey = "FishType:family:{$famId}";
                    $groupType = 'fish_family';
                    $groupName = $item['family_name'] !== '-' ? $item['family_name'] : 'Pelagique';
                    $groupColor = $item['family_color'] ?: '#00897B';
                } elseif ($cleanType === 'GuanoType') {
                    $famId = null;
                    $groupKey = 'GuanoType:all';
                    $groupType = 'guano_category';
                    $groupName = 'Guano / By-Products';
                    $groupColor = '#388E3C';
                } else {
                    $famId = null;
                    $groupKey = 'PackageType:all';
                    $groupType = 'package_category';
                    $groupName = 'Packaging / Emballage';
                    $groupColor = '#546E7A';
                }

                if (!isset($groupsMap[$groupKey])) {
                    $groupsMap[$groupKey] = [
                        'group_key' => $groupKey,
                        'group_type' => $groupType,
                        'stockable_type' => $cleanType,
                        'family_id' => $famId,
                        'name' => $groupName,
                        'color' => $groupColor,
                        'unit' => $item['unit'],
                        'balances_count' => 0,
                        'stock_in_qty' => 0.0,
                        'stock_out_qty' => 0.0,
                        'remaining_qty' => 0.0,
                        'remaining_boxes' => 0.0,
                        'total_valuation' => 0.0,
                        'sejour_amount' => 0.0,
                        '_articles' => [],
                    ];
                }

                $groupsMap[$groupKey]['balances_count']++;
                $groupsMap[$groupKey]['stock_in_qty'] += $item['stock_in_qty'];
                $groupsMap[$groupKey]['stock_out_qty'] += $item['stock_out_qty'];
                $groupsMap[$groupKey]['remaining_qty'] += $item['remaining_qty'];
                $groupsMap[$groupKey]['remaining_boxes'] += $item['remaining_boxes'];
                $groupsMap[$groupKey]['total_valuation'] += $item['total_valuation'];
                $groupsMap[$groupKey]['sejour_amount'] += $item['sejour_amount'];

                if (!isset($groupsMap[$groupKey]['_articles'][$articleKey])) {
                    $groupsMap[$groupKey]['_articles'][$articleKey] = [
                        'article_key' => $articleKey,
                        'stockable_type' => $cleanType,
                        'stockable_id' => $stockableId,
                        'name' => $item['article_name'],
                        'family_name' => $item['family_name'],
                        'process' => $item['process'],
                        'unit' => $item['unit'],
                        'balances_count' => 0,
                        'stock_in_qty' => 0.0,
                        'stock_out_qty' => 0.0,
                        'remaining_qty' => 0.0,
                        'remaining_boxes' => 0.0,
                        'total_valuation' => 0.0,
                        'sejour_amount' => 0.0,
                        '_wh_set' => [],
                        '_wap_configured_count' => 0,
                        '_wap_values' => [],
                        '_wap_sources' => [],
                        '_wap_scopes' => [],
                        '_wap_start' => null,
                        '_wap_end' => null,
                        '_wap_qty_sum' => 0.0,
                        '_wap_val_sum' => 0.0,
                        '_hist_qty_sum' => 0.0,
                        '_hist_val_sum' => 0.0,
                        '_fallback_unit_prices' => [],
                    ];
                }

                $art = &$groupsMap[$groupKey]['_articles'][$articleKey];
                $art['balances_count']++;
                $art['stock_in_qty'] += $item['stock_in_qty'];
                $art['stock_out_qty'] += $item['stock_out_qty'];
                $art['remaining_qty'] += $item['remaining_qty'];
                $art['remaining_boxes'] += $item['remaining_boxes'];
                $art['total_valuation'] += $item['total_valuation'];
                $art['sejour_amount'] += $item['sejour_amount'];
                $art['_wh_set'][$item['warehouse_id']] = true;

                $weightForAvg = $item['remaining_qty'] > 0 ? $item['remaining_qty'] : $item['initial_qty'];
                $art['_hist_qty_sum'] += $weightForAvg;
                $art['_hist_val_sum'] += $item['historical_unit_price'] * $weightForAvg;
                if ($item['unit_price'] > 0) {
                    $art['_fallback_unit_prices'][] = $item['unit_price'];
                }

                if ($item['is_wap_configured']) {
                    $art['_wap_configured_count']++;
                    $art['_wap_values'][(string) $item['configured_wap']] = (float) $item['configured_wap'];
                    $art['_wap_sources'][$item['wap_source']] = true;
                    $art['_wap_scopes'][$item['wap_scope']] = true;
                    $art['_wap_start'] ??= $item['wap_date_start'];
                    $art['_wap_end'] ??= $item['wap_date_end'];
                    $art['_wap_qty_sum'] += $weightForAvg;
                    $art['_wap_val_sum'] += (float) $item['configured_wap'] * $weightForAvg;
                }
                unset($art);
            }

            $categoryCounts = [
                'all' => count($allArticlesSeen['FishType']) + count($allArticlesSeen['GuanoType']) + count($allArticlesSeen['PackageType']),
                'FishType' => count($allArticlesSeen['FishType']),
                'GuanoType' => count($allArticlesSeen['GuanoType']),
                'PackageType' => count($allArticlesSeen['PackageType']),
            ];

            // Compute KPIs across filtered items (respecting article_category)
            $kpiRemainingQty = 0.0;
            $kpiRemainingBoxes = 0.0;
            $kpiStockInQty = 0.0;
            $kpiStockOutQty = 0.0;
            $kpiTotalValuation = 0.0;
            $kpiSejourAmount = 0.0;
            $activeBalancesCount = 0;
            $activeChamberSet = [];

            foreach ($evaluated as $item) {
                if ($articleCategory !== 'all' && $item['stockable_type'] !== $articleCategory) {
                    continue;
                }
                $kpiRemainingQty += $item['remaining_qty'];
                $kpiRemainingBoxes += $item['remaining_boxes'];
                $kpiStockInQty += $item['stock_in_qty'];
                $kpiStockOutQty += $item['stock_out_qty'];
                $kpiTotalValuation += $item['total_valuation'];
                $kpiSejourAmount += $item['sejour_amount'];
                if ($item['remaining_qty'] > 0) {
                    $activeBalancesCount++;
                    $activeChamberSet[$item['warehouse_id']] = true;
                } elseif ($status !== 'in_stock') {
                    $activeChamberSet[$item['warehouse_id']] = true;
                }
            }

            // Finalize groups and articles
            $groups = [];
            foreach ($groupsMap as $group) {
                $articles = [];
                foreach ($group['_articles'] as $art) {
                    $remQty = round($art['remaining_qty'], 2);
                    $totVal = round($art['total_valuation'], 2);
                    $isWapConfigured = $art['_wap_configured_count'] > 0;
                    $wapVals = array_values($art['_wap_values']);

                    $configuredWap = null;
                    if ($isWapConfigured) {
                        if (count($wapVals) === 1) {
                            $configuredWap = round($wapVals[0], 2);
                        } elseif ($art['_wap_qty_sum'] > 0) {
                            $configuredWap = round($art['_wap_val_sum'] / $art['_wap_qty_sum'], 2);
                        } else {
                            $configuredWap = round($wapVals[0], 2);
                        }
                    }

                    $histAvg = $art['_hist_qty_sum'] > 0
                        ? round($art['_hist_val_sum'] / $art['_hist_qty_sum'], 2)
                        : 0.0;

                    if ($remQty > 0) {
                        $effectiveWap = round($totVal / $remQty, 2);
                    } elseif ($configuredWap !== null) {
                        $effectiveWap = $configuredWap;
                    } elseif ($histAvg > 0) {
                        $effectiveWap = $histAvg;
                    } elseif (!empty($art['_fallback_unit_prices'])) {
                        $effectiveWap = round($art['_fallback_unit_prices'][0], 2);
                    } else {
                        $effectiveWap = 0.0;
                    }

                    $wapSources = array_keys($art['_wap_sources']);
                    $wapScopes = array_keys($art['_wap_scopes']);

                    $articles[] = [
                        'article_key' => $art['article_key'],
                        'stockable_type' => $art['stockable_type'],
                        'stockable_id' => $art['stockable_id'],
                        'name' => $art['name'],
                        'family_name' => $art['family_name'],
                        'process' => $art['process'],
                        'unit' => $art['unit'],
                        'balances_count' => $art['balances_count'],
                        'stock_in_qty' => round($art['stock_in_qty'], 2),
                        'stock_out_qty' => round($art['stock_out_qty'], 2),
                        'remaining_qty' => $remQty,
                        'remaining_boxes' => round($art['remaining_boxes'], 2),
                        'effective_wap' => $effectiveWap,
                        'configured_wap' => $configuredWap,
                        'is_wap_configured' => $isWapConfigured,
                        'wap_source' => $isWapConfigured ? (count($wapSources) === 1 ? $wapSources[0] : 'mixed') : 'historical',
                        'wap_scope' => $isWapConfigured ? (count($wapScopes) === 1 ? $wapScopes[0] : 'mixed') : 'historical',
                        'wap_date_start' => $art['_wap_start'],
                        'wap_date_end' => $art['_wap_end'],
                        'historical_avg_price' => $histAvg,
                        'total_valuation' => $totVal,
                        'sejour_amount' => round($art['sejour_amount'], 2),
                        'warehouse_ids' => array_keys($art['_wh_set']),
                    ];
                }

                usort($articles, static fn ($a, $b) => $b['remaining_qty'] <=> $a['remaining_qty'] ?: strcmp($a['name'], $b['name']));

                $grpRemQty = round($group['remaining_qty'], 2);
                $grpTotVal = round($group['total_valuation'], 2);

                $groups[] = [
                    'group_key' => $group['group_key'],
                    'group_type' => $group['group_type'],
                    'stockable_type' => $group['stockable_type'],
                    'family_id' => $group['family_id'],
                    'name' => $group['name'],
                    'color' => $group['color'],
                    'unit' => $group['unit'],
                    'articles_count' => count($articles),
                    'balances_count' => $group['balances_count'],
                    'stock_in_qty' => round($group['stock_in_qty'], 2),
                    'stock_out_qty' => round($group['stock_out_qty'], 2),
                    'remaining_qty' => $grpRemQty,
                    'remaining_boxes' => round($group['remaining_boxes'], 2),
                    'weighted_avg_wap' => $grpRemQty > 0 ? round($grpTotVal / $grpRemQty, 2) : 0.0,
                    'total_valuation' => $grpTotVal,
                    'sejour_amount' => round($group['sejour_amount'], 2),
                    'articles' => $articles,
                ];
            }

            usort($groups, static fn ($a, $b) => $b['remaining_qty'] <=> $a['remaining_qty'] ?: strcmp($a['name'], $b['name']));

            $kpiRemRounded = round($kpiRemainingQty, 2);
            $kpiValRounded = round($kpiTotalValuation, 2);

            return [
                'scope' => $scope,
                'ref_date' => $refDate,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'unit' => $defaultUnit,
                'kpis' => [
                    'total_remaining_qty' => $kpiRemRounded,
                    'total_remaining_boxes' => round($kpiRemainingBoxes, 2),
                    'total_stock_in_qty' => round($kpiStockInQty, 2),
                    'total_stock_out_qty' => round($kpiStockOutQty, 2),
                    'total_valuation' => $kpiValRounded,
                    'weighted_avg_wap' => $kpiRemRounded > 0 ? round($kpiValRounded / $kpiRemRounded, 2) : 0.0,
                    'active_balances_count' => $activeBalancesCount,
                    'active_chambers_count' => count($activeChamberSet),
                    'total_sejour_amount' => round($kpiSejourAmount, 2),
                ],
                'category_counts' => $categoryCounts,
                'groups' => $groups,
            ];
        });
    }

    /**
     * 3. Tier 3 Drill-Down: Individual Balance Lots for one Article.
     */
    public function getArticleBalances(array $params): array
    {
        $scope = $this->normalizeScope($params['scope'] ?? 'company');
        $stockableType = trim((string) $params['stockable_type']);
        $stockableId = (int) $params['stockable_id'];
        $warehouseIds = $this->parseWarehouseIds($params['warehouse_ids'] ?? []);
        $clientId = !empty($params['client_id']) ? (int) $params['client_id'] : null;
        $status = $this->normalizeStatus($params['status'] ?? 'in_stock');
        $valuationMode = $this->valuation->normalizeValuationMode($params['valuation_mode'] ?? 'auto');
        $dateStart = $this->normalizeDateOrNull($params['date_start'] ?? null);
        $dateEnd = $this->normalizeDateOrNull($params['date_end'] ?? null);
        $search = trim((string) ($params['search'] ?? ''));

        if ($dateStart !== null && $dateEnd === null) {
            $dateEnd = date('Y-m-d');
        }
        $refDate = $dateEnd ?: date('Y-m-d');
        $hasRange = ($dateStart !== null && $dateEnd !== null);

        return WarehouseCacheService::remember('hub_article_balances', [
            'scope' => $scope,
            'stockable_type' => $stockableType,
            'stockable_id' => $stockableId,
            'warehouse_ids' => $warehouseIds,
            'client_id' => $clientId,
            'status' => $status,
            'valuation_mode' => $valuationMode,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'search' => $search,
        ], function () use (
            $scope,
            $stockableType,
            $stockableId,
            $warehouseIds,
            $clientId,
            $status,
            $valuationMode,
            $dateStart,
            $dateEnd,
            $refDate,
            $hasRange,
            $search
        ) {
            $allMeta = $this->valuation->loadWarehousesMeta();
            $scopedMeta = $this->resolveScopedWarehouses($allMeta, $scope, $warehouseIds, $clientId);

            if (empty($scopedMeta)) {
                return ['balances' => []];
            }

            $evaluated = $this->loadAndEvaluateBalances(
                $scopedMeta,
                $refDate,
                $hasRange ? $dateStart : null,
                $hasRange ? $dateEnd : null,
                $status,
                $valuationMode,
                $search,
                $stockableType,
                $stockableId
            );

            usort($evaluated, static fn ($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? '') ?: ($b['id'] <=> $a['id']));

            $balances = array_map(static fn (array $item) => [
                'id' => $item['id'],
                'warehouse_id' => $item['warehouse_id'],
                'warehouse_name' => $item['warehouse_name'],
                'client_name' => $item['client_name'],
                'supplier_name' => $item['supplier_name'],
                'origin_name' => $item['origin_name'],
                'fishery_name' => $item['fishery_name'],
                'lot_number' => $item['lot_number'],
                'date' => $item['date'],
                'source_type' => $item['source_type'],
                'source_id' => $item['source_id'],
                'stockable_type' => $item['stockable_type'],
                'stockable_id' => $item['stockable_id'],
                'article_name' => $item['article_name'],
                'package_type_name' => $item['package_type_name'],
                'unit' => $item['unit'],
                'initial_qty' => $item['initial_qty'],
                'exited_qty' => $item['exited_qty'],
                'remaining_qty' => $item['remaining_qty'],
                'remaining_boxes' => $item['remaining_boxes'],
                'unit_price' => $item['unit_price'],
                'configured_wap' => $item['configured_wap'],
                'is_wap_configured' => $item['is_wap_configured'],
                'wap_source' => $item['wap_source'],
                'wap_scope' => $item['wap_scope'],
                'total_valuation' => $item['total_valuation'],
                'sejour_days' => $item['sejour_days'],
                'sejour_amount' => $item['sejour_amount'],
                'status' => $item['status'],
                'operations_count' => $item['operations_count'],
            ], $evaluated);

            return [
                'balances' => $balances,
            ];
        });
    }

    /**
     * 4. Tier 4 Drill-Down: Chronological Balance Ledger & Running Balance Timeline.
     */
    public function getBalanceTimeline(int $balanceId, array $params): ?array
    {
        $exists = DB::table('warehouse_balances')
            ->where('id', $balanceId)
            ->whereNull('deleted_at')
            ->exists();

        if (!$exists) {
            return null;
        }

        $dateStart = $this->normalizeDateOrNull($params['date_start'] ?? null);
        $dateEnd = $this->normalizeDateOrNull($params['date_end'] ?? null);
        $valuationMode = $this->valuation->normalizeValuationMode($params['valuation_mode'] ?? 'auto');

        if ($dateStart !== null && $dateEnd === null) {
            $dateEnd = date('Y-m-d');
        }
        $refDate = $dateEnd ?: date('Y-m-d');

        return WarehouseCacheService::remember('hub_balance_timeline', [
            'balance_id' => $balanceId,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'valuation_mode' => $valuationMode,
        ], function () use ($balanceId, $dateStart, $dateEnd, $refDate, $valuationMode) {
            $b = DB::table('warehouse_balances')
                ->where('id', $balanceId)
                ->whereNull('deleted_at')
                ->first([
                    'id', 'warehouse_id', 'stockable_type', 'stockable_id', 'package_type_id',
                    'reception_tracking_number', 'date', 'total_weight', 'remaining_weight',
                    'package_count', 'unit_price', 'total_price', 'supplier_name',
                    'origin_name', 'fishery_name', 'client_name', 'source_type', 'source_id',
                ]);

            if (!$b) {
                return null;
            }

            $allMeta = $this->valuation->loadWarehousesMeta();
            $whId = (int) $b->warehouse_id;
            $whMeta = $allMeta[$whId] ?? [
                'id' => $whId,
                'name' => "Warehouse #{$whId}",
                'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
                'client_name' => null,
                'supplier_name' => null,
                'partner_name' => null,
                'has_sejour' => false,
                'operation_service_fee' => 0.0,
            ];

            $catalog = $this->valuation->loadStockableCatalog();
            $artInfo = $this->valuation->resolveStockableInfo((string) $b->stockable_type, (int) $b->stockable_id, $catalog);
            $cleanType = $artInfo['clean_type'];
            $isPackage = ($cleanType === 'PackageType');
            $unit = $isPackage ? 'units' : 'Kg';

            $initialQty = $isPackage ? round((float) $b->package_count, 2) : round((float) $b->total_weight, 2);
            $initialBoxes = round((float) $b->package_count, 2);
            $entryDate = $b->date ? substr((string) $b->date, 0, 10) : '';

            $ops = DB::table('warehouse_balance_operations')
                ->where('warehouse_balance_id', $balanceId)
                ->whereNull('deleted_at')
                ->orderBy('date', 'asc')
                ->orderBy('id', 'asc')
                ->get(['id', 'date', 'weight', 'unit_price', 'total_price', 'package_count', 'source_type', 'source_id', 'client_name']);

            // Compute remaining as of refDate (if date_end given) and final running qty
            $outUpToRef = 0.0;
            $outBoxesUpToRef = 0.0;
            $totalOutAll = 0.0;
            foreach ($ops as $op) {
                $opDate = $op->date ? substr((string) $op->date, 0, 10) : '';
                $opQty = $isPackage ? round((float) $op->package_count, 2) : round((float) $op->weight, 2);
                $opBoxes = $isPackage ? $opQty : round((float) $op->package_count, 2);
                $totalOutAll += $opQty;
                if ($dateEnd === null || $opDate <= $dateEnd) {
                    $outUpToRef += $opQty;
                    $outBoxesUpToRef += $opBoxes;
                }
            }

            $remainingAtRef = max(0.0, round($initialQty - $outUpToRef, 2));
            $ctx = $this->valuation->prepareValuationContext($refDate, $valuationMode, $allMeta);
            $evalRow = $this->buildEvaluationRow($b, $isPackage, $initialQty, $remainingAtRef);
            $eval = $this->valuation->evaluateRowWithContext($evalRow, $whMeta, $ctx);

            $inRangeFn = static function (string $d) use ($dateStart, $dateEnd): bool {
                if ($d === '') {
                    return false;
                }
                if ($dateStart !== null && $dateEnd !== null) {
                    return $d >= $dateStart && $d <= $dateEnd;
                }
                if ($dateStart !== null) {
                    return $d >= $dateStart;
                }
                if ($dateEnd !== null) {
                    return $d <= $dateEnd;
                }
                return true;
            };

            $runningQty = $initialQty;
            $runningBoxes = $initialBoxes;
            $entryUnitPrice = $eval['unit_price'];

            $timeline = [
                [
                    'uid' => "in-{$b->id}",
                    'id' => (int) $b->id,
                    'direction' => 'in',
                    'date' => $entryDate,
                    'source_type' => $this->cleanSourceType($b->source_type),
                    'source_id' => $b->source_id ? (int) $b->source_id : null,
                    'partner_name' => $b->supplier_name ?: ($whMeta['partner_name'] ?? null),
                    'qty' => $initialQty,
                    'boxes' => $initialBoxes,
                    'unit' => $unit,
                    'unit_price' => $entryUnitPrice,
                    'total_price' => round($initialQty * $entryUnitPrice, 2),
                    'running_qty' => $runningQty,
                    'running_boxes' => $runningBoxes,
                    'in_selected_range' => $inRangeFn($entryDate),
                ],
            ];

            foreach ($ops as $op) {
                $opDate = $op->date ? substr((string) $op->date, 0, 10) : '';
                $opQty = $isPackage ? round((float) $op->package_count, 2) : round((float) $op->weight, 2);
                $opBoxes = $isPackage ? $opQty : round((float) $op->package_count, 2);

                $runningQty = max(0.0, round($runningQty - $opQty, 2));
                $runningBoxes = max(0.0, round($runningBoxes - $opBoxes, 2));

                if ($eval['is_wap_configured']) {
                    $opUnitPrice = (float) $eval['configured_wap'];
                    $opTotalPrice = round($opQty * $opUnitPrice, 2);
                } else {
                    $rawOpUnit = (float) ($op->unit_price ?? 0);
                    $opUnitPrice = $rawOpUnit > 0 ? round($rawOpUnit, 2) : $eval['unit_price'];
                    $rawOpTotal = (float) ($op->total_price ?? 0);
                    $opTotalPrice = $rawOpTotal > 0 ? round($rawOpTotal, 2) : round($opQty * $opUnitPrice, 2);
                }

                $timeline[] = [
                    'uid' => "out-{$op->id}",
                    'id' => (int) $op->id,
                    'direction' => 'out',
                    'date' => $opDate,
                    'source_type' => $this->cleanSourceType($op->source_type),
                    'source_id' => $op->source_id ? (int) $op->source_id : null,
                    'partner_name' => $op->client_name ?: ($whMeta['client_name'] ?? null),
                    'qty' => $opQty,
                    'boxes' => $opBoxes,
                    'unit' => $unit,
                    'unit_price' => $opUnitPrice,
                    'total_price' => $opTotalPrice,
                    'running_qty' => $runningQty,
                    'running_boxes' => $runningBoxes,
                    'in_selected_range' => $inRangeFn($opDate),
                ];
            }

            $pkgId = $b->package_type_id ? (int) $b->package_type_id : 1;
            $pkgInfo = $catalog['package'][$pkgId] ?? null;
            $pkgSize = $pkgInfo ? (float) ($pkgInfo['size'] ?? 20.0) : 20.0;
            $remainingBoxes = $this->computeRemainingBoxes(
                $isPackage,
                $initialQty,
                $remainingAtRef,
                $initialBoxes,
                $outBoxesUpToRef,
                $outUpToRef,
                $pkgSize
            );

            return [
                'balance_id' => (int) $b->id,
                'warehouse_id' => $whId,
                'warehouse_name' => $whMeta['name'],
                'article_name' => $artInfo['name'],
                'stockable_type' => $cleanType,
                'stockable_id' => (int) $b->stockable_id,
                'lot_number' => WarehouseController::cleanLotNumber($b->reception_tracking_number),
                'date' => $entryDate,
                'unit' => $unit,
                'initial_qty' => $initialQty,
                'initial_boxes' => $initialBoxes,
                'total_out_qty' => round($totalOutAll, 2),
                'remaining_qty' => $remainingAtRef,
                'remaining_boxes' => $remainingBoxes,
                'effective_wap' => $eval['unit_price'],
                'configured_wap' => $eval['configured_wap'],
                'is_wap_configured' => $eval['is_wap_configured'],
                'wap_source' => $eval['wap_source'],
                'wap_scope' => $eval['wap_scope'],
                'total_valuation' => $eval['total_price'],
                'timeline' => $timeline,
            ];
        });
    }

    /**
     * 5. Statistics Over Time (Period Stock-In / Stock-Out Flow, Value Series, & Operations Ledger).
     */
    public function getStatistics(array $params): array
    {
        $scope = $this->normalizeScope($params['scope'] ?? 'company');
        $warehouseIds = $this->parseWarehouseIds($params['warehouse_ids'] ?? []);
        $articleCategory = $this->normalizeCategory($params['article_category'] ?? 'all');
        $clientId = !empty($params['client_id']) ? (int) $params['client_id'] : null;
        $valuationMode = $this->valuation->normalizeValuationMode($params['valuation_mode'] ?? 'auto');
        $dateStart = $this->normalizeDateOrNull($params['date_start'] ?? null) ?? Carbon::now()->subDays(30)->toDateString();
        $dateEnd = $this->normalizeDateOrNull($params['date_end'] ?? null) ?? Carbon::now()->toDateString();

        $rawGranularity = strtolower(trim((string) ($params['granularity'] ?? 'daily')));
        $granularity = match ($rawGranularity) {
            'week', 'weekly' => 'weekly',
            'month', 'monthly' => 'monthly',
            'year', 'yearly' => 'yearly',
            default => 'daily',
        };

        $rawDirection = strtolower(trim((string) ($params['direction'] ?? 'all')));
        $direction = in_array($rawDirection, ['all', 'in', 'out'], true) ? $rawDirection : 'all';
        $search = trim((string) ($params['search'] ?? ''));
        $defaultUnit = $scope === 'packaging' ? 'units' : 'Kg';

        return WarehouseCacheService::remember('hub_statistics', [
            'scope' => $scope,
            'warehouse_ids' => $warehouseIds,
            'article_category' => $articleCategory,
            'client_id' => $clientId,
            'valuation_mode' => $valuationMode,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'granularity' => $granularity,
            'direction' => $direction,
            'search' => $search,
        ], function () use (
            $scope,
            $warehouseIds,
            $articleCategory,
            $clientId,
            $valuationMode,
            $dateStart,
            $dateEnd,
            $granularity,
            $direction,
            $search,
            $defaultUnit
        ) {
            $allMeta = $this->valuation->loadWarehousesMeta();
            $scopedMeta = $this->resolveScopedWarehouses($allMeta, $scope, $warehouseIds, $clientId);
            $scopedWhIds = array_keys($scopedMeta);

            if (empty($scopedWhIds)) {
                return [
                    'scope' => $scope,
                    'date_start' => $dateStart,
                    'date_end' => $dateEnd,
                    'granularity' => $granularity,
                    'direction' => $direction,
                    'unit' => $defaultUnit,
                    'summary' => [
                        'total_in_qty' => 0.0,
                        'total_out_qty' => 0.0,
                        'net_qty' => 0.0,
                        'total_in_price' => 0.0,
                        'total_out_price' => 0.0,
                        'net_price' => 0.0,
                        'operations_count' => 0,
                    ],
                    'series' => [],
                    'operations' => [],
                    'operations_truncated' => false,
                    'total_operations_count' => 0,
                ];
            }

            $catalog = $this->valuation->loadStockableCatalog();
            $ctx = $this->valuation->prepareValuationContext($dateEnd, $valuationMode, $allMeta);
            $dateEndUpper = $this->valuation->dateUpperBound($dateEnd);
            $searchNeedle = $search !== '' ? mb_strtolower($search) : null;
            $typeVariants = $articleCategory !== 'all' ? $this->expandMorphVariants($articleCategory) : [];

            $inRows = collect();
            if ($direction === 'all' || $direction === 'in') {
                $inQuery = DB::table('warehouse_balances as wb')
                    ->where('wb.warehouse_operation', 'stock_in')
                    ->whereNull('wb.deleted_at')
                    ->whereIn('wb.warehouse_id', $scopedWhIds)
                    ->where('wb.date', '>=', $dateStart)
                    ->where('wb.date', '<=', $dateEndUpper);

                if (!empty($typeVariants)) {
                    $inQuery->whereIn('wb.stockable_type', $typeVariants);
                }

                $inRows = $inQuery->get([
                    'wb.id',
                    'wb.id as balance_id',
                    'wb.date',
                    'wb.warehouse_id',
                    'wb.stockable_type',
                    'wb.stockable_id',
                    'wb.reception_tracking_number',
                    'wb.source_type',
                    'wb.source_id',
                    'wb.total_weight',
                    'wb.package_count',
                    'wb.unit_price',
                    'wb.total_price',
                    'wb.supplier_name',
                    'wb.client_name',
                ]);
            }

            $outRows = collect();
            if ($direction === 'all' || $direction === 'out') {
                $outQuery = DB::table('warehouse_balance_operations as wbo')
                    ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
                    ->where('wb.warehouse_operation', 'stock_in')
                    ->whereNull('wbo.deleted_at')
                    ->whereNull('wb.deleted_at')
                    ->whereIn('wb.warehouse_id', $scopedWhIds)
                    ->where('wbo.date', '>=', $dateStart)
                    ->where('wbo.date', '<=', $dateEndUpper);

                if (!empty($typeVariants)) {
                    $outQuery->whereIn('wb.stockable_type', $typeVariants);
                }

                $outRows = $outQuery->get([
                    'wbo.id',
                    'wbo.warehouse_balance_id as balance_id',
                    'wbo.date',
                    'wb.warehouse_id',
                    'wb.stockable_type',
                    'wb.stockable_id',
                    'wb.reception_tracking_number',
                    'wbo.source_type',
                    'wbo.source_id',
                    'wbo.weight',
                    'wbo.package_count',
                    'wbo.unit_price',
                    'wbo.total_price',
                    'wb.total_weight as parent_total_weight',
                    'wb.package_count as parent_package_count',
                    'wb.unit_price as parent_unit_price',
                    'wb.total_price as parent_total_price',
                    'wb.supplier_name',
                    'wbo.client_name',
                ]);
            }

            $totalInQty = 0.0;
            $totalOutQty = 0.0;
            $totalInPrice = 0.0;
            $totalOutPrice = 0.0;
            $operationsCount = 0;
            $seriesMap = [];
            $operations = [];
            $dateBucketCache = [];

            $resolveBucket = static function (string $d) use ($granularity, &$dateBucketCache): string {
                if ($d === '') {
                    return '1970-01-01';
                }
                if (isset($dateBucketCache[$d])) {
                    return $dateBucketCache[$d];
                }
                if ($granularity === 'yearly') {
                    return $dateBucketCache[$d] = substr($d, 0, 4) . '-01-01';
                }
                if ($granularity === 'monthly') {
                    return $dateBucketCache[$d] = substr($d, 0, 7) . '-01';
                }
                if ($granularity === 'weekly') {
                    $ts = strtotime($d . ' 00:00:00 UTC');
                    if ($ts !== false) {
                        $dow = (int) gmdate('N', $ts);
                        return $dateBucketCache[$d] = gmdate('Y-m-d', $ts - (($dow - 1) * 86400));
                    }
                }
                return $dateBucketCache[$d] = $d;
            };

            $processRow = function (object $row, bool $isIn) use (
                &$totalInQty,
                &$totalOutQty,
                &$totalInPrice,
                &$totalOutPrice,
                &$operationsCount,
                &$seriesMap,
                &$operations,
                $scopedMeta,
                $catalog,
                &$ctx,
                $searchNeedle,
                $resolveBucket,
                $granularity
            ): void {
                $whId = (int) $row->warehouse_id;
                $whMeta = $scopedMeta[$whId] ?? null;
                if (!$whMeta) {
                    return;
                }

                $artInfo = $this->valuation->resolveStockableInfo((string) $row->stockable_type, (int) $row->stockable_id, $catalog);
                $cleanType = $artInfo['clean_type'];
                $isPackage = ($cleanType === 'PackageType');
                $unit = $isPackage ? 'units' : 'Kg';
                $lotNumber = WarehouseController::cleanLotNumber($row->reception_tracking_number);

                $partnerName = $isIn
                    ? ($row->supplier_name ?: ($whMeta['partner_name'] ?? null))
                    : ($row->client_name ?: ($whMeta['client_name'] ?? $whMeta['partner_name'] ?? null));

                if ($searchNeedle !== null) {
                    $haystack = mb_strtolower(implode(' ', array_filter([
                        $whMeta['name'],
                        $artInfo['name'],
                        $lotNumber,
                        $partnerName,
                        $this->cleanSourceType($row->source_type),
                    ])));
                    if (!str_contains($haystack, $searchNeedle)) {
                        return;
                    }
                }

                $qty = $isIn
                    ? ($isPackage ? round((float) $row->package_count, 2) : round((float) $row->total_weight, 2))
                    : ($isPackage ? round((float) $row->package_count, 2) : round((float) $row->weight, 2));
                $boxes = $isPackage ? $qty : round((float) $row->package_count, 2);
                $opDate = $row->date ? substr((string) $row->date, 0, 10) : '';

                // Evaluate live WAP via WarehouseValuationService
                $evalRow = (object) [
                    'stockable_type' => $row->stockable_type,
                    'stockable_id' => $row->stockable_id,
                    'date' => $opDate,
                    'total_weight' => $qty,
                    'remaining_weight' => $qty,
                    'unit_price' => (float) ($row->unit_price ?? 0) ?: (float) ($row->parent_unit_price ?? 0),
                    'total_price' => (float) ($row->total_price ?? 0),
                ];

                if (!$isIn && (float) $row->total_price <= 0 && (float) ($row->unit_price ?? 0) <= 0) {
                    $parentInit = $isPackage ? (float) ($row->parent_package_count ?? 0) : (float) ($row->parent_total_weight ?? 0);
                    $parentTot = (float) ($row->parent_total_price ?? 0);
                    if ($parentInit > 0 && $parentTot > 0) {
                        $evalRow->unit_price = round($parentTot / $parentInit, 4);
                    }
                }

                $eval = $this->valuation->evaluateRowWithContext($evalRow, $whMeta, $ctx);
                $unitPrice = $eval['unit_price'];
                $totalPrice = $eval['total_price'];

                $operationsCount++;
                $bucket = $resolveBucket($opDate);
                if (!isset($seriesMap[$bucket])) {
                    $seriesMap[$bucket] = [
                        'bucket' => $bucket,
                        'label' => $granularity === 'yearly' ? substr($bucket, 0, 4) : ($granularity === 'monthly' ? substr($bucket, 0, 7) : $bucket),
                        'in_qty' => 0.0,
                        'out_qty' => 0.0,
                        'net_qty' => 0.0,
                        'in_price' => 0.0,
                        'out_price' => 0.0,
                    ];
                }

                if ($isIn) {
                    $totalInQty += $qty;
                    $totalInPrice += $totalPrice;
                    $seriesMap[$bucket]['in_qty'] += $qty;
                    $seriesMap[$bucket]['in_price'] += $totalPrice;
                } else {
                    $totalOutQty += $qty;
                    $totalOutPrice += $totalPrice;
                    $seriesMap[$bucket]['out_qty'] += $qty;
                    $seriesMap[$bucket]['out_price'] += $totalPrice;
                }

                $operations[] = [
                    'uid' => ($isIn ? 'in-' : 'out-') . (int) $row->id,
                    'balance_id' => (int) $row->balance_id,
                    'direction' => $isIn ? 'in' : 'out',
                    'date' => $opDate,
                    'warehouse_id' => $whId,
                    'warehouse_name' => $whMeta['name'],
                    'source_type' => $this->cleanSourceType($row->source_type),
                    'source_id' => $row->source_id ? (int) $row->source_id : null,
                    'article_name' => $artInfo['name'],
                    'stockable_type' => $cleanType,
                    'lot_number' => $lotNumber,
                    'partner_name' => $partnerName,
                    'qty' => $qty,
                    'boxes' => $boxes,
                    'unit' => $unit,
                    'unit_price' => $unitPrice,
                    'total_price' => $totalPrice,
                    '_sort_id' => (int) $row->id,
                ];
            };

            foreach ($inRows as $r) {
                $processRow($r, true);
            }
            foreach ($outRows as $r) {
                $processRow($r, false);
            }

            ksort($seriesMap);
            $series = [];
            foreach ($seriesMap as $pt) {
                $inQ = round($pt['in_qty'], 2);
                $outQ = round($pt['out_qty'], 2);
                $series[] = [
                    'bucket' => $pt['bucket'],
                    'label' => $pt['label'],
                    'in_qty' => $inQ,
                    'out_qty' => $outQ,
                    'net_qty' => round($inQ - $outQ, 2),
                    'in_price' => round($pt['in_price'], 2),
                    'out_price' => round($pt['out_price'], 2),
                ];
            }

            usort($operations, static function ($a, $b) {
                $cmp = strcmp($b['date'], $a['date']);
                if ($cmp !== 0) {
                    return $cmp;
                }
                return $b['_sort_id'] <=> $a['_sort_id'];
            });

            $totalOperationsCount = count($operations);
            $truncated = $totalOperationsCount > self::MAX_STATISTICS_OPERATIONS;
            $slicedOps = array_slice($operations, 0, self::MAX_STATISTICS_OPERATIONS);
            $slicedOps = array_map(static function (array $op) {
                unset($op['_sort_id']);
                return $op;
            }, $slicedOps);

            $inQtyR = round($totalInQty, 2);
            $outQtyR = round($totalOutQty, 2);
            $inPriceR = round($totalInPrice, 2);
            $outPriceR = round($totalOutPrice, 2);

            return [
                'scope' => $scope,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'granularity' => $granularity,
                'direction' => $direction,
                'unit' => $defaultUnit,
                'summary' => [
                    'total_in_qty' => $inQtyR,
                    'total_out_qty' => $outQtyR,
                    'net_qty' => round($inQtyR - $outQtyR, 2),
                    'total_in_price' => $inPriceR,
                    'total_out_price' => $outPriceR,
                    'net_price' => round($inPriceR - $outPriceR, 2),
                    'operations_count' => $operationsCount,
                ],
                'series' => $series,
                'operations' => $slicedOps,
                'operations_truncated' => $truncated,
                'total_operations_count' => $totalOperationsCount,
            ];
        });
    }

    /**
     * Load stock_in balances up to $refDate, aggregate warehouse_balance_operations in SQL,
     * reconstruct historical remaining quantities & dual-UOM, filter by date-range / status / search,
     * and evaluate live WAP & Séjour via WarehouseValuationService.
     *
     * @param  array<int, array<string, mixed>> $scopedMeta
     * @return array<int, array<string, mixed>>
     */
    protected function loadAndEvaluateBalances(
        array $scopedMeta,
        string $refDate,
        ?string $dateStart,
        ?string $dateEnd,
        string $status,
        string $valuationMode,
        string $search,
        ?string $onlyStockableType = null,
        ?int $onlyStockableId = null
    ): array {
        $scopedWhIds = array_keys($scopedMeta);
        if (empty($scopedWhIds)) {
            return [];
        }

        $hasRange = ($dateStart !== null && $dateEnd !== null);
        $refDateUpper = $this->valuation->dateUpperBound($refDate);
        $typeVariants = $onlyStockableType ? $this->expandMorphVariants($onlyStockableType) : [];

        // 1. Grouped SQL aggregation of operations (zero N+1!)
        $opAggQuery = DB::table('warehouse_balance_operations as wbo')
            ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereNull('wb.deleted_at')
            ->whereNull('wbo.deleted_at')
            ->whereIn('wb.warehouse_id', $scopedWhIds)
            ->where('wb.date', '<=', $refDateUpper)
            ->where('wbo.date', '<=', $refDateUpper)
            ->groupBy('wbo.warehouse_balance_id');

        if (!empty($typeVariants) && $onlyStockableId !== null) {
            $opAggQuery->whereIn('wb.stockable_type', $typeVariants)
                ->where('wb.stockable_id', $onlyStockableId);
        }

        if ($hasRange) {
            $opAggQuery->selectRaw(
                'wbo.warehouse_balance_id,
                 COALESCE(SUM(wbo.weight), 0) as out_weight_before_ref,
                 COALESCE(SUM(wbo.package_count), 0) as out_packages_before_ref,
                 COUNT(wbo.id) as ops_before_ref,
                 COALESCE(SUM(CASE WHEN wbo.date >= ? AND wbo.date <= ? THEN wbo.weight ELSE 0 END), 0) as out_weight_in_range,
                 COALESCE(SUM(CASE WHEN wbo.date >= ? AND wbo.date <= ? THEN wbo.package_count ELSE 0 END), 0) as out_packages_in_range,
                 SUM(CASE WHEN wbo.date >= ? AND wbo.date <= ? THEN 1 ELSE 0 END) as ops_in_range',
                [$dateStart, $refDateUpper, $dateStart, $refDateUpper, $dateStart, $refDateUpper]
            );
        } else {
            $opAggQuery->selectRaw(
                'wbo.warehouse_balance_id,
                 COALESCE(SUM(wbo.weight), 0) as out_weight_before_ref,
                 COALESCE(SUM(wbo.package_count), 0) as out_packages_before_ref,
                 COUNT(wbo.id) as ops_before_ref'
            );
        }

        $opAggMap = [];
        foreach ($opAggQuery->get() as $agg) {
            $opAggMap[(int) $agg->warehouse_balance_id] = $agg;
        }

        // 2. Single-pass slim balance query
        $balQuery = DB::table('warehouse_balances as wb')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereNull('wb.deleted_at')
            ->whereIn('wb.warehouse_id', $scopedWhIds)
            ->where('wb.date', '<=', $refDateUpper);

        if (!empty($typeVariants) && $onlyStockableId !== null) {
            $balQuery->whereIn('wb.stockable_type', $typeVariants)
                ->where('wb.stockable_id', $onlyStockableId);
        }

        $rows = $balQuery->get([
            'wb.id',
            'wb.warehouse_id',
            'wb.stockable_type',
            'wb.stockable_id',
            'wb.package_type_id',
            'wb.reception_tracking_number',
            'wb.date',
            'wb.total_weight',
            'wb.remaining_weight',
            'wb.package_count',
            'wb.unit_price',
            'wb.total_price',
            'wb.supplier_name',
            'wb.origin_name',
            'wb.fishery_name',
            'wb.client_name',
            'wb.source_type',
            'wb.source_id',
        ]);

        $allMeta = $this->valuation->loadWarehousesMeta();
        $catalog = $this->valuation->loadStockableCatalog();
        $ctx = $this->valuation->prepareValuationContext($refDate, $valuationMode, $allMeta);
        $searchNeedle = $search !== '' ? mb_strtolower($search) : null;

        $results = [];

        foreach ($rows as $b) {
            $whId = (int) $b->warehouse_id;
            $whMeta = $scopedMeta[$whId] ?? null;
            if (!$whMeta) {
                continue;
            }

            $artInfo = $this->valuation->resolveStockableInfo((string) $b->stockable_type, (int) $b->stockable_id, $catalog);
            $cleanType = $artInfo['clean_type'];
            $isPackage = ($cleanType === 'PackageType');
            $unit = $isPackage ? 'units' : 'Kg';

            $opInfo = $opAggMap[(int) $b->id] ?? null;
            $entryDate = $b->date ? substr((string) $b->date, 0, 10) : '';

            if ($isPackage) {
                $initialQty = round((float) $b->package_count, 2);
                $outBeforeRef = round((float) ($opInfo->out_packages_before_ref ?? 0), 2);
                $outInRange = $hasRange ? round((float) ($opInfo->out_packages_in_range ?? 0), 2) : $outBeforeRef;
            } else {
                $initialQty = round((float) $b->total_weight, 2);
                $outBeforeRef = round((float) ($opInfo->out_weight_before_ref ?? 0), 2);
                $outInRange = $hasRange ? round((float) ($opInfo->out_weight_in_range ?? 0), 2) : $outBeforeRef;
            }

            $remainingQty = max(0.0, round($initialQty - $outBeforeRef, 2));
            $opsInRange = $hasRange ? (int) ($opInfo->ops_in_range ?? 0) : (int) ($opInfo->ops_before_ref ?? 0);

            if ($hasRange) {
                $entryInRange = ($entryDate >= $dateStart && $entryDate <= $dateEnd);
                if (!$entryInRange && $opsInRange === 0 && $remainingQty <= 0) {
                    continue;
                }
                $stockInQty = $entryInRange ? $initialQty : 0.0;
                $stockOutQty = $outInRange;
            } else {
                $stockInQty = $initialQty;
                $stockOutQty = $outBeforeRef;
            }

            $lotStatus = 'in_stock';
            if ($remainingQty <= 0) {
                $lotStatus = 'depleted';
            } elseif ($remainingQty < $initialQty) {
                $lotStatus = 'partially_out';
            }

            if ($status === 'in_stock' && $remainingQty <= 0) {
                continue;
            }
            if ($status === 'partially_out' && !($remainingQty > 0 && $remainingQty < $initialQty)) {
                continue;
            }
            if ($status === 'depleted' && $remainingQty > 0) {
                continue;
            }

            $lotNumber = WarehouseController::cleanLotNumber($b->reception_tracking_number);

            if ($searchNeedle !== null) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $whMeta['name'],
                    $whMeta['client_name'],
                    $whMeta['supplier_name'],
                    $artInfo['name'],
                    $artInfo['name_fr'],
                    $artInfo['family_name'],
                    $lotNumber,
                    $b->supplier_name,
                    $b->client_name,
                    $b->origin_name,
                    $b->fishery_name,
                ])));
                if (!str_contains($haystack, $searchNeedle)) {
                    continue;
                }
            }

            $pkgId = $b->package_type_id ? (int) $b->package_type_id : 1;
            $pkgInfo = $catalog['package'][$pkgId] ?? null;
            $pkgName = $pkgInfo ? ($pkgInfo['name'] ?? "Caisse {$pkgId}") : "Caisse {$pkgId}";
            $pkgSize = $pkgInfo ? (float) ($pkgInfo['size'] ?? 20.0) : 20.0;

            $initBoxes = (float) ($b->package_count ?? 0);
            $outBoxesBeforeRef = (float) ($opInfo->out_packages_before_ref ?? 0);
            $remainingBoxes = $this->computeRemainingBoxes(
                $isPackage,
                $initialQty,
                $remainingQty,
                $initBoxes,
                $outBoxesBeforeRef,
                $outBeforeRef,
                $pkgSize
            );

            $evalRow = $this->buildEvaluationRow($b, $isPackage, $initialQty, $remainingQty);
            $eval = $this->valuation->evaluateRowWithContext($evalRow, $whMeta, $ctx);

            $results[] = [
                'id' => (int) $b->id,
                'warehouse_id' => $whId,
                'warehouse_name' => $whMeta['name'],
                'client_name' => $whMeta['client_name'] ?: ($b->client_name ?: null),
                'supplier_name' => $b->supplier_name ?: ($whMeta['supplier_name'] ?: null),
                'origin_name' => $b->origin_name ?: null,
                'fishery_name' => $b->fishery_name ?: null,
                'lot_number' => $lotNumber,
                'date' => $entryDate,
                'source_type' => $this->cleanSourceType($b->source_type),
                'source_id' => $b->source_id ? (int) $b->source_id : null,
                'stockable_type' => $cleanType,
                'stockable_id' => (int) $b->stockable_id,
                'article_name' => $artInfo['name'],
                'family_name' => $artInfo['family_name'],
                'family_color' => $artInfo['family_color'],
                'process' => $artInfo['process'],
                'package_type_name' => $pkgName,
                'unit' => $unit,
                'initial_qty' => $initialQty,
                'exited_qty' => $outBeforeRef,
                'stock_in_qty' => $stockInQty,
                'stock_out_qty' => $stockOutQty,
                'remaining_qty' => $remainingQty,
                'remaining_boxes' => $remainingBoxes,
                'unit_price' => $eval['unit_price'],
                'historical_unit_price' => $eval['historical_unit_price'],
                'configured_wap' => $eval['configured_wap'],
                'is_wap_configured' => $eval['is_wap_configured'],
                'wap_source' => $eval['wap_source'],
                'wap_scope' => $eval['wap_scope'],
                'wap_date_start' => $eval['wap_date_start'],
                'wap_date_end' => $eval['wap_date_end'],
                'total_valuation' => $eval['total_price'],
                'sejour_days' => $eval['sejour_days'],
                'sejour_amount' => $eval['sejour_amount'],
                'status' => $lotStatus,
                'operations_count' => (int) ($opInfo->ops_before_ref ?? 0),
            ];
        }

        return $results;
    }

    protected function buildEvaluationRow(object $b, bool $isPackage, float $initialQty, float $remainingQty): object
    {
        return (object) [
            'stockable_type' => $b->stockable_type,
            'stockable_id' => $b->stockable_id,
            'date' => $b->date,
            'total_weight' => $isPackage ? $initialQty : (float) $b->total_weight,
            'remaining_weight' => $remainingQty,
            'unit_price' => (float) ($b->unit_price ?? 0),
            'total_price' => (float) ($b->total_price ?? 0),
        ];
    }

    protected function computeRemainingBoxes(
        bool $isPackage,
        float $initialQty,
        float $remainingQty,
        float $initBoxes,
        float $outBoxesBeforeRef,
        float $outBeforeRef,
        float $pkgSize
    ): float {
        if ($remainingQty <= 0) {
            return 0.0;
        }
        if ($isPackage) {
            return round($remainingQty, 2);
        }
        if ($initBoxes > 0) {
            if ($outBoxesBeforeRef > 0) {
                return max(0.0, round($initBoxes - $outBoxesBeforeRef, 2));
            }
            if ($initialQty > 0 && $outBeforeRef > 0) {
                return round($initBoxes * ($remainingQty / $initialQty), 2);
            }
            return round($initBoxes, 2);
        }
        if ($pkgSize > 0) {
            return round($remainingQty / $pkgSize, 2);
        }
        return 0.0;
    }

    /**
     * @return array<int, string>
     */
    protected function expandMorphVariants(string $cleanType): array
    {
        return array_values(array_unique([
            $cleanType,
            'App\\Models\\' . $cleanType,
        ]));
    }

    protected function cleanSourceType(?string $sourceType): string
    {
        $st = trim((string) ($sourceType ?? ''));
        if ($st === '') {
            return 'Manual';
        }
        return class_basename($st) ?: 'Manual';
    }

    protected function formatInventoryTracking(?string $raw, int $inventoryId): string
    {
        if (is_string($raw) && $raw !== '') {
            if (str_starts_with($raw, '[')) {
                $arr = json_decode($raw, true);
                if (is_array($arr) && !empty($arr)) {
                    return implode(', ', array_filter(array_map('trim', $arr)));
                }
            } else {
                $clean = trim(str_replace(['"', "'", '[', ']'], '', $raw));
                if ($clean !== '') {
                    return $clean;
                }
            }
        }
        return "INV-{$inventoryId}";
    }

    protected function emptyOverviewPayload(
        string $scope,
        string $refDate,
        ?string $dateStart,
        ?string $dateEnd,
        string $unit
    ): array {
        return [
            'scope' => $scope,
            'ref_date' => $refDate,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'unit' => $unit,
            'kpis' => [
                'total_remaining_qty' => 0.0,
                'total_remaining_boxes' => 0.0,
                'total_stock_in_qty' => 0.0,
                'total_stock_out_qty' => 0.0,
                'total_valuation' => 0.0,
                'weighted_avg_wap' => 0.0,
                'active_balances_count' => 0,
                'active_chambers_count' => 0,
                'total_sejour_amount' => 0.0,
            ],
            'category_counts' => [
                'all' => 0,
                'FishType' => 0,
                'GuanoType' => 0,
                'PackageType' => 0,
            ],
            'groups' => [],
        ];
    }

    /**
     * 6. Article WAP Evolution History & Configured Rules Overlay.
     */
    public function getArticleWapHistory(array $params): array
    {
        $cleanType = $this->normalizeStockableType((string) ($params['stockable_type'] ?? '')) ?? 'FishType';
        $stockableId = (int) ($params['stockable_id'] ?? 0);
        $scope = $this->normalizeScopeWithAll($params['scope'] ?? 'all');
        $warehouseIds = $this->parseWarehouseIds($params['warehouse_ids'] ?? []);
        $clientId = !empty($params['client_id']) ? (int) $params['client_id'] : null;
        $dateStart = $this->normalizeDateOrNull($params['date_start'] ?? null) ?? Carbon::now()->subMonths(12)->startOfMonth()->toDateString();
        $dateEnd = $this->normalizeDateOrNull($params['date_end'] ?? null) ?? Carbon::now()->toDateString();
        if ($dateStart > $dateEnd) {
            [$dateStart, $dateEnd] = [$dateEnd, $dateStart];
        }
        $granularity = $this->normalizeGranularity($params['granularity'] ?? 'monthly', 'monthly');

        return WarehouseCacheService::remember('hub_article_wap_history', [
            'stockable_type' => $cleanType,
            'stockable_id' => $stockableId,
            'scope' => $scope,
            'warehouse_ids' => $warehouseIds,
            'client_id' => $clientId,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'granularity' => $granularity,
        ], function () use ($cleanType, $stockableId, $scope, $warehouseIds, $clientId, $dateStart, $dateEnd, $granularity) {
            $catalog = $this->valuation->loadStockableCatalog();
            $artInfo = $this->valuation->resolveStockableInfo($cleanType, $stockableId, $catalog);
            $isPackage = ($cleanType === 'PackageType');
            $unit = $isPackage ? 'units' : 'Kg';

            $articlePayload = [
                'stockable_type' => $cleanType,
                'stockable_id' => $stockableId,
                'name' => $artInfo['name'],
                'family_name' => $artInfo['family_name'],
                'process' => $artInfo['process'],
                'unit' => $unit,
            ];

            $allMeta = $this->valuation->loadWarehousesMeta();
            $scopedMeta = $this->resolveScopedWarehouses($allMeta, $scope, $warehouseIds, $clientId);
            $scopedWhIds = array_keys($scopedMeta);

            // Preload FishTypeWap rules once for FishType
            $fishRules = ($cleanType === 'FishType' && $stockableId > 0)
                ? FishTypeWap::where('fish_type_id', $stockableId)
                    ->orderBy('date_start', 'desc')
                    ->orderBy('id', 'desc')
                    ->get()
                : collect();

            if (count($warehouseIds) === 1 && isset($allMeta[$warehouseIds[0]])) {
                $ruleWarehouseId = $warehouseIds[0];
                $includeGlobal = ($allMeta[$ruleWarehouseId]['stock_type'] ?? Warehouse::STOCK_TYPE_COMPANY) === Warehouse::STOCK_TYPE_COMPANY;
            } elseif ($scope === 'client' || $clientId !== null) {
                $ruleWarehouseId = count($scopedWhIds) === 1 ? $scopedWhIds[0] : null;
                $includeGlobal = false;
            } else {
                $ruleWarehouseId = count($scopedWhIds) === 1 ? $scopedWhIds[0] : null;
                $includeGlobal = true;
            }

            $hasConfiguredRules = $fishRules->contains(static function ($rule) use ($includeGlobal, $scopedWhIds): bool {
                if ($rule->warehouse_id === null) {
                    return $includeGlobal;
                }
                return in_array((int) $rule->warehouse_id, $scopedWhIds, true);
            });

            $today = date('Y-m-d');
            $summaryEndDate = $dateEnd > $today ? $today : $dateEnd;

            if (empty($scopedWhIds) || $stockableId <= 0) {
                $latestRule = ($cleanType === 'FishType' && $fishRules->isNotEmpty())
                    ? FishTypeWap::resolveRuleFromCollection($fishRules, $stockableId, $ruleWarehouseId, $summaryEndDate, 'auto', $includeGlobal)
                    : null;

                return [
                    'article' => $articlePayload,
                    'granularity' => $granularity,
                    'date_start' => $dateStart,
                    'date_end' => $dateEnd,
                    'scope' => $scope,
                    'summary' => [
                        'current_wap' => $latestRule ? round((float) $latestRule->wap, 2) : null,
                        'period_wap' => null,
                        'min_wap' => null,
                        'max_wap' => null,
                        'trend_pct' => null,
                        'total_qty' => 0.0,
                        'total_price' => 0.0,
                        'operations_count' => 0,
                        'has_configured_rules' => $hasConfiguredRules,
                    ],
                    'series' => [],
                ];
            }

            $typeVariants = $this->expandMorphVariants($cleanType);
            $dateEndUpper = $this->valuation->dateUpperBound($dateEnd);

            $inRows = DB::table('warehouse_balances as wb')
                ->where('wb.warehouse_operation', 'stock_in')
                ->whereNull('wb.deleted_at')
                ->whereIn('wb.warehouse_id', $scopedWhIds)
                ->whereIn('wb.stockable_type', $typeVariants)
                ->where('wb.stockable_id', $stockableId)
                ->where('wb.date', '>=', $dateStart)
                ->where('wb.date', '<=', $dateEndUpper)
                ->get([
                    'wb.id',
                    'wb.date',
                    'wb.total_weight',
                    'wb.package_count',
                    'wb.unit_price',
                    'wb.total_price',
                ]);

            $outRows = DB::table('warehouse_balance_operations as wbo')
                ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
                ->where('wb.warehouse_operation', 'stock_in')
                ->whereNull('wbo.deleted_at')
                ->whereNull('wb.deleted_at')
                ->whereIn('wb.warehouse_id', $scopedWhIds)
                ->whereIn('wb.stockable_type', $typeVariants)
                ->where('wb.stockable_id', $stockableId)
                ->where('wbo.date', '>=', $dateStart)
                ->where('wbo.date', '<=', $dateEndUpper)
                ->get([
                    'wbo.id',
                    'wbo.date',
                    'wbo.weight',
                    'wbo.package_count',
                    'wbo.unit_price',
                    'wbo.total_price',
                    'wbo.wap_override',
                    'wb.unit_price as balance_unit_price',
                ]);

            $bucketsMap = [];
            $dateBucketCache = [];
            $totalQty = 0.0;
            $totalPrice = 0.0;
            $totalPricedQty = 0.0;
            $totalPricedValue = 0.0;
            $totalOpsCount = 0;

            $ensureBucket = function (string $dateStr) use ($granularity, &$bucketsMap, &$dateBucketCache): string {
                if (!isset($dateBucketCache[$dateStr])) {
                    $dateBucketCache[$dateStr] = $this->resolveBucketKeyAndLabel($dateStr, $granularity);
                }
                $info = $dateBucketCache[$dateStr];
                $bucketKey = $info['bucket'];

                if (!isset($bucketsMap[$bucketKey])) {
                    $bucketsMap[$bucketKey] = [
                        'bucket' => $bucketKey,
                        'label' => $info['label'],
                        'qty' => 0.0,
                        'total_price' => 0.0,
                        'priced_qty' => 0.0,
                        'priced_value' => 0.0,
                        'in_priced_qty' => 0.0,
                        'in_priced_value' => 0.0,
                        'out_priced_qty' => 0.0,
                        'out_priced_value' => 0.0,
                        'min_price' => null,
                        'max_price' => null,
                        'operations_count' => 0,
                    ];
                }

                return $bucketKey;
            };

            $accumulate = static function (
                array &$bucket,
                float $qty,
                float $effectiveTotal,
                float $effectiveUnitPrice,
                bool $isPriced,
                bool $isIn
            ) use (&$totalQty, &$totalPrice, &$totalPricedQty, &$totalPricedValue, &$totalOpsCount): void {
                $bucket['qty'] += $qty;
                $bucket['total_price'] += $effectiveTotal;
                $bucket['operations_count']++;

                $totalQty += $qty;
                $totalPrice += $effectiveTotal;
                $totalOpsCount++;

                if ($isPriced) {
                    $bucket['priced_qty'] += $qty;
                    $bucket['priced_value'] += $effectiveTotal;
                    $totalPricedQty += $qty;
                    $totalPricedValue += $effectiveTotal;

                    if ($isIn) {
                        $bucket['in_priced_qty'] += $qty;
                        $bucket['in_priced_value'] += $effectiveTotal;
                    } else {
                        $bucket['out_priced_qty'] += $qty;
                        $bucket['out_priced_value'] += $effectiveTotal;
                    }

                    if ($effectiveUnitPrice > 0) {
                        $bucket['min_price'] = $bucket['min_price'] === null
                            ? $effectiveUnitPrice
                            : min($bucket['min_price'], $effectiveUnitPrice);
                        $bucket['max_price'] = $bucket['max_price'] === null
                            ? $effectiveUnitPrice
                            : max($bucket['max_price'], $effectiveUnitPrice);
                    }
                }
            };

            foreach ($inRows as $row) {
                $dateStr = substr((string) $row->date, 0, 10);
                if ($dateStr === '') {
                    continue;
                }
                $qty = $isPackage ? (float) ($row->package_count ?? 0) : (float) ($row->total_weight ?? 0);
                $rawUnitPrice = (float) ($row->unit_price ?? 0);
                $rawTotalPrice = (float) ($row->total_price ?? 0);
                $effectiveTotal = $rawTotalPrice > 0 ? $rawTotalPrice : ($rawUnitPrice * $qty);
                $effectiveUnitPrice = $rawUnitPrice > 0
                    ? $rawUnitPrice
                    : ($qty > 0 && $effectiveTotal > 0 ? ($effectiveTotal / $qty) : 0.0);
                $isPriced = ($effectiveTotal > 0 || $rawUnitPrice > 0);

                $bucketKey = $ensureBucket($dateStr);
                $accumulate($bucketsMap[$bucketKey], $qty, $effectiveTotal, $effectiveUnitPrice, $isPriced, true);
            }

            foreach ($outRows as $row) {
                $dateStr = substr((string) $row->date, 0, 10);
                if ($dateStr === '') {
                    continue;
                }
                $qty = $isPackage ? (float) ($row->package_count ?? 0) : (float) ($row->weight ?? 0);
                $wapOverride = (float) ($row->wap_override ?? 0);
                $opUnitPrice = (float) ($row->unit_price ?? 0);
                $opTotalPrice = (float) ($row->total_price ?? 0);
                $balUnitPrice = (float) ($row->balance_unit_price ?? 0);

                $effectiveUnitPrice = $wapOverride > 0
                    ? $wapOverride
                    : ($opUnitPrice > 0
                        ? $opUnitPrice
                        : ($qty > 0 && $opTotalPrice > 0
                            ? ($opTotalPrice / $qty)
                            : $balUnitPrice));

                $effectiveTotal = $wapOverride > 0
                    ? ($qty * $wapOverride)
                    : ($opTotalPrice > 0
                        ? $opTotalPrice
                        : ($qty * $effectiveUnitPrice));

                $isPriced = ($effectiveTotal > 0 || $opUnitPrice > 0 || $wapOverride > 0 || $effectiveUnitPrice > 0);

                $bucketKey = $ensureBucket($dateStr);
                $accumulate($bucketsMap[$bucketKey], $qty, $effectiveTotal, $effectiveUnitPrice, $isPriced, false);
            }

            ksort($bucketsMap);

            $series = [];
            $nonNullWaps = [];

            foreach ($bucketsMap as $bucketKey => $b) {
                $wap = $b['priced_qty'] > 0 ? round($b['priced_value'] / $b['priced_qty'], 2) : null;
                $inWap = $b['in_priced_qty'] > 0 ? round($b['in_priced_value'] / $b['in_priced_qty'], 2) : null;
                $outWap = $b['out_priced_qty'] > 0 ? round($b['out_priced_value'] / $b['out_priced_qty'], 2) : null;

                $bucketEnd = $this->resolveBucketEndDate($bucketKey, $granularity);
                $evalDate = $bucketEnd > $today ? $today : $bucketEnd;
                $rule = ($cleanType === 'FishType' && $fishRules->isNotEmpty())
                    ? FishTypeWap::resolveRuleFromCollection($fishRules, $stockableId, $ruleWarehouseId, $evalDate, 'auto', $includeGlobal)
                    : null;
                $configuredWap = $rule ? round((float) $rule->wap, 2) : null;

                if ($wap !== null) {
                    $nonNullWaps[] = $wap;
                }

                $series[] = [
                    'bucket' => $b['bucket'],
                    'label' => $b['label'],
                    'qty' => round($b['qty'], 2),
                    'total_price' => round($b['total_price'], 2),
                    'wap' => $wap,
                    'in_wap' => $inWap,
                    'out_wap' => $outWap,
                    'configured_wap' => $configuredWap,
                    'min_price' => $b['min_price'] !== null ? round($b['min_price'], 2) : null,
                    'max_price' => $b['max_price'] !== null ? round($b['max_price'], 2) : null,
                    'operations_count' => $b['operations_count'],
                ];
            }

            $latestConfiguredRule = ($cleanType === 'FishType' && $fishRules->isNotEmpty())
                ? FishTypeWap::resolveRuleFromCollection($fishRules, $stockableId, $ruleWarehouseId, $summaryEndDate, 'auto', $includeGlobal)
                : null;
            $latestBucketWap = !empty($nonNullWaps) ? $nonNullWaps[count($nonNullWaps) - 1] : null;
            $currentWap = $latestConfiguredRule ? round((float) $latestConfiguredRule->wap, 2) : $latestBucketWap;
            $periodWap = $totalPricedQty > 0 ? round($totalPricedValue / $totalPricedQty, 2) : null;
            $minWap = !empty($nonNullWaps) ? min($nonNullWaps) : null;
            $maxWap = !empty($nonNullWaps) ? max($nonNullWaps) : null;
            $trendPct = (count($nonNullWaps) >= 2 && $nonNullWaps[0] > 0)
                ? round((($nonNullWaps[count($nonNullWaps) - 1] - $nonNullWaps[0]) / $nonNullWaps[0]) * 100, 2)
                : null;

            return [
                'article' => $articlePayload,
                'granularity' => $granularity,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'scope' => $scope,
                'summary' => [
                    'current_wap' => $currentWap,
                    'period_wap' => $periodWap,
                    'min_wap' => $minWap,
                    'max_wap' => $maxWap,
                    'trend_pct' => $trendPct,
                    'total_qty' => round($totalQty, 2),
                    'total_price' => round($totalPrice, 2),
                    'operations_count' => $totalOpsCount,
                    'has_configured_rules' => $hasConfiguredRules,
                ],
                'series' => $series,
            ];
        });
    }

    /**
     * 7. Multi-Article & Multi-Client WAP Analytics Filter Options & Smart Defaults.
     */
    public function getWapAnalyticsFilters(): array
    {
        return WarehouseCacheService::remember('hub_wap_filters', [], function () {
            $locale = app()->getLocale();
            $pickName = static function (object $row, string $loc, string $fallback): string {
                $locCol = 'name_' . $loc;
                foreach ([$locCol, 'name_fr', 'name_en', 'name_es', 'name_in_invoice'] as $col) {
                    if (isset($row->{$col}) && $row->{$col} !== null && $row->{$col} !== '') {
                        return (string) $row->{$col};
                    }
                }
                return $fallback;
            };

            // Aggregate article activity across detail_shippings and warehouse_balances (excluding spare_parts)
            $articleActivity = [];

            $shippingArtRows = DB::table('detail_shippings as ds')
                ->join('shippings as s', 's.id', '=', 'ds.shipping_id')
                ->whereNull('ds.deleted_at')
                ->whereNull('s.deleted_at')
                ->whereNotNull('ds.stockable_type')
                ->whereNotNull('ds.stockable_id')
                ->groupBy('ds.stockable_type', 'ds.stockable_id')
                ->selectRaw('ds.stockable_type, ds.stockable_id, COUNT(ds.id) as cnt')
                ->get();

            foreach ($shippingArtRows as $r) {
                $cleanType = $this->normalizeStockableType((string) $r->stockable_type);
                if ($cleanType === null) {
                    continue;
                }
                $key = "{$cleanType}:" . (int) $r->stockable_id;
                $articleActivity[$key] = ($articleActivity[$key] ?? 0) + (int) $r->cnt;
            }

            $balanceArtRows = DB::table('warehouse_balances as wb')
                ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
                ->whereNull('wb.deleted_at')
                ->whereNull('w.deleted_at')
                ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
                ->whereNotNull('wb.stockable_type')
                ->whereNotNull('wb.stockable_id')
                ->groupBy('wb.stockable_type', 'wb.stockable_id')
                ->selectRaw('wb.stockable_type, wb.stockable_id, COUNT(wb.id) as cnt')
                ->get();

            foreach ($balanceArtRows as $r) {
                $cleanType = $this->normalizeStockableType((string) $r->stockable_type);
                if ($cleanType === null) {
                    continue;
                }
                $key = "{$cleanType}:" . (int) $r->stockable_id;
                $articleActivity[$key] = ($articleActivity[$key] ?? 0) + (int) $r->cnt;
            }

            $families = [];
            foreach (DB::table('fish_families')->whereNull('deleted_at')->get(['id', 'name_fr', 'name_en', 'name_es']) as $fam) {
                $families[(int) $fam->id] = $pickName($fam, $locale, '-');
            }

            $processes = [];
            foreach (DB::table('fish_process_types')->whereNull('deleted_at')->get(['id', 'name']) as $proc) {
                $processes[(int) $proc->id] = (string) $proc->name;
            }

            $articles = [];

            foreach (DB::table('fish_types')->whereNull('deleted_at')->get([
                'id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'process', 'fish_family_id', 'fish_process_type_id',
            ]) as $f) {
                $id = (int) $f->id;
                $key = "FishType:{$id}";
                $articles[] = [
                    'key' => $key,
                    'stockable_type' => 'FishType',
                    'id' => $id,
                    'name' => $pickName($f, $locale, "Fish #{$id}"),
                    'name_en' => $f->name_en ?: null,
                    'name_fr' => $f->name_fr ?: null,
                    'name_es' => $f->name_es ?: null,
                    'family_name' => $f->fish_family_id ? ($families[(int) $f->fish_family_id] ?? '-') : '-',
                    'process' => $f->process ?: ($f->fish_process_type_id ? ($processes[(int) $f->fish_process_type_id] ?? '-') : '-'),
                    'unit' => 'Kg',
                    'activity_count' => (int) ($articleActivity[$key] ?? 0),
                ];
            }

            foreach (DB::table('guano_types')->whereNull('deleted_at')->get([
                'id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'process',
            ]) as $g) {
                $id = (int) $g->id;
                $key = "GuanoType:{$id}";
                $articles[] = [
                    'key' => $key,
                    'stockable_type' => 'GuanoType',
                    'id' => $id,
                    'name' => $pickName($g, $locale, "Guano #{$id}"),
                    'name_en' => $g->name_en ?: null,
                    'name_fr' => $g->name_fr ?: null,
                    'name_es' => $g->name_es ?: null,
                    'family_name' => '-',
                    'process' => $g->process ?: '-',
                    'unit' => 'Kg',
                    'activity_count' => (int) ($articleActivity[$key] ?? 0),
                ];
            }

            foreach (DB::table('package_types')->whereNull('deleted_at')->get([
                'id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'size', 'type_emballage',
            ]) as $p) {
                $id = (int) $p->id;
                $key = "PackageType:{$id}";
                $fallback = $p->size ? (string) $p->size : "Caisse {$id}";
                $articles[] = [
                    'key' => $key,
                    'stockable_type' => 'PackageType',
                    'id' => $id,
                    'name' => $pickName($p, $locale, $fallback),
                    'name_en' => $p->name_en ?: null,
                    'name_fr' => $p->name_fr ?: null,
                    'name_es' => $p->name_es ?: null,
                    'family_name' => '-',
                    'process' => $p->type_emballage ?: '-',
                    'unit' => 'units',
                    'activity_count' => (int) ($articleActivity[$key] ?? 0),
                ];
            }

            usort($articles, static fn (array $a, array $b) => ($b['activity_count'] <=> $a['activity_count']) ?: strcasecmp($a['name'], $b['name']));

            // Aggregate client activity across shippings and client custody warehouses
            $shippingsByClient = DB::table('detail_shippings as ds')
                ->join('shippings as s', 's.id', '=', 'ds.shipping_id')
                ->whereNull('ds.deleted_at')
                ->whereNull('s.deleted_at')
                ->whereNotNull('s.client_id')
                ->whereNotNull('ds.stockable_type')
                ->whereNotNull('ds.stockable_id')
                ->groupBy('s.client_id')
                ->selectRaw('s.client_id, COUNT(ds.id) as cnt')
                ->pluck('cnt', 'client_id')
                ->all();

            $custodyByClient = DB::table('warehouse_balances as wb')
                ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
                ->whereNull('wb.deleted_at')
                ->whereNull('w.deleted_at')
                ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
                ->whereNotNull('w.client_id')
                ->groupBy('w.client_id')
                ->selectRaw('w.client_id, COUNT(wb.id) as cnt')
                ->pluck('cnt', 'client_id')
                ->all();

            $clients = [];
            $validClientIds = [];
            foreach (DB::table('clients')->whereNull('deleted_at')->get(['id', 'name']) as $c) {
                $cid = (int) $c->id;
                $shipCnt = (int) ($shippingsByClient[$cid] ?? 0);
                $custCnt = (int) ($custodyByClient[$cid] ?? 0);
                $validClientIds[$cid] = true;
                $clients[] = [
                    'id' => $cid,
                    'name' => (string) $c->name,
                    'shippings_count' => $shipCnt,
                    'custody_count' => $custCnt,
                    'activity_count' => $shipCnt + $custCnt,
                ];
            }

            usort($clients, static fn (array $a, array $b) => ($b['activity_count'] <=> $a['activity_count']) ?: strcasecmp($a['name'], $b['name']));

            $activeArticles = array_values(array_filter($articles, static fn (array $a) => $a['activity_count'] > 0));
            $defaultArticles = array_slice(
                array_column(!empty($activeArticles) ? $activeArticles : $articles, 'key'),
                0,
                2
            );

            $defaultClientIds = [];
            if (!empty($defaultArticles) && !empty($validClientIds)) {
                $parsedDefaults = $this->parseArticlePairs($defaultArticles);
                $clientActivityWithDefaults = [];

                $shipDefaultRows = DB::table('detail_shippings as ds')
                    ->join('shippings as s', 's.id', '=', 'ds.shipping_id')
                    ->whereNull('ds.deleted_at')
                    ->whereNull('s.deleted_at')
                    ->whereNotNull('s.client_id')
                    ->tap(fn ($q) => $this->applyStockablePairsFilter($q, $parsedDefaults, 'ds.stockable_type', 'ds.stockable_id'))
                    ->groupBy('s.client_id')
                    ->selectRaw('s.client_id, COUNT(ds.id) as cnt')
                    ->get();

                foreach ($shipDefaultRows as $r) {
                    $cid = (int) $r->client_id;
                    if (isset($validClientIds[$cid])) {
                        $clientActivityWithDefaults[$cid] = ($clientActivityWithDefaults[$cid] ?? 0) + (int) $r->cnt;
                    }
                }

                $custDefaultRows = DB::table('warehouse_balances as wb')
                    ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
                    ->whereNull('wb.deleted_at')
                    ->whereNull('w.deleted_at')
                    ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
                    ->whereNotNull('w.client_id')
                    ->tap(fn ($q) => $this->applyStockablePairsFilter($q, $parsedDefaults, 'wb.stockable_type', 'wb.stockable_id'))
                    ->groupBy('w.client_id')
                    ->selectRaw('w.client_id, COUNT(wb.id) as cnt')
                    ->get();

                foreach ($custDefaultRows as $r) {
                    $cid = (int) $r->client_id;
                    if (isset($validClientIds[$cid])) {
                        $clientActivityWithDefaults[$cid] = ($clientActivityWithDefaults[$cid] ?? 0) + (int) $r->cnt;
                    }
                }

                arsort($clientActivityWithDefaults);
                $defaultClientIds = array_slice(array_keys($clientActivityWithDefaults), 0, 3);
            }

            if (count($defaultClientIds) < 3) {
                $activeClients = array_values(array_filter($clients, static fn (array $c) => $c['activity_count'] > 0));
                $fallbackPool = !empty($activeClients) ? $activeClients : $clients;
                foreach ($fallbackPool as $c) {
                    if (!in_array($c['id'], $defaultClientIds, true)) {
                        $defaultClientIds[] = $c['id'];
                        if (count($defaultClientIds) >= 3) {
                            break;
                        }
                    }
                }
            }

            return [
                'articles' => $articles,
                'clients' => $clients,
                'default_articles' => $defaultArticles,
                'default_client_ids' => $defaultClientIds,
            ];
        });
    }

    /**
     * 8. Multi-Article x Multi-Client WAP Analytics Over Time (Shippings + Client Custody Warehouses).
     */
    public function getWapAnalytics(array $params): array
    {
        $parsedArticles = $this->parseArticlePairs($params['articles'] ?? []);
        $clientIds = $this->parseWarehouseIds($params['client_ids'] ?? []);
        $rawSource = strtolower(trim((string) ($params['data_source'] ?? 'all')));
        $dataSource = in_array($rawSource, self::VALID_WAP_DATA_SOURCES, true) ? $rawSource : 'all';
        $dateStart = $this->normalizeDateOrNull($params['date_start'] ?? null) ?? Carbon::now()->subMonths(12)->startOfMonth()->toDateString();
        $dateEnd = $this->normalizeDateOrNull($params['date_end'] ?? null) ?? Carbon::now()->toDateString();
        if ($dateStart > $dateEnd) {
            [$dateStart, $dateEnd] = [$dateEnd, $dateStart];
        }
        $granularity = $this->normalizeGranularity($params['granularity'] ?? 'monthly', 'monthly');

        return WarehouseCacheService::remember('hub_wap_analytics', [
            'articles' => array_column($parsedArticles, 'key'),
            'client_ids' => $clientIds,
            'data_source' => $dataSource,
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'granularity' => $granularity,
        ], function () use ($parsedArticles, $clientIds, $dataSource, $dateStart, $dateEnd, $granularity) {
            if (empty($parsedArticles) || empty($clientIds)) {
                return [
                    'buckets' => [],
                    'kpis' => [
                        'total_weight' => 0.0,
                        'total_price' => 0.0,
                        'overall_wap' => 0.0,
                        'clients_count' => 0,
                        'articles_count' => 0,
                        'operations_count' => 0,
                    ],
                    'client_totals' => [],
                    'client_article_summary' => [],
                    'series' => [],
                ];
            }

            $catalog = $this->valuation->loadStockableCatalog();
            $clientNames = DB::table('clients')
                ->whereNull('deleted_at')
                ->whereIn('id', $clientIds)
                ->pluck('name', 'id')
                ->all();

            $articleMetaMap = [];
            foreach ($parsedArticles as $art) {
                $info = $this->valuation->resolveStockableInfo($art['stockable_type'], $art['stockable_id'], $catalog);
                $articleMetaMap[$art['key']] = [
                    'article_key' => $art['key'],
                    'stockable_type' => $art['stockable_type'],
                    'stockable_id' => $art['stockable_id'],
                    'article_name' => $info['name'],
                    'unit' => $art['stockable_type'] === 'PackageType' ? 'units' : 'Kg',
                ];
            }

            $dateEndUpper = $this->valuation->dateUpperBound($dateEnd);
            $bucketsMap = [];
            $dateBucketCache = [];
            $clientTotalsMap = [];
            $seriesMap = [];

            $kpiWeight = 0.0;
            $kpiPrice = 0.0;
            $kpiPricedQty = 0.0;
            $kpiPricedValue = 0.0;
            $kpiOpsCount = 0;
            $articlesSeen = [];

            $accumulateRow = function (
                int $cid,
                string $cleanType,
                int $stockableId,
                string $dateStr,
                float $qty,
                float $value,
                float $rawUnitPrice,
                bool $isShipping
            ) use (
                &$bucketsMap,
                &$dateBucketCache,
                &$clientTotalsMap,
                &$seriesMap,
                &$kpiWeight,
                &$kpiPrice,
                &$kpiPricedQty,
                &$kpiPricedValue,
                &$kpiOpsCount,
                &$articlesSeen,
                $granularity,
                $clientNames,
                $articleMetaMap
            ): void {
                if ($dateStr === '') {
                    return;
                }
                $articleKey = "{$cleanType}:{$stockableId}";
                if (!isset($articleMetaMap[$articleKey])) {
                    return;
                }

                if (!isset($dateBucketCache[$dateStr])) {
                    $dateBucketCache[$dateStr] = $this->resolveBucketKeyAndLabel($dateStr, $granularity);
                }
                $bInfo = $dateBucketCache[$dateStr];
                $bucketKey = $bInfo['bucket'];
                $bucketsMap[$bucketKey] = $bInfo['label'];

                $isPriced = ($value > 0 || $rawUnitPrice > 0);
                $artMeta = $articleMetaMap[$articleKey];
                $cName = $clientNames[$cid] ?? ("Client #{$cid}");
                $seriesKey = "{$cid}:{$articleKey}";

                $kpiWeight += $qty;
                $kpiPrice += $value;
                $kpiOpsCount++;
                $articlesSeen[$articleKey] = true;
                if ($isPriced) {
                    $kpiPricedQty += $qty;
                    $kpiPricedValue += $value;
                }

                if (!isset($clientTotalsMap[$cid])) {
                    $clientTotalsMap[$cid] = [
                        'client_id' => $cid,
                        'client_name' => (string) $cName,
                        'total_weight' => 0.0,
                        'total_price' => 0.0,
                        'priced_qty' => 0.0,
                        'priced_value' => 0.0,
                        'articles_set' => [],
                        'operations_count' => 0,
                    ];
                }
                $clientTotalsMap[$cid]['total_weight'] += $qty;
                $clientTotalsMap[$cid]['total_price'] += $value;
                $clientTotalsMap[$cid]['operations_count']++;
                $clientTotalsMap[$cid]['articles_set'][$articleKey] = true;
                if ($isPriced) {
                    $clientTotalsMap[$cid]['priced_qty'] += $qty;
                    $clientTotalsMap[$cid]['priced_value'] += $value;
                }

                if (!isset($seriesMap[$seriesKey])) {
                    $seriesMap[$seriesKey] = [
                        'series_key' => $seriesKey,
                        'client_id' => $cid,
                        'client_name' => (string) $cName,
                        'article_key' => $articleKey,
                        'stockable_type' => $cleanType,
                        'stockable_id' => $stockableId,
                        'article_name' => $artMeta['article_name'],
                        'unit' => $artMeta['unit'],
                        'total_weight' => 0.0,
                        'total_price' => 0.0,
                        'priced_qty' => 0.0,
                        'priced_value' => 0.0,
                        'operations_count' => 0,
                        'first_date' => $dateStr,
                        'last_date' => $dateStr,
                        'shippings_ops' => 0,
                        'custody_ops' => 0,
                        'buckets' => [],
                    ];
                }

                $s = &$seriesMap[$seriesKey];
                $s['total_weight'] += $qty;
                $s['total_price'] += $value;
                $s['operations_count']++;
                if ($isShipping) {
                    $s['shippings_ops']++;
                } else {
                    $s['custody_ops']++;
                }
                if ($dateStr < $s['first_date']) {
                    $s['first_date'] = $dateStr;
                }
                if ($dateStr > $s['last_date']) {
                    $s['last_date'] = $dateStr;
                }
                if ($isPriced) {
                    $s['priced_qty'] += $qty;
                    $s['priced_value'] += $value;
                }

                if (!isset($s['buckets'][$bucketKey])) {
                    $s['buckets'][$bucketKey] = [
                        'weight' => 0.0,
                        'total_price' => 0.0,
                        'priced_qty' => 0.0,
                        'priced_value' => 0.0,
                        'ops_count' => 0,
                    ];
                }
                $s['buckets'][$bucketKey]['weight'] += $qty;
                $s['buckets'][$bucketKey]['total_price'] += $value;
                $s['buckets'][$bucketKey]['ops_count']++;
                if ($isPriced) {
                    $s['buckets'][$bucketKey]['priced_qty'] += $qty;
                    $s['buckets'][$bucketKey]['priced_value'] += $value;
                }
                unset($s);
            };

            if ($dataSource === 'all' || $dataSource === 'shippings') {
                $shipRows = DB::table('detail_shippings as ds')
                    ->join('shippings as s', 's.id', '=', 'ds.shipping_id')
                    ->whereNull('ds.deleted_at')
                    ->whereNull('s.deleted_at')
                    ->whereIn('s.client_id', $clientIds)
                    ->where('s.date', '>=', $dateStart)
                    ->where('s.date', '<=', $dateEndUpper)
                    ->tap(fn ($q) => $this->applyStockablePairsFilter($q, $parsedArticles, 'ds.stockable_type', 'ds.stockable_id'))
                    ->get([
                        's.client_id',
                        's.date',
                        'ds.stockable_type',
                        'ds.stockable_id',
                        'ds.weight',
                        'ds.nbr_box',
                        'ds.unit_price',
                        'ds.total_price',
                    ]);

                foreach ($shipRows as $row) {
                    $cleanType = $this->normalizeStockableType((string) $row->stockable_type);
                    if ($cleanType === null) {
                        continue;
                    }
                    $qty = $cleanType === 'PackageType' ? (float) ($row->nbr_box ?? 0) : (float) ($row->weight ?? 0);
                    $rawUnit = (float) ($row->unit_price ?? 0);
                    $rawTotal = (float) ($row->total_price ?? 0);
                    $value = $rawTotal > 0 ? $rawTotal : ($rawUnit * $qty);

                    $accumulateRow(
                        (int) $row->client_id,
                        $cleanType,
                        (int) $row->stockable_id,
                        substr((string) $row->date, 0, 10),
                        $qty,
                        $value,
                        $rawUnit,
                        true
                    );
                }
            }

            if ($dataSource === 'all' || $dataSource === 'client_warehouses') {
                $custodyRows = DB::table('warehouse_balances as wb')
                    ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
                    ->whereNull('wb.deleted_at')
                    ->whereNull('w.deleted_at')
                    ->where('w.stock_type', '!=', Warehouse::STOCK_TYPE_SPARE_PARTS)
                    ->whereIn('w.client_id', $clientIds)
                    ->where('wb.date', '>=', $dateStart)
                    ->where('wb.date', '<=', $dateEndUpper)
                    ->tap(fn ($q) => $this->applyStockablePairsFilter($q, $parsedArticles, 'wb.stockable_type', 'wb.stockable_id'))
                    ->get([
                        'w.client_id',
                        'wb.date',
                        'wb.stockable_type',
                        'wb.stockable_id',
                        'wb.total_weight',
                        'wb.package_count',
                        'wb.unit_price',
                        'wb.total_price',
                    ]);

                foreach ($custodyRows as $row) {
                    $cleanType = $this->normalizeStockableType((string) $row->stockable_type);
                    if ($cleanType === null) {
                        continue;
                    }
                    $qty = $cleanType === 'PackageType' ? (float) ($row->package_count ?? 0) : (float) ($row->total_weight ?? 0);
                    $rawUnit = (float) ($row->unit_price ?? 0);
                    $rawTotal = (float) ($row->total_price ?? 0);
                    $value = $rawTotal > 0 ? $rawTotal : ($rawUnit * $qty);

                    $accumulateRow(
                        (int) $row->client_id,
                        $cleanType,
                        (int) $row->stockable_id,
                        substr((string) $row->date, 0, 10),
                        $qty,
                        $value,
                        $rawUnit,
                        false
                    );
                }
            }

            ksort($bucketsMap);
            $buckets = [];
            foreach ($bucketsMap as $bKey => $bLabel) {
                $buckets[] = [
                    'bucket' => $bKey,
                    'label' => $bLabel,
                ];
            }

            $clientTotals = [];
            foreach ($clientTotalsMap as $ct) {
                $clientTotals[] = [
                    'client_id' => $ct['client_id'],
                    'client_name' => $ct['client_name'],
                    'total_weight' => round($ct['total_weight'], 2),
                    'total_price' => round($ct['total_price'], 2),
                    'wap' => $ct['priced_qty'] > 0 ? round($ct['priced_value'] / $ct['priced_qty'], 2) : null,
                    'articles_count' => count($ct['articles_set']),
                    'operations_count' => $ct['operations_count'],
                ];
            }
            usort($clientTotals, static fn (array $a, array $b) => ($b['total_weight'] <=> $a['total_weight']) ?: strcasecmp($a['client_name'], $b['client_name']));

            $seriesEntries = array_values($seriesMap);
            usort($seriesEntries, static fn (array $a, array $b) => ($b['total_weight'] <=> $a['total_weight']) ?: strcasecmp($a['client_name'], $b['client_name']) ?: strcasecmp($a['article_name'], $b['article_name']));

            $series = [];
            $clientArticleSummary = [];

            foreach ($seriesEntries as $s) {
                $dataPoints = [];
                $nonNullWaps = [];

                foreach ($buckets as $bMeta) {
                    $bKey = $bMeta['bucket'];
                    $bData = $s['buckets'][$bKey] ?? null;

                    if ($bData === null) {
                        $dataPoints[] = [
                            'bucket' => $bKey,
                            'label' => $bMeta['label'],
                            'wap' => null,
                            'weight' => 0.0,
                            'total_price' => 0.0,
                            'ops_count' => 0,
                        ];
                        continue;
                    }

                    $bWap = $bData['priced_qty'] > 0 ? round($bData['priced_value'] / $bData['priced_qty'], 2) : null;
                    if ($bWap !== null) {
                        $nonNullWaps[] = $bWap;
                    }

                    $dataPoints[] = [
                        'bucket' => $bKey,
                        'label' => $bMeta['label'],
                        'wap' => $bWap,
                        'weight' => round($bData['weight'], 2),
                        'total_price' => round($bData['total_price'], 2),
                        'ops_count' => $bData['ops_count'],
                    ];
                }

                $seriesWap = $s['priced_qty'] > 0 ? round($s['priced_value'] / $s['priced_qty'], 2) : null;

                $clientArticleSummary[] = [
                    'series_key' => $s['series_key'],
                    'client_id' => $s['client_id'],
                    'client_name' => $s['client_name'],
                    'article_key' => $s['article_key'],
                    'stockable_type' => $s['stockable_type'],
                    'stockable_id' => $s['stockable_id'],
                    'article_name' => $s['article_name'],
                    'unit' => $s['unit'],
                    'total_weight' => round($s['total_weight'], 2),
                    'total_price' => round($s['total_price'], 2),
                    'wap' => $seriesWap,
                    'min_wap' => !empty($nonNullWaps) ? min($nonNullWaps) : null,
                    'max_wap' => !empty($nonNullWaps) ? max($nonNullWaps) : null,
                    'operations_count' => $s['operations_count'],
                    'first_date' => $s['first_date'],
                    'last_date' => $s['last_date'],
                    'shippings_ops' => $s['shippings_ops'],
                    'custody_ops' => $s['custody_ops'],
                ];

                $series[] = [
                    'series_key' => $s['series_key'],
                    'client_id' => $s['client_id'],
                    'client_name' => $s['client_name'],
                    'article_key' => $s['article_key'],
                    'stockable_type' => $s['stockable_type'],
                    'stockable_id' => $s['stockable_id'],
                    'article_name' => $s['article_name'],
                    'unit' => $s['unit'],
                    'data' => $dataPoints,
                ];
            }

            return [
                'buckets' => $buckets,
                'kpis' => [
                    'total_weight' => round($kpiWeight, 2),
                    'total_price' => round($kpiPrice, 2),
                    'overall_wap' => $kpiPricedQty > 0 ? round($kpiPricedValue / $kpiPricedQty, 2) : 0.0,
                    'clients_count' => count($clientTotals),
                    'articles_count' => count($articlesSeen),
                    'operations_count' => $kpiOpsCount,
                ],
                'client_totals' => $clientTotals,
                'client_article_summary' => $clientArticleSummary,
                'series' => $series,
            ];
        });
    }

    protected function normalizeScopeWithAll(?string $scope): string
    {
        $val = strtolower(trim((string) $scope));
        return in_array($val, self::VALID_SCOPES_WITH_ALL, true) ? $val : 'all';
    }

    protected function normalizeStockableType(?string $raw): ?string
    {
        $val = trim((string) $raw);
        if ($val === '') {
            return null;
        }
        if (str_contains($val, 'FishType')) {
            return 'FishType';
        }
        if (str_contains($val, 'GuanoType')) {
            return 'GuanoType';
        }
        if (str_contains($val, 'PackageType')) {
            return 'PackageType';
        }
        return null;
    }

    protected function normalizeGranularity(?string $raw, string $default = 'monthly'): string
    {
        $val = strtolower(trim((string) $raw));
        return match ($val) {
            'day', 'daily' => 'daily',
            'month', 'monthly' => 'monthly',
            'year', 'yearly' => 'yearly',
            default => $default,
        };
    }

    /**
     * @return array{bucket: string, label: string}
     */
    protected function resolveBucketKeyAndLabel(string $dateStr, string $granularity): array
    {
        if ($dateStr === '') {
            return ['bucket' => '1970-01-01', 'label' => '1970-01-01'];
        }
        if ($granularity === 'yearly') {
            $year = substr($dateStr, 0, 4);
            return ['bucket' => "{$year}-01-01", 'label' => $year];
        }
        if ($granularity === 'monthly') {
            $month = substr($dateStr, 0, 7);
            return ['bucket' => "{$month}-01", 'label' => $month];
        }
        return ['bucket' => $dateStr, 'label' => $dateStr];
    }

    protected function resolveBucketEndDate(string $bucket, string $granularity): string
    {
        if ($granularity === 'yearly') {
            return substr($bucket, 0, 4) . '-12-31';
        }
        if ($granularity === 'monthly') {
            return Carbon::parse($bucket)->endOfMonth()->format('Y-m-d');
        }
        return $bucket;
    }

    /**
     * Parse `"FishType:1"` strings (CSV or array) into normalized `(stockable_type, stockable_id)` pairs.
     *
     * @return array<int, array{key: string, stockable_type: string, stockable_id: int}>
     */
    protected function parseArticlePairs(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = array_filter(explode(',', $raw), static fn ($v) => trim((string) $v) !== '');
        }

        $parsed = [];
        foreach ((array) $raw as $token) {
            $str = trim((string) $token);
            if ($str === '' || !str_contains($str, ':')) {
                continue;
            }
            $lastColon = strrpos($str, ':');
            if ($lastColon === false) {
                continue;
            }
            $rawType = substr($str, 0, $lastColon);
            $rawId = (int) substr($str, $lastColon + 1);
            $cleanType = $this->normalizeStockableType($rawType);
            if ($cleanType === null || $rawId <= 0) {
                continue;
            }
            $key = "{$cleanType}:{$rawId}";
            $parsed[$key] = [
                'key' => $key,
                'stockable_type' => $cleanType,
                'stockable_id' => $rawId,
            ];
        }

        return array_values($parsed);
    }

    /**
     * Apply portable MySQL + SQLite `(stockable_type, stockable_id)` pair filtering including FQCN morph variants.
     *
     * @param  array<int, array{key: string, stockable_type: string, stockable_id: int}> $pairs
     */
    protected function applyStockablePairsFilter(object $query, array $pairs, string $typeCol, string $idCol): void
    {
        if (empty($pairs)) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->where(function ($outer) use ($pairs, $typeCol, $idCol) {
            foreach ($pairs as $pair) {
                $variants = $this->expandMorphVariants($pair['stockable_type']);
                $outer->orWhere(function ($sub) use ($variants, $pair, $typeCol, $idCol) {
                    $sub->whereIn($typeCol, $variants)
                        ->where($idCol, $pair['stockable_id']);
                });
            }
        });
    }
}
