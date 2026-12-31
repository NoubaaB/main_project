<?php

namespace App\Services;

use App\Models\GuanoType;
use App\Models\GuanoTypePrice;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class GuanoPriceService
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
     * Determine whether a detail row represents a GuanoType article.
     */
    public static function isGuanoTypeDetail(?string $stockableType, $stockableId): bool
    {
        return str_contains((string) $stockableType, 'GuanoType') && (int) $stockableId > 0;
    }

    /**
     * Resolve the active GuanoTypePrice rule for a guano type, module, optional category, and date.
     */
    public static function resolveRule(
        int $guanoTypeId,
        string $module,
        ?int $categoryId,
        \DateTimeInterface|string|null $dateYmd = null,
        ?Collection $rules = null
    ): ?GuanoTypePrice {
        $ruleSet = $rules ?? GuanoTypePrice::getAllRulesCached();

        return GuanoTypePrice::resolveRuleFromCollection(
            $ruleSet,
            $guanoTypeId,
            $module,
            $categoryId,
            self::normalizeDate($dateYmd)
        );
    }

    /**
     * Resolve the active unit price float (or null) for a guano type, module, optional category, and date.
     */
    public static function resolvePrice(
        int $guanoTypeId,
        string $module,
        ?int $categoryId,
        \DateTimeInterface|string|null $dateYmd = null,
        ?Collection $rules = null
    ): ?float {
        $rule = self::resolveRule($guanoTypeId, $module, $categoryId, $dateYmd, $rules);
        if ($rule === null || $rule->unit_price === null) {
            return null;
        }

        return (float) $rule->unit_price;
    }

    /**
     * Evaluate a single detail line against configured GuanoTypePrice parameters.
     * Strictly applies only to GuanoType article lines.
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
        if (!self::isGuanoTypeDetail($stockableType, $stockableId)) {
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
            'price_rule_source' => 'guano',
            'price_rule_is_readonly' => (bool) $rule->is_readonly,
        ];
    }

    /**
     * Snapshot a multiset count map of existing active GuanoType lines ("{guanoTypeId}:{price2dp}" => count)
     * ONLY for lines whose active rule ID did NOT change between (oldCategoryId, oldDateYmd) and
     * (newCategoryId, newDateYmd). This grandfathers untouched legacy lines when editing unrelated fields
     * on a record while still enforcing readonly rules if a record's date or category moves into a new rule.
     *
     * @param  iterable<int, mixed>  $existingDetails
     * @return array<string, int>
     */
    public static function buildGrandfatheredGuanoPriceMultiset(
        iterable $existingDetails,
        string $module,
        ?int $oldCategoryId,
        \DateTimeInterface|string|null $oldDateYmd,
        ?int $newCategoryId,
        \DateTimeInterface|string|null $newDateYmd,
        ?Collection $rules = null
    ): array {
        $ruleSet = $rules ?? GuanoTypePrice::getAllRulesCached();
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
            if (!self::isGuanoTypeDetail($stockableType !== null ? (string) $stockableType : null, $stockableId)) {
                continue;
            }

            $unitPrice = is_array($detail) ? ($detail['unit_price'] ?? null) : ($detail->unit_price ?? null);
            if ($unitPrice === null || $unitPrice === '' || !is_numeric($unitPrice)) {
                continue;
            }

            $guanoTypeId = (int) $stockableId;
            $oldRule = self::resolveRule($guanoTypeId, $module, $oldCategoryId, $oldDate, $ruleSet);
            $newRule = self::resolveRule($guanoTypeId, $module, $newCategoryId, $newDate, $ruleSet);

            $oldRuleId = $oldRule !== null ? (int) $oldRule->id : null;
            $newRuleId = $newRule !== null ? (int) $newRule->id : null;

            if ($oldRuleId === $newRuleId) {
                $key = self::makeGrandfatherKey($guanoTypeId, (float) $unitPrice);
                $multiset[$key] = ($multiset[$key] ?? 0) + 1;
            }
        }

        return $multiset;
    }

    /**
     * Strictly enforce configured readonly (`is_readonly = true`) GuanoTypePrice rules on submitted detail lines.
     * Throws ValidationException (HTTP 422) on any violating GuanoType line not covered by $grandfatheredMultiset.
     *
     * @param  array<int|string, mixed>  $details
     * @param  array<string, int>  $grandfatheredMultiset
     *
     * @throws ValidationException
     */
    public static function assertReadonlyGuanoPrices(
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

        $ruleSet = $rules ?? GuanoTypePrice::getAllRulesCached();
        if ($ruleSet->isEmpty()) {
            return;
        }

        $dateStr = self::normalizeDate($recordDate);
        $remainingGrandfathered = $grandfatheredMultiset;
        $errors = [];
        $guanoNamesCache = [];

        foreach ($details as $idx => $detail) {
            $stockableType = is_array($detail) ? ($detail['stockable_type'] ?? null) : ($detail->stockable_type ?? null);
            $stockableId = is_array($detail) ? ($detail['stockable_id'] ?? null) : ($detail->stockable_id ?? null);

            if (!self::isGuanoTypeDetail($stockableType !== null ? (string) $stockableType : null, $stockableId)) {
                continue;
            }

            $guanoTypeId = (int) $stockableId;
            $rule = self::resolveRule($guanoTypeId, $module, $categoryId, $dateStr, $ruleSet);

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
                $key = self::makeGrandfatherKey($guanoTypeId, $submittedFloat);
                if (($remainingGrandfathered[$key] ?? 0) > 0) {
                    $remainingGrandfathered[$key]--;
                    continue;
                }
            }

            if (!array_key_exists($guanoTypeId, $guanoNamesCache)) {
                $guano = GuanoType::withTrashed()->find($guanoTypeId);
                $guanoNamesCache[$guanoTypeId] = $guano?->name_fr ?? $guano?->name ?? "Guano #{$guanoTypeId}";
            }

            $guanoLabel = $guanoNamesCache[$guanoTypeId];
            $expectedFormatted = number_format($expected, 2, '.', '');
            $fieldKey = $errorPrefix !== '' ? "{$errorPrefix}.{$idx}.unit_price" : "{$idx}.unit_price";

            $errors[$fieldKey] = [
                "Unit price for {$guanoLabel} is locked (readonly) at {$expectedFormatted} by configured guano price rule #{$rule->id}.",
            ];
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    private static function makeGrandfatherKey(int $guanoTypeId, float $unitPrice): string
    {
        return $guanoTypeId . ':' . number_format(round($unitPrice, 2), 2, '.', '');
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
