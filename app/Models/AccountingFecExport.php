<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingFecExport extends Model
{
    public const MODE_COMPLETE = 'complete';
    public const MODE_PARTIAL = 'partial';

    protected $table = 'accounting_fec_exports';

    public $timestamps = false;

    protected $fillable = [
        'fiscal_year',
        'export_mode',
        'filename',
        'separator',
        'encoding',
        'entry_count',
        'line_count',
        'file_sha256',
        'exported_by',
        'exported_at',
        'created_at',
    ];

    protected $casts = [
        'fiscal_year' => 'integer',
        'entry_count' => 'integer',
        'line_count' => 'integer',
        'exported_by' => 'integer',
        'exported_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function exportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by');
    }
}
