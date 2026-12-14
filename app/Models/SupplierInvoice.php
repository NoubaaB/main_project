<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SupplierInvoice extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'date',
        'due_date',
        'payment_delay_days',
        'tracking_numbers',
        'type_invoice',
        'total_price',
        'tax_percentage',
        'tva_amount',
        'subtotal_ht',
        'total_ttc',
        'total_weight',
        'print_counter',
        'supplier_id',
    ];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date:Y-m-d',
        'payment_delay_days' => 'integer',
        'tracking_numbers' => 'array',
        'total_price' => 'decimal:2',
        'tax_percentage' => 'decimal:2',
        'tva_amount' => 'decimal:2',
        'subtotal_ht' => 'decimal:2',
        'total_ttc' => 'decimal:2',
        'total_weight' => 'decimal:2',
        'print_counter' => 'integer',
    ];

    // ─── Relations ─────────────────────────────────────────────

    public function charges()
    {
        return $this->hasMany(Charge::class, 'invoice_id');
    }

    public function productions()
    {
        return $this->hasMany(Production::class, 'supplier_invoice_id');
    }

    public function sparePartItems()
    {
        return $this->hasMany(SparePartInvoiceItem::class, 'supplier_invoice_id');
    }

    public function sparePartMovements()
    {
        return $this->hasMany(SparePartMovement::class, 'supplier_invoice_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function payments()
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function supplierPayments()
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function paymentOrderItems()
    {
        return $this->hasMany(SupplierPaymentOrderInvoice::class, 'supplier_invoice_id');
    }

    public function paymentOrders()
    {
        return $this->belongsToMany(
            SupplierPaymentOrder::class,
            'supplier_payment_order_invoices',
            'supplier_invoice_id',
            'supplier_payment_order_id'
        )->withPivot([
            'allocated_amount',
            'invoice_reference',
            'invoice_date',
            'invoice_due_date',
            'invoice_total_ttc',
        ])->withTimestamps();
    }
}
