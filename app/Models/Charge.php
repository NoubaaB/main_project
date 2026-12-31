<?php

namespace App\Models;

use App\Services\MoroccanTaxService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Charge extends Model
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
        'tva_rate',
        'tva_amount',
        'total_ttc',
        'total_weight',
        'total_weight_invoice',
        'charge_category_id',
        'reception_tracking_number',
        'tracking_onp_numbers',
        'fishery_id',
        'ship_id',
        'origin_id',
        'description',
        'supplier_id',
        'allow_invoice',
        'invoice_id',
    ];

    protected $casts = [
        'date' => 'date',
        'total_price' => 'decimal:2',
        'tva_rate' => 'decimal:2',
        'tva_amount' => 'decimal:2',
        'total_ttc' => 'decimal:2',
        'total_weight' => 'decimal:2',
        'total_weight_invoice' => 'decimal:2',
        'reception_tracking_number' => 'array',
        'tracking_onp_numbers' => 'array',
        'allow_invoice' => 'boolean',
    ];

    public function chargeCategory()
    {
        return $this->belongsTo(ChargeCategory::class);
    }

    public function detailCharges()
    {
        return $this->hasMany(DetailCharge::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function trucks()
    {
        return $this->belongsToMany(Truck::class, 'charge_truck');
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

    public function production()
    {
        return $this->hasOne(Production::class);
    }

    public function qualityControls()
    {
        return $this->hasMany(QualityControl::class, 'charge_id');
    }

    public function qualityControl()
    {
        return $this->hasOne(QualityControl::class, 'charge_id')->latestOfMany();
    }

    public function supplierInvoice()
    {
        return $this->belongsTo(SupplierInvoice::class, 'invoice_id');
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

    /**
     * Recalculate total_weight, total_weight_invoice, total_price, tva_amount and total_ttc
     * based on active detail charges (explicitly resetting totals to 0 when all details are removed).
     */
    public function recalculateTotals(): bool
    {
        $activeDetails = $this->detailCharges()->whereNull('deleted_at')->get();

        $sumWeight = $activeDetails->isEmpty() ? 0.0 : round((float) $activeDetails->sum('weight'), 2);
        $sumWeightInvoice = $activeDetails->isEmpty() ? 0.0 : round((float) $activeDetails->sum(function ($dc) {
            return $dc->weight_invoice !== null ? (float) $dc->weight_invoice : (float) $dc->weight;
        }), 2);
        $sumPrice = $activeDetails->isEmpty() ? 0.0 : round((float) $activeDetails->sum('total_price'), 2);

        $dirty = false;
        if ($this->total_weight === null || abs((float) $this->total_weight - $sumWeight) > 0.009) {
            $this->total_weight = $sumWeight;
            $dirty = true;
        }
        if (Schema::hasColumn('charges', 'total_weight_invoice')) {
            if ($this->total_weight_invoice === null || abs((float) $this->total_weight_invoice - $sumWeightInvoice) > 0.009) {
                $this->total_weight_invoice = $sumWeightInvoice;
                $dirty = true;
            }
        }
        if ($this->total_price === null || abs((float) $this->total_price - $sumPrice) > 0.009) {
            $this->total_price = $sumPrice;
            $dirty = true;
        }

        if (Schema::hasColumn('charges', 'tva_amount') && Schema::hasColumn('charges', 'total_ttc')) {
            $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
                $sumPrice,
                'charge',
                'local',
                $this->tva_rate !== null ? (float) $this->tva_rate : null
            );

            if ($this->tva_rate === null || abs((float) $this->tva_rate - (float) $tax['tva_rate']) > 0.009) {
                $this->tva_rate = $tax['tva_rate'];
                $dirty = true;
            }
            if ($this->tva_amount === null || abs((float) $this->tva_amount - (float) $tax['tva_amount']) > 0.009) {
                $this->tva_amount = $tax['tva_amount'];
                $dirty = true;
            }
            if ($this->total_ttc === null || abs((float) $this->total_ttc - (float) $tax['total_ttc']) > 0.009) {
                $this->total_ttc = $tax['total_ttc'];
                $dirty = true;
            }
        }

        return $dirty ? $this->save() : false;
    }
}
