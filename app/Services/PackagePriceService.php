<?php

namespace App\Services;

use App\Models\Charge;
use App\Models\FishTypePrice;
use App\Models\GuanoTypePrice;
use App\Models\PackageType;
use App\Models\PackageTypePrice;
use App\Models\Shipping;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PackagePriceService
{
    /**
     * Determine whether a detail row represents a PackageType article.
     */
    public static function isPackageTypeDetail(?string $stockableType, $stockableId): bool
    {
        return str_contains((string) $stockableType, 'PackageType') && (int) $stockableId > 0;
    }
    public static function resolveRule(
        int $packageTypeId,
        ?string $dateYmd,
        string $field,
        ?Collection $rules = null
    ): ?PackageTypePrice {
        $ruleSet = $rules ?? PackageTypePrice::getAllRulesCached();

        return PackageTypePrice::resolveRuleFromCollection($ruleSet, $packageTypeId, $dateYmd, $field);
    }

    public static function resolvePrice(
        int $packageTypeId,
        ?string $dateYmd,
        string $field,
        ?Collection $rules = null
    ): ?float {
        $rule = self::resolveRule($packageTypeId, $dateYmd, $field, $rules);
        if ($rule === null || $rule->{$field} === null) {
            return null;
        }

        return (float) $rule->{$field};
    }

    /**
     * Resolve all three price roles (purchase, selling, production) for a package type and date.
     *
     * @return array{
     *     purchase_unit_price: ?float,
     *     selling_unit_price: ?float,
     *     production_unit_price: ?float,
     *     purchase_rule_id: ?int,
     *     selling_rule_id: ?int,
     *     production_rule_id: ?int,
     *     purchase_is_readonly: bool,
     *     selling_is_readonly: bool,
     *     production_is_readonly: bool
     * }
     */
    public static function resolveAllForPackageAndDate(
        int $packageTypeId,
        ?string $dateYmd = null,
        ?Collection $rules = null
    ): array {
        $ruleSet = $rules ?? PackageTypePrice::getAllRulesCached();

        $purchaseRule = PackageTypePrice::resolveRuleFromCollection(
            $ruleSet,
            $packageTypeId,
            $dateYmd,
            'purchase_unit_price'
        );
        $sellingRule = PackageTypePrice::resolveRuleFromCollection(
            $ruleSet,
            $packageTypeId,
            $dateYmd,
            'selling_unit_price'
        );
        $productionRule = PackageTypePrice::resolveRuleFromCollection(
            $ruleSet,
            $packageTypeId,
            $dateYmd,
            'production_unit_price'
        );

        return [
            'purchase_unit_price' => $purchaseRule?->purchase_unit_price !== null
                ? (float) $purchaseRule->purchase_unit_price
                : null,
            'selling_unit_price' => $sellingRule?->selling_unit_price !== null
                ? (float) $sellingRule->selling_unit_price
                : null,
            'production_unit_price' => $productionRule?->production_unit_price !== null
                ? (float) $productionRule->production_unit_price
                : null,
            'purchase_rule_id' => $purchaseRule ? (int) $purchaseRule->id : null,
            'selling_rule_id' => $sellingRule ? (int) $sellingRule->id : null,
            'production_rule_id' => $productionRule ? (int) $productionRule->id : null,
            'purchase_is_readonly' => $purchaseRule ? (bool) $purchaseRule->is_readonly : false,
            'selling_is_readonly' => $sellingRule ? (bool) $sellingRule->is_readonly : false,
            'production_is_readonly' => $productionRule ? (bool) $productionRule->is_readonly : false,
        ];
    }

    /**
     * Evaluate a single detail line against configured PackageTypePrice parameters.
     * Strictly applies only to PackageType article lines (`stockable_type` contains 'PackageType' and `stockable_id > 0`).
     *
     * @return array{
     *     expected_unit_price: ?float,
     *     price_mismatch: bool,
     *     price_difference: ?float,
     *     price_mismatch_direction: ?string,
     *     price_rule_id: ?int,
     *     price_rule_source: ?string,
     *     price_rule_is_readonly: bool
     * }
     */
    public static function evaluateDetailPrice(
        ?string $stockableType,
        ?int $stockableId,
        $actualUnitPrice,
        ?string $recordDate,
        string $field,
        ?Collection $rules = null
    ): array {
        $empty = [
            'expected_unit_price' => null,
            'price_mismatch' => false,
            'price_difference' => null,
            'price_mismatch_direction' => null,
            'price_rule_id' => null,
            'price_rule_source' => null,
            'price_rule_is_readonly' => false,
        ];

        if (!self::isPackageTypeDetail($stockableType, $stockableId)) {
            return $empty;
        }

        $rule = self::resolveRule((int) $stockableId, $recordDate, $field, $rules);
        if ($rule === null || $rule->{$field} === null) {
            return $empty;
        }

        $expected = (float) $rule->{$field};
        $actual = ($actualUnitPrice !== null && $actualUnitPrice !== '' && is_numeric($actualUnitPrice))
            ? (float) $actualUnitPrice
            : null;

        $isMismatch = $actual !== null && abs(round($actual, 2) - round($expected, 2)) > 0.009;
        $diff = null;
        $direction = null;

        if ($isMismatch) {
            $diff = round($actual - $expected, 2);
            if ($diff == 0.0) {
                $diff = round(round($actual, 2) - round($expected, 2), 2);
            }
            $direction = $diff > 0 ? 'higher' : 'lower';
        }

        return [
            'expected_unit_price' => $expected,
            'price_mismatch' => $isMismatch,
            'price_difference' => $diff,
            'price_mismatch_direction' => $direction,
            'price_rule_id' => (int) $rule->id,
            'price_rule_source' => 'package',
            'price_rule_is_readonly' => (bool) $rule->is_readonly,
        ];
    }

    /**
     * Batch-hydrate dynamic unit price mismatch indicators (PackageType purchase + FishType charge + GuanoType charge)
     * on one or many Charge models and their DetailCharge children in a single pass (zero N+1 queries).
     *
     * @param Charge|Paginator|Collection|iterable<int, Charge>|null $charges
     */
    public static function attachChargeMismatches(
        $charges,
        ?Collection $pkgRules = null,
        ?Collection $fishRules = null,
        ?Collection $guanoRules = null
    ): void {
        $items = self::normalizeModelList($charges, Charge::class);
        if (empty($items)) {
            return;
        }

        $missingDetails = array_values(array_filter(
            $items,
            static fn (Charge $charge): bool => $charge->exists && !$charge->relationLoaded('detailCharges')
        ));
        if (!empty($missingDetails)) {
            EloquentCollection::make($missingDetails)->loadMissing('detailCharges');
        }

        $pkgRuleSet = $pkgRules ?? PackageTypePrice::getAllRulesCached();
        $fishRuleSet = $fishRules ?? FishTypePrice::getAllRulesCached();
        $guanoRuleSet = $guanoRules ?? GuanoTypePrice::getAllRulesCached();

        foreach ($items as $charge) {
            $recordDate = self::normalizeDate($charge->date);
            $categoryId = $charge->charge_category_id !== null ? (int) $charge->charge_category_id : null;
            $details = $charge->relationLoaded('detailCharges') ? $charge->detailCharges : collect();
            $pkgMismatchCount = 0;
            $fishMismatchCount = 0;
            $guanoMismatchCount = 0;

            foreach ($details as $detail) {
                if ($detail->deleted_at !== null) {
                    continue;
                }

                $stockableType = $detail->stockable_type !== null ? (string) $detail->stockable_type : null;
                $stockableId = $detail->stockable_id !== null ? (int) $detail->stockable_id : null;

                if (self::isPackageTypeDetail($stockableType, $stockableId)) {
                    $check = self::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        $recordDate,
                        'purchase_unit_price',
                        $pkgRuleSet
                    );

                    if ($check['price_mismatch']) {
                        $pkgMismatchCount++;
                    }
                } elseif (FishPriceService::isFishTypeDetail($stockableType, $stockableId)) {
                    $check = FishPriceService::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        'charge',
                        $categoryId,
                        $recordDate,
                        $fishRuleSet
                    );

                    if ($check['price_mismatch']) {
                        $fishMismatchCount++;
                    }
                } elseif (GuanoPriceService::isGuanoTypeDetail($stockableType, $stockableId)) {
                    $check = GuanoPriceService::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        'charge',
                        $categoryId,
                        $recordDate,
                        $guanoRuleSet
                    );

                    if ($check['price_mismatch']) {
                        $guanoMismatchCount++;
                    }
                } else {
                    $check = FishPriceService::emptyCheck();
                }

                self::applyDetailPriceCheck($detail, $check);
            }

            $totalCount = $pkgMismatchCount + $fishMismatchCount + $guanoMismatchCount;
            self::applyParentMismatchSummary(
                $charge,
                $totalCount > 0,
                $totalCount,
                $pkgMismatchCount,
                $fishMismatchCount,
                $guanoMismatchCount
            );
        }
    }

    /**
     * Batch-hydrate dynamic unit price mismatch indicators (PackageType selling + FishType shipping + GuanoType shipping)
     * on one or many Shipping models and their DetailShipping children in a single pass (zero N+1 queries).
     *
     * @param Shipping|Paginator|Collection|iterable<int, Shipping>|null $shippings
     */
    public static function attachShippingMismatches(
        $shippings,
        ?Collection $pkgRules = null,
        ?Collection $fishRules = null,
        ?Collection $guanoRules = null
    ): void {
        $items = self::normalizeModelList($shippings, Shipping::class);
        if (empty($items)) {
            return;
        }

        $missingDetails = array_values(array_filter(
            $items,
            static fn (Shipping $shipping): bool => $shipping->exists && !$shipping->relationLoaded('detailShippings')
        ));
        if (!empty($missingDetails)) {
            EloquentCollection::make($missingDetails)->loadMissing('detailShippings');
        }

        $pkgRuleSet = $pkgRules ?? PackageTypePrice::getAllRulesCached();
        $fishRuleSet = $fishRules ?? FishTypePrice::getAllRulesCached();
        $guanoRuleSet = $guanoRules ?? GuanoTypePrice::getAllRulesCached();

        foreach ($items as $shipping) {
            $recordDate = self::normalizeDate($shipping->date);
            $categoryId = $shipping->shipping_category_id !== null ? (int) $shipping->shipping_category_id : null;
            $details = $shipping->relationLoaded('detailShippings') ? $shipping->detailShippings : collect();
            $pkgMismatchCount = 0;
            $fishMismatchCount = 0;
            $guanoMismatchCount = 0;

            foreach ($details as $detail) {
                if ($detail->deleted_at !== null) {
                    continue;
                }

                $stockableType = $detail->stockable_type !== null ? (string) $detail->stockable_type : null;
                $stockableId = $detail->stockable_id !== null ? (int) $detail->stockable_id : null;

                if (self::isPackageTypeDetail($stockableType, $stockableId)) {
                    $check = self::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        $recordDate,
                        'selling_unit_price',
                        $pkgRuleSet
                    );

                    if ($check['price_mismatch']) {
                        $pkgMismatchCount++;
                    }
                } elseif (FishPriceService::isFishTypeDetail($stockableType, $stockableId)) {
                    $check = FishPriceService::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        'shipping',
                        $categoryId,
                        $recordDate,
                        $fishRuleSet
                    );

                    if ($check['price_mismatch']) {
                        $fishMismatchCount++;
                    }
                } elseif (GuanoPriceService::isGuanoTypeDetail($stockableType, $stockableId)) {
                    $check = GuanoPriceService::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        'shipping',
                        $categoryId,
                        $recordDate,
                        $guanoRuleSet
                    );

                    if ($check['price_mismatch']) {
                        $guanoMismatchCount++;
                    }
                } else {
                    $check = FishPriceService::emptyCheck();
                }

                self::applyDetailPriceCheck($detail, $check);
            }

            $totalCount = $pkgMismatchCount + $fishMismatchCount + $guanoMismatchCount;
            self::applyParentMismatchSummary(
                $shipping,
                $totalCount > 0,
                $totalCount,
                $pkgMismatchCount,
                $fishMismatchCount,
                $guanoMismatchCount
            );
        }
    }

    /**
     * Snapshot a multiset count map of existing active PackageType lines ("{pkgTypeId}:{price2dp}" => count)
     * ONLY for lines whose active rule ID for $priceField did NOT change between $oldDateYmd and $newDateYmd.
     * This grandfathers untouched legacy lines when editing unrelated fields on a record while still
     * enforcing readonly rules if a record's date moves into a different active rule.
     *
     * @param  iterable<int, mixed>  $existingDetails
     * @return array<string, int>
     */
    public static function buildGrandfatheredPackagePriceMultiset(
        iterable $existingDetails,
        string $priceField,
        \DateTimeInterface|string|null $oldDateYmd,
        \DateTimeInterface|string|null $newDateYmd,
        ?Collection $rules = null
    ): array {
        $ruleSet = $rules ?? PackageTypePrice::getAllRulesCached();
        $oldDate = self::normalizeDate($oldDateYmd);
        $newDate = self::normalizeDate($newDateYmd);
        $multiset = [];

        foreach ($existingDetails as $detail) {
            $deletedAt = is_array($detail) ? ($detail['deleted_at'] ?? null) : ($detail->deleted_at ?? null);
            if ($deletedAt !== null) {
                continue;
            }

            $stockableType = is_array($detail) ? ($detail['stockable_type'] ?? null) : ($detail->stockable_type ?? null);
            $stockableId = is_array($detail) ? ($detail['stockable_id'] ?? null) : ($detail->stockable_id ?? null);
            if (!self::isPackageTypeDetail($stockableType !== null ? (string) $stockableType : null, $stockableId)) {
                continue;
            }

            $unitPrice = is_array($detail) ? ($detail['unit_price'] ?? null) : ($detail->unit_price ?? null);
            if ($unitPrice === null || $unitPrice === '' || !is_numeric($unitPrice)) {
                continue;
            }

            $packageTypeId = (int) $stockableId;
            $oldRule = self::resolveRule($packageTypeId, $oldDate, $priceField, $ruleSet);
            $newRule = self::resolveRule($packageTypeId, $newDate, $priceField, $ruleSet);

            $oldRuleId = $oldRule !== null ? (int) $oldRule->id : null;
            $newRuleId = $newRule !== null ? (int) $newRule->id : null;

            if ($oldRuleId === $newRuleId) {
                $key = self::makeGrandfatherKey($packageTypeId, (float) $unitPrice);
                $multiset[$key] = ($multiset[$key] ?? 0) + 1;
            }
        }

        return $multiset;
    }

    /**
     * Strictly enforce configured readonly (`is_readonly = true`) PackageTypePrice rules on submitted detail lines.
     * Throws ValidationException (HTTP 422) on any violating PackageType line not covered by $grandfatheredMultiset.
     *
     * @param  array<int|string, mixed>  $details
     * @param  array<string, int>  $grandfatheredMultiset
     *
     * @throws ValidationException
     */
    public static function assertReadonlyPackagePrices(
        array $details,
        string $priceField,
        \DateTimeInterface|string|null $recordDate,
        array $grandfatheredMultiset = [],
        ?Collection $rules = null,
        string $errorPrefix = 'details'
    ): void {
        if (empty($details)) {
            return;
        }

        $ruleSet = $rules ?? PackageTypePrice::getAllRulesCached();
        if ($ruleSet->isEmpty()) {
            return;
        }

        $dateStr = self::normalizeDate($recordDate);
        $remainingGrandfathered = $grandfatheredMultiset;
        $errors = [];
        $packageNamesCache = [];

        foreach ($details as $idx => $detail) {
            $stockableType = is_array($detail) ? ($detail['stockable_type'] ?? null) : ($detail->stockable_type ?? null);
            $stockableId = is_array($detail) ? ($detail['stockable_id'] ?? null) : ($detail->stockable_id ?? null);

            if (!self::isPackageTypeDetail($stockableType !== null ? (string) $stockableType : null, $stockableId)) {
                continue;
            }

            $packageTypeId = (int) $stockableId;
            $rule = self::resolveRule($packageTypeId, $dateStr, $priceField, $ruleSet);

            if ($rule === null || !$rule->is_readonly || $rule->{$priceField} === null) {
                continue;
            }

            $expected = (float) $rule->{$priceField};
            $submittedRaw = is_array($detail) ? ($detail['unit_price'] ?? null) : ($detail->unit_price ?? null);
            $hasSubmittedNumeric = $submittedRaw !== null && $submittedRaw !== '' && is_numeric($submittedRaw);
            $submittedFloat = $hasSubmittedNumeric ? (float) $submittedRaw : null;

            $isViolating = !$hasSubmittedNumeric
                || abs(round($submittedFloat, 2) - round($expected, 2)) > 0.009;

            if (!$isViolating) {
                continue;
            }

            if ($hasSubmittedNumeric) {
                $key = self::makeGrandfatherKey($packageTypeId, $submittedFloat);
                if (($remainingGrandfathered[$key] ?? 0) > 0) {
                    $remainingGrandfathered[$key]--;
                    continue;
                }
            }

            if (!array_key_exists($packageTypeId, $packageNamesCache)) {
                $pkg = PackageType::withTrashed()->find($packageTypeId);
                $packageNamesCache[$packageTypeId] = $pkg?->name_fr ?? $pkg?->name_en ?? $pkg?->name ?? "Package #{$packageTypeId}";
            }

            $pkgLabel = $packageNamesCache[$packageTypeId];
            $expectedFormatted = number_format($expected, 2, '.', '');
            $fieldKey = $errorPrefix !== '' ? "{$errorPrefix}.{$idx}.unit_price" : "{$idx}.unit_price";

            $errors[$fieldKey] = [
                "Unit price for {$pkgLabel} is locked (readonly) at {$expectedFormatted} by configured package price rule #{$rule->id}.",
            ];
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    private static function makeGrandfatherKey(int $packageTypeId, float $unitPrice): string
    {
        return $packageTypeId . ':' . number_format(round($unitPrice, 2), 2, '.', '');
    }

    /**
     * @template TModel
     * @param  mixed $input
     * @param  class-string<TModel> $expectedClass
     * @return array<int, TModel>
     */
    private static function normalizeModelList($input, string $expectedClass): array
    {
        if ($input === null) {
            return [];
        }

        if ($input instanceof $expectedClass) {
            return [$input];
        }

        if ($input instanceof Paginator || (is_object($input) && method_exists($input, 'getCollection'))) {
            $iterable = $input->getCollection();
        } elseif (is_iterable($input)) {
            $iterable = $input;
        } else {
            return [];
        }

        $out = [];
        foreach ($iterable as $item) {
            if ($item instanceof $expectedClass) {
                $out[] = $item;
            }
        }

        return $out;
    }

    private static function applyDetailPriceCheck(object $detail, array $check): void
    {
        if (method_exists($detail, 'setResolvedPriceCheck')) {
            $detail->setResolvedPriceCheck($check);
            if (method_exists($detail, 'append')) {
                $detail->append([
                    'expected_unit_price',
                    'price_mismatch',
                    'price_difference',
                    'price_mismatch_direction',
                    'price_rule_id',
                    'price_rule_source',
                    'price_rule_is_readonly',
                ]);
            }
            return;
        }

        if (method_exists($detail, 'setAttribute')) {
            foreach ($check as $key => $value) {
                $detail->setAttribute($key, $value);
            }
        }
    }

    private static function applyParentMismatchSummary(
        object $parent,
        bool $hasAny,
        int $totalCount,
        int $pkgCount,
        int $fishCount,
        int $guanoCount = 0
    ): void {
        if (method_exists($parent, 'setResolvedPriceMismatchSummary')) {
            $parent->setResolvedPriceMismatchSummary($hasAny, $totalCount, $pkgCount, $fishCount, $guanoCount);
            if (method_exists($parent, 'append')) {
                $parent->append([
                    'has_price_mismatch',
                    'price_mismatch_count',
                    'has_package_price_mismatch',
                    'package_price_mismatch_count',
                    'has_fish_price_mismatch',
                    'fish_price_mismatch_count',
                    'has_guano_price_mismatch',
                    'guano_price_mismatch_count',
                ]);
            }
            return;
        }

        if (method_exists($parent, 'setAttribute')) {
            $parent->setAttribute('has_price_mismatch', $hasAny);
            $parent->setAttribute('price_mismatch_count', $totalCount);
            $parent->setAttribute('has_package_price_mismatch', $pkgCount > 0);
            $parent->setAttribute('package_price_mismatch_count', $pkgCount);
            $parent->setAttribute('has_fish_price_mismatch', $fishCount > 0);
            $parent->setAttribute('fish_price_mismatch_count', $fishCount);
            $parent->setAttribute('has_guano_price_mismatch', $guanoCount > 0);
            $parent->setAttribute('guano_price_mismatch_count', $guanoCount);
        }
    }

    private static function normalizeDate(mixed $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }
        $str = trim((string) $date);

        return $str !== '' ? substr($str, 0, 10) : null;
    }
}
