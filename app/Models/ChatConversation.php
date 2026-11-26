<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ChatConversation extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'chat_conversations';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'title',
        'summary',
        'last_message_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'last_message_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (ChatConversation $conversation) {
            if (empty($conversation->id)) {
                $conversation->id = (string) Str::uuid();
            }
            if (empty($conversation->title)) {
                $conversation->title = 'New Conversation';
            }
            if (empty($conversation->last_message_at)) {
                $conversation->last_message_at = now();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id', 'id')
            ->orderBy('id', 'asc');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class, 'conversation_id', 'id')
            ->latestOfMany('id');
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeRecentFirst(Builder $query): Builder
    {
        return $query->orderByDesc('last_message_at')->orderByDesc('updated_at');
    }

    public function touchLastMessage(?string $candidateTitle = null): void
    {
        $updates = ['last_message_at' => now()];

        if ($candidateTitle !== null && trim($candidateTitle) !== '') {
            $cleanTitle = Str::limit(trim(preg_replace('/\s+/', ' ', $candidateTitle)), 120, '...');
            if ($this->title === 'New Conversation' || empty($this->title)) {
                $updates['title'] = $cleanTitle;
            }
        }

        $this->update($updates);
    }
}
