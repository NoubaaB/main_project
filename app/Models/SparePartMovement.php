<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class SparePartMovement extends Model
{
    use HasFactory, SoftDeletes;

    public const TYPES = ['stock_in', 'stock_out', 'return', 'adjustment'];

    public const TYPE_PREFIX_MAP = [
        'stock_in' => 'BE',
        'stock_out' => 'BS',
        'return' => 'BR',
        'adjustment' => 'BA',
    ];

    protected $fillable = [
        'reference',
        'spare_part_id',
        'type',
        'quantity',
        'quantity_delta',
        'stock_before',
        'stock_after',
        'unit_cost',
        'total_cost',
        'date',
        'supplier_id',
        'supplier_invoice_id',
        'client_invoice_id',
        'section_id',
        'workforce_id',
        'recipient_name',
        'machine_name',
        'work_order_ref',
        'reason',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'spare_part_id' => 'integer',
        'quantity' => 'float',
        'quantity_delta' => 'float',
        'stock_before' => 'float',
        'stock_after' => 'float',
        'unit_cost' => 'float',
        'total_cost' => 'float',
        'date' => 'date:Y-m-d',
        'supplier_id' => 'integer',
        'supplier_invoice_id' => 'integer',
        'client_invoice_id' => 'integer',
        'section_id' => 'integer',
        'workforce_id' => 'integer',
        'created_by' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (SparePartMovement $movement) {
            if (empty($movement->date)) {
                $movement->date = now()->toDateString();
            }

            if (trim((string) $movement->reference) === '') {
                $dateStr = $movement->date instanceof Carbon
                    ? $movement->date->toDateString()
                    : (string) $movement->date;
                $movement->reference = static::generateNextReference((string) $movement->type, $dateStr);
            }

            if (trim((string) $movement->recipient_name) === '' && !empty($movement->workforce_id)) {
                $workforce = Workforce::find($movement->workforce_id);
                if ($workforce) {
                    $movement->recipient_name = $workforce->full_name;
                }
            }

            if ($movement->created_by === null && Auth::id()) {
                $movement->created_by = Auth::id();
            }
        });
    }

    /**
     * Generate sequential voucher reference per movement type + year:
     * BE-YYYY-0001 (stock_in), BS-YYYY-0001 (stock_out), BR-YYYY-0001 (return), BA-YYYY-0001 (adjustment).
     */
    public static function generateNextReference(string $type, ?string $date = null): string
    {
        $code = self::TYPE_PREFIX_MAP[$type] ?? 'BM';
        try {
            $year = $date ? Carbon::parse($date)->format('Y') : date('Y');
        } catch (\Throwable) {
            $year = date('Y');
        }

        $prefix = "{$code}-{$year}-";
        $refs = static::withTrashed()
            ->where('reference', 'like', $prefix . '%')
            ->pluck('reference');

        $maxSeq = 0;
        $pattern = '/^' . preg_quote($prefix, '/') . '(\d+)$/i';
        foreach ($refs as $ref) {
            if (preg_match($pattern, (string) $ref, $matches)) {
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

    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    public function clientInvoice(): BelongsTo
    {
        return $this->belongsTo(ClientInvoice::class, 'client_invoice_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function workforce(): BelongsTo
    {
        return $this->belongsTo(Workforce::class, 'workforce_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
