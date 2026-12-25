<?php

namespace App\Services\Ai;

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
use App\Services\Ai\Mutations\AiMutationAuditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AiCrudExecutorService
{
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
        'ai_exports',
        'ai_mutation_proposals',
        'ai_mutation_audit_logs',
        'ai_data_entry_batches',
        'ai_data_entry_chunks',
        'ai_proactive_runs',
        'ai_proactive_alerts',
        'ai_proactive_alert_states',
        'ai_proactive_reports',
        'ai_change_evaluations',
        'ai_alert_deliveries',
        'ai_user_alert_preferences',
        'ai_image_extraction_saves',
        'charge_reminders',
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

        if ($cleanTable === '' || str_starts_with($cleanTable, 'ai_') || in_array($cleanTable, self::FORBIDDEN_TABLES, true)) {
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

        if (str_starts_with($table, 'ai_') || in_array($table, self::FORBIDDEN_TABLES, true)) {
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
     * Permanently retired in Stage 4B (D2).
     *
     * Legacy generic CRUD execution is disabled across all tables and roles.
     * Mutations must use dedicated Stage 4B domain-service mutation proposals under /api/ai/mutations/*.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $excelData
     * @return array<string, mixed>
     */
    public function executeAction(User $user, array $spec, array $excelData = []): array
    {
        $table = strtolower(trim((string) ($spec['table'] ?? '')));
        $operation = $this->normalizeOperation((string) ($spec['operation'] ?? $spec['action'] ?? ''));

        try {
            app(AiMutationAuditService::class)->record('legacy_crud_blocked', $user, [
                'permission_granted' => false,
                'module_key' => $table !== '' ? $table : 'legacy_crud',
                'action_name' => $operation !== '' ? $operation : 'execute_action',
                'domain_service' => self::class,
                'result_status' => 'retired',
                'result_summary' => [
                    'ok' => false,
                    'code' => 'legacy_crud_retired',
                    'legacy_retired' => true,
                    'table' => $table,
                    'operation' => $operation,
                ],
                'error_message' => 'Legacy AiCrudExecutorService::executeAction() is permanently retired (HTTP 410).',
            ]);
        } catch (Throwable) {
            // Never allow audit unavailability to break the HTTP 410 retirement contract.
        }

        return [
            'ok' => false,
            'executed' => false,
            'status' => 410,
            'code' => 'legacy_crud_retired',
            'legacy_retired' => true,
            'permission_denied' => true,
            'table' => $table,
            'operation' => $operation,
            'message' => 'Legacy AiCrudExecutorService::executeAction() is permanently retired. Use Stage 4B domain-service mutation proposals under /api/ai/mutations/*.',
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
}
