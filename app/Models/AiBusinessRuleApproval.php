<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only approval, rejection, archive, and rollback ledger for business rule versions.
 */
class AiBusinessRuleApproval extends Model
{
    use HasFactory;

    public const ACTION_SUBMITTED = 'submitted';
    public const ACTION_APPROVED = 'approved';
    public const ACTION_REJECTED = 'rejected';
    public const ACTION_ARCHIVED = 'archived';
    public const ACTION_ROLLED_BACK = 'rolled_back';

    public const ACTIONS = [
        self::ACTION_SUBMITTED,
        self::ACTION_APPROVED,
        self::ACTION_REJECTED,
        self::ACTION_ARCHIVED,
        self::ACTION_ROLLED_BACK,
    ];

    public $timestamps = false;

    protected $table = 'ai_business_rule_approvals';

    protected $fillable = [
        'rule_id',
        'rule_version_id',
        'action',
        'actor_id',
        'actor_role',
        'comment',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'rule_id' => 'integer',
            'rule_version_id' => 'integer',
            'actor_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('AiBusinessRuleApproval is strictly append-only.');
        });

        static::deleting(function (): void {
            throw new LogicException('AiBusinessRuleApproval is strictly append-only.');
        });
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRule::class, 'rule_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRuleVersion::class, 'rule_version_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
