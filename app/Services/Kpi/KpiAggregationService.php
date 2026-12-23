<?php

namespace App\Services\Kpi;

use App\Models\AccountingAccountMapping;
use App\Models\AccountingEntry;
use App\Models\AccountingFecSetting;
use App\Models\AccountingJournal;
use App\Models\FishTypeWap;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingAutoPostingService;
use App\Services\Accounting\AccountingEntryService;
use App\Services\Accounting\AccountingReferenceDataService;
use App\Services\Accounting\FecExportService;
use App\Services\MoroccanTaxService;
use App\Services\WarehouseHubService;
use App\Services\WarehouseValuationService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side KPI Aggregation & Drill-Down Service for Stage 9B.
 *
 * Design invariants:
 * - Zero Eloquent full-table hydration or `$appends` lazy loading.
 * - Cross-DB SQL compatibility (MySQL 8 production + SQLite PHPUnit suite).
 * - Reuses WarehouseHubService, WarehouseValuationService, MoroccanTaxService,
 *   AccountingAutoPostingService (read-only), and AccountingEntryService.
 * - Never fabricates missing prices, FX rates, baselines, or unvalidated figures.
 */
class KpiAggregationService
{
    public function __construct(
        private readonly KpiCatalogRegistry $registry,
        private readonly WarehouseHubService $warehouseHub,
        private readonly WarehouseValuationService $warehouseValuation,
        private readonly MoroccanTaxService $moroccanTax,
        private readonly FecExportService $fecExport,
        private readonly ?AccountingAutoPostingService $autoPosting = null,
    ) {
    }

