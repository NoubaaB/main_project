<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class SparePart extends Model
{
    use HasFactory, SoftDeletes;

    public const UNITS = ['pcs', 'kg', 'm', 'L', 'set', 'box'];

    public const CONDITIONS = ['new', 'refurbished', 'critical'];

    protected $fillable = [
        'reference',
        'oem_reference',
        'barcode',
        'name',
        'spare_part_category_id',
        'supplier_id',
        'warehouse_id',
        'bin_location',
        'brand',
        'machine_compatibility',
        'unit',
        'current_stock',
        'min_stock',
        'max_stock',
        'unit_price',
        'condition',
        'is_active',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'spare_part_category_id' => 'integer',
        'supplier_id' => 'integer',
        'warehouse_id' => 'integer',
        'current_stock' => 'float',
        'min_stock' => 'float',
        'max_stock' => 'float',
        'unit_price' => 'float',
        'is_active' => 'boolean',
        'created_by' => 'integer',
    ];

    protected $appends = ['stock_status', 'stock_value'];

    protected static function booted(): void
    {
        static::creating(function (SparePart $part) {
            if (trim((string) $part->reference) === '') {
                $part->reference = static::generateNextReference();
            }
            if ($part->unit === null || trim((string) $part->unit) === '') {
                $part->unit = 'pcs';
            }
            if ($part->condition === null || trim((string) $part->condition) === '') {
                $part->condition = 'new';
            }
            if ($part->is_active === null) {
                $part->is_active = true;
            }
            if ($part->current_stock === null) {
                $part->current_stock = 0;
            }
            if ($part->min_stock === null) {
                $part->min_stock = 0;
            }
            if ($part->unit_price === null) {
                $part->unit_price = 0;
            }
            if ($part->created_by === null && Auth::id()) {
                $part->created_by = Auth::id();
            }
        });
    }

    /**
     * Generate the next sequential spare part SKU reference (PR-0001, PR-0002, ...).
     */
    public static function generateNextReference(): string
    {
        $prefix = 'PR-';
        $refs = static::withTrashed()
            ->where('reference', 'like', $prefix . '%')
            ->pluck('reference');

        $maxSeq = 0;
        foreach ($refs as $ref) {
            if (preg_match('/^PR-(\d+)$/i', (string) $ref, $matches)) {
                $num = (int) $matches[1];
                if ($num > $maxSeq) {
                    $maxSeq = $num;
                }
            }
        }

        $next = $maxSeq + 1;
        do {
            $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $exists = static::withTrashed()->where('reference', $candidate)->exists();
            if ($exists) {
                $next++;
            }
        } while ($exists);

        return $candidate;
    }

    public function getStockStatusAttribute(): string
    {
        $current = (float) ($this->current_stock ?? 0);
        $min = (float) ($this->min_stock ?? 0);

        if ($current <= 0) {
            return 'out_of_stock';
        }

        if ($min > 0 && $current <= $min) {
            return 'low_stock';
        }

        return 'in_stock';
    }

    public function getStockValueAttribute(): float
    {
        return round((float) ($this->current_stock ?? 0) * (float) ($this->unit_price ?? 0), 2);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(SparePartCategory::class, 'spare_part_category_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(SparePartMovement::class, 'spare_part_id')
            ->orderByDesc('date')
            ->orderByDesc('id');
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(SparePartInvoiceItem::class, 'spare_part_id');
    }
}
