<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit execution log entry emitted when an AiTrigger fires or is evaluated.
 */
class AiTriggerLog extends Model
{
    use HasFactory;

    protected $table = 'ai_trigger_logs';

    protected $fillable = [
        'ai_trigger_id',
        'user_id',
        'measured_value',
        'threshold',
        'matched',
        'notification_id',
        'message',
        'triggered_at',
    ];

    protected function casts(): array
    {
        return [
            'ai_trigger_id' => 'integer',
            'user_id' => 'integer',
            'measured_value' => 'float',
            'threshold' => 'float',
            'matched' => 'boolean',
            'notification_id' => 'integer',
            'triggered_at' => 'datetime',
        ];
    }

    public function trigger(): BelongsTo
    {
        return $this->belongsTo(AiTrigger::class, 'ai_trigger_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class, 'notification_id');
    }

    public function scopeForUser(Builder $query, int|User $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where('user_id', $userId);
    }
}
