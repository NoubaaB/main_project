<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FishTypeWap extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'fish_type_id',
        'warehouse_id',
        'date_start',
        'date_end',
        'wap',
    ];

    protected $casts = [
        'fish_type_id' => 'integer',
        'warehouse_id' => 'integer',
        'date_start' => 'date:Y-m-d',
        'date_end' => 'date:Y-m-d',
        'wap' => 'decimal:2',
    ];

    protected $appends = ['is_ongoing', 'scope'];

    protected static ?\Illuminate\Support\Collection $cachedRules = null;

    /**
     * Per-process cache of warehouse stock_type keyed by warehouse_id to eliminate N+1 queries.
     *
     * @var array<int, string>
     */
    protected static array $warehouseStockTypes = [];

    protected static function booted()
    {
        $invalidate = function () {
            static::clearCachedRules();
            \App\Services\WarehouseCacheService::bumpVersion();
        };

        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    public static function clearCachedRules(): void
    {
        static::$cachedRules = null;
        static::$warehouseStockTypes = [];
    }

    public static function clearWarehouseStockTypesCache(): void
    {
        static::$warehouseStockTypes = [];
    }

    public function getIsOngoingAttribute(): bool
    {
        return $this->date_end === null;
    }

    public function getScopeAttribute(): string
    {
        return $this->warehouse_id === null ? 'global' : 'chamber';
    }

    public function fishType()
    {
        return $this->belongsTo(FishType::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Resolve the best matching WAP rule for a fish type, optional warehouse, reference date, and valuation mode.
     *
     * Priority:
     * 1. Chamber-specific rule (`warehouse_id === $warehouseId`)
     * 2. Global Company Stock rule (`warehouse_id === null`) when $includeGlobal is true
     * Within each scope, rules are ordered by `date_start DESC, id DESC`.
     */
    public static function resolveRuleForFishType(
        $fishTypeId,
        $warehouseId,
        $date,
        string $valuationMode = 'auto',
        ?bool $includeGlobal = null
    ): ?self {
        if (!$fishTypeId || !$date || $valuationMode === 'historical') {
            return null;
        }

        if (static::$cachedRules === null) {
            static::$cachedRules = static::orderBy('date_start', 'desc')->orderBy('id', 'desc')->get();
        }

        if ($includeGlobal === null) {
            if ($warehouseId === null) {
                $includeGlobal = true;
            } else {
                $whIdInt = (int) $warehouseId;
                if (!array_key_exists($whIdInt, static::$warehouseStockTypes)) {
                    $whStockType = Warehouse::withTrashed()->where('id', $whIdInt)->value('stock_type');
                    static::$warehouseStockTypes[$whIdInt] = Warehouse::normalizeStockType($whStockType);
                }
                $whType = static::$warehouseStockTypes[$whIdInt];
                if ($whType === Warehouse::STOCK_TYPE_SPARE_PARTS) {
                    return null;
                }
                $includeGlobal = ($whType === Warehouse::STOCK_TYPE_COMPANY);
            }
        }

        return static::resolveRuleFromCollection(
            static::$cachedRules,
            (int) $fishTypeId,
            $warehouseId !== null ? (int) $warehouseId : null,
            $date,
            $valuationMode,
            $includeGlobal
        );
    }

    /**
     * Evaluate a preloaded collection of FishTypeWap rules (ordered date_start DESC, id DESC).
     *
     * Precedence in 'auto' mode:
     *   1. Chamber dated   (warehouse_id === $warehouseId, date_end !== null, date_start <= refDate <= date_end)
     *   2. Chamber ongoing (warehouse_id === $warehouseId, date_end === null, date_start <= refDate)
     *   3. Global dated    (warehouse_id === null,         date_end !== null, date_start <= refDate <= date_end)
     *   4. Global ongoing  (warehouse_id === null,         date_end === null, date_start <= refDate)
     */
    public static function resolveRuleFromCollection(
        \Illuminate\Support\Collection $rules,
        int $fishTypeId,
        ?int $warehouseId,
        $date,
        string $valuationMode = 'auto',
        bool $includeGlobal = true
    ): ?self {
        if ($rules->isEmpty() || !$fishTypeId || !$date || $valuationMode === 'historical') {
            return null;
        }

        $dateStr = is_string($date) ? substr($date, 0, 10) : $date->format('Y-m-d');
        $mode = in_array($valuationMode, ['auto', 'ongoing', 'dated', 'historical'], true) ? $valuationMode : 'auto';

        $isActiveDated = function ($rule) use ($fishTypeId, $dateStr): bool {
            if ((int) $rule->fish_type_id !== $fishTypeId || $rule->date_end === null) {
                return false;
            }
            $ruleStart = is_string($rule->date_start)
                ? substr($rule->date_start, 0, 10)
                : ($rule->date_start?->format('Y-m-d') ?? '');
            $ruleEnd = is_string($rule->date_end)
                ? substr($rule->date_end, 0, 10)
                : ($rule->date_end?->format('Y-m-d') ?? '');
            return $ruleStart !== '' && $ruleStart <= $dateStr && $ruleEnd >= $dateStr;
        };

        $isActiveOngoing = function ($rule) use ($fishTypeId, $dateStr): bool {
            if ((int) $rule->fish_type_id !== $fishTypeId || $rule->date_end !== null) {
                return false;
            }
            $ruleStart = is_string($rule->date_start)
                ? substr($rule->date_start, 0, 10)
                : ($rule->date_start?->format('Y-m-d') ?? '');
            return $ruleStart !== '' && $ruleStart <= $dateStr;
        };

        $findChamberDated = fn () => $warehouseId !== null
            ? $rules->first(fn ($r) => $r->warehouse_id !== null && (int) $r->warehouse_id === $warehouseId && $isActiveDated($r))
            : null;
        $findChamberOngoing = fn () => $warehouseId !== null
            ? $rules->first(fn ($r) => $r->warehouse_id !== null && (int) $r->warehouse_id === $warehouseId && $isActiveOngoing($r))
            : null;
        $findGlobalDated = fn () => $includeGlobal
            ? $rules->first(fn ($r) => $r->warehouse_id === null && $isActiveDated($r))
            : null;
        $findGlobalOngoing = fn () => $includeGlobal
            ? $rules->first(fn ($r) => $r->warehouse_id === null && $isActiveOngoing($r))
            : null;

        if ($mode === 'ongoing') {
            return $findChamberOngoing() ?? $findGlobalOngoing();
        }

        if ($mode === 'dated') {
            return $findChamberDated() ?? $findGlobalDated();
        }

        // 'auto'
        return $findChamberDated()
            ?? $findChamberOngoing()
            ?? $findGlobalDated()
            ?? $findGlobalOngoing();
    }

    /**
     * Find matching WAP for a fish type, warehouse (nullable for global company rules), and date.
     */
    public static function getWapForFishType(
        $fishTypeId,
        $warehouseId,
        $date,
        string $valuationMode = 'auto',
        ?bool $includeGlobal = null
    ): ?float {
        $record = static::resolveRuleForFishType($fishTypeId, $warehouseId, $date, $valuationMode, $includeGlobal);
        return $record ? (float) $record->wap : null;
    }
}
