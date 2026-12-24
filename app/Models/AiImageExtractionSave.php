<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Atomic DB idempotency ledger for AI Image-to-Form saves.
 *
 * Guarantees at-most-once ERP creation per `draft_uuid` and `ai_message_id`
 * across concurrent requests and multiple workers/servers.
 */
class AiImageExtractionSave extends Model
{
    use HasFactory;

    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SAVED = 'saved';

    protected $table = 'ai_image_extraction_saves';

    protected $fillable = [
        'user_id',
        'draft_uuid',
        'ai_message_id',
        'module',
        'status',
        'primary_record_id',
        'saved_records',
        'action_payload',
        'saved_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'ai_message_id' => 'integer',
            'primary_record_id' => 'integer',
            'saved_records' => 'array',
            'action_payload' => 'array',
            'saved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }
}
