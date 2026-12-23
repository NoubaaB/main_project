<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingAccount extends Model
{
    public const ENTITY_CLIENT = 'client';
    public const ENTITY_SUPPLIER = 'supplier';

    protected $table = 'accounting_accounts';

    protected $fillable = [
        'code',
        'label',
        'class',
        'is_auxiliary',
        'parent_code',
        'auxiliary_entity_type',
        'auxiliary_entity_id',
        'is_active',
    ];

    protected $casts = [
        'class' => 'integer',
        'is_auxiliary' => 'boolean',
        'auxiliary_entity_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function parentAccount(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_code', 'code');
    }

    public function auxiliaryAccounts(): HasMany
    {
        return $this->hasMany(self::class, 'parent_code', 'code');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeGeneral($query)
    {
        return $query->where('is_auxiliary', false);
    }

    public function scopeAuxiliary($query)
    {
        return $query->where('is_auxiliary', true);
    }
}
