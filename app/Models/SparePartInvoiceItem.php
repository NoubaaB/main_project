<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SparePartInvoiceItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'supplier_invoice_id',
        'client_invoice_id',
        'spare_part_id',
        'spare_part_movement_id',
        'date',
        'reference',
        'part_reference',
        'designation',
        'unit',
        'quantity',
        'unit_price',
        'total_price',
        'notes',
    ];

    protected $casts = [
        'supplier_invoice_id' => 'integer',
        'client_invoice_id' => 'integer',
        'spare_part_id' => 'integer',
        'spare_part_movement_id' => 'integer',
        'date' => 'date:Y-m-d',
        'quantity' => 'float',
        'unit_price' => 'float',
        'total_price' => 'float',
    ];

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    public function clientInvoice(): BelongsTo
    {
        return $this->belongsTo(ClientInvoice::class, 'client_invoice_id');
    }

    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(SparePartMovement::class, 'spare_part_movement_id');
    }
}
