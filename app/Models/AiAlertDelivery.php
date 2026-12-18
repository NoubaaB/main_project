<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-recipient, per-channel delivery state for a proactive AI alert.
 */
class AiAlertDelivery extends Model
{
    use HasFactory;

    public const CHANNEL_REVERB = 'reverb';
    public const CHANNEL_WEB_PUSH = 'web_push';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_SKIPPED_PREF = 'skipped_pref';
    public const STATUS_SKIPPED_QUIET = 'skipped_quiet';
    public const STATUS_SKIPPED_DEDUP = 'skipped_dedup';
    public const STATUS_SKIPPED_READ = 'skipped_read';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'ai_alert_deliveries';

    protected $fillable = [
        'ai_proactive_alert_id',
        'user_id',
        'push_subscription_id',
        'channel',
        'status',
        'idempotency_key',
        'attempt_count',
        'skip_reason',
        'error_message',
        'dispatched_at',
        'delivered_at',
    ];

    protected $attributes = [
        'attempt_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'ai_proactive_alert_id' => 'integer',
            'user_id' => 'integer',
            'push_subscription_id' => 'integer',
            'attempt_count' => 'integer',
            'dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function channels(): array
    {
        return [
            self::CHANNEL_REVERB,
            self::CHANNEL_WEB_PUSH,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_QUEUED,
            self::STATUS_SENT,
            self::STATUS_SKIPPED_PREF,
            self::STATUS_SKIPPED_QUIET,
            self::STATUS_SKIPPED_DEDUP,
            self::STATUS_SKIPPED_READ,
            self::STATUS_FAILED,
            self::STATUS_EXPIRED,
        ];
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(AiProactiveAlert::class, 'ai_proactive_alert_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function pushSubscription(): BelongsTo
    {
        return $this->belongsTo(PushSubscription::class, 'push_subscription_id');
    }
}
