<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DetailTotalsSummaryHelper
{
    /**
     * Summarize detail-level totals across an iterable of parent records
     * (Charge, Production, or Shipping) without mutating any model attribute.
     *
     * @param  iterable<int|string, mixed>  $records
     * @return array{
     *     record_count: int,
     *     detail_count: int,
     *     total_weight: float,
     *     total_weight_invoice: float,
     *     total_price: float,
     *     total_secondary_packaging_cost: float,
     *     total_boxes: float,
     *     is_detail_filtered: bool,
     * }
     */
    public static function summarize(
        iterable $records,
        string $detailRelation,
        string $moduleType,
        bool $isDetailFiltered = false
    ): array {
        $normalizedModule = strtolower(trim($moduleType));
        $isCharge = $normalizedModule === 'charge';
        $isProduction = $normalizedModule === 'production';

        $recordCount = 0;
        $detailCount = 0;
        $totalWeight = 0.0;
        $totalWeightInvoice = 0.0;
        $totalPrice = 0.0;
        $totalSecondaryPackagingCost = 0.0;
        $totalBoxes = 0.0;

        foreach ($records as $record) {
            $recordCount++;
            $details = self::extractDetails($record, $detailRelation);

            if (empty($details)) {
                if (!$isDetailFiltered) {
                    $parentWeight = self::toFloat(self::getField($record, 'total_weight'));
                    $totalWeight += $parentWeight;

                    if ($isCharge) {
                        $rawParentWeightInvoice = self::getField($record, 'total_weight_invoice');
                        $totalWeightInvoice += self::isPresent($rawParentWeightInvoice)
                            ? self::toFloat($rawParentWeightInvoice)
                            : $parentWeight;
                    }

                    $totalPrice += self::toFloat(self::getField($record, 'total_price'));

                    if ($isProduction) {
                        $totalSecondaryPackagingCost += self::toFloat(
                            self::getField($record, 'total_secondary_packaging_cost')
                        );
                    }
                }

                continue;
            }

            $recordDetailSecCost = 0.0;
            foreach ($details as $dc) {
                $detailCount++;

                $weight = self::toFloat(self::getField($dc, 'weight'));
                $boxes = self::toFloat(self::getField($dc, 'nbr_box'));

                $totalWeight += $weight;
                $totalBoxes += $boxes;

                if ($isCharge) {
                    $rawWeightInvoice = self::getField($dc, 'weight_invoice');
                    $weightInvoice = self::isPresent($rawWeightInvoice)
                        ? self::toFloat($rawWeightInvoice)
                        : $weight;
                    $totalWeightInvoice += $weightInvoice;
                }

                $rawTotalPrice = self::getField($dc, 'total_price');
                if (self::isPresent($rawTotalPrice)) {
                    $price = self::toFloat($rawTotalPrice);
                } else {
                    $qty = $weight > 0.0 ? $weight : $boxes;
                    $unitPrice = self::toFloat(self::getField($dc, 'unit_price'));
                    $price = $qty * $unitPrice;
                }
                $totalPrice += $price;

                if ($isProduction) {
                    $recordDetailSecCost += self::toFloat(
                        self::getField($dc, 'secondary_packaging_cost')
                    );
                }
            }

            if ($isProduction) {
                $parentSecCost = self::toFloat(self::getField($record, 'total_secondary_packaging_cost'));
                $isManualPkg = self::hasManualSecondaryPackaging($record);

                if (!$isDetailFiltered) {
                    if ($isManualPkg) {
                        $totalSecondaryPackagingCost += $parentSecCost;
                    } elseif ($recordDetailSecCost > 0.0) {
                        $totalSecondaryPackagingCost += $recordDetailSecCost;
                    } else {
                        $totalSecondaryPackagingCost += $parentSecCost;
                    }
                } else {
                    if ($isManualPkg && $recordDetailSecCost == 0.0) {
                        $totalSecondaryPackagingCost += $parentSecCost;
                    } else {
                        $totalSecondaryPackagingCost += $recordDetailSecCost;
                    }
                }
            }
        }

        return [
            'record_count' => $recordCount,
            'detail_count' => $detailCount,
            'total_weight' => self::roundValue($totalWeight),
            'total_weight_invoice' => $isCharge ? self::roundValue($totalWeightInvoice) : 0.0,
            'total_price' => self::roundValue($totalPrice),
            'total_secondary_packaging_cost' => $isProduction ? self::roundValue($totalSecondaryPackagingCost) : 0.0,
            'total_boxes' => self::roundValue($totalBoxes),
            'is_detail_filtered' => $isDetailFiltered,
        ];
    }

    /**
     * Convenience wrapper to summarize Production records (both automatic and manual secondary packaging).
     *
     * @param  iterable<int|string, mixed>  $records
     * @return array{
     *     record_count: int,
     *     detail_count: int,
     *     total_weight: float,
     *     total_weight_invoice: float,
     *     total_price: float,
     *     total_secondary_packaging_cost: float,
     *     total_boxes: float,
     *     is_detail_filtered: bool,
     * }
     */
    public static function summarizeProductions(iterable $records, bool $isDetailFiltered = false): array
    {
        return self::summarize($records, 'detail_productions', 'production', $isDetailFiltered);
    }

    /**
     * Detect whether a Production record uses manual detail_production_packages without triggering N+1 queries.
     */
    private static function hasManualSecondaryPackaging(mixed $record): bool
    {
        $mode = self::getField($record, 'secondary_packaging_mode');
        if (is_string($mode) && strtolower(trim($mode)) === 'manual') {
            return true;
        }

        if ($record instanceof Model) {
            foreach (['detailProductionPackages', 'detail_production_packages'] as $rel) {
                if ($record->relationLoaded($rel)) {
                    return !empty(self::iterableToArray($record->getRelation($rel)));
                }
            }

            return false;
        }

        if (is_array($record)) {
            foreach (['detail_production_packages', 'detailProductionPackages'] as $key) {
                if (array_key_exists($key, $record) && !empty(self::iterableToArray($record[$key]))) {
                    return true;
                }
            }

            return false;
        }

        if (is_object($record)) {
            foreach (['detail_production_packages', 'detailProductionPackages'] as $prop) {
                if ((isset($record->{$prop}) || property_exists($record, $prop)) && !empty(self::iterableToArray($record->{$prop}))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Build a zeroed summary payload with canonical keys and scalar types.
     *
     * @return array{
     *     record_count: int,
     *     detail_count: int,
     *     total_weight: float,
     *     total_weight_invoice: float,
     *     total_price: float,
     *     total_secondary_packaging_cost: float,
     *     total_boxes: float,
     *     is_detail_filtered: bool,
     * }
     */
    public static function emptySummary(bool $isDetailFiltered = false): array
    {
        return [
            'record_count' => 0,
            'detail_count' => 0,
            'total_weight' => 0.0,
            'total_weight_invoice' => 0.0,
            'total_price' => 0.0,
            'total_secondary_packaging_cost' => 0.0,
            'total_boxes' => 0.0,
            'is_detail_filtered' => $isDetailFiltered,
        ];
    }

    /**
     * Extract detail rows from a parent Model, array, or object without mutating it
     * and without overriding already-constrained eager-loaded relations.
     *
     * @return array<int, mixed>
     */
    private static function extractDetails(mixed $record, string $detailRelation): array
    {
        $candidates = array_values(array_unique([
            $detailRelation,
            Str::camel($detailRelation),
            Str::snake($detailRelation),
        ]));

        if ($record instanceof Model) {
            foreach ($candidates as $candidate) {
                if ($record->relationLoaded($candidate)) {
                    return self::iterableToArray($record->getRelation($candidate));
                }
            }

            if ($record->exists) {
                foreach ($candidates as $candidate) {
                    if (method_exists($record, $candidate)) {
                        return self::iterableToArray($record->{$candidate}()->get());
                    }
                }
            }

            return [];
        }

        if (is_array($record)) {
            foreach ($candidates as $candidate) {
                if (array_key_exists($candidate, $record)) {
                    return self::iterableToArray($record[$candidate]);
                }
            }

            return [];
        }

        if (is_object($record)) {
            foreach ($candidates as $candidate) {
                if (isset($record->{$candidate}) || property_exists($record, $candidate)) {
                    return self::iterableToArray($record->{$candidate});
                }
            }
        }

        return [];
    }

    /**
     * @return array<int, mixed>
     */
    private static function iterableToArray(mixed $value): array
    {
        if (!is_iterable($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            $items[] = $item;
        }

        return $items;
    }

    private static function getField(mixed $item, string $key): mixed
    {
        if ($item instanceof Model) {
            return $item->getAttribute($key);
        }

        if (is_array($item)) {
            return $item[$key] ?? null;
        }

        if (is_object($item)) {
            return $item->{$key} ?? null;
        }

        return null;
    }

    private static function isPresent(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_string($value) && trim($value) === '') {
            return false;
        }

        return true;
    }

    private static function toFloat(mixed $value): float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return 0.0;
        }

        $float = (float) $value;

        return is_finite($float) ? $float : 0.0;
    }

    private static function roundValue(float $value): float
    {
        $rounded = round($value, 2);

        return $rounded == 0.0 ? 0.0 : $rounded;
    }
}
