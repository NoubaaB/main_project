<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingFecSetting extends Model
{
    public const ALLOWED_SEPARATORS = [';', '|', ',', "\t", 'tab'];
    public const ALLOWED_ENCODINGS = ['UTF-8', 'UTF-8-BOM', 'ISO-8859-1'];
    public const ALLOWED_DECIMAL_SEPARATORS = [',', '.'];
    public const ALLOWED_DATE_FORMATS = ['YYYYMMDD', 'YYYY-MM-DD'];

    protected $table = 'accounting_fec_settings';

    protected $fillable = [
        'separator',
        'encoding',
        'decimal_separator',
        'date_format',
        'filename_pattern',
        'allow_partial_export',
        'updated_by',
    ];

    protected $casts = [
        'allow_partial_export' => 'boolean',
        'updated_by' => 'integer',
    ];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Resolve the actual delimiter character used when serializing/parsing CSV lines.
     */
    public function resolvedSeparator(): string
    {
        $sep = (string) ($this->separator ?? ';');
        if ($sep === "\t" || $sep === '\t' || strtolower(trim($sep)) === 'tab') {
            return "\t";
        }
        return $sep !== '' ? $sep : ';';
    }

    /**
     * Resolve PHP date() format string from configured date_format setting.
     */
    public function resolvedPhpDateFormat(): string
    {
        return match ((string) ($this->date_format ?? 'YYYYMMDD')) {
            'YYYY-MM-DD' => 'Y-m-d',
            default => 'Ymd',
        };
    }
}
