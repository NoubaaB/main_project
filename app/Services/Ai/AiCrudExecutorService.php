<?php

namespace App\Services\Ai;

use App\Events\ModelChanged;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\Corporal;
use App\Models\CostConfiguration;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailInventory;
use App\Models\DetailInventoryCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\DetailWarehouseTransfer;
use App\Models\Fishery;
use App\Models\FishFamily;
use App\Models\FishProcessType;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\Formula;
use App\Models\FortnightActivity;
use App\Models\FortnightSetting;
use App\Models\GuanoType;
use App\Models\Inventory;
use App\Models\Notification;
use App\Models\OrderTransfer;
use App\Models\Origin;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\QualityControl;
use App\Models\RapportANouveau;
use App\Models\Section;
use App\Models\SejourRate;
use App\Models\Ship;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\StaticCharge;
use App\Models\StorageInvoice;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentOrder;
use App\Models\Team;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseCategory;
use App\Models\WarehouseTransfer;
use App\Models\WarehouseTransferCategory;
use App\Models\Workforce;
use App\Models\WorkforceMovement;
use App\Observers\ModelChangeObserver;
use App\Rules\WarehouseStockScopeRule;
use App\Services\MoroccanTaxService;
use App\Services\WarehouseCacheService;
use App\Services\WebPushService;
use App\Support\BroadcastPayloadHelper;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class AiCrudExecutorService
{
    /**
     * Warehouse foreign-key columns enforced per table scope ('merchandise' vs 'spare_parts').
     *
     * @var array<string, array<string, string>>
     */
    private const WAREHOUSE_SCOPE_RULES = [
        'detail_charges' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE],
        'detail_productions' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE],
        'detail_shippings' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE],
        'detail_inventories' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE],
        'detail_warehouse_transfers' => [
            'source_warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE,
            'destination_warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE,
        ],
        'warehouse_balances' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE],
        'sejour_rates' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE],
        'storage_invoices' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_MERCHANDISE],
        'spare_parts' => ['warehouse_id' => WarehouseStockScopeRule::SCOPE_SPARE_PARTS],
    ];

    /**
     * Sensitive tables strictly forbidden from AI CRUD mutations.
     *
     * @var array<int, string>
     */
    private const FORBIDDEN_TABLES = [
        'users',
        'roles',
        'permissions',
        'audit_logs',
        'notifications',
        'ai_conversations',
        'ai_messages',
        'ai_triggers',
        'ai_trigger_logs',
        'ai_query_messages',
        'ai_tool_calls',
        'ai_attachments',
        'ai_mutation_proposals',
        'ai_mutation_audit_logs',
        'chat_messages',
        'chat_conversations',
        'migrations',
        'sessions',
        'personal_access_tokens',
        'password_reset_tokens',
        'password_resets',
        'password_reset_logs',
        'mail_settings',
        'push_subscriptions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'websockets_statistics_entries',
    ];

    /**
     * Transactional ERP tables requiring dedicated domain services (never generic bulk AI CRUD).
     *
     * @var array<int, string>
     */
    public const TRANSACTIONAL_PROTECTED_TABLES = [
        'charges',
        'detail_charges',
        'charge_truck',
        'productions',
        'detail_productions',
        'quality_controls',
        'quality_control_items',
        'shippings',
        'detail_shippings',
        'shipping_truck',
        'warehouse_balances',
        'warehouse_balance_operations',
        'warehouse_stock_resets',
        'warehouse_transfers',
        'detail_warehouse_transfers',
        'warehouse_transfer_truck',
        'inventories',
        'detail_inventories',
        'storage_invoices',
        'storage_invoice_lines',
        'supplier_invoices',
        'supplier_payments',
        'supplier_payment_orders',
        'supplier_payment_order_invoices',
        'fiscal_year_closings',
        'fiscal_year_closing_lines',
        'client_invoices',
        'client_payments',
        'client_fiscal_year_closings',
        'client_fiscal_year_closing_lines',
        'order_transfers',
        'order_transfer_beneficiaries',
        'rapport_a_nouveaus',
        'profit_and_loss_accounts',
        'spare_part_invoice_items',
        'fortnight_activities',
        'workforce_fortnight_payments',
        'workforce_movements',
    ];

    /**
     * Complete ERP table -> Eloquent model, RBAC permission map, module metadata & routes.
     *
     * @var array<string, array<string, mixed>>
     */
    private const TABLE_REGISTRY = [
        'charges' => [
            'model' => Charge::class,
            'model_name' => 'Charge',
            'route' => '/charges/list_charge',
            'color' => '#42A5F5',
            'icon' => 'mdi-truck-cargo-container',
            'perms' => ['insert' => ['charges.create'], 'update' => ['charges.edit'], 'delete' => ['charges.delete']],
        ],
        'detail_charges' => [
            'model' => DetailCharge::class,
            'model_name' => 'DetailCharge',
            'route' => '/charges/list_charge',
            'color' => '#42A5F5',
            'icon' => 'mdi-truck-cargo-container',
            'perms' => ['insert' => ['charges.create'], 'update' => ['charges.edit'], 'delete' => ['charges.delete']],
        ],
        'static_charges' => [
            'model' => StaticCharge::class,
            'model_name' => 'StaticCharge',
            'route' => '/parameters/static-charge-management',
            'color' => '#42A5F5',
            'icon' => 'mdi-cash-lock-open',
            'perms' => ['insert' => ['settings.static_charges', 'settings.manage'], 'update' => ['settings.static_charges', 'settings.manage'], 'delete' => ['settings.static_charges', 'settings.manage']],
        ],
        'productions' => [
            'model' => Production::class,
            'model_name' => 'Production',
            'route' => '/production/list',
            'color' => '#00897B',
            'icon' => 'mdi-factory',
            'perms' => ['insert' => ['production.create'], 'update' => ['production.edit'], 'delete' => ['production.delete']],
        ],
        'detail_productions' => [
            'model' => DetailProduction::class,
            'model_name' => 'DetailProduction',
            'route' => '/production/list',
            'color' => '#00897B',
            'icon' => 'mdi-factory',
            'perms' => ['insert' => ['production.create'], 'update' => ['production.edit'], 'delete' => ['production.delete']],
        ],
        'quality_controls' => [
            'model' => QualityControl::class,
            'model_name' => 'QualityControl',
            'route' => '/production/list',
            'color' => '#00897B',
            'icon' => 'mdi-clipboard-check-outline',
            'perms' => ['insert' => ['quality_control.create'], 'update' => ['quality_control.edit'], 'delete' => ['quality_control.delete']],
        ],
        'shippings' => [
            'model' => Shipping::class,
            'model_name' => 'Shipping',
            'route' => '/shippings/list_shipping',
            'color' => '#4643a0',
            'icon' => 'mdi-package-variant-closed',
            'perms' => ['insert' => ['shippings.create'], 'update' => ['shippings.edit'], 'delete' => ['shippings.delete']],
        ],
        'detail_shippings' => [
            'model' => DetailShipping::class,
            'model_name' => 'DetailShipping',
            'route' => '/shippings/list_shipping',
            'color' => '#4643a0',
            'icon' => 'mdi-package-variant-closed',
            'perms' => ['insert' => ['shippings.create'], 'update' => ['shippings.edit'], 'delete' => ['shippings.delete']],
        ],
        'suppliers' => [
            'model' => Supplier::class,
            'model_name' => 'Supplier',
            'route' => '/parameters/supplier-management',
            'color' => '#E65100',
            'icon' => 'mdi-truck-delivery',
            'perms' => ['insert' => ['settings.manage', 'charges.create'], 'update' => ['settings.manage', 'charges.edit'], 'delete' => ['settings.manage', 'charges.delete']],
        ],
        'clients' => [
            'model' => Client::class,
            'model_name' => 'Client',
            'route' => '/parameters/client-management',
            'color' => '#00838F',
            'icon' => 'mdi-account-tie',
            'perms' => ['insert' => ['settings.manage', 'shippings.create'], 'update' => ['settings.manage', 'shippings.edit'], 'delete' => ['settings.manage', 'shippings.delete']],
        ],
        'warehouses' => [
            'model' => Warehouse::class,
            'model_name' => 'Warehouse',
            'route' => '/warehouses',
            'color' => '#a21ee5',
            'icon' => 'mdi-warehouse',
            'perms' => ['insert' => ['warehouses.create'], 'update' => ['warehouses.edit'], 'delete' => ['warehouses.delete']],
        ],
        'warehouse_balances' => [
            'model' => WarehouseBalance::class,
            'model_name' => 'WarehouseBalance',
            'route' => '/warehouses',
            'color' => '#a21ee5',
            'icon' => 'mdi-warehouse',
            'perms' => ['insert' => ['warehouses.create'], 'update' => ['warehouses.edit'], 'delete' => ['warehouses.delete']],
        ],
        'warehouse_balance_operations' => [
            'model' => WarehouseBalanceOperation::class,
            'model_name' => 'WarehouseBalanceOperation',
            'route' => '/warehouses',
            'color' => '#a21ee5',
            'icon' => 'mdi-warehouse',
            'perms' => ['insert' => ['warehouses.create'], 'update' => ['warehouses.edit'], 'delete' => ['warehouses.delete']],
        ],
        'sejour_rates' => [
            'model' => SejourRate::class,
            'model_name' => 'SejourRate',
            'route' => '/warehouses',
            'color' => '#a21ee5',
            'icon' => 'mdi-warehouse',
            'perms' => ['insert' => ['warehouses.sejour_rates', 'warehouses.edit'], 'update' => ['warehouses.sejour_rates', 'warehouses.edit'], 'delete' => ['warehouses.sejour_rates', 'warehouses.delete']],
        ],
        'storage_invoices' => [
            'model' => StorageInvoice::class,
            'model_name' => 'StorageInvoice',
            'route' => '/storage-invoices',
            'color' => '#a21ee5',
            'icon' => 'mdi-receipt-text-outline',
            'perms' => ['insert' => ['warehouses.storage_invoices'], 'update' => ['warehouses.storage_invoices'], 'delete' => ['warehouses.storage_invoices']],
        ],
        'inventories' => [
            'model' => Inventory::class,
            'model_name' => 'Inventory',
            'route' => '/inventory/list',
            'color' => '#6D4C41',
            'icon' => 'mdi-clipboard-text-clock-outline',
            'perms' => ['insert' => ['inventory.create'], 'update' => ['inventory.edit'], 'delete' => ['inventory.delete']],
        ],
        'detail_inventories' => [
            'model' => DetailInventory::class,
            'model_name' => 'DetailInventory',
            'route' => '/inventory/list',
            'color' => '#6D4C41',
            'icon' => 'mdi-clipboard-text-clock-outline',
            'perms' => ['insert' => ['inventory.create'], 'update' => ['inventory.edit'], 'delete' => ['inventory.delete']],
        ],
        'warehouse_transfers' => [
            'model' => WarehouseTransfer::class,
            'model_name' => 'WarehouseTransfer',
            'route' => '/warehouse-transfers/list',
            'color' => '#F9A825',
            'icon' => 'mdi-swap-horizontal',
            'perms' => ['insert' => ['warehouse_transfers.create'], 'update' => ['warehouse_transfers.edit'], 'delete' => ['warehouse_transfers.delete']],
        ],
        'detail_warehouse_transfers' => [
            'model' => DetailWarehouseTransfer::class,
            'model_name' => 'DetailWarehouseTransfer',
            'route' => '/warehouse-transfers/list',
            'color' => '#F9A825',
            'icon' => 'mdi-swap-horizontal',
            'perms' => ['insert' => ['warehouse_transfers.create'], 'update' => ['warehouse_transfers.edit'], 'delete' => ['warehouse_transfers.delete']],
        ],
        'spare_parts' => [
            'model' => SparePart::class,
            'model_name' => 'SparePart',
            'route' => '/spare-parts',
            'color' => '#2563EB',
            'icon' => 'mdi-tools',
            'perms' => [
                'insert' => ['spare_parts.create'],
                'update' => ['spare_parts.edit'],
                'delete' => ['spare_parts.delete'],
                'stock_in' => ['spare_parts.stock_in'],
                'stock_out' => ['spare_parts.stock_out'],
                'return' => ['spare_parts.edit', 'spare_parts.stock_in', 'spare_parts.stock_out'],
                'adjustment' => ['spare_parts.edit', 'spare_parts.stock_in', 'spare_parts.stock_out'],
            ],
        ],
        'spare_part_categories' => [
            'model' => SparePartCategory::class,
            'model_name' => 'SparePartCategory',
            'route' => '/spare-parts',
            'color' => '#2563EB',
            'icon' => 'mdi-tools',
            'perms' => [
                'insert' => ['spare_parts.create'],
                'update' => ['spare_parts.edit'],
                'delete' => ['spare_parts.delete'],
            ],
        ],
        'spare_part_movements' => [
            'model' => SparePartMovement::class,
            'model_name' => 'SparePartMovement',
            'route' => '/spare-parts',
            'color' => '#2563EB',
            'icon' => 'mdi-tools',
            'perms' => [
                'insert' => ['spare_parts.stock_in', 'spare_parts.stock_out', 'spare_parts.edit'],
                'update' => ['spare_parts.edit'],
                'delete' => ['spare_parts.delete'],
                'stock_in' => ['spare_parts.stock_in'],
                'stock_out' => ['spare_parts.stock_out'],
                'return' => ['spare_parts.edit', 'spare_parts.stock_in', 'spare_parts.stock_out'],
                'adjustment' => ['spare_parts.edit', 'spare_parts.stock_in', 'spare_parts.stock_out'],
            ],
        ],
        'fish_types' => [
            'model' => FishType::class,
            'model_name' => 'FishType',
            'route' => '/parameters/fish-management',
            'color' => '#00838F',
            'icon' => 'mdi-fish',
            'perms' => ['insert' => ['settings.fish', 'settings.manage'], 'update' => ['settings.fish', 'settings.manage'], 'delete' => ['settings.fish', 'settings.manage']],
        ],
        'fish_families' => [
            'model' => FishFamily::class,
            'model_name' => 'FishFamily',
            'route' => '/parameters/fish-management',
            'color' => '#00838F',
            'icon' => 'mdi-fish',
            'perms' => ['insert' => ['settings.fish', 'settings.manage'], 'update' => ['settings.fish', 'settings.manage'], 'delete' => ['settings.fish', 'settings.manage']],
        ],
        'fish_process_types' => [
            'model' => FishProcessType::class,
            'model_name' => 'FishProcessType',
            'route' => '/parameters/fish-management',
            'color' => '#00838F',
            'icon' => 'mdi-fish',
            'perms' => ['insert' => ['settings.fish', 'settings.manage'], 'update' => ['settings.fish', 'settings.manage'], 'delete' => ['settings.fish', 'settings.manage']],
        ],
        'fish_type_waps' => [
            'model' => FishTypeWap::class,
            'model_name' => 'FishTypeWap',
            'route' => '/parameters/fish-management',
            'color' => '#00838F',
            'icon' => 'mdi-fish',
            'perms' => ['insert' => ['settings.fish', 'settings.manage'], 'update' => ['settings.fish', 'settings.manage'], 'delete' => ['settings.fish', 'settings.manage']],
        ],
        'workforces' => [
            'model' => Workforce::class,
            'model_name' => 'Workforce',
            'route' => '/workforce/management',
            'color' => '#1565C0',
            'icon' => 'mdi-account-multiple',
            'perms' => ['insert' => ['workforce.create'], 'update' => ['workforce.edit'], 'delete' => ['workforce.delete']],
        ],
        'sections' => [
            'model' => Section::class,
            'model_name' => 'Section',
            'route' => '/workforce/sections',
            'color' => '#1565C0',
            'icon' => 'mdi-sitemap-outline',
            'perms' => ['insert' => ['workforce.sections', 'workforce.create'], 'update' => ['workforce.sections', 'workforce.edit'], 'delete' => ['workforce.sections', 'workforce.delete']],
        ],
        'corporals' => [
            'model' => Corporal::class,
            'model_name' => 'Corporal',
            'route' => '/workforce/corporals',
            'color' => '#1565C0',
            'icon' => 'mdi-account-tie',
            'perms' => ['insert' => ['workforce.corporals', 'workforce.create'], 'update' => ['workforce.corporals', 'workforce.edit'], 'delete' => ['workforce.corporals', 'workforce.delete']],
        ],
        'teams' => [
            'model' => Team::class,
            'model_name' => 'Team',
            'route' => '/workforce/teams',
            'color' => '#1565C0',
            'icon' => 'mdi-account-group',
            'perms' => ['insert' => ['workforce.teams', 'workforce.create'], 'update' => ['workforce.teams', 'workforce.edit'], 'delete' => ['workforce.teams', 'workforce.delete']],
        ],
        'fortnight_activities' => [
            'model' => FortnightActivity::class,
            'model_name' => 'FortnightActivity',
            'route' => '/workforce/fortnight',
            'color' => '#1565C0',
            'icon' => 'mdi-calendar-month',
            'perms' => ['insert' => ['workforce.fortnight', 'workforce.create'], 'update' => ['workforce.fortnight', 'workforce.edit'], 'delete' => ['workforce.fortnight', 'workforce.delete']],
        ],
        'workforce_movements' => [
            'model' => WorkforceMovement::class,
            'model_name' => 'WorkforceMovement',
            'route' => '/workforce/absence-movement',
            'color' => '#1565C0',
            'icon' => 'mdi-account-clock-outline',
            'perms' => ['insert' => ['workforce.absence', 'workforce.create'], 'update' => ['workforce.absence', 'workforce.edit'], 'delete' => ['workforce.absence', 'workforce.delete']],
        ],
        'supplier_invoices' => [
            'model' => SupplierInvoice::class,
            'model_name' => 'SupplierInvoice',
            'route' => '/supplier_invoice/list_supplier_invoice',
            'color' => '#E65100',
            'icon' => 'mdi-file-document-multiple',
            'perms' => ['insert' => ['supplier_invoices.create'], 'update' => ['supplier_invoices.edit'], 'delete' => ['supplier_invoices.delete']],
        ],
        'supplier_payments' => [
            'model' => SupplierPayment::class,
            'model_name' => 'SupplierPayment',
            'route' => '/supplier_invoice/supplier_settlement',
            'color' => '#E65100',
            'icon' => 'mdi-cash-register',
            'perms' => ['insert' => ['supplier_invoices.create', 'supplier_invoices.settlement'], 'update' => ['supplier_invoices.edit', 'supplier_invoices.settlement'], 'delete' => ['supplier_invoices.delete']],
        ],
        'supplier_payment_orders' => [
            'model' => SupplierPaymentOrder::class,
            'model_name' => 'SupplierPaymentOrder',
            'route' => '/supplier_invoice/payment_orders',
            'color' => '#E65100',
            'icon' => 'mdi-bank-transfer-out',
            'perms' => ['insert' => ['supplier_invoices.create', 'supplier_invoices.settlement'], 'update' => ['supplier_invoices.edit', 'supplier_invoices.settlement'], 'delete' => ['supplier_invoices.delete']],
        ],
        'client_invoices' => [
            'model' => ClientInvoice::class,
            'model_name' => 'ClientInvoice',
            'route' => '/client_invoice/list_client_invoice',
            'color' => '#00838F',
            'icon' => 'mdi-file-document-multiple',
            'perms' => ['insert' => ['client_invoices.create'], 'update' => ['client_invoices.edit'], 'delete' => ['client_invoices.delete']],
        ],
        'client_payments' => [
            'model' => ClientPayment::class,
            'model_name' => 'ClientPayment',
            'route' => '/client_invoice/client_settlement',
            'color' => '#00838F',
            'icon' => 'mdi-cash-register',
            'perms' => ['insert' => ['client_invoices.create', 'client_invoices.settlement'], 'update' => ['client_invoices.edit', 'client_invoices.settlement'], 'delete' => ['client_invoices.delete']],
        ],
        'order_transfers' => [
            'model' => OrderTransfer::class,
            'model_name' => 'OrderTransfer',
            'route' => '/order-transfers',
            'color' => '#00897B',
            'icon' => 'mdi-bank-transfer',
            'perms' => ['insert' => ['order_transfers.create'], 'update' => ['order_transfers.edit'], 'delete' => ['order_transfers.delete']],
        ],
        'rapport_a_nouveaus' => [
            'model' => RapportANouveau::class,
            'model_name' => 'RapportANouveau',
            'route' => '/supplier_invoice/list_supplier_invoice',
            'color' => '#7B1FA2',
            'icon' => 'mdi-book-open-page-variant-outline',
            'perms' => ['insert' => ['accounting.chef'], 'update' => ['accounting.chef'], 'delete' => ['accounting.chef']],
        ],
        'charge_categories' => [
            'model' => ChargeCategory::class,
            'model_name' => 'ChargeCategory',
            'route' => '/parameters/charge-management',
            'color' => '#42A5F5',
            'icon' => 'mdi-shape-outline',
            'perms' => ['insert' => ['settings.charges', 'settings.manage'], 'update' => ['settings.charges', 'settings.manage'], 'delete' => ['settings.charges', 'settings.manage']],
        ],
        'detail_charge_categories' => [
            'model' => DetailChargeCategory::class,
            'model_name' => 'DetailChargeCategory',
            'route' => '/parameters/charge-management',
            'color' => '#42A5F5',
            'icon' => 'mdi-shape-outline',
            'perms' => ['insert' => ['settings.charges', 'settings.manage'], 'update' => ['settings.charges', 'settings.manage'], 'delete' => ['settings.charges', 'settings.manage']],
        ],
        'production_categories' => [
            'model' => ProductionCategory::class,
            'model_name' => 'ProductionCategory',
            'route' => '/parameters/production-management',
            'color' => '#00897B',
            'icon' => 'mdi-cog-outline',
            'perms' => ['insert' => ['settings.production', 'settings.manage'], 'update' => ['settings.production', 'settings.manage'], 'delete' => ['settings.production', 'settings.manage']],
        ],
        'detail_production_categories' => [
            'model' => DetailProductionCategory::class,
            'model_name' => 'DetailProductionCategory',
            'route' => '/parameters/production-management',
            'color' => '#00897B',
            'icon' => 'mdi-cog-outline',
            'perms' => ['insert' => ['settings.production', 'settings.manage'], 'update' => ['settings.production', 'settings.manage'], 'delete' => ['settings.production', 'settings.manage']],
        ],
        'shipping_categories' => [
            'model' => ShippingCategory::class,
            'model_name' => 'ShippingCategory',
            'route' => '/parameters/shipping-management',
            'color' => '#4643a0',
            'icon' => 'mdi-tag-multiple-outline',
            'perms' => ['insert' => ['settings.shippings', 'settings.manage'], 'update' => ['settings.shippings', 'settings.manage'], 'delete' => ['settings.shippings', 'settings.manage']],
        ],
        'detail_shipping_categories' => [
            'model' => DetailShippingCategory::class,
            'model_name' => 'DetailShippingCategory',
            'route' => '/parameters/shipping-management',
            'color' => '#4643a0',
            'icon' => 'mdi-tag-multiple-outline',
            'perms' => ['insert' => ['settings.shippings', 'settings.manage'], 'update' => ['settings.shippings', 'settings.manage'], 'delete' => ['settings.shippings', 'settings.manage']],
        ],
        'warehouse_categories' => [
            'model' => WarehouseCategory::class,
            'model_name' => 'WarehouseCategory',
            'route' => '/parameters/warehouse-management',
            'color' => '#a21ee5',
            'icon' => 'mdi-warehouse',
            'perms' => ['insert' => ['settings.warehouses', 'settings.manage'], 'update' => ['settings.warehouses', 'settings.manage'], 'delete' => ['settings.warehouses', 'settings.manage']],
        ],
        'detail_inventory_categories' => [
            'model' => DetailInventoryCategory::class,
            'model_name' => 'DetailInventoryCategory',
            'route' => '/parameters/detail-inventory-category-management',
            'color' => '#6D4C41',
            'icon' => 'mdi-clipboard-text-clock-outline',
            'perms' => ['insert' => ['settings.inventory_categories', 'settings.manage'], 'update' => ['settings.inventory_categories', 'settings.manage'], 'delete' => ['settings.inventory_categories', 'settings.manage']],
        ],
        'warehouse_transfer_categories' => [
            'model' => WarehouseTransferCategory::class,
            'model_name' => 'WarehouseTransferCategory',
            'route' => '/parameters/warehouse-transfer-category-management',
            'color' => '#F9A825',
            'icon' => 'mdi-swap-horizontal',
            'perms' => ['insert' => ['settings.transfer_categories', 'settings.manage'], 'update' => ['settings.transfer_categories', 'settings.manage'], 'delete' => ['settings.transfer_categories', 'settings.manage']],
        ],
        'guano_types' => [
            'model' => GuanoType::class,
            'model_name' => 'GuanoType',
            'route' => '/parameters/guano-management',
            'color' => '#388E3C',
            'icon' => 'mdi-leaf',
            'perms' => ['insert' => ['settings.guano', 'settings.manage'], 'update' => ['settings.guano', 'settings.manage'], 'delete' => ['settings.guano', 'settings.manage']],
        ],
        'package_types' => [
            'model' => PackageType::class,
            'model_name' => 'PackageType',
            'route' => '/parameters/package-management',
            'color' => '#546E7A',
            'icon' => 'mdi-package-variant-closed',
            'perms' => ['insert' => ['settings.packages', 'settings.manage'], 'update' => ['settings.packages', 'settings.manage'], 'delete' => ['settings.packages', 'settings.manage']],
        ],
        'package_secondary_configs' => [
            'model' => PackageSecondaryConfig::class,
            'model_name' => 'PackageSecondaryConfig',
            'route' => '/parameters/package-management',
            'color' => '#546E7A',
            'icon' => 'mdi-package-variant-closed',
            'perms' => ['insert' => ['settings.packages', 'settings.manage'], 'update' => ['settings.packages', 'settings.manage'], 'delete' => ['settings.packages', 'settings.manage']],
        ],
        'formulas' => [
            'model' => Formula::class,
            'model_name' => 'Formula',
            'route' => '/parameters/production-management',
            'color' => '#00897B',
            'icon' => 'mdi-function-variant',
            'perms' => ['insert' => ['settings.production', 'settings.manage'], 'update' => ['settings.production', 'settings.manage'], 'delete' => ['settings.production', 'settings.manage']],
        ],
        'cost_configurations' => [
            'model' => CostConfiguration::class,
            'model_name' => 'CostConfiguration',
            'route' => '/parameters/cost-configuration-management',
            'color' => '#D81B60',
            'icon' => 'mdi-calculator-variant-outline',
            'perms' => ['insert' => ['settings.cost_configuration', 'settings.manage'], 'update' => ['settings.cost_configuration', 'settings.manage'], 'delete' => ['settings.cost_configuration', 'settings.manage']],
        ],
        'fortnight_settings' => [
            'model' => FortnightSetting::class,
            'model_name' => 'FortnightSetting',
            'route' => '/parameters/fortnight-settings',
            'color' => '#1565C0',
            'icon' => 'mdi-calendar-clock',
            'perms' => ['insert' => ['settings.fortnight', 'settings.manage'], 'update' => ['settings.fortnight', 'settings.manage'], 'delete' => ['settings.fortnight', 'settings.manage']],
        ],
        'fisheries' => [
            'model' => Fishery::class,
            'model_name' => 'Fishery',
            'route' => '/parameters/company-settings',
            'color' => '#1E88E5',
            'icon' => 'mdi-anchor',
            'perms' => ['insert' => ['settings.manage'], 'update' => ['settings.manage'], 'delete' => ['settings.manage']],
        ],
        'ships' => [
            'model' => Ship::class,
            'model_name' => 'Ship',
            'route' => '/parameters/company-settings',
            'color' => '#1E88E5',
            'icon' => 'mdi-ferry',
            'perms' => ['insert' => ['settings.manage'], 'update' => ['settings.manage'], 'delete' => ['settings.manage']],
        ],
        'origins' => [
            'model' => Origin::class,
            'model_name' => 'Origin',
            'route' => '/parameters/company-settings',
            'color' => '#1E88E5',
            'icon' => 'mdi-map-marker-outline',
            'perms' => ['insert' => ['settings.manage'], 'update' => ['settings.manage'], 'delete' => ['settings.manage']],
        ],
        'trucks' => [
            'model' => Truck::class,
            'model_name' => 'Truck',
            'route' => '/parameters/company-settings',
            'color' => '#1E88E5',
            'icon' => 'mdi-truck-outline',
            'perms' => ['insert' => ['settings.manage'], 'update' => ['settings.manage'], 'delete' => ['settings.manage']],
        ],
    ];

    public function isTransactionalTable(string $table): bool
    {
        $clean = strtolower(trim($table));

        return $clean !== '' && in_array($clean, self::TRANSACTIONAL_PROTECTED_TABLES, true);
    }

    /**
     * Check whether the user is permitted to perform the CRUD operation on the target table.
     *
     * @return array{allowed: bool, required_permission: string, matched_permissions: array<int, string>, table: string, operation: string, domain_service_required?: bool}
     */
    public function checkPermission(User $user, string $table, string $operation): array
    {
        $cleanTable = strtolower(trim($table));
        $op = $this->normalizeOperation($operation);

        if ($cleanTable === '' || in_array($cleanTable, self::FORBIDDEN_TABLES, true)) {
            return [
                'allowed' => false,
                'required_permission' => 'system.protected',
                'matched_permissions' => [],
                'table' => $cleanTable,
                'operation' => $op,
            ];
        }

        if ($this->isTransactionalTable($cleanTable)) {
            return [
                'allowed' => false,
                'required_permission' => 'domain.service_required',
                'domain_service_required' => true,
                'matched_permissions' => [],
                'table' => $cleanTable,
                'operation' => $op,
            ];
        }

        if (!isset(self::TABLE_REGISTRY[$cleanTable]) || !Schema::hasTable($cleanTable)) {
            return [
                'allowed' => false,
                'required_permission' => 'table.unmapped',
                'matched_permissions' => [],
                'table' => $cleanTable,
                'operation' => $op,
            ];
        }

        $meta = self::TABLE_REGISTRY[$cleanTable];
        $candidates = $meta['perms'][$op] ?? [];
        if (empty($candidates)) {
            return [
                'allowed' => false,
                'required_permission' => 'table.unmapped',
                'matched_permissions' => [],
                'table' => $cleanTable,
                'operation' => $op,
            ];
        }
        $requiredPrimary = $candidates[0];

        if ($user->isSuperAdmin()) {
            return [
                'allowed' => true,
                'required_permission' => $requiredPrimary,
                'matched_permissions' => $candidates,
                'table' => $cleanTable,
                'operation' => $op,
            ];
        }

        foreach ($candidates as $perm) {
            if ($user->hasPermission($perm)) {
                return [
                    'allowed' => true,
                    'required_permission' => $perm,
                    'matched_permissions' => $candidates,
                    'table' => $cleanTable,
                    'operation' => $op,
                ];
            }
        }

        return [
            'allowed' => false,
            'required_permission' => $requiredPrimary,
            'matched_permissions' => $candidates,
            'table' => $cleanTable,
            'operation' => $op,
        ];
    }

    /**
     * Validate and preview a CRUD action (without mutating the database), returning row estimate and RBAC gate result.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function previewAction(User $user, array $spec, array $excelData = []): array
    {
        $op = $this->normalizeOperation((string) ($spec['operation'] ?? $spec['action'] ?? ''));
        $table = strtolower(trim((string) ($spec['table'] ?? '')));

        if ($op === '' || $table === '') {
            return [
                'ok' => false,
                'status' => 422,
                'permission_denied' => false,
                'message' => 'Missing CRUD operation or target table.',
            ];
        }

        if (in_array($table, self::FORBIDDEN_TABLES, true)) {
            return [
                'ok' => false,
                'executed' => false,
                'status' => 403,
                'permission_denied' => true,
                'required_permission' => 'system.protected',
                'operation' => $op,
                'table' => $table,
                'message' => "Table '{$table}' is protected and cannot be modified via AI CRUD.",
            ];
        }

        if ($this->isTransactionalTable($table)) {
            return [
                'ok' => false,
                'executed' => false,
                'status' => 403,
                'permission_denied' => true,
                'domain_service_required' => true,
                'required_permission' => 'domain.service_required',
                'operation' => $op,
                'table' => $table,
                'message' => "Table '{$table}' is a transactional ERP table and requires its dedicated domain service instead of generic AI CRUD.",
            ];
        }

        $isMovementOp = $this->isSparePartMovementOp($op);
        if ($isMovementOp && !in_array($table, ['spare_parts', 'spare_part_movements'], true)) {
            return [
                'ok' => false,
                'status' => 422,
                'permission_denied' => false,
                'operation' => $op,
                'table' => $table,
                'message' => "Operation '{$op}' is only supported for spare_part_movements or spare_parts.",
            ];
        }

        $effectiveTable = $isMovementOp ? 'spare_part_movements' : $table;

        if (!isset(self::TABLE_REGISTRY[$effectiveTable])) {
            return [
                'ok' => false,
                'executed' => false,
                'status' => 403,
                'permission_denied' => true,
                'required_permission' => 'table.unmapped',
                'operation' => $op,
                'table' => $effectiveTable,
                'message' => "Table '{$effectiveTable}' is not registered for AI CRUD mutations.",
            ];
        }

        if (!Schema::hasTable($effectiveTable)) {
            return [
                'ok' => false,
                'status' => 422,
                'permission_denied' => false,
                'operation' => $op,
                'table' => $effectiveTable,
                'message' => "Unknown table '{$effectiveTable}'.",
            ];
        }

        $permCheck = $this->checkPermission($user, $effectiveTable, $op);
        if (!$permCheck['allowed']) {
            return [
                'ok' => false,
                'executed' => false,
                'status' => 403,
                'permission_denied' => true,
                'required_permission' => $permCheck['required_permission'],
                'operation' => $op,
                'table' => $effectiveTable,
                'message' => "Permission denied: role lacks '{$permCheck['required_permission']}' required to {$op} on '{$effectiveTable}'.",
            ];
        }

        $meta = $this->resolveTableMeta($effectiveTable);
        $estimatedCount = 0;

        if ($effectiveTable === 'spare_part_movements' && ($op === 'insert' || $isMovementOp)) {
            $rows = $this->buildSparePartMovementRows($op, $table, $spec, $excelData);
            foreach ($rows as $row) {
                $rowType = $this->normalizeMovementType((string) ($row['type'] ?? ($isMovementOp ? $op : '')));
                if ($rowType !== '') {
                    $rowPerm = $this->checkPermission($user, 'spare_part_movements', $rowType);
                    if (!$rowPerm['allowed']) {
                        return [
                            'ok' => false,
                            'executed' => false,
                            'status' => 403,
                            'permission_denied' => true,
                            'required_permission' => $rowPerm['required_permission'],
                            'operation' => $rowType,
                            'table' => 'spare_part_movements',
                            'message' => "Permission denied: role lacks '{$rowPerm['required_permission']}' required to {$rowType} on 'spare_part_movements'.",
                        ];
                    }
                }
            }
            $estimatedCount = count($rows);
        } elseif ($op === 'insert') {
            $rows = $this->buildInsertRows($spec, $effectiveTable, $excelData);
            $estimatedCount = count($rows);
        } else {
            $query = $this->buildTargetQuery($effectiveTable, $meta['model'], $spec);
            $estimatedCount = $query !== null ? (int) $query->count() : 0;
        }

        return [
            'ok' => true,
            'executed' => false,
            'status' => 200,
            'permission_denied' => false,
            'required_permission' => $permCheck['required_permission'],
            'operation' => $op,
            'table' => $effectiveTable,
            'source_table' => $table,
            'model' => $meta['model_name'],
            'route_path' => $meta['route'],
            'color' => $meta['color'],
            'icon' => $meta['icon'],
            'estimated_count' => $estimatedCount,
            'summary' => (string) ($spec['summary'] ?? ucfirst($op) . " {$estimatedCount} row(s) in {$effectiveTable}"),
            'spec' => $spec,
        ];
    }

    /**
     * Execute an unlimited role-gated CRUD operation (`insert`, `update`, `delete`) inside chunked DB::transaction,
     * firing consolidated ModelChanged + Notification + Rule 5 Summary Snackbar payload.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $excelData
     * @return array<string, mixed>
     */
    public function executeAction(User $user, array $spec, array $excelData = []): array
    {
        $preview = $this->previewAction($user, $spec, $excelData);
        if (!$preview['ok']) {
            return $preview;
        }

        $op = $preview['operation'];
        $table = $preview['table'];
        $sourceTable = (string) ($preview['source_table'] ?? $table);
        $meta = $this->resolveTableMeta($table);
        $modelClass = $meta['model'];
        $modelName = $meta['model_name'];

        if ($table === 'spare_part_movements' && ($op === 'insert' || $this->isSparePartMovementOp($op))) {
            $result = $this->executeSparePartMovements($user, $op, $sourceTable, $spec, $excelData);
        } else {
            $result = match ($op) {
                'insert' => $this->executeInsert($table, $modelClass, $spec, $excelData, $user),
                'update' => $this->executeUpdate($table, $modelClass, $spec),
                'delete' => $this->executeDelete($table, $modelClass, $spec),
                default => ['ok' => false, 'status' => 422, 'message' => "Unsupported operation '{$op}'."],
            };
        }

        if (empty($result['ok'])) {
            return $result;
        }

        $affectedCount = (int) ($result['affected_count'] ?? 0);
        $skippedCount = (int) ($result['skipped_count'] ?? 0);
        $affectedIds = array_values((array) ($result['affected_ids'] ?? []));
        $totalWeight = (float) ($result['total_weight'] ?? 0);
        $totalPrice = (float) ($result['total_price'] ?? 0);

        $actionPast = match ($op) {
            'insert', 'stock_in', 'stock_out', 'return', 'adjustment' => 'created',
            'update' => 'updated',
            'delete' => 'deleted',
            default => $op,
        };

        if ($affectedCount > 0) {
            $this->dispatchSyncBroadcastAndNotification(
                $user,
                $modelName,
                $table,
                $actionPast,
                $affectedCount,
                $skippedCount,
                $affectedIds,
                $totalWeight,
                $totalPrice,
                (array) ($result['sample_record'] ?? [])
            );

            if (!empty($result['updated_parts']) && is_array($result['updated_parts'])) {
                $this->broadcastSecondaryModels($user, 'SparePart', 'updated', $result['updated_parts'], 'spare_parts.view');
            }
            if (!empty($result['opening_movements']) && is_array($result['opening_movements'])) {
                $this->broadcastSecondaryModels($user, 'SparePartMovement', 'created', $result['opening_movements'], 'spare_parts.view');
            }
            if (!empty($result['deleted_movements']) && is_array($result['deleted_movements'])) {
                $this->broadcastSecondaryModels($user, 'SparePartMovement', 'deleted', $result['deleted_movements'], 'spare_parts.view');
            }
        }

        $message = match ($op) {
            'insert' => "Inserted {$affectedCount} {$modelName} record(s) into {$table}.",
            'stock_in' => "Recorded {$affectedCount} spare part stock-in movement(s).",
            'stock_out' => "Recorded {$affectedCount} spare part stock-out movement(s).",
            'return' => "Recorded {$affectedCount} spare part return movement(s).",
            'adjustment' => "Recorded {$affectedCount} spare part stock adjustment(s).",
            'update' => "Updated {$affectedCount} {$modelName} record(s) in {$table}." . ($skippedCount > 0 ? " ({$skippedCount} invoice-locked skipped)" : ''),
            'delete' => "Deleted {$affectedCount} {$modelName} record(s) from {$table}." . ($skippedCount > 0 ? " ({$skippedCount} invoice-locked skipped)" : ''),
            default => 'Completed.',
        };

        $snackbar = [
            'show' => true,
            'title' => $message,
            'operation' => $op,
            'action' => $actionPast,
            'table' => $table,
            'model' => $modelName,
            'affected_count' => $affectedCount,
            'skipped_count' => $skippedCount,
            'affected_ids' => array_slice($affectedIds, 0, 50),
            'total_weight' => round($totalWeight, 2),
            'total_price' => round($totalPrice, 2),
            'route_path' => $meta['route'],
            'color' => $meta['color'],
            'icon' => $meta['icon'],
            'actor_name' => $user->name,
            'timestamp' => now()->toIso8601String(),
        ];

        $response = [
            'ok' => true,
            'executed' => true,
            'status' => 200,
            'permission_denied' => false,
            'operation' => $op,
            'action' => $actionPast,
            'table' => $table,
            'model' => $modelName,
            'affected_count' => $affectedCount,
            'skipped_count' => $skippedCount,
            'affected_ids' => $affectedIds,
            'total_weight' => round($totalWeight, 2),
            'total_price' => round($totalPrice, 2),
            'route_path' => $meta['route'],
            'message' => $message,
            'snackbar' => $snackbar,
        ];

        if (array_key_exists('low_stock_alert', $result)) {
            $response['low_stock_alert'] = (bool) $result['low_stock_alert'];
        }
        if (!empty($result['movement_references'])) {
            $response['movement_references'] = $result['movement_references'];
        }

        return $response;
    }

    /**
     * Execute unlimited chunked inserts (`records` array, `repeat_count`, single `data`, or `from_excel`).
     *
     * @return array<string, mixed>
     */
    private function executeInsert(string $table, ?string $modelClass, array $spec, array $excelData, ?User $actor = null): array
    {
        $rows = $this->buildInsertRows($spec, $table, $excelData);
        if (empty($rows)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "No valid rows provided to insert into '{$table}'.",
            ];
        }

        $columns = Schema::getColumnListing($table);
        $hasTimestamps = in_array('created_at', $columns, true) && in_array('updated_at', $columns, true);
        $now = now();
        $isCharge = $table === 'charges';
        $isWarehouse = $table === 'warehouses';
        $isSparePart = $table === 'spare_parts';
        $isSpareCategory = $table === 'spare_part_categories';
        $taxService = $isCharge ? app(MoroccanTaxService::class) : null;
        $nextSpareRefSeq = $isSparePart ? $this->nextSparePartReferenceNumber() : null;
        $seenSpareRefs = [];

        $normalizedRows = [];
        $totalWeight = 0.0;
        $totalPrice = 0.0;

        foreach ($rows as $rawRow) {
            $filtered = $this->filterColumnsForTable($rawRow, $columns, true);
            if (empty($filtered)) {
                continue;
            }

            $filtered = $this->normalizeEmptyWarehouseFks($table, $filtered);
            if ($scopeError = $this->validateWarehouseScopeColumns($table, $filtered)) {
                return ['ok' => false, 'status' => 422, 'message' => $scopeError];
            }

            if ($isWarehouse) {
                $prep = $this->prepareWarehouseInsertRow($filtered, $columns);
                if (isset($prep['error'])) {
                    return ['ok' => false, 'status' => 422, 'message' => $prep['error']];
                }
                $filtered = $prep['row'];
            }

            if ($isSpareCategory) {
                $prep = $this->prepareSparePartCategoryInsertRow($filtered);
                if (isset($prep['error'])) {
                    return ['ok' => false, 'status' => 422, 'message' => $prep['error']];
                }
                $filtered = $prep['row'];
            }

            if ($isSparePart) {
                $prep = $this->prepareSparePartInsertRow($filtered, $nextSpareRefSeq, $seenSpareRefs, $actor);
                if (isset($prep['error'])) {
                    return ['ok' => false, 'status' => 422, 'message' => $prep['error']];
                }
                $filtered = $prep['row'];
            }

            if ($isCharge && $taxService !== null) {
                $price = (float) ($filtered['total_price'] ?? 0);
                if (!array_key_exists('tva_rate', $filtered) || !array_key_exists('total_ttc', $filtered)) {
                    $tax = $taxService->calculateTaxForAmount(
                        $price,
                        'charge',
                        'local',
                        isset($filtered['tva_rate']) ? (float) $filtered['tva_rate'] : null
                    );
                    $filtered['tva_rate'] = $filtered['tva_rate'] ?? $tax['tva_rate'];
                    $filtered['tva_amount'] = $filtered['tva_amount'] ?? $tax['tva_amount'];
                    $filtered['total_ttc'] = $filtered['total_ttc'] ?? $tax['total_ttc'];
                }
            }

            $totalWeight += (float) ($filtered['total_weight'] ?? $filtered['weight'] ?? 0);
            if ($isSparePart) {
                $totalPrice += round((float) ($filtered['current_stock'] ?? 0) * (float) ($filtered['unit_price'] ?? 0), 2);
            } else {
                $totalPrice += (float) ($filtered['total_price'] ?? $filtered['amount'] ?? 0);
            }

            if ($modelClass !== null) {
                $filtered = $this->encodeJsonCastFields($modelClass, $filtered);
            } else {
                foreach ($filtered as $k => $v) {
                    if (is_array($v)) {
                        $filtered[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
                    }
                }
            }

            if ($hasTimestamps) {
                $filtered['created_at'] = $filtered['created_at'] ?? $now;
                $filtered['updated_at'] = $filtered['updated_at'] ?? $now;
            }

            $normalizedRows[] = $filtered;
        }

        if (empty($normalizedRows)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "None of the provided fields matched columns on '{$table}'.",
            ];
        }

        $insertedIds = [];
        $sampleRecord = [];
        $openingMovements = [];

        $mutedModels = $this->mutedModelsForTable($table, $modelClass);

        ModelChangeObserver::withoutBroadcast($mutedModels, function () use (
            $table,
            $modelClass,
            $normalizedRows,
            $isSparePart,
            $actor,
            &$insertedIds,
            &$sampleRecord,
            &$openingMovements
        ) {
            DB::transaction(function () use (
                $table,
                $modelClass,
                $normalizedRows,
                $isSparePart,
                $actor,
                &$insertedIds,
                &$sampleRecord,
                &$openingMovements
            ) {
                if (count($normalizedRows) === 1 && $modelClass !== null) {
                    /** @var Model $created */
                    $created = $modelClass::create($this->decodeJsonBackForEloquent($modelClass, $normalizedRows[0]));
                    $insertedIds[] = (int) $created->getKey();
                    $sampleRecord = $created->toArray();
                } else {
                    // Chunked batch insert for unlimited scale (100s / 1000s of rows)
                    $firstIdBefore = (int) (DB::table($table)->max('id') ?? 0);
                    foreach (array_chunk($normalizedRows, 250) as $chunk) {
                        $uniformChunk = $this->alignChunkKeys($chunk);
                        DB::table($table)->insert($uniformChunk);
                    }
                    if (Schema::hasColumn($table, 'id')) {
                        $insertedIds = DB::table($table)
                            ->where('id', '>', $firstIdBefore)
                            ->orderBy('id')
                            ->pluck('id')
                            ->map(fn ($id) => (int) $id)
                            ->all();
                    }
                    $sampleRecord = $normalizedRows[0];
                }

                if ($isSparePart && !empty($insertedIds)) {
                    $today = now()->toDateString();
                    $createdParts = SparePart::whereIn('id', $insertedIds)->orderBy('id')->get();
                    foreach ($createdParts as $part) {
                        $qty = round((float) $part->current_stock, 2);
                        if ($qty <= 0) {
                            continue;
                        }
                        $unitCost = round((float) $part->unit_price, 2);
                        $movement = SparePartMovement::create([
                            'reference' => SparePartMovement::generateNextReference('stock_in', $today),
                            'spare_part_id' => $part->id,
                            'type' => 'stock_in',
                            'quantity' => $qty,
                            'quantity_delta' => $qty,
                            'stock_before' => 0.0,
                            'stock_after' => $qty,
                            'unit_cost' => $unitCost,
                            'total_cost' => round($qty * $unitCost, 2),
                            'date' => $today,
                            'supplier_id' => $part->supplier_id,
                            'reason' => 'Initial stock',
                            'created_by' => $actor?->id,
                        ]);
                        $openingMovements[] = $movement->toArray();
                    }
                }
            });
        });

        return [
            'ok' => true,
            'affected_count' => count($normalizedRows),
            'skipped_count' => 0,
            'affected_ids' => $insertedIds,
            'total_weight' => $totalWeight,
            'total_price' => $totalPrice,
            'sample_record' => $sampleRecord,
            'opening_movements' => $openingMovements,
        ];
    }

    /**
     * Execute unlimited chunked updates on ALL matching rows.
     *
     * @return array<string, mixed>
     */
    private function executeUpdate(string $table, ?string $modelClass, array $spec): array
    {
        $setRaw = $spec['set'] ?? $spec['updates'] ?? $spec['data'] ?? [];
        if (!is_array($setRaw) || empty($setRaw)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'No update fields provided in `set`.',
            ];
        }

        if ($this->isUnsafeUnfilteredMutation($spec)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Bulk update requires a `where` filter, `ids` list, or explicit `allow_all: true`.',
            ];
        }

        $columns = Schema::getColumnListing($table);
        $updates = $this->filterColumnsForTable($setRaw, $columns, true);

        if ($table === 'spare_parts' && array_key_exists('current_stock', $updates)) {
            unset($updates['current_stock']);
            if (empty($updates)) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => "Direct updates to 'current_stock' are not permitted; insert a 'spare_part_movements' record (stock_in, stock_out, return, adjustment) instead.",
                ];
            }
        }

        if ($table === 'spare_part_movements') {
            $protectedLedgerCols = ['spare_part_id', 'type', 'quantity', 'quantity_delta', 'stock_before', 'stock_after', 'unit_cost', 'total_cost'];
            $hadLedgerField = false;
            foreach ($protectedLedgerCols as $col) {
                if (array_key_exists($col, $updates)) {
                    unset($updates[$col]);
                    $hadLedgerField = true;
                }
            }
            if (empty($updates)) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => $hadLedgerField
                        ? "Stock ledger quantities/types cannot be edited directly; create an 'adjustment' or 'return' movement instead."
                        : "None of the update fields exist on '{$table}'.",
                ];
            }
        }

        if (empty($updates)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "None of the update fields exist on '{$table}'.",
            ];
        }

        $updates = $this->normalizeEmptyWarehouseFks($table, $updates);
        if ($scopeError = $this->validateWarehouseScopeColumns($table, $updates)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => $scopeError,
            ];
        }

        if ($table === 'warehouses' && array_key_exists('stock_type', $updates)) {
            $rawStockType = trim((string) ($updates['stock_type'] ?? ''));
            if ($rawStockType === '' || !Warehouse::isKnownStockTypeInput($rawStockType)) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => "Invalid warehouse stock_type '" . (string) ($updates['stock_type'] ?? '') . "'. Allowed: company, third_party, spare_parts.",
                ];
            }
            $updates['stock_type'] = Warehouse::normalizeStockType($rawStockType);
        }

        if (in_array('updated_at', $columns, true)) {
            $updates['updated_at'] = now();
        }
        if ($modelClass !== null) {
            $updates = $this->encodeJsonCastFields($modelClass, $updates);
        }

        $baseQuery = $this->buildTargetQuery($table, $modelClass, $spec);
        if ($baseQuery === null) {
            return ['ok' => false, 'status' => 422, 'message' => 'Invalid update filter.'];
        }

        $skippedCount = 0;
        if (in_array($table, ['charges', 'shippings'], true) && Schema::hasColumn($table, 'invoice_id')) {
            $skippedCount = (clone $baseQuery)->whereNotNull('invoice_id')->count();
            $baseQuery->whereNull('invoice_id');
        }

        $matchingIds = Schema::hasColumn($table, 'id')
            ? (clone $baseQuery)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $warehouseUpdatePayloads = [];
        if ($table === 'warehouses' && !empty($matchingIds)) {
            $targetWarehouses = Warehouse::whereIn('id', $matchingIds)->get();
            foreach ($targetWarehouses as $wh) {
                $targetStockType = $updates['stock_type'] ?? $wh->stock_type;
                try {
                    $wh->validateStockTypeTransition($targetStockType);
                } catch (ValidationException $e) {
                    $firstMsg = collect($e->errors())->flatten()->first() ?: $e->getMessage();
                    return [
                        'ok' => false,
                        'status' => 422,
                        'message' => $firstMsg,
                    ];
                }
                $rowPayload = Warehouse::normalizePayloadForStockType(
                    array_diff_key($updates, ['updated_at' => true]),
                    $targetStockType,
                    $wh
                );
                $warehouseUpdatePayloads[$wh->id] = [
                    'model' => $wh,
                    'payload' => $this->filterColumnsForTable($rowPayload, $columns, true),
                ];
            }
        }

        $affectedCount = 0;
        $totalWeight = 0.0;
        $totalPrice = 0.0;
        $sampleRecord = [];

        $mutedModels = $this->mutedModelsForTable($table, $modelClass);

        ModelChangeObserver::withoutBroadcast($mutedModels, function () use ($table, $baseQuery, $updates, $matchingIds, $warehouseUpdatePayloads, &$affectedCount, &$totalWeight, &$totalPrice, &$sampleRecord) {
            DB::transaction(function () use ($table, $baseQuery, $updates, $matchingIds, $warehouseUpdatePayloads, &$affectedCount, &$totalWeight, &$totalPrice, &$sampleRecord) {
                if ($table === 'warehouses' && !empty($warehouseUpdatePayloads)) {
                    foreach ($warehouseUpdatePayloads as $entry) {
                        /** @var Warehouse $whModel */
                        $whModel = $entry['model'];
                        $whModel->update($entry['payload']);
                        $affectedCount++;
                        if (empty($sampleRecord)) {
                            $sampleRecord = $whModel->toArray();
                        }
                    }
                } elseif (!empty($matchingIds)) {
                    foreach (array_chunk($matchingIds, 250) as $idChunk) {
                        $affectedCount += DB::table($table)->whereIn('id', $idChunk)->update($updates);
                    }
                    $agg = DB::table($table)->whereIn('id', $matchingIds)->first();
                    $sampleRecord = $agg ? (array) $agg : [];
                    if (Schema::hasColumn($table, 'total_weight')) {
                        $totalWeight = (float) DB::table($table)->whereIn('id', $matchingIds)->sum('total_weight');
                    }
                    if (Schema::hasColumn($table, 'total_price')) {
                        $totalPrice = (float) DB::table($table)->whereIn('id', $matchingIds)->sum('total_price');
                    }
                } else {
                    $affectedCount = $baseQuery->update($updates);
                }
            });
        });

        return [
            'ok' => true,
            'affected_count' => $affectedCount,
            'skipped_count' => $skippedCount,
            'affected_ids' => $matchingIds,
            'total_weight' => $totalWeight,
            'total_price' => $totalPrice,
            'sample_record' => $sampleRecord,
        ];
    }

    /**
     * Execute unlimited chunked deletes on ALL matching rows (supporting SoftDeletes + warehouse reversal).
     *
     * @return array<string, mixed>
     */
    private function executeDelete(string $table, ?string $modelClass, array $spec): array
    {
        if ($this->isUnsafeUnfilteredMutation($spec)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Bulk delete requires a `where` filter, `ids` list, or explicit `allow_all: true`.',
            ];
        }

        $baseQuery = $this->buildTargetQuery($table, $modelClass, $spec);
        if ($baseQuery === null) {
            return ['ok' => false, 'status' => 422, 'message' => 'Invalid delete filter.'];
        }

        $skippedCount = 0;
        if (in_array($table, ['charges', 'shippings'], true) && Schema::hasColumn($table, 'invoice_id')) {
            $skippedCount = (clone $baseQuery)->whereNotNull('invoice_id')->count();
            $baseQuery->whereNull('invoice_id');
        }

        $hasId = Schema::hasColumn($table, 'id');
        $matchingIds = $hasId
            ? (clone $baseQuery)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $totalWeight = 0.0;
        $totalPrice = 0.0;
        if (!empty($matchingIds)) {
            if (Schema::hasColumn($table, 'total_weight')) {
                $totalWeight = (float) DB::table($table)->whereIn('id', $matchingIds)->sum('total_weight');
            } elseif (Schema::hasColumn($table, 'weight')) {
                $totalWeight = (float) DB::table($table)->whereIn('id', $matchingIds)->sum('weight');
            }
            if (Schema::hasColumn($table, 'total_price')) {
                $totalPrice = (float) DB::table($table)->whereIn('id', $matchingIds)->sum('total_price');
            } elseif (Schema::hasColumn($table, 'amount')) {
                $totalPrice = (float) DB::table($table)->whereIn('id', $matchingIds)->sum('amount');
            } elseif (Schema::hasColumn($table, 'total_cost')) {
                $totalPrice = (float) DB::table($table)->whereIn('id', $matchingIds)->sum('total_cost');
            }
        }

        $affectedCount = 0;
        $hasSoftDeletes = Schema::hasColumn($table, 'deleted_at');
        $forceDelete = !empty($spec['force']);
        $mutedModels = $this->mutedModelsForTable($table, $modelClass);
        $updatedParts = [];
        $deletedMovements = [];
        $txError = null;

        ModelChangeObserver::withoutBroadcast($mutedModels, function () use (
            $table,
            $modelClass,
            $baseQuery,
            $matchingIds,
            $hasSoftDeletes,
            $forceDelete,
            &$affectedCount,
            &$updatedParts,
            &$deletedMovements,
            &$txError
        ) {
            try {
                DB::transaction(function () use (
                    $table,
                    $modelClass,
                    $baseQuery,
                    $matchingIds,
                    $hasSoftDeletes,
                    $forceDelete,
                    &$affectedCount,
                    &$updatedParts,
                    &$deletedMovements,
                    &$txError
                ) {
                    if (empty($matchingIds)) {
                        if ($hasSoftDeletes && !$forceDelete) {
                            $affectedCount = $baseQuery->update(['deleted_at' => now()]);
                        } else {
                            $affectedCount = $baseQuery->delete();
                        }
                        return;
                    }

                    // Reverse linked warehouse operations cleanly when deleting operational parent records
                    if (in_array($table, ['charges', 'productions', 'shippings', 'inventories', 'warehouse_transfers'], true)) {
                        $this->reverseWarehouseForDeletedParents($table, $matchingIds);
                    }

                    if ($table === 'spare_part_movements') {
                        $movements = SparePartMovement::whereIn('id', $matchingIds)
                            ->whereNull('deleted_at')
                            ->lockForUpdate()
                            ->get();

                        foreach ($movements as $mov) {
                            $part = SparePart::where('id', $mov->spare_part_id)->lockForUpdate()->first();
                            if (!$part) {
                                continue;
                            }
                            $reversedStock = round((float) $part->current_stock - (float) $mov->quantity_delta, 2);
                            if ($reversedStock < 0) {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'message' => "Cannot delete movement {$mov->reference}: reversing stock would result in negative stock ({$reversedStock} {$part->unit}) for {$part->reference}.",
                                ];
                                throw new \RuntimeException($txError['message']);
                            }
                            $part->current_stock = $reversedStock;
                            $part->save();
                            $updatedParts[$part->id] = $part->toArray();
                        }
                    }

                    foreach (array_chunk($matchingIds, 250) as $idChunk) {
                        if ($table === 'spare_parts') {
                            $movQuery = $forceDelete
                                ? SparePartMovement::withTrashed()->whereIn('spare_part_id', $idChunk)
                                : SparePartMovement::whereIn('spare_part_id', $idChunk);

                            foreach ($movQuery->get(['id', 'spare_part_id', 'reference']) as $movRow) {
                                $deletedMovements[] = [
                                    'id' => (int) $movRow->id,
                                    'spare_part_id' => (int) $movRow->spare_part_id,
                                    'reference' => $movRow->reference,
                                ];
                            }

                            if ($forceDelete) {
                                SparePartMovement::withTrashed()->whereIn('spare_part_id', $idChunk)->forceDelete();
                            } else {
                                SparePartMovement::whereIn('spare_part_id', $idChunk)->delete();
                            }
                        }

                        if ($hasSoftDeletes && !$forceDelete) {
                            $affectedCount += DB::table($table)
                                ->whereIn('id', $idChunk)
                                ->whereNull('deleted_at')
                                ->update(['deleted_at' => now()]);
                        } else {
                            $affectedCount += DB::table($table)->whereIn('id', $idChunk)->delete();
                        }
                    }
                });
            } catch (Throwable $e) {
                if ($txError === null) {
                    $txError = [
                        'ok' => false,
                        'status' => 422,
                        'message' => $e->getMessage(),
                    ];
                }
            }
        });

        if ($txError !== null) {
            return $txError;
        }

        return [
            'ok' => true,
            'affected_count' => $affectedCount,
            'skipped_count' => $skippedCount,
            'affected_ids' => $matchingIds,
            'total_weight' => $totalWeight,
            'total_price' => $totalPrice,
            'sample_record' => [],
            'updated_parts' => $updatedParts,
            'deleted_movements' => $deletedMovements,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildInsertRows(array $spec, string $table, array $excelData): array
    {
        if (!empty($spec['records']) && is_array($spec['records'])) {
            $rows = array_values(array_filter($spec['records'], 'is_array'));
            $repeat = max(1, (int) ($spec['repeat_count'] ?? 1));
            if ($repeat > 1 && count($rows) === 1) {
                return array_fill(0, $repeat, $rows[0]);
            }
            return $rows;
        }

        if (!empty($spec['from_excel']) || !empty($spec['excel_rows'])) {
            $sourceRows = !empty($spec['excel_rows']) && is_array($spec['excel_rows'])
                ? $spec['excel_rows']
                : $this->extractExcelRows($excelData);

            $mapping = is_array($spec['column_mapping'] ?? null) ? $spec['column_mapping'] : [];
            $tableColumns = Schema::getColumnListing($table);
            $defaults = is_array($spec['defaults'] ?? null) ? $spec['defaults'] : [];

            $mapped = [];
            foreach ($sourceRows as $src) {
                if (!is_array($src)) {
                    continue;
                }
                $row = $defaults;
                foreach ($src as $colKey => $val) {
                    $targetCol = $mapping[$colKey] ?? $this->guessDbColumn((string) $colKey, $tableColumns);
                    if ($targetCol !== null) {
                        $row[$targetCol] = $val;
                    }
                }
                if (!empty($row)) {
                    $mapped[] = $row;
                }
            }
            return $mapped;
        }

        $single = $spec['data'] ?? $spec['record'] ?? null;
        if (is_array($single) && !empty($single)) {
            $repeat = max(1, (int) ($spec['repeat_count'] ?? 1));
            return array_fill(0, $repeat, $single);
        }

        return [];
    }

    private function buildTargetQuery(string $table, ?string $modelClass, array $spec): ?\Illuminate\Database\Query\Builder
    {
        $query = DB::table($table);
        $columns = Schema::getColumnListing($table);

        if (in_array('deleted_at', $columns, true) && empty($spec['include_trashed'])) {
            $query->whereNull('deleted_at');
        }

        if (!empty($spec['ids']) && is_array($spec['ids']) && in_array('id', $columns, true)) {
            $ids = array_values(array_filter(array_map('intval', $spec['ids'])));
            if (!empty($ids)) {
                $query->whereIn('id', $ids);
            }
        }

        $where = $spec['where'] ?? [];
        if (is_array($where) && !empty($where)) {
            $this->applyWhereFilters($query, $where, $columns);
        }

        return $query;
    }

    /**
     * @param array<int|string, mixed> $where
     * @param array<int, string> $columns
     */
    private function applyWhereFilters(\Illuminate\Database\Query\Builder $query, array $where, array $columns): void
    {
        $dateColumn = in_array('date', $columns, true) ? 'date' : (in_array('created_at', $columns, true) ? 'created_at' : null);

        // Date convenience shortcuts: month/year, date_from/date_to, date_between
        if ($dateColumn !== null) {
            if (isset($where['month']) || isset($where['year'])) {
                $year = (int) ($where['year'] ?? date('Y'));
                if (isset($where['month'])) {
                    $month = (int) $where['month'];
                    $start = Carbon::create($year, max(1, min(12, $month)), 1)->startOfMonth()->toDateString();
                    $end = Carbon::create($year, max(1, min(12, $month)), 1)->endOfMonth()->toDateString();
                    $query->whereDate($dateColumn, '>=', $start)->whereDate($dateColumn, '<=', $end);
                } else {
                    $query->whereDate($dateColumn, '>=', "{$year}-01-01")->whereDate($dateColumn, '<=', "{$year}-12-31");
                }
            }
            if (!empty($where['date_from'])) {
                $query->whereDate($dateColumn, '>=', (string) $where['date_from']);
            }
            if (!empty($where['date_to'])) {
                $query->whereDate($dateColumn, '<=', (string) $where['date_to']);
            }
            if (!empty($where['date_between']) && is_array($where['date_between']) && count($where['date_between']) >= 2) {
                $query->whereDate($dateColumn, '>=', (string) $where['date_between'][0])
                    ->whereDate($dateColumn, '<=', (string) $where['date_between'][1]);
            }
        }

        $shortcutKeys = ['month', 'year', 'date_from', 'date_to', 'date_between'];

        foreach ($where as $key => $val) {
            if (is_string($key) && in_array($key, $shortcutKeys, true)) {
                continue;
            }

            // Tuple format: ['total_price', '>=', 1000]
            if (is_int($key) && is_array($val) && count($val) === 3) {
                [$col, $op, $target] = $val;
                $colStr = (string) $col;
                if (!in_array($colStr, $columns, true)) {
                    continue;
                }
                $allowedOps = ['=', '!=', '<>', '>', '>=', '<', '<=', 'like', 'LIKE'];
                $opStr = in_array($op, $allowedOps, true) ? $op : '=';
                $query->where($colStr, $opStr, $target);
                continue;
            }

            if (!is_string($key) || !in_array($key, $columns, true)) {
                continue;
            }

            if ($val === null) {
                $query->whereNull($key);
            } elseif (is_array($val)) {
                if (array_is_list($val)) {
                    $query->whereIn($key, $val);
                } else {
                    // Operator map: ['>=' => 100, '<=' => 500]
                    foreach ($val as $subOp => $subTarget) {
                        $allowedOps = ['=', '!=', '<>', '>', '>=', '<', '<=', 'like', 'LIKE'];
                        if (in_array($subOp, $allowedOps, true)) {
                            $query->where($key, $subOp, $subTarget);
                        }
                    }
                }
            } else {
                $query->where($key, '=', $val);
            }
        }
    }

    private function reverseWarehouseForDeletedParents(string $table, array $parentIds): void
    {
        if (empty($parentIds)) {
            return;
        }

        if ($table === 'charges') {
            $detailIds = DB::table('detail_charges')->whereIn('charge_id', $parentIds)->pluck('id')->all();
            $this->reverseBalancesBySource('DetailCharge', $detailIds);
            DB::table('detail_charges')->whereIn('charge_id', $parentIds)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        } elseif ($table === 'productions') {
            $detailIds = DB::table('detail_productions')->whereIn('production_id', $parentIds)->pluck('id')->all();
            $this->reverseBalancesBySource('DetailProduction', $detailIds);
            DB::table('detail_productions')->whereIn('production_id', $parentIds)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        } elseif ($table === 'shippings') {
            $detailIds = DB::table('detail_shippings')->whereIn('shipping_id', $parentIds)->pluck('id')->all();
            $this->reverseBalancesBySource('DetailShipping', $detailIds);
            DB::table('detail_shippings')->whereIn('shipping_id', $parentIds)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        } elseif ($table === 'inventories') {
            $detailIds = DB::table('detail_inventories')->whereIn('inventory_id', $parentIds)->pluck('id')->all();
            $this->reverseBalancesBySource('DetailInventory', $detailIds);
            DB::table('detail_inventories')->whereIn('inventory_id', $parentIds)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        } elseif ($table === 'warehouse_transfers') {
            $this->reverseBalancesBySource('WarehouseTransfer', $parentIds);
            DB::table('detail_warehouse_transfers')->whereIn('warehouse_transfer_id', $parentIds)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        }
    }

    private function reverseBalancesBySource(string $sourceType, array $sourceIds): void
    {
        if (empty($sourceIds)) {
            return;
        }

        foreach (array_chunk($sourceIds, 250) as $chunk) {
            WarehouseBalance::where('source_type', $sourceType)
                ->whereIn('source_id', $chunk)
                ->delete();

            $ops = WarehouseBalanceOperation::where('source_type', $sourceType)
                ->whereIn('source_id', $chunk)
                ->get();

            foreach ($ops as $op) {
                $balance = $op->warehouseBalance;
                $op->delete();
                $balance?->recalculateRemaining();
            }
        }
    }

    private function dispatchSyncBroadcastAndNotification(
        User $actor,
        string $modelName,
        string $table,
        string $action,
        int $affectedCount,
        int $skippedCount,
        array $affectedIds,
        float $totalWeight,
        float $totalPrice,
        array $sampleRecord
    ): void {
        WarehouseCacheService::bumpIfRelevant($modelName);

        try {
            $permissionMap = Notification::permissionMap();
            $permissionKey = $permissionMap[$modelName] ?? ($this->resolveTableMeta($table)['perms']['insert'][0] ?? '');

            $isBulk = $affectedCount > 1;
            $recordId = (!$isBulk && !empty($affectedIds)) ? (int) $affectedIds[0] : 0;

            $payload = $isBulk ? [
                'is_bulk_summary' => true,
                'via_ai' => true,
                'table' => $table,
                'updated_count' => $affectedCount,
                'affected_count' => $affectedCount,
                'skipped_count' => $skippedCount,
                'updated_ids' => array_slice($affectedIds, 0, 50),
                'total_weight' => round($totalWeight, 2),
                'total_price' => round($totalPrice, 2),
            ] : array_merge($sampleRecord, [
                'via_ai' => true,
                'table' => $table,
                'affected_count' => $affectedCount,
            ]);

            $wireData = BroadcastPayloadHelper::compact($modelName, $payload);

            broadcast(new ModelChanged(
                $modelName,
                $action,
                $recordId,
                $actor->name,
                $wireData,
                $actor->id,
                $permissionKey
            ))->toOthers();

            if ($permissionKey !== '') {
                $this->persistActionNotifications($actor, $modelName, $action, $recordId, $payload, $permissionKey);
                $this->persistAuditLog($actor, $modelName, $action, $recordId, $payload);
            }
        } catch (Throwable $e) {
            Log::warning('[AiCrudExecutorService] Broadcast/Notification failed: ' . $e->getMessage());
        }

        try {
            app(AiTriggerEvaluatorService::class)->evaluateForTable($table);
        } catch (Throwable $e) {
            Log::warning('[AiCrudExecutorService] Trigger evaluation failed: ' . $e->getMessage());
        }
    }

    private function persistActionNotifications(
        User $actor,
        string $modelName,
        string $action,
        int $recordId,
        array $payload,
        string $permissionKey
    ): void {
        $recipients = User::where('is_active', true)
            ->where('id', '!=', $actor->id)
            ->with('role')
            ->get();

        $now = now();
        $rows = [];
        $recipientIds = [];

        foreach ($recipients as $recipient) {
            if (!$recipient->hasPermission($permissionKey)) {
                continue;
            }
            $recipientIds[] = (int) $recipient->id;
            $rows[] = [
                'user_id' => $recipient->id,
                'type' => $modelName,
                'action' => $action,
                'record_id' => $recordId,
                'data' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'actor_name' => $actor->name,
                'actor_id' => $actor->id,
                'permission_key' => $permissionKey,
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 250) as $chunk) {
            Notification::insert($chunk);
        }

        if (!empty($recipientIds)) {
            try {
                $webPush = app(WebPushService::class);
                $pushPayload = $webPush->buildModelPayload($modelName, $action, $recordId, $actor->name, $payload);
                $webPush->sendToUsers($recipientIds, $pushPayload);
            } catch (Throwable) {
                // Non-fatal
            }
        }
    }

    private function persistAuditLog(User $actor, string $modelName, string $action, int $recordId, array $payload): void
    {
        try {
            AuditLog::create([
                'user_id' => $actor->id,
                'user_name' => $actor->name,
                'auditable_type' => $modelName,
                'auditable_id' => $recordId,
                'action' => $action,
                'old_values' => $action === 'deleted' ? $payload : null,
                'new_values' => $action !== 'deleted' ? $payload : null,
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // Non-fatal
        }
    }

    private function isUnsafeUnfilteredMutation(array $spec): bool
    {
        $hasWhere = !empty($spec['where']) && is_array($spec['where']);
        $hasIds = !empty($spec['ids']) && is_array($spec['ids']);
        $allowAll = !empty($spec['allow_all']);

        return !$hasWhere && !$hasIds && !$allowAll;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveTableMeta(string $table): array
    {
        if (isset(self::TABLE_REGISTRY[$table])) {
            return self::TABLE_REGISTRY[$table];
        }

        $singular = rtrim($table, 's');
        $modelName = str_replace(' ', '', ucwords(str_replace('_', ' ', $singular)));
        $candidateClass = 'App\\Models\\' . $modelName;

        return [
            'model' => class_exists($candidateClass) ? $candidateClass : null,
            'model_name' => $modelName,
            'route' => '/',
            'color' => '#1E88E5',
            'icon' => 'mdi-database-edit-outline',
            'perms' => ['insert' => ['settings.manage'], 'update' => ['settings.manage'], 'delete' => ['settings.manage']],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function mutedModelsForTable(string $table, ?string $modelClass): array
    {
        $models = ['WarehouseBalance', 'WarehouseBalanceOperation'];
        if (in_array($table, ['spare_parts', 'spare_part_movements', 'spare_part_categories'], true)) {
            $models[] = 'SparePart';
            $models[] = 'SparePartMovement';
            $models[] = 'SparePartCategory';
        }
        if ($modelClass !== null) {
            $models[] = class_basename($modelClass);
        }
        $models[] = $this->resolveTableMeta($table)['model_name'];

        return array_values(array_unique($models));
    }

    private function filterColumnsForTable(array $raw, array $validColumns, bool $excludeAutoKeys = true): array
    {
        $protectedCols = ['id', 'created_at', 'updated_at', 'deleted_at'];
        $out = [];
        foreach ($raw as $k => $v) {
            $col = (string) $k;
            if (!in_array($col, $validColumns, true)) {
                continue;
            }
            if ($excludeAutoKeys && in_array($col, $protectedCols, true)) {
                continue;
            }
            $out[$col] = $v;
        }

        return $out;
    }

    private function encodeJsonCastFields(string $modelClass, array $row): array
    {
        try {
            $casts = (new $modelClass())->getCasts();
        } catch (Throwable) {
            $casts = [];
        }

        foreach ($row as $col => $val) {
            $cast = $casts[$col] ?? '';
            if (is_array($val) || $cast === 'array' || $cast === 'json') {
                if (is_array($val)) {
                    $row[$col] = json_encode($val, JSON_UNESCAPED_UNICODE);
                }
            }
        }

        return $row;
    }

    private function decodeJsonBackForEloquent(string $modelClass, array $row): array
    {
        try {
            $casts = (new $modelClass())->getCasts();
        } catch (Throwable) {
            $casts = [];
        }

        foreach ($row as $col => $val) {
            $cast = $casts[$col] ?? '';
            if (($cast === 'array' || $cast === 'json') && is_string($val)) {
                $decoded = json_decode($val, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $row[$col] = $decoded;
                }
            }
        }

        return $row;
    }

    private function alignChunkKeys(array $chunk): array
    {
        $allKeys = [];
        foreach ($chunk as $row) {
            foreach (array_keys($row) as $k) {
                $allKeys[$k] = null;
            }
        }

        return array_map(fn (array $row) => array_merge($allKeys, $row), $chunk);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractExcelRows(array $excelData): array
    {
        if (!empty($excelData['rows']) && is_array($excelData['rows'])) {
            return array_values(array_filter($excelData['rows'], 'is_array'));
        }
        if (!empty($excelData['sheets'][0]['rows']) && is_array($excelData['sheets'][0]['rows'])) {
            $sheet = $excelData['sheets'][0];
            $headers = is_array($sheet['headers'] ?? null) ? $sheet['headers'] : [];
            $out = [];
            foreach ($sheet['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (array_is_list($row) && !empty($headers)) {
                    $assoc = [];
                    foreach ($headers as $idx => $h) {
                        $assoc[(string) $h] = $row[$idx] ?? null;
                    }
                    $out[] = $assoc;
                } else {
                    $out[] = $row;
                }
            }
            return $out;
        }

        return [];
    }

    private function guessDbColumn(string $header, array $validColumns): ?string
    {
        $norm = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', trim($header)));
        $norm = trim($norm, '_');
        if (in_array($norm, $validColumns, true)) {
            return $norm;
        }

        $aliases = [
            'weight' => 'total_weight',
            'poids' => 'total_weight',
            'price' => 'total_price',
            'montant' => 'total_price',
            'amount' => 'total_price',
            'notes' => 'description',
            'sku' => 'reference',
            'ref' => 'reference',
            'qty' => 'quantity',
        ];
        if (isset($aliases[$norm]) && in_array($aliases[$norm], $validColumns, true)) {
            return $aliases[$norm];
        }
        if ($norm === 'price' && in_array('unit_price', $validColumns, true)) {
            return 'unit_price';
        }
        if ($norm === 'qty' && in_array('current_stock', $validColumns, true)) {
            return 'current_stock';
        }

        return null;
    }

    private function normalizeOperation(string $op): string
    {
        return match (strtolower(trim($op))) {
            'insert', 'create', 'add', 'bulk_insert' => 'insert',
            'update', 'edit', 'modify', 'bulk_update' => 'update',
            'delete', 'remove', 'destroy', 'bulk_delete' => 'delete',
            'stock_in', 'stock-in', 'stockin', 'entree' => 'stock_in',
            'stock_out', 'stock-out', 'stockout', 'sortie' => 'stock_out',
            'return', 'retour' => 'return',
            'adjustment', 'adjust', 'ajustement' => 'adjustment',
            default => '',
        };
    }

    private function isSparePartMovementOp(string $op): bool
    {
        return in_array($op, ['stock_in', 'stock_out', 'return', 'adjustment'], true);
    }

    private function normalizeMovementType(string $rawType): string
    {
        return match (strtolower(trim($rawType))) {
            'stock_in', 'stock-in', 'stockin', 'in', 'entree' => 'stock_in',
            'stock_out', 'stock-out', 'stockout', 'out', 'sortie' => 'stock_out',
            'return', 'retour' => 'return',
            'adjustment', 'adjust', 'ajustement' => 'adjustment',
            default => '',
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildSparePartMovementRows(string $op, string $sourceTable, array $spec, array $excelData): array
    {
        $rows = $this->buildInsertRows($spec, 'spare_part_movements', $excelData);
        if (empty($rows) && !empty($spec['set']) && is_array($spec['set'])) {
            $rows = [$spec['set']];
        }
        if (empty($rows) && (isset($spec['quantity']) || isset($spec['new_stock']) || isset($spec['quantity_delta']))) {
            $rows = [$spec];
        }

        $fallbackPartId = $spec['spare_part_id']
            ?? $spec['part_id']
            ?? ($spec['where']['spare_part_id'] ?? null)
            ?? ($sourceTable === 'spare_parts' ? ($spec['where']['id'] ?? ($spec['ids'][0] ?? null)) : null);

        $fallbackPartRef = $spec['part_reference']
            ?? $spec['spare_part_reference']
            ?? ($sourceTable === 'spare_parts' ? ($spec['where']['reference'] ?? null) : null);

        $isMovementOp = $this->isSparePartMovementOp($op);
        $out = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (empty($row['type']) && $isMovementOp) {
                $row['type'] = $op;
            }
            if (empty($row['spare_part_id'])) {
                if (!empty($row['part_id'])) {
                    $row['spare_part_id'] = $row['part_id'];
                } elseif ($fallbackPartId !== null && $fallbackPartId !== '') {
                    $row['spare_part_id'] = $fallbackPartId;
                }
            }
            if (empty($row['spare_part_id'])) {
                $refLookup = trim((string) ($row['spare_part_reference'] ?? $row['part_reference'] ?? $fallbackPartRef ?? ''));
                if ($refLookup !== '') {
                    $foundId = SparePart::where('reference', $refLookup)->value('id');
                    if ($foundId !== null) {
                        $row['spare_part_id'] = (int) $foundId;
                    }
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Execute stock-safe spare part movements inside DB::transaction + lockForUpdate().
     *
     * @return array<string, mixed>
     */
    private function executeSparePartMovements(
        User $user,
        string $op,
        string $sourceTable,
        array $spec,
        array $excelData
    ): array {
        $rows = $this->buildSparePartMovementRows($op, $sourceTable, $spec, $excelData);
        if (empty($rows)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "No valid spare part movement rows provided.",
            ];
        }

        $createdMovements = [];
        $updatedParts = [];
        $movementIds = [];
        $movementRefs = [];
        $totalCostSum = 0.0;
        $lowStockAlert = false;
        $txError = null;

        $mutedModels = $this->mutedModelsForTable('spare_part_movements', SparePartMovement::class);

        ModelChangeObserver::withoutBroadcast($mutedModels, function () use (
            $user,
            $op,
            $rows,
            &$createdMovements,
            &$updatedParts,
            &$movementIds,
            &$movementRefs,
            &$totalCostSum,
            &$lowStockAlert,
            &$txError
        ) {
            try {
                DB::transaction(function () use (
                    $user,
                    $op,
                    $rows,
                    &$createdMovements,
                    &$updatedParts,
                    &$movementIds,
                    &$movementRefs,
                    &$totalCostSum,
                    &$lowStockAlert,
                    &$txError
                ) {
                    foreach ($rows as $idx => $row) {
                        $rawType = (string) ($row['type'] ?? ($this->isSparePartMovementOp($op) ? $op : ''));
                        $type = $this->normalizeMovementType($rawType);
                        if ($type === '' || !in_array($type, SparePartMovement::TYPES, true)) {
                            $txError = [
                                'ok' => false,
                                'status' => 422,
                                'message' => "Row #" . ($idx + 1) . ": invalid or missing movement type '{$rawType}'. Allowed: stock_in, stock_out, return, adjustment.",
                            ];
                            throw new \RuntimeException($txError['message']);
                        }

                        $permCheck = $this->checkPermission($user, 'spare_part_movements', $type);
                        if (!$permCheck['allowed']) {
                            $txError = [
                                'ok' => false,
                                'status' => 403,
                                'permission_denied' => true,
                                'required_permission' => $permCheck['required_permission'],
                                'operation' => $type,
                                'table' => 'spare_part_movements',
                                'message' => "Permission denied: role lacks '{$permCheck['required_permission']}' required for '{$type}' on 'spare_part_movements'.",
                            ];
                            throw new \RuntimeException($txError['message']);
                        }

                        $partId = isset($row['spare_part_id']) && is_numeric($row['spare_part_id'])
                            ? (int) $row['spare_part_id']
                            : 0;
                        if ($partId <= 0) {
                            $txError = [
                                'ok' => false,
                                'status' => 422,
                                'message' => "Row #" . ($idx + 1) . ': spare_part_id is required.',
                            ];
                            throw new \RuntimeException($txError['message']);
                        }

                        $part = SparePart::where('id', $partId)->lockForUpdate()->first();
                        if (!$part) {
                            $txError = [
                                'ok' => false,
                                'status' => 422,
                                'message' => "Spare part #{$partId} was not found.",
                            ];
                            throw new \RuntimeException($txError['message']);
                        }

                        $stockBefore = round((float) $part->current_stock, 2);
                        $qty = 0.0;
                        $delta = 0.0;
                        $stockAfter = $stockBefore;

                        if ($type === 'stock_in' || $type === 'return') {
                            $qty = round((float) ($row['quantity'] ?? 0), 2);
                            if ($qty <= 0) {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'message' => "Quantity must be greater than zero for '{$type}'.",
                                ];
                                throw new \RuntimeException($txError['message']);
                            }
                            $delta = $qty;
                            $stockAfter = round($stockBefore + $qty, 2);
                        } elseif ($type === 'stock_out') {
                            $qty = round((float) ($row['quantity'] ?? 0), 2);
                            if ($qty <= 0) {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'message' => 'Quantity must be greater than zero for stock_out.',
                                ];
                                throw new \RuntimeException($txError['message']);
                            }
                            if ($stockBefore < $qty) {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'permission_denied' => false,
                                    'available_stock' => $stockBefore,
                                    'requested_quantity' => $qty,
                                    'message' => "Insufficient stock for {$part->reference} ({$part->name}): available {$stockBefore} {$part->unit}, requested {$qty} {$part->unit}.",
                                ];
                                throw new \RuntimeException($txError['message']);
                            }
                            $delta = -$qty;
                            $stockAfter = round($stockBefore - $qty, 2);
                        } else {
                            // adjustment
                            if (array_key_exists('new_stock', $row) && $row['new_stock'] !== null && $row['new_stock'] !== '') {
                                $stockAfter = round((float) $row['new_stock'], 2);
                                $delta = round($stockAfter - $stockBefore, 2);
                                $qty = abs($delta);
                            } elseif (array_key_exists('quantity_delta', $row) && $row['quantity_delta'] !== null && is_numeric($row['quantity_delta'])) {
                                $delta = round((float) $row['quantity_delta'], 2);
                                $qty = abs($delta);
                                $stockAfter = round($stockBefore + $delta, 2);
                            } elseif (isset($row['quantity']) && (float) $row['quantity'] > 0) {
                                $qty = round((float) $row['quantity'], 2);
                                $dir = strtolower(trim((string) ($row['direction'] ?? 'increase')));
                                $delta = in_array($dir, ['decrease', 'down', 'sub', 'minus', 'out'], true) ? -$qty : $qty;
                                $stockAfter = round($stockBefore + $delta, 2);
                            } else {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'message' => 'Either new_stock, quantity_delta, or quantity is required for an adjustment.',
                                ];
                                throw new \RuntimeException($txError['message']);
                            }

                            if ($stockAfter < 0) {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'available_stock' => $stockBefore,
                                    'message' => "Adjustment would result in negative stock ({$stockAfter} {$part->unit}).",
                                ];
                                throw new \RuntimeException($txError['message']);
                            }

                            if (abs($delta) < 0.0001) {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'message' => 'Adjusted stock equals current stock (zero delta).',
                                ];
                                throw new \RuntimeException($txError['message']);
                            }
                        }

                        $hasUnitCost = array_key_exists('unit_cost', $row) && $row['unit_cost'] !== null && is_numeric($row['unit_cost']);
                        $unitCost = $hasUnitCost
                            ? round(max(0.0, (float) $row['unit_cost']), 2)
                            : round((float) $part->unit_price, 2);
                        $totalCost = round($qty * $unitCost, 2);

                        $date = !empty($row['date'])
                            ? Carbon::parse((string) $row['date'])->toDateString()
                            : now()->toDateString();

                        $customRef = trim((string) ($row['reference'] ?? ''));
                        if ($customRef !== '') {
                            if (SparePartMovement::withTrashed()->where('reference', $customRef)->exists()) {
                                $txError = [
                                    'ok' => false,
                                    'status' => 422,
                                    'message' => "Movement reference '{$customRef}' already exists.",
                                ];
                                throw new \RuntimeException($txError['message']);
                            }
                            $reference = $customRef;
                        } else {
                            $reference = SparePartMovement::generateNextReference($type, $date);
                        }

                        $part->current_stock = $stockAfter;
                        if ($type === 'stock_in' && !empty($row['update_unit_price']) && $hasUnitCost) {
                            $part->unit_price = $unitCost;
                        }
                        $part->save();

                        $recipientName = trim((string) ($row['recipient_name'] ?? ''));
                        $workforceId = !empty($row['workforce_id']) ? (int) $row['workforce_id'] : null;
                        if ($recipientName === '' && $workforceId) {
                            $recipientName = (string) (Workforce::find($workforceId)?->full_name ?? '');
                        }

                        $movement = SparePartMovement::create([
                            'reference' => $reference,
                            'spare_part_id' => $part->id,
                            'type' => $type,
                            'quantity' => $qty,
                            'quantity_delta' => $delta,
                            'stock_before' => $stockBefore,
                            'stock_after' => $stockAfter,
                            'unit_cost' => $unitCost,
                            'total_cost' => $totalCost,
                            'date' => $date,
                            'supplier_id' => !empty($row['supplier_id']) ? (int) $row['supplier_id'] : ($type === 'stock_in' ? $part->supplier_id : null),
                            'section_id' => !empty($row['section_id']) ? (int) $row['section_id'] : null,
                            'workforce_id' => $workforceId,
                            'recipient_name' => $recipientName !== '' ? $recipientName : null,
                            'machine_name' => isset($row['machine_name']) && trim((string) $row['machine_name']) !== '' ? trim((string) $row['machine_name']) : null,
                            'work_order_ref' => isset($row['work_order_ref']) && trim((string) $row['work_order_ref']) !== '' ? trim((string) $row['work_order_ref']) : null,
                            'reason' => isset($row['reason']) && trim((string) $row['reason']) !== '' ? trim((string) $row['reason']) : null,
                            'notes' => isset($row['notes']) && trim((string) $row['notes']) !== '' ? trim((string) $row['notes']) : null,
                            'created_by' => $user->id,
                        ]);

                        $movement->load(['sparePart:id,reference,name,unit,bin_location,spare_part_category_id', 'supplier:id,name', 'section:id,name', 'workforce:id,full_name,matricule', 'creator:id,name']);
                        $part->load(['category', 'supplier:id,name', 'warehouse:id,name', 'creator:id,name']);

                        $createdMovements[] = $movement->toArray();
                        $movementIds[] = (int) $movement->id;
                        $movementRefs[] = $movement->reference;
                        $totalCostSum += $totalCost;
                        $updatedParts[$part->id] = $part->toArray();

                        if (in_array($part->stock_status, ['low_stock', 'out_of_stock'], true)) {
                            $lowStockAlert = true;
                        }
                    }
                });
            } catch (Throwable $e) {
                if ($txError === null) {
                    $txError = [
                        'ok' => false,
                        'status' => 422,
                        'message' => $e->getMessage(),
                    ];
                }
            }
        });

        if ($txError !== null) {
            return $txError;
        }

        return [
            'ok' => true,
            'affected_count' => count($createdMovements),
            'skipped_count' => 0,
            'affected_ids' => $movementIds,
            'total_weight' => 0.0,
            'total_price' => round($totalCostSum, 2),
            'sample_record' => $createdMovements[0] ?? [],
            'updated_parts' => $updatedParts,
            'low_stock_alert' => $lowStockAlert,
            'movement_references' => $movementRefs,
        ];
    }

    /**
     * @param array<int|string, array<string, mixed>> $records
     */
    private function broadcastSecondaryModels(
        User $actor,
        string $modelName,
        string $action,
        array $records,
        string $permissionKey
    ): void {
        try {
            foreach ($records as $record) {
                $recordId = (int) ($record['id'] ?? 0);
                $payload = array_merge($record, ['via_ai' => true]);
                $wireData = BroadcastPayloadHelper::compact($modelName, $payload);

                broadcast(new ModelChanged(
                    $modelName,
                    $action,
                    $recordId,
                    $actor->name,
                    $wireData,
                    $actor->id,
                    $permissionKey
                ))->toOthers();
            }
        } catch (Throwable $e) {
            Log::warning("[AiCrudExecutorService] Secondary {$modelName} broadcast failed: " . $e->getMessage());
        }
    }

    private function nextSparePartReferenceNumber(): int
    {
        $candidate = SparePart::generateNextReference();
        if (preg_match('/^PR-(\d+)$/i', $candidate, $m)) {
            return (int) $m[1];
        }

        return 1;
    }

    /**
     * @param array<string, bool> $seenRefs
     * @return array{row?: array<string, mixed>, error?: string}
     */
    private function prepareSparePartInsertRow(
        array $row,
        ?int &$nextSeq,
        array &$seenRefs,
        ?User $actor
    ): array {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name === '') {
            return ['error' => 'Spare part name is required.'];
        }
        $row['name'] = $name;

        $ref = trim((string) ($row['reference'] ?? ''));
        if ($ref === '') {
            $seq = $nextSeq ?? 1;
            do {
                $ref = 'PR-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                $seq++;
            } while (isset($seenRefs[$ref]) || SparePart::withTrashed()->where('reference', $ref)->exists());
            $nextSeq = $seq;
        } else {
            if (isset($seenRefs[$ref]) || SparePart::withTrashed()->where('reference', $ref)->exists()) {
                return ['error' => "Spare part reference '{$ref}' already exists."];
            }
        }
        $seenRefs[$ref] = true;
        $row['reference'] = $ref;

        $unit = trim((string) ($row['unit'] ?? ''));
        $row['unit'] = $unit !== '' ? $unit : 'pcs';
        if (!in_array($row['unit'], SparePart::UNITS, true)) {
            return ['error' => "Invalid unit '{$row['unit']}'. Allowed: " . implode(', ', SparePart::UNITS) . '.'];
        }

        $condition = trim((string) ($row['condition'] ?? ''));
        $row['condition'] = $condition !== '' ? $condition : 'new';
        if (!in_array($row['condition'], SparePart::CONDITIONS, true)) {
            return ['error' => "Invalid condition '{$row['condition']}'. Allowed: " . implode(', ', SparePart::CONDITIONS) . '.'];
        }

        $row['current_stock'] = round((float) ($row['current_stock'] ?? 0), 2);
        if ($row['current_stock'] < 0) {
            return ['error' => 'Initial current_stock cannot be negative.'];
        }

        $row['min_stock'] = round(max(0.0, (float) ($row['min_stock'] ?? 0)), 2);
        $row['unit_price'] = round(max(0.0, (float) ($row['unit_price'] ?? 0)), 2);
        if (array_key_exists('max_stock', $row) && $row['max_stock'] !== null && $row['max_stock'] !== '') {
            $row['max_stock'] = round(max(0.0, (float) $row['max_stock']), 2);
        }
        $row['is_active'] = array_key_exists('is_active', $row) && $row['is_active'] !== null
            ? (bool) $row['is_active']
            : true;

        if (!array_key_exists('created_by', $row) || $row['created_by'] === null) {
            $row['created_by'] = $actor?->id;
        }

        return ['row' => $row];
    }

    /**
     * @return array{row?: array<string, mixed>, error?: string}
     */
    private function prepareSparePartCategoryInsertRow(array $row): array
    {
        $fallback = '';
        foreach (['name_fr', 'name', 'name_en', 'name_es'] as $field) {
            $val = trim((string) ($row[$field] ?? ''));
            if ($val !== '') {
                $fallback = $val;
                break;
            }
        }
        if ($fallback === '') {
            return ['error' => 'At least one category name (name, name_fr, name_en, or name_es) is required.'];
        }

        foreach (['name', 'name_fr', 'name_en', 'name_es'] as $field) {
            $val = trim((string) ($row[$field] ?? ''));
            $row[$field] = $val !== '' ? $val : $fallback;
        }

        if (trim((string) ($row['icon'] ?? '')) === '') {
            $row['icon'] = 'mdi-cog-outline';
        }
        if (trim((string) ($row['color'] ?? '')) === '') {
            $row['color'] = '#2563EB';
        }
        if (array_key_exists('code', $row) && trim((string) $row['code']) === '') {
            $row['code'] = null;
        }

        return ['row' => $row];
    }

    private function normalizeEmptyWarehouseFks(string $table, array $row): array
    {
        $scopeCols = self::WAREHOUSE_SCOPE_RULES[$table] ?? [];
        foreach (array_keys($scopeCols) as $col) {
            if (array_key_exists($col, $row) && $row[$col] === '') {
                $row[$col] = null;
            }
        }

        return $row;
    }

    private function validateWarehouseScopeColumns(string $table, array $row): ?string
    {
        $scopeCols = self::WAREHOUSE_SCOPE_RULES[$table] ?? [];
        if (empty($scopeCols)) {
            return null;
        }

        $rules = [];
        $data = [];
        foreach ($scopeCols as $col => $scope) {
            if (!array_key_exists($col, $row) || $row[$col] === null || $row[$col] === '') {
                continue;
            }
            $data[$col] = $row[$col];
            $rules[$col] = ['integer', new WarehouseStockScopeRule($scope)];
        }

        if (empty($rules)) {
            return null;
        }

        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            return $validator->errors()->first();
        }

        return null;
    }

    /**
     * @param array<int, string> $columns
     * @return array{row?: array<string, mixed>, error?: string}
     */
    private function prepareWarehouseInsertRow(array $row, array $columns): array
    {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name === '') {
            return ['error' => 'Warehouse name is required.'];
        }
        $row['name'] = $name;

        if (array_key_exists('stock_type', $row) && $row['stock_type'] !== null && trim((string) $row['stock_type']) !== '') {
            $rawType = trim((string) $row['stock_type']);
            if (!Warehouse::isKnownStockTypeInput($rawType)) {
                return ['error' => "Invalid warehouse stock_type '{$rawType}'. Allowed: company, third_party, spare_parts."];
            }
            $stockType = Warehouse::normalizeStockType($rawType);
        } else {
            $stockType = (!empty($row['client_id']) || !empty($row['supplier_id']))
                ? Warehouse::STOCK_TYPE_THIRD_PARTY
                : Warehouse::STOCK_TYPE_COMPANY;
        }

        $normalized = Warehouse::normalizePayloadForStockType($row, $stockType);
        if ($stockType !== Warehouse::STOCK_TYPE_SPARE_PARTS) {
            $whType = trim((string) ($normalized['warehouse_type'] ?? 'FishType'));
            if (!in_array($whType, ['FishType', 'GuanoType', 'PackageType'], true)) {
                return ['error' => "Invalid warehouse_type '{$whType}'. Allowed: FishType, GuanoType, PackageType."];
            }
            $normalized['warehouse_type'] = $whType;
        }

        return ['row' => $this->filterColumnsForTable($normalized, $columns, true)];
    }
}
