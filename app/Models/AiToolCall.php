<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit trail and execution lifecycle record for native AI agent tool invocations.
 */
class AiToolCall extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_DENIED = 'denied';
    public const STATUS_VALIDATION_ERROR = 'validation_error';
    public const STATUS_TIMEOUT = 'timeout';
    public const STATUS_ERROR = 'error';
    public const STATUS_DUPLICATE_BLOCKED = 'duplicate_blocked';

    public const INCOMPLETE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_RUNNING,
    ];

    protected $table = 'ai_tool_calls';

    protected $fillable = [
        'agent_run_id',
        'tool_call_id',
        'idempotency_key',
        'call_signature',
        'user_id',
        'actor_role',
        'conversation_id',
        'ai_message_id',
        'tool_name',
        'round_number',
        'status',
        'permission_granted',
        'required_permissions',
        'arguments',
        'result_summary',
        'error_message',
        'row_count',
        'started_at',
        'finished_at',
        'duration_ms',
        'model_id',
        'incognito',
    ];

    protected $attributes = [
        'round_number' => 1,
        'status' => self::STATUS_PENDING,
        'permission_granted' => false,
        'incognito' => false,
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'conversation_id' => 'integer',
            'ai_message_id' => 'integer',
            'required_permissions' => 'array',
            'arguments' => 'array',
            'result_summary' => 'array',
            'permission_granted' => 'boolean',
            'incognito' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_ms' => 'integer',
            'row_count' => 'integer',
            'round_number' => 'integer',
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

    public function scopeForUser(Builder $query, User|int $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where('user_id', $userId);
    }

    public function scopeIncomplete(Builder $query): Builder
    {
        return $query->whereIn('status', self::INCOMPLETE_STATUSES);
    }

    public function scopeForRun(Builder $query, string $runId): Builder
    {
        return $query->where('agent_run_id', $runId);
    }

    /**
     * Build a client-safe summary of this tool execution, stripping raw SQL when unauthorized.
     *
     * @return array<string, mixed>
     */
    public function toClientSummary(bool $canViewSql = false): array
    {
        $summary = $this->result_summary;
        if (is_array($summary) && !$canViewSql) {
            $summary = $this->stripSqlKeys($summary);
        }

        $errorMessage = $this->error_message;
        if (is_string($errorMessage) && $errorMessage !== '' && !$canViewSql) {
            $errorMessage = $this->sanitizeErrorMessageForClient($errorMessage);
        }

        return [
            'id' => $this->id,
            'agent_run_id' => $this->agent_run_id,
            'tool_call_id' => $this->tool_call_id,
            'tool_name' => $this->tool_name,
            'round_number' => $this->round_number,
            'status' => $this->status,
            'permission_granted' => (bool) $this->permission_granted,
            'row_count' => $this->row_count,
            'duration_ms' => $this->duration_ms,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'result_summary' => $summary,
            'error_message' => $errorMessage,
        ];
    }

    /**
     * Recursively remove SQL payload keys and column metadata when SQL visibility is disabled.
     *
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    private function stripSqlKeys(array $data): array
    {
        $cleaned = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), ['sql', 'executed_sql', 'sql_summary', 'columns'], true)) {
                continue;
            }
            $cleaned[$key] = is_array($value) ? $this->stripSqlKeys($value) : $value;
        }

        return $cleaned;
    }

    /**
     * Strip Laravel Connection/SQL exception suffixes and raw SQL clauses for users without ai.view_sql.
     */
    private function sanitizeErrorMessageForClient(string $message): string
    {
        $cleaned = preg_replace('/\s*\((?:Connection:\s*[^,)]+,\s*)?SQL:[\s\S]*$/i', '', $message) ?? $message;
        $cleaned = preg_replace('/\b(?:SELECT|WITH)\s+[\s\S]*?\b(?:FROM|JOIN|WHERE|GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT)\b[\s\S]*$/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\bSQL:\s*[\s\S]*$/i', '', $cleaned) ?? $cleaned;
        $cleaned = trim((string) (preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned), " \t\n\r\0\x0B:-");

        if ($cleaned === '') {
            return 'Database query failed due to an execution error.';
        }

        return $cleaned;
    }
}
