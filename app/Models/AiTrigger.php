<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Real-time AI Watcher / Threshold Trigger bound to an ERP table and metric.
 */
class AiTrigger extends Model
{
    use HasFactory;

    protected $table = 'ai_triggers';

    protected $fillable = [
        'user_id',
        'title',
        'description',
        'natural_prompt',
        'target_table',
        'model_name',
        'metric_type',
        'metric_column',
        'scope',
        'date_column',
        'operator',
        'threshold',
        'filters',
        'sql_preview',
        'route_path',
        'permission_key',
        'is_active',
        'cooldown_minutes',
        'last_value',
        'last_evaluated_at',
        'last_triggered_at',
        'last_fired_period_key',
        'trigger_count',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'threshold' => 'float',
            'filters' => 'array',
            'is_active' => 'boolean',
            'cooldown_minutes' => 'integer',
            'last_value' => 'float',
            'last_evaluated_at' => 'datetime',
            'last_triggered_at' => 'datetime',
            'trigger_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AiTriggerLog::class, 'ai_trigger_id')->orderByDesc('triggered_at')->orderByDesc('id');
    }

    public function latestLog(): HasOne
    {
        return $this->hasOne(AiTriggerLog::class, 'ai_trigger_id')->latestOfMany('id');
    }

    public function scopeForUser(Builder $query, int|User $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where('user_id', $userId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForTable(Builder $query, string $table): Builder
    {
        return $query->where('target_table', $table);
    }
}
