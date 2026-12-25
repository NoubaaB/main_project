<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * User-scoped private server-generated tabular export (Excel .xlsx and/or CSV .csv)
 * produced by Jupiter AI Assistant's structured ERP query tool.
 */
class AiExport extends Model
{
    protected $table = 'ai_exports';

    protected $fillable = [
        'uuid',
        'user_id',
        'conversation_id',
        'ai_message_id',
        'title',
        'filename_base',
        'tables_referenced',
        'row_count',
        'columns',
        'csv_path',
        'xlsx_path',
        'csv_size_bytes',
        'xlsx_size_bytes',
        'truncated',
        'expires_at',
    ];

    protected $hidden = [
        'csv_path',
        'xlsx_path',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'conversation_id' => 'integer',
            'ai_message_id' => 'integer',
            'tables_referenced' => 'array',
            'row_count' => 'integer',
            'columns' => 'array',
            'csv_size_bytes' => 'integer',
            'xlsx_size_bytes' => 'integer',
            'truncated' => 'boolean',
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

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(now());
    }

    public function scopeForUser(Builder $query, int|User $userId): Builder
    {
        $resolvedId = $userId instanceof User ? (int) $userId->id : $userId;

        return $query->where('user_id', $resolvedId);
    }

    public function scopeNotExpired(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now());
    }

    /**
     * Build the exact frontend `file_export` UI component contract.
     *
     * @return array<string, mixed>
     */
    public function toFileExportBlock(): array
    {
        $formats = [];
        $hasXlsx = is_string($this->xlsx_path) && trim($this->xlsx_path) !== '';
        $hasCsv = is_string($this->csv_path) && trim($this->csv_path) !== '';

        if ($hasXlsx) {
            $formats[] = 'xlsx';
        }
        if ($hasCsv) {
            $formats[] = 'csv';
        }

        $rowCount = (int) $this->row_count;
        $columns = is_array($this->columns)
            ? array_values(array_map('strval', $this->columns))
            : [];
        $colCount = count($columns);

        $subtitle = sprintf(
            '%s row%s · %d column%s%s',
            number_format($rowCount),
            $rowCount === 1 ? '' : 's',
            $colCount,
            $colCount === 1 ? '' : 's',
            $this->truncated ? ' (capped)' : ''
        );

        $block = [
            'type' => 'file_export',
            'export_uuid' => (string) $this->uuid,
            'title' => (string) $this->title,
            'subtitle' => $subtitle,
            'filename_base' => (string) $this->filename_base,
            'row_count' => $rowCount,
            'truncated' => (bool) $this->truncated,
            'columns' => $columns,
            'formats' => $formats,
            'expires_at' => $this->expires_at?->toIso8601String(),
        ];

        if ($hasXlsx) {
            $block['xlsx_url'] = "/api/ai/exports/{$this->uuid}/download?format=xlsx";
            $block['xlsx_size_bytes'] = $this->xlsx_size_bytes !== null ? (int) $this->xlsx_size_bytes : null;
        }

        if ($hasCsv) {
            $block['csv_url'] = "/api/ai/exports/{$this->uuid}/download?format=csv";
            $block['csv_size_bytes'] = $this->csv_size_bytes !== null ? (int) $this->csv_size_bytes : null;
        }

        return $block;
    }
}
