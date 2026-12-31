<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

class Shipping extends Model
{
    use HasFactory, SoftDeletes;

    protected ?bool $resolvedHasPriceMismatch = null;

    protected ?int $resolvedPriceMismatchCount = null;

    protected ?bool $resolvedHasPackagePriceMismatch = null;

    protected ?int $resolvedPackagePriceMismatchCount = null;

    protected ?bool $resolvedHasFishPriceMismatch = null;

    protected ?int $resolvedFishPriceMismatchCount = null;

    protected ?bool $resolvedHasGuanoPriceMismatch = null;

    protected ?int $resolvedGuanoPriceMismatchCount = null;

    protected $fillable = [
        'date',
        'total_price',
        'total_weight',
        'shipping_category_id',
        'shipping_tracking_number',
        'tracking_onp_numbers',
        'description',
        'fishery_id',
        'ship_id',
        'origin_id',
        'direction',
        'client_id',
        'allow_invoice',
        'invoice_id',
    ];

    protected $casts = [
        'date' => 'date',
        'total_price' => 'decimal:2',
        'total_weight' => 'decimal:2',
        'shipping_tracking_number' => 'array',
        'tracking_onp_numbers' => 'array',
        'allow_invoice' => 'boolean',
    ];

    public function shippingCategory()
    {
        return $this->belongsTo(ShippingCategory::class);
    }

    public function detailShippings()
    {
        return $this->hasMany(DetailShipping::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function trucks()
    {
        return $this->belongsToMany(Truck::class, 'shipping_truck');
    }

    public function fishery()
    {
        return $this->belongsTo(Fishery::class);
    }

    public function ship()
    {
        return $this->belongsTo(Ship::class);
    }

    public function origin()
    {
        return $this->belongsTo(Origin::class);
    }

    public function clientInvoice()
    {
        return $this->belongsTo(ClientInvoice::class, 'invoice_id');
    }

    public function qualityControls()
    {
        return $this->hasMany(QualityControl::class, 'shipping_id');
    }

    public function qualityControl()
    {
        return $this->hasOne(QualityControl::class, 'shipping_id')->latestOfMany();
    }

    public function setResolvedPriceMismatchSummary(
        bool $hasAny,
        int $totalCount,
        ?int $pkgCount = null,
        ?int $fishCount = null,
        ?int $guanoCount = null
    ): void {
        $safeTotal = max(0, $totalCount);
        $safePkg = $pkgCount !== null ? max(0, $pkgCount) : $safeTotal;
        $safeFish = $fishCount !== null ? max(0, $fishCount) : 0;
        $safeGuano = $guanoCount !== null ? max(0, $guanoCount) : 0;

        $this->resolvedHasPriceMismatch = $hasAny || $safeTotal > 0 || ($safePkg + $safeFish + $safeGuano) > 0;
        $this->resolvedPriceMismatchCount = ($pkgCount !== null || $fishCount !== null || $guanoCount !== null)
            ? max($safeTotal, $safePkg + $safeFish + $safeGuano)
            : $safeTotal;
        $this->resolvedHasPackagePriceMismatch = $pkgCount !== null ? ($safePkg > 0) : $hasAny;
        $this->resolvedPackagePriceMismatchCount = $safePkg;
        $this->resolvedHasFishPriceMismatch = $safeFish > 0;
        $this->resolvedFishPriceMismatchCount = $safeFish;
        $this->resolvedHasGuanoPriceMismatch = $safeGuano > 0;
        $this->resolvedGuanoPriceMismatchCount = $safeGuano;
    }

    public function clearResolvedPriceMismatchSummary(): void
    {
        $this->resolvedHasPriceMismatch = null;
        $this->resolvedPriceMismatchCount = null;
        $this->resolvedHasPackagePriceMismatch = null;
        $this->resolvedPackagePriceMismatchCount = null;
        $this->resolvedHasFishPriceMismatch = null;
        $this->resolvedFishPriceMismatchCount = null;
        $this->resolvedHasGuanoPriceMismatch = null;
        $this->resolvedGuanoPriceMismatchCount = null;
    }

    public function getHasPriceMismatchAttribute(): bool
    {
        if ($this->resolvedHasPriceMismatch !== null) {
            return $this->resolvedHasPriceMismatch;
        }

        return false;
    }

    public function getPriceMismatchCountAttribute(): int
    {
        if ($this->resolvedPriceMismatchCount !== null) {
            return $this->resolvedPriceMismatchCount;
        }

        return 0;
    }

    public function getHasPackagePriceMismatchAttribute(): bool
    {
        if ($this->resolvedHasPackagePriceMismatch !== null) {
            return $this->resolvedHasPackagePriceMismatch;
        }

        return false;
    }

    public function getPackagePriceMismatchCountAttribute(): int
    {
        if ($this->resolvedPackagePriceMismatchCount !== null) {
            return $this->resolvedPackagePriceMismatchCount;
        }

        return 0;
    }

    public function getHasFishPriceMismatchAttribute(): bool
    {
        if ($this->resolvedHasFishPriceMismatch !== null) {
            return $this->resolvedHasFishPriceMismatch;
        }

        return false;
    }

    public function getFishPriceMismatchCountAttribute(): int
    {
        if ($this->resolvedFishPriceMismatchCount !== null) {
            return $this->resolvedFishPriceMismatchCount;
        }

        return 0;
    }

    public function getHasGuanoPriceMismatchAttribute(): bool
    {
        if ($this->resolvedHasGuanoPriceMismatch !== null) {
            return $this->resolvedHasGuanoPriceMismatch;
        }

        return false;
    }

    public function getGuanoPriceMismatchCountAttribute(): int
    {
        if ($this->resolvedGuanoPriceMismatchCount !== null) {
            return $this->resolvedGuanoPriceMismatchCount;
        }

        return 0;
    }
}
