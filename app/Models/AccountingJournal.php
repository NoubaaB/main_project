<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingJournal extends Model
{
    public const CODE_VT = 'VT';
    public const CODE_AC = 'AC';
    public const CODE_BQ = 'BQ';
    public const CODE_CA = 'CA';
    public const CODE_OD = 'OD';
    public const CODE_AN = 'AN';

    protected $table = 'accounting_journals';

    protected $fillable = [
        'code',
        'label',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function entries(): HasMany
    {
        return $this->hasMany(AccountingEntry::class, 'journal_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
