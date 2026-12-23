<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

class WarehouseBalance extends Model
{
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        $recalc = function (WarehouseBalance $balance) {
            if ($balance->warehouse) {
                $balance->warehouse->recalculateTotalWeight();
            }
        };

        static::creating(function (WarehouseBalance $balance) {
            if ($balance->stockable_type && str_contains($balance->stockable_type, 'FishType')) {
                $wap = FishTypeWap::getWapForFishType($balance->stockable_id, $balance->warehouse_id, $balance->date ?? now());
                if ($wap !== null) {
                    $balance->unit_price = $wap;
                    $balance->total_price = round($wap * (float)$balance->total_weight, 2);
                }
            }
        });

        static::created(function (WarehouseBalance $balance) use ($recalc) {
            $recalc($balance);
            \App\Models\WarehouseStockReset::applyResetToBalance($balance);
        });
        static::updated($recalc);
        static::saved(fn () => \App\Services\WarehouseCacheService::bumpVersion());
        static::deleted(function (WarehouseBalance $balance) {
            // After delete, warehouse relation may still be loaded
            $warehouse = Warehouse::find($balance->warehouse_id);
            if ($warehouse) {
                $warehouse->recalculateTotalWeight();
            }
            \App\Services\WarehouseCacheService::bumpVersion();
        });
        static::restored(fn () => \App\Services\WarehouseCacheService::bumpVersion());
    }

    public const BON_STATUS_RESOLVED = 'resolved';
    public const BON_STATUS_LEGACY_DUPLICATE = 'legacy_duplicate';
    public const BON_STATUS_UNRESOLVED_MISSING = 'unresolved_missing';

    protected $fillable = [
        'warehouse_id', 'stockable_type', 'stockable_id',
        'reception_tracking_number', 'entry_bon', 'bon_uniqueness_key', 'bon_resolution_status',
        'warehouse_operation',
        'date', 'total_weight', 'remaining_weight',
        'total_price', 'unit_price', 'package_count', 'package_type_id',
        'supplier_name', 'origin_name', 'fishery_name', 'client_name',
        'source_type', 'source_id', 'is_finished',
        'lock_version', 'input_lot_links', 'created_by',
    ];

    protected $casts = [
        'date' => 'date',
        'total_weight' => 'decimal:2',
        'remaining_weight' => 'decimal:2',
        'total_price' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'package_count' => 'decimal:2',
        'is_finished' => 'boolean',
        'lock_version' => 'integer',
        'input_lot_links' => 'array',
        'created_by' => 'integer',
    ];

    protected $appends = ['wap', 'effective_total_price', 'clean_stockable_type', 'clean_source_type', 'article_name', 'lot_number'];

    public static function normalizeBon(?string $bon): ?string
    {
        if ($bon === null) {
            return null;
        }

        $raw = trim($bon);
        if ($raw === '' || $raw === '-' || $raw === '[]' || $raw === '""' || $raw === "''") {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $filtered = array_values(array_filter(array_map(
                static fn ($v) => trim((string) $v),
                $decoded
            ), static fn (string $v) => $v !== '' && $v !== '-'));

            if (empty($filtered)) {
                return null;
            }

            $raw = implode(', ', $filtered);
        } else {
            $raw = trim(str_replace(['[', ']', '"', "'", '\\'], '', $raw));
        }

        $raw = preg_replace('/\s+/', ' ', $raw) ?? $raw;
        $raw = trim($raw);

        if ($raw === '' || $raw === '-') {
            return null;
        }

        return mb_substr($raw, 0, 120);
    }

    public static function normalizeStockableType(string $type): string
    {
        $raw = trim($type);
        $short = ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $raw), '\\/');
        if (strcasecmp($short, 'FishType') === 0 || str_contains($short, 'FishType')) {
            return 'FishType';
        }
        if (strcasecmp($short, 'GuanoType') === 0 || str_contains($short, 'GuanoType')) {
            return 'GuanoType';
        }
        if (strcasecmp($short, 'PackageType') === 0 || str_contains($short, 'PackageType')) {
            return 'PackageType';
        }
        return $short !== '' ? $short : $raw;
    }

    public static function buildBonUniquenessKey(
        int $warehouseId,
        string $stockableType,
        int $stockableId,
        string $entryBon
    ): string {
        $cleanType = self::normalizeStockableType($stockableType);
        $normalizedBon = mb_strtoupper(trim($entryBon), 'UTF-8');

        return "{$warehouseId}:{$cleanType}:{$stockableId}:{$normalizedBon}";
    }

    public function getLotNumberAttribute(): string
    {
        $normalized = self::normalizeBon($this->entry_bon ?: $this->reception_tracking_number);
        return $normalized ?? '-';
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function stockable()
    {
        return $this->morphTo();
    }

    public function packageType()
    {
        return $this->belongsTo(PackageType::class);
    }

    public function operations()
    {
        return $this->hasMany(WarehouseBalanceOperation::class);
    }

    public function movements()
    {
        return $this->hasMany(StockLotMovement::class, 'warehouse_balance_id')
            ->orderBy('movement_date', 'asc')
            ->orderBy('id', 'asc');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Recalculate remaining weight and package count from operations and update is_finished.
     */
    public function recalculateRemaining(): void
    {
        $nonResetOutWeight = (float) $this->operations()
            ->where('source_type', '!=', 'WarehouseStockReset')
            ->sum('weight');

        $resetOp = $this->operations()
            ->where('source_type', 'WarehouseStockReset')
            ->first();

        if ($resetOp) {
            $remainingBeforeReset = max(0, (float) $this->total_weight - $nonResetOutWeight);
            $nonResetOutPkgs = (float) $this->operations()
                ->where('source_type', '!=', 'WarehouseStockReset')
                ->sum('package_count');
            $remainingPkgsBeforeReset = max(0, (float) $this->package_count - $nonResetOutPkgs);

            if (abs((float) $resetOp->weight - $remainingBeforeReset) > 0.001 || abs((float) $resetOp->package_count - $remainingPkgsBeforeReset) > 0.001) {
                $resetOp->weight = $remainingBeforeReset;
                $resetOp->package_count = $remainingPkgsBeforeReset;
                $unitP = (float) ($this->unit_price ?? 0);
                $resetOp->total_price = round($unitP * $remainingBeforeReset, 2);
                $resetOp->saveQuietly();
            }
        }

        $totalOutWeight = (float) $this->operations()->sum('weight');
        $this->remaining_weight = max(0, (float) $this->total_weight - $totalOutWeight);

        if ($this->isPackageType() || ((float) $this->total_weight <= 0 && (float) $this->package_count > 0)) {
            $totalOutPackages = (float) $this->operations()->sum('package_count');
            $remainingPackages = max(0, (float) $this->package_count - $totalOutPackages);
            $this->is_finished = ($remainingPackages <= 0);
        } else {
            $this->is_finished = ($this->remaining_weight <= 0);
        }

        $this->save();
        \App\Services\WarehouseCacheService::bumpVersion();
    }

    public function isPackageType(): bool
    {
        return $this->clean_stockable_type === 'PackageType';
    }

    /**
     * Get WAP from parameters/fish-management WAP Configuration for FishType,
     * or fall back to historical unit_price / total_price for GuanoType & PackageType.
     */
    public function getWapAttribute(): float
    {
        $cleanType = $this->clean_stockable_type;
        if ($cleanType === 'FishType') {
            $wapConfig = FishTypeWap::getWapForFishType($this->stockable_id, $this->warehouse_id, $this->date ?? now());
            if ($wapConfig !== null) {
                return (float) $wapConfig;
            }
            return 0.0;
        }

        if (in_array($cleanType, ['GuanoType', 'PackageType'], true)) {
            $unitPrice = (float) ($this->unit_price ?? 0);
            if ($unitPrice > 0) {
                return round($unitPrice, 2);
            }
            $totalPrice = (float) ($this->total_price ?? 0);
            $denom = (float) $this->total_weight > 0 ? (float) $this->total_weight : (float) $this->package_count;
            if ($totalPrice > 0 && $denom > 0) {
                return round($totalPrice / $denom, 2);
            }
        }

        return 0.0;
    }

    /**
     * Get effective total price: WAP Configuration for FishType,
     * or historical valuation fallback for GuanoType & PackageType.
     */
    public function getEffectiveTotalPriceAttribute(): float
    {
        $cleanType = $this->clean_stockable_type;
        if ($cleanType === 'FishType') {
            $wap = $this->wap;
            if ($wap > 0 && (float) $this->remaining_weight > 0) {
                return round($wap * (float) $this->remaining_weight, 2);
            }
            return 0.0;
        }

        if (in_array($cleanType, ['GuanoType', 'PackageType'], true)) {
            $remainingUnits = (float) $this->remaining_weight;
            $initialUnits = (float) $this->total_weight;

            if ($cleanType === 'PackageType' && $remainingUnits <= 0 && (float) $this->package_count > 0) {
                $outPackages = $this->relationLoaded('operations')
                    ? (float) $this->operations->sum('package_count')
                    : (float) $this->operations()->sum('package_count');
                $remainingUnits = max(0.0, (float) $this->package_count - $outPackages);
                $initialUnits = (float) $this->package_count;
            }

            if ($remainingUnits <= 0) {
                return 0.0;
            }

            $unitPrice = (float) ($this->unit_price ?? 0);
            if ($unitPrice > 0) {
                return round($unitPrice * $remainingUnits, 2);
            }

            $totalPrice = (float) ($this->total_price ?? 0);
            if ($totalPrice > 0 && $initialUnits > 0) {
                return round(($totalPrice / $initialUnits) * $remainingUnits, 2);
            }
        }

        return 0.0;
    }

    public function getCleanStockableTypeAttribute(): string
    {
        $st = $this->stockable_type ?? '';
        if (str_contains($st, 'FishType')) return 'FishType';
        if (str_contains($st, 'GuanoType')) return 'GuanoType';
        if (str_contains($st, 'PackageType')) return 'PackageType';
        return class_basename($st) ?: 'Other';
    }

    public function getCleanSourceTypeAttribute(): string
    {
        $st = $this->source_type ?? '';
        if (str_contains($st, 'Production')) return 'Production';
        if (str_contains($st, 'Charge')) return 'Charge';
        if (str_contains($st, 'Transfer')) return 'WarehouseTransfer';
        if (str_contains($st, 'Inventory')) return 'Inventory';
        if (str_contains($st, 'Shipping')) return 'Shipping';
        return class_basename($st) ?: 'Manual';
    }

    public function getArticleNameAttribute(): string
    {
        $s = $this->stockable;
        if (!$s) return '#' . ($this->stockable_id ?? '?');
        return $s->name ?? $s->name_fr ?? $s->name_en ?? $s->name_es ?? ('#' . $this->stockable_id);
    }
}
