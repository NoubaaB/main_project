<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class QualityParameter extends Model
{
    use HasFactory, SoftDeletes;

    public const CATEGORIES = [
        'organoleptic',
        'thermal',
        'physicochemical',
        'hygiene_packaging',
        'logistics_traceability',
        'custom',
    ];

    public const INPUT_TYPES = [
        'numeric_range',
        'eu_grade',
        'score_scale',
        'boolean',
        'select',
        'text',
    ];

    public const MODULES = [
        'production',
        'charge',
        'shipping',
        'standalone',
    ];

    public const STATES = [
        'fresh',
        'chilled',
        'frozen',
    ];

    protected $fillable = [
        'code',
        'category',
        'name_fr',
        'name_en',
        'name_es',
        'description_fr',
        'description_en',
        'description_es',
        'input_type',
        'unit',
        'min_value',
        'max_value',
        'warning_min',
        'warning_max',
        'target_value',
        'scale_min',
        'scale_max',
        'expected_boolean',
        'options',
        'applies_to_modules',
        'applies_to_states',
        'applies_to_inspection_types',
        'is_active',
        'is_required',
        'is_critical',
        'is_system',
        'show_on_certificate',
        'legacy_column',
        'icon',
        'weight_score',
        'display_order',
    ];

    protected $casts = [
        'min_value' => 'float',
        'max_value' => 'float',
        'warning_min' => 'float',
        'warning_max' => 'float',
        'target_value' => 'float',
        'scale_min' => 'integer',
        'scale_max' => 'integer',
        'expected_boolean' => 'boolean',
        'options' => 'array',
        'applies_to_modules' => 'array',
        'applies_to_states' => 'array',
        'applies_to_inspection_types' => 'array',
        'is_active' => 'boolean',
        'is_required' => 'boolean',
        'is_critical' => 'boolean',
        'is_system' => 'boolean',
        'show_on_certificate' => 'boolean',
        'weight_score' => 'float',
        'display_order' => 'integer',
    ];

    public function items()
    {
        return $this->hasMany(QualityControlItem::class, 'quality_parameter_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('display_order')->orderBy('id');
    }
}
