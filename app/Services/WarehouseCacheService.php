<?php

namespace App\Services;

use App\Models\FishTypePrice;
use App\Models\FishTypeWap;
use App\Models\GuanoTypePrice;
use App\Models\PackageTypePrice;
use App\Support\TransactionAfterCommit;
use Illuminate\Support\Facades\Cache;

class WarehouseCacheService
{
    public const VERSION_KEY = 'wh_stock_cache_version';
    public const SCHEMA_VERSION = 2;
    public const DEFAULT_TTL = 120;

    /**
     * Models whose mutations must invalidate cached warehouse stock & valuation reads.
     */
    public const INVALIDATING_MODELS = [
        'Warehouse',
        'WarehouseCategory',
        'WarehouseBalance',
        'WarehouseBalanceOperation',
        'StockLotMovement',
        'WarehouseTransfer',
        'DetailWarehouseTransfer',
        'WarehouseStockReset',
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
        'Supplier',
        'Charge',
        'DetailCharge',
        'Production',
        'ProductionCategory',
        'DetailProduction',
        'DetailProductionCategory',
        'DetailProductionPackage',
        'Shipping',
        'DetailShipping',
        'Inventory',
        'DetailInventory',
    ];

    /**
     * Get the current monotonic warehouse read-cache version.
     */
    public static function getVersion(): int
    {
        try {
            $version = Cache::rememberForever(self::VERSION_KEY, fn () => 1);
            return max(1, (int) $version);
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /**
     * Bump the warehouse read-cache version and flush static per-process model caches.
     */
    public static function bumpVersion(): int
    {
        // Always reset in-process static caches so tests & workers never see stale lookups
        if (class_exists(FishTypeWap::class)) {
            FishTypeWap::clearCachedRules();
        }
        if (class_exists(FishTypePrice::class)) {
            FishTypePrice::clearCachedRules();
        }
        if (class_exists(GuanoTypePrice::class)) {
            GuanoTypePrice::clearCachedRules();
        }
        if (class_exists(PackageTypePrice::class)) {
            PackageTypePrice::clearCachedRules();
        }
        if (class_exists(WarehouseValuationService::class)) {
            WarehouseValuationService::clearStaticCaches();
        }

        $bumped = null;

        TransactionAfterCommit::run(null, static function () use (&$bumped): void {
            if (class_exists(FishTypeWap::class)) {
                FishTypeWap::clearCachedRules();
            }
            if (class_exists(FishTypePrice::class)) {
                FishTypePrice::clearCachedRules();
            }
            if (class_exists(GuanoTypePrice::class)) {
                GuanoTypePrice::clearCachedRules();
            }
            if (class_exists(PackageTypePrice::class)) {
                PackageTypePrice::clearCachedRules();
            }
            if (class_exists(WarehouseValuationService::class)) {
                WarehouseValuationService::clearStaticCaches();
            }

            $next = 1;
            try {
                $current = (int) Cache::get(self::VERSION_KEY, 1);
                $next = max(2, $current + 1);
                Cache::forever(self::VERSION_KEY, $next);

                if (config('cache.default') !== 'file' && !app()->runningUnitTests()) {
                    try {
                        $fileCurrent = (int) Cache::store('file')->get(self::VERSION_KEY, 1);
                        Cache::store('file')->forever(self::VERSION_KEY, max(2, $fileCurrent + 1));
                    } catch (\Throwable $ce) {
                        // Ignore if file store is unavailable
                    }
                }
            } catch (\Throwable $e) {
                // Do not interrupt mutations if cache store has an issue
            }
            $bumped = $next;
        });

        return $bumped ?? self::getVersion();
    }

    /**
     * Check whether a model class/basename affects warehouse stock read caches.
     */
    public static function isInvalidatingModel(string $modelName): bool
    {
        $base = class_basename($modelName);
        return in_array($base, self::INVALIDATING_MODELS, true);
    }

    /**
     * Conditionally bump version when an invalidating model changes.
     */
    public static function bumpIfRelevant(string $modelName): void
    {
        if (self::isInvalidatingModel($modelName)) {
            self::bumpVersion();
        }
    }

    /**
     * Build a deterministic versioned cache key for an endpoint and normalized params.
     */
    public static function buildKey(string $endpoint, array $params = []): string
    {
        $version = self::getVersion();
        $normalized = self::normalizeParams(array_merge([
            '_locale' => app()->getLocale(),
        ], $params));

        $hash = md5(json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return "wh:s" . self::SCHEMA_VERSION . ":v{$version}:{$endpoint}:{$hash}";
    }

    /**
     * Cache a warehouse read payload with versioned invalidation and short TTL.
     */
    public static function remember(string $endpoint, array $params, callable $callback, int $ttl = self::DEFAULT_TTL): mixed
    {
        $key = self::buildKey($endpoint, $params);

        try {
            return Cache::remember($key, $ttl, $callback);
        } catch (\Throwable $e) {
            return $callback();
        }
    }

    /**
     * Recursively normalize query params so equivalent parameter orders hit the same cache key.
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
