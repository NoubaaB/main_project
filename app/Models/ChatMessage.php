<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChatMessage extends Model
{
    use HasFactory, SoftDeletes;

    public const ROLE_USER = 'user';
    public const ROLE_AGENT = 'agent';
    public const ROLE_ASSISTANT = 'assistant';
    public const ROLE_SYSTEM = 'system';

    protected $table = 'chat_messages';

    protected $fillable = [
        'user_id',
        'conversation_id',
        'role',
        'text',
        'reasoning',
        'reply_to_id',
        'metadata',
        'file_path',
        'file_name',
        'reaction',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'reply_to_id' => 'integer',
        'metadata' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id', 'id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'reply_to_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'reply_to_id');
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeForConversation(Builder $query, string $conversationId): Builder
    {
        return $query->where('conversation_id', $conversationId);
    }

    public function isFromAssistant(): bool
    {
        return in_array($this->role, [self::ROLE_AGENT, self::ROLE_ASSISTANT], true);
    }

    /**
     * Decode reasoning when stored as JSON, or return raw reasoning string.
     */
    public function getDecodedReasoningAttribute(): array|string|null
    {
        if ($this->reasoning === null || $this->reasoning === '') {
            return null;
        }

        $decoded = json_decode($this->reasoning, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        return $this->reasoning;
    }
}
