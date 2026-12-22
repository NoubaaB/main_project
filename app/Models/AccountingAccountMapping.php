<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAccountMapping extends Model
{
    protected $table = 'accounting_account_mappings';

    protected $fillable = [
        'fiscal_year',
        'mapping_key',
        'account_code',
        'version',
        'is_confirmed',
        'confirmed_by',
        'confirmed_at',
        'updated_by',
        'notes',
    ];

    protected $casts = [
        'fiscal_year' => 'integer',
        'version' => 'integer',
        'is_confirmed' => 'boolean',
        'confirmed_by' => 'integer',
        'confirmed_at' => 'datetime',
        'updated_by' => 'integer',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'account_code', 'code');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
