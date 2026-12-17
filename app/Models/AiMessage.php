<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Individual message inside an AI Assistant conversation (with CoT, SQL, UI, CRUD, trigger & Excel metadata).
 */
class AiMessage extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'ai_messages';

    protected $fillable = [
        'conversation_id',
        'user_id',
        'reply_to_id',
        'role',
        'content',
        'reasoning',
        'thinking_ms',
        'model_id',
        'thinking_mode',
        'feedback',
        'sql_queries',
        'ui_components',
        'action_payload',
        'trigger_payload',
        'excel_meta',
    ];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'user_id' => 'integer',
            'reply_to_id' => 'integer',
            'thinking_ms' => 'integer',
            'sql_queries' => 'array',
            'ui_components' => 'array',
            'action_payload' => 'array',
            'trigger_payload' => 'array',
            'excel_meta' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'reply_to_id');
    }

    public function toolCalls(): HasMany
    {
        return $this->hasMany(AiToolCall::class, 'ai_message_id')
            ->orderBy('round_number')
            ->orderBy('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AiAttachment::class, 'ai_message_id')
            ->orderBy('id');
    }

    public function scopeForUser(Builder $query, int|User $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where('user_id', $userId);
    }
}
