<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SparePartCategory extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'name_fr',
        'name_en',
        'name_es',
        'code',
        'icon',
        'color',
        'description',
    ];

    protected static function booted(): void
    {
        static::saving(function (SparePartCategory $category) {
            $fallback = trim((string) (
                $category->name
                ?: $category->name_fr
                ?: $category->name_en
                ?: $category->name_es
                ?: ''
            ));

            if ($fallback !== '') {
                if (trim((string) $category->name) === '') {
                    $category->name = $fallback;
                }
                if (trim((string) $category->name_fr) === '') {
                    $category->name_fr = $fallback;
                }
                if (trim((string) $category->name_en) === '') {
                    $category->name_en = $fallback;
                }
                if (trim((string) $category->name_es) === '') {
                    $category->name_es = $fallback;
                }
            }

            if (trim((string) $category->icon) === '') {
                $category->icon = 'mdi-cog-outline';
            }

            if (trim((string) $category->color) === '') {
                $category->color = '#2563EB';
            }
        });
    }

    public function parts(): HasMany
    {
        return $this->hasMany(SparePart::class, 'spare_part_category_id');
    }

    public function spareParts(): HasMany
    {
        return $this->hasMany(SparePart::class, 'spare_part_category_id');
    }
}
