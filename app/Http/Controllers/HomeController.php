<?php

namespace App\Http\Controllers;

use App\Models\Charge;
use App\Models\Production;
use App\Models\RecordIssue;
use App\Models\Shipping;
use App\Models\SparePart;
use App\Models\SparePartMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseTransfer;
use App\Services\InvoiceSettlementService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class HomeController extends Controller
{
    /**
     * GET /api/home/overview
     *
     * Provides aggregated real-time KPIs, period-over-period deltas,
     * 7-day operational sparklines, actionable attention counters,
     * and unified recent activity for the Home Workspace Dashboard.
     */
    public function overview(Request $request): JsonResponse
    {
        $now = Carbon::now();
        $today = $now->toDateString();
        $yesterday = $now->copy()->subDay()->toDateString();
        $startOfMonth = $now->copy()->startOfMonth()->toDateString();
        $endOfMonth = $now->copy()->endOfMonth()->toDateString();
        $prevMonthStart = $now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $prevMonthEnd = $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();

        // 1. Operational Module KPIs with Period-over-Period Deltas
        $chargesKpi = $this->buildOperationalKpi(
            Charge::class,
            $today,
            $yesterday,
            $startOfMonth,
            $endOfMonth,
            $prevMonthStart,
            $prevMonthEnd,
            includePrice: true
        );

        $productionsKpi = $this->buildOperationalKpi(
            Production::class,
            $today,
            $yesterday,
            $startOfMonth,
            $endOfMonth,
            $prevMonthStart,
            $prevMonthEnd,
            includePrice: false,
            includeFrozenWeight: true
        );

        $shippingsKpi = $this->buildOperationalKpi(
            Shipping::class,
            $today,
            $yesterday,
            $startOfMonth,
            $endOfMonth,
            $prevMonthStart,
            $prevMonthEnd,
            includePrice: true,
            includeMonthPrice: false
        );

        $transfersKpi = $this->buildOperationalKpi(
            WarehouseTransfer::class,
            $today,
            $yesterday,
            $startOfMonth,
            $endOfMonth,
            $prevMonthStart,
            $prevMonthEnd,
            includePrice: false
        );

        // 2. 7-Day Operational Sparklines
        $sparklineDates = [];
        for ($i = 6; $i >= 0; $i--) {
            $sparklineDates[] = $now->copy()->subDays($i)->toDateString();
        }
        $sparkStart = $sparklineDates[0];
        $sparkEnd = $sparklineDates[6];

        $sparklines = [
            'dates'       => $sparklineDates,
            'charges'     => $this->buildSparklineSeries(Charge::class, $sparklineDates, $sparkStart, $sparkEnd),
            'productions' => $this->buildSparklineSeries(Production::class, $sparklineDates, $sparkStart, $sparkEnd),
            'shippings'   => $this->buildSparklineSeries(Shipping::class, $sparklineDates, $sparkStart, $sparkEnd),
        ];

        // 3. Merchandise vs Spare Parts Warehouse Split
        $warehousesKpi = $this->buildWarehouseKpis();

        // 4. Spare Parts KPI Summary
        $sparePartsKpi = $this->buildSparePartsKpis($today, $startOfMonth, $endOfMonth);

        // 5. Actionable Attention Counters
        $attention = $this->buildAttentionCounters($request->user(), $sparePartsKpi);

        // 6. Unified Recent Activity Feed (capped at 12 items)
        $recentActivity = $this->buildRecentActivity();

        // 7. System Info & Shift Detection
        $hour = $now->hour;
        if ($hour >= 6 && $hour < 14) {
            $shift = 'Morning Shift (A)';
            $shiftKey = 'shift_morning';
        } elseif ($hour >= 14 && $hour < 22) {
            $shift = 'Afternoon Shift (B)';
            $shiftKey = 'shift_afternoon';
        } else {
            $shift = 'Night Shift (C)';
            $shiftKey = 'shift_night';
        }

        return response()->json([
            'success' => true,
            'kpis' => [
                'charges'     => $chargesKpi,
                'productions' => $productionsKpi,
                'shippings'   => $shippingsKpi,
                'warehouses'  => $warehousesKpi,
                'transfers'   => $transfersKpi,
                'spare_parts' => $sparePartsKpi,
            ],
            'sparklines'      => $sparklines,
            'attention'       => $attention,
            'recent_activity' => $recentActivity,
            'system' => [
                'server_time' => $now->toIso8601String(),
                'server_date' => $today,
                'shift'       => $shift,
                'shift_key'   => $shiftKey,
                'user_count'  => (int) User::where('is_active', true)->count(),
                'total_users' => (int) User::count(),
            ],
        ]);
    }

    /**
     * Build KPI metrics and period-over-period deltas for an operational model.
     */
    private function buildOperationalKpi(
        string $modelClass,
        string $today,
        string $yesterday,
        string $startOfMonth,
        string $endOfMonth,
        string $prevMonthStart,
        string $prevMonthEnd,
        bool $includePrice = false,
        bool $includeFrozenWeight = false,
        bool $includeMonthPrice = true
    ): array {
        $todayCols = 'COUNT(*) as cnt, COALESCE(SUM(total_weight), 0) as weight';
        if ($includePrice) {
            $todayCols .= ', COALESCE(SUM(total_price), 0) as price';
        }
        if ($includeFrozenWeight) {
            $todayCols .= ', COALESCE(SUM(frozen_production_weight), 0) as frozen_weight';
        }

        $todayStats = $modelClass::query()
            ->whereDate('date', $today)
            ->selectRaw($todayCols)
            ->first();

        $yesterdayStats = $modelClass::query()
            ->whereDate('date', $yesterday)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_weight), 0) as weight')
            ->first();

        $monthCols = 'COUNT(*) as cnt, COALESCE(SUM(total_weight), 0) as weight';
        if ($includePrice && $includeMonthPrice) {
            $monthCols .= ', COALESCE(SUM(total_price), 0) as price';
        }

        $monthStats = $modelClass::query()
            ->whereDate('date', '>=', $startOfMonth)
            ->whereDate('date', '<=', $endOfMonth)
            ->selectRaw($monthCols)
            ->first();

        $prevMonthStats = $modelClass::query()
            ->whereDate('date', '>=', $prevMonthStart)
            ->whereDate('date', '<=', $prevMonthEnd)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_weight), 0) as weight')
            ->first();

        $todayWeight = round((float) ($todayStats->weight ?? 0), 2);
        $yesterdayWeight = round((float) ($yesterdayStats->weight ?? 0), 2);
        $monthWeight = round((float) ($monthStats->weight ?? 0), 2);
        $prevMonthWeight = round((float) ($prevMonthStats->weight ?? 0), 2);

        $result = [
            'today_count'       => (int) ($todayStats->cnt ?? 0),
            'today_weight'      => $todayWeight,
            'yesterday_count'   => (int) ($yesterdayStats->cnt ?? 0),
            'yesterday_weight'  => $yesterdayWeight,
            'month_count'       => (int) ($monthStats->cnt ?? 0),
            'month_weight'      => $monthWeight,
            'prev_month_count'  => (int) ($prevMonthStats->cnt ?? 0),
            'prev_month_weight' => $prevMonthWeight,
            'today_delta_pct'   => $this->calculateDeltaPct($todayWeight, $yesterdayWeight),
            'month_delta_pct'   => $this->calculateDeltaPct($monthWeight, $prevMonthWeight),
            'total_count'       => (int) $modelClass::count(),
        ];

        if ($includePrice) {
            $result['today_price'] = round((float) ($todayStats->price ?? 0), 2);
            if ($includeMonthPrice) {
                $result['month_price'] = round((float) ($monthStats->price ?? 0), 2);
            }
        }

        if ($includeFrozenWeight) {
            $result['frozen_weight'] = round((float) ($todayStats->frozen_weight ?? 0), 2);
        }

        return $result;
    }

    /**
     * Compute percentage change vs baseline, returning null when baseline is 0.
     */
    private function calculateDeltaPct(float $current, float $baseline): ?float
    {
        if ($baseline <= 0.0) {
            return null;
        }

        return round((($current - $baseline) / $baseline) * 100, 1);
    }

    /**
     * Build a 7-day weight sparkline series using a single grouped query per model.
     */
    private function buildSparklineSeries(string $modelClass, array $dates, string $start, string $end): array
    {
        $weightsByDate = $modelClass::query()
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->selectRaw('DATE(date) as d, COALESCE(SUM(total_weight), 0) as w')
            ->groupByRaw('DATE(date)')
            ->pluck('w', 'd');

        return array_map(
            fn (string $date): float => round((float) ($weightsByDate[$date] ?? 0), 2),
            $dates
        );
    }

    /**
     * Build merchandise-scoped warehouse KPIs and stock-type breakdown.
     */
    private function buildWarehouseKpis(): array
    {
        $totalWarehouses = (int) Warehouse::count();
        $hasStockType = Schema::hasColumn('warehouses', 'stock_type');

        $merchandiseQuery = Warehouse::query();
        if ($hasStockType) {
            $merchandiseQuery->where(function ($q) {
                $q->whereIn('stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
                  ->orWhereNull('stock_type');
            });
        }

        $activeCount = (int) (clone $merchandiseQuery)->count();
        $totalWeight = round((float) ((clone $merchandiseQuery)->sum('total_weight') ?? 0), 2);

        $companyCount = $hasStockType
            ? (int) Warehouse::where('stock_type', Warehouse::STOCK_TYPE_COMPANY)->count()
            : $totalWarehouses;

        $thirdPartyCount = $hasStockType
            ? (int) Warehouse::where('stock_type', Warehouse::STOCK_TYPE_THIRD_PARTY)->count()
            : 0;

        $balanceQuery = WarehouseBalance::where('is_finished', false);
        if ($hasStockType) {
            $balanceQuery->whereHas('warehouse', function ($q) {
                $q->whereIn('stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
                  ->orWhereNull('stock_type');
            });
        }

        $stockBalances = $balanceQuery
            ->selectRaw('COALESCE(SUM(remaining_weight), 0) as stored_weight, COALESCE(SUM(package_count), 0) as total_packages')
            ->first();

        return [
            'total_warehouses'  => $totalWarehouses,
            'active_count'      => $activeCount,
            'company_count'     => $companyCount,
            'third_party_count' => $thirdPartyCount,
            'total_weight'      => $totalWeight,
            'stored_weight'     => round((float) ($stockBalances->stored_weight ?? 0), 2),
            'stored_packages'   => (int) ($stockBalances->total_packages ?? 0),
        ];
    }

    /**
     * Build Spare Parts storekeeper KPIs with defensive table guards.
     */
    private function buildSparePartsKpis(string $today, string $startOfMonth, string $endOfMonth): array
    {
        $kpis = [
            'total_parts'       => 0,
            'active_parts'      => 0,
            'low_stock_count'   => 0,
            'out_of_stock_count'=> 0,
            'today_movements'   => 0,
            'month_movements'   => 0,
        ];

        try {
            if (Schema::hasTable('spare_parts')) {
                $kpis['total_parts'] = (int) SparePart::count();
                $kpis['active_parts'] = (int) SparePart::where('is_active', true)->count();
                $kpis['low_stock_count'] = (int) SparePart::where('current_stock', '>', 0)
                    ->where('min_stock', '>', 0)
                    ->whereColumn('current_stock', '<=', 'min_stock')
                    ->count();
                $kpis['out_of_stock_count'] = (int) SparePart::where('current_stock', '<=', 0)->count();
            }

            if (Schema::hasTable('spare_part_movements')) {
                $kpis['today_movements'] = (int) SparePartMovement::whereDate('date', $today)->count();
                $kpis['month_movements'] = (int) SparePartMovement::whereDate('date', '>=', $startOfMonth)
                    ->whereDate('date', '<=', $endOfMonth)
                    ->count();
            }
        } catch (\Throwable) {
            // Defensive guard: never fail overview if spare parts schema is absent/partial
        }

        return $kpis;
    }

    /**
     * Build actionable attention counters across record issues, spare parts, and due invoices.
     */
    private function buildAttentionCounters(?User $user, array $sparePartsKpi): array
    {
        $openIssuesCount = 0;
        try {
            if (Schema::hasTable('record_issues')) {
                $openIssuesCount = (int) RecordIssue::open()->count();
            }
        } catch (\Throwable) {
            $openIssuesCount = 0;
        }

        $lowStockOnly = (int) ($sparePartsKpi['low_stock_count'] ?? 0);
        $outOfStockCount = (int) ($sparePartsKpi['out_of_stock_count'] ?? 0);

        $dueSupplierInvoicesCount = 0;
        $dueClientInvoicesCount = 0;
        try {
            if (
                Schema::hasTable('supplier_invoices')
                && Schema::hasTable('client_invoices')
                && Schema::hasTable('supplier_payments')
                && Schema::hasTable('client_payments')
            ) {
                $dueSummary = app(InvoiceSettlementService::class)->getDueAlertsSummary($user);
                $dueSupplierInvoicesCount = (int) ($dueSummary['summary']['supplier_count'] ?? 0);
                $dueClientInvoicesCount = (int) ($dueSummary['summary']['client_count'] ?? 0);
            }
        } catch (\Throwable) {
            $dueSupplierInvoicesCount = 0;
            $dueClientInvoicesCount = 0;
        }

        return [
            'open_issues_count'              => $openIssuesCount,
            'low_stock_spare_parts_count'    => $lowStockOnly + $outOfStockCount,
            'out_of_stock_spare_parts_count' => $outOfStockCount,
            'due_supplier_invoices_count'    => $dueSupplierInvoicesCount,
            'due_client_invoices_count'      => $dueClientInvoicesCount,
            'due_invoices_count'             => $dueSupplierInvoicesCount + $dueClientInvoicesCount,
        ];
    }

    /**
     * Build unified, chronologically sorted recent activity feed capped at 12 items.
     */
    private function buildRecentActivity(): array
    {
        $items = [];

        $recentCharges = Charge::with('supplier:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(4)
            ->get(['id', 'date', 'reception_tracking_number', 'total_weight', 'total_price', 'supplier_id', 'created_at']);

        foreach ($recentCharges as $charge) {
            $items[] = [
                'id'                        => (int) $charge->id,
                'record_id'                 => (int) $charge->id,
                'type'                      => 'charge',
                'route_name'                => 'view_charge',
                'date'                      => $charge->date?->toDateString(),
                'created_at'                => $charge->created_at?->toIso8601String(),
                'total_weight'              => round((float) $charge->total_weight, 2),
                'total_price'               => round((float) $charge->total_price, 2),
                'reception_tracking_number' => $charge->reception_tracking_number,
                'reference'                 => RecordIssue::formatTracking($charge->reception_tracking_number) ?? (string) $charge->id,
                'supplier_name'             => $charge->supplier?->name,
                'supplier'                  => $charge->supplier ? ['id' => $charge->supplier->id, 'name' => $charge->supplier->name] : null,
                '_sort_ts'                  => $charge->created_at?->getTimestamp() ?? 0,
            ];
        }

        $recentProductions = Production::orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(4)
            ->get(['id', 'date', 'production_tracking_number', 'production_type', 'total_weight', 'created_at']);

        foreach ($recentProductions as $production) {
            $items[] = [
                'id'                         => (int) $production->id,
                'record_id'                  => (int) $production->id,
                'type'                       => 'production',
                'route_name'                 => 'view_production',
                'date'                       => $production->date?->toDateString(),
                'created_at'                 => $production->created_at?->toIso8601String(),
                'total_weight'               => round((float) $production->total_weight, 2),
                'production_type'            => $production->production_type,
                'production_tracking_number' => $production->production_tracking_number,
                'reference'                  => RecordIssue::formatTracking($production->production_tracking_number) ?? (string) $production->id,
                '_sort_ts'                   => $production->created_at?->getTimestamp() ?? 0,
            ];
        }

        $recentShippings = Shipping::with('client:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(4)
            ->get(['id', 'date', 'shipping_tracking_number', 'total_weight', 'client_id', 'created_at']);

        foreach ($recentShippings as $shipping) {
            $items[] = [
                'id'                       => (int) $shipping->id,
                'record_id'                => (int) $shipping->id,
                'type'                     => 'shipping',
                'route_name'               => 'view_shipping',
                'date'                     => $shipping->date?->toDateString(),
                'created_at'               => $shipping->created_at?->toIso8601String(),
                'total_weight'             => round((float) $shipping->total_weight, 2),
                'shipping_tracking_number' => $shipping->shipping_tracking_number,
                'reference'                => RecordIssue::formatTracking($shipping->shipping_tracking_number) ?? (string) $shipping->id,
                'client_name'              => $shipping->client?->name,
                'client'                   => $shipping->client ? ['id' => $shipping->client->id, 'name' => $shipping->client->name] : null,
                '_sort_ts'                 => $shipping->created_at?->getTimestamp() ?? 0,
            ];
        }

        $recentTransfers = WarehouseTransfer::orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(3)
            ->get(['id', 'date', 'transfer_tracking_number', 'total_weight', 'created_at']);

        foreach ($recentTransfers as $transfer) {
            $items[] = [
                'id'                       => (int) $transfer->id,
                'record_id'                => (int) $transfer->id,
                'type'                     => 'transfer',
                'route_name'               => 'list_warehouse_transfer',
                'date'                     => $transfer->date?->toDateString(),
                'created_at'               => $transfer->created_at?->toIso8601String(),
                'total_weight'             => round((float) $transfer->total_weight, 2),
                'transfer_tracking_number' => $transfer->transfer_tracking_number,
                'reference'                => RecordIssue::formatTracking($transfer->transfer_tracking_number) ?? (string) $transfer->id,
                '_sort_ts'                 => $transfer->created_at?->getTimestamp() ?? 0,
            ];
        }

        try {
            if (Schema::hasTable('spare_part_movements') && Schema::hasTable('spare_parts')) {
                $recentMovements = SparePartMovement::with('sparePart:id,name,reference,unit')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->take(3)
                    ->get(['id', 'spare_part_id', 'reference', 'type', 'quantity', 'date', 'recipient_name', 'created_at']);

                foreach ($recentMovements as $movement) {
                    $items[] = [
                        'id'             => (int) $movement->id,
                        'record_id'      => (int) $movement->id,
                        'type'           => 'spare_part',
                        'route_name'     => 'spare_parts_management',
                        'route_query'    => ['tab' => 'movements'],
                        'movement_type'  => $movement->type,
                        'quantity'       => round((float) $movement->quantity, 2),
                        'unit'           => $movement->sparePart?->unit ?? 'pcs',
                        'part_name'      => $movement->sparePart?->name,
                        'part_reference' => $movement->sparePart?->reference,
                        'reference'      => $movement->reference,
                        'recipient_name' => $movement->recipient_name,
                        'date'           => $movement->date?->toDateString(),
                        'created_at'     => $movement->created_at?->toIso8601String(),
                        '_sort_ts'       => $movement->created_at?->getTimestamp() ?? 0,
                    ];
                }
            }
        } catch (\Throwable) {
            // Defensive guard if spare parts tables are absent
        }

        usort($items, function (array $a, array $b): int {
            $cmp = ($b['_sort_ts'] ?? 0) <=> ($a['_sort_ts'] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            return ($b['id'] ?? 0) <=> ($a['id'] ?? 0);
        });

        return array_map(static function (array $item): array {
            unset($item['_sort_ts']);
            return $item;
        }, array_slice($items, 0, 12));
    }
}