    /**
     * Build the full permission-scoped KPI overview payload (KPIs + charts + filters + meta).
     *
     * @param array<string, bool> $permissionsMap
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function buildOverviewPayload(array $permissionsMap, array $params): array
    {
        $dateStart = (string) $params['date_start'];
        $dateEnd = (string) $params['date_end'];
        $granularity = (string) $params['granularity'];
        $fiscalYear = (int) $params['fiscal_year'];
        $daysCount = (int) $params['days_count'];

        $kpis = [];
        $kpiById = [];

        foreach ($this->registry->all() as $kpiId => $def) {
            if (!$this->hasAllFromMap($permissionsMap, $def['required_permissions'])) {
                continue;
            }
            $computed = $this->computeSingleKpi($kpiId, $params);
            $kpis[] = $computed;
            $kpiById[$kpiId] = $computed;
        }

        $availableFilters = [
            'warehouses' => [],
            'stock_regimes' => [],
        ];

        if (!empty($permissionsMap['warehouses.view'])) {
            $warehouses = DB::table('warehouses')
                ->whereNull('deleted_at')
                ->whereIn('stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
                ->orderBy('name', 'asc')
                ->get(['id', 'name', 'stock_type']);

            $availableFilters['warehouses'] = $warehouses->map(static fn (object $w): array => [
                'id' => (int) $w->id,
                'name' => (string) $w->name,
                'stock_type' => Warehouse::normalizeStockType($w->stock_type),
            ])->values()->all();

            $availableFilters['stock_regimes'] = ['all', 'company', 'third_party', 'packaging'];
        }

        $charts = $this->buildAuthorizedCharts($permissionsMap, $params, $kpiById);
        $fiscalContext = $this->moroccanTax->getCompanyFiscalContext();

        return [
            'ok' => true,
            'last_updated_at' => now()->toIso8601String(),
            'period' => [
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'granularity' => $granularity,
                'days_count' => $daysCount,
                'fiscal_year' => $fiscalYear,
            ],
            'permissions' => $permissionsMap,
            'available_filters' => $availableFilters,
            'kpis' => $kpis,
            'charts' => $charts,
            'meta' => [
                'cached' => false,
                'cache_ttl_seconds' => KpiCacheService::DEFAULT_TTL,
                'authorized_kpi_count' => count($kpis),
                'max_range_days' => 366,
                'fiscal_context' => [
                    'company_city' => $fiscalContext['company_city'] ?? 'Dakhla',
                    'applies_tva' => (bool) ($fiscalContext['applies_tva'] ?? false),
                    'default_tva_rate' => (float) ($fiscalContext['default_tva_rate'] ?? 0.0),
                ],
            ],
        ];
    }

    /**
     * Compute a single authorized KPI card payload.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function computeSingleKpi(string $kpiId, array $params): array
    {
        $def = $this->registry->find($kpiId);
        if ($def === null) {
            throw new \InvalidArgumentException("Unknown KPI ID: {$kpiId}");
        }

        $dateStart = (string) $params['date_start'];
        $dateEnd = (string) $params['date_end'];
        $fiscalYear = (int) $params['fiscal_year'];
        $warehouseId = isset($params['warehouse_id']) && $params['warehouse_id'] !== null
            ? (int) $params['warehouse_id']
            : null;
        $stockRegime = (string) ($params['stock_regime'] ?? 'all');

        $computed = match ($kpiId) {
            'charges_purchases_ht' => $this->computeChargesPurchases($dateStart, $dateEnd),
            'production_output_volume' => $this->computeProductionOutput($dateStart, $dateEnd),
            'production_yield_equilibrium' => $this->computeProductionYieldEquilibrium($dateStart, $dateEnd),
            'shippings_sales_volume' => $this->computeShippingsSales($dateStart, $dateEnd),
            'warehouse_merchandise_stock' => $this->computeWarehouseMerchandiseStock($dateEnd, $warehouseId, $stockRegime),
            'warehouse_storage_revenue' => $this->computeWarehouseStorageRevenue($dateStart, $dateEnd, $warehouseId),
            'warehouse_transfers_volume' => $this->computeWarehouseTransfers($dateStart, $dateEnd),
            'client_invoicing_revenue' => $this->computeClientInvoicingRevenue($dateStart, $dateEnd),
            'client_settlement_receivables' => $this->computeClientSettlementReceivables($dateStart, $dateEnd),
            'supplier_invoicing_payables' => $this->computeSupplierInvoicingPayables($dateStart, $dateEnd),
            'supplier_settlement_payables' => $this->computeSupplierSettlementPayables($dateStart, $dateEnd),
            'workforce_payroll_activity' => $this->computeWorkforcePayrollActivity($dateStart, $dateEnd),
            'spare_parts_mro_stock' => $this->computeSparePartsMroStock($dateStart, $dateEnd),
            'accounting_fec_ledger' => $this->computeAccountingFecLedger($dateStart, $dateEnd, $fiscalYear),
            'operational_trading_spread' => $this->computeOperationalTradingSpread($dateStart, $dateEnd),
            default => throw new \InvalidArgumentException("Unsupported KPI ID: {$kpiId}"),
        };

        $drillQuery = [
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
        ];
        if ($kpiId === 'accounting_fec_ledger') {
            $drillQuery['year'] = $fiscalYear;
        }
        if (in_array($kpiId, ['warehouse_merchandise_stock', 'warehouse_storage_revenue'], true) && $warehouseId !== null) {
            $drillQuery['warehouse_id'] = $warehouseId;
        }
        if ($kpiId === 'warehouse_merchandise_stock' && $stockRegime !== 'all') {
            $drillQuery['stock_regime'] = $stockRegime;
        }

        $routeName = $def['route_name'];
        if ($kpiId === 'warehouse_merchandise_stock') {
            $routeName = match ($stockRegime) {
                'third_party' => 'warehouses_client',
                'packaging' => 'warehouses_packaging',
                default => 'warehouses_company',
            };
        }

        return [
            'id' => $def['id'],
            'category' => $def['category'],
            'required_permissions' => $def['required_permissions'],
            'status' => $computed['status'],
            'incomplete' => $computed['incomplete'],
            'unavailable_reason' => $computed['unavailable_reason'],
            'incomplete_details' => $computed['incomplete_details'],
            'currency' => $def['currency'],
            'tax_basis' => $def['tax_basis'],
            'unit' => $def['unit'],
            'metrics' => $computed['metrics'],
            'drill_down' => [
                'route_name' => $routeName,
                'query' => $drillQuery,
                'api_endpoint' => "/api/kpi/drill-down/{$kpiId}",
            ],
        ];
    }

    // ════════════════════════════════════════════════════════════════════════
    // INDIVIDUAL KPI COMPUTATIONS (1 .. 15)
    // ════════════════════════════════════════════════════════════════════════

    private function computeChargesPurchases(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        $row = DB::table('charges')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->selectRaw("
                COUNT(*) as record_count,
                COALESCE(SUM(total_price), 0) as total_ht,
                COALESCE(SUM(COALESCE(tva_amount, 0)), 0) as total_tva,
                COALESCE(SUM(CASE
                    WHEN total_ttc IS NOT NULL THEN total_ttc
                    WHEN COALESCE(tva_rate, 0) = 0 THEN total_price
                    ELSE NULL
                END), 0) as total_ttc,
                COALESCE(SUM(total_weight), 0) as total_weight_kg,
                COALESCE(SUM(CASE WHEN invoice_id IS NOT NULL THEN 1 ELSE 0 END), 0) as invoiced_count,
                COALESCE(SUM(CASE WHEN total_price IS NULL OR (COALESCE(tva_rate, 0) > 0 AND total_ttc IS NULL) THEN 1 ELSE 0 END), 0) as incomplete_count
            ")
            ->first();

        $recordCount = (int) ($row->record_count ?? 0);
        $incompleteCount = (int) ($row->incomplete_count ?? 0);
        $incomplete = $incompleteCount > 0;
        $weightKg = round((float) ($row->total_weight_kg ?? 0), 2);

        return [
            'status' => $incomplete ? 'incomplete' : ($recordCount === 0 ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_charge_totals_or_ttc' : null,
            'incomplete_details' => $incomplete ? ['incomplete_count' => $incompleteCount] : null,
            'metrics' => [
                'total_ht_mad' => round((float) ($row->total_ht ?? 0), 2),
                'total_tva_mad' => round((float) ($row->total_tva ?? 0), 2),
                'total_ttc_mad' => round((float) ($row->total_ttc ?? 0), 2),
                'total_weight_kg' => $weightKg,
                'total_weight_tonnes' => round($weightKg / 1000, 3),
                'record_count' => $recordCount,
                'invoiced_count' => (int) ($row->invoiced_count ?? 0),
            ],
        ];
    }

    private function computeProductionOutput(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        $header = DB::table('productions')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->selectRaw('
                COUNT(*) as production_count,
                COALESCE(SUM(COALESCE(total_secondary_packaging_cost, 0)), 0) as secondary_packaging_cost_mad
            ')
            ->first();

        $fishTypes = ['FishType', 'App\\Models\\FishType'];
        $guanoTypes = ['GuanoType', 'App\\Models\\GuanoType'];

        $details = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->leftJoin('fish_types as ft', function ($join) use ($fishTypes) {
                $join->on('ft.id', '=', 'dp.stockable_id')
                    ->whereIn('dp.stockable_type', $fishTypes);
            })
            ->whereNull('p.deleted_at')
            ->whereNull('dp.deleted_at')
            ->where('p.date', '>=', $dateStart)
            ->where('p.date', '<=', $endBound)
            ->selectRaw("
                COALESCE(SUM(CASE
                    WHEN dp.stockable_type IN (?, ?) AND ft.type = 'frozen'
                    THEN COALESCE(dp.weight, 0) ELSE 0
                END), 0) as frozen_weight_kg,
                COALESCE(SUM(CASE
                    WHEN dp.stockable_type IN (?, ?)
                    THEN COALESCE(dp.weight, 0) ELSE 0
                END), 0) as guano_weight_kg,
                COALESCE(SUM(CASE
                    WHEN dp.weight IS NULL
                      OR (dp.stockable_type IN (?, ?) AND ft.id IS NULL)
                    THEN 1 ELSE 0
                END), 0) as missing_details_count
            ", [...$fishTypes, ...$guanoTypes, ...$fishTypes])
            ->first();

        $prodCount = (int) ($header->production_count ?? 0);
        $frozenKg = round((float) ($details->frozen_weight_kg ?? 0), 2);
        $guanoKg = round((float) ($details->guano_weight_kg ?? 0), 2);
        $totalOutputKg = round($frozenKg + $guanoKg, 2);
        $missingCount = (int) ($details->missing_details_count ?? 0);
        $incomplete = $missingCount > 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($prodCount === 0 ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_production_detail_weight_or_species' : null,
            'incomplete_details' => $incomplete ? ['incomplete_count' => $missingCount] : null,
            'metrics' => [
                'frozen_weight_kg' => $frozenKg,
                'guano_weight_kg' => $guanoKg,
                'total_output_kg' => $totalOutputKg,
                'total_output_tonnes' => round($totalOutputKg / 1000, 3),
                'secondary_packaging_cost_mad' => round((float) ($header->secondary_packaging_cost_mad ?? 0), 2),
                'production_count' => $prodCount,
            ],
        ];
    }

    private function computeProductionYieldEquilibrium(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $output = $this->computeProductionOutput($dateStart, $dateEnd);
        $frozenKg = (float) $output['metrics']['frozen_weight_kg'];
        $guanoKg = (float) $output['metrics']['guano_weight_kg'];

        $freshRow = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->join('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
            ->join('fish_types as ft', function ($join) {
                $join->on('ft.id', '=', 'dc.stockable_id')
                    ->whereIn('dc.stockable_type', ['FishType', 'App\\Models\\FishType']);
            })
            ->whereNull('dc.deleted_at')
            ->whereNull('c.deleted_at')
            ->whereNull('cc.deleted_at')
            ->where('cc.is_production', true)
            ->where('ft.type', 'fresh')
            ->where('c.date', '>=', $dateStart)
            ->where('c.date', '<=', $endBound)
            ->selectRaw('COALESCE(SUM(dc.weight), 0) as fresh_reception_kg')
            ->first();

        $freshKg = round((float) ($freshRow->fresh_reception_kg ?? 0), 2);
        $equilibriumKg = round(($frozenKg + $guanoKg) - $freshKg, 2);

        $missingFreshBaseline = ($frozenKg > 0 && $freshKg <= 0);
        $frozenYieldPct = $freshKg > 0 ? round(($frozenKg / $freshKg) * 100, 2) : null;
        $guanoRatioPct = $frozenKg > 0 ? round(($guanoKg / $frozenKg) * 100, 2) : null;

        $incomplete = $missingFreshBaseline || (bool) $output['incomplete'];
        $unavailableReason = $missingFreshBaseline
            ? 'missing_fresh_reception_baseline'
            : ($output['unavailable_reason'] ?? null);

        $isEmpty = !$incomplete && $freshKg <= 0 && $frozenKg <= 0 && $guanoKg <= 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $unavailableReason,
            'incomplete_details' => $output['incomplete_details'],
            'metrics' => [
                'fresh_reception_kg' => $freshKg,
                'frozen_weight_kg' => $frozenKg,
                'guano_weight_kg' => $guanoKg,
                'equilibrium_kg' => $equilibriumKg,
                'equilibrium_status' => $equilibriumKg >= 0 ? 'surplus' : 'shortage',
                'frozen_yield_pct' => $frozenYieldPct,
                'guano_ratio_pct' => $guanoRatioPct,
            ],
        ];
    }

    private function computeShippingsSales(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        $row = DB::table('shippings')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->selectRaw('
                COUNT(*) as shipping_count,
                COALESCE(SUM(total_weight), 0) as total_weight_kg,
                COALESCE(SUM(total_price), 0) as total_value_ht_mad,
                COALESCE(SUM(CASE WHEN invoice_id IS NOT NULL THEN 1 ELSE 0 END), 0) as invoiced_count,
                COALESCE(SUM(CASE WHEN invoice_id IS NULL AND allow_invoice = 1 THEN 1 ELSE 0 END), 0) as pending_invoice_count,
                COALESCE(SUM(CASE WHEN total_weight IS NULL OR total_price IS NULL THEN 1 ELSE 0 END), 0) as missing_totals_count
            ')
            ->first();

        $count = (int) ($row->shipping_count ?? 0);
        $missingCount = (int) ($row->missing_totals_count ?? 0);
        $incomplete = $missingCount > 0;
        $weightKg = round((float) ($row->total_weight_kg ?? 0), 2);

        return [
            'status' => $incomplete ? 'incomplete' : ($count === 0 ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_shipping_totals' : null,
            'incomplete_details' => $incomplete ? ['incomplete_count' => $missingCount] : null,
            'metrics' => [
                'total_weight_kg' => $weightKg,
                'total_weight_tonnes' => round($weightKg / 1000, 3),
                'total_value_ht_mad' => round((float) ($row->total_value_ht_mad ?? 0), 2),
                'shipping_count' => $count,
                'invoiced_count' => (int) ($row->invoiced_count ?? 0),
                'pending_invoice_count' => (int) ($row->pending_invoice_count ?? 0),
            ],
        ];
    }

    private function computeWarehouseMerchandiseStock(
        string $dateEnd,
        ?int $warehouseId,
        string $stockRegime
    ): array {
        $normalizedRegime = in_array($stockRegime, ['all', 'company', 'third_party', 'packaging'], true)
            ? $stockRegime
            : 'all';

        $whIds = $warehouseId !== null ? [$warehouseId] : [];

        $scopesToQuery = match ($normalizedRegime) {
            'company' => ['company'],
            'third_party' => ['client'], // Map SPEC stock_regime='third_party' -> WarehouseHubService scope='client'
            'packaging' => ['packaging'],
            default => ['company', 'client', 'packaging'],
        };

        $scopeData = [
            'company' => ['qty' => 0.0, 'val' => 0.0, 'lots' => 0],
            'client' => ['qty' => 0.0, 'val' => 0.0, 'lots' => 0],
            'packaging' => ['qty' => 0.0, 'val' => 0.0, 'lots' => 0],
        ];

        foreach ($scopesToQuery as $scope) {
            $overview = $this->warehouseHub->getOverview([
                'scope' => $scope,
                'warehouse_ids' => $whIds,
                'status' => 'in_stock',
                'valuation_mode' => 'auto',
                'date_end' => $dateEnd,
            ]);

            $kpis = $overview['kpis'] ?? [];
            $scopeData[$scope] = [
                'qty' => round((float) ($kpis['total_remaining_qty'] ?? 0), 2),
                'val' => round((float) ($kpis['total_valuation'] ?? 0), 2),
                'lots' => (int) ($kpis['active_balances_count'] ?? 0),
            ];
        }

        // Slim historical query as of $dateEnd to detect active lots lacking valuation (zero N+1)
        $endBound = $this->dateUpperBound($dateEnd);
        $opAggQuery = DB::table('warehouse_balance_operations as wbo')
            ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereNull('wb.deleted_at')
            ->whereNull('wbo.deleted_at')
            ->where('wb.date', '<=', $endBound)
            ->where('wbo.date', '<=', $endBound)
            ->groupBy('wbo.warehouse_balance_id')
            ->selectRaw('
                wbo.warehouse_balance_id,
                COALESCE(SUM(wbo.weight), 0) as out_weight_before_ref,
                COALESCE(SUM(wbo.package_count), 0) as out_packages_before_ref
            ');

        $opAggMap = [];
        foreach ($opAggQuery->get() as $agg) {
            $opAggMap[(int) $agg->warehouse_balance_id] = $agg;
        }

        $lotsQuery = DB::table('warehouse_balances as wb')
            ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
            ->whereNull('w.deleted_at')
            ->whereNull('wb.deleted_at')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->where('wb.warehouse_operation', 'stock_in')
            ->where('wb.date', '<=', $endBound)
            ->select([
                'wb.id',
                'wb.warehouse_id',
                'wb.stockable_type',
                'wb.stockable_id',
                'wb.total_weight',
                'wb.package_count',
                'wb.unit_price',
                'wb.total_price',
                'w.stock_type',
                'w.warehouse_type',
                'w.is_carton_source',
            ]);

        if ($warehouseId !== null) {
            $lotsQuery->where('wb.warehouse_id', $warehouseId);
        }

        if ($normalizedRegime === 'company') {
            $lotsQuery->where('w.stock_type', Warehouse::STOCK_TYPE_COMPANY)
                ->where(function (Builder $q) {
                    $q->where('w.is_carton_source', false)->orWhereNull('w.is_carton_source');
                })
                ->where(function (Builder $q) {
                    $q->whereNull('w.warehouse_type')->orWhere('w.warehouse_type', '!=', 'PackageType');
                });
        } elseif ($normalizedRegime === 'third_party') {
            $lotsQuery->where('w.stock_type', Warehouse::STOCK_TYPE_THIRD_PARTY)
                ->where(function (Builder $q) {
                    $q->where('w.is_carton_source', false)->orWhereNull('w.is_carton_source');
                })
                ->where(function (Builder $q) {
                    $q->whereNull('w.warehouse_type')->orWhere('w.warehouse_type', '!=', 'PackageType');
                });
        } elseif ($normalizedRegime === 'packaging') {
            $lotsQuery->where(function (Builder $q) {
                $q->where('w.is_carton_source', true)
                    ->orWhere('w.warehouse_type', 'PackageType');
            });
        }

        $activeLots = $lotsQuery->get();
        $unvaluedLotsCount = 0;

        if ($activeLots->isNotEmpty()) {
            // Preload WAP rules once so checking every lot executes zero extra queries
            $wapRules = FishTypeWap::orderBy('date_start', 'desc')->orderBy('id', 'desc')->get();

            foreach ($activeLots as $lot) {
                $st = (string) ($lot->stockable_type ?? '');
                $isPackage = str_contains($st, 'PackageType');
                $opInfo = $opAggMap[(int) $lot->id] ?? null;

                $initialQty = $isPackage
                    ? round((float) ($lot->package_count ?? 0), 2)
                    : round((float) ($lot->total_weight ?? 0), 2);
                $outQty = $isPackage
                    ? round((float) ($opInfo->out_packages_before_ref ?? 0), 2)
                    : round((float) ($opInfo->out_weight_before_ref ?? 0), 2);
                $historicalRemainingQty = max(0.0, round($initialQty - $outQty, 2));

                if ($historicalRemainingQty <= 0) {
                    continue;
                }

                $isFish = str_contains($st, 'FishType');
                if ($isFish) {
                    $isCompanyStock = Warehouse::normalizeStockType($lot->stock_type) === Warehouse::STOCK_TYPE_COMPANY;
                    $rule = FishTypeWap::resolveRuleFromCollection(
                        $wapRules,
                        (int) $lot->stockable_id,
                        (int) $lot->warehouse_id,
                        $dateEnd,
                        'auto',
                        $isCompanyStock
                    );
                    $hasWap = $rule !== null && (float) $rule->wap > 0;
                    $hasHistorical = (float) ($lot->unit_price ?? 0) > 0 || (float) ($lot->total_price ?? 0) > 0;
                    if (!$hasWap && !$hasHistorical) {
                        $unvaluedLotsCount++;
                    }
                } else {
                    if ((float) ($lot->unit_price ?? 0) <= 0 && (float) ($lot->total_price ?? 0) <= 0) {
                        $unvaluedLotsCount++;
                    }
                }
            }
        }

        $companyKg = $scopeData['company']['qty'];
        $clientKg = $scopeData['client']['qty'];
        $totalMerchKg = round($companyKg + $clientKg, 2);
        $totalMerchVal = round($scopeData['company']['val'] + $scopeData['client']['val'], 2);
        $totalLots = $scopeData['company']['lots'] + $scopeData['client']['lots'] + $scopeData['packaging']['lots'];

        $incomplete = $unvaluedLotsCount > 0;
        $isEmpty = !$incomplete && $totalLots === 0 && $totalMerchKg <= 0 && $scopeData['packaging']['qty'] <= 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_wap_valuation' : null,
            'incomplete_details' => $incomplete ? ['unvalued_lots_count' => $unvaluedLotsCount] : null,
            'metrics' => [
                'active_stock_regime' => $normalizedRegime,
                'company_weight_kg' => $companyKg,
                'company_weight_tonnes' => round($companyKg / 1000, 3),
                'company_valuation_mad' => $scopeData['company']['val'],
                'company_lots_count' => $scopeData['company']['lots'],
                'client_weight_kg' => $clientKg,
                'client_weight_tonnes' => round($clientKg / 1000, 3),
                'client_valuation_mad' => $scopeData['client']['val'],
                'client_lots_count' => $scopeData['client']['lots'],
                'packaging_units' => $scopeData['packaging']['qty'],
                'packaging_valuation_mad' => $scopeData['packaging']['val'],
                'packaging_lots_count' => $scopeData['packaging']['lots'],
                'total_merchandise_weight_kg' => $totalMerchKg,
                'total_merchandise_weight_tonnes' => round($totalMerchKg / 1000, 3),
                'total_merchandise_valuation_mad' => $totalMerchVal,
                'total_lots_count' => $totalLots,
                'unvalued_lots_count' => $unvaluedLotsCount,
            ],
        ];
    }

    private function computeWarehouseStorageRevenue(
        string $dateStart,
        string $dateEnd,
        ?int $warehouseId
    ): array {
        $startCarbon = Carbon::parse($dateStart);
        $endCarbon = Carbon::parse($dateEnd);
        $sy = (int) $startCarbon->year;
        $sm = (int) $startCarbon->month;
        $ey = (int) $endCarbon->year;
        $em = (int) $endCarbon->month;

        $baseQuery = DB::table('storage_invoices as si')
            ->join('warehouses as w', 'w.id', '=', 'si.warehouse_id')
            ->whereNull('si.deleted_at')
            ->whereNull('w.deleted_at')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->where(function (Builder $q) use ($sy, $sm) {
                $q->where('si.year', '>', $sy)
                    ->orWhere(function (Builder $sub) use ($sy, $sm) {
                        $sub->where('si.year', '=', $sy)->where('si.month', '>=', $sm);
                    });
            })
            ->where(function (Builder $q) use ($ey, $em) {
                $q->where('si.year', '<', $ey)
                    ->orWhere(function (Builder $sub) use ($ey, $em) {
                        $sub->where('si.year', '=', $ey)->where('si.month', '<=', $em);
                    });
            });

        if ($warehouseId !== null) {
            $baseQuery->where('si.warehouse_id', $warehouseId);
        }

        $hasTotalHt = Schema::hasColumn('storage_invoices', 'total_ht');
        $hasTvaAmount = Schema::hasColumn('storage_invoices', 'tva_amount');

        $tvaExpr = $hasTvaAmount ? 'COALESCE(si.tva_amount, 0)' : '0';
        $htExpr = $hasTotalHt
            ? "COALESCE(si.total_ht, si.total_amount - {$tvaExpr})"
            : "(si.total_amount - {$tvaExpr})";

        $row = (clone $baseQuery)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN si.status = 'finalized' THEN 1 ELSE 0 END), 0) as invoice_count,
                COALESCE(SUM(CASE WHEN si.status != 'finalized' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN si.status = 'finalized' THEN {$htExpr} ELSE 0 END), 0) as total_ht_mad,
                COALESCE(SUM(CASE WHEN si.status = 'finalized' THEN {$tvaExpr} ELSE 0 END), 0) as total_tva_mad,
                COALESCE(SUM(CASE WHEN si.status = 'finalized' THEN COALESCE(si.total_amount, 0) ELSE 0 END), 0) as total_ttc_mad,
                COALESCE(SUM(CASE WHEN si.status = 'finalized' THEN COALESCE(si.manipulation_in_amount, 0) + COALESCE(si.manipulation_out_amount, 0) ELSE 0 END), 0) as total_manipulation_mad,
                COALESCE(SUM(CASE WHEN si.status = 'finalized' THEN COALESCE(si.sejour_amount, 0) ELSE 0 END), 0) as total_sejour_mad,
                COALESCE(SUM(CASE WHEN si.status = 'finalized' AND si.total_amount IS NULL THEN 1 ELSE 0 END), 0) as missing_amount_count
            ")
            ->first();

        $invoiceCount = (int) ($row->invoice_count ?? 0);
        $missingCount = (int) ($row->missing_amount_count ?? 0);
        $incomplete = $missingCount > 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($invoiceCount === 0 ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_storage_invoice_amount' : null,
            'incomplete_details' => $incomplete ? ['incomplete_count' => $missingCount] : null,
            'metrics' => [
                'total_ht_mad' => round((float) ($row->total_ht_mad ?? 0), 2),
                'total_tva_mad' => round((float) ($row->total_tva_mad ?? 0), 2),
                'total_ttc_mad' => round((float) ($row->total_ttc_mad ?? 0), 2),
                'total_manipulation_mad' => round((float) ($row->total_manipulation_mad ?? 0), 2),
                'total_sejour_mad' => round((float) ($row->total_sejour_mad ?? 0), 2),
                'invoice_count' => $invoiceCount,
                'draft_count' => (int) ($row->draft_count ?? 0),
            ],
        ];
    }

    private function computeWarehouseTransfers(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        $row = DB::table('warehouse_transfers')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->selectRaw('
                COUNT(*) as transfer_count,
                COALESCE(SUM(total_weight), 0) as total_weight_kg,
                COALESCE(SUM(CASE WHEN total_weight IS NULL THEN 1 ELSE 0 END), 0) as missing_weight_count
            ')
            ->first();

        $count = (int) ($row->transfer_count ?? 0);
        $missingCount = (int) ($row->missing_weight_count ?? 0);
        $incomplete = $missingCount > 0;
        $weightKg = round((float) ($row->total_weight_kg ?? 0), 2);

        return [
            'status' => $incomplete ? 'incomplete' : ($count === 0 ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_transfer_weight' : null,
            'incomplete_details' => $incomplete ? ['incomplete_count' => $missingCount] : null,
            'metrics' => [
                'total_weight_kg' => $weightKg,
                'total_weight_tonnes' => round($weightKg / 1000, 3),
                'transfer_count' => $count,
            ],
        ];
    }

    private function computeClientInvoicingRevenue(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $hasCurrencyCol = Schema::hasColumn('client_invoices', 'currency');

        $baseMadQuery = DB::table('client_invoices')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound);

        $excludedForeign = [];
        if ($hasCurrencyCol) {
            $foreignRows = (clone $baseMadQuery)
                ->whereNotNull('currency')
                ->whereRaw("TRIM(currency) != ''")
                ->whereRaw("UPPER(TRIM(currency)) != 'MAD'")
                ->selectRaw("
                    UPPER(TRIM(currency)) as currency,
                    COUNT(*) as cnt,
                    COALESCE(SUM(CASE WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc ELSE COALESCE(total_price, 0) END), 0) as total_native
                ")
                ->groupByRaw('UPPER(TRIM(currency))')
                ->get();

            foreach ($foreignRows as $fr) {
                $excludedForeign[] = [
                    'currency' => (string) $fr->currency,
                    'count' => (int) $fr->cnt,
                    'total_native' => round((float) $fr->total_native, 2),
                ];
            }

            $baseMadQuery->where(function (Builder $q) {
                $q->whereNull('currency')
                    ->orWhereRaw("TRIM(currency) = ''")
                    ->orWhereRaw("UPPER(TRIM(currency)) = 'MAD'");
            });
        }

        $row = $baseMadQuery
            ->selectRaw("
                COUNT(*) as invoice_count,
                COALESCE(SUM(CASE WHEN type_invoice = 'export' THEN 1 ELSE 0 END), 0) as export_invoices_count,
                COALESCE(SUM(CASE
                    WHEN subtotal_ht IS NOT NULL AND subtotal_ht > 0 THEN subtotal_ht
                    WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc - COALESCE(tva_amount, 0)
                    ELSE COALESCE(total_price, 0)
                END), 0) as total_ht_mad,
                COALESCE(SUM(COALESCE(tva_amount, 0)), 0) as total_tva_mad,
                COALESCE(SUM(CASE
                    WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc
                    ELSE COALESCE(total_price, 0)
                END), 0) as total_ttc_mad,
                COALESCE(SUM(COALESCE(total_weight, 0)), 0) as total_weight_kg,
                COALESCE(SUM(CASE
                    WHEN total_price IS NULL AND total_ttc IS NULL AND subtotal_ht IS NULL THEN 1 ELSE 0
                END), 0) as missing_totals_count
            ")
            ->first();

        $count = (int) ($row->invoice_count ?? 0);
        $missingTotals = (int) ($row->missing_totals_count ?? 0);
        $hasForeign = !empty($excludedForeign);
        $incomplete = $hasForeign || $missingTotals > 0;
        $reason = $hasForeign
            ? 'missing_fx_rates_for_foreign_invoices'
            : ($missingTotals > 0 ? 'missing_client_invoice_totals' : null);

        $weightKg = round((float) ($row->total_weight_kg ?? 0), 2);

        return [
            'status' => $incomplete ? 'incomplete' : ($count === 0 ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $reason,
            'incomplete_details' => $hasForeign
                ? ['excluded_foreign_currency' => $excludedForeign]
                : ($missingTotals > 0 ? ['incomplete_count' => $missingTotals] : null),
            'metrics' => [
                'total_ht_mad' => round((float) ($row->total_ht_mad ?? 0), 2),
                'total_tva_mad' => round((float) ($row->total_tva_mad ?? 0), 2),
                'total_ttc_mad' => round((float) ($row->total_ttc_mad ?? 0), 2),
                'total_weight_kg' => $weightKg,
                'total_weight_tonnes' => round($weightKg / 1000, 3),
                'invoice_count' => $count,
                'export_invoices_count' => (int) ($row->export_invoices_count ?? 0),
                'excluded_foreign_currency' => $excludedForeign,
            ],
        ];
    }

    private function computeClientSettlementReceivables(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $today = Carbon::today()->toDateString();
        $hasCurrencyCol = Schema::hasColumn('client_invoices', 'currency');

        $excludedForeign = [];
        if ($hasCurrencyCol) {
            $foreignRows = DB::table('client_invoices')
                ->whereNull('deleted_at')
                ->whereNotNull('currency')
                ->whereRaw("TRIM(currency) != ''")
                ->whereRaw("UPPER(TRIM(currency)) != 'MAD'")
                ->selectRaw("
                    UPPER(TRIM(currency)) as currency,
                    COUNT(*) as cnt,
                    COALESCE(SUM(CASE WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc ELSE COALESCE(total_price, 0) END), 0) as total_native
                ")
                ->groupByRaw('UPPER(TRIM(currency))')
                ->get();

            foreach ($foreignRows as $fr) {
                $excludedForeign[] = [
                    'currency' => (string) $fr->currency,
                    'count' => (int) $fr->cnt,
                    'total_native' => round((float) $fr->total_native, 2),
                ];
            }
        }

        $madPaymentScopeFn = static function (Builder $q) use ($hasCurrencyCol): void {
            if ($hasCurrencyCol) {
                $q->where(function (Builder $sub) {
                    $sub->whereNull('cp.client_invoice_id')
                        ->orWhereNull('inv.currency')
                        ->orWhereRaw("TRIM(inv.currency) = ''")
                        ->orWhereRaw("UPPER(TRIM(inv.currency)) = 'MAD'");
                });
            }
        };

        // Period collected cash (MAD scope: exclude payments linked to non-MAD invoices)
        $payQuery = DB::table('client_payments as cp')
            ->leftJoin('client_invoices as inv', 'inv.id', '=', 'cp.client_invoice_id')
            ->whereNull('cp.deleted_at')
            ->where('cp.date', '>=', $dateStart)
            ->where('cp.date', '<=', $endBound);
        $madPaymentScopeFn($payQuery);
        $payRow = $payQuery
            ->selectRaw('
                COALESCE(SUM(cp.amount), 0) as period_collected_mad,
                COALESCE(SUM(CASE WHEN cp.amount IS NULL THEN 1 ELSE 0 END), 0) as missing_amt
            ')
            ->first();

        $effectiveTotalSql = 'CASE WHEN ci.total_ttc IS NOT NULL AND ci.total_ttc > 0 THEN ci.total_ttc ELSE COALESCE(ci.total_price, 0) END';
        $madScopeFn = static function (Builder $q) use ($hasCurrencyCol): void {
            if ($hasCurrencyCol) {
                $q->where(function (Builder $sub) {
                    $sub->whereNull('ci.currency')
                        ->orWhereRaw("TRIM(ci.currency) = ''")
                        ->orWhereRaw("UPPER(TRIM(ci.currency)) = 'MAD'");
                });
            }
        };

        $directPaidSub = DB::table('client_payments')
            ->whereNull('deleted_at')
            ->whereNotNull('client_invoice_id')
            ->selectRaw('client_invoice_id, COALESCE(SUM(amount), 0) as direct_paid')
            ->groupBy('client_invoice_id');

        // Live partner net balance (matching InvoiceSettlementService::enrichInvoicesBatch)
        $lifetimeInvoicedQuery = DB::table('client_invoices as ci')
            ->whereNull('ci.deleted_at')
            ->whereNotNull('ci.client_id');
        $madScopeFn($lifetimeInvoicedQuery);
        $lifetimeInvoiced = $lifetimeInvoicedQuery
            ->selectRaw("ci.client_id as partner_id, COALESCE(SUM({$effectiveTotalSql}), 0) as total_inv")
            ->groupBy('ci.client_id')
            ->pluck('total_inv', 'partner_id');

        $lifetimePaidQuery = DB::table('client_payments as cp')
            ->leftJoin('client_invoices as inv', 'inv.id', '=', 'cp.client_invoice_id')
            ->whereNull('cp.deleted_at')
            ->whereNotNull('cp.client_id');
        $madPaymentScopeFn($lifetimePaidQuery);
        $lifetimePaid = $lifetimePaidQuery
            ->selectRaw('cp.client_id as partner_id, COALESCE(SUM(cp.amount), 0) as total_pay')
            ->groupBy('cp.client_id')
            ->pluck('total_pay', 'partner_id');

        $unsettledPartnerIds = [];
        foreach ($lifetimeInvoiced as $pid => $invSum) {
            $net = round((float) $invSum - (float) ($lifetimePaid[$pid] ?? 0), 2);
            if ($net > 0.005) {
                $unsettledPartnerIds[] = (int) $pid;
            }
        }

        // Period invoiced outstanding (grouped SQL, respecting settled partners)
        $periodOutstanding = 0.0;
        if (!empty($unsettledPartnerIds) || DB::table('client_invoices')->whereNull('deleted_at')->whereNull('client_id')->exists()) {
            $periodOutQuery = DB::table('client_invoices as ci')
                ->leftJoinSub($directPaidSub, 'dp', 'dp.client_invoice_id', '=', 'ci.id')
                ->whereNull('ci.deleted_at')
                ->where('ci.date', '>=', $dateStart)
                ->where('ci.date', '<=', $endBound)
                ->where(function (Builder $q) use ($unsettledPartnerIds) {
                    if (!empty($unsettledPartnerIds)) {
                        $q->whereIn('ci.client_id', $unsettledPartnerIds)->orWhereNull('ci.client_id');
                    } else {
                        $q->whereNull('ci.client_id');
                    }
                });
            $madScopeFn($periodOutQuery);

            $periodOutExpr = "({$effectiveTotalSql}) - COALESCE(dp.direct_paid, 0)";
            $periodOutRow = $periodOutQuery
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$periodOutExpr}) > 0 THEN ({$periodOutExpr}) ELSE 0 END), 0) as outstanding_mad")
                ->first();
            $periodOutstanding = round((float) ($periodOutRow->outstanding_mad ?? 0), 2);
        }

        $overdueCount = 0;
        $overdueAmountMad = 0.0;

        if (!empty($unsettledPartnerIds) || DB::table('client_invoices')->whereNull('deleted_at')->whereNull('client_id')->exists()) {
            $dueDateExpr = $this->effectiveDueDateSql('ci', 'c');
            $remExpr = "({$effectiveTotalSql}) - COALESCE(dp.direct_paid, 0)";

            $overdueQuery = DB::table('client_invoices as ci')
                ->leftJoin('clients as c', 'c.id', '=', 'ci.client_id')
                ->leftJoinSub($directPaidSub, 'dp', 'dp.client_invoice_id', '=', 'ci.id')
                ->whereNull('ci.deleted_at')
                ->whereRaw("({$effectiveTotalSql}) > 0.005")
                ->whereRaw("({$remExpr}) > 0.005")
                ->whereRaw("{$dueDateExpr} IS NOT NULL")
                ->whereRaw("{$dueDateExpr} <= ?", [$today])
                ->where(function (Builder $q) use ($unsettledPartnerIds) {
                    if (!empty($unsettledPartnerIds)) {
                        $q->whereIn('ci.client_id', $unsettledPartnerIds)->orWhereNull('ci.client_id');
                    } else {
                        $q->whereNull('ci.client_id');
                    }
                });
            $madScopeFn($overdueQuery);

            $overdueRow = $overdueQuery
                ->selectRaw("
                    COUNT(*) as overdue_count,
                    COALESCE(SUM({$remExpr}), 0) as overdue_amount_mad
                ")
                ->first();

            $overdueCount = (int) ($overdueRow->overdue_count ?? 0);
            $overdueAmountMad = round((float) ($overdueRow->overdue_amount_mad ?? 0), 2);
        }

        $periodCollected = round((float) ($payRow->period_collected_mad ?? 0), 2);

        $hasForeign = !empty($excludedForeign);
        $missingPayAmt = ((int) ($payRow->missing_amt ?? 0)) > 0;
        $incomplete = $hasForeign || $missingPayAmt;
        $reason = $hasForeign
            ? 'missing_fx_rates_for_foreign_invoices'
            : ($missingPayAmt ? 'missing_payment_amounts' : null);

        $isEmpty = !$incomplete && $periodCollected <= 0 && $periodOutstanding <= 0 && $overdueCount === 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $reason,
            'incomplete_details' => $hasForeign ? ['excluded_foreign_currency' => $excludedForeign] : null,
            'metrics' => [
                'period_collected_mad' => $periodCollected,
                'period_invoiced_outstanding_mad' => $periodOutstanding,
                'overdue_snapshot_date' => $today,
                'overdue_count' => $overdueCount,
                'overdue_amount_mad' => $overdueAmountMad,
                'excluded_foreign_currency' => $excludedForeign,
            ],
        ];
    }

    private function computeSupplierInvoicingPayables(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        $invRow = DB::table('supplier_invoices')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->selectRaw('
                COUNT(*) as invoice_count,
                COALESCE(SUM(CASE
                    WHEN subtotal_ht IS NOT NULL AND subtotal_ht > 0 THEN subtotal_ht
                    WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc - COALESCE(tva_amount, 0)
                    ELSE COALESCE(total_price, 0)
                END), 0) as total_ht_mad,
                COALESCE(SUM(COALESCE(tva_amount, 0)), 0) as total_tva_mad,
                COALESCE(SUM(CASE
                    WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc
                    ELSE COALESCE(total_price, 0)
                END), 0) as total_ttc_mad,
                COALESCE(SUM(COALESCE(total_weight, 0)), 0) as total_weight_kg,
                COALESCE(SUM(CASE
                    WHEN total_price IS NULL AND total_ttc IS NULL AND subtotal_ht IS NULL THEN 1 ELSE 0
                END), 0) as missing_totals_count
            ')
            ->first();

        $ordersBase = DB::table('supplier_payment_orders')
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound);

        $madOrdersRow = (clone $ordersBase)
            ->where(function (Builder $q) {
                $q->whereNull('currency')
                    ->orWhereRaw("TRIM(currency) = ''")
                    ->orWhereRaw("UPPER(TRIM(currency)) = 'MAD'");
            })
            ->selectRaw('
                COUNT(*) as payment_orders_count,
                COALESCE(SUM(COALESCE(total_amount, 0)), 0) as payment_orders_total_mad
            ')
            ->first();

        $foreignOrderRows = (clone $ordersBase)
            ->whereNotNull('currency')
            ->whereRaw("TRIM(currency) != ''")
            ->whereRaw("UPPER(TRIM(currency)) != 'MAD'")
            ->selectRaw('
                UPPER(TRIM(currency)) as currency,
                COUNT(*) as cnt,
                COALESCE(SUM(COALESCE(total_amount, 0)), 0) as total_native
            ')
            ->groupByRaw('UPPER(TRIM(currency))')
            ->get();

        $excludedForeignOrders = [];
        foreach ($foreignOrderRows as $fo) {
            $excludedForeignOrders[] = [
                'currency' => (string) $fo->currency,
                'count' => (int) $fo->cnt,
                'total_native' => round((float) $fo->total_native, 2),
            ];
        }

        $invCount = (int) ($invRow->invoice_count ?? 0);
        $ordersCount = (int) ($madOrdersRow->payment_orders_count ?? 0);
        $missingTotals = (int) ($invRow->missing_totals_count ?? 0);
        $hasForeign = !empty($excludedForeignOrders);
        $incomplete = $hasForeign || $missingTotals > 0;
        $reason = $hasForeign
            ? 'missing_fx_rates_for_foreign_payment_orders'
            : ($missingTotals > 0 ? 'missing_supplier_invoice_totals' : null);

        $weightKg = round((float) ($invRow->total_weight_kg ?? 0), 2);
        $isEmpty = !$incomplete && $invCount === 0 && $ordersCount === 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $reason,
            'incomplete_details' => $hasForeign
                ? ['excluded_foreign_currency_orders' => $excludedForeignOrders]
                : ($missingTotals > 0 ? ['incomplete_count' => $missingTotals] : null),
            'metrics' => [
                'total_ht_mad' => round((float) ($invRow->total_ht_mad ?? 0), 2),
                'total_tva_mad' => round((float) ($invRow->total_tva_mad ?? 0), 2),
                'total_ttc_mad' => round((float) ($invRow->total_ttc_mad ?? 0), 2),
                'total_weight_kg' => $weightKg,
                'total_weight_tonnes' => round($weightKg / 1000, 3),
                'invoice_count' => $invCount,
                'payment_orders_count' => $ordersCount,
                'payment_orders_total_mad' => round((float) ($madOrdersRow->payment_orders_total_mad ?? 0), 2),
                'excluded_foreign_currency_orders' => $excludedForeignOrders,
            ],
        ];
    }

    private function computeSupplierSettlementPayables(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $today = Carbon::today()->toDateString();

        $payRow = DB::table('supplier_payments')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->selectRaw('
                COALESCE(SUM(amount), 0) as period_paid_mad,
                COALESCE(SUM(CASE WHEN amount IS NULL THEN 1 ELSE 0 END), 0) as missing_amt
            ')
            ->first();

        $effectiveTotalSql = 'CASE WHEN si.total_ttc IS NOT NULL AND si.total_ttc > 0 THEN si.total_ttc ELSE COALESCE(si.total_price, 0) END';

        $directPaidSub = DB::table('supplier_payments')
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_invoice_id')
            ->selectRaw('supplier_invoice_id, COALESCE(SUM(amount), 0) as direct_paid')
            ->groupBy('supplier_invoice_id');

        $lifetimeInvoiced = DB::table('supplier_invoices as si')
            ->whereNull('si.deleted_at')
            ->whereNotNull('si.supplier_id')
            ->selectRaw("si.supplier_id as partner_id, COALESCE(SUM({$effectiveTotalSql}), 0) as total_inv")
            ->groupBy('si.supplier_id')
            ->pluck('total_inv', 'partner_id');

        $lifetimePaid = DB::table('supplier_payments')
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_id')
            ->selectRaw('supplier_id as partner_id, COALESCE(SUM(amount), 0) as total_pay')
            ->groupBy('supplier_id')
            ->pluck('total_pay', 'partner_id');

        $unsettledPartnerIds = [];
        foreach ($lifetimeInvoiced as $pid => $invSum) {
            $net = round((float) $invSum - (float) ($lifetimePaid[$pid] ?? 0), 2);
            if ($net > 0.005) {
                $unsettledPartnerIds[] = (int) $pid;
            }
        }

        $periodOutstanding = 0.0;
        if (!empty($unsettledPartnerIds) || DB::table('supplier_invoices')->whereNull('deleted_at')->whereNull('supplier_id')->exists()) {
            $periodOutExpr = "({$effectiveTotalSql}) - COALESCE(dp.direct_paid, 0)";
            $periodOutRow = DB::table('supplier_invoices as si')
                ->leftJoinSub($directPaidSub, 'dp', 'dp.supplier_invoice_id', '=', 'si.id')
                ->whereNull('si.deleted_at')
                ->where('si.date', '>=', $dateStart)
                ->where('si.date', '<=', $endBound)
                ->where(function (Builder $q) use ($unsettledPartnerIds) {
                    if (!empty($unsettledPartnerIds)) {
                        $q->whereIn('si.supplier_id', $unsettledPartnerIds)->orWhereNull('si.supplier_id');
                    } else {
                        $q->whereNull('si.supplier_id');
                    }
                })
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$periodOutExpr}) > 0 THEN ({$periodOutExpr}) ELSE 0 END), 0) as outstanding_mad")
                ->first();
            $periodOutstanding = round((float) ($periodOutRow->outstanding_mad ?? 0), 2);
        }

        $overdueCount = 0;
        $overdueAmountMad = 0.0;

        if (!empty($unsettledPartnerIds) || DB::table('supplier_invoices')->whereNull('deleted_at')->whereNull('supplier_id')->exists()) {
            $dueDateExpr = $this->effectiveDueDateSql('si', 's');
            $remExpr = "({$effectiveTotalSql}) - COALESCE(dp.direct_paid, 0)";

            $overdueRow = DB::table('supplier_invoices as si')
                ->leftJoin('suppliers as s', 's.id', '=', 'si.supplier_id')
                ->leftJoinSub($directPaidSub, 'dp', 'dp.supplier_invoice_id', '=', 'si.id')
                ->whereNull('si.deleted_at')
                ->whereRaw("({$effectiveTotalSql}) > 0.005")
                ->whereRaw("({$remExpr}) > 0.005")
                ->whereRaw("{$dueDateExpr} IS NOT NULL")
                ->whereRaw("{$dueDateExpr} <= ?", [$today])
                ->where(function (Builder $q) use ($unsettledPartnerIds) {
                    if (!empty($unsettledPartnerIds)) {
                        $q->whereIn('si.supplier_id', $unsettledPartnerIds)->orWhereNull('si.supplier_id');
                    } else {
                        $q->whereNull('si.supplier_id');
                    }
                })
                ->selectRaw("
                    COUNT(*) as overdue_count,
                    COALESCE(SUM({$remExpr}), 0) as overdue_amount_mad
                ")
                ->first();

            $overdueCount = (int) ($overdueRow->overdue_count ?? 0);
            $overdueAmountMad = round((float) ($overdueRow->overdue_amount_mad ?? 0), 2);
        }

        $periodPaid = round((float) ($payRow->period_paid_mad ?? 0), 2);
        $incomplete = ((int) ($payRow->missing_amt ?? 0)) > 0;
        $isEmpty = !$incomplete && $periodPaid <= 0 && $periodOutstanding <= 0 && $overdueCount === 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_payment_amounts' : null,
            'incomplete_details' => null,
            'metrics' => [
                'period_paid_mad' => $periodPaid,
                'period_invoiced_outstanding_mad' => $periodOutstanding,
                'overdue_snapshot_date' => $today,
                'overdue_count' => $overdueCount,
                'overdue_amount_mad' => $overdueAmountMad,
            ],
        ];
    }

    private function computeWorkforcePayrollActivity(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        $row = DB::table('fortnight_activities as fa')
            ->whereNull('fa.deleted_at')
            ->where('fa.date', '>=', $dateStart)
            ->where('fa.date', '<=', $endBound)
            ->selectRaw('
                COALESCE(SUM(fa.price), 0) as total_payroll_mad,
                COUNT(fa.id) as activity_days_count,
                COUNT(DISTINCT fa.workforce_id) as active_workers_count,
                COALESCE(SUM(CASE WHEN fa.price IS NULL OR fa.price < 0 THEN 1 ELSE 0 END), 0) as invalid_pay_count
            ')
            ->first();

        $yrExpr = $this->yearExpr('fa.date');
        $moExpr = $this->monthNumExpr('fa.date');

        $distinctFortnights = DB::table('fortnight_activities as fa')
            ->whereNull('fa.deleted_at')
            ->where('fa.date', '>=', $dateStart)
            ->where('fa.date', '<=', $endBound)
            ->selectRaw("DISTINCT fa.workforce_id as wf_id, {$yrExpr} as yr, {$moExpr} as mo, fa.fortnight_period as fp");

        $fortnightSummary = DB::query()
            ->fromSub($distinctFortnights, 'df')
            ->leftJoin('workforce_fortnight_payments as wfp', function ($join) {
                $join->on('wfp.workforce_id', '=', 'df.wf_id')
                    ->on('wfp.year', '=', 'df.yr')
                    ->on('wfp.month', '=', 'df.mo')
                    ->on('wfp.fortnight_period', '=', 'df.fp');
            })
            ->selectRaw('
                COALESCE(SUM(CASE WHEN wfp.is_paid = 1 THEN 1 ELSE 0 END), 0) as paid_fortnights_count,
                COALESCE(SUM(CASE WHEN wfp.is_paid IS NULL OR wfp.is_paid = 0 THEN 1 ELSE 0 END), 0) as unpaid_fortnights_count
            ')
            ->first();

        $daysCount = (int) ($row->activity_days_count ?? 0);
        $totalPayroll = round((float) ($row->total_payroll_mad ?? 0), 2);
        $avgDaily = $daysCount > 0 ? round($totalPayroll / $daysCount, 2) : 0.0;
        $invalidCount = (int) ($row->invalid_pay_count ?? 0);
        $incomplete = $invalidCount > 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($daysCount === 0 ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'invalid_workforce_activity_pay' : null,
            'incomplete_details' => $incomplete ? ['incomplete_count' => $invalidCount] : null,
            'metrics' => [
                'total_payroll_mad' => $totalPayroll,
                'activity_days_count' => $daysCount,
                'active_workers_count' => (int) ($row->active_workers_count ?? 0),
                'avg_daily_pay_mad' => $avgDaily,
                'paid_fortnights_count' => (int) ($fortnightSummary->paid_fortnights_count ?? 0),
                'unpaid_fortnights_count' => (int) ($fortnightSummary->unpaid_fortnights_count ?? 0),
            ],
        ];
    }

    private function computeSparePartsMroStock(string $dateStart, string $dateEnd): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        $stockRow = DB::table('spare_parts')
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->selectRaw('
                COUNT(*) as active_skus_count,
                COALESCE(SUM(COALESCE(current_stock, 0) * COALESCE(unit_price, 0)), 0) as total_stock_value_mad,
                COALESCE(SUM(CASE WHEN current_stock > 0 AND min_stock > 0 AND current_stock <= min_stock THEN 1 ELSE 0 END), 0) as low_stock_count,
                COALESCE(SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END), 0) as out_of_stock_count,
                COALESCE(SUM(CASE WHEN current_stock > 0 AND (unit_price IS NULL OR unit_price <= 0) THEN 1 ELSE 0 END), 0) as unpriced_skus_count
            ')
            ->first();

        $movRow = DB::table('spare_part_movements')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->selectRaw("
                COUNT(*) as period_movements_count,
                COALESCE(SUM(CASE WHEN type = 'stock_in' THEN COALESCE(total_cost, 0) ELSE 0 END), 0) as period_stock_in_cost_mad,
                COALESCE(SUM(CASE WHEN type = 'stock_out' THEN COALESCE(total_cost, 0) ELSE 0 END), 0) as period_stock_out_cost_mad
            ")
            ->first();

        $activeSkus = (int) ($stockRow->active_skus_count ?? 0);
        $unpricedSkus = (int) ($stockRow->unpriced_skus_count ?? 0);
        $movementsCount = (int) ($movRow->period_movements_count ?? 0);
        $incomplete = $unpricedSkus > 0;
        $isEmpty = !$incomplete && $activeSkus === 0 && $movementsCount === 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $incomplete ? 'missing_spare_part_unit_price' : null,
            'incomplete_details' => $incomplete ? ['unpriced_skus_count' => $unpricedSkus] : null,
            'metrics' => [
                'active_skus_count' => $activeSkus,
                'total_stock_value_mad' => round((float) ($stockRow->total_stock_value_mad ?? 0), 2),
                'low_stock_count' => (int) ($stockRow->low_stock_count ?? 0),
                'out_of_stock_count' => (int) ($stockRow->out_of_stock_count ?? 0),
                'unpriced_skus_count' => $unpricedSkus,
                'period_stock_in_cost_mad' => round((float) ($movRow->period_stock_in_cost_mad ?? 0), 2),
                'period_stock_out_cost_mad' => round((float) ($movRow->period_stock_out_cost_mad ?? 0), 2),
                'period_movements_count' => $movementsCount,
            ],
        ];
    }

    private function computeAccountingFecLedger(string $dateStart, string $dateEnd, int $fiscalYear): array
    {
        $endBound = $this->dateUpperBound($dateEnd);

        // Strictly read-only: NEVER call FecExportService::preview() / ensureSeeded() on GET
        $isInitialized = DB::table('accounting_journals')->exists()
            && DB::table('accounting_fec_settings')->exists()
            && DB::table('accounting_account_mappings')->where('fiscal_year', $fiscalYear)->exists();

        $fyValidatedCount = 0;
        $fyDraftCount = 0;
        $readyForCompleteExport = false;
        $sequenceOk = false;
        $mappingsConfirmed = false;

        if ($isInitialized) {
            $autoPosting = $this->autoPosting ?? app(AccountingAutoPostingService::class);
            $sourceInspection = $autoPosting->inspectFiscalYearSources($fiscalYear);

            $coreMappingKeys = [];
            foreach (AccountingReferenceDataService::MAPPING_DEFINITIONS as $mKey => $mDef) {
                if (!empty($mDef['required_core'])) {
                    $coreMappingKeys[] = $mKey;
                }
            }
            $mappingKeysToCheck = array_values(array_unique(array_merge(
                $coreMappingKeys,
                $sourceInspection['required_conditional_mappings'] ?? []
            )));

            $mappingsByKey = DB::table('accounting_account_mappings as m')
                ->leftJoin('accounting_accounts as a', 'a.code', '=', 'm.account_code')
                ->where('m.fiscal_year', $fiscalYear)
                ->get([
                    'm.mapping_key',
                    'm.account_code',
                    'm.is_confirmed',
                    'a.is_active as account_is_active',
                    'a.is_auxiliary as account_is_auxiliary',
                ])
                ->keyBy('mapping_key');

            $unconfirmedMappingCount = 0;
            foreach ($mappingKeysToCheck as $mKey) {
                $row = $mappingsByKey->get($mKey);
                $hasCode = $row !== null && trim((string) ($row->account_code ?? '')) !== '';
                $confirmed = $row !== null && (bool) $row->is_confirmed;
                $activeAccount = $row !== null && (bool) $row->account_is_active && !(bool) $row->account_is_auxiliary;
                if (!$hasCode || !$confirmed || !$activeAccount) {
                    $unconfirmedMappingCount++;
                }
            }
            $mappingsConfirmed = ($unconfirmedMappingCount === 0);

            $fyLines = DB::table('accounting_entries as ae')
                ->leftJoin('accounting_journals as aj', 'aj.id', '=', 'ae.journal_id')
                ->where('ae.fiscal_year', $fiscalYear)
                ->orderBy('ae.entry_number', 'asc')
                ->orderBy('ae.line_number', 'asc')
                ->get([
                    'ae.entry_number',
                    'ae.line_number',
                    'ae.journal_id',
                    'ae.entry_date',
                    'ae.status',
                    'ae.debit',
                    'ae.credit',
                    'ae.document_ref',
                    'ae.document_date',
                    'ae.source_type',
                    'ae.source_id',
                    'ae.justification',
                    'ae.general_account_code',
                    'ae.general_account_label',
                    'ae.label',
                    'ae.validated_at',
                    'aj.code as journal_code',
                    'aj.label as journal_label',
                ]);

            $groupedFy = $fyLines->groupBy('entry_number');
            $validatedEntryNumbers = [];
            $draftEntryNumbers = [];
            $allEntryNumbers = [];
            $fyValidatedDebitCents = 0;
            $fyValidatedCreditCents = 0;
            $hasDuplicateOrInconsistent = false;
            $hasUnbalancedEntry = false;
            $hasMissingDocOrFields = false;

            foreach ($groupedFy as $entryNum => $entryLines) {
                $num = (int) $entryNum;
                $allEntryNumbers[] = $num;

                $statuses = $entryLines->pluck('status')->unique()->values()->all();
                $journalIds = $entryLines->pluck('journal_id')->unique()->values()->all();
                $entryDates = $entryLines->map(static fn (object $l): string => substr((string) $l->entry_date, 0, 10))->unique()->values()->all();
                $lineNumbers = $entryLines->pluck('line_number')->map(static fn ($v): int => (int) $v)->all();

                if (
                    count($statuses) > 1
                    || count($journalIds) > 1
                    || count($entryDates) > 1
                    || count($lineNumbers) !== count(array_unique($lineNumbers))
                ) {
                    $hasDuplicateOrInconsistent = true;
                }

                $isValidated = count($statuses) === 1 && $statuses[0] === AccountingEntry::STATUS_VALIDATED;
                if ($isValidated) {
                    $validatedEntryNumbers[] = $num;
                } else {
                    $draftEntryNumbers[] = $num;
                }

                $entryDebitCents = 0;
                $entryCreditCents = 0;
                foreach ($entryLines as $line) {
                    $d = AccountingEntryService::toCents($line->debit);
                    $c = AccountingEntryService::toCents($line->credit);
                    $entryDebitCents += $d;
                    $entryCreditCents += $c;
                    if ($isValidated) {
                        $fyValidatedDebitCents += $d;
                        $fyValidatedCreditCents += $c;
                    }

                    $isOdSpecial = in_array(
                        $line->source_type,
                        [AccountingEntry::SOURCE_MANUAL_OD, AccountingEntry::SOURCE_REVERSAL],
                        true
                    );
                    $hasDocRef = trim((string) ($line->document_ref ?? '')) !== '';
                    $hasDocDate = $line->document_date !== null;
                    $hasSource = !empty($line->source_type) && !empty($line->source_id);
                    $hasJustif = mb_strlen(trim((string) ($line->justification ?? ''))) >= 5;
                    if (!$hasDocRef || !$hasDocDate || ($isOdSpecial && !$hasJustif) || (!$isOdSpecial && !$hasSource)) {
                        $hasMissingDocOrFields = true;
                    }

                    if ($isValidated) {
                        if (
                            empty($line->journal_code)
                            || empty($line->journal_label)
                            || $line->entry_date === null
                            || trim((string) $line->general_account_code) === ''
                            || trim((string) $line->general_account_label) === ''
                            || trim((string) $line->label) === ''
                            || $line->validated_at === null
                        ) {
                            $hasMissingDocOrFields = true;
                        }
                    }
                }

                if ($entryDebitCents <= 0 || $entryDebitCents !== $entryCreditCents) {
                    $hasUnbalancedEntry = true;
                }
            }

            $fyValidatedCount = count($validatedEntryNumbers);
            $fyDraftCount = count($draftEntryNumbers);

            $missingAllGaps = $this->findSequenceGaps($allEntryNumbers);
            $missingValidatedGaps = !empty($validatedEntryNumbers) ? $this->findSequenceGaps($validatedEntryNumbers) : [];
            $draftInducedGaps = array_values(array_diff($missingValidatedGaps, $missingAllGaps));
            $sequenceOk = !$hasDuplicateOrInconsistent && empty($missingAllGaps) && empty($draftInducedGaps);

            $fyBalanced = ($fyValidatedDebitCents === $fyValidatedCreditCents) && !$hasUnbalancedEntry;

            $readyForCompleteExport = $mappingsConfirmed
                && $fyValidatedCount > 0
                && $sequenceOk
                && $fyBalanced
                && !$hasMissingDocOrFields
                && $fyDraftCount === 0
                && ((int) ($sourceInspection['unposted_count'] ?? 0)) === 0
                && empty($sourceInspection['anomalies']);
        } else {
            $fyValidatedCount = (int) DB::table('accounting_entries')
                ->where('fiscal_year', $fiscalYear)
                ->where('status', AccountingEntry::STATUS_VALIDATED)
                ->distinct()
                ->count('entry_number');
            $fyDraftCount = (int) DB::table('accounting_entries')
                ->where('fiscal_year', $fiscalYear)
                ->where('status', AccountingEntry::STATUS_DRAFT)
                ->distinct()
                ->count('entry_number');
        }

        // Strict safeguard: ONLY status='validated' lines in fiscalYear + period enter official monetary figures
        $validatedLines = DB::table('accounting_entries')
            ->where('fiscal_year', $fiscalYear)
            ->where('status', AccountingEntry::STATUS_VALIDATED)
            ->where('entry_date', '>=', $dateStart)
            ->where('entry_date', '<=', $endBound)
            ->get(['entry_number', 'general_account_code', 'debit', 'credit']);

        $validatedEntryNumbers = [];
        $debitCents = 0;
        $creditCents = 0;
        $class7Cents = 0;
        $class6Cents = 0;

        foreach ($validatedLines as $line) {
            $validatedEntryNumbers[(int) $line->entry_number] = true;
            $d = AccountingEntryService::toCents($line->debit);
            $c = AccountingEntryService::toCents($line->credit);
            $debitCents += $d;
            $creditCents += $c;

            $acc = trim((string) ($line->general_account_code ?? ''));
            if (str_starts_with($acc, '7')) {
                $class7Cents += ($c - $d);
            } elseif (str_starts_with($acc, '6')) {
                $class6Cents += ($d - $c);
            }
        }

        $validatedEntriesCount = count($validatedEntryNumbers);
        $isBalanced = $debitCents === $creditCents;
        $netResultCents = $class7Cents - $class6Cents;

        $periodDraftCount = (int) DB::table('accounting_entries')
            ->where('fiscal_year', $fiscalYear)
            ->where('status', AccountingEntry::STATUS_DRAFT)
            ->where('entry_date', '>=', $dateStart)
            ->where('entry_date', '<=', $endBound)
            ->distinct()
            ->count('entry_number');

        $multiYearClamped = (int) substr($dateStart, 0, 4) !== (int) substr($dateEnd, 0, 4);
        $onlyDraftsExist = $validatedEntriesCount === 0
            && ($periodDraftCount > 0 || ($fyValidatedCount === 0 && $fyDraftCount > 0));

        $incomplete = false;
        $unavailableReason = null;

        if (!$isInitialized) {
            $incomplete = true;
            $unavailableReason = 'accounting_fec_not_initialized';
        } elseif ($multiYearClamped) {
            $incomplete = true;
            $unavailableReason = 'multi_year_range_clamped_to_fiscal_year';
        } elseif ($onlyDraftsExist) {
            $incomplete = true;
            $unavailableReason = 'only_draft_accounting_entries_exist';
        } elseif (!$isBalanced) {
            $incomplete = true;
            $unavailableReason = 'unbalanced_validated_ledger';
        }

        $isEmpty = !$incomplete && $validatedEntriesCount === 0 && $periodDraftCount === 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $unavailableReason,
            'incomplete_details' => $periodDraftCount > 0 || $fyDraftCount > 0 ? [
                'period_draft_entries_count' => $periodDraftCount,
                'fiscal_year_draft_entries_count' => $fyDraftCount,
            ] : null,
            'metrics' => [
                'fiscal_year' => $fiscalYear,
                'validated_entries_count' => $validatedEntriesCount,
                'validated_total_debit_mad' => round((float) AccountingEntryService::fromCents($debitCents), 2),
                'validated_total_credit_mad' => round((float) AccountingEntryService::fromCents($creditCents), 2),
                'is_balanced' => $isBalanced,
                'class_7_revenue_mad' => round((float) AccountingEntryService::fromCents($class7Cents), 2),
                'class_6_expense_mad' => round((float) AccountingEntryService::fromCents($class6Cents), 2),
                'validated_net_result_mad' => round((float) AccountingEntryService::fromCents($netResultCents), 2),
                'period_draft_entries_count' => $periodDraftCount,
                'fiscal_year_draft_entries_count' => $fyDraftCount,
                'fiscal_year_validated_entries_count' => $fyValidatedCount,
                'ready_for_complete_export' => $readyForCompleteExport,
                'sequence_ok' => $sequenceOk,
                'mappings_confirmed' => $mappingsConfirmed,
            ],
        ];
    }

    private function computeOperationalTradingSpread(string $dateStart, string $dateEnd): array
    {
        $ship = $this->computeShippingsSales($dateStart, $dateEnd);
        $chg = $this->computeChargesPurchases($dateStart, $dateEnd);
        $wf = $this->computeWorkforcePayrollActivity($dateStart, $dateEnd);

        $salesHt = (float) $ship['metrics']['total_value_ht_mad'];
        $chargesHt = (float) $chg['metrics']['total_ht_mad'];
        $payroll = (float) $wf['metrics']['total_payroll_mad'];
        $spread = round($salesHt - $chargesHt - $payroll, 2);

        $incomplete = (bool) ($ship['incomplete'] || $chg['incomplete'] || $wf['incomplete']);
        $unavailableReason = $ship['unavailable_reason']
            ?? $chg['unavailable_reason']
            ?? $wf['unavailable_reason']
            ?? null;

        $isEmpty = !$incomplete
            && (int) $ship['metrics']['shipping_count'] === 0
            && (int) $chg['metrics']['record_count'] === 0
            && (int) $wf['metrics']['activity_days_count'] === 0;

        return [
            'status' => $incomplete ? 'incomplete' : ($isEmpty ? 'empty' : 'ok'),
            'incomplete' => $incomplete,
            'unavailable_reason' => $unavailableReason,
            'incomplete_details' => null,
            'metrics' => [
                'sales_dispatches_ht_mad' => $salesHt,
                'charges_purchases_ht_mad' => $chargesHt,
                'workforce_payroll_mad' => $payroll,
                'operational_spread_mad' => $spread,
            ],
        ];
    }

    // ════════════════════════════════════════════════════════════════════════
    // AUTHORIZED CHARTS BUILDER
    // ════════════════════════════════════════════════════════════════════════

    /**
     * @param array<string, bool> $permissionsMap
     * @param array<string, mixed> $params
     * @param array<string, array<string, mixed>> $kpiById
     * @return array<string, array<string, mixed>>
     */
    private function buildAuthorizedCharts(array $permissionsMap, array $params, array $kpiById): array
    {
        $dateStart = (string) $params['date_start'];
        $dateEnd = (string) $params['date_end'];
        $granularity = (string) $params['granularity'];
        $endBound = $this->dateUpperBound($dateEnd);
        $buckets = $this->generatePeriodBuckets($dateStart, $dateEnd, $granularity);

        $charts = [];

        // 1. operations_value_timeseries
        $opsSeries = [];
        if (!empty($permissionsMap['charges.view'])) {
            $pExpr = $this->periodSelectExpr('date', $granularity);
            $rows = DB::table('charges')
                ->whereNull('deleted_at')
                ->where('date', '>=', $dateStart)
                ->where('date', '<=', $endBound)
                ->selectRaw("{$pExpr} as period, COALESCE(SUM(total_price), 0) as val")
                ->groupByRaw($pExpr)
                ->pluck('val', 'period');

            $opsSeries[] = [
                'key' => 'charges_ht',
                'label_key' => 'kpi_series_charges_ht',
                'unit' => 'MAD',
                'data' => array_map(static fn (string $b): float => round((float) ($rows[$b] ?? 0), 2), $buckets),
            ];
        }

        if (!empty($permissionsMap['shippings.view'])) {
            $pExpr = $this->periodSelectExpr('date', $granularity);
            $rows = DB::table('shippings')
                ->whereNull('deleted_at')
                ->where('date', '>=', $dateStart)
                ->where('date', '<=', $endBound)
                ->selectRaw("{$pExpr} as period, COALESCE(SUM(total_price), 0) as val")
                ->groupByRaw($pExpr)
                ->pluck('val', 'period');

            $opsSeries[] = [
                'key' => 'shippings_ht',
                'label_key' => 'kpi_series_shippings_ht',
                'unit' => 'MAD',
                'data' => array_map(static fn (string $b): float => round((float) ($rows[$b] ?? 0), 2), $buckets),
            ];
        }

        if (!empty($permissionsMap['workforce.statistics'])) {
            $pExpr = $this->periodSelectExpr('date', $granularity);
            $rows = DB::table('fortnight_activities')
                ->whereNull('deleted_at')
                ->where('date', '>=', $dateStart)
                ->where('date', '<=', $endBound)
                ->selectRaw("{$pExpr} as period, COALESCE(SUM(price), 0) as val")
                ->groupByRaw($pExpr)
                ->pluck('val', 'period');

            $opsSeries[] = [
                'key' => 'workforce_payroll',
                'label_key' => 'kpi_series_workforce_payroll',
                'unit' => 'MAD',
                'data' => array_map(static fn (string $b): float => round((float) ($rows[$b] ?? 0), 2), $buckets),
            ];
        }

        if (!empty($opsSeries)) {
            $charts['operations_value_timeseries'] = [
                'chart_type' => 'line',
                'title_key' => 'kpi_chart_operations_timeseries',
                'categories' => $buckets,
                'series' => $opsSeries,
            ];
        }

        // 2. production_mass_balance
        if (!empty($permissionsMap['production.view'])) {
            $massSeries = [];

            if (!empty($permissionsMap['charges.view'])) {
                $cpExpr = $this->periodSelectExpr('c.date', $granularity);
                $freshRows = DB::table('detail_charges as dc')
                    ->join('charges as c', 'c.id', '=', 'dc.charge_id')
                    ->join('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
                    ->join('fish_types as ft', function ($join) {
                        $join->on('ft.id', '=', 'dc.stockable_id')
                            ->whereIn('dc.stockable_type', ['FishType', 'App\\Models\\FishType']);
                    })
                    ->whereNull('dc.deleted_at')
                    ->whereNull('c.deleted_at')
                    ->whereNull('cc.deleted_at')
                    ->where('cc.is_production', true)
                    ->where('ft.type', 'fresh')
                    ->where('c.date', '>=', $dateStart)
                    ->where('c.date', '<=', $endBound)
                    ->selectRaw("{$cpExpr} as period, COALESCE(SUM(dc.weight), 0) as val")
                    ->groupByRaw($cpExpr)
                    ->pluck('val', 'period');

                $massSeries[] = [
                    'key' => 'fresh_reception_kg',
                    'label_key' => 'kpi_series_fresh_reception',
                    'unit' => 'kg',
                    'data' => array_map(static fn (string $b): float => round((float) ($freshRows[$b] ?? 0), 2), $buckets),
                ];
            }

            $ppExpr = $this->periodSelectExpr('p.date', $granularity);
            $frozenRows = DB::table('detail_productions as dp')
                ->join('productions as p', 'p.id', '=', 'dp.production_id')
                ->join('fish_types as ft', function ($join) {
                    $join->on('ft.id', '=', 'dp.stockable_id')
                        ->whereIn('dp.stockable_type', ['FishType', 'App\\Models\\FishType']);
                })
                ->whereNull('dp.deleted_at')
                ->whereNull('p.deleted_at')
                ->where('ft.type', 'frozen')
                ->where('p.date', '>=', $dateStart)
                ->where('p.date', '<=', $endBound)
                ->selectRaw("{$ppExpr} as period, COALESCE(SUM(dp.weight), 0) as val")
                ->groupByRaw($ppExpr)
                ->pluck('val', 'period');

            $guanoRows = DB::table('detail_productions as dp')
                ->join('productions as p', 'p.id', '=', 'dp.production_id')
                ->whereNull('dp.deleted_at')
                ->whereNull('p.deleted_at')
                ->whereIn('dp.stockable_type', ['GuanoType', 'App\\Models\\GuanoType'])
                ->where('p.date', '>=', $dateStart)
                ->where('p.date', '<=', $endBound)
                ->selectRaw("{$ppExpr} as period, COALESCE(SUM(dp.weight), 0) as val")
                ->groupByRaw($ppExpr)
                ->pluck('val', 'period');

            $massSeries[] = [
                'key' => 'frozen_production_kg',
                'label_key' => 'kpi_series_frozen_production',
                'unit' => 'kg',
                'data' => array_map(static fn (string $b): float => round((float) ($frozenRows[$b] ?? 0), 2), $buckets),
            ];
            $massSeries[] = [
                'key' => 'guano_production_kg',
                'label_key' => 'kpi_series_guano_production',
                'unit' => 'kg',
                'data' => array_map(static fn (string $b): float => round((float) ($guanoRows[$b] ?? 0), 2), $buckets),
            ];

            $charts['production_mass_balance'] = [
                'chart_type' => 'bar',
                'title_key' => 'kpi_chart_production_mass_balance',
                'categories' => $buckets,
                'series' => $massSeries,
            ];
        }

        // 3. invoicing_vs_settlement (only includes bars for explicitly authorized KPIs)
        $invCategories = [];
        $invData = [];

        if (isset($kpiById['client_invoicing_revenue'])) {
            $invCategories[] = 'kpi_bar_client_invoiced_ttc';
            $invData[] = (float) ($kpiById['client_invoicing_revenue']['metrics']['total_ttc_mad'] ?? 0);
        }
        if (isset($kpiById['client_settlement_receivables'])) {
            $invCategories[] = 'kpi_bar_client_collected';
            $invData[] = (float) ($kpiById['client_settlement_receivables']['metrics']['period_collected_mad'] ?? 0);
            $invCategories[] = 'kpi_bar_client_overdue';
            $invData[] = (float) ($kpiById['client_settlement_receivables']['metrics']['overdue_amount_mad'] ?? 0);
        }
        if (isset($kpiById['supplier_invoicing_payables'])) {
            $invCategories[] = 'kpi_bar_supplier_invoiced_ttc';
            $invData[] = (float) ($kpiById['supplier_invoicing_payables']['metrics']['total_ttc_mad'] ?? 0);
        }
        if (isset($kpiById['supplier_settlement_payables'])) {
            $invCategories[] = 'kpi_bar_supplier_paid';
            $invData[] = (float) ($kpiById['supplier_settlement_payables']['metrics']['period_paid_mad'] ?? 0);
            $invCategories[] = 'kpi_bar_supplier_overdue';
            $invData[] = (float) ($kpiById['supplier_settlement_payables']['metrics']['overdue_amount_mad'] ?? 0);
        }

        if (!empty($invCategories)) {
            $charts['invoicing_vs_settlement'] = [
                'chart_type' => 'bar',
                'title_key' => 'kpi_chart_invoicing_vs_settlement',
                'categories' => $invCategories,
                'series' => [
                    [
                        'key' => 'amount_mad',
                        'label_key' => 'kpi_unit_mad',
                        'unit' => 'MAD',
                        'data' => $invData,
                    ],
                ],
            ];
        }

        // 4. warehouse_distribution
        if (isset($kpiById['warehouse_merchandise_stock'])) {
            $wm = $kpiById['warehouse_merchandise_stock']['metrics'];
            $charts['warehouse_distribution'] = [
                'chart_type' => 'donut',
                'title_key' => 'kpi_chart_warehouse_distribution',
                'categories' => ['kpi_scope_company', 'kpi_scope_client'],
                'series' => [
                    [
                        'key' => 'weight_kg',
                        'label_key' => 'kpi_unit_kg',
                        'unit' => 'kg',
                        'data' => [
                            (float) ($wm['company_weight_kg'] ?? 0),
                            (float) ($wm['client_weight_kg'] ?? 0),
                        ],
                    ],
                    [
                        'key' => 'valuation_mad',
                        'label_key' => 'kpi_unit_mad',
                        'unit' => 'MAD',
                        'data' => [
                            (float) ($wm['company_valuation_mad'] ?? 0),
                            (float) ($wm['client_valuation_mad'] ?? 0),
                        ],
                    ],
                ],
            ];
        }

        // 5. spare_parts_flows
        if (!empty($permissionsMap['spare_parts.view'])) {
            $spExpr = $this->periodSelectExpr('date', $granularity);
            $spRows = DB::table('spare_part_movements')
                ->whereNull('deleted_at')
                ->where('date', '>=', $dateStart)
                ->where('date', '<=', $endBound)
                ->whereIn('type', ['stock_in', 'stock_out'])
                ->selectRaw("
                    {$spExpr} as period,
                    COALESCE(SUM(CASE WHEN type = 'stock_in' THEN COALESCE(total_cost, 0) ELSE 0 END), 0) as in_cost,
                    COALESCE(SUM(CASE WHEN type = 'stock_out' THEN COALESCE(total_cost, 0) ELSE 0 END), 0) as out_cost
                ")
                ->groupByRaw($spExpr)
                ->get()
                ->keyBy('period');

            $charts['spare_parts_flows'] = [
                'chart_type' => 'bar',
                'title_key' => 'kpi_chart_spare_parts_flows',
                'categories' => $buckets,
                'series' => [
                    [
                        'key' => 'stock_in_cost_mad',
                        'label_key' => 'kpi_series_spare_in_cost',
                        'unit' => 'MAD',
                        'data' => array_map(static fn (string $b): float => round((float) ($spRows[$b]->in_cost ?? 0), 2), $buckets),
                    ],
                    [
                        'key' => 'stock_out_cost_mad',
                        'label_key' => 'kpi_series_spare_out_cost',
                        'unit' => 'MAD',
                        'data' => array_map(static fn (string $b): float => round((float) ($spRows[$b]->out_cost ?? 0), 2), $buckets),
                    ],
                ],
            ];
        }

        return $charts;
    }

    // ════════════════════════════════════════════════════════════════════════
    // PAGINATED DRILL-DOWN QUERIES (ALL 15 KPIs)
    // ════════════════════════════════════════════════════════════════════════

    /**
     * Return paginated drill-down rows with strict column projection and zero N+1.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getDrillDown(string $kpiId, array $params, int $page, int $perPage): array
    {
        $def = $this->registry->find($kpiId);
        if ($def === null) {
            throw new \InvalidArgumentException("Unknown KPI ID: {$kpiId}");
        }

        $dateStart = (string) $params['date_start'];
        $dateEnd = (string) $params['date_end'];
        $fiscalYear = (int) $params['fiscal_year'];
        $warehouseId = isset($params['warehouse_id']) && $params['warehouse_id'] !== null
            ? (int) $params['warehouse_id']
            : null;
        $stockRegime = (string) ($params['stock_regime'] ?? 'all');
        $stream = (string) ($params['stream'] ?? 'all');

        $result = match ($kpiId) {
            'charges_purchases_ht' => $this->drillCharges($dateStart, $dateEnd, $page, $perPage),
            'production_output_volume' => $this->drillProductions($dateStart, $dateEnd, $page, $perPage, false),
            'production_yield_equilibrium' => $this->drillProductions($dateStart, $dateEnd, $page, $perPage, true),
            'shippings_sales_volume' => $this->drillShippings($dateStart, $dateEnd, $page, $perPage),
            'warehouse_merchandise_stock' => $this->drillWarehouseBalances($dateEnd, $warehouseId, $stockRegime, $page, $perPage),
            'warehouse_storage_revenue' => $this->drillStorageInvoices($dateStart, $dateEnd, $warehouseId, $page, $perPage),
            'warehouse_transfers_volume' => $this->drillWarehouseTransfers($dateStart, $dateEnd, $page, $perPage),
            'client_invoicing_revenue' => $this->drillClientInvoices($dateStart, $dateEnd, $page, $perPage),
            'client_settlement_receivables' => $this->drillClientSettlement($dateStart, $dateEnd, $page, $perPage),
            'supplier_invoicing_payables' => $this->drillSupplierInvoices($dateStart, $dateEnd, $page, $perPage),
            'supplier_settlement_payables' => $this->drillSupplierSettlement($dateStart, $dateEnd, $page, $perPage),
            'workforce_payroll_activity' => $this->drillWorkforceActivities($dateStart, $dateEnd, $page, $perPage),
            'spare_parts_mro_stock' => $this->drillSpareParts($page, $perPage),
            'accounting_fec_ledger' => $this->drillAccountingFec($dateStart, $dateEnd, $fiscalYear, $page, $perPage),
            'operational_trading_spread' => $this->drillOperationalSpread($dateStart, $dateEnd, $stream, $page, $perPage),
            default => throw new \InvalidArgumentException("Unsupported KPI ID: {$kpiId}"),
        };

        $routeName = $def['route_name'];
        if ($kpiId === 'warehouse_merchandise_stock') {
            $routeName = match ($stockRegime) {
                'third_party' => 'warehouses_client',
                'packaging' => 'warehouses_packaging',
                default => 'warehouses_company',
            };
        }

        return [
            'ok' => true,
            'kpi_id' => $kpiId,
            'period' => [
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'fiscal_year' => $fiscalYear,
            ],
            'last_updated_at' => now()->toIso8601String(),
            'route_name' => $routeName,
            'columns' => $result['columns'],
            'data' => $result['data'],
            'meta' => $result['meta'],
        ];
    }

    private function drillCharges(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $paginator = DB::table('charges as c')
            ->leftJoin('suppliers as s', 's.id', '=', 'c.supplier_id')
            ->leftJoin('charge_categories as cc', 'cc.id', '=', 'c.charge_category_id')
            ->whereNull('c.deleted_at')
            ->where('c.date', '>=', $dateStart)
            ->where('c.date', '<=', $endBound)
            ->orderByDesc('c.date')
            ->orderByDesc('c.id')
            ->paginate($perPage, [
                'c.id',
                'c.date',
                'c.reception_tracking_number',
                'c.total_weight',
                'c.total_price',
                'c.total_ttc',
                'c.tva_rate',
                'c.invoice_id',
                's.name as supplier_name',
                'cc.name_fr as category_name_fr',
                'cc.name as category_name',
            ], 'page', $page);

        $rows = array_map(fn (object $r): array => [
            'id' => (int) $r->id,
            'date' => $this->ymd($r->date),
            'reference' => $this->formatTracking($r->reception_tracking_number, (int) $r->id, 'CHG-'),
            'partner' => (string) ($r->supplier_name ?? '—'),
            'category' => (string) ($r->category_name_fr ?: ($r->category_name ?? '—')),
            'weight_kg' => round((float) ($r->total_weight ?? 0), 2),
            'amount_ht_mad' => round((float) ($r->total_price ?? 0), 2),
            'amount_ttc_mad' => $r->total_ttc !== null
                ? round((float) $r->total_ttc, 2)
                : ((float) ($r->tva_rate ?? 0) == 0.0 ? round((float) ($r->total_price ?? 0), 2) : null),
            'status' => $r->invoice_id ? 'invoiced' : 'pending',
        ], $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'partner', 'label_key' => 'kpi_col_supplier', 'type' => 'text'],
                ['key' => 'category', 'label_key' => 'kpi_col_category', 'type' => 'text'],
                ['key' => 'weight_kg', 'label_key' => 'kpi_col_weight_kg', 'type' => 'number'],
                ['key' => 'amount_ht_mad', 'label_key' => 'kpi_col_amount_ht', 'type' => 'currency'],
                ['key' => 'amount_ttc_mad', 'label_key' => 'kpi_col_amount_ttc', 'type' => 'currency'],
                ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillProductions(string $dateStart, string $dateEnd, int $page, int $perPage, bool $includeBalance): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $paginator = DB::table('productions as p')
            ->leftJoin('production_categories as pc', 'pc.id', '=', 'p.production_category_id')
            ->whereNull('p.deleted_at')
            ->where('p.date', '>=', $dateStart)
            ->where('p.date', '<=', $endBound)
            ->orderByDesc('p.date')
            ->orderByDesc('p.id')
            ->paginate($perPage, [
                'p.id',
                'p.date',
                'p.production_tracking_number',
                'p.production_type',
                'p.total_weight',
                'p.total_secondary_packaging_cost',
                'p.fresh_reception_weight',
                'p.frozen_production_weight',
                'p.guano_production_weight',
                'p.equilibrium',
                'p.supplier_invoice_id',
                'p.client_invoice_id',
                'pc.name_fr as category_name_fr',
                'pc.name as category_name',
            ], 'page', $page);

        $items = $paginator->items();
        $prodIds = array_map(static fn (object $r): int => (int) $r->id, $items);

        // Bounded detail aggregation for just this page (zero N+1)
        $detailByProd = [];
        if (!empty($prodIds)) {
            $fishTypes = ['FishType', 'App\\Models\\FishType'];
            $guanoTypes = ['GuanoType', 'App\\Models\\GuanoType'];

            $detailRows = DB::table('detail_productions as dp')
                ->leftJoin('fish_types as ft', function ($join) use ($fishTypes) {
                    $join->on('ft.id', '=', 'dp.stockable_id')
                        ->whereIn('dp.stockable_type', $fishTypes);
                })
                ->whereNull('dp.deleted_at')
                ->whereIn('dp.production_id', $prodIds)
                ->groupBy('dp.production_id')
                ->selectRaw("
                    dp.production_id,
                    COALESCE(SUM(CASE WHEN dp.stockable_type IN (?, ?) AND ft.type = 'frozen' THEN COALESCE(dp.weight, 0) ELSE 0 END), 0) as frozen_kg,
                    COALESCE(SUM(CASE WHEN dp.stockable_type IN (?, ?) THEN COALESCE(dp.weight, 0) ELSE 0 END), 0) as guano_kg
                ", [...$fishTypes, ...$guanoTypes])
                ->get();

            foreach ($detailRows as $dr) {
                $detailByProd[(int) $dr->production_id] = [
                    'frozen_kg' => round((float) $dr->frozen_kg, 2),
                    'guano_kg' => round((float) $dr->guano_kg, 2),
                ];
            }
        }

        $rows = array_map(function (object $r) use ($detailByProd, $includeBalance): array {
            $pid = (int) $r->id;
            $frozen = $detailByProd[$pid]['frozen_kg'] ?? round((float) ($r->frozen_production_weight ?? 0), 2);
            $guano = $detailByProd[$pid]['guano_kg'] ?? round((float) ($r->guano_production_weight ?? 0), 2);

            $base = [
                'id' => $pid,
                'date' => $this->ymd($r->date),
                'reference' => $this->formatTracking($r->production_tracking_number, $pid, 'PRD-'),
                'category' => (string) ($r->category_name_fr ?: ($r->category_name ?? '—')),
                'frozen_weight_kg' => $frozen,
                'guano_weight_kg' => $guano,
                'packaging_cost_mad' => round((float) ($r->total_secondary_packaging_cost ?? 0), 2),
                'status' => ($r->supplier_invoice_id || $r->client_invoice_id) ? 'invoiced' : 'pending',
            ];

            if ($includeBalance) {
                $fresh = round((float) ($r->fresh_reception_weight ?? 0), 2);
                $base['fresh_weight_kg'] = $fresh;
                $base['equilibrium_kg'] = round(($frozen + $guano) - $fresh, 2);
            }

            return $base;
        }, $items);

        $columns = [
            ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
            ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
            ['key' => 'category', 'label_key' => 'kpi_col_category', 'type' => 'text'],
            ['key' => 'frozen_weight_kg', 'label_key' => 'kpi_col_frozen_kg', 'type' => 'number'],
            ['key' => 'guano_weight_kg', 'label_key' => 'kpi_col_guano_kg', 'type' => 'number'],
        ];
        if ($includeBalance) {
            $columns[] = ['key' => 'fresh_weight_kg', 'label_key' => 'kpi_col_fresh_kg', 'type' => 'number'];
            $columns[] = ['key' => 'equilibrium_kg', 'label_key' => 'kpi_col_equilibrium_kg', 'type' => 'number'];
        } else {
            $columns[] = ['key' => 'packaging_cost_mad', 'label_key' => 'kpi_col_packaging_cost', 'type' => 'currency'];
        }
        $columns[] = ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'];

        return [
            'columns' => $columns,
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillShippings(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $paginator = DB::table('shippings as sh')
            ->leftJoin('clients as c', 'c.id', '=', 'sh.client_id')
            ->leftJoin('shipping_categories as sc', 'sc.id', '=', 'sh.shipping_category_id')
            ->whereNull('sh.deleted_at')
            ->where('sh.date', '>=', $dateStart)
            ->where('sh.date', '<=', $endBound)
            ->orderByDesc('sh.date')
            ->orderByDesc('sh.id')
            ->paginate($perPage, [
                'sh.id',
                'sh.date',
                'sh.shipping_tracking_number',
                'sh.direction',
                'sh.total_weight',
                'sh.total_price',
                'sh.invoice_id',
                'sh.allow_invoice',
                'c.name as client_name',
                'sc.name_fr as category_name_fr',
                'sc.name as category_name',
            ], 'page', $page);

        $rows = array_map(fn (object $r): array => [
            'id' => (int) $r->id,
            'date' => $this->ymd($r->date),
            'reference' => $this->formatTracking($r->shipping_tracking_number, (int) $r->id, 'SHP-'),
            'partner' => (string) ($r->client_name ?? '—'),
            'category' => (string) ($r->category_name_fr ?: ($r->category_name ?? '—')),
            'weight_kg' => round((float) ($r->total_weight ?? 0), 2),
            'amount_ht_mad' => round((float) ($r->total_price ?? 0), 2),
            'status' => $r->invoice_id ? 'invoiced' : ($r->allow_invoice ? 'pending' : 'not_billable'),
        ], $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'partner', 'label_key' => 'kpi_col_client', 'type' => 'text'],
                ['key' => 'category', 'label_key' => 'kpi_col_category', 'type' => 'text'],
                ['key' => 'weight_kg', 'label_key' => 'kpi_col_weight_kg', 'type' => 'number'],
                ['key' => 'amount_ht_mad', 'label_key' => 'kpi_col_amount_ht', 'type' => 'currency'],
                ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillWarehouseBalances(
        string $dateEnd,
        ?int $warehouseId,
        string $stockRegime,
        int $page,
        int $perPage
    ): array {
        $endBound = $this->dateUpperBound($dateEnd);

        $opAggQuery = DB::table('warehouse_balance_operations as wbo')
            ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereNull('wb.deleted_at')
            ->whereNull('wbo.deleted_at')
            ->where('wb.date', '<=', $endBound)
            ->where('wbo.date', '<=', $endBound)
            ->groupBy('wbo.warehouse_balance_id')
            ->selectRaw('
                wbo.warehouse_balance_id,
                COALESCE(SUM(wbo.weight), 0) as out_weight_before_ref,
                COALESCE(SUM(wbo.package_count), 0) as out_packages_before_ref
            ');

        $opAggMap = [];
        foreach ($opAggQuery->get() as $agg) {
            $opAggMap[(int) $agg->warehouse_balance_id] = $agg;
        }

        $query = DB::table('warehouse_balances as wb')
            ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
            ->whereNull('w.deleted_at')
            ->whereNull('wb.deleted_at')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->where('wb.warehouse_operation', 'stock_in')
            ->where('wb.date', '<=', $endBound);

        if ($warehouseId !== null) {
            $query->where('wb.warehouse_id', $warehouseId);
        }

        if ($stockRegime === 'company') {
            $query->where('w.stock_type', Warehouse::STOCK_TYPE_COMPANY)
                ->where(function (Builder $q) {
                    $q->where('w.is_carton_source', false)->orWhereNull('w.is_carton_source');
                })
                ->where(function (Builder $q) {
                    $q->whereNull('w.warehouse_type')->orWhere('w.warehouse_type', '!=', 'PackageType');
                });
        } elseif ($stockRegime === 'third_party') {
            $query->where('w.stock_type', Warehouse::STOCK_TYPE_THIRD_PARTY)
                ->where(function (Builder $q) {
                    $q->where('w.is_carton_source', false)->orWhereNull('w.is_carton_source');
                })
                ->where(function (Builder $q) {
                    $q->whereNull('w.warehouse_type')->orWhere('w.warehouse_type', '!=', 'PackageType');
                });
        } elseif ($stockRegime === 'packaging') {
            $query->where(function (Builder $q) {
                $q->where('w.is_carton_source', true)
                    ->orWhere('w.warehouse_type', 'PackageType');
            });
        }

        $allCandidateRows = $query
            ->orderByDesc('wb.date')
            ->orderByDesc('wb.id')
            ->get([
                'wb.id',
                'wb.warehouse_id',
                'wb.date',
                'wb.entry_bon',
                'wb.reception_tracking_number',
                'wb.stockable_type',
                'wb.stockable_id',
                'wb.total_weight',
                'wb.remaining_weight',
                'wb.package_count',
                'wb.unit_price',
                'wb.total_price',
                'w.name as warehouse_name',
                'w.stock_type',
            ]);

        $activeRows = [];
        foreach ($allCandidateRows as $r) {
            $isPackage = str_contains((string) ($r->stockable_type ?? ''), 'PackageType');
            $opInfo = $opAggMap[(int) $r->id] ?? null;

            $initialQty = $isPackage
                ? round((float) ($r->package_count ?? 0), 2)
                : round((float) ($r->total_weight ?? 0), 2);
            $outQty = $isPackage
                ? round((float) ($opInfo->out_packages_before_ref ?? 0), 2)
                : round((float) ($opInfo->out_weight_before_ref ?? 0), 2);
            $remQty = max(0.0, round($initialQty - $outQty, 2));

            if ($remQty <= 0) {
                continue;
            }

            $r->historical_remaining_qty = $remQty;
            $activeRows[] = $r;
        }

        $total = count($activeRows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $pageItems = array_slice($activeRows, $offset, $perPage);

        $catalog = $this->warehouseValuation->loadStockableCatalog();
        $wapRules = FishTypeWap::orderBy('date_start', 'desc')->orderBy('id', 'desc')->get();

        $rows = array_map(function (object $r) use ($catalog, $wapRules, $dateEnd): array {
            $info = $this->warehouseValuation->resolveStockableInfo((string) $r->stockable_type, (int) $r->stockable_id, $catalog);
            $isPackage = $info['clean_type'] === 'PackageType';
            $remQty = round((float) $r->historical_remaining_qty, 2);
            $unitPrice = round((float) ($r->unit_price ?? 0), 2);
            $val = 0.0;
            $denom = $isPackage ? (float) ($r->package_count ?? 0) : (float) ($r->total_weight ?? 0);

            if ($info['clean_type'] === 'FishType') {
                $isCompanyStock = Warehouse::normalizeStockType($r->stock_type) === Warehouse::STOCK_TYPE_COMPANY;
                $rule = FishTypeWap::resolveRuleFromCollection(
                    $wapRules,
                    (int) $r->stockable_id,
                    (int) $r->warehouse_id,
                    $dateEnd,
                    'auto',
                    $isCompanyStock
                );
                if ($rule !== null) {
                    $unitPrice = round((float) $rule->wap, 2);
                    $val = round($unitPrice * $remQty, 2);
                } elseif ($unitPrice > 0) {
                    $val = round($unitPrice * $remQty, 2);
                } elseif ((float) ($r->total_price ?? 0) > 0 && $denom > 0) {
                    $unitPrice = round((float) $r->total_price / $denom, 2);
                    $val = round($unitPrice * $remQty, 2);
                }
            } else {
                if ($unitPrice > 0) {
                    $val = round($unitPrice * $remQty, 2);
                } elseif ((float) ($r->total_price ?? 0) > 0 && $denom > 0) {
                    $unitPrice = round((float) $r->total_price / $denom, 2);
                    $val = round($unitPrice * $remQty, 2);
                }
            }

            $bon = $r->entry_bon ?: $this->formatTracking($r->reception_tracking_number, (int) $r->id, 'LOT-');

            return [
                'id' => (int) $r->id,
                'date' => $this->ymd($r->date),
                'reference' => (string) $bon,
                'warehouse' => (string) $r->warehouse_name,
                'article' => (string) $info['name'],
                'stock_type' => Warehouse::normalizeStockType($r->stock_type),
                'remaining_qty' => $remQty,
                'unit_price_mad' => $unitPrice,
                'valuation_mad' => $val,
            ];
        }, $pageItems);

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_lot', 'type' => 'text'],
                ['key' => 'warehouse', 'label_key' => 'kpi_col_warehouse', 'type' => 'text'],
                ['key' => 'article', 'label_key' => 'kpi_col_article', 'type' => 'text'],
                ['key' => 'stock_type', 'label_key' => 'kpi_col_regime', 'type' => 'status'],
                ['key' => 'remaining_qty', 'label_key' => 'kpi_col_remaining_qty', 'type' => 'number'],
                ['key' => 'valuation_mad', 'label_key' => 'kpi_col_valuation', 'type' => 'currency'],
            ],
            'data' => $rows,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    private function drillStorageInvoices(
        string $dateStart,
        string $dateEnd,
        ?int $warehouseId,
        int $page,
        int $perPage
    ): array {
        $startCarbon = Carbon::parse($dateStart);
        $endCarbon = Carbon::parse($dateEnd);
        $sy = (int) $startCarbon->year;
        $sm = (int) $startCarbon->month;
        $ey = (int) $endCarbon->year;
        $em = (int) $endCarbon->month;

        $hasTotalHt = Schema::hasColumn('storage_invoices', 'total_ht');
        $hasTvaAmount = Schema::hasColumn('storage_invoices', 'tva_amount');

        $query = DB::table('storage_invoices as si')
            ->join('warehouses as w', 'w.id', '=', 'si.warehouse_id')
            ->whereNull('si.deleted_at')
            ->whereNull('w.deleted_at')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->where('si.status', 'finalized')
            ->where(function (Builder $q) use ($sy, $sm) {
                $q->where('si.year', '>', $sy)
                    ->orWhere(function (Builder $sub) use ($sy, $sm) {
                        $sub->where('si.year', '=', $sy)->where('si.month', '>=', $sm);
                    });
            })
            ->where(function (Builder $q) use ($ey, $em) {
                $q->where('si.year', '<', $ey)
                    ->orWhere(function (Builder $sub) use ($ey, $em) {
                        $sub->where('si.year', '=', $ey)->where('si.month', '<=', $em);
                    });
            });

        if ($warehouseId !== null) {
            $query->where('si.warehouse_id', $warehouseId);
        }

        $cols = [
            'si.id',
            'si.invoice_number',
            'si.year',
            'si.month',
            'si.total_stock_in_kg',
            'si.total_stock_out_kg',
            'si.sejour_amount',
            'si.total_amount',
            'si.status',
            'w.name as warehouse_name',
        ];
        if ($hasTotalHt) {
            $cols[] = 'si.total_ht';
        }
        if ($hasTvaAmount) {
            $cols[] = 'si.tva_amount';
        }

        $paginator = $query
            ->orderByDesc('si.year')
            ->orderByDesc('si.month')
            ->orderByDesc('si.id')
            ->paginate($perPage, $cols, 'page', $page);

        $rows = array_map(static function (object $r) use ($hasTotalHt, $hasTvaAmount): array {
            $tva = $hasTvaAmount ? (float) ($r->tva_amount ?? 0) : 0.0;
            $ttc = round((float) ($r->total_amount ?? 0), 2);
            $ht = $hasTotalHt && $r->total_ht !== null ? round((float) $r->total_ht, 2) : round($ttc - $tva, 2);

            return [
                'id' => (int) $r->id,
                'period_label' => sprintf('%04d-%02d', (int) $r->year, (int) $r->month),
                'reference' => (string) $r->invoice_number,
                'warehouse' => (string) $r->warehouse_name,
                'sejour_mad' => round((float) ($r->sejour_amount ?? 0), 2),
                'amount_ht_mad' => $ht,
                'amount_ttc_mad' => $ttc,
                'status' => (string) $r->status,
            ];
        }, $paginator->items());

        return [
            'columns' => [
                ['key' => 'period_label', 'label_key' => 'kpi_col_period', 'type' => 'text'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'warehouse', 'label_key' => 'kpi_col_warehouse', 'type' => 'text'],
                ['key' => 'sejour_mad', 'label_key' => 'kpi_col_sejour', 'type' => 'currency'],
                ['key' => 'amount_ht_mad', 'label_key' => 'kpi_col_amount_ht', 'type' => 'currency'],
                ['key' => 'amount_ttc_mad', 'label_key' => 'kpi_col_amount_ttc', 'type' => 'currency'],
                ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillWarehouseTransfers(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $paginator = DB::table('warehouse_transfers')
            ->whereNull('deleted_at')
            ->where('date', '>=', $dateStart)
            ->where('date', '<=', $endBound)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($perPage, ['id', 'date', 'transfer_tracking_number', 'total_weight', 'description'], 'page', $page);

        $rows = array_map(fn (object $r): array => [
            'id' => (int) $r->id,
            'date' => $this->ymd($r->date),
            'reference' => $this->formatTracking($r->transfer_tracking_number, (int) $r->id, 'TRF-'),
            'weight_kg' => round((float) ($r->total_weight ?? 0), 2),
            'description' => (string) ($r->description ?? '—'),
        ], $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'weight_kg', 'label_key' => 'kpi_col_weight_kg', 'type' => 'number'],
                ['key' => 'description', 'label_key' => 'kpi_col_description', 'type' => 'text'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillClientInvoices(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $hasCurrencyCol = Schema::hasColumn('client_invoices', 'currency');

        $query = DB::table('client_invoices as ci')
            ->leftJoin('clients as c', 'c.id', '=', 'ci.client_id')
            ->whereNull('ci.deleted_at')
            ->where('ci.date', '>=', $dateStart)
            ->where('ci.date', '<=', $endBound);

        if ($hasCurrencyCol) {
            $query->where(function (Builder $q) {
                $q->whereNull('ci.currency')
                    ->orWhereRaw("TRIM(ci.currency) = ''")
                    ->orWhereRaw("UPPER(TRIM(ci.currency)) = 'MAD'");
            });
        }

        $paginator = $query
            ->orderByDesc('ci.date')
            ->orderByDesc('ci.id')
            ->paginate($perPage, [
                'ci.id',
                'ci.date',
                'ci.tracking_numbers',
                'ci.type_invoice',
                'ci.total_weight',
                'ci.subtotal_ht',
                'ci.tva_amount',
                'ci.total_ttc',
                'ci.total_price',
                'c.name as client_name',
            ], 'page', $page);

        $rows = array_map(function (object $r): array {
            $ttc = ($r->total_ttc !== null && (float) $r->total_ttc > 0) ? (float) $r->total_ttc : (float) ($r->total_price ?? 0);
            $ht = ($r->subtotal_ht !== null && (float) $r->subtotal_ht > 0)
                ? (float) $r->subtotal_ht
                : ($ttc - (float) ($r->tva_amount ?? 0));

            return [
                'id' => (int) $r->id,
                'date' => $this->ymd($r->date),
                'reference' => $this->formatTracking($r->tracking_numbers, (int) $r->id, 'FC-'),
                'partner' => (string) ($r->client_name ?? '—'),
                'type_invoice' => (string) ($r->type_invoice ?? 'local'),
                'weight_kg' => round((float) ($r->total_weight ?? 0), 2),
                'amount_ht_mad' => round($ht, 2),
                'amount_ttc_mad' => round($ttc, 2),
            ];
        }, $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'partner', 'label_key' => 'kpi_col_client', 'type' => 'text'],
                ['key' => 'type_invoice', 'label_key' => 'kpi_col_type', 'type' => 'status'],
                ['key' => 'weight_kg', 'label_key' => 'kpi_col_weight_kg', 'type' => 'number'],
                ['key' => 'amount_ht_mad', 'label_key' => 'kpi_col_amount_ht', 'type' => 'currency'],
                ['key' => 'amount_ttc_mad', 'label_key' => 'kpi_col_amount_ttc', 'type' => 'currency'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillClientSettlement(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $hasCurrencyCol = Schema::hasColumn('client_invoices', 'currency');
        $effectiveTotalSql = 'CASE WHEN ci.total_ttc IS NOT NULL AND ci.total_ttc > 0 THEN ci.total_ttc ELSE COALESCE(ci.total_price, 0) END';
        $dueDateExpr = $this->effectiveDueDateSql('ci', 'c');

        $directPaidSub = DB::table('client_payments')
            ->whereNull('deleted_at')
            ->whereNotNull('client_invoice_id')
            ->selectRaw('client_invoice_id, COALESCE(SUM(amount), 0) as direct_paid')
            ->groupBy('client_invoice_id');

        $query = DB::table('client_invoices as ci')
            ->leftJoin('clients as c', 'c.id', '=', 'ci.client_id')
            ->leftJoinSub($directPaidSub, 'dp', 'dp.client_invoice_id', '=', 'ci.id')
            ->whereNull('ci.deleted_at')
            ->where('ci.date', '>=', $dateStart)
            ->where('ci.date', '<=', $endBound);

        if ($hasCurrencyCol) {
            $query->where(function (Builder $q) {
                $q->whereNull('ci.currency')
                    ->orWhereRaw("TRIM(ci.currency) = ''")
                    ->orWhereRaw("UPPER(TRIM(ci.currency)) = 'MAD'");
            });
        }

        $paginator = $query
            ->orderByDesc('ci.date')
            ->orderByDesc('ci.id')
            ->paginate($perPage, [
                'ci.id',
                'ci.client_id',
                'ci.date',
                'ci.tracking_numbers',
                'c.name as client_name',
                DB::raw("{$effectiveTotalSql} as effective_total"),
                DB::raw('COALESCE(dp.direct_paid, 0) as paid_amount'),
                DB::raw("{$dueDateExpr} as effective_due_date"),
            ], 'page', $page);

        $items = $paginator->items();
        $partnerIds = array_values(array_unique(array_filter(array_map(
            static fn (object $r): int => (int) ($r->client_id ?? 0),
            $items
        ))));

        $settledPartners = [];
        if (!empty($partnerIds)) {
            $invSumsQuery = DB::table('client_invoices as ci')
                ->whereNull('ci.deleted_at')
                ->whereIn('ci.client_id', $partnerIds);
            if ($hasCurrencyCol) {
                $invSumsQuery->where(function (Builder $q) {
                    $q->whereNull('ci.currency')
                        ->orWhereRaw("TRIM(ci.currency) = ''")
                        ->orWhereRaw("UPPER(TRIM(ci.currency)) = 'MAD'");
                });
            }
            $invSums = $invSumsQuery
                ->selectRaw("ci.client_id as pid, COALESCE(SUM({$effectiveTotalSql}), 0) as total_inv")
                ->groupBy('ci.client_id')
                ->pluck('total_inv', 'pid');

            $paySumsQuery = DB::table('client_payments as cp')
                ->leftJoin('client_invoices as inv', 'inv.id', '=', 'cp.client_invoice_id')
                ->whereNull('cp.deleted_at')
                ->whereIn('cp.client_id', $partnerIds);
            if ($hasCurrencyCol) {
                $paySumsQuery->where(function (Builder $q) {
                    $q->whereNull('cp.client_invoice_id')
                        ->orWhereNull('inv.currency')
                        ->orWhereRaw("TRIM(inv.currency) = ''")
                        ->orWhereRaw("UPPER(TRIM(inv.currency)) = 'MAD'");
                });
            }
            $paySums = $paySumsQuery
                ->selectRaw('cp.client_id as pid, COALESCE(SUM(cp.amount), 0) as total_pay')
                ->groupBy('cp.client_id')
                ->pluck('total_pay', 'pid');

            foreach ($partnerIds as $pid) {
                $settledPartners[$pid] = round((float) ($invSums[$pid] ?? 0) - (float) ($paySums[$pid] ?? 0), 2) <= 0.005;
            }
        }

        $today = Carbon::today()->toDateString();
        $rows = array_map(function (object $r) use ($today, $settledPartners): array {
            $tot = round((float) $r->effective_total, 2);
            $directPaid = round((float) $r->paid_amount, 2);
            $pid = (int) ($r->client_id ?? 0);
            $partnerSettled = $pid > 0 && !empty($settledPartners[$pid]);

            if ($tot <= 0.005) {
                $paid = $directPaid;
                $rem = 0.0;
            } elseif ($partnerSettled) {
                $paid = max($directPaid, $tot);
                $rem = 0.0;
            } else {
                $paid = $directPaid;
                $rem = max(0.0, round($tot - $paid, 2));
            }

            $due = $r->effective_due_date ? substr((string) $r->effective_due_date, 0, 10) : null;
            $status = $rem <= 0.005 ? 'settled' : ($due !== null && $due <= $today ? 'overdue' : ($paid > 0.005 ? 'partial' : 'pending'));

            return [
                'id' => (int) $r->id,
                'date' => $this->ymd($r->date),
                'due_date' => $due ?? '—',
                'reference' => $this->formatTracking($r->tracking_numbers, (int) $r->id, 'FC-'),
                'partner' => (string) ($r->client_name ?? '—'),
                'amount_ttc_mad' => $tot,
                'paid_mad' => $paid,
                'remaining_mad' => $rem,
                'status' => $status,
            ];
        }, $items);

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'due_date', 'label_key' => 'kpi_col_due_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'partner', 'label_key' => 'kpi_col_client', 'type' => 'text'],
                ['key' => 'amount_ttc_mad', 'label_key' => 'kpi_col_amount_ttc', 'type' => 'currency'],
                ['key' => 'paid_mad', 'label_key' => 'kpi_col_paid', 'type' => 'currency'],
                ['key' => 'remaining_mad', 'label_key' => 'kpi_col_remaining', 'type' => 'currency'],
                ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillSupplierInvoices(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $paginator = DB::table('supplier_invoices as si')
            ->leftJoin('suppliers as s', 's.id', '=', 'si.supplier_id')
            ->whereNull('si.deleted_at')
            ->where('si.date', '>=', $dateStart)
            ->where('si.date', '<=', $endBound)
            ->orderByDesc('si.date')
            ->orderByDesc('si.id')
            ->paginate($perPage, [
                'si.id',
                'si.date',
                'si.tracking_numbers',
                'si.type_invoice',
                'si.total_weight',
                'si.subtotal_ht',
                'si.tva_amount',
                'si.total_ttc',
                'si.total_price',
                's.name as supplier_name',
            ], 'page', $page);

        $rows = array_map(function (object $r): array {
            $ttc = ($r->total_ttc !== null && (float) $r->total_ttc > 0) ? (float) $r->total_ttc : (float) ($r->total_price ?? 0);
            $ht = ($r->subtotal_ht !== null && (float) $r->subtotal_ht > 0)
                ? (float) $r->subtotal_ht
                : ($ttc - (float) ($r->tva_amount ?? 0));

            return [
                'id' => (int) $r->id,
                'date' => $this->ymd($r->date),
                'reference' => $this->formatTracking($r->tracking_numbers, (int) $r->id, 'FF-'),
                'partner' => (string) ($r->supplier_name ?? '—'),
                'type_invoice' => (string) ($r->type_invoice ?? 'local'),
                'weight_kg' => round((float) ($r->total_weight ?? 0), 2),
                'amount_ht_mad' => round($ht, 2),
                'amount_ttc_mad' => round($ttc, 2),
            ];
        }, $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'partner', 'label_key' => 'kpi_col_supplier', 'type' => 'text'],
                ['key' => 'type_invoice', 'label_key' => 'kpi_col_type', 'type' => 'status'],
                ['key' => 'weight_kg', 'label_key' => 'kpi_col_weight_kg', 'type' => 'number'],
                ['key' => 'amount_ht_mad', 'label_key' => 'kpi_col_amount_ht', 'type' => 'currency'],
                ['key' => 'amount_ttc_mad', 'label_key' => 'kpi_col_amount_ttc', 'type' => 'currency'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillSupplierSettlement(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $effectiveTotalSql = 'CASE WHEN si.total_ttc IS NOT NULL AND si.total_ttc > 0 THEN si.total_ttc ELSE COALESCE(si.total_price, 0) END';
        $dueDateExpr = $this->effectiveDueDateSql('si', 's');

        $directPaidSub = DB::table('supplier_payments')
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_invoice_id')
            ->selectRaw('supplier_invoice_id, COALESCE(SUM(amount), 0) as direct_paid')
            ->groupBy('supplier_invoice_id');

        $paginator = DB::table('supplier_invoices as si')
            ->leftJoin('suppliers as s', 's.id', '=', 'si.supplier_id')
            ->leftJoinSub($directPaidSub, 'dp', 'dp.supplier_invoice_id', '=', 'si.id')
            ->whereNull('si.deleted_at')
            ->where('si.date', '>=', $dateStart)
            ->where('si.date', '<=', $endBound)
            ->orderByDesc('si.date')
            ->orderByDesc('si.id')
            ->paginate($perPage, [
                'si.id',
                'si.supplier_id',
                'si.date',
                'si.tracking_numbers',
                's.name as supplier_name',
                DB::raw("{$effectiveTotalSql} as effective_total"),
                DB::raw('COALESCE(dp.direct_paid, 0) as paid_amount'),
                DB::raw("{$dueDateExpr} as effective_due_date"),
            ], 'page', $page);

        $items = $paginator->items();
        $partnerIds = array_values(array_unique(array_filter(array_map(
            static fn (object $r): int => (int) ($r->supplier_id ?? 0),
            $items
        ))));

        $settledPartners = [];
        if (!empty($partnerIds)) {
            $invSums = DB::table('supplier_invoices as si')
                ->whereNull('si.deleted_at')
                ->whereIn('si.supplier_id', $partnerIds)
                ->selectRaw("si.supplier_id as pid, COALESCE(SUM({$effectiveTotalSql}), 0) as total_inv")
                ->groupBy('si.supplier_id')
                ->pluck('total_inv', 'pid');

            $paySums = DB::table('supplier_payments')
                ->whereNull('deleted_at')
                ->whereIn('supplier_id', $partnerIds)
                ->selectRaw('supplier_id as pid, COALESCE(SUM(amount), 0) as total_pay')
                ->groupBy('supplier_id')
                ->pluck('total_pay', 'pid');

            foreach ($partnerIds as $pid) {
                $settledPartners[$pid] = round((float) ($invSums[$pid] ?? 0) - (float) ($paySums[$pid] ?? 0), 2) <= 0.005;
            }
        }

        $today = Carbon::today()->toDateString();
        $rows = array_map(function (object $r) use ($today, $settledPartners): array {
            $tot = round((float) $r->effective_total, 2);
            $directPaid = round((float) $r->paid_amount, 2);
            $pid = (int) ($r->supplier_id ?? 0);
            $partnerSettled = $pid > 0 && !empty($settledPartners[$pid]);

            if ($tot <= 0.005) {
                $paid = $directPaid;
                $rem = 0.0;
            } elseif ($partnerSettled) {
                $paid = max($directPaid, $tot);
                $rem = 0.0;
            } else {
                $paid = $directPaid;
                $rem = max(0.0, round($tot - $paid, 2));
            }

            $due = $r->effective_due_date ? substr((string) $r->effective_due_date, 0, 10) : null;
            $status = $rem <= 0.005 ? 'settled' : ($due !== null && $due <= $today ? 'overdue' : ($paid > 0.005 ? 'partial' : 'pending'));

            return [
                'id' => (int) $r->id,
                'date' => $this->ymd($r->date),
                'due_date' => $due ?? '—',
                'reference' => $this->formatTracking($r->tracking_numbers, (int) $r->id, 'FF-'),
                'partner' => (string) ($r->supplier_name ?? '—'),
                'amount_ttc_mad' => $tot,
                'paid_mad' => $paid,
                'remaining_mad' => $rem,
                'status' => $status,
            ];
        }, $items);

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'due_date', 'label_key' => 'kpi_col_due_date', 'type' => 'date'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'partner', 'label_key' => 'kpi_col_supplier', 'type' => 'text'],
                ['key' => 'amount_ttc_mad', 'label_key' => 'kpi_col_amount_ttc', 'type' => 'currency'],
                ['key' => 'paid_mad', 'label_key' => 'kpi_col_paid', 'type' => 'currency'],
                ['key' => 'remaining_mad', 'label_key' => 'kpi_col_remaining', 'type' => 'currency'],
                ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillWorkforceActivities(string $dateStart, string $dateEnd, int $page, int $perPage): array
    {
        $endBound = $this->dateUpperBound($dateEnd);
        $paginator = DB::table('fortnight_activities as fa')
            ->leftJoin('workforces as w', 'w.id', '=', 'fa.workforce_id')
            ->leftJoin('sections as sec', 'sec.id', '=', 'fa.section_id')
            ->leftJoin('corporals as corp', 'corp.id', '=', 'fa.corporal_id')
            ->whereNull('fa.deleted_at')
            ->where('fa.date', '>=', $dateStart)
            ->where('fa.date', '<=', $endBound)
            ->orderByDesc('fa.date')
            ->orderByDesc('fa.id')
            ->paginate($perPage, [
                'fa.id',
                'fa.date',
                'fa.fortnight_period',
                'fa.price',
                'w.full_name as worker_name',
                'w.matricule',
                'sec.name as section_name',
                'corp.name as corporal_name',
            ], 'page', $page);

        $rows = array_map(fn (object $r): array => [
            'id' => (int) $r->id,
            'date' => $this->ymd($r->date),
            'worker' => (string) ($r->worker_name ?? '—'),
            'matricule' => (string) ($r->matricule ?? '—'),
            'assignment' => (string) ($r->section_name ?? $r->corporal_name ?? '—'),
            'fortnight_period' => (string) $r->fortnight_period,
            'amount_mad' => round((float) ($r->price ?? 0), 2),
        ], $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'worker', 'label_key' => 'kpi_col_worker', 'type' => 'text'],
                ['key' => 'matricule', 'label_key' => 'kpi_col_matricule', 'type' => 'text'],
                ['key' => 'assignment', 'label_key' => 'kpi_col_assignment', 'type' => 'text'],
                ['key' => 'fortnight_period', 'label_key' => 'kpi_col_fortnight', 'type' => 'status'],
                ['key' => 'amount_mad', 'label_key' => 'kpi_col_amount', 'type' => 'currency'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillSpareParts(int $page, int $perPage): array
    {
        $paginator = DB::table('spare_parts as sp')
            ->leftJoin('spare_part_categories as spc', 'spc.id', '=', 'sp.spare_part_category_id')
            ->whereNull('sp.deleted_at')
            ->where('sp.is_active', true)
            ->orderByRaw('(COALESCE(sp.current_stock, 0) * COALESCE(sp.unit_price, 0)) DESC')
            ->orderBy('sp.id', 'asc')
            ->paginate($perPage, [
                'sp.id',
                'sp.reference',
                'sp.name',
                'sp.unit',
                'sp.current_stock',
                'sp.min_stock',
                'sp.unit_price',
                'spc.name_fr as category_name_fr',
                'spc.name as category_name',
            ], 'page', $page);

        $rows = array_map(static function (object $r): array {
            $cur = round((float) ($r->current_stock ?? 0), 2);
            $min = round((float) ($r->min_stock ?? 0), 2);
            $up = round((float) ($r->unit_price ?? 0), 2);
            $status = $cur <= 0 ? 'out_of_stock' : ($min > 0 && $cur <= $min ? 'low_stock' : 'in_stock');

            return [
                'id' => (int) $r->id,
                'reference' => (string) $r->reference,
                'name' => (string) $r->name,
                'category' => (string) ($r->category_name_fr ?: ($r->category_name ?? '—')),
                'current_stock' => $cur,
                'min_stock' => $min,
                'unit_price_mad' => $up,
                'stock_value_mad' => round($cur * $up, 2),
                'status' => $status,
            ];
        }, $paginator->items());

        return [
            'columns' => [
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'name', 'label_key' => 'kpi_col_article', 'type' => 'text'],
                ['key' => 'category', 'label_key' => 'kpi_col_category', 'type' => 'text'],
                ['key' => 'current_stock', 'label_key' => 'kpi_col_stock', 'type' => 'number'],
                ['key' => 'unit_price_mad', 'label_key' => 'kpi_col_unit_price', 'type' => 'currency'],
                ['key' => 'stock_value_mad', 'label_key' => 'kpi_col_valuation', 'type' => 'currency'],
                ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillAccountingFec(
        string $dateStart,
        string $dateEnd,
        int $fiscalYear,
        int $page,
        int $perPage
    ): array {
        $endBound = $this->dateUpperBound($dateEnd);

        // HARD SAFEGUARD: strictly locked to status = 'validated' (draft rows NEVER returned)
        $paginator = DB::table('accounting_entries as ae')
            ->leftJoin('accounting_journals as aj', 'aj.id', '=', 'ae.journal_id')
            ->where('ae.fiscal_year', $fiscalYear)
            ->where('ae.status', AccountingEntry::STATUS_VALIDATED)
            ->where('ae.entry_date', '>=', $dateStart)
            ->where('ae.entry_date', '<=', $endBound)
            ->orderByDesc('ae.entry_number')
            ->orderBy('ae.line_number')
            ->paginate($perPage, [
                'ae.id',
                'ae.entry_number',
                'ae.line_number',
                'ae.entry_date',
                'aj.code as journal_code',
                'ae.general_account_code',
                'ae.general_account_label',
                'ae.document_ref',
                'ae.label',
                'ae.debit',
                'ae.credit',
                'ae.status',
            ], 'page', $page);

        $rows = array_map(fn (object $r): array => [
            'id' => (int) $r->id,
            'entry_number' => (int) $r->entry_number,
            'line_number' => (int) $r->line_number,
            'date' => $this->ymd($r->entry_date),
            'journal_code' => (string) ($r->journal_code ?? '—'),
            'account_code' => (string) $r->general_account_code,
            'document_ref' => (string) ($r->document_ref ?? '—'),
            'label' => (string) $r->label,
            'debit_mad' => round((float) $r->debit, 2),
            'credit_mad' => round((float) $r->credit, 2),
            'status' => (string) $r->status,
        ], $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'journal_code', 'label_key' => 'kpi_col_journal', 'type' => 'text'],
                ['key' => 'entry_number', 'label_key' => 'kpi_col_entry_num', 'type' => 'number'],
                ['key' => 'account_code', 'label_key' => 'kpi_col_account', 'type' => 'text'],
                ['key' => 'document_ref', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'label', 'label_key' => 'kpi_col_label', 'type' => 'text'],
                ['key' => 'debit_mad', 'label_key' => 'kpi_col_debit', 'type' => 'currency'],
                ['key' => 'credit_mad', 'label_key' => 'kpi_col_credit', 'type' => 'currency'],
                ['key' => 'status', 'label_key' => 'kpi_col_status', 'type' => 'status'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function drillOperationalSpread(
        string $dateStart,
        string $dateEnd,
        string $stream,
        int $page,
        int $perPage
    ): array {
        $endBound = $this->dateUpperBound($dateEnd);
        $validStream = in_array($stream, ['all', 'charges', 'shippings', 'workforce'], true) ? $stream : 'all';

        $queries = [];

        if ($validStream === 'all' || $validStream === 'shippings') {
            $queries[] = DB::table('shippings')
                ->whereNull('deleted_at')
                ->where('date', '>=', $dateStart)
                ->where('date', '<=', $endBound)
                ->selectRaw("'shippings' as stream, id as record_id, date, COALESCE(shipping_tracking_number, CAST(id AS CHAR)) as raw_ref, COALESCE(total_price, 0) as amount_ht_mad, 1 as sign");
        }

        if ($validStream === 'all' || $validStream === 'charges') {
            $queries[] = DB::table('charges')
                ->whereNull('deleted_at')
                ->where('date', '>=', $dateStart)
                ->where('date', '<=', $endBound)
                ->selectRaw("'charges' as stream, id as record_id, date, COALESCE(reception_tracking_number, CAST(id AS CHAR)) as raw_ref, COALESCE(total_price, 0) as amount_ht_mad, -1 as sign");
        }

        if ($validStream === 'all' || $validStream === 'workforce') {
            $queries[] = DB::table('fortnight_activities as fa')
                ->leftJoin('workforces as w', 'w.id', '=', 'fa.workforce_id')
                ->whereNull('fa.deleted_at')
                ->where('fa.date', '>=', $dateStart)
                ->where('fa.date', '<=', $endBound)
                ->selectRaw("'workforce' as stream, fa.id as record_id, fa.date, COALESCE(w.full_name, CAST(fa.id AS CHAR)) as raw_ref, COALESCE(fa.price, 0) as amount_ht_mad, -1 as sign");
        }

        $union = array_shift($queries);
        foreach ($queries as $q) {
            $union->unionAll($q);
        }

        $paginator = DB::query()
            ->fromSub($union, 'spread_rows')
            ->orderByDesc('date')
            ->orderByDesc('record_id')
            ->paginate($perPage, ['stream', 'record_id', 'date', 'raw_ref', 'amount_ht_mad', 'sign'], 'page', $page);

        $rows = array_map(function (object $r): array {
            $st = (string) $r->stream;
            $ref = $st === 'workforce'
                ? (string) $r->raw_ref
                : $this->formatTracking($r->raw_ref, (int) $r->record_id, $st === 'shippings' ? 'SHP-' : 'CHG-');

            return [
                'stream' => $st,
                'record_id' => (int) $r->record_id,
                'date' => $this->ymd($r->date),
                'reference' => $ref,
                'amount_ht_mad' => round((float) $r->amount_ht_mad, 2),
                'sign' => (int) $r->sign,
            ];
        }, $paginator->items());

        return [
            'columns' => [
                ['key' => 'date', 'label_key' => 'kpi_col_date', 'type' => 'date'],
                ['key' => 'stream', 'label_key' => 'kpi_col_stream', 'type' => 'status'],
                ['key' => 'reference', 'label_key' => 'kpi_col_reference', 'type' => 'text'],
                ['key' => 'amount_ht_mad', 'label_key' => 'kpi_col_amount_ht', 'type' => 'currency'],
                ['key' => 'sign', 'label_key' => 'kpi_col_impact', 'type' => 'number'],
            ],
            'data' => $rows,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    // ════════════════════════════════════════════════════════════════════════
    // CROSS-DB SQL & FORMATTING HELPERS
    // ════════════════════════════════════════════════════════════════════════

    private function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    private function dateUpperBound(string $dateYmd): string
    {
        $clean = substr(trim($dateYmd), 0, 10);

        return $this->isSqlite() ? ($clean . ' 23:59:59') : $clean;
    }

    private function periodSelectExpr(string $col, string $granularity): string
    {
        if ($granularity === 'monthly') {
            return $this->isSqlite()
                ? "strftime('%Y-%m', {$col})"
                : "DATE_FORMAT({$col}, '%Y-%m')";
        }

        return $this->isSqlite()
            ? "substr({$col}, 1, 10)"
            : "DATE_FORMAT({$col}, '%Y-%m-%d')";
    }

    private function yearExpr(string $col): string
    {
        return $this->isSqlite()
            ? "CAST(strftime('%Y', {$col}) AS INTEGER)"
            : "YEAR({$col})";
    }

    private function monthNumExpr(string $col): string
    {
        return $this->isSqlite()
            ? "CAST(strftime('%m', {$col}) AS INTEGER)"
            : "MONTH({$col})";
    }

    private function effectiveDueDateSql(string $invAlias, string $partnerAlias): string
    {
        $delayExpr = "COALESCE({$invAlias}.payment_delay_days, {$partnerAlias}.payment_delay_days)";
        if ($this->isSqlite()) {
            $computed = "CASE WHEN {$invAlias}.date IS NOT NULL AND {$delayExpr} IS NOT NULL "
                . "THEN date({$invAlias}.date, '+' || CAST({$delayExpr} AS TEXT) || ' days') ELSE NULL END";

            return "COALESCE(substr({$invAlias}.due_date, 1, 10), {$computed})";
        }

        $computed = "CASE WHEN {$invAlias}.date IS NOT NULL AND {$delayExpr} IS NOT NULL "
            . "THEN DATE_ADD(DATE({$invAlias}.date), INTERVAL ({$delayExpr}) DAY) ELSE NULL END";

        return "COALESCE(DATE({$invAlias}.due_date), {$computed})";
    }

    /**
     * @return array<int, string>
     */
    private function generatePeriodBuckets(string $dateStart, string $dateEnd, string $granularity): array
    {
        $start = Carbon::parse($dateStart)->startOfDay();
        $end = Carbon::parse($dateEnd)->startOfDay();
        $buckets = [];

        if ($granularity === 'monthly') {
            $cursor = $start->copy()->startOfMonth();
            $endMonth = $end->copy()->startOfMonth();
            while ($cursor->lessThanOrEqualTo($endMonth)) {
                $buckets[] = $cursor->format('Y-m');
                $cursor->addMonth();
            }
        } else {
            $cursor = $start->copy();
            while ($cursor->lessThanOrEqualTo($end)) {
                $buckets[] = $cursor->format('Y-m-d');
                $cursor->addDay();
            }
        }

        return $buckets;
    }

    /**
     * @param array<string, bool> $permissionsMap
     * @param array<int, string> $required
     */
    private function hasAllFromMap(array $permissionsMap, array $required): bool
    {
        foreach ($required as $key) {
            if (empty($permissionsMap[$key])) {
                return false;
            }
        }

        return true;
    }

    private function ymd(mixed $val): string
    {
        if ($val === null || $val === '') {
            return '';
        }

        return substr((string) $val, 0, 10);
    }

    private function formatTracking(mixed $raw, int $fallbackId, string $prefix = '#'): string
    {
        if (is_array($raw)) {
            $clean = array_values(array_filter(array_map('strval', $raw)));
            return !empty($clean) ? implode(', ', $clean) : ($prefix . $fallbackId);
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || $trimmed === '[]' || $trimmed === 'null') {
                return $prefix . $fallbackId;
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $clean = array_values(array_filter(array_map('strval', $decoded)));
                return !empty($clean) ? implode(', ', $clean) : ($prefix . $fallbackId);
            }

            return $trimmed;
        }

        return $prefix . $fallbackId;
    }

    /**
     * Find missing integers strictly inside 1..max($numbers).
     *
     * @param array<int, int> $numbers
     * @return array<int, int>
     */
    private function findSequenceGaps(array $numbers): array
    {
        if (empty($numbers)) {
            return [];
        }

        $present = array_flip($numbers);
        $max = (int) max($numbers);
        $missing = [];

        for ($expected = 1; $expected <= $max; $expected++) {
            if (!isset($present[$expected])) {
                $missing[] = $expected;
            }
        }

        return $missing;
    }

    /**
     * @param \Illuminate\Contracts\Pagination\LengthAwarePaginator $paginator
     * @return array{current_page: int, last_page: int, per_page: int, total: int}
     */
    private function paginationMeta(mixed $paginator): array
    {
        return [
            'current_page' => (int) $paginator->currentPage(),
            'last_page' => (int) $paginator->lastPage(),
            'per_page' => (int) $paginator->perPage(),
            'total' => (int) $paginator->total(),
        ];
    }
}
