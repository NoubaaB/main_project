<?php

namespace App\Models;

use App\Services\WarehouseCacheService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class GuanoTypePrice extends Model
{
    use HasFactory, SoftDeletes;

    public const MODULE_CHARGE = 'charge';
    public const MODULE_PRODUCTION = 'production';
    public const MODULE_SHIPPING = 'shipping';

    public const VALID_MODULES = [
        self::MODULE_CHARGE,
        self::MODULE_PRODUCTION,
        self::MODULE_SHIPPING,
    ];

    protected $fillable = [
        'guano_type_id',
        'module',
        'category_ids',
        'date_start',
        'date_end',
        'unit_price',
        'is_readonly',
        'notes',
    ];

    protected $casts = [
        'guano_type_id' => 'integer',
        'category_ids' => 'array',
        'date_start' => 'date:Y-m-d',
        'date_end' => 'date:Y-m-d',
        'unit_price' => 'float',
        'is_readonly' => 'boolean',
    ];

    protected $appends = ['is_ongoing', 'scope'];

    protected static ?Collection $cachedRules = null;

    protected static function booted(): void
    {
        static::saving(static function (self $model): void {
            if (is_string($model->module)) {
                $model->module = strtolower(trim($model->module));
            }
            $model->category_ids = self::normalizeCategoryIds($model->category_ids);
        });

        $invalidate = static function (): void {
            static::clearCachedRules();
            WarehouseCacheService::bumpVersion();
        };

        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    /**
     * Normalize category_ids to null (global for module) or sorted unique positive int[].
     *
     * @param  mixed  $raw
     * @return array<int, int>|null
     */
    public static function normalizeCategoryIds(mixed $raw): ?array
    {
        if ($raw === null || $raw === '' || $raw === 'null') {
            return null;
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($raw) || empty($raw)) {
            return null;
        }

        $ids = [];
        foreach ($raw as $item) {
            if ($item === null || $item === '' || !is_numeric($item)) {
                continue;
            }
            $intVal = (int) $item;
            if ($intVal > 0) {
                $ids[$intVal] = $intVal;
            }
        }

        if (empty($ids)) {
            return null;
        }

        ksort($ids, SORT_NUMERIC);

        return array_values($ids);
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
            if (!Schema::hasTable('guano_type_prices')) {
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

    public function getScopeAttribute(): string
    {
        $ids = self::normalizeCategoryIds($this->category_ids);

        return empty($ids) ? 'global' : 'categories';
    }

    public function guanoType(): BelongsTo
    {
        return $this->belongsTo(GuanoType::class);
    }

    /**
     * Resolve the active GuanoTypePrice rule from a preloaded collection for a given
     * guano type, module ('charge' | 'production' | 'shipping'), optional category ID, and date (YYYY-MM-DD).
     *
     * Exact 4-tier precedence:
     *   1. Category-specific dated   ($categoryId > 0 && in_array($categoryId, $ruleCategoryIds, true) AND date_end !== null AND date_start <= date <= date_end)
     *   2. Category-specific ongoing ($categoryId > 0 && in_array($categoryId, $ruleCategoryIds, true) AND date_end === null AND date_start <= date)
     *   3. Global-module dated       (empty($ruleCategoryIds) AND date_end !== null AND date_start <= date <= date_end)
     *   4. Global-module ongoing     (empty($ruleCategoryIds) AND date_end === null AND date_start <= date)
     *
     * Tie-breaker within each tier: highest date_start, then highest id.
     */
    public static function resolveRuleFromCollection(
        Collection $rules,
        int $guanoTypeId,
        string $module,
        ?int $categoryId,
        \DateTimeInterface|string|null $dateYmd = null
    ): ?self {
        $normalizedModule = strtolower(trim($module));
        if (
            $guanoTypeId <= 0
            || $rules->isEmpty()
            || !in_array($normalizedModule, self::VALID_MODULES, true)
        ) {
            return null;
        }

        if ($dateYmd instanceof \DateTimeInterface) {
            $dateStr = $dateYmd->format('Y-m-d');
        } elseif ($dateYmd !== null && trim((string) $dateYmd) !== '') {
            $dateStr = substr(trim((string) $dateYmd), 0, 10);
        } else {
            $dateStr = now()->toDateString();
        }

        $catId = ($categoryId !== null && (int) $categoryId > 0) ? (int) $categoryId : null;

        $bestCatDated = null;
        $bestCatDatedStart = '';
        $bestCatDatedId = -1;

        $bestCatOngoing = null;
        $bestCatOngoingStart = '';
        $bestCatOngoingId = -1;

        $bestGlobalDated = null;
        $bestGlobalDatedStart = '';
        $bestGlobalDatedId = -1;

        $bestGlobalOngoing = null;
        $bestGlobalOngoingStart = '';
        $bestGlobalOngoingId = -1;

        foreach ($rules as $rule) {
            if (!$rule instanceof self) {
                continue;
            }
            if ((int) $rule->guano_type_id !== $guanoTypeId) {
                continue;
            }
            if (strtolower(trim((string) $rule->module)) !== $normalizedModule) {
                continue;
            }
            if ($rule->deleted_at !== null) {
                continue;
            }
            if ($rule->unit_price === null) {
                continue;
            }

            $ruleStart = $rule->date_start instanceof \DateTimeInterface
                ? $rule->date_start->format('Y-m-d')
                : substr(trim((string) ($rule->date_start ?? '')), 0, 10);

            if ($ruleStart === '' || $ruleStart > $dateStr) {
                continue;
            }

            $isDated = $rule->date_end !== null;
            if ($isDated) {
                $ruleEnd = $rule->date_end instanceof \DateTimeInterface
                    ? $rule->date_end->format('Y-m-d')
                    : substr(trim((string) $rule->date_end), 0, 10);

                if ($ruleEnd === '' || $ruleEnd < $dateStr) {
                    continue;
                }
            }

            $ruleCategoryIds = self::normalizeCategoryIds($rule->category_ids);
            $ruleId = (int) ($rule->id ?? 0);

            if (!empty($ruleCategoryIds)) {
                // Category-specific rule: only eligible when categoryId matches
                if ($catId === null || !in_array($catId, $ruleCategoryIds, true)) {
                    continue;
                }

                if ($isDated) {
                    if (
                        $bestCatDated === null
                        || $ruleStart > $bestCatDatedStart
                        || ($ruleStart === $bestCatDatedStart && $ruleId > $bestCatDatedId)
                    ) {
                        $bestCatDated = $rule;
                        $bestCatDatedStart = $ruleStart;
                        $bestCatDatedId = $ruleId;
                    }
                } else {
                    if (
                        $bestCatOngoing === null
                        || $ruleStart > $bestCatOngoingStart
                        || ($ruleStart === $bestCatOngoingStart && $ruleId > $bestCatOngoingId)
                    ) {
                        $bestCatOngoing = $rule;
                        $bestCatOngoingStart = $ruleStart;
                        $bestCatOngoingId = $ruleId;
                    }
                }
            } else {
                // Global-module rule (category_ids === null / empty)
                if ($isDated) {
                    if (
                        $bestGlobalDated === null
                        || $ruleStart > $bestGlobalDatedStart
                        || ($ruleStart === $bestGlobalDatedStart && $ruleId > $bestGlobalDatedId)
                    ) {
                        $bestGlobalDated = $rule;
                        $bestGlobalDatedStart = $ruleStart;
                        $bestGlobalDatedId = $ruleId;
                    }
                } else {
                    if (
                        $bestGlobalOngoing === null
                        || $ruleStart > $bestGlobalOngoingStart
                        || ($ruleStart === $bestGlobalOngoingStart && $ruleId > $bestGlobalOngoingId)
                    ) {
                        $bestGlobalOngoing = $rule;
                        $bestGlobalOngoingStart = $ruleStart;
                        $bestGlobalOngoingId = $ruleId;
                    }
                }
            }
        }

        return $bestCatDated
            ?? $bestCatOngoing
            ?? $bestGlobalDated
            ?? $bestGlobalOngoing;
    }
}
