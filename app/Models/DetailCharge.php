<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

class DetailCharge extends Model
{
    use HasFactory, SoftDeletes;

    protected ?array $resolvedPriceCheck = null;

    protected $fillable = [
        'charge_id', 'detail_charge_category_id', 'article_description',
        'stockable_type', 'stockable_id', 'weight', 'unit_price', 'total_price',
        'weight_invoice', 'package_type_id', 'nbr_box', 'warehouse_id', 'warehouse_operation',
        'selected_balance_id', 'entry_bon', 'truck_id', 'supplier_id',
    ];

    protected $casts = [
        'weight' => 'decimal:2',
        'weight_invoice' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'nbr_box' => 'decimal:2',
        'selected_balance_id' => 'integer',
    ];

    public function charge()
    {
        return $this->belongsTo(Charge::class);
    }

    public function detailChargeCategory()
    {
        return $this->belongsTo(DetailChargeCategory::class);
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

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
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

    protected static function booted()
    {
        static::saving(function (DetailCharge $dc) {
            // Auto-calculate missing total_price or unit_price
            if ($dc->weight > 0 && $dc->unit_price > 0 && (!$dc->total_price || (float) $dc->total_price == 0)) {
                $dc->total_price = round((float) $dc->weight * (float) $dc->unit_price, 2);
            } elseif ($dc->nbr_box > 0 && $dc->unit_price > 0 && (!$dc->weight || (float) $dc->weight == 0) && (!$dc->total_price || (float) $dc->total_price == 0)) {
                $dc->total_price = round((float) $dc->nbr_box * (float) $dc->unit_price, 2);
            } elseif ($dc->weight > 0 && $dc->total_price > 0 && (!$dc->unit_price || (float) $dc->unit_price == 0)) {
                $dc->unit_price = round((float) $dc->total_price / (float) $dc->weight, 2);
            }

            // Default weight_invoice to weight if weight is given but weight_invoice is null
            if (($dc->weight_invoice === null || $dc->weight_invoice === '') && $dc->weight > 0) {
                $dc->weight_invoice = $dc->weight;
            }
        });

        static::saved(function (DetailCharge $dc) {
            if ($dc->charge_id) {
                $charge = Charge::find($dc->charge_id);
                $charge?->recalculateTotals();
            }
        });

        static::deleted(function (DetailCharge $dc) {
            if ($dc->charge_id) {
                $charge = Charge::find($dc->charge_id);
                $charge?->recalculateTotals();
            }
        });
    }
}
