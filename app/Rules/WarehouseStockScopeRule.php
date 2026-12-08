<?php

namespace App\Rules;

use App\Models\Warehouse;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * Validates that a warehouse ID references a non-deleted warehouse matching the expected operational scope:
 * - 'merchandise' => stock_type in ['company', 'third_party']
 * - 'spare_parts' => stock_type === 'spare_parts'
 */
class WarehouseStockScopeRule implements ValidationRule
{
    public const SCOPE_MERCHANDISE = 'merchandise';
    public const SCOPE_SPARE_PARTS = 'spare_parts';

    public function __construct(
        public readonly string $scope = self::SCOPE_MERCHANDISE
    ) {
        if (!in_array($this->scope, [self::SCOPE_MERCHANDISE, self::SCOPE_SPARE_PARTS], true)) {
            throw new InvalidArgumentException(
                "Invalid WarehouseStockScopeRule scope '{$this->scope}'. Expected 'merchandise' or 'spare_parts'."
            );
        }
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (!is_numeric($value) || (int) $value <= 0) {
            $fail(__('The selected warehouse (:attribute) is invalid.', ['attribute' => $attribute]));
            return;
        }

        $warehouse = Warehouse::whereNull('deleted_at')->find((int) $value);
        if (!$warehouse) {
            $fail(__('The selected warehouse (:attribute) does not exist or has been archived.', ['attribute' => $attribute]));
            return;
        }

        if ($this->scope === self::SCOPE_MERCHANDISE && !$warehouse->isMerchandiseStock()) {
            $fail(__(
                'Warehouse ":name" is a Spare Parts warehouse (Magasin Pièces de Rechange) and cannot be used for merchandise operations.',
                ['name' => $warehouse->name]
            ));
            return;
        }

        if ($this->scope === self::SCOPE_SPARE_PARTS && !$warehouse->isSparePartsStock()) {
            $fail(__(
                'Warehouse ":name" is a Merchandise cold-storage chamber and cannot be used for Spare Parts Storekeeper.',
                ['name' => $warehouse->name]
            ));
        }
    }
}
