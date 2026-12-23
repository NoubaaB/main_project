<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingEntrySequence extends Model
{
    protected $table = 'accounting_entry_sequences';

    protected $primaryKey = 'fiscal_year';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'fiscal_year',
        'last_entry_number',
    ];

    protected $casts = [
        'fiscal_year' => 'integer',
        'last_entry_number' => 'integer',
    ];
}
