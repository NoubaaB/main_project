<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class RapportANouveau extends Model
{
    use SoftDeletes;

    public const MODE_AUTOMATIC = 'automatic';
    public const MODE_MANUAL = 'manual';

    public const PARTNER_SUPPLIER = 'supplier';
    public const PARTNER_CLIENT = 'client';

    public const AUTOMATIC_COLOR = '#2E7D32';
    public const MANUAL_COLOR = '#7B1FA2';

    public const AUTOMATIC_LABEL = 'Automatique';
    public const MANUAL_LABEL = 'Manuel';

    protected $fillable = [
        'partner_type',
        'partner_id',
        'year',
        'mode',
        'auto_amount',
        'manual_amount',
        'effective_amount',
        'label',
        'color',
        'notes',
        'configured_by',
        'configured_at',
    ];

    protected $casts = [
        'partner_id' => 'integer',
        'year' => 'integer',
        'auto_amount' => 'float',
        'manual_amount' => 'float',
        'effective_amount' => 'float',
        'configured_by' => 'integer',
        'configured_at' => 'datetime',
    ];

    public static function defaultLabelForMode(string $mode): string
    {
        return $mode === self::MODE_MANUAL ? self::MANUAL_LABEL : self::AUTOMATIC_LABEL;
    }

    public static function defaultColorForMode(string $mode): string
    {
        return $mode === self::MODE_MANUAL ? self::MANUAL_COLOR : self::AUTOMATIC_COLOR;
    }

    public function configuredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'configured_by');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'partner_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'partner_id');
    }
}
