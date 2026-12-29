<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DetailProductionPackage extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'detail_production_packages';

    protected $fillable = [
        'production_id',
        'package_type_id',
        'nbr_box',
        'multiplier',
        'consumed_quantity',
        'warehouse_id',
        'notes',
    ];

    protected $casts = [
        'production_id' => 'integer',
        'package_type_id' => 'integer',
        'warehouse_id' => 'integer',
        'nbr_box' => 'float',
        'multiplier' => 'float',
        'consumed_quantity' => 'float',
    ];

    public function production()
    {
        return $this->belongsTo(Production::class);
    }

    public function packageType()
    {
        return $this->belongsTo(PackageType::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
