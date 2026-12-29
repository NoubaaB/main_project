<?php

namespace App\Support;

use App\Models\Warehouse;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class DetailStockRegimeValidator
{
    public const REGIME_COMPANY = 'company';
    public const REGIME_THIRD_PARTY = 'third_party';
    public const REGIME_PACKAGING = 'packaging';

    /** @var array<int, string> */
    public const ALLOWED_REGIMES = [
        self::REGIME_COMPANY,
        self::REGIME_THIRD_PARTY,
        self::REGIME_PACKAGING,
    ];

    /**
     * Determine whether a warehouse belongs to the packaging / carton stock regime.
     *
     * @param  object|array<string, mixed> $warehouse
     */
    public static function isPackagingWarehouse(object|array $warehouse): bool
    {
        $rawStockType = is_array($warehouse)
            ? ($warehouse['stock_type'] ?? null)
            : ($warehouse->stock_type ?? null);

        if (Warehouse::normalizeStockType($rawStockType !== null ? (string) $rawStockType : null) === Warehouse::STOCK_TYPE_SPARE_PARTS) {
            return false;
        }

        $isCartonSource = is_array($warehouse)
            ? (bool) ($warehouse['is_carton_source'] ?? false)
            : (bool) ($warehouse->is_carton_source ?? false);

        $warehouseType = is_array($warehouse)
            ? (string) ($warehouse['warehouse_type'] ?? '')
            : (string) ($warehouse->warehouse_type ?? '');

        return $isCartonSource || strcasecmp(trim($warehouseType), 'PackageType') === 0;
    }

    /**
     * Resolve a warehouse's mutually exclusive stock regime:
     * 1. 'spare_parts' when stock_type normalizes to spare_parts
     * 2. 'packaging'   when is_carton_source is true or warehouse_type is PackageType
     * 3. 'third_party' when stock_type normalizes to third_party
     * 4. 'company'     otherwise
     *
     * @param  object|array<string, mixed> $warehouse
     */
    public static function resolveWarehouseRegime(object|array $warehouse): string
    {
        $rawStockType = is_array($warehouse)
            ? ($warehouse['stock_type'] ?? null)
            : ($warehouse->stock_type ?? null);

        $normalizedStockType = Warehouse::normalizeStockType($rawStockType !== null ? (string) $rawStockType : null);

        if ($normalizedStockType === Warehouse::STOCK_TYPE_SPARE_PARTS) {
            return Warehouse::STOCK_TYPE_SPARE_PARTS;
        }

        if (self::isPackagingWarehouse($warehouse)) {
            return self::REGIME_PACKAGING;
        }

        if ($normalizedStockType === Warehouse::STOCK_TYPE_THIRD_PARTY) {
            return self::REGIME_THIRD_PARTY;
        }

        return self::REGIME_COMPANY;
    }

    /**
     * Normalize allowed_stock_regimes for storage or comparison.
     * Returns null when allowWarehouse is false or no valid regimes remain (meaning all merchandise regimes allowed).
     *
     * @param  array<int|string, mixed>|null $regimes
     * @return array<int, string>|null
     */
    public static function normalizeAllowedRegimes(?array $regimes, bool $allowWarehouse = true): ?array
    {
        if (!$allowWarehouse || empty($regimes)) {
            return null;
        }

        $normalized = [];
        foreach ($regimes as $regime) {
            if (!is_string($regime) && !is_numeric($regime)) {
                continue;
            }
            $value = strtolower(trim((string) $regime));
            if (in_array($value, self::ALLOWED_REGIMES, true)) {
                $normalized[] = $value;
            }
        }

        $normalized = array_values(array_unique($normalized));

        return !empty($normalized) ? $normalized : null;
    }

    /**
     * Build a lookup map of grandfathered (category_id, warehouse_id) pairs from existing detail rows.
     *
     * @param  iterable<int, mixed> $existingDetails
     * @return array<string, true>
     */
    public static function buildGrandfatheredPairs(iterable $existingDetails, string $categoryFk): array
    {
        $pairs = [];

        foreach ($existingDetails as $detail) {
            $catId = is_array($detail) ? ($detail[$categoryFk] ?? null) : ($detail->{$categoryFk} ?? null);
            $whId = is_array($detail) ? ($detail['warehouse_id'] ?? null) : ($detail->warehouse_id ?? null);

            if ($catId !== null && $catId !== '' && $whId !== null && $whId !== '') {
                $catInt = (int) $catId;
                $whInt = (int) $whId;
                if ($catInt > 0 && $whInt > 0) {
                    $pairs["{$catInt}:{$whInt}"] = true;
                }
            }
        }

        return $pairs;
    }

    /**
     * Validate that every detail row with a warehouse_id resolves to one of the detail category's
     * allowed_stock_regimes (when non-empty), exempting historical grandfathered pairs.
     *
     * @param  array<int|string, array<string, mixed>> $details
     * @param  class-string<Model>                     $categoryModelClass
     * @param  string                                  $categoryFk
     * @param  array<mixed>                            $grandfatheredPairs
     * @param  string                                  $fieldPrefix
     *
     * @throws ValidationException
     */
    public static function validateDetails(
        array $details,
        string $categoryModelClass,
        string $categoryFk,
        array $grandfatheredPairs = [],
        string $fieldPrefix = 'details'
    ): void {
        if (empty($details)) {
            return;
        }

        $categoryIds = [];
        $warehouseIds = [];

        foreach ($details as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $catId = isset($detail[$categoryFk]) && is_numeric($detail[$categoryFk]) ? (int) $detail[$categoryFk] : 0;
            $whId = isset($detail['warehouse_id']) && is_numeric($detail['warehouse_id']) ? (int) $detail['warehouse_id'] : 0;
            if ($catId > 0 && $whId > 0) {
                $categoryIds[$catId] = true;
                $warehouseIds[$whId] = true;
            }
        }

        if (empty($warehouseIds)) {
            return;
        }

        $categories = $categoryModelClass::query()
            ->whereIn('id', array_keys($categoryIds))
            ->get(['id', 'name_fr', 'name_en', 'name_es', 'allowed_stock_regimes'])
            ->keyBy('id');

        $warehouses = Warehouse::withTrashed()
            ->whereIn('id', array_keys($warehouseIds))
            ->get(['id', 'name', 'stock_type', 'warehouse_type', 'is_carton_source'])
            ->keyBy('id');

        $grandfathered = self::normalizeGrandfatheredLookup($grandfatheredPairs);
        $errors = [];

        foreach ($details as $idx => $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $catId = isset($detail[$categoryFk]) && is_numeric($detail[$categoryFk]) ? (int) $detail[$categoryFk] : 0;
            $whId = isset($detail['warehouse_id']) && is_numeric($detail['warehouse_id']) ? (int) $detail['warehouse_id'] : 0;
            if ($catId <= 0 || $whId <= 0) {
                continue;
            }

            $category = $categories->get($catId);
            if (!$category) {
                continue;
            }

            $normalizedAllowed = self::normalizeAllowedRegimes(
                is_array($category->allowed_stock_regimes) ? $category->allowed_stock_regimes : null,
                true
            );
            if ($normalizedAllowed === null) {
                continue;
            }

            if (isset($grandfathered["{$catId}:{$whId}"])) {
                continue;
            }

            $allowedSet = array_flip($normalizedAllowed);
            $warehouse = $warehouses->get($whId);
            $whRegime = $warehouse ? self::resolveWarehouseRegime($warehouse) : null;

            if ($whRegime === null || !isset($allowedSet[$whRegime])) {
                $whName = $warehouse?->name ?? "#{$whId}";
                $catName = $category->name_en ?: ($category->name_fr ?: ($category->name_es ?: "#{$catId}"));
                $errorKey = $fieldPrefix !== '' ? "{$fieldPrefix}.{$idx}.warehouse_id" : 'warehouse_id';
                $errors[$errorKey][] = __(
                    'Warehouse ":warehouse" (regime: :regime) is not allowed for detail category ":category" (allowed regimes: :allowed).',
                    [
                        'warehouse' => $whName,
                        'regime' => $whRegime ?? 'unknown',
                        'category' => $catName,
                        'allowed' => implode(', ', $normalizedAllowed),
                    ]
                );
            }
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Validate a single (detail_category_id, warehouse_id) combination for bulk add/update flows.
     *
     * @param  int|string|null     $categoryId
     * @param  int|string|null     $warehouseId
     * @param  class-string<Model> $categoryModelClass
     * @param  array<mixed>        $grandfatheredPairs
     * @param  string              $field
     *
     * @throws ValidationException
     */
    public static function validateSingle(
        int|string|null $categoryId,
        int|string|null $warehouseId,
        string $categoryModelClass,
        array $grandfatheredPairs = [],
        string $field = 'warehouse_id'
    ): void {
        $catInt = ($categoryId !== null && $categoryId !== '' && is_numeric($categoryId)) ? (int) $categoryId : 0;
        $whInt = ($warehouseId !== null && $warehouseId !== '' && is_numeric($warehouseId)) ? (int) $warehouseId : 0;
        if ($catInt <= 0 || $whInt <= 0) {
            return;
        }

        try {
            self::validateDetails(
                [['detail_category_id' => $catInt, 'warehouse_id' => $whInt]],
                $categoryModelClass,
                'detail_category_id',
                $grandfatheredPairs,
                'details'
            );
        } catch (ValidationException $e) {
            $messages = $e->errors()['details.0.warehouse_id'] ?? [
                __('The selected warehouse does not belong to an allowed stock regime.'),
            ];
            throw ValidationException::withMessages([
                $field => $messages,
            ]);
        }
    }

    /**
     * Validation closure ensuring an optional warehouse_id on DetailProductionPackage
     * targets an active packaging-scope warehouse (not spare parts, and either PackageType or is_carton_source).
     */
    public static function packagingWarehouseRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (!is_numeric($value) || (int) $value <= 0) {
                $fail(__('The selected packaging warehouse (:attribute) is invalid.', ['attribute' => $attribute]));
                return;
            }

            $warehouse = Warehouse::whereNull('deleted_at')->find((int) $value);
            if (!$warehouse) {
                $fail(__('The selected packaging warehouse (:attribute) does not exist or has been archived.', ['attribute' => $attribute]));
                return;
            }

            if (!$warehouse->isMerchandiseStock()) {
                $fail(__(
                    'Warehouse ":name" is a Spare Parts warehouse and cannot be used for packaging consumption.',
                    ['name' => $warehouse->name]
                ));
                return;
            }

            if (!self::isPackagingWarehouse($warehouse)) {
                $fail(__(
                    'Warehouse ":name" is not configured as a packaging/carton warehouse.',
                    ['name' => $warehouse->name]
                ));
            }
        };
    }

    /**
     * Normalize incoming grandfatheredPairs into ["catId:whId" => true].
     *
     * @param  array<mixed> $grandfatheredPairs
     * @return array<string, true>
     */
    private static function normalizeGrandfatheredLookup(array $grandfatheredPairs): array
    {
        $lookup = [];

        foreach ($grandfatheredPairs as $key => $val) {
            if (is_string($key) && str_contains($key, ':') && $val) {
                $lookup[$key] = true;
            } elseif (is_string($val) && str_contains($val, ':')) {
                $lookup[$val] = true;
            } elseif (is_array($val) && count($val) >= 2) {
                $catId = (int) ($val[0] ?? $val['category_id'] ?? 0);
                $whId = (int) ($val[1] ?? $val['warehouse_id'] ?? 0);
                if ($catId > 0 && $whId > 0) {
                    $lookup["{$catId}:{$whId}"] = true;
                }
            }
        }

        return $lookup;
    }
}
