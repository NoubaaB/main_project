<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit record for each real-time change intelligence evaluation.
 */
class AiChangeEvaluation extends Model
{
    use HasFactory;

    public const DETERMINISTIC_MANDATORY_ALERT = 'mandatory_alert';
    public const DETERMINISTIC_AI_EVALUATE = 'ai_evaluate';
    public const DETERMINISTIC_IGNORE = 'ignore';

    public const FINAL_ALERT = 'alert';
    public const FINAL_IGNORED = 'ignored';
    public const FINAL_DEDUPED = 'deduped';
    public const FINAL_CIRCUIT_OPEN = 'circuit_open';
    public const FINAL_ERROR_FAIL_CLOSED = 'error_fail_closed';

    protected $table = 'ai_change_evaluations';

    protected $fillable = [
        'evaluation_uuid',
        'batch_key',
        'correlation_id',
        'actor_user_id',
        'module',
        'table_name',
        'operation',
        'record_count',
        'deterministic_decision',
        'ai_invoked',
        'ai_model',
        'ai_verdict',
        'ai_error',
        'final_decision',
        'severity',
        'latency_ms',
        'sanitized_payload',
        'ai_proactive_alert_id',
        'evaluated_at',
    ];

    protected $attributes = [
        'record_count' => 1,
        'ai_invoked' => false,
    ];

    protected function casts(): array
    {
        return [
            'actor_user_id' => 'integer',
            'record_count' => 'integer',
            'ai_invoked' => 'boolean',
            'ai_verdict' => 'array',
            'latency_ms' => 'integer',
            'sanitized_payload' => 'array',
            'ai_proactive_alert_id' => 'integer',
            'evaluated_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(AiProactiveAlert::class, 'ai_proactive_alert_id');
    }
}
