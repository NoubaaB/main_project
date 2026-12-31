<?php

namespace App\Models;

use App\Services\SecondaryPackagingService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DetailProductionPackage extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'detail_production_packages';

    protected ?float $resolvedUnitPrice = null;

    protected ?float $resolvedTotalCost = null;

    protected $fillable = [
        'production_id',
        'package_type_id',
        'nbr_box',
        'multiplier',
        'consumed_quantity',
        'warehouse_id',
        'notes',
    ];

    protected $casts = [
        'production_id' => 'integer',
        'package_type_id' => 'integer',
        'warehouse_id' => 'integer',
        'nbr_box' => 'float',
        'multiplier' => 'float',
        'consumed_quantity' => 'float',
    ];

    public function production()
    {
        return $this->belongsTo(Production::class);
    }

    public function packageType()
    {
        return $this->belongsTo(PackageType::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function setResolvedPricing(float $unitPrice, float $totalCost): void
    {
        $this->resolvedUnitPrice = round(max(0.0, $unitPrice), 4);
        $this->resolvedTotalCost = round(max(0.0, $totalCost), 2);
    }

    public function clearResolvedPricing(): void
    {
        $this->resolvedUnitPrice = null;
        $this->resolvedTotalCost = null;
    }

    public function getUnitPriceAttribute(): float
    {
        if ($this->resolvedUnitPrice !== null) {
            return $this->resolvedUnitPrice;
        }

        $pkgTypeId = (int) ($this->package_type_id ?? 0);
        if ($pkgTypeId <= 0) {
            return 0.0;
        }

        $warehouseId = !empty($this->warehouse_id) ? (int) $this->warehouse_id : null;
        $prodDate = null;
        $rawDate = $this->relationLoaded('production')
            ? $this->production?->date
            : (!empty($this->production_id) ? $this->production?->date : null);
        if ($rawDate instanceof \DateTimeInterface) {
            $prodDate = $rawDate->format('Y-m-d');
        } elseif ($rawDate !== null && $rawDate !== '') {
            $prodDate = substr((string) $rawDate, 0, 10);
        }

        $unitPrice = SecondaryPackagingService::resolvePackagingUnitPrice(
            $pkgTypeId,
            $warehouseId,
            null,
            $prodDate
        );
        $this->resolvedUnitPrice = round(max(0.0, $unitPrice), 4);

        return $this->resolvedUnitPrice;
    }

    public function getTotalCostAttribute(): float
    {
        if ($this->resolvedTotalCost !== null) {
            return $this->resolvedTotalCost;
        }

        $consumed = $this->effectiveConsumedQuantity();
        if ($consumed <= 0) {
            return 0.0;
        }

        $this->resolvedTotalCost = round($consumed * $this->unit_price, 2);

        return $this->resolvedTotalCost;
    }

    public function effectiveConsumedQuantity(): float
    {
        $consumed = (float) ($this->consumed_quantity ?? 0);
        if ($consumed > 0) {
            return round($consumed, 2);
        }

        $nbrBox = (float) ($this->nbr_box ?? 0);
        $multiplier = (float) ($this->multiplier ?? 1);
        if ($multiplier <= 0) {
            $multiplier = 1.0;
        }

        return round(max(0.0, $nbrBox * $multiplier), 2);
    }
}
