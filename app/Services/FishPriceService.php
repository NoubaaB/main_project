<?php

namespace App\Services;

use App\Models\FishType;
use App\Models\FishTypePrice;
use App\Models\GuanoTypePrice;
use App\Models\Production;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class FishPriceService
{
    /**
     * Canonical empty unit-price check payload (shared by Charge, Production, Shipping details).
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
    public static function emptyCheck(): array
    {
        return [
            'expected_unit_price' => null,
            'price_mismatch' => false,
            'price_difference' => null,
            'price_mismatch_direction' => null,
            'price_rule_id' => null,
            'price_rule_source' => null,
            'price_rule_is_readonly' => false,
        ];
    }

    /**
     * Determine whether a detail row represents a FishType article.
     */
    public static function isFishTypeDetail(?string $stockableType, $stockableId): bool
    {
        return str_contains((string) $stockableType, 'FishType') && (int) $stockableId > 0;
    }

    /**
     * Resolve the active FishTypePrice rule for a fish type, module, optional category, and date.
     */
    public static function resolveRule(
        int $fishTypeId,
        string $module,
        ?int $categoryId,
        \DateTimeInterface|string|null $dateYmd = null,
        ?Collection $rules = null
    ): ?FishTypePrice {
        $ruleSet = $rules ?? FishTypePrice::getAllRulesCached();

        return FishTypePrice::resolveRuleFromCollection(
            $ruleSet,
            $fishTypeId,
            $module,
            $categoryId,
            self::normalizeDate($dateYmd)
        );
    }

    /**
     * Resolve the active unit price float (or null) for a fish type, module, optional category, and date.
     */
    public static function resolvePrice(
        int $fishTypeId,
        string $module,
        ?int $categoryId,
        \DateTimeInterface|string|null $dateYmd = null,
        ?Collection $rules = null
    ): ?float {
        $rule = self::resolveRule($fishTypeId, $module, $categoryId, $dateYmd, $rules);
        if ($rule === null || $rule->unit_price === null) {
            return null;
        }

        return (float) $rule->unit_price;
    }

    /**
     * Evaluate a single detail line against configured FishTypePrice parameters.
     * Strictly applies only to FishType article lines.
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
        $stockableId,
        $actualUnitPrice,
        string $module,
        ?int $categoryId,
        \DateTimeInterface|string|null $recordDate,
        ?Collection $rules = null
    ): array {
        if (!self::isFishTypeDetail($stockableType, $stockableId)) {
            return self::emptyCheck();
        }

        $rule = self::resolveRule((int) $stockableId, $module, $categoryId, $recordDate, $rules);
        if ($rule === null || $rule->unit_price === null) {
            return self::emptyCheck();
        }

        $expected = (float) $rule->unit_price;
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
            'price_rule_source' => 'fish',
            'price_rule_is_readonly' => (bool) $rule->is_readonly,
        ];
    }

    /**
     * Batch-hydrate dynamic fish and guano unit price mismatch indicators on one or many Production models
     * and their DetailProduction children in a single pass using cached rule lookups (zero N+1 queries).
     *
     * @param Production|Paginator|Collection|iterable<int, Production>|null $productions
     */
    public static function attachProductionMismatches(
        $productions,
        ?Collection $rules = null,
        ?Collection $guanoRules = null
    ): void {
        $items = self::normalizeModelList($productions, Production::class);
        if (empty($items)) {
            return;
        }

        $missingDetails = array_values(array_filter(
            $items,
            static fn (Production $production): bool => $production->exists && !$production->relationLoaded('detailProductions')
        ));
        if (!empty($missingDetails)) {
            EloquentCollection::make($missingDetails)->loadMissing('detailProductions');
        }

        $ruleSet = $rules ?? FishTypePrice::getAllRulesCached();
        $guanoRuleSet = $guanoRules ?? GuanoTypePrice::getAllRulesCached();

        foreach ($items as $production) {
            $recordDate = self::normalizeDate($production->date);
            $categoryId = $production->production_category_id !== null
                ? (int) $production->production_category_id
                : null;
            $details = $production->relationLoaded('detailProductions') ? $production->detailProductions : collect();
            $fishMismatchCount = 0;
            $guanoMismatchCount = 0;

            foreach ($details as $detail) {
                if ($detail->deleted_at !== null) {
                    continue;
                }

                $stockableType = $detail->stockable_type !== null ? (string) $detail->stockable_type : null;
                $stockableId = $detail->stockable_id !== null ? (int) $detail->stockable_id : null;

                if (self::isFishTypeDetail($stockableType, $stockableId)) {
                    $check = self::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        FishTypePrice::MODULE_PRODUCTION,
                        $categoryId,
                        $recordDate,
                        $ruleSet
                    );

                    if ($check['price_mismatch']) {
                        $fishMismatchCount++;
                    }
                } elseif (GuanoPriceService::isGuanoTypeDetail($stockableType, $stockableId)) {
                    $check = GuanoPriceService::evaluateDetailPrice(
                        $stockableType,
                        $stockableId,
                        $detail->unit_price,
                        'production',
                        $categoryId,
                        $recordDate,
                        $guanoRuleSet
                    );

                    if ($check['price_mismatch']) {
                        $guanoMismatchCount++;
                    }
                } else {
                    $check = self::emptyCheck();
                }

                self::applyDetailPriceCheck($detail, $check);
            }

            $totalCount = $fishMismatchCount + $guanoMismatchCount;
            self::applyProductionMismatchSummary(
                $production,
                $totalCount > 0,
                $totalCount,
                $fishMismatchCount,
                $guanoMismatchCount
            );
        }
    }

    /**
     * Snapshot a multiset count map of existing active FishType lines ("{fishTypeId}:{price2dp}" => count)
     * ONLY for lines whose active rule ID did NOT change between (oldCategoryId, oldDateYmd) and
     * (newCategoryId, newDateYmd). This grandfathers untouched legacy lines when editing unrelated fields
     * on a record while still enforcing readonly rules if a record's date or category moves into a new rule.
     *
     * @param  iterable<int, mixed>  $existingDetails
     * @return array<string, int>
     */
    public static function buildGrandfatheredFishPriceMultiset(
        iterable $existingDetails,
        string $module,
        ?int $oldCategoryId,
        \DateTimeInterface|string|null $oldDateYmd,
        ?int $newCategoryId,
        \DateTimeInterface|string|null $newDateYmd,
        ?Collection $rules = null
    ): array {
        $ruleSet = $rules ?? FishTypePrice::getAllRulesCached();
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
            if (!self::isFishTypeDetail($stockableType !== null ? (string) $stockableType : null, $stockableId)) {
                continue;
            }

            $unitPrice = is_array($detail) ? ($detail['unit_price'] ?? null) : ($detail->unit_price ?? null);
            if ($unitPrice === null || $unitPrice === '' || !is_numeric($unitPrice)) {
                continue;
            }

            $fishTypeId = (int) $stockableId;
            $oldRule = self::resolveRule($fishTypeId, $module, $oldCategoryId, $oldDate, $ruleSet);
            $newRule = self::resolveRule($fishTypeId, $module, $newCategoryId, $newDate, $ruleSet);

            $oldRuleId = $oldRule !== null ? (int) $oldRule->id : null;
            $newRuleId = $newRule !== null ? (int) $newRule->id : null;

            if ($oldRuleId === $newRuleId) {
                $key = self::makeGrandfatherKey($fishTypeId, (float) $unitPrice);
                $multiset[$key] = ($multiset[$key] ?? 0) + 1;
            }
        }

        return $multiset;
    }

    /**
     * Strictly enforce configured readonly (`is_readonly = true`) FishTypePrice rules on submitted detail lines.
     * Throws ValidationException (HTTP 422) on any violating FishType line not covered by $grandfatheredMultiset.
     *
     * @param  array<int|string, mixed>  $details
     * @param  array<string, int>  $grandfatheredMultiset
     *
     * @throws ValidationException
     */
    public static function assertReadonlyFishPrices(
        array $details,
        string $module,
        ?int $categoryId,
        \DateTimeInterface|string|null $recordDate,
        array $grandfatheredMultiset = [],
        ?Collection $rules = null,
        string $errorPrefix = 'details'
    ): void {
        if (empty($details)) {
            return;
        }

        $ruleSet = $rules ?? FishTypePrice::getAllRulesCached();
        if ($ruleSet->isEmpty()) {
            return;
        }

        $dateStr = self::normalizeDate($recordDate);
        $remainingGrandfathered = $grandfatheredMultiset;
        $errors = [];
        $fishNamesCache = [];

        foreach ($details as $idx => $detail) {
            $stockableType = is_array($detail) ? ($detail['stockable_type'] ?? null) : ($detail->stockable_type ?? null);
            $stockableId = is_array($detail) ? ($detail['stockable_id'] ?? null) : ($detail->stockable_id ?? null);

            if (!self::isFishTypeDetail($stockableType !== null ? (string) $stockableType : null, $stockableId)) {
                continue;
            }

            $fishTypeId = (int) $stockableId;
            $rule = self::resolveRule($fishTypeId, $module, $categoryId, $dateStr, $ruleSet);

            if ($rule === null || !$rule->is_readonly || $rule->unit_price === null) {
                continue;
            }

            $expected = (float) $rule->unit_price;
            $submittedRaw = is_array($detail) ? ($detail['unit_price'] ?? null) : ($detail->unit_price ?? null);
            $hasSubmittedNumeric = $submittedRaw !== null && $submittedRaw !== '' && is_numeric($submittedRaw);
            $submittedFloat = $hasSubmittedNumeric ? (float) $submittedRaw : null;

            $isViolating = !$hasSubmittedNumeric
                || abs(round($submittedFloat, 2) - round($expected, 2)) > 0.009;

            if (!$isViolating) {
                continue;
            }

            if ($hasSubmittedNumeric) {
                $key = self::makeGrandfatherKey($fishTypeId, $submittedFloat);
                if (($remainingGrandfathered[$key] ?? 0) > 0) {
                    $remainingGrandfathered[$key]--;
                    continue;
                }
            }

            if (!array_key_exists($fishTypeId, $fishNamesCache)) {
                $fish = FishType::withTrashed()->find($fishTypeId);
                $fishNamesCache[$fishTypeId] = $fish?->name_fr ?? $fish?->name ?? "Fish #{$fishTypeId}";
            }

            $fishLabel = $fishNamesCache[$fishTypeId];
            $expectedFormatted = number_format($expected, 2, '.', '');
            $fieldKey = $errorPrefix !== '' ? "{$errorPrefix}.{$idx}.unit_price" : "{$idx}.unit_price";

            $errors[$fieldKey] = [
                "Unit price for {$fishLabel} is locked (readonly) at {$expectedFormatted} by configured fish price rule #{$rule->id}.",
            ];
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    private static function makeGrandfatherKey(int $fishTypeId, float $unitPrice): string
    {
        return $fishTypeId . ':' . number_format(round($unitPrice, 2), 2, '.', '');
    }

    /**
     * @template TModel
     * @param  mixed  $input
     * @param  class-string<TModel>  $expectedClass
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

    private static function applyProductionMismatchSummary(
        object $production,
        bool $hasAny,
        int $totalCount,
        int $fishCount,
        int $guanoCount = 0
    ): void {
        if (method_exists($production, 'setResolvedPriceMismatchSummary')) {
            $production->setResolvedPriceMismatchSummary($hasAny, $totalCount, $fishCount, $guanoCount);
            if (method_exists($production, 'append')) {
                $production->append([
                    'has_price_mismatch',
                    'price_mismatch_count',
                    'has_fish_price_mismatch',
                    'fish_price_mismatch_count',
                    'has_guano_price_mismatch',
                    'guano_price_mismatch_count',
                ]);
            }
            return;
        }

        if (method_exists($production, 'setAttribute')) {
            $production->setAttribute('has_price_mismatch', $hasAny);
            $production->setAttribute('price_mismatch_count', $totalCount);
            $production->setAttribute('has_fish_price_mismatch', $fishCount > 0);
            $production->setAttribute('fish_price_mismatch_count', $fishCount);
            $production->setAttribute('has_guano_price_mismatch', $guanoCount > 0);
            $production->setAttribute('guano_price_mismatch_count', $guanoCount);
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
