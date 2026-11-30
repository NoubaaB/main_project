<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPaymentOrderInvoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'supplier_payment_order_id',
        'supplier_invoice_id',
        'allocated_amount',
        'invoice_reference',
        'invoice_date',
        'invoice_due_date',
        'invoice_total_ttc',
    ];

    protected $casts = [
        'supplier_payment_order_id' => 'integer',
        'supplier_invoice_id' => 'integer',
        'allocated_amount' => 'decimal:2',
        'invoice_date' => 'date:Y-m-d',
        'invoice_due_date' => 'date:Y-m-d',
        'invoice_total_ttc' => 'decimal:2',
    ];

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(SupplierPaymentOrder::class, 'supplier_payment_order_id');
    }

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }
}
