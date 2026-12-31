<?php

namespace App\Models;

use App\Services\SecondaryPackagingService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

class Production extends Model
{
    use HasFactory, SoftDeletes;

    protected ?string $resolvedSecondaryPackagingMode = null;

    protected ?array $resolvedSecondaryPackagingBreakdown = null;

    protected ?bool $resolvedHasPriceMismatch = null;

    protected ?int $resolvedPriceMismatchCount = null;

    protected ?bool $resolvedHasFishPriceMismatch = null;

    protected ?int $resolvedFishPriceMismatchCount = null;

    protected ?bool $resolvedHasGuanoPriceMismatch = null;

    protected ?int $resolvedGuanoPriceMismatchCount = null;

    protected $fillable = [
        'date',
        'total_price',
        'total_weight',
        'total_secondary_packaging_cost',
        'total_packaging_consumed',
        'fresh_reception_weight',
        'frozen_production_weight',
        'guano_production_weight',
        'equilibrium',
        'equilibrium_status',
        'production_category_id',
        'reception_tracking_number',
        'tracking_onp_numbers',
        'production_tracking_number',
        'production_type',
        'fishery_id',
        'ship_id',
        'origin_id',
        'charge_id',
        'supplier_id',
        'client_id',
        'allow_invoice',
        'supplier_invoice_id',
        'client_invoice_id',
    ];

    protected $casts = [
        'date' => 'date',
        'total_price' => 'decimal:2',
        'total_weight' => 'decimal:2',
        'total_secondary_packaging_cost' => 'decimal:2',
        'total_packaging_consumed' => 'float',
        'fresh_reception_weight' => 'decimal:2',
        'frozen_production_weight' => 'decimal:2',
        'guano_production_weight' => 'decimal:2',
        'equilibrium' => 'decimal:2',
        'reception_tracking_number' => 'array',
        'tracking_onp_numbers' => 'array',
        'production_tracking_number' => 'array',
        'allow_invoice' => 'boolean',
    ];

    public function productionCategory()
    {
        return $this->belongsTo(ProductionCategory::class);
    }

    public function detailProductions()
    {
        return $this->hasMany(DetailProduction::class);
    }

    public function detailProductionPackages()
    {
        return $this->hasMany(DetailProductionPackage::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function charge()
    {
        return $this->belongsTo(Charge::class);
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

    public function supplierInvoice()
    {
        return $this->belongsTo(SupplierInvoice::class);
    }

    public function clientInvoice()
    {
        return $this->belongsTo(ClientInvoice::class);
    }

    public function qualityControls()
    {
        return $this->hasMany(QualityControl::class);
    }

    public function setResolvedSecondaryPackaging(string $mode, array $breakdown): self
    {
        $this->resolvedSecondaryPackagingMode = $mode;
        $this->resolvedSecondaryPackagingBreakdown = $breakdown;
        return $this;
    }

    public function clearResolvedSecondaryPackaging(): self
    {
        $this->resolvedSecondaryPackagingMode = null;
        $this->resolvedSecondaryPackagingBreakdown = null;
        return $this;
    }

    public function getSecondaryPackagingModeAttribute(): string
    {
        if ($this->resolvedSecondaryPackagingMode !== null) {
            return $this->resolvedSecondaryPackagingMode;
        }

        return SecondaryPackagingService::resolveProductionMode($this);
    }

    public function getSecondaryPackagingBreakdownAttribute(): array
    {
        if ($this->resolvedSecondaryPackagingBreakdown !== null) {
            return $this->resolvedSecondaryPackagingBreakdown;
        }

        return SecondaryPackagingService::buildProductionBreakdown($this);
    }

    public function setResolvedPriceMismatchSummary(
        bool $hasAny,
        int $totalCount,
        ?int $fishCount = null,
        ?int $guanoCount = null
    ): void {
        $safeTotal = max(0, $totalCount);
        $safeFish = $fishCount !== null ? max(0, $fishCount) : $safeTotal;
        $safeGuano = $guanoCount !== null ? max(0, $guanoCount) : 0;

        $this->resolvedHasPriceMismatch = $hasAny || $safeTotal > 0 || ($safeFish + $safeGuano) > 0;
        $this->resolvedPriceMismatchCount = ($fishCount !== null || $guanoCount !== null)
            ? max($safeTotal, $safeFish + $safeGuano)
            : $safeTotal;
        $this->resolvedHasFishPriceMismatch = $fishCount !== null ? ($safeFish > 0) : $hasAny;
        $this->resolvedFishPriceMismatchCount = $safeFish;
        $this->resolvedHasGuanoPriceMismatch = $safeGuano > 0;
        $this->resolvedGuanoPriceMismatchCount = $safeGuano;
    }

    public function clearResolvedPriceMismatchSummary(): void
    {
        $this->resolvedHasPriceMismatch = null;
        $this->resolvedPriceMismatchCount = null;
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
