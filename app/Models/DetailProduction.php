<?php

namespace App\Models;

use App\Services\SecondaryPackagingService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

class DetailProduction extends Model
{
    use HasFactory, SoftDeletes;

    protected ?array $resolvedPriceCheck = null;

    protected $fillable = [
        'production_id', 'detail_production_category_id', 'article_description',
        'stockable_type', 'stockable_id', 'weight', 'unit_price', 'total_price',
        'secondary_packaging_cost', 'secondary_packaging_details',
        'package_type_id', 'nbr_box', 'warehouse_id', 'warehouse_operation',
        'selected_balance_id', 'entry_bon', 'truck_id',
    ];

    protected $casts = [
        'weight' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'secondary_packaging_cost' => 'decimal:2',
        'secondary_packaging_details' => 'array',
        'nbr_box' => 'decimal:2',
        'selected_balance_id' => 'integer',
    ];

    public function production()
    {
        return $this->belongsTo(Production::class);
    }

    public function detailProductionCategory()
    {
        return $this->belongsTo(DetailProductionCategory::class)->withTrashed();
    }

    public function stockable()
    {
        return $this->morphTo();
    }

    public function packageType()
    {
        return $this->belongsTo(PackageType::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function selectedBalance()
    {
        return $this->belongsTo(WarehouseBalance::class, 'selected_balance_id');
    }

    public function truck()
    {
        return $this->belongsTo(Truck::class);
    }

    public function isEligibleForAutoSecondaryPackaging(): bool
    {
        return SecondaryPackagingService::isDetailEligibleForAutoSecondaryPackaging($this);
    }

    public function setResolvedPriceCheck(array $check): void
    {
        $this->resolvedPriceCheck = [
            'expected_unit_price' => array_key_exists('expected_unit_price', $check) && $check['expected_unit_price'] !== null
                ? (float) $check['expected_unit_price']
                : null,
            'price_mismatch' => (bool) ($check['price_mismatch'] ?? false),
            'price_difference' => array_key_exists('price_difference', $check) && $check['price_difference'] !== null
                ? (float) $check['price_difference']
                : null,
            'price_mismatch_direction' => array_key_exists('price_mismatch_direction', $check) && $check['price_mismatch_direction'] !== null
                ? (string) $check['price_mismatch_direction']
                : null,
            'price_rule_id' => array_key_exists('price_rule_id', $check) && $check['price_rule_id'] !== null
                ? (int) $check['price_rule_id']
                : null,
            'price_rule_source' => array_key_exists('price_rule_source', $check) && $check['price_rule_source'] !== null
                ? (string) $check['price_rule_source']
                : null,
            'price_rule_is_readonly' => (bool) ($check['price_rule_is_readonly'] ?? false),
        ];
    }

    public function clearResolvedPriceCheck(): void
    {
        $this->resolvedPriceCheck = null;
    }

    public function getExpectedUnitPriceAttribute(): ?float
    {
        return $this->resolvedPriceCheck['expected_unit_price'] ?? null;
    }

    public function getPriceMismatchAttribute(): bool
    {
        return (bool) ($this->resolvedPriceCheck['price_mismatch'] ?? false);
    }

    public function getPriceDifferenceAttribute(): ?float
    {
        return $this->resolvedPriceCheck['price_difference'] ?? null;
    }

    public function getPriceMismatchDirectionAttribute(): ?string
    {
        return $this->resolvedPriceCheck['price_mismatch_direction'] ?? null;
    }

    public function getPriceRuleIdAttribute(): ?int
    {
        return $this->resolvedPriceCheck['price_rule_id'] ?? null;
    }

    public function getPriceRuleSourceAttribute(): ?string
    {
        return $this->resolvedPriceCheck['price_rule_source'] ?? null;
    }

    public function getPriceRuleIsReadonlyAttribute(): bool
    {
        return (bool) ($this->resolvedPriceCheck['price_rule_is_readonly'] ?? false);
    }
}
