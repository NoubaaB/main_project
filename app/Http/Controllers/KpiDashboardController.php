<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Kpi\KpiAggregationService;
use App\Services\Kpi\KpiCacheService;
use App\Services\Kpi\KpiCatalogRegistry;
use App\Services\Kpi\KpiPermissionGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Stage 9B — Permission-Aware KPI Dashboard HTTP Controller (Read-Only).
 *
 * Security invariants:
 * - Every endpoint enforces KpiPermissionGuard (zero Admin / Super Admin bypass).
 * - Authorization ALWAYS executes before any cache lookup or DB aggregation.
 * - Supplying `warehouse_id` or `stock_regime` without explicit `warehouses.view`
 *   returns HTTP 403 immediately before any DB lookup.
 * - All responses carry `Cache-Control: no-store, private` and `Pragma: no-cache`.
 */
class KpiDashboardController extends Controller
{
    private const MAX_RANGE_DAYS = 366;
    private const MAX_DAILY_GRANULARITY_DAYS = 92;
    private const AUTO_DAILY_THRESHOLD_DAYS = 62;

    public function __construct(
        private readonly KpiPermissionGuard $guard,
        private readonly KpiCatalogRegistry $registry,
        private readonly KpiAggregationService $aggregation,
    ) {
    }

    /**
     * GET /api/kpi/overview
     */
    public function overview(Request $request): JsonResponse
    {
        $freshUser = $this->guard->assertPermission($request->user(), KpiPermissionGuard::PERM_DASHBOARD_VIEW);
        $this->enforceProberSafeWarehouseFilter($request, $freshUser);

        $params = $this->validatePeriodAndFilterParams($request, requireGranularity: true);
        $permissionsMap = $this->guard->permissionsMapForUser($freshUser);
        $sortedPerms = $this->guard->sortedExplicitPermissions($freshUser);

        $cacheResult = KpiCacheService::remember(
            $freshUser,
            $sortedPerms,
            'overview',
            $params,
            fn (): array => $this->aggregation->buildOverviewPayload($permissionsMap, $params)
        );

        $payload = $cacheResult['payload'];
        $payload['meta']['cached'] = $cacheResult['cached'];

        return $this->noStoreJson($payload);
    }

