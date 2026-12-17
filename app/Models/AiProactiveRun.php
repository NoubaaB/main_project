<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Audit record for a scheduled, event-driven, or manual proactive AI monitoring run.
 */
class AiProactiveRun extends Model
{
    use HasFactory;

    public const TRIGGER_SCHEDULED = 'scheduled';
    public const TRIGGER_EVENT = 'event';
    public const TRIGGER_MANUAL = 'manual';

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $table = 'ai_proactive_runs';

    protected $fillable = [
        'run_uuid',
        'monitor_key',
        'trigger_mode',
        'triggered_by_user_id',
        'source_table',
        'status',
        'alerts_detected',
        'alerts_created',
        'alerts_deduplicated',
        'duration_ms',
        'summary',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'alerts_detected' => 0,
        'alerts_created' => 0,
        'alerts_deduplicated' => 0,
    ];

    protected function casts(): array
    {
        return [
            'triggered_by_user_id' => 'integer',
            'alerts_detected' => 'integer',
            'alerts_created' => 'integer',
            'alerts_deduplicated' => 'integer',
            'duration_ms' => 'integer',
            'summary' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(AiProactiveAlert::class, 'run_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(AiProactiveReport::class, 'run_id');
    }
}
