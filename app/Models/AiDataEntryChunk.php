<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-chunk checkpoint, payload slice reference, and compensation snapshot record.
 */
class AiDataEntryChunk extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_ROLLED_BACK = 'rolled_back';
    public const STATUS_SKIPPED = 'skipped';

    protected $table = 'ai_data_entry_chunks';

    protected $fillable = [
        'batch_id',
        'chunk_index',
        'start_row',
        'end_row',
        'row_count',
        'status',
        'checksum',
        'payload_offset',
        'payload_length',
        'chunk_payload_path',
        'inserted_ids_json',
        'before_snapshots_json',
        'inserted_count',
        'updated_count',
        'skipped_count',
        'failed_count',
        'row_errors_json',
        'attempts',
        'started_at',
        'finished_at',
        'rolled_back_at',
    ];

    protected $attributes = [
        'start_row' => 0,
        'end_row' => 0,
        'row_count' => 0,
        'status' => self::STATUS_PENDING,
        'inserted_count' => 0,
        'updated_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
        'attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'batch_id' => 'integer',
            'chunk_index' => 'integer',
            'start_row' => 'integer',
            'end_row' => 'integer',
            'row_count' => 'integer',
            'payload_offset' => 'integer',
            'payload_length' => 'integer',
            'inserted_ids_json' => 'array',
            'before_snapshots_json' => 'array',
            'inserted_count' => 'integer',
            'updated_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
            'row_errors_json' => 'array',
            'attempts' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AiDataEntryBatch::class, 'batch_id');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function canRollback(): bool
    {
        if ($this->status === self::STATUS_ROLLED_BACK) {
            return false;
        }

        return !empty($this->inserted_ids_json) || !empty($this->before_snapshots_json);
    }

    /**
     * Deterministic chunk idempotency key bound to batch UUID, chunk index, and payload checksum.
     */
    public function idempotencyKey(?string $batchUuid = null): string
    {
        $uuid = ($batchUuid !== null && $batchUuid !== '')
            ? $batchUuid
            : (string) ($this->batch?->uuid ?? $this->batch_id);

        return hash('sha256', "{$uuid}:{$this->chunk_index}:{$this->checksum}");
    }
}
