<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasswordResetLog extends Model
{
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_BLOCKED = 'blocked';

    protected $table = 'password_reset_logs';

    protected $fillable = [
        'user_id',
        'email',
        'initiated_by',
        'channel',
        'status',
        'error_message',
        'locale',
        'expires_at',
        'used_at',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by')->withTrashed();
    }

    /**
     * Scope successful ('sent') recovery email logs dispatched today for a specific user.
     * Excludes manual copy links ('admin_manual_link') so offline link sharing stays available.
     */
    public function scopeSentTodayForUser($query, int $userId)
    {
        return $query
            ->where('user_id', $userId)
            ->where('status', self::STATUS_SENT)
            ->where('channel', '!=', 'admin_manual_link')
            ->where('created_at', '>=', now()->startOfDay());
    }

    /**
     * Compact, safe representation for API responses and WebSocket broadcasts.
     *
     * @return array<string, mixed>
     */
    public function toBroadcastArray(): array
    {
        $effectiveStatus = $this->used_at ? 'used' : $this->status;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'email' => $this->email,
            'initiated_by' => $this->initiated_by,
            'channel' => $this->channel,
            'status' => $this->status,
            'effective_status' => $effectiveStatus,
            'error_message' => $this->error_message,
            'locale' => $this->locale ?: 'en',
            'expires_at' => $this->expires_at?->toIso8601String(),
            'used_at' => $this->used_at?->toIso8601String(),
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'user' => $this->relationLoaded('user') && $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ] : null,
            'initiator' => $this->relationLoaded('initiator') && $this->initiator ? [
                'id' => $this->initiator->id,
                'name' => $this->initiator->name,
                'email' => $this->initiator->email,
            ] : null,
        ];
    }
}
