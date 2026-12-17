<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Strictly append-only audit log for AI mutation proposals and gate evaluations.
 */
class AiMutationAuditLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'ai_mutation_audit_logs';

    protected $fillable = [
        'audit_ref',
        'proposal_id',
        'proposal_uuid',
        'proposal_hash',
        'agent_run_id',
        'idempotency_key',
        'event_type',
        'actor_user_id',
        'actor_name',
        'actor_role',
        'permission_fingerprint',
        'permissions_checked',
        'permission_granted',
        'module_key',
        'action_name',
        'domain_service',
        'target_type',
        'target_id',
        'target_count',
        'before_snapshot',
        'after_snapshot',
        'result_status',
        'result_summary',
        'error_message',
        'client_ip',
        'user_agent_hash',
        'retention_until',
        'prev_hash',
        'entry_hash',
        'created_at',
    ];

    protected $attributes = [
        'permission_granted' => false,
        'target_count' => 0,
        'result_status' => 'ok',
    ];

    protected function casts(): array
    {
        return [
            'proposal_id' => 'integer',
            'actor_user_id' => 'integer',
            'permissions_checked' => 'array',
            'permission_granted' => 'boolean',
            'target_count' => 'integer',
            'before_snapshot' => 'array',
            'after_snapshot' => 'array',
            'result_summary' => 'array',
            'retention_until' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('AiMutationAuditLog is strictly append-only.');
        });

        static::deleting(function (): void {
            throw new LogicException('AiMutationAuditLog is strictly append-only.');
        });
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(AiMutationProposal::class, 'proposal_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
