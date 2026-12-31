<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notification extends Model
{
    protected $fillable = [
        'user_id',
        'type',
        'action',
        'record_id',
        'data',
        'actor_name',
        'actor_id',
        'permission_key',
        'read_at',
    ];

    protected $casts = [
        'data'    => 'array',
        'read_at' => 'datetime',
    ];

    protected static function booted()
    {
        static::created(function (Notification $notification) {
            try {
                if ($notification->user_id) {
                    $webPush = app(\App\Services\WebPushService::class);
                    $snapshot = is_array($notification->data) ? $notification->data : (json_decode($notification->data, true) ?: []);
                    $payload = $webPush->buildModelPayload(
                        $notification->type ?: 'Notification',
                        $notification->action ?: 'created',
                        (int)$notification->record_id,
                        $notification->actor_name ?: 'System',
                        $snapshot
                    );
                    $webPush->sendToUser($notification->user_id, $payload);
                    $ctxModel = $notification->type ?: 'Notification';
                    $ctxAction = $notification->action ?: 'created';
                    $webPush->recordDomainPushDispatch([(int) $notification->user_id], "{$ctxModel}:{$ctxAction}:" . (int) $notification->record_id);
                }
            } catch (\Throwable $e) {
                \Log::warning('[Notification] WebPush dispatch failed on created: ' . $e->getMessage());
            }
        });
    }

    /* ── Relationships ─────────────────────────────── */

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /* ── Scopes ────────────────────────────────────── */

    public function scopeUnread($query)
    {
        return $query->whereNull('read_at');
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    /* ── Helpers ───────────────────────────────────── */

    public function markAsRead(): void
    {
        if (!$this->read_at) {
            $this->update(['read_at' => now()]);
        }
    }

    /**
     * Map model names to the required permission key.
     * Only these models generate user-facing notifications.
     */
    public static function permissionMap(): array
    {
        return [
            'Charge'             => 'charges.view',
            'charge_reminder'    => 'charges.view',
            'Production'         => 'production.view',
            'QualityControl'     => 'quality_control.view',
            'QualityParameter'   => 'settings.quality',
            'QualityTemplate'    => 'settings.quality',
            'QualitySetting'     => 'settings.quality',
            'Shipping'           => 'shippings.view',
            'Inventory'          => 'inventory.view',
            'WarehouseTransfer'  => 'warehouse_transfers.view',
            'SupplierInvoice'      => 'supplier_invoices.view',
            'SupplierInvoiceDue'   => 'supplier_invoices.view',
            'SupplierPayment'      => 'supplier_invoices.settlement',
            'SupplierPaymentOrder' => 'supplier_invoices.view',
            'ClientInvoice'        => 'client_invoices.view',
            'ClientInvoiceDue'     => 'client_invoices.view',
            'ClientPayment'        => 'client_invoices.settlement',
            'StorageInvoice'       => 'warehouses.view',
            'OrderTransfer'      => 'supplier_invoices.view',
            'FortnightActivity'  => 'workforce.view',
            'CostConfiguration'  => 'settings.charges',
            'PackageTypePrice'   => 'settings.packages',
            'FishTypePrice'      => 'settings.fish',
            'GuanoTypePrice'     => 'settings.guano',
            'RapportANouveau'    => 'accounting.chef',
            'RecordIssue'        => '',
            'AiTriggerAlert'     => 'ai.triggers.view',
            'CustomChart'        => 'settings.charts',
            'SparePart'          => 'spare_parts.view',
            'SparePartCategory'  => 'spare_parts.view',
            'SparePartMovement'  => 'spare_parts.view',
        ];
    }

    /**
     * Map model names → frontend route name for navigation.
     */
    public static function routeMap(): array
    {
        return [
            'Charge'             => 'view_charge',
            'charge_reminder'    => 'view_charge',
            'Production'         => 'view_production',
            'QualityControl'     => 'quality_control',
            'QualityParameter'   => 'quality_management',
            'QualityTemplate'    => 'quality_management',
            'QualitySetting'     => 'quality_management',
            'Shipping'           => 'view_shipping',
            'Inventory'          => 'edit_inventory',
            'WarehouseTransfer'  => 'edit_warehouse_transfer',
            'SupplierInvoice'      => 'list_supplier_invoice',
            'SupplierInvoiceDue'   => 'list_supplier_invoice',
            'SupplierPayment'      => 'supplier_settlement',
            'SupplierPaymentOrder' => 'supplier_payment_orders',
            'ClientInvoice'        => 'list_client_invoice',
            'ClientInvoiceDue'     => 'list_client_invoice',
            'ClientPayment'        => 'client_settlement',
            'StorageInvoice'       => 'storage_invoices',
            'OrderTransfer'      => 'order_transfers_page',
            'FortnightActivity'  => 'fortnight_management',
            'CostConfiguration'  => 'cost_configuration_management',
            'PackageTypePrice'   => 'package_management',
            'FishTypePrice'      => 'fish_management',
            'GuanoTypePrice'     => 'guano_management',
            'RapportANouveau'    => 'list_supplier_invoice',
            'RecordIssue'        => '',
            'AiTriggerAlert'     => 'index',
            'CustomChart'        => 'chart_management',
            'SparePart'          => 'spare_parts_management',
            'SparePartCategory'  => 'spare_parts_management',
            'SparePartMovement'  => 'spare_parts_management',
        ];
    }
}
