<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ClientInvoice extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date:Y-m-d',
        'payment_delay_days' => 'integer',
        'tracking_numbers' => 'array',
        'total_price' => 'decimal:2',
        'tva_amount' => 'decimal:2',
        'subtotal_ht' => 'decimal:2',
        'total_ttc' => 'decimal:2',
        'total_weight' => 'decimal:2',
        'export_details' => 'array',
        'total_gross_weight' => 'decimal:2',
        'tax_percentage' => 'decimal:2',
        'print_counter' => 'integer',
    ];

    protected $appends = ['shipping_ids', 'production_ids'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function shippings(): HasMany
    {
        return $this->hasMany(Shipping::class, 'invoice_id');
    }

    public function productions(): HasMany
    {
        return $this->hasMany(Production::class, 'client_invoice_id');
    }

    public function sparePartItems(): HasMany
    {
        return $this->hasMany(SparePartInvoiceItem::class, 'client_invoice_id');
    }

    public function sparePartMovements(): HasMany
    {
        return $this->hasMany(SparePartMovement::class, 'client_invoice_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ClientPayment::class);
    }

    public function clientPayments(): HasMany
    {
        return $this->hasMany(ClientPayment::class);
    }

    protected function shippingIds(): Attribute
    {
        return Attribute::get(fn() => $this->shippings->pluck('id')->toArray());
    }

    protected function productionIds(): Attribute
    {
        return Attribute::get(fn() => $this->productions->pluck('id')->toArray());
    }
}
