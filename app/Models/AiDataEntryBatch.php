<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Staged bulk/single AI data-entry batch header with chunk checkpoint metrics and rollback logs.
 */
class AiDataEntryBatch extends Model
{
    use HasFactory;

    public const OP_INSERT = 'insert';
    public const OP_UPSERT = 'upsert';
    public const OP_UPDATE = 'update';

    public const ALLOWED_OPERATIONS = [
        self::OP_INSERT,
        self::OP_UPSERT,
        self::OP_UPDATE,
    ];

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_CSV = 'csv';
    public const SOURCE_EXCEL = 'excel';
    public const SOURCE_SYNTHETIC = 'synthetic';

    public const ALLOWED_SOURCES = [
        self::SOURCE_MANUAL,
        self::SOURCE_CSV,
        self::SOURCE_EXCEL,
        self::SOURCE_SYNTHETIC,
    ];

    public const DUPLICATE_REJECT = 'reject';
    public const DUPLICATE_SKIP = 'skip';
    public const DUPLICATE_UPDATE = 'update';

    public const ALLOWED_DUPLICATE_POLICIES = [
        self::DUPLICATE_REJECT,
        self::DUPLICATE_SKIP,
        self::DUPLICATE_UPDATE,
    ];

    public const STATUS_STAGED = 'staged';
    public const STATUS_VALIDATING = 'validating';
    public const STATUS_READY = 'ready';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PARTIAL_COMPLETED = 'partial_completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_ROLLED_BACK = 'rolled_back';
    public const STATUS_CANCELLED = 'cancelled';

    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_PARTIAL_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_ROLLED_BACK,
        self::STATUS_CANCELLED,
    ];

    protected $table = 'ai_data_entry_batches';

    protected $fillable = [
        'uuid',
        'user_id',
        'proposal_id',
        'target_table',
        'module',
        'operation_type',
        'source_type',
        'is_synthetic',
        'synthetic_label',
        'duplicate_policy',
        'status',
        'total_rows',
        'valid_rows',
        'invalid_rows',
        'total_chunks',
        'processed_chunks',
        'inserted_count',
        'updated_count',
        'skipped_count',
        'failed_count',
        'rolled_back_count',
        'canonical_hash',
        'storage_path',
        'preview_sample_json',
        'validation_summary_json',
        'warnings_json',
        'compensation_log_json',
        'error_summary',
        'started_at',
        'finished_at',
        'rolled_back_at',
    ];

    protected $attributes = [
        'operation_type' => self::OP_INSERT,
        'source_type' => self::SOURCE_MANUAL,
        'is_synthetic' => false,
        'duplicate_policy' => self::DUPLICATE_REJECT,
        'status' => self::STATUS_STAGED,
        'total_rows' => 0,
        'valid_rows' => 0,
        'invalid_rows' => 0,
        'total_chunks' => 0,
        'processed_chunks' => 0,
        'inserted_count' => 0,
        'updated_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
        'rolled_back_count' => 0,
    ];

    protected static function booted(): void
    {
        static::creating(function (self $batch): void {
            if (empty($batch->uuid)) {
                $batch->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'proposal_id' => 'integer',
            'is_synthetic' => 'boolean',
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'invalid_rows' => 'integer',
            'total_chunks' => 'integer',
            'processed_chunks' => 'integer',
            'inserted_count' => 'integer',
            'updated_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
            'rolled_back_count' => 'integer',
            'preview_sample_json' => 'array',
            'validation_summary_json' => 'array',
            'warnings_json' => 'array',
            'compensation_log_json' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(AiMutationProposal::class, 'proposal_id');
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(AiDataEntryChunk::class, 'batch_id')->orderBy('chunk_index');
    }

    public function scopeForUser(Builder $query, int|User $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where('user_id', $userId);
    }

    public function scopeForProposal(Builder $query, int|AiMutationProposal $proposal): Builder
    {
        $proposalId = $proposal instanceof AiMutationProposal ? $proposal->id : $proposal;

        return $query->where('proposal_id', $proposalId);
    }

    public function getProgressPercentageAttribute(): float
    {
        $total = (int) $this->total_chunks;
        if ($total <= 0) {
            return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_PARTIAL_COMPLETED, self::STATUS_ROLLED_BACK], true)
                ? 100.0
                : 0.0;
        }

        return min(100.0, round(((int) $this->processed_chunks / $total) * 100, 2));
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function isResumable(): bool
    {
        return in_array($this->status, [
            self::STATUS_PARTIAL_COMPLETED,
            self::STATUS_FAILED,
        ], true);
    }

    public function canRollback(): bool
    {
        if (!in_array($this->status, [
            self::STATUS_COMPLETED,
            self::STATUS_PARTIAL_COMPLETED,
            self::STATUS_FAILED,
        ], true)) {
            return false;
        }

        return ((int) $this->inserted_count > 0 || (int) $this->updated_count > 0);
    }

    /**
     * Compute a deterministic SHA-256 binding hash over canonicalized (key-sorted) JSON.
     *
     * @param array<mixed> $payload
     */
    public static function computeBindingHash(array $payload): string
    {
        $canonical = self::canonicalizeValue($payload);

        return hash(
            'sha256',
            json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Recursively sort associative array keys while preserving list ordering.
     */
    private static function canonicalizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalizeValue($item), $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalizeValue($v);
        }

        return $value;
    }

    /**
     * Build a client-safe status and progress payload.
     *
     * @return array<string, mixed>
     */
    public function toStatusPayload(): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'user_id' => $this->user_id,
            'proposal_id' => $this->proposal_id,
            'target_table' => $this->target_table,
            'module' => $this->module,
            'operation_type' => $this->operation_type,
            'source_type' => $this->source_type,
            'is_synthetic' => (bool) $this->is_synthetic,
            'synthetic_label' => $this->synthetic_label,
            'duplicate_policy' => $this->duplicate_policy,
            'status' => $this->status,
            'total_rows' => (int) $this->total_rows,
            'valid_rows' => (int) $this->valid_rows,
            'invalid_rows' => (int) $this->invalid_rows,
            'total_chunks' => (int) $this->total_chunks,
            'processed_chunks' => (int) $this->processed_chunks,
            'progress_percentage' => $this->progress_percentage,
            'inserted_count' => (int) $this->inserted_count,
            'updated_count' => (int) $this->updated_count,
            'skipped_count' => (int) $this->skipped_count,
            'failed_count' => (int) $this->failed_count,
            'rolled_back_count' => (int) $this->rolled_back_count,
            'canonical_hash' => $this->canonical_hash,
            'preview_sample' => $this->preview_sample_json ?? [],
            'validation_summary' => $this->validation_summary_json ?? [],
            'warnings' => $this->warnings_json ?? [],
            'compensation_log' => $this->compensation_log_json ?? [],
            'error_summary' => $this->error_summary,
            'can_rollback' => $this->canRollback(),
            'is_resumable' => $this->isResumable(),
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'rolled_back_at' => $this->rolled_back_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
