<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class QualityTemplate extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'name_fr',
        'name_en',
        'name_es',
        'description_fr',
        'description_en',
        'description_es',
        'source_module',
        'storage_type',
        'default_inspection_type',
        'parameter_ids',
        'is_default',
        'is_active',
        'is_system',
        'display_order',
    ];

    protected $casts = [
        'parameter_ids' => 'array',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'is_system' => 'boolean',
        'display_order' => 'integer',
    ];

    public function qualityControls()
    {
        return $this->hasMany(QualityControl::class, 'quality_template_id');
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
