<?php

namespace App\Services\Kpi;

use App\Models\User;
use App\Support\TransactionAfterCommit;
use Illuminate\Support\Facades\Cache;

/**
 * Scope-isolated, versioned read cache for Stage 9B KPI Dashboard endpoints.
 *
 * Security invariants:
 * - Authorization MUST always precede cache lookup (never cache unauthorized access).
 * - Cache key embeds `userId + roleId + sha256(sortedExplicitPermissions) + endpoint + sha256(normalizedParams)`
 *   so users, roles, or changed permission sets NEVER share cached payloads.
 * - TTL is strictly bounded to 60 seconds and bumped on any ERP mutation via KpiCacheService::bumpIfRelevant().
 */
class KpiCacheService
{
    public const VERSION_KEY = 'kpi_dashboard_cache_version';
    public const DEFAULT_TTL = 60;

    /**
     * Models whose mutations must invalidate cached KPI Dashboard payloads.
     *
     * @var array<int, string>
     */
    public const INVALIDATING_MODELS = [
        'Charge',
        'DetailCharge',
        'ChargeCategory',
        'Production',
        'DetailProduction',
        'DetailProductionCategory',
        'DetailProductionPackage',
        'ProductionCategory',
        'Shipping',
        'DetailShipping',
        'ShippingCategory',
        'Warehouse',
        'WarehouseCategory',
        'WarehouseBalance',
        'WarehouseBalanceOperation',
        'StockLotMovement',
        'WarehouseTransfer',
        'DetailWarehouseTransfer',
        'WarehouseStockReset',
        'StorageInvoice',
        'StorageInvoiceLine',
        'FishType',
        'FishTypeWap',
        'FishTypePrice',
        'FishFamily',
        'FishProcessType',
        'SejourRate',
        'PackageType',
        'PackageSecondaryConfig',
        'PackageTypePrice',
        'GuanoType',
        'GuanoTypePrice',
        'Client',
        'ClientInvoice',
        'ClientPayment',
        'Supplier',
        'SupplierInvoice',
        'SupplierPayment',
        'SupplierPaymentOrder',
        'FortnightActivity',
        'Workforce',
        'WorkforceFortnightPayment',
        'SparePart',
        'SparePartCategory',
        'SparePartMovement',
        'AccountingEntry',
        'AccountingAccount',
        'AccountingAccountMapping',
        'AccountingFecSetting',
        'AccountingFecExport',
        'Inventory',
        'DetailInventory',
        'Role',
        'User',
        'CompanySetting',
    ];

    public static function getVersion(): int
    {
        try {
            $version = Cache::rememberForever(self::VERSION_KEY, fn () => 1);
            return max(1, (int) $version);
        } catch (\Throwable) {
            return 1;
        }
    }

    public static function bumpVersion(): int
    {
        $bumped = null;

        TransactionAfterCommit::run(null, static function () use (&$bumped): void {
            $next = 2;
            try {
                $current = (int) Cache::get(self::VERSION_KEY, 1);
                $next = max(2, $current + 1);
                Cache::forever(self::VERSION_KEY, $next);

                if (config('cache.default') !== 'file' && !app()->runningUnitTests()) {
                    try {
                        $fileCurrent = (int) Cache::store('file')->get(self::VERSION_KEY, 1);
                        Cache::store('file')->forever(self::VERSION_KEY, max(2, $fileCurrent + 1));
                    } catch (\Throwable) {
                        // Ignore if file store is unavailable
                    }
                }
            } catch (\Throwable) {
                // Non-blocking
            }
            $bumped = $next;
        });

        return $bumped ?? self::getVersion();
    }

    public static function isInvalidatingModel(string $modelName): bool
    {
        $base = class_basename($modelName);

        return $base !== '' && in_array($base, self::INVALIDATING_MODELS, true);
    }

    public static function bumpIfRelevant(string $modelName): void
    {
        if (self::isInvalidatingModel($modelName)) {
            self::bumpVersion();
        }
    }

    /**
     * Build a deterministic, permission-isolated cache key for a freshly authorized user.
     *
     * @param array<int, string> $sortedExplicitPermissions
     * @param array<string, mixed> $params
     */
    public static function buildKey(
        User $freshUser,
        array $sortedExplicitPermissions,
        string $endpoint,
        array $params = []
    ): string {
        $version = self::getVersion();
        $userId = (int) $freshUser->getKey();
        $roleId = (int) ($freshUser->role_id ?? $freshUser->role?->id ?? 0);

        $cleanPerms = array_values(array_unique(array_map('strval', $sortedExplicitPermissions)));
        sort($cleanPerms, SORT_STRING);
        $permHash = hash('sha256', json_encode($cleanPerms, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');

        $normalized = self::normalizeParams($params);
        $paramsHash = hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        $safeEndpoint = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $endpoint) ?: 'endpoint';

        return "kpi:v{$version}:u{$userId}:r{$roleId}:p{$permHash}:e{$safeEndpoint}:{$paramsHash}";
    }

    /**
     * Retrieve a cached payload for the given authorized user/permissions/endpoint/params
     * or compute and store it for TTL seconds.
     *
     * @param array<int, string> $sortedExplicitPermissions
     * @param array<string, mixed> $params
     * @return array{payload: array<string, mixed>, cached: bool}
     */
    public static function remember(
        User $freshUser,
        array $sortedExplicitPermissions,
        string $endpoint,
        array $params,
        callable $callback,
        int $ttl = self::DEFAULT_TTL
    ): array {
        $key = self::buildKey($freshUser, $sortedExplicitPermissions, $endpoint, $params);

        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return ['payload' => $hit, 'cached' => true];
            }
        } catch (\Throwable) {
            // Fall through to live computation
        }

        $payload = $callback();

        try {
            Cache::put($key, $payload, $ttl);
        } catch (\Throwable) {
            // Non-blocking
        }

        return ['payload' => $payload, 'cached' => false];
    }

    /**
     * Recursively normalize query params so equivalent parameter orders hit the same cache key.
     *
     * @param array<string|int, mixed> $params
     * @return array<string|int, mixed>
     */
    public static function normalizeParams(array $params): array
    {
        $out = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $isList = array_is_list($value);
                $normalized = self::normalizeParams($value);
                if ($isList) {
                    $out[$key] = $normalized;
                } else {
                    ksort($normalized);
                    $out[$key] = $normalized;
                }
            } elseif (is_bool($value)) {
                $out[$key] = $value ? 1 : 0;
            } elseif ($value === null) {
                $out[$key] = null;
            } elseif (is_int($value) || is_float($value)) {
                $out[$key] = $value;
            } else {
                $out[$key] = (string) $value;
            }
        }

        if (!array_is_list($out)) {
            ksort($out);
        }

        return $out;
    }
}
