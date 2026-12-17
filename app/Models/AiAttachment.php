<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Private user-scoped multimodal attachment (image, spreadsheet, PDF, document) for Jupiter AI Assistant.
 */
class AiAttachment extends Model
{
    use HasFactory, SoftDeletes;

    public const KIND_IMAGE = 'image';
    public const KIND_SPREADSHEET = 'spreadsheet';
    public const KIND_PDF = 'pdf';
    public const KIND_DOCUMENT = 'document';

    public const KINDS = [
        self::KIND_IMAGE,
        self::KIND_SPREADSHEET,
        self::KIND_PDF,
        self::KIND_DOCUMENT,
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';

    protected $table = 'ai_attachments';

    protected $fillable = [
        'uuid',
        'user_id',
        'conversation_id',
        'ai_message_id',
        'kind',
        'original_name',
        'mime_type',
        'extension',
        'size_bytes',
        'sha256',
        'storage_disk',
        'storage_path',
        'width',
        'height',
        'page_count',
        'status',
        'parsed_summary',
        'extracted_text',
        'incognito',
        'expires_at',
    ];

    protected $attributes = [
        'storage_disk' => 'local',
        'status' => self::STATUS_READY,
        'incognito' => false,
    ];

    protected $hidden = [
        'storage_disk',
        'storage_path',
        'extracted_text',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'conversation_id' => 'integer',
            'ai_message_id' => 'integer',
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'page_count' => 'integer',
            'parsed_summary' => 'array',
            'incognito' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }

    public function scopeForUser(Builder $query, int|User $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where('user_id', $userId);
    }

    public function scopeNotExpired(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
        });
    }

    public function scopeReady(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_READY)->notExpired();
    }

    /**
     * @param array<int, string> $uuids
     */
    public function scopeByUuids(Builder $query, array $uuids): Builder
    {
        $clean = array_values(array_unique(array_filter(array_map('strval', $uuids))));
        if (empty($clean)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('uuid', $clean);
    }

    /**
     * Format safe client payload omitting private storage disk/path internals.
     *
     * @return array<string, mixed>
     */
    public function toClientPayload(): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'kind' => $this->kind,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'extension' => $this->extension,
            'size_bytes' => $this->size_bytes,
            'width' => $this->width,
            'height' => $this->height,
            'page_count' => $this->page_count,
            'status' => $this->status,
            'parsed_summary' => $this->parsed_summary ?? [],
            'has_extracted_text' => is_string($this->extracted_text) && trim($this->extracted_text) !== '',
            'preview_url' => $this->kind === self::KIND_IMAGE
                ? "/api/ai/attachments/{$this->uuid}/preview"
                : null,
            'download_url' => "/api/ai/attachments/{$this->uuid}/download",
            'incognito' => (bool) $this->incognito,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
