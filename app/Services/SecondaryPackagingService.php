<?php

namespace App\Services;

use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailProductionPackage;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\PackageTypePrice;
use App\Models\Production;
use App\Models\StockLotMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Services\Stock\StockLotLedgerService;
use App\Support\DetailStockRegimeValidator;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SecondaryPackagingService
{
    use BroadcastsModelChanges;

    /**
     * Scope a Warehouse query to active merchandise packaging warehouses
     * (stock_type != spare_parts AND (is_carton_source = true OR warehouse_type = 'PackageType')).
     */
    public static function applyPackagingWarehouseScope($query)
    {
        return $query->merchandise()
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->where('is_carton_source', true)
                    ->orWhere('warehouse_type', 'PackageType');
            });
    }

    /**
     * Resolve the default active merchandise packaging warehouse ID:
     * 1. First active merchandise packaging warehouse with allow_production_effect = true.
     * 2. Fallback: first active merchandise packaging warehouse.
     * 3. Otherwise null.
     */
    public static function resolveDefaultPackagingWarehouseId(): ?int
    {
        $preferred = self::applyPackagingWarehouseScope(Warehouse::query())
            ->where('allow_production_effect', true)
            ->orderBy('id', 'asc')
            ->value('id');

        if ($preferred !== null) {
            return (int) $preferred;
        }

        $fallback = self::applyPackagingWarehouseScope(Warehouse::query())
            ->orderBy('id', 'asc')
            ->value('id');

        return $fallback !== null ? (int) $fallback : null;
    }

    /**
     * Preload active PackageSecondaryConfig rows grouped by package_type_id
     * ordered by date_start DESC, id DESC.
     */
    public static function preloadConfigsByPackageType(): Collection
    {
        return PackageSecondaryConfig::query()
            ->whereNull('deleted_at')
            ->orderBy('date_start', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->groupBy('package_type_id');
    }

    /**
     * Preload latest positive unit prices for PackageType balances across packaging
     * (and fallback merchandise) warehouses in a single query.
     *
     * Returns a map containing both:
     * - int $packageTypeId => float $unitPrice (global latest positive price)
     * - string "{$packageTypeId}:{$warehouseId}" => float $unitPrice (warehouse-specific latest positive price)
     *
     * @param  array<int>|null $packageTypeIds
     * @return array<int|string, float>
     */
    public static function loadPackagingUnitPricesMap(?array $packageTypeIds = null): array
    {
        $query = WarehouseBalance::query()
            ->whereNull('deleted_at')
            ->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
            ->where('warehouse_operation', 'stock_in')
            ->whereHas('warehouse', fn ($w) => $w->merchandise())
            ->with('warehouse:id,stock_type,warehouse_type,is_carton_source')
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc');

        if ($packageTypeIds !== null) {
            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $packageTypeIds), fn ($id) => $id > 0)));
            if (empty($cleanIds)) {
                return [];
            }
            $query->whereIn('stockable_id', $cleanIds);
        }

        $balances = $query->get([
            'id',
            'warehouse_id',
            'stockable_id',
            'unit_price',
            'total_price',
            'package_count',
            'date',
        ]);

        $packagingGlobal = [];
        $fallbackGlobal = [];
        $byWarehouse = [];

        foreach ($balances as $bal) {
            $price = self::extractBalanceUnitPrice($bal);
            if ($price <= 0) {
                continue;
            }

            $pkgId = (int) $bal->stockable_id;
            $whId = (int) $bal->warehouse_id;
            $whKey = "{$pkgId}:{$whId}";
            if (!isset($byWarehouse[$whKey])) {
                $byWarehouse[$whKey] = $price;
            }

            $isPkgWh = $bal->warehouse && DetailStockRegimeValidator::isPackagingWarehouse($bal->warehouse);
            if ($isPkgWh) {
                if (!isset($packagingGlobal[$pkgId])) {
                    $packagingGlobal[$pkgId] = $price;
                }
            } elseif (!isset($fallbackGlobal[$pkgId])) {
                $fallbackGlobal[$pkgId] = $price;
            }
        }

        $map = $byWarehouse;
        foreach ($fallbackGlobal as $pkgId => $price) {
            $map[$pkgId] = $price;
        }
        foreach ($packagingGlobal as $pkgId => $price) {
            $map[$pkgId] = $price;
        }

        return $map;
    }

    /**
     * Resolve active PackageSecondaryConfig for a package type and date,
     * supporting null (DB lookup), flat Collection/array, or grouped Collection/array by package_type_id.
     */
    public static function findConfigForPackageAndDate(int $packageTypeId, ?string $date, $configsByPkg = null): ?PackageSecondaryConfig
    {
        if ($packageTypeId <= 0 || !$date) {
            return null;
        }

        $dateStr = substr((string) $date, 0, 10);
        if ($dateStr === '') {
            return null;
        }

        if ($configsByPkg === null) {
            return PackageSecondaryConfig::getConfigForPackageAndDate($packageTypeId, $dateStr);
        }

        $candidates = self::extractConfigCandidates($configsByPkg, $packageTypeId);
        $best = null;
        $bestDateStart = '';
        $bestId = -1;

        foreach ($candidates as $c) {
            if (!$c instanceof PackageSecondaryConfig) {
                continue;
            }
            if ((int) $c->package_type_id !== $packageTypeId) {
                continue;
            }
            $ds = is_string($c->date_start)
                ? substr($c->date_start, 0, 10)
                : ($c->date_start ? $c->date_start->format('Y-m-d') : '');
            if ($ds === '' || $ds > $dateStr) {
                continue;
            }
            if ($c->date_end) {
                $de = is_string($c->date_end) ? substr($c->date_end, 0, 10) : $c->date_end->format('Y-m-d');
                if ($de !== '' && $de < $dateStr) {
                    continue;
                }
            }

            $cid = (int) $c->id;
            if ($best === null || $ds > $bestDateStart || ($ds === $bestDateStart && $cid > $bestId)) {
                $best = $c;
                $bestDateStart = $ds;
                $bestId = $cid;
            }
        }

        return $best;
    }

    /**
     * Cache helper to locate the matching secondary configuration in memory.
     */
    public function findConfigInMemory(int $packageTypeId, string $date, Collection $configs): ?PackageSecondaryConfig
    {
        return self::findConfigForPackageAndDate($packageTypeId, $date, $configs);
    }

    /**
     * Automatic secondary packaging is permanently disabled.
     * Packaging consumption and stock-out are calculated STRICTLY from user-entered
     * Production `detail_production_packages` ("Add Packaging Articles").
     *
     * @param DetailProduction|object|array<string, mixed> $dp
     * @param DetailProductionCategory|object|array<string, mixed>|null $category
     */
    public static function isDetailEligibleForAutoSecondaryPackaging($dp, $category = null): bool
    {
        return false;
    }

    /**
     * Determine whether a Production has active manual DetailProductionPackage rows.
     */
    public static function hasManualPackages(Production $production): bool
    {
        if ($production->relationLoaded('detailProductionPackages')) {
            return $production->detailProductionPackages
                ->filter(fn ($pkg) => $pkg->deleted_at === null)
                ->isNotEmpty();
        }

        if (!$production->exists) {
            return false;
        }

        return $production->detailProductionPackages()->whereNull('deleted_at')->exists();
    }

    /**
     * Resolve deterministic packaging provenance for a Production:
     * - 'manual': detailProductionPackages has >= 1 active row
     * - 'none':   otherwise (NEVER 'automatic')
     */
    public static function resolveProductionMode(Production $production, $configsByPkg = null): string
    {
        return self::hasManualPackages($production) ? 'manual' : 'none';
    }

    /**
     * Build authoritative secondary packaging breakdown from manual DetailProductionPackage rows
     * (models or normalized payload arrays).
     *
     * Prices each user-entered packaging article row directly from WarehouseBalance unit prices
     * via resolvePackagingUnitPrice() (preferring $pkg->warehouse_id if set, falling back to any
     * active packaging warehouse balance for PackageType stockable_id = $pkg->package_type_id).
     * Legacy PackageSecondaryConfig rules are never applied to user-entered package rows.
     *
     * @param  iterable<int, mixed> $packageRows
     * @return array{mode: string, nbr_box: float, consumed_quantity: float, total_cost: float, components: array<int, array<string, mixed>>}
     */
    public static function buildBreakdownFromPackageRows(
        iterable $packageRows,
        ?string $prodDate,
        $configsByPkg = null,
        $pkgUnitPrices = null,
        $priceRules = null
    ): array {
        $totalBoxes = 0.0;
        $totalConsumed = 0.0;
        $totalCost = 0.0;
        $componentsByKey = [];
        $pkgNameCache = [];
        $normalizedProdDate = self::normalizeDateString($prodDate);
        $resolvedPriceRules = $priceRules instanceof Collection
            ? $priceRules
            : PackageTypePrice::getAllRulesCached();

        foreach ($packageRows as $pkg) {
            if (is_object($pkg) && ($pkg->deleted_at ?? null) !== null) {
                continue;
            }
            if (is_array($pkg) && !empty($pkg['deleted_at'])) {
                continue;
            }

            $pkgTypeId = (int) (is_array($pkg) ? ($pkg['package_type_id'] ?? 0) : ($pkg->package_type_id ?? 0));
            if ($pkgTypeId <= 0) {
                if ($pkg instanceof DetailProductionPackage) {
                    $pkg->setResolvedPricing(0.0, 0.0);
                    $pkg->append(['unit_price', 'total_cost']);
                }
                continue;
            }

            $nbrBox = round((float) (is_array($pkg) ? ($pkg['nbr_box'] ?? 0) : ($pkg->nbr_box ?? 0)), 2);
            $multiplier = (float) (is_array($pkg) ? ($pkg['multiplier'] ?? 1) : ($pkg->multiplier ?? 1));
            if ($multiplier <= 0) {
                $multiplier = 1.0;
            }
            $consumedQty = (float) (is_array($pkg) ? ($pkg['consumed_quantity'] ?? 0) : ($pkg->consumed_quantity ?? 0));
            if ($consumedQty <= 0 && $nbrBox > 0) {
                $consumedQty = round($nbrBox * $multiplier, 2);
            }
            if ($consumedQty <= 0) {
                if ($pkg instanceof DetailProductionPackage) {
                    $pkg->setResolvedPricing(0.0, 0.0);
                    $pkg->append(['unit_price', 'total_cost']);
                }
                continue;
            }

            $warehouseId = is_array($pkg)
                ? (!empty($pkg['warehouse_id']) ? (int) $pkg['warehouse_id'] : null)
                : (!empty($pkg->warehouse_id) ? (int) $pkg->warehouse_id : null);

            $totalBoxes = round($totalBoxes + $nbrBox, 2);
            $totalConsumed = round($totalConsumed + $consumedQty, 2);

            $unitPrice = self::resolvePackagingUnitPrice(
                $pkgTypeId,
                $warehouseId,
                $pkgUnitPrices,
                $normalizedProdDate,
                $resolvedPriceRules
            );
            $rowTotalCost = round($consumedQty * $unitPrice, 2);
            $totalCost = round($totalCost + $rowTotalCost, 2);

            if ($pkg instanceof DetailProductionPackage) {
                $pkg->setResolvedPricing($unitPrice, $rowTotalCost);
                $pkg->append(['unit_price', 'total_cost']);
            }

            $pkgName = null;
            if (is_object($pkg) && method_exists($pkg, 'relationLoaded') && $pkg->relationLoaded('packageType') && $pkg->packageType) {
                $pkgName = $pkg->packageType->name;
            } elseif (is_object($pkg) && isset($pkg->packageType) && $pkg->packageType) {
                $pkgName = $pkg->packageType->name;
            } elseif (is_array($pkg) && !empty($pkg['package_type']['name'])) {
                $pkgName = (string) $pkg['package_type']['name'];
            }

            if ($pkgName === null || trim((string) $pkgName) === '') {
                if (!array_key_exists($pkgTypeId, $pkgNameCache)) {
                    $pt = PackageType::withTrashed()->find($pkgTypeId);
                    $pkgNameCache[$pkgTypeId] = $pt?->name ?: ("Package #{$pkgTypeId}");
                }
                $pkgName = $pkgNameCache[$pkgTypeId];
            }

            self::accumulateBreakdownComponent($componentsByKey, [
                'key' => 'pkg_' . $pkgTypeId,
                'name' => (string) $pkgName,
                'unit' => 'pcs',
                'qte' => round($consumedQty, 4),
                'unit_price' => round($unitPrice, 4),
                'total_cost' => $rowTotalCost,
                'is_custom' => true,
                'package_type_id' => $pkgTypeId,
            ]);
        }

        return [
            'mode' => 'manual',
            'nbr_box' => round($totalBoxes, 2),
            'consumed_quantity' => round($totalConsumed, 2),
            'total_cost' => round($totalCost, 2),
            'components' => array_values($componentsByKey),
        ];
    }

    /**
     * Build the authoritative packaging breakdown for a Production strictly from user-entered
     * `detail_production_packages` ('manual') or return an empty 'none' payload.
     *
     * @return array{mode: string, nbr_box: float, consumed_quantity: float, total_cost: float, components: array<int, array<string, mixed>>}
     */
    public static function buildProductionBreakdown(
        Production $production,
        $configsByPkg = null,
        $pkgUnitPrices = null,
        $priceRules = null
    ): array {
        if (self::hasManualPackages($production)) {
            $prodDate = self::normalizeDateString($production->date) ?? now()->format('Y-m-d');
            if ($production->exists) {
                $production->loadMissing('detailProductionPackages.packageType');
            }
            $packages = $production->relationLoaded('detailProductionPackages')
                ? $production->detailProductionPackages->filter(fn ($pkg) => $pkg->deleted_at === null)
                : collect();

            return self::buildBreakdownFromPackageRows($packages, $prodDate, null, $pkgUnitPrices, $priceRules);
        }

        return [
            'mode' => 'none',
            'nbr_box' => 0.0,
            'consumed_quantity' => 0.0,
            'total_cost' => 0.0,
            'components' => [],
        ];
    }

    /**
     * Attach precomputed secondary_packaging_mode & secondary_packaging_breakdown to one or many
     * Production models in a single batch (zero N+1 queries) without touching DB attributes.
     *
     * @param Production|iterable<int, Production> $productions
     */
    public static function attachBreakdownToProductions($productions): void
    {
        $items = $productions instanceof Production ? [$productions] : $productions;
        $prodList = [];
        $pkgTypeIds = [];
        $allPackagesLoaded = true;

        foreach ($items as $prod) {
            if ($prod instanceof Production) {
                $prodList[] = $prod;
                if ($prod->relationLoaded('detailProductionPackages')) {
                    foreach ($prod->detailProductionPackages as $pkg) {
                        if (!empty($pkg->package_type_id)) {
                            $pkgTypeIds[(int) $pkg->package_type_id] = true;
                        }
                    }
                } else {
                    $allPackagesLoaded = false;
                }
            }
        }

        if (empty($prodList)) {
            return;
        }

        $pkgUnitPrices = !$allPackagesLoaded
            ? self::loadPackagingUnitPricesMap()
            : (!empty($pkgTypeIds) ? self::loadPackagingUnitPricesMap(array_keys($pkgTypeIds)) : null);
        $priceRules = PackageTypePrice::getAllRulesCached();

        foreach ($prodList as $prod) {
            $breakdown = self::buildProductionBreakdown($prod, null, $pkgUnitPrices, $priceRules);
            $prod->setResolvedSecondaryPackaging($breakdown['mode'], $breakdown);
            $prod->append(['secondary_packaging_mode', 'secondary_packaging_breakdown']);
        }
    }

    /**
     * Enrich detail production data array.
     * Automatic per-detail secondary packaging is permanently disabled: always sets
     * secondary_packaging_cost = 0.0 and secondary_packaging_details = null.
     */
    public static function enrichDetail(
        array $detail,
        string $date,
        ?Collection $categories = null,
        ?Collection $configs = null,
        bool $isManualMode = false
    ): array {
        $detail['secondary_packaging_cost'] = 0.0;
        $detail['secondary_packaging_details'] = null;

        return $detail;
    }

    /**
     * Recalculate secondary packaging for a single Production strictly from user-entered
     * `detail_production_packages`. Always clears any non-zero `detail_productions.secondary_packaging_*`
     * columns to `0` / `null`.
     *
     * Supports both the new signature:
     *   recalculateProduction(Production $production, $configsByPkg = null, $pkgUnitPrices = null)
     * and the legacy BulkRecordUpdateService signature:
     *   recalculateProduction(Production $production, Collection<DetailProductionCategory> $categories, Collection<PackageSecondaryConfig> $configs)
     */
    public static function recalculateProduction(
        Production $production,
        $configsByPkg = null,
        $pkgUnitPrices = null,
        $priceRules = null
    ): float {
        if ($configsByPkg instanceof Collection && $configsByPkg->first() instanceof DetailProductionCategory) {
            $pkgUnitPrices = null;
        }

        $production->loadMissing([
            'detailProductionPackages.packageType',
            'detailProductions',
            'productionCategory',
        ]);
        $production->clearResolvedSecondaryPackaging();

        // Always clear any stale per-detail secondary packaging cost/details
        foreach ($production->detailProductions as $dp) {
            if ((float) ($dp->secondary_packaging_cost ?? 0) != 0.0 || $dp->secondary_packaging_details !== null) {
                $dp->update([
                    'secondary_packaging_cost' => 0,
                    'secondary_packaging_details' => null,
                ]);
            }
        }

        if (self::hasManualPackages($production)) {
            $breakdown = self::buildProductionBreakdown($production, null, $pkgUnitPrices, $priceRules);
            $totalSecondaryCost = round((float) ($breakdown['total_cost'] ?? 0), 2);
        } else {
            $totalSecondaryCost = 0.0;
        }

        if (abs((float) ($production->total_secondary_packaging_cost ?? 0) - $totalSecondaryCost) > 0.001) {
            $production->update(['total_secondary_packaging_cost' => $totalSecondaryCost]);
        }

        return $totalSecondaryCost;
    }

    /**
     * Recalculate all productions containing a detail_production in the given DetailProductionCategory.
     *
     * @return array{productions_count: int, details_count: int, total_secondary_packaging_cost: float}
     */
    public static function recalculateForDetailCategory(int $detailProductionCategoryId): array
    {
        $productionIds = Production::query()
            ->whereNull('deleted_at')
            ->whereHas('detailProductions', function ($q) use ($detailProductionCategoryId) {
                $q->where('detail_production_category_id', $detailProductionCategoryId);
            })
            ->pluck('id')
            ->all();

        return self::recalculateProductionIds($productionIds);
    }

    /**
     * Recalculate productions affected by a package type secondary configuration change
     * (covering BOTH detail_productions.package_type_id AND detail_production_packages.package_type_id).
     *
     * @return array{productions_count: int, details_count: int, total_secondary_packaging_cost: float}
     */
    public static function recalculateForPackageType(int $packageTypeId, ?string $dateStart = null, ?string $dateEnd = null): array
    {
        return self::recalculateForPackageTypesAndRanges([
            [
                'package_type_id' => $packageTypeId,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
            ],
        ]);
    }

    /**
     * Recalculate the deduplicated union of productions across multiple (package_type_id, date_start, date_end) scopes.
     *
     * @param  array<int, array{package_type_id: int, date_start?: ?string, date_end?: ?string}> $scopes
     * @return array{productions_count: int, details_count: int, total_secondary_packaging_cost: float}
     */
    public static function recalculateForPackageTypesAndRanges(array $scopes): array
    {
        $productionIds = [];

        foreach ($scopes as $scope) {
            if (!is_array($scope)) {
                continue;
            }
            $pkgId = isset($scope['package_type_id']) ? (int) $scope['package_type_id'] : 0;
            if ($pkgId <= 0) {
                continue;
            }

            $query = Production::query()
                ->whereNull('deleted_at')
                ->where(function ($outer) use ($pkgId) {
                    $outer->whereHas('detailProductions', fn ($dq) => $dq->where('package_type_id', $pkgId))
                        ->orWhereHas('detailProductionPackages', fn ($pq) => $pq->where('package_type_id', $pkgId));
                });

            if (!empty($scope['date_start'])) {
                $query->where('date', '>=', substr((string) $scope['date_start'], 0, 10));
            }
            if (!empty($scope['date_end'])) {
                $endYmd = substr((string) $scope['date_end'], 0, 10);
                $query->where('date', '<=', app(WarehouseValuationService::class)->dateUpperBound($endYmd));
            }

            foreach ($query->pluck('id') as $id) {
                $productionIds[(int) $id] = true;
            }
        }

        return self::recalculateProductionIds(array_keys($productionIds));
    }

    /**
     * Recalculate secondary packaging for a given date range or specific productions.
     *
     * @return array{productions_count: int, details_count: int, total_secondary_packaging_cost: float}
     */
    public static function recalculateForDateRange(?string $dateStart = null, ?string $dateEnd = null, ?int $packageTypeId = null, ?array $productionIds = null): array
    {
        if (!empty($productionIds)) {
            return self::recalculateProductionIds(array_values(array_unique(array_map('intval', $productionIds))));
        }

        $query = Production::query()->whereNull('deleted_at');

        if ($dateStart) {
            $query->where('date', '>=', substr($dateStart, 0, 10));
        }
        if ($dateEnd) {
            $endYmd = substr($dateEnd, 0, 10);
            $query->where('date', '<=', app(WarehouseValuationService::class)->dateUpperBound($endYmd));
        }
        if ($packageTypeId) {
            $query->where(function ($outer) use ($packageTypeId) {
                $outer->whereHas('detailProductions', fn ($dq) => $dq->where('package_type_id', $packageTypeId))
                    ->orWhereHas('detailProductionPackages', fn ($pq) => $pq->where('package_type_id', $packageTypeId));
            });
        } else {
            $query->where(function ($outer) {
                $outer->whereHas('detailProductions', fn ($dq) => $dq->whereNotNull('package_type_id'))
                    ->orWhereHas('detailProductionPackages');
            });
        }

        return self::recalculateProductionIds($query->pluck('id')->all());
    }

    /**
     * Implicit/automatic packaging deductions are permanently disabled.
     * Packaging stock is deducted ONLY from explicit user-entered `detail_production_packages`.
     *
     * @return array<int, float>
     */
    public static function getAutoPackagingDeductions(DetailProduction $dp, ?string $productionDate = null, $configsByPkg = null): array
    {
        return [];
    }

    /**
     * Deduct PackageType stock strictly from PackageType balances (NEVER orWhere('package_type_id', ...))
     * via StockLotLedgerService::recordExit.
     *
     * Warehouse search priority:
     * 1. $context['warehouse_id'] (if provided and valid packaging warehouse, or strict_warehouse = true).
     * 2. Other active merchandise packaging warehouses FIFO (unless strict_warehouse = true).
     * 3. Legacy compatibility fallback (only when allow_legacy_effect_fallback = true and still remaining):
     *    merchandise warehouses with allow_production_effect = true, STILL strictly stockable_type = PackageType!
     *
     * @param  array<string, mixed> $context
     * @return float Total quantity actually deducted
     */
    public static function deductPackagingBalances(
        int $packageTypeId,
        float $quantity,
        array $context,
        ?User $actor = null
    ): float {
        $remainingToDeduct = round($quantity, 2);
        if ($packageTypeId <= 0 || $remainingToDeduct <= 0.001) {
            return 0.0;
        }

        $preferredWarehouseId = !empty($context['warehouse_id']) ? (int) $context['warehouse_id'] : null;
        $strictWarehouse = (bool) ($context['strict_warehouse'] ?? false);
        $allowLegacyFallback = (bool) ($context['allow_legacy_effect_fallback'] ?? false);

        $ledger = app(StockLotLedgerService::class);
        $visitedBalanceIds = [];
        $totalDeducted = 0.0;

        $deductFromBalances = function (Collection $balances) use (
            &$remainingToDeduct,
            &$visitedBalanceIds,
            &$totalDeducted,
            $ledger,
            $context,
            $actor
        ): void {
            foreach ($balances as $packageBalance) {
                if ($remainingToDeduct <= 0.001) {
                    break;
                }
                if (isset($visitedBalanceIds[$packageBalance->id])) {
                    continue;
                }
                $visitedBalanceIds[$packageBalance->id] = true;

                // Absolute safety guard: NEVER touch FishType / GuanoType lots
                if (WarehouseBalance::normalizeStockableType((string) $packageBalance->stockable_type) !== 'PackageType') {
                    continue;
                }

                $alreadyOut = (float) $packageBalance->operations()->whereNull('deleted_at')->sum('package_count');
                $avail = max(0.0, round((float) ($packageBalance->package_count ?? 0) - $alreadyOut, 2));
                if ($avail <= 0.001) {
                    continue;
                }

                $deductCount = round(min($remainingToDeduct, $avail), 2);
                $unitPrice = (float) ($packageBalance->unit_price ?? 0);

                $ledger->recordExit([
                    'warehouse_balance_id' => $packageBalance->id,
                    'weight' => 0,
                    'package_count' => $deductCount,
                    'unit_price' => $unitPrice,
                    'total_price' => round($unitPrice * $deductCount, 2),
                    'movement_type' => (string) ($context['movement_type'] ?? StockLotMovement::TYPE_PRODUCTION_CONSUMPTION),
                    'movement_date' => $context['movement_date'] ?? now()->format('Y-m-d'),
                    'reference_code' => $context['reference_code'] ?? null,
                    'source_type' => (string) ($context['source_type'] ?? 'DetailProduction'),
                    'source_id' => isset($context['source_id']) ? (int) $context['source_id'] : null,
                    'client_name' => $context['client_name'] ?? null,
                ], $actor);

                $remainingToDeduct = round($remainingToDeduct - $deductCount, 2);
                $totalDeducted = round($totalDeducted + $deductCount, 2);
            }
        };

        $basePackageBalanceQuery = function () use ($packageTypeId) {
            return WarehouseBalance::query()
                ->whereNull('deleted_at')
                ->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                ->where('stockable_id', $packageTypeId)
                ->where('warehouse_operation', 'stock_in')
                ->where('is_finished', false)
                ->orderBy('date', 'asc')
                ->orderBy('id', 'asc');
        };

        // Priority 1: preferred packaging warehouse
        if ($preferredWarehouseId !== null) {
            $deductFromBalances(
                $basePackageBalanceQuery()
                    ->where('warehouse_id', $preferredWarehouseId)
                    ->whereHas('warehouse', fn ($w) => $w->merchandise())
                    ->get()
            );
        }

        if ($strictWarehouse || $remainingToDeduct <= 0.001) {
            return $totalDeducted;
        }

        // Priority 2: any other active merchandise packaging warehouse FIFO
        $packagingQuery = $basePackageBalanceQuery()
            ->whereHas('warehouse', fn ($w) => self::applyPackagingWarehouseScope($w));
        if ($preferredWarehouseId !== null) {
            $packagingQuery->where('warehouse_id', '!=', $preferredWarehouseId);
        }
        $deductFromBalances($packagingQuery->get());

        if (!$allowLegacyFallback || $remainingToDeduct <= 0.001) {
            return $totalDeducted;
        }

        // Priority 3 (legacy compatibility): PackageType balances in merchandise warehouses with allow_production_effect = true
        $deductFromBalances(
            $basePackageBalanceQuery()
                ->whereHas('warehouse', fn ($w) => $w->merchandise()->whereNull('deleted_at')->where('allow_production_effect', true))
                ->get()
        );

        return $totalDeducted;
    }

    /**
     * Recalculate a deduplicated list of Production IDs inside one transaction and broadcast refresh.
     *
     * @param  array<int> $productionIds
     * @return array{productions_count: int, details_count: int, total_secondary_packaging_cost: float}
     */
    private static function recalculateProductionIds(array $productionIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $productionIds), fn ($id) => $id > 0)));
        if (empty($cleanIds)) {
            return [
                'productions_count' => 0,
                'details_count' => 0,
                'total_secondary_packaging_cost' => 0.0,
            ];
        }

        $productions = Production::with([
            'detailProductions',
            'detailProductionPackages.packageType',
            'productionCategory',
        ])->whereIn('id', $cleanIds)->get();

        $pkgTypeIds = [];
        foreach ($productions as $prod) {
            foreach ($prod->detailProductionPackages as $pkg) {
                if (!empty($pkg->package_type_id)) {
                    $pkgTypeIds[(int) $pkg->package_type_id] = true;
                }
            }
        }
        $pkgUnitPrices = !empty($pkgTypeIds)
            ? self::loadPackagingUnitPricesMap(array_keys($pkgTypeIds))
            : [];
        $priceRules = PackageTypePrice::getAllRulesCached();

        $productionsCount = 0;
        $detailsCount = 0;
        $totalPackagingCost = 0.0;

        static::withoutObserverBroadcast(['Production', 'DetailProduction'], function () use (
            $productions,
            $pkgUnitPrices,
            $priceRules,
            &$productionsCount,
            &$detailsCount,
            &$totalPackagingCost
        ): void {
            DB::transaction(function () use (
                $productions,
                $pkgUnitPrices,
                $priceRules,
                &$productionsCount,
                &$detailsCount,
                &$totalPackagingCost
            ): void {
                foreach ($productions as $production) {
                    $cost = self::recalculateProduction($production, null, $pkgUnitPrices, $priceRules);
                    $totalPackagingCost = round($totalPackagingCost + $cost, 2);
                    $productionsCount++;
                    $detailsCount += $production->detailProductions->count();
                }
            });
        });

        if ($productionsCount > 0) {
            (new static())->broadcastChange('Production', 'refresh', 0, []);
        }

        return [
            'productions_count' => $productionsCount,
            'details_count' => $detailsCount,
            'total_secondary_packaging_cost' => round($totalPackagingCost, 2),
        ];
    }

    /**
     * Resolve packaging unit price with configured PackageTypePrice priority:
     * - Priority 1: Active PackageTypePrice (production_unit_price) for ($packageTypeId, $productionDate).
     * - Priority 2 (fallback): Preloaded map or latest positive WarehouseBalance lot price.
     *
     * @param  array<int|string, float>|Collection|null  $pkgUnitPrices
     * @param  Collection|null                           $priceRules
     */
    public static function resolvePackagingUnitPrice(
        int $packageTypeId,
        ?int $warehouseId = null,
        $pkgUnitPrices = null,
        ?string $productionDate = null,
        $priceRules = null
    ): float {
        if ($packageTypeId <= 0) {
            return 0.0;
        }

        $normalizedDate = self::normalizeDateString($productionDate);
        $rulesCollection = $priceRules instanceof Collection ? $priceRules : null;

        $configuredPrice = PackagePriceService::resolvePrice(
            $packageTypeId,
            $normalizedDate,
            'production_unit_price',
            $rulesCollection
        );
        if ($configuredPrice !== null) {
            return max(0.0, (float) $configuredPrice);
        }

        return self::resolveLotFallbackUnitPrice($packageTypeId, $warehouseId, $pkgUnitPrices);
    }

    /**
     * Resolve packaging unit price along with its provenance source and matched rule ID.
     *
     * @param  array<int|string, float>|Collection|null  $pkgUnitPrices
     * @param  Collection|null                           $priceRules
     * @return array{unit_price: float, source: string, price_rule_id: ?int}
     */
    public static function resolvePackagingUnitPriceInfo(
        int $packageTypeId,
        ?int $warehouseId = null,
        $pkgUnitPrices = null,
        ?string $productionDate = null,
        $priceRules = null
    ): array {
        if ($packageTypeId <= 0) {
            return [
                'unit_price' => 0.0,
                'source' => 'none',
                'price_rule_id' => null,
            ];
        }

        $normalizedDate = self::normalizeDateString($productionDate);
        $rules = $priceRules instanceof Collection
            ? $priceRules
            : PackageTypePrice::getAllRulesCached();

        $rule = PackageTypePrice::resolveRuleFromCollection(
            $rules,
            $packageTypeId,
            $normalizedDate,
            'production_unit_price'
        );

        if ($rule !== null && $rule->production_unit_price !== null) {
            return [
                'unit_price' => max(0.0, (float) $rule->production_unit_price),
                'source' => 'configured',
                'price_rule_id' => (int) $rule->id,
            ];
        }

        $fallbackPrice = self::resolveLotFallbackUnitPrice($packageTypeId, $warehouseId, $pkgUnitPrices);
        if ($fallbackPrice > 0) {
            return [
                'unit_price' => $fallbackPrice,
                'source' => 'lot_fallback',
                'price_rule_id' => null,
            ];
        }

        return [
            'unit_price' => 0.0,
            'source' => 'none',
            'price_rule_id' => null,
        ];
    }

    /**
     * Fallback packaging unit price resolution from preloaded map or latest positive WarehouseBalance.
     *
     * @param  array<int|string, float>|Collection|null  $pkgUnitPrices
     */
    private static function resolveLotFallbackUnitPrice(int $packageTypeId, ?int $warehouseId = null, $pkgUnitPrices = null): float
    {
        if (is_array($pkgUnitPrices) || $pkgUnitPrices instanceof Collection) {
            $arr = $pkgUnitPrices instanceof Collection ? $pkgUnitPrices->all() : $pkgUnitPrices;
            if ($warehouseId !== null && array_key_exists("{$packageTypeId}:{$warehouseId}", $arr)) {
                return max(0.0, (float) $arr["{$packageTypeId}:{$warehouseId}"]);
            }
            if (array_key_exists($packageTypeId, $arr)) {
                return max(0.0, (float) $arr[$packageTypeId]);
            }
            return 0.0;
        }

        // On-demand DB lookup: prefer $warehouseId first, then any packaging warehouse, then any merchandise warehouse
        if ($warehouseId !== null) {
            $whBalances = WarehouseBalance::query()
                ->whereNull('deleted_at')
                ->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                ->where('stockable_id', $packageTypeId)
                ->where('warehouse_id', $warehouseId)
                ->where('warehouse_operation', 'stock_in')
                ->whereHas('warehouse', fn ($w) => $w->merchandise())
                ->orderBy('date', 'desc')
                ->orderBy('id', 'desc')
                ->get(['unit_price', 'total_price', 'package_count']);

            foreach ($whBalances as $bal) {
                $price = self::extractBalanceUnitPrice($bal);
                if ($price > 0) {
                    return $price;
                }
            }
        }

        $pkgWhBalances = WarehouseBalance::query()
            ->whereNull('deleted_at')
            ->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
            ->where('stockable_id', $packageTypeId)
            ->where('warehouse_operation', 'stock_in')
            ->whereHas('warehouse', fn ($w) => self::applyPackagingWarehouseScope($w))
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get(['unit_price', 'total_price', 'package_count']);

        foreach ($pkgWhBalances as $bal) {
            $price = self::extractBalanceUnitPrice($bal);
            if ($price > 0) {
                return $price;
            }
        }

        $anyMerchBalances = WarehouseBalance::query()
            ->whereNull('deleted_at')
            ->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
            ->where('stockable_id', $packageTypeId)
            ->where('warehouse_operation', 'stock_in')
            ->whereHas('warehouse', fn ($w) => $w->merchandise())
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get(['unit_price', 'total_price', 'package_count']);

        foreach ($anyMerchBalances as $bal) {
            $price = self::extractBalanceUnitPrice($bal);
            if ($price > 0) {
                return $price;
            }
        }

        return 0.0;
    }

    private static function extractBalanceUnitPrice(object $balance): float
    {
        $unitPrice = (float) ($balance->unit_price ?? 0);
        if ($unitPrice > 0) {
            return round($unitPrice, 4);
        }

        $pkgCount = (float) ($balance->package_count ?? 0);
        $totalPrice = (float) ($balance->total_price ?? 0);
        if ($pkgCount > 0 && $totalPrice > 0) {
            return round($totalPrice / $pkgCount, 4);
        }

        return 0.0;
    }

    /**
     * Extract candidate PackageSecondaryConfig items from either a grouped or flat collection/array.
     *
     * @return iterable<int, mixed>
     */
    private static function extractConfigCandidates($configsByPkg, int $packageTypeId): iterable
    {
        if ($configsByPkg instanceof Collection) {
            if ($configsByPkg->isEmpty()) {
                return [];
            }
            $first = $configsByPkg->first();
            if ($first instanceof Collection || is_array($first)) {
                return $configsByPkg->get($packageTypeId, []);
            }
            return $configsByPkg;
        }

        if (is_array($configsByPkg)) {
            if (empty($configsByPkg)) {
                return [];
            }
            if (array_key_exists($packageTypeId, $configsByPkg) && !($configsByPkg[$packageTypeId] instanceof PackageSecondaryConfig)) {
                return $configsByPkg[$packageTypeId];
            }
            $first = reset($configsByPkg);
            if ($first instanceof Collection || is_array($first)) {
                return [];
            }
            return $configsByPkg;
        }

        return [];
    }

    /**
     * Aggregate a component entry into $componentsByKey preserving weighted unit_price.
     *
     * @param array<string, array<string, mixed>> $componentsByKey
     * @param array<string, mixed> $entry
     */
    private static function accumulateBreakdownComponent(array &$componentsByKey, array $entry): void
    {
        $key = (string) $entry['key'];
        if (!isset($componentsByKey[$key])) {
            $componentsByKey[$key] = $entry;
            return;
        }

        $newQte = round((float) $componentsByKey[$key]['qte'] + (float) $entry['qte'], 4);
        $newTotalCost = round((float) $componentsByKey[$key]['total_cost'] + (float) $entry['total_cost'], 2);
        $componentsByKey[$key]['qte'] = $newQte;
        $componentsByKey[$key]['total_cost'] = $newTotalCost;
        $componentsByKey[$key]['unit_price'] = $newQte > 0
            ? round($newTotalCost / $newQte, 4)
            : (float) $componentsByKey[$key]['unit_price'];

        if (empty($componentsByKey[$key]['package_type_id']) && !empty($entry['package_type_id'])) {
            $componentsByKey[$key]['package_type_id'] = (int) $entry['package_type_id'];
        }
    }

    private static function normalizeDateString($date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }
        $str = substr((string) $date, 0, 10);
        return $str !== '' ? $str : null;
    }
}
