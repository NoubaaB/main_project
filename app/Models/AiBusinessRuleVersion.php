<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class AiBusinessRuleVersion extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUPERSEDED = 'superseded';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_SUPERSEDED,
        self::STATUS_REJECTED,
        self::STATUS_ARCHIVED,
    ];

    public const EXECUTABLE_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SUPERSEDED,
    ];

    public const ROUND_HALF_UP = 'half_up';
    public const ROUND_HALF_DOWN = 'half_down';
    public const ROUND_CEIL = 'ceil';
    public const ROUND_FLOOR = 'floor';
    public const ROUND_TRUNCATE = 'truncate';

    public const ROUNDING_MODES = [
        self::ROUND_HALF_UP,
        self::ROUND_HALF_DOWN,
        self::ROUND_CEIL,
        self::ROUND_FLOOR,
        self::ROUND_TRUNCATE,
    ];

    public const ZERO_DENOM_CANNOT_CALCULATE = 'cannot_calculate';
    public const ZERO_DENOM_RETURN_ZERO = 'return_zero';
    public const ZERO_DENOM_RETURN_NULL = 'return_null';

    public const ZERO_DENOMINATOR_POLICIES = [
        self::ZERO_DENOM_CANNOT_CALCULATE,
        self::ZERO_DENOM_RETURN_ZERO,
        self::ZERO_DENOM_RETURN_NULL,
    ];

    public const NULL_EXPLICIT_WARNING = 'explicit_warning';
    public const NULL_TREAT_AS_ZERO = 'treat_as_zero';
    public const NULL_MISSING_REFUSES = 'missing_refuses';
    public const NULL_EXCLUDE = 'exclude';

    public const NULL_POLICIES = [
        self::NULL_EXPLICIT_WARNING,
        self::NULL_TREAT_AS_ZERO,
        self::NULL_MISSING_REFUSES,
        self::NULL_EXCLUDE,
    ];

    private const IMMUTABLE_APPROVED_FIELDS = [
        'rule_id',
        'version_number',
        'name_fr',
        'name_en',
        'name_es',
        'name_ar',
        'description_fr',
        'description_en',
        'description_es',
        'keywords',
        'formula_ast',
        'formula_human_fr',
        'formula_human_en',
        'formula_human_es',
        'variables',
        'allowed_filters',
        'unit',
        'precision',
        'rounding_mode',
        'zero_denominator_policy',
        'null_policy',
        'effective_from',
        'supersedes_version_id',
        'change_reason',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'immutable_hash',
        'deleted_at',
    ];

    protected $table = 'ai_business_rule_versions';

    protected $fillable = [
        'rule_id',
        'version_number',
        'status',
        'name_fr',
        'name_en',
        'name_es',
        'name_ar',
        'description_fr',
        'description_en',
        'description_es',
        'keywords',
        'formula_ast',
        'formula_human_fr',
        'formula_human_en',
        'formula_human_es',
        'variables',
        'allowed_filters',
        'unit',
        'precision',
        'rounding_mode',
        'zero_denominator_policy',
        'null_policy',
        'effective_from',
        'effective_to',
        'supersedes_version_id',
        'change_reason',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'immutable_hash',
    ];

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'unit' => '%',
        'precision' => 2,
        'rounding_mode' => self::ROUND_HALF_UP,
        'zero_denominator_policy' => self::ZERO_DENOM_CANNOT_CALCULATE,
        'null_policy' => self::NULL_EXPLICIT_WARNING,
    ];

    protected function casts(): array
    {
        return [
            'rule_id' => 'integer',
            'version_number' => 'integer',
            'keywords' => 'array',
            'formula_ast' => 'array',
            'variables' => 'array',
            'allowed_filters' => 'array',
            'precision' => 'integer',
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
            'supersedes_version_id' => 'integer',
            'created_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'rejected_by' => 'integer',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            $originalStatus = (string) $version->getOriginal('status');
            $originalApprovedAt = $version->getOriginal('approved_at');
            $isApprovedOrImmutable = in_array($originalStatus, self::EXECUTABLE_STATUSES, true)
                || $originalApprovedAt !== null;

            if (!$isApprovedOrImmutable) {
                return;
            }

            foreach (self::IMMUTABLE_APPROVED_FIELDS as $field) {
                if ($version->isDirty($field)) {
                    throw new LogicException(
                        "AiBusinessRuleVersion field '{$field}' is immutable once approved."
                    );
                }
            }

            if ($version->isDirty('effective_to')) {
                $closingActive = $originalStatus === self::STATUS_ACTIVE
                    && in_array((string) $version->status, [self::STATUS_SUPERSEDED, self::STATUS_ARCHIVED], true);

                if (!$closingActive) {
                    throw new LogicException(
                        "AiBusinessRuleVersion field 'effective_to' can only be set during active -> superseded/archived transition."
                    );
                }
            }

            if ($version->isDirty('status')) {
                $newStatus = (string) $version->status;
                $allowedTransitions = match ($originalStatus) {
                    self::STATUS_ACTIVE => [self::STATUS_SUPERSEDED, self::STATUS_ARCHIVED],
                    self::STATUS_SUPERSEDED => [self::STATUS_ARCHIVED],
                    default => [],
                };

                if (!in_array($newStatus, $allowedTransitions, true)) {
                    throw new LogicException(
                        "AiBusinessRuleVersion status cannot transition from '{$originalStatus}' to '{$newStatus}' once approved."
                    );
                }
            }
        });

        static::deleting(function (self $version): void {
            $originalStatus = (string) $version->getOriginal('status');
            $originalApprovedAt = $version->getOriginal('approved_at');

            if (
                in_array($originalStatus, [self::STATUS_ACTIVE, self::STATUS_SUPERSEDED, self::STATUS_ARCHIVED], true)
                || $originalApprovedAt !== null
            ) {
                throw new LogicException(
                    "AiBusinessRuleVersion cannot be deleted once approved or in status '{$originalStatus}'."
                );
            }
        });
    }

    public function scopeExecutable(Builder $query): Builder
    {
        return $query
            ->whereIn('status', self::EXECUTABLE_STATUSES)
            ->whereNotNull('approved_at');
    }

    public function scopeEffectiveForPeriod(
        Builder $query,
        DateTimeInterface|string|null $start = null,
        DateTimeInterface|string|null $end = null
    ): Builder {
        if ($start === null && $end === null) {
            return $query;
        }

        $effectiveStart = $start ?? $end;
        $effectiveEnd = $end ?? $start;

        $startDate = $effectiveStart instanceof DateTimeInterface
            ? $effectiveStart->format('Y-m-d')
            : Carbon::parse((string) $effectiveStart)->toDateString();

        $endDate = $effectiveEnd instanceof DateTimeInterface
            ? $effectiveEnd->format('Y-m-d')
            : Carbon::parse((string) $effectiveEnd)->toDateString();

        return $query
            ->where(function (Builder $q) use ($endDate): void {
                $q->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', $endDate);
            })
            ->where(function (Builder $q) use ($startDate): void {
                $q->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $startDate);
            });
    }

    public function isExecutable(): bool
    {
        return in_array($this->status, self::EXECUTABLE_STATUSES, true)
            && $this->approved_at !== null;
    }

    public function computeImmutableHash(): string
    {
        $effectiveFrom = $this->effective_from instanceof DateTimeInterface
            ? $this->effective_from->format('Y-m-d')
            : ($this->effective_from !== null ? Carbon::parse((string) $this->effective_from)->toDateString() : null);

        $canonical = self::canonicalizeValue([
            'rule_id' => (int) $this->rule_id,
            'version_number' => (int) $this->version_number,
            'formula_ast' => $this->formula_ast ?? [],
            'variables' => $this->variables ?? [],
            'allowed_filters' => $this->allowed_filters ?? [],
            'unit' => (string) $this->unit,
            'precision' => (int) $this->precision,
            'rounding_mode' => (string) $this->rounding_mode,
            'zero_denominator_policy' => (string) $this->zero_denominator_policy,
            'null_policy' => (string) $this->null_policy,
            'effective_from' => $effectiveFrom,
        ]);

        return hash(
            'sha256',
            json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    private static function canonicalizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalizeValue($item), $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalizeValue($v);
        }

        return $value;
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRule::class, 'rule_id');
    }

    public function supersedesVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_version_id');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(AiBusinessRuleAlias::class, 'rule_version_id');
    }

    public function tests(): HasMany
    {
        return $this->hasMany(AiBusinessRuleTest::class, 'rule_version_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AiBusinessRuleApproval::class, 'rule_version_id');
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(AiBusinessKnowledgeUsageLog::class, 'rule_version_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}
