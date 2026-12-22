<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One-shot deterministic threshold reminder targeting a specific Charge or any Charge (global).
 */
class ChargeReminder extends Model
{
    use HasFactory, SoftDeletes;

    public const METRIC_WEIGHT = 'total_weight';
    public const METRIC_PRICE_HT = 'total_price';
    public const METRIC_PRICE_TTC = 'total_ttc';

    public const METRICS = [
        self::METRIC_WEIGHT,
        self::METRIC_PRICE_HT,
        self::METRIC_PRICE_TTC,
    ];

    public const OPERATOR_GTE = '>=';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_TRIGGERED = 'triggered';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_TRIGGERED,
        self::STATUS_CANCELLED,
    ];

    protected $table = 'charge_reminders';

    protected $fillable = [
        'user_id',
        'charge_id',
        'metric',
        'operator',
        'threshold_value',
        'status',
        'triggered_charge_id',
        'triggered_value',
        'triggered_at',
        'last_notified_at',
        'suppressed_reason',
        'created_via',
        'natural_prompt',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'charge_id' => 'integer',
            'threshold_value' => 'float',
            'triggered_charge_id' => 'integer',
            'triggered_value' => 'float',
            'triggered_at' => 'datetime',
            'last_notified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(Charge::class, 'charge_id');
    }

    public function triggeredCharge(): BelongsTo
    {
        return $this->belongsTo(Charge::class, 'triggered_charge_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeForUser(Builder $query, int|User $user): Builder
    {
        $userId = $user instanceof User ? (int) $user->id : $user;

        return $query->where('user_id', $userId);
    }

    /**
     * Extract the deterministic current metric value from a Charge record.
     * Returns null when total_ttc (or target metric) is null so unset TTC never false-triggers.
     */
    public function currentValueFor(Charge $charge): ?float
    {
        return match ($this->metric) {
            self::METRIC_WEIGHT => $charge->total_weight !== null ? round((float) $charge->total_weight, 2) : null,
            self::METRIC_PRICE_HT => $charge->total_price !== null ? round((float) $charge->total_price, 2) : null,
            self::METRIC_PRICE_TTC => $charge->total_ttc !== null ? round((float) $charge->total_ttc, 2) : null,
            default => null,
        };
    }

    /**
     * Deterministically evaluate whether an active non-trashed Charge crosses this reminder's threshold.
     */
    public function isThresholdReached(Charge $charge): bool
    {
        if ($charge->trashed()) {
            return false;
        }

        if ($this->operator !== self::OPERATOR_GTE) {
            return false;
        }

        $threshold = round((float) $this->threshold_value, 2);
        if ($threshold <= 0.0) {
            return false;
        }

        $actual = $this->currentValueFor($charge);
        if ($actual === null) {
            return false;
        }

        return round($actual, 2) >= $threshold;
    }

    public function metricUnit(): string
    {
        return $this->metric === self::METRIC_WEIGHT ? 'kg' : 'MAD';
    }

    /**
     * Serialize this reminder and optional charge summaries for API responses and real-time broadcasts.
     *
     * @return array<string, mixed>
     */
    public function toClientPayload(?Charge $prefetchedCharge = null): array
    {
        $chargeModel = $prefetchedCharge;
        if ($chargeModel === null && $this->charge_id !== null) {
            $chargeModel = $this->relationLoaded('charge') ? $this->charge : $this->charge()->first();
        }

        $triggeredChargeModel = null;
        if ($this->triggered_charge_id !== null) {
            if ($prefetchedCharge !== null && (int) $prefetchedCharge->id === (int) $this->triggered_charge_id) {
                $triggeredChargeModel = $prefetchedCharge;
            } else {
                $triggeredChargeModel = $this->relationLoaded('triggeredCharge')
                    ? $this->triggeredCharge
                    : $this->triggeredCharge()->first();
            }
        }

        return [
            'id' => (int) $this->id,
            'user_id' => (int) $this->user_id,
            'charge_id' => $this->charge_id !== null ? (int) $this->charge_id : null,
            'scope' => $this->charge_id === null ? 'global' : 'specific',
            'metric' => (string) $this->metric,
            'operator' => (string) ($this->operator ?: self::OPERATOR_GTE),
            'threshold_value' => round((float) $this->threshold_value, 2),
            'unit' => $this->metricUnit(),
            'status' => (string) $this->status,
            'triggered_charge_id' => $this->triggered_charge_id !== null ? (int) $this->triggered_charge_id : null,
            'triggered_value' => $this->triggered_value !== null ? round((float) $this->triggered_value, 2) : null,
            'triggered_at' => $this->triggered_at?->toIso8601String(),
            'last_notified_at' => $this->last_notified_at?->toIso8601String(),
            'suppressed_reason' => $this->suppressed_reason,
            'created_via' => (string) ($this->created_via ?: 'ai_chat'),
            'natural_prompt' => $this->natural_prompt,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'charge' => $chargeModel ? [
                'id' => (int) $chargeModel->id,
                'date' => $chargeModel->date ? $chargeModel->date->format('Y-m-d') : null,
                'reception_tracking_number' => $chargeModel->reception_tracking_number,
                'total_weight' => $chargeModel->total_weight !== null ? round((float) $chargeModel->total_weight, 2) : null,
                'total_price' => $chargeModel->total_price !== null ? round((float) $chargeModel->total_price, 2) : null,
                'total_ttc' => $chargeModel->total_ttc !== null ? round((float) $chargeModel->total_ttc, 2) : null,
                'current_value' => $this->currentValueFor($chargeModel),
            ] : null,
            'triggered_charge' => $triggeredChargeModel ? [
                'id' => (int) $triggeredChargeModel->id,
                'date' => $triggeredChargeModel->date ? $triggeredChargeModel->date->format('Y-m-d') : null,
                'reception_tracking_number' => $triggeredChargeModel->reception_tracking_number,
                'total_weight' => $triggeredChargeModel->total_weight !== null ? round((float) $triggeredChargeModel->total_weight, 2) : null,
                'total_price' => $triggeredChargeModel->total_price !== null ? round((float) $triggeredChargeModel->total_price, 2) : null,
                'total_ttc' => $triggeredChargeModel->total_ttc !== null ? round((float) $triggeredChargeModel->total_ttc, 2) : null,
            ] : null,
        ];
    }
}
