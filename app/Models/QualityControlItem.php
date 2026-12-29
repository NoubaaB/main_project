<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QualityControlItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'quality_control_id',
        'quality_parameter_id',
        'parameter_code',
        'parameter_type',
        'check_name',
        'result',
        'status',
        'is_critical_breach',
        'value',
        'numeric_value',
        'boolean_value',
        'unit',
        'threshold_snapshot',
        'display_order',
        'notes',
    ];

    protected $casts = [
        'numeric_value' => 'float',
        'boolean_value' => 'boolean',
        'is_critical_breach' => 'boolean',
        'threshold_snapshot' => 'array',
        'display_order' => 'integer',
    ];

    public function qualityControl()
    {
        return $this->belongsTo(QualityControl::class);
    }

    public function parameter()
    {
        return $this->belongsTo(QualityParameter::class, 'quality_parameter_id')->withTrashed();
    }
}
