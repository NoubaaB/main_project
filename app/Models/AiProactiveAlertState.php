<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-user read/dismiss/snooze/action state for a proactive AI alert.
 */
class AiProactiveAlertState extends Model
{
    use HasFactory;

    protected $table = 'ai_proactive_alert_states';

    protected $fillable = [
        'alert_id',
        'user_id',
        'read_at',
        'dismissed_at',
        'snoozed_until',
        'action_taken_at',
        'action_note',
    ];

    protected function casts(): array
    {
        return [
            'alert_id' => 'integer',
            'user_id' => 'integer',
            'read_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'action_taken_at' => 'datetime',
        ];
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(AiProactiveAlert::class, 'alert_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }

    public function isDismissed(): bool
    {
        return $this->dismissed_at !== null;
    }

    public function isSnoozed(): bool
    {
        return $this->snoozed_until !== null && $this->snoozed_until->isFuture();
    }
}
