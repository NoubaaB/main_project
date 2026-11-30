<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SupplierPaymentOrder extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'order_number',
        'date',
        'execution_date',
        'supplier_id',
        'payment_method',
        'currency',
        'total_amount',
        'amount_in_words',
        'charge_bearer',
        'city',
        'payer_company_name',
        'payer_bank_name',
        'payer_bank_agency',
        'payer_rib',
        'payer_iban',
        'payer_swift',
        'beneficiary_name',
        'beneficiary_ice',
        'beneficiary_address',
        'beneficiary_bank_name',
        'beneficiary_bank_agency',
        'beneficiary_rib',
        'beneficiary_iban',
        'beneficiary_swift',
        'motif',
        'notes',
        'status',
        'print_counter',
        'created_by',
        'approved_by',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'execution_date' => 'date:Y-m-d',
        'supplier_id' => 'integer',
        'total_amount' => 'decimal:2',
        'print_counter' => 'integer',
        'created_by' => 'integer',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(SupplierPaymentOrderInvoice::class, 'supplier_payment_order_id');
    }

    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(
            SupplierInvoice::class,
            'supplier_payment_order_invoices',
            'supplier_payment_order_id',
            'supplier_invoice_id'
        )->withPivot([
            'allocated_amount',
            'invoice_reference',
            'invoice_date',
            'invoice_due_date',
            'invoice_total_ttc',
        ])->withTimestamps();
    }
}
