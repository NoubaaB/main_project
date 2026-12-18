<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Deduplicated proactive AI alert produced by a read-only ERP monitor.
 */
class AiProactiveAlert extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_EXPIRED = 'expired';

    public const SEVERITY_INFO = 'info';
    public const SEVERITY_LOW = 'low';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_MEDIUM = 'medium';
    public const SEVERITY_HIGH = 'high';
    public const SEVERITY_CRITICAL = 'critical';

    public const CATEGORY_LOW_SPARE_PARTS = 'low_spare_parts';
    public const CATEGORY_OVERDUE_INVOICES = 'overdue_invoices';
    public const CATEGORY_INVENTORY_DISCREPANCIES = 'inventory_discrepancies';
    public const CATEGORY_CHANGE_INTELLIGENCE = 'change_intelligence';

    /**
     * @return array<int, string>
     */
    public static function categories(): array
    {
        return [
            self::CATEGORY_LOW_SPARE_PARTS,
            self::CATEGORY_OVERDUE_INVOICES,
            self::CATEGORY_INVENTORY_DISCREPANCIES,
            self::CATEGORY_CHANGE_INTELLIGENCE,
        ];
    }

    protected $table = 'ai_proactive_alerts';

    protected $fillable = [
        'alert_uuid',
        'run_id',
        'monitor_key',
        'category',
        'severity',
        'required_permission',
        'module_key',
        'fingerprint',
        'title',
        'summary',
        'title_i18n_key',
        'summary_i18n_key',
        'i18n_params',
        'entity_type',
        'entity_id',
        'route_path',
        'metrics',
        'recommended_action',
        'proposal_id',
        'status',
        'occurrence_count',
        'first_detected_at',
        'last_detected_at',
        'cooldown_until',
        'resolved_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
        'occurrence_count' => 1,
    ];

    protected function casts(): array
    {
        return [
            'run_id' => 'integer',
            'i18n_params' => 'array',
            'entity_id' => 'integer',
            'metrics' => 'array',
            'recommended_action' => 'array',
            'proposal_id' => 'integer',
            'occurrence_count' => 'integer',
            'first_detected_at' => 'datetime',
            'last_detected_at' => 'datetime',
            'cooldown_until' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AiProactiveRun::class, 'run_id');
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(AiMutationProposal::class, 'proposal_id');
    }

    public function states(): HasMany
    {
        return $this->hasMany(AiProactiveAlertState::class, 'alert_id');
    }

    public function evaluation(): HasOne
    {
        return $this->hasOne(AiChangeEvaluation::class, 'ai_proactive_alert_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(AiAlertDelivery::class, 'ai_proactive_alert_id');
    }

    public function userState(int|User $user): HasOne
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $this->hasOne(AiProactiveAlertState::class, 'alert_id')
            ->where('user_id', $userId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isInCooldown(): bool
    {
        return $this->cooldown_until !== null && $this->cooldown_until->isFuture();
    }

    public function isChangeIntelligence(): bool
    {
        return $this->category === self::CATEGORY_CHANGE_INTELLIGENCE;
    }
}
