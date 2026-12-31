<?php

namespace App\Models;

use App\Services\WarehouseCacheService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class PackageTypePrice extends Model
{
    use HasFactory, SoftDeletes;

    public const VALID_PRICE_FIELDS = [
        'purchase_unit_price',
        'selling_unit_price',
        'production_unit_price',
    ];

    protected $fillable = [
        'package_type_id',
        'date_start',
        'date_end',
        'purchase_unit_price',
        'selling_unit_price',
        'production_unit_price',
        'is_readonly',
        'notes',
    ];

    protected $casts = [
        'package_type_id' => 'integer',
        'date_start' => 'date:Y-m-d',
        'date_end' => 'date:Y-m-d',
        'purchase_unit_price' => 'float',
        'selling_unit_price' => 'float',
        'production_unit_price' => 'float',
        'is_readonly' => 'boolean',
    ];

    protected $attributes = [
        'is_readonly' => false,
    ];

    protected $appends = ['is_ongoing'];

    protected static ?Collection $cachedRules = null;

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            static::clearCachedRules();
            WarehouseCacheService::bumpVersion();
        };

        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    public static function clearCachedRules(): void
    {
        static::$cachedRules = null;
    }

    public static function getAllRulesCached(): Collection
    {
        if (static::$cachedRules !== null) {
            return static::$cachedRules;
        }

        try {
            if (!Schema::hasTable('package_type_prices')) {
                return collect();
            }
        } catch (\Throwable) {
            return collect();
        }

        return static::$cachedRules = static::query()
            ->orderBy('date_start', 'desc')
            ->orderBy('id', 'desc')
            ->get();
    }

    public function getIsOngoingAttribute(): bool
    {
        return $this->date_end === null;
    }

    public function packageType(): BelongsTo
    {
        return $this->belongsTo(PackageType::class);
    }

    /**
     * Resolve the active PackageTypePrice rule from a preloaded collection for a given
     * package type, date (YYYY-MM-DD), and price role field.
     *
     * Precedence:
     *   1. Dated active rules (`date_end !== null` AND `date_start <= $dateYmd <= date_end`)
     *      strictly beat ongoing active rules (`date_end === null` AND `date_start <= $dateYmd`).
     *   2. Within each tier, highest `date_start`, then highest `id`.
     *   3. Rules with `$rule->{$field} === null` are skipped so a partial dated override
     *      still inherits other price roles from an active ongoing baseline.
     */
    public static function resolveRuleFromCollection(
        Collection $rules,
        int $packageTypeId,
        ?string $dateYmd,
        string $field
    ): ?self {
        if (
            $packageTypeId <= 0
            || $rules->isEmpty()
            || !in_array($field, self::VALID_PRICE_FIELDS, true)
        ) {
            return null;
        }

        $dateStr = ($dateYmd !== null && trim((string) $dateYmd) !== '')
            ? substr(trim((string) $dateYmd), 0, 10)
            : now()->toDateString();

        $bestDated = null;
        $bestDatedStart = '';
        $bestDatedId = -1;

        $bestOngoing = null;
        $bestOngoingStart = '';
        $bestOngoingId = -1;

        foreach ($rules as $rule) {
            if (!$rule instanceof self) {
                continue;
            }
            if ((int) $rule->package_type_id !== $packageTypeId) {
                continue;
            }
            if ($rule->deleted_at !== null) {
                continue;
            }
            if ($rule->{$field} === null) {
                continue;
            }

            $ruleStart = $rule->date_start instanceof \DateTimeInterface
                ? $rule->date_start->format('Y-m-d')
                : substr((string) ($rule->date_start ?? ''), 0, 10);

            if ($ruleStart === '' || $ruleStart > $dateStr) {
                continue;
            }

            $ruleId = (int) ($rule->id ?? 0);

            if ($rule->date_end !== null) {
                $ruleEnd = $rule->date_end instanceof \DateTimeInterface
                    ? $rule->date_end->format('Y-m-d')
                    : substr((string) $rule->date_end, 0, 10);

                if ($ruleEnd === '' || $ruleEnd < $dateStr) {
                    continue;
                }

                if (
                    $bestDated === null
                    || $ruleStart > $bestDatedStart
                    || ($ruleStart === $bestDatedStart && $ruleId > $bestDatedId)
                ) {
                    $bestDated = $rule;
                    $bestDatedStart = $ruleStart;
                    $bestDatedId = $ruleId;
                }
            } else {
                if (
                    $bestOngoing === null
                    || $ruleStart > $bestOngoingStart
                    || ($ruleStart === $bestOngoingStart && $ruleId > $bestOngoingId)
                ) {
                    $bestOngoing = $rule;
                    $bestOngoingStart = $ruleStart;
                    $bestOngoingId = $ruleId;
                }
            }
        }

        return $bestDated ?? $bestOngoing;
    }
}