    /**
     * GET /api/kpi/kpis/{kpiId}
     */
    public function show(Request $request, string $kpiId): JsonResponse
    {
        $freshUser = $this->guard->assertPermission($request->user(), KpiPermissionGuard::PERM_DASHBOARD_VIEW);

        $def = $this->registry->find($kpiId);
        if ($def === null) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => 'Unknown KPI identifier.',
            ], 404);
        }

        $this->guard->assertPermission($freshUser, $def['required_permissions'], requireAll: true);
        $this->enforceProberSafeWarehouseFilter($request, $freshUser);

        $params = $this->validatePeriodAndFilterParams($request, requireGranularity: false);
        $sortedPerms = $this->guard->sortedExplicitPermissions($freshUser);

        $cacheResult = KpiCacheService::remember(
            $freshUser,
            $sortedPerms,
            "kpi.{$kpiId}",
            $params,
            function () use ($kpiId, $params): array {
                $kpi = $this->aggregation->computeSingleKpi($kpiId, $params);

                return [
                    'ok' => true,
                    'last_updated_at' => now()->toIso8601String(),
                    'period' => [
                        'date_start' => $params['date_start'],
                        'date_end' => $params['date_end'],
                        'days_count' => $params['days_count'],
                        'fiscal_year' => $params['fiscal_year'],
                    ],
                    'kpi' => $kpi,
                    'meta' => [
                        'cached' => false,
                        'cache_ttl_seconds' => KpiCacheService::DEFAULT_TTL,
                        'max_range_days' => self::MAX_RANGE_DAYS,
                    ],
                ];
            }
        );

        $payload = $cacheResult['payload'];
        $payload['meta']['cached'] = $cacheResult['cached'];

        return $this->noStoreJson($payload);
    }

    /**
     * GET /api/kpi/drill-down/{kpiId}
     */
    public function drillDown(Request $request, string $kpiId): JsonResponse
    {
        $freshUser = $this->guard->assertPermission($request->user(), KpiPermissionGuard::PERM_DASHBOARD_VIEW);

        $def = $this->registry->find($kpiId);
        if ($def === null) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => 'Unknown KPI identifier.',
            ], 404);
        }

        $this->guard->assertPermission($freshUser, $def['required_permissions'], requireAll: true);
        $this->enforceProberSafeWarehouseFilter($request, $freshUser);

        $params = $this->validatePeriodAndFilterParams($request, requireGranularity: false);
        $pagination = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'stream' => ['nullable', 'string', 'in:all,charges,shippings,workforce'],
        ]);

        $page = (int) ($pagination['page'] ?? 1);
        $perPage = (int) ($pagination['per_page'] ?? 25);
        $params['stream'] = (string) ($pagination['stream'] ?? 'all');

        $sortedPerms = $this->guard->sortedExplicitPermissions($freshUser);
        $cacheParams = array_merge($params, ['page' => $page, 'per_page' => $perPage]);

        $cacheResult = KpiCacheService::remember(
            $freshUser,
            $sortedPerms,
            "drill_down.{$kpiId}",
            $cacheParams,
            fn (): array => $this->aggregation->getDrillDown($kpiId, $params, $page, $perPage)
        );

        return $this->noStoreJson($cacheResult['payload']);
    }

    /**
     * Prober-safe warehouse filter gate: if `warehouse_id` or `stock_regime` is supplied
     * without explicit `warehouses.view`, throw 403 BEFORE any validation or DB lookup.
     */
    private function enforceProberSafeWarehouseFilter(Request $request, User $freshUser): void
    {
        $hasWarehouseId = $request->filled('warehouse_id');
        $hasStockRegime = $request->filled('stock_regime');

        if (($hasWarehouseId || $hasStockRegime) && !$this->guard->hasExplicitPermission($freshUser, 'warehouses.view')) {
            $this->guard->assertPermission($freshUser, 'warehouses.view');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePeriodAndFilterParams(Request $request, bool $requireGranularity): array
    {
        $validated = $request->validate([
            'date_start' => ['nullable', 'date'],
            'date_end' => ['nullable', 'date', 'after_or_equal:date_start'],
            'granularity' => ['nullable', 'string', 'in:daily,monthly'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'stock_regime' => ['nullable', 'string', 'in:all,company,third_party,packaging'],
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $dateStart = !empty($validated['date_start'])
            ? Carbon::parse((string) $validated['date_start'])->toDateString()
            : now()->startOfMonth()->toDateString();

        $dateEnd = !empty($validated['date_end'])
            ? Carbon::parse((string) $validated['date_end'])->toDateString()
            : now()->toDateString();

        $startCarbon = Carbon::parse($dateStart)->startOfDay();
        $endCarbon = Carbon::parse($dateEnd)->startOfDay();

        if ($endCarbon->lt($startCarbon)) {
            throw ValidationException::withMessages([
                'date_end' => ['date_end must be greater than or equal to date_start.'],
            ]);
        }

        $diffDays = (int) $startCarbon->diffInDays($endCarbon);
        if ($diffDays > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'date_end' => ['Date range cannot exceed ' . self::MAX_RANGE_DAYS . ' days.'],
            ]);
        }

        $daysCount = $diffDays + 1;
        $requestedGranularity = $validated['granularity'] ?? null;

        if ($requestedGranularity === 'daily' && $diffDays > self::MAX_DAILY_GRANULARITY_DAYS) {
            throw ValidationException::withMessages([
                'granularity' => ['Daily granularity is limited to ranges of at most ' . self::MAX_DAILY_GRANULARITY_DAYS . ' days.'],
            ]);
        }

        $granularity = $requestedGranularity
            ?? ($diffDays <= self::AUTO_DAILY_THRESHOLD_DAYS ? 'daily' : 'monthly');

        $fiscalYear = isset($validated['fiscal_year'])
            ? (int) $validated['fiscal_year']
            : (int) substr($dateEnd, 0, 4);

        return [
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'days_count' => $daysCount,
            'granularity' => $requireGranularity ? $granularity : 'monthly',
            'warehouse_id' => isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null,
            'stock_regime' => (string) ($validated['stock_regime'] ?? 'all'),
            'fiscal_year' => $fiscalYear,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function noStoreJson(array $payload, int $status = 200): JsonResponse
    {
        return response()
            ->json($payload, $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
