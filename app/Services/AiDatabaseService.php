<?php

namespace App\Services;

use App\Events\ModelChanged;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\Notification;
use App\Models\User;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AiDatabaseService
{
    public const SCHEMA_CACHE_TTL_SECONDS = 1800;

    public const DEFAULT_MAX_SELECT_ROWS = 200;

    private const SAMPLE_RECORDS_LIMIT = 50;

    private const SAMPLE_IDS_LIMIT = 200;

    private const BULK_CHUNK_SIZE = 500;

    private const AUDIT_INDIVIDUAL_THRESHOLD = 25;

    private const AUDIT_CHUNK_THRESHOLD = 500;

    /**
     * Framework/security tables completely hidden from AI schema exposure and CRUD.
     */
    private const BLOCKED_TABLES = [
        'migrations',
        'personal_access_tokens',
        'password_resets',
        'password_reset_tokens',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'audit_logs',
        'notifications',
        'push_subscriptions',
        'chat_messages',
        'chat_conversations',
        'ai_query_messages',
    ];

    /**
     * Sensitive tables restricted exclusively to Super Admin users.
     */
    private const SUPER_ADMIN_ONLY_TABLES = [
        'users',
        'roles',
        'company_settings',
        'fiscal_year_closings',
        'fiscal_year_closing_lines',
        'client_fiscal_year_closings',
        'client_fiscal_year_closing_lines',
        'warehouse_stock_resets',
    ];

    /**
     * Mapping from Super-Admin-only tables to representative RBAC permission keys for diagnostics.
     */
    private const SUPER_ADMIN_REQUIRED_PERMISSIONS = [
        'users' => 'users.manage',
        'roles' => 'users.roles',
        'company_settings' => 'settings.company',
        'fiscal_year_closings' => 'supplier_invoices.manage',
        'fiscal_year_closing_lines' => 'supplier_invoices.manage',
        'client_fiscal_year_closings' => 'client_invoices.manage',
        'client_fiscal_year_closing_lines' => 'client_invoices.manage',
        'warehouse_stock_resets' => 'inventory.delete',
    ];

    /**
     * Logical FK targets across tables lacking explicit SQL FOREIGN KEY constraints (plus explicit FKs).
     */
    private const LOGICAL_FOREIGN_KEYS = [
        'workforce_id' => ['table' => 'workforces', 'column' => 'id'],
        'section_id' => ['table' => 'sections', 'column' => 'id'],
        'corporal_id' => ['table' => 'corporals', 'column' => 'id'],
        'team_id' => ['table' => 'teams', 'column' => 'id'],
        'supplier_id' => ['table' => 'suppliers', 'column' => 'id'],
        'client_id' => ['table' => 'clients', 'column' => 'id'],
        'warehouse_id' => ['table' => 'warehouses', 'column' => 'id'],
        'source_warehouse_id' => ['table' => 'warehouses', 'column' => 'id'],
        'destination_warehouse_id' => ['table' => 'warehouses', 'column' => 'id'],
        'warehouse_category_id' => ['table' => 'warehouse_categories', 'column' => 'id'],
        'charge_id' => ['table' => 'charges', 'column' => 'id'],
        'charge_category_id' => ['table' => 'charge_categories', 'column' => 'id'],
        'detail_charge_category_id' => ['table' => 'detail_charge_categories', 'column' => 'id'],
        'production_id' => ['table' => 'productions', 'column' => 'id'],
        'production_category_id' => ['table' => 'production_categories', 'column' => 'id'],
        'detail_production_category_id' => ['table' => 'detail_production_categories', 'column' => 'id'],
        'quality_control_id' => ['table' => 'quality_controls', 'column' => 'id'],
        'shipping_id' => ['table' => 'shippings', 'column' => 'id'],
        'shipping_category_id' => ['table' => 'shipping_categories', 'column' => 'id'],
        'detail_shipping_category_id' => ['table' => 'detail_shipping_categories', 'column' => 'id'],
        'inventory_id' => ['table' => 'inventories', 'column' => 'id'],
        'detail_inventory_category_id' => ['table' => 'detail_inventory_categories', 'column' => 'id'],
        'warehouse_transfer_id' => ['table' => 'warehouse_transfers', 'column' => 'id'],
        'warehouse_transfer_category_id' => ['table' => 'warehouse_transfer_categories', 'column' => 'id'],
        'warehouse_balance_id' => ['table' => 'warehouse_balances', 'column' => 'id'],
        'supplier_invoice_id' => ['table' => 'supplier_invoices', 'column' => 'id'],
        'client_invoice_id' => ['table' => 'client_invoices', 'column' => 'id'],
        'storage_invoice_id' => ['table' => 'storage_invoices', 'column' => 'id'],
        'order_transfer_id' => ['table' => 'order_transfers', 'column' => 'id'],
        'fishery_id' => ['table' => 'fisheries', 'column' => 'id'],
        'ship_id' => ['table' => 'ships', 'column' => 'id'],
        'origin_id' => ['table' => 'origins', 'column' => 'id'],
        'truck_id' => ['table' => 'trucks', 'column' => 'id'],
        'fish_type_id' => ['table' => 'fish_types', 'column' => 'id'],
        'fish_family_id' => ['table' => 'fish_families', 'column' => 'id'],
        'fish_process_type_id' => ['table' => 'fish_process_types', 'column' => 'id'],
        'package_type_id' => ['table' => 'package_types', 'column' => 'id'],
        'target_package_type_id' => ['table' => 'package_types', 'column' => 'id'],
        'custom_chart_id' => ['table' => 'custom_charts', 'column' => 'id'],
        'fiscal_year_closing_id' => ['table' => 'fiscal_year_closings', 'column' => 'id'],
        'client_fiscal_year_closing_id' => ['table' => 'client_fiscal_year_closings', 'column' => 'id'],
        'role_id' => ['table' => 'roles', 'column' => 'id'],
        'created_by' => ['table' => 'users', 'column' => 'id'],
        'approved_by' => ['table' => 'users', 'column' => 'id'],
        'generated_by' => ['table' => 'users', 'column' => 'id'],
    ];

    /**
     * Columns that must never be returned in SELECT queries or ModelChanged payloads.
     */
    private const SENSITIVE_COLUMNS = [
        'password',
        'remember_token',
        'token',
        'auth_token',
        'public_key',
    ];

    /**
     * Whitelisted operational & parameter tables with RBAC, ModelChanged, and AI CRUD metadata.
     */
    private const TABLE_REGISTRY = [
        'charges' => [
            'model' => 'Charge',
            'permission_module' => 'charges',
            'ai_keys' => ['Charge'],
            'json_columns' => ['reception_tracking_number', 'tracking_onp_numbers'],
            'summary_columns' => ['id', 'date', 'charge_category_id', 'supplier_id', 'total_weight', 'total_price', 'reception_tracking_number'],
        ],
        'detail_charges' => [
            'model' => 'DetailCharge',
            'permission_module' => 'charges',
            'ai_keys' => ['Charge', 'DetailCharge'],
            'json_columns' => [],
            'summary_columns' => ['id', 'charge_id', 'detail_charge_category_id', 'weight', 'unit_price', 'total_price', 'warehouse_id'],
        ],
        'charge_categories' => [
            'model' => 'ChargeCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.charges',
            'ai_keys' => ['ChargeCategory', 'Charge'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'name_fr', 'name_en', 'name_es'],
        ],
        'detail_charge_categories' => [
            'model' => 'DetailChargeCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.charges',
            'ai_keys' => ['DetailChargeCategory', 'Charge'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es', 'charge_category_id'],
        ],
        'static_charges' => [
            'model' => 'StaticCharge',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.static_charges',
            'ai_keys' => ['StaticCharge', 'Charge'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'amount', 'date_range_type', 'date_start', 'date_end', 'is_active'],
        ],
        'productions' => [
            'model' => 'Production',
            'permission_module' => 'production',
            'ai_keys' => ['Production'],
            'json_columns' => ['reception_tracking_number', 'tracking_onp_numbers', 'production_tracking_number'],
            'summary_columns' => ['id', 'date', 'production_category_id', 'production_type', 'total_weight', 'total_price', 'fresh_reception_weight', 'frozen_production_weight'],
        ],
        'detail_productions' => [
            'model' => 'DetailProduction',
            'permission_module' => 'production',
            'ai_keys' => ['Production', 'DetailProduction'],
            'json_columns' => ['secondary_packaging_details'],
            'summary_columns' => ['id', 'production_id', 'detail_production_category_id', 'weight', 'unit_price', 'total_price'],
        ],
        'production_categories' => [
            'model' => 'ProductionCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.production',
            'ai_keys' => ['ProductionCategory', 'Production'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'name_fr', 'name_en', 'name_es'],
        ],
        'detail_production_categories' => [
            'model' => 'DetailProductionCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.production',
            'ai_keys' => ['DetailProductionCategory', 'Production'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es', 'production_category_id'],
        ],
        'quality_controls' => [
            'model' => 'QualityControl',
            'permission_module' => 'quality_control',
            'ai_keys' => ['QualityControl', 'Production'],
            'json_columns' => [],
            'summary_columns' => ['id', 'production_id', 'lot_id', 'species', 'quantity_kg', 'overall_grade', 'decision', 'inspection_date'],
        ],
        'quality_control_items' => [
            'model' => 'QualityControlItem',
            'permission_module' => 'quality_control',
            'ai_keys' => ['QualityControl'],
            'json_columns' => [],
            'summary_columns' => ['id', 'quality_control_id', 'check_name', 'result', 'value'],
        ],
        'shippings' => [
            'model' => 'Shipping',
            'permission_module' => 'shippings',
            'ai_keys' => ['Shipping'],
            'json_columns' => ['shipping_tracking_number', 'tracking_onp_numbers'],
            'summary_columns' => ['id', 'date', 'shipping_category_id', 'client_id', 'total_weight', 'total_price', 'direction'],
        ],
        'detail_shippings' => [
            'model' => 'DetailShipping',
            'permission_module' => 'shippings',
            'ai_keys' => ['Shipping', 'DetailShipping'],
            'json_columns' => [],
            'summary_columns' => ['id', 'shipping_id', 'detail_shipping_category_id', 'weight', 'unit_price', 'total_price'],
        ],
        'shipping_categories' => [
            'model' => 'ShippingCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.shippings',
            'ai_keys' => ['ShippingCategory', 'Shipping'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'name_fr', 'name_en', 'name_es'],
        ],
        'detail_shipping_categories' => [
            'model' => 'DetailShippingCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.shippings',
            'ai_keys' => ['DetailShippingCategory', 'Shipping'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es', 'shipping_category_id'],
        ],
        'supplier_invoices' => [
            'model' => 'SupplierInvoice',
            'permission_module' => 'supplier_invoices',
            'ai_keys' => ['SupplierInvoice', 'Payment'],
            'json_columns' => ['tracking_numbers'],
            'summary_columns' => ['id', 'date', 'supplier_id', 'type_invoice', 'total_weight', 'total_price', 'tracking_numbers'],
        ],
        'supplier_payments' => [
            'model' => 'SupplierPayment',
            'permission_module' => 'supplier_invoices',
            'permission_exact' => 'supplier_invoices.settlement',
            'ai_keys' => ['SupplierPayment', 'Payment'],
            'json_columns' => [],
            'summary_columns' => ['id', 'date', 'supplier_id', 'supplier_invoice_id', 'payment_type', 'amount', 'reference', 'bank_name'],
        ],
        'client_invoices' => [
            'model' => 'ClientInvoice',
            'permission_module' => 'client_invoices',
            'ai_keys' => ['ClientInvoice', 'Payment'],
            'json_columns' => ['tracking_numbers', 'client_ids'],
            'summary_columns' => ['id', 'date', 'client_id', 'type_invoice', 'total_weight', 'total_price', 'tracking_numbers'],
        ],
        'client_payments' => [
            'model' => 'ClientPayment',
            'permission_module' => 'client_invoices',
            'permission_exact' => 'client_invoices.settlement',
            'ai_keys' => ['ClientPayment', 'Payment'],
            'json_columns' => [],
            'summary_columns' => ['id', 'date', 'client_id', 'client_invoice_id', 'payment_type', 'amount', 'reference', 'bank_name'],
        ],
        'warehouses' => [
            'model' => 'Warehouse',
            'permission_module' => 'warehouses',
            'ai_keys' => ['Warehouse'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'warehouse_type', 'stock_type', 'total_weight'],
        ],
        'warehouse_categories' => [
            'model' => 'WarehouseCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.warehouses',
            'ai_keys' => ['WarehouseCategory', 'Warehouse'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'description'],
        ],
        'warehouse_balances' => [
            'model' => 'WarehouseBalance',
            'permission_module' => 'warehouses',
            'ai_keys' => ['WarehouseBalance', 'Warehouse'],
            'json_columns' => [],
            'summary_columns' => ['id', 'warehouse_id', 'stockable_type', 'stockable_id', 'date', 'total_weight', 'remaining_weight', 'total_price'],
        ],
        'warehouse_balance_operations' => [
            'model' => 'WarehouseBalanceOperation',
            'permission_module' => 'warehouses',
            'ai_keys' => ['WarehouseBalanceOperation', 'Warehouse'],
            'json_columns' => [],
            'summary_columns' => ['id', 'warehouse_balance_id', 'date', 'weight', 'unit_price', 'total_price'],
        ],
        'warehouse_transfers' => [
            'model' => 'WarehouseTransfer',
            'permission_module' => 'warehouse_transfers',
            'ai_keys' => ['WarehouseTransfer'],
            'json_columns' => ['transfer_tracking_number'],
            'summary_columns' => ['id', 'date', 'total_weight', 'transfer_tracking_number'],
        ],
        'detail_warehouse_transfers' => [
            'model' => 'DetailWarehouseTransfer',
            'permission_module' => 'warehouse_transfers',
            'ai_keys' => ['WarehouseTransfer', 'DetailWarehouseTransfer'],
            'json_columns' => [],
            'summary_columns' => ['id', 'warehouse_transfer_id', 'source_warehouse_id', 'destination_warehouse_id', 'weight'],
        ],
        'warehouse_transfer_categories' => [
            'model' => 'WarehouseTransferCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.transfer_categories',
            'ai_keys' => ['WarehouseTransferCategory'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es'],
        ],
        'inventories' => [
            'model' => 'Inventory',
            'permission_module' => 'inventory',
            'ai_keys' => ['Inventory'],
            'json_columns' => ['inventory_tracking_number'],
            'summary_columns' => ['id', 'date', 'total_weight', 'total_price', 'inventory_tracking_number'],
        ],
        'detail_inventories' => [
            'model' => 'DetailInventory',
            'permission_module' => 'inventory',
            'ai_keys' => ['Inventory', 'DetailInventory'],
            'json_columns' => [],
            'summary_columns' => ['id', 'inventory_id', 'warehouse_id', 'weight', 'unit_price', 'total_price'],
        ],
        'detail_inventory_categories' => [
            'model' => 'DetailInventoryCategory',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.inventory_categories',
            'ai_keys' => ['DetailInventoryCategory'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es'],
        ],
        'sejour_rates' => [
            'model' => 'SejourRate',
            'permission_module' => 'warehouses',
            'permission_exact' => 'warehouses.sejour_rates',
            'ai_keys' => ['SejourRate', 'Warehouse'],
            'json_columns' => [],
            'summary_columns' => ['id', 'warehouse_id', 'start_date', 'end_date', 'daily_rate_per_kg', 'service_unit_price'],
        ],
        'storage_invoices' => [
            'model' => 'StorageInvoice',
            'permission_module' => 'warehouses',
            'permission_exact' => 'warehouses.storage_invoices',
            'ai_keys' => ['StorageInvoice', 'Warehouse'],
            'json_columns' => [],
            'summary_columns' => ['id', 'invoice_number', 'warehouse_id', 'year', 'month', 'total_amount', 'status'],
        ],
        'storage_invoice_lines' => [
            'model' => 'StorageInvoiceLine',
            'permission_module' => 'warehouses',
            'permission_exact' => 'warehouses.storage_invoices',
            'ai_keys' => ['StorageInvoice'],
            'json_columns' => [],
            'summary_columns' => ['id', 'storage_invoice_id', 'label', 'quantity_kg', 'total_amount'],
        ],
        'order_transfers' => [
            'model' => 'OrderTransfer',
            'permission_module' => 'order_transfers',
            'ai_keys' => ['OrderTransfer', 'Payment'],
            'json_columns' => [],
            'summary_columns' => ['id', 'transfer_number', 'date', 'amount', 'currency', 'motif'],
        ],
        'order_transfer_beneficiaries' => [
            'model' => 'OrderTransferBeneficiary',
            'permission_module' => 'order_transfers',
            'ai_keys' => ['OrderTransfer'],
            'json_columns' => [],
            'summary_columns' => ['id', 'order_transfer_id', 'beneficiary_type', 'beneficiary_id'],
        ],
        'workforces' => [
            'model' => 'Workforce',
            'permission_module' => 'workforce',
            'ai_keys' => ['Workforce'],
            'json_columns' => ['previous_team_ids'],
            'summary_columns' => ['id', 'full_name', 'matricule', 'cni', 'cnss_id', 'daily_price', 'status'],
        ],
        'corporals' => [
            'model' => 'Corporal',
            'permission_module' => 'workforce',
            'permission_exact' => 'workforce.corporals',
            'ai_keys' => ['Corporal'],
            'json_columns' => [],
            'summary_columns' => ['id', 'full_name', 'cni', 'daily_price', 'is_quinzaine'],
        ],
        'sections' => [
            'model' => 'Section',
            'permission_module' => 'workforce',
            'permission_exact' => 'workforce.sections',
            'ai_keys' => ['Section'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'daily_price', 'is_price_modifiable'],
        ],
        'teams' => [
            'model' => 'Team',
            'permission_module' => 'workforce',
            'permission_exact' => 'workforce.teams',
            'ai_keys' => ['Team', 'Workforce'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'corporal_id', 'description'],
        ],
        'fortnight_activities' => [
            'model' => 'FortnightActivity',
            'permission_module' => 'workforce',
            'permission_exact' => 'workforce.fortnight',
            'permission_alternatives_by_op' => [
                'insert' => ['workforce.create'],
                'update' => ['workforce.edit'],
                'delete' => ['workforce.delete'],
            ],
            'ai_keys' => ['FortnightActivity', 'Activity'],
            'json_columns' => [],
            'summary_columns' => ['id', 'workforce_id', 'date', 'fortnight_period', 'section_id', 'corporal_id', 'price'],
        ],
        'workforce_fortnight_payments' => [
            'model' => 'WorkforceFortnightPayment',
            'permission_module' => 'workforce',
            'permission_exact' => 'workforce.fortnight',
            'ai_keys' => ['WorkforceFortnightPayment', 'Workforce', 'Payment'],
            'json_columns' => [],
            'summary_columns' => ['id', 'workforce_id', 'year', 'month', 'fortnight_period', 'is_paid'],
        ],
        'workforce_movements' => [
            'model' => 'WorkforceMovement',
            'permission_module' => 'workforce',
            'permission_exact' => 'workforce.absence',
            'ai_keys' => ['WorkforceMovement', 'Workforce'],
            'json_columns' => ['previous_team_ids', 'metadata'],
            'summary_columns' => ['id', 'workforce_id', 'type', 'start_date', 'end_date', 'days_count', 'reason'],
        ],
        'fortnight_settings' => [
            'model' => 'FortnightSetting',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.fortnight',
            'ai_keys' => ['FortnightSetting'],
            'json_columns' => [],
            'summary_columns' => ['id', 'date_start', 'date_end', 'q1_max_salary', 'q2_max_salary'],
        ],
        'suppliers' => [
            'model' => 'Supplier',
            'permission_module' => 'charges',
            'permission_alternatives_by_op' => [
                'insert' => ['supplier_invoices.create'],
                'update' => ['supplier_invoices.edit'],
                'delete' => ['supplier_invoices.delete'],
            ],
            'ai_keys' => ['Supplier'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'ice', 'phone', 'city', 'plafond_amount', 'active_status'],
        ],
        'clients' => [
            'model' => 'Client',
            'permission_module' => 'shippings',
            'permission_alternatives_by_op' => [
                'insert' => ['client_invoices.create'],
                'update' => ['client_invoices.edit'],
                'delete' => ['client_invoices.delete'],
            ],
            'ai_keys' => ['Client'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'ice', 'phone', 'city', 'country', 'plafond_amount', 'active_status'],
        ],
        'trucks' => [
            'model' => 'Truck',
            'permission_module' => 'charges',
            'ai_keys' => ['Truck'],
            'json_columns' => [],
            'summary_columns' => ['id', 'registration_plate'],
        ],
        'ships' => [
            'model' => 'Ship',
            'permission_module' => 'charges',
            'ai_keys' => ['Ship'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'imo_number'],
        ],
        'fisheries' => [
            'model' => 'Fishery',
            'permission_module' => 'charges',
            'ai_keys' => ['Fishery'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'name_fr', 'name_en', 'name_es'],
        ],
        'origins' => [
            'model' => 'Origin',
            'permission_module' => 'charges',
            'ai_keys' => ['Origin'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'description'],
        ],
        'fish_families' => [
            'model' => 'FishFamily',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.fish',
            'ai_keys' => ['FishFamily'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es'],
        ],
        'fish_types' => [
            'model' => 'FishType',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.fish',
            'ai_keys' => ['FishType'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'scientific_name', 'type'],
        ],
        'fish_process_types' => [
            'model' => 'FishProcessType',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.fish',
            'ai_keys' => ['FishProcessType'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name', 'description'],
        ],
        'fish_type_waps' => [
            'model' => 'FishTypeWap',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.fish',
            'ai_keys' => ['FishTypeWap', 'FishType'],
            'json_columns' => [],
            'summary_columns' => ['id', 'fish_type_id', 'warehouse_id', 'date_start', 'date_end', 'wap'],
        ],
        'package_types' => [
            'model' => 'PackageType',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.packages',
            'ai_keys' => ['PackageType'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es', 'size', 'type_emballage'],
        ],
        'package_secondary_configs' => [
            'model' => 'PackageSecondaryConfig',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.packages',
            'ai_keys' => ['PackageSecondaryConfig', 'PackageType'],
            'json_columns' => ['components'],
            'summary_columns' => ['id', 'package_type_id', 'date_start', 'date_end', 'unit_cost'],
        ],
        'package_type_components' => [
            'model' => 'PackageTypeComponent',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.packages',
            'ai_keys' => ['PackageType'],
            'json_columns' => [],
            'summary_columns' => ['id', 'package_type_id', 'target_package_type_id', 'multiplier'],
        ],
        'package_type_stocks' => [
            'model' => 'PackageTypeStock',
            'permission_module' => 'warehouses',
            'ai_keys' => ['PackageTypeStock', 'PackageType'],
            'json_columns' => [],
            'summary_columns' => ['id', 'warehouse_id', 'package_type_id', 'quantity'],
        ],
        'guano_types' => [
            'model' => 'GuanoType',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.guano',
            'ai_keys' => ['GuanoType'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice'],
        ],
        'bank_names' => [
            'model' => 'BankName',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.banks',
            'ai_keys' => ['BankName'],
            'json_columns' => [],
            'summary_columns' => ['id', 'name'],
        ],
        'custom_charts' => [
            'model' => 'CustomChart',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.charts',
            'ai_keys' => ['CustomChart'],
            'json_columns' => ['chart_options'],
            'summary_columns' => ['id', 'title', 'chart_type', 'date_range_type', 'is_active'],
        ],
        'custom_chart_series' => [
            'model' => 'CustomChartSeries',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.charts',
            'ai_keys' => ['CustomChart'],
            'json_columns' => ['filters', 'formula_series_refs'],
            'summary_columns' => ['id', 'custom_chart_id', 'name', 'data_source', 'aggregate_field', 'aggregate_function'],
        ],
        'cost_configurations' => [
            'model' => 'CostConfiguration',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.cost_configuration',
            'ai_keys' => ['CostConfiguration'],
            'json_columns' => ['variables'],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'unit', 'formula', 'enabled'],
        ],
        'formulas' => [
            'model' => 'Formula',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.manage',
            'ai_keys' => ['Formula'],
            'json_columns' => ['expressions'],
            'summary_columns' => ['id', 'name_fr', 'name_en', 'type', 'enabled'],
        ],
        'profit_and_loss_accounts' => [
            'model' => 'ProfitAndLossAccount',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.manage',
            'ai_keys' => ['ProfitAndLossAccount'],
            'json_columns' => [],
            'summary_columns' => ['id', 'date', 'fiscal_year', 'period_label', 'total_revenue', 'total_expenses', 'net_profit'],
        ],
        'record_issues' => [
            'model' => 'RecordIssue',
            'permission_module' => 'charges',
            'ai_keys' => ['RecordIssue'],
            'json_columns' => [],
            'summary_columns' => ['id', 'record_type', 'record_id', 'bon_reference', 'status', 'description'],
        ],
        'invoice_layout_settings' => [
            'model' => 'InvoiceLayoutSetting',
            'permission_module' => 'settings',
            'permission_exact' => 'settings.company',
            'ai_keys' => ['InvoiceLayoutSetting'],
            'json_columns' => ['options'],
            'summary_columns' => ['id', 'invoice_type', 'header_title_text', 'header_style'],
        ],
    ];

    /**
     * Inspect live database columns, foreign keys, and table comments using information_schema
     * (with SQLite PRAGMA fallback for in-memory PHPUnit test runs), cached via Cache::remember.
     */
    public function getSchemaMetadata(bool $forceRefresh = false): array
    {
        $cacheKey = $this->schemaCacheKey();

        $computeSchema = function (): array {
            $driver = DB::getDriverName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                return $this->inspectMySqlInformationSchema();
            }

            if ($driver === 'sqlite') {
                return $this->inspectSqliteSchema();
            }

            return [
                'driver' => $driver,
                'database' => DB::getDatabaseName(),
                'tables' => [],
                'foreign_keys' => [],
                'relationships' => $this->getEloquentRelationshipsMap(),
            ];
        };

        try {
            if ($forceRefresh) {
                Cache::forget($cacheKey);
            }

            return Cache::remember($cacheKey, self::SCHEMA_CACHE_TTL_SECONDS, $computeSchema);
        } catch (Throwable $e) {
            Log::warning('[AiDatabaseService] Schema cache unavailable, computing live: ' . $e->getMessage());
            return $computeSchema();
        }
    }

    public function clearSchemaCache(): void
    {
        try {
            Cache::forget($this->schemaCacheKey());
        } catch (Throwable $e) {
            Log::warning('[AiDatabaseService] Schema cache clear skipped: ' . $e->getMessage());
        }
    }

    /**
     * Get column definitions for a specific table keyed by column name.
     */
    public function getTableColumns(string $table): array
    {
        $schema = $this->getSchemaMetadata();
        return $schema['tables'][$table]['columns'] ?? [];
    }

    /**
     * Get foreign keys originating from a specific table.
     */
    public function getTableForeignKeys(string $table): array
    {
        $schema = $this->getSchemaMetadata();
        return $schema['tables'][$table]['foreign_keys'] ?? [];
    }

    /**
     * Authoritative map of core Eloquent relationships across the Jupiter ERP database.
     */
    public function getEloquentRelationshipsMap(): array
    {
        return [
            'charges' => [
                'description' => 'Raw fish purchases & reception charges (PCGM 611/61)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'charge_category_id -> charge_categories.id',
                    'supplier_id -> suppliers.id',
                    'fishery_id -> fisheries.id',
                    'ship_id -> ships.id',
                    'origin_id -> origins.id',
                    'invoice_id -> supplier_invoices.id',
                ],
                'has_many' => ['detail_charges (detail_charges.charge_id)'],
                'has_one' => ['productions (productions.charge_id)'],
                'belongs_to_many' => ['trucks via charge_truck (charge_id, truck_id)'],
            ],
            'detail_charges' => [
                'description' => 'Line items inside a Charge reception',
                'soft_deletes' => true,
                'belongs_to' => [
                    'charge_id -> charges.id',
                    'detail_charge_category_id -> detail_charge_categories.id',
                    'package_type_id -> package_types.id',
                    'warehouse_id -> warehouses.id',
                    'truck_id -> trucks.id',
                    'supplier_id -> suppliers.id',
                ],
                'morph_to' => ['stockable (stockable_type = App\\\\Models\\\\FishType | App\\\\Models\\\\GuanoType | App\\\\Models\\\\PackageType, stockable_id)'],
            ],
            'productions' => [
                'description' => 'Factory processing batches (fresh, frozen, guano/fishmeal)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'production_category_id -> production_categories.id',
                    'charge_id -> charges.id',
                    'supplier_id -> suppliers.id',
                    'client_id -> clients.id',
                    'fishery_id -> fisheries.id',
                    'ship_id -> ships.id',
                    'origin_id -> origins.id',
                    'supplier_invoice_id -> supplier_invoices.id',
                    'client_invoice_id -> client_invoices.id',
                ],
                'has_many' => [
                    'detail_productions (detail_productions.production_id)',
                    'quality_controls (quality_controls.production_id)',
                ],
            ],
            'detail_productions' => [
                'description' => 'Line items inside a Production batch (includes secondary_packaging_cost)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'production_id -> productions.id',
                    'detail_production_category_id -> detail_production_categories.id',
                    'package_type_id -> package_types.id',
                    'warehouse_id -> warehouses.id',
                    'truck_id -> trucks.id',
                ],
                'morph_to' => ['stockable (stockable_type, stockable_id)'],
            ],
            'quality_controls' => [
                'description' => 'Freshness & organoleptic quality inspections on Production lots',
                'soft_deletes' => true,
                'belongs_to' => [
                    'production_id -> productions.id',
                    'created_by -> users.id',
                    'approved_by -> users.id',
                ],
                'has_many' => ['quality_control_items (quality_control_items.quality_control_id)'],
            ],
            'shippings' => [
                'description' => 'Fish sales & client shipments (PCGM 711/712)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'shipping_category_id -> shipping_categories.id',
                    'client_id -> clients.id',
                    'fishery_id -> fisheries.id',
                    'ship_id -> ships.id',
                    'origin_id -> origins.id',
                    'invoice_id -> client_invoices.id',
                ],
                'has_many' => ['detail_shippings (detail_shippings.shipping_id)'],
                'belongs_to_many' => ['trucks via shipping_truck (shipping_id, truck_id)'],
            ],
            'detail_shippings' => [
                'description' => 'Line items inside a Shipping / Sale',
                'soft_deletes' => true,
                'belongs_to' => [
                    'shipping_id -> shippings.id',
                    'detail_shipping_category_id -> detail_shipping_categories.id',
                    'package_type_id -> package_types.id',
                    'warehouse_id -> warehouses.id',
                    'truck_id -> trucks.id',
                ],
                'morph_to' => ['stockable (stockable_type, stockable_id)'],
            ],
            'supplier_invoices' => [
                'description' => 'Supplier invoices (PCGM 4411)',
                'soft_deletes' => true,
                'belongs_to' => ['supplier_id -> suppliers.id'],
                'has_many' => [
                    'charges (charges.invoice_id)',
                    'productions (productions.supplier_invoice_id)',
                    'supplier_payments (supplier_payments.supplier_invoice_id)',
                ],
            ],
            'supplier_payments' => [
                'description' => 'Supplier settlements & payments (PCGM 5141/5161)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'supplier_invoice_id -> supplier_invoices.id',
                    'supplier_id -> suppliers.id',
                ],
            ],
            'client_invoices' => [
                'description' => 'Client invoices local & export (PCGM 3421 / 712)',
                'soft_deletes' => true,
                'belongs_to' => ['client_id -> clients.id'],
                'has_many' => [
                    'shippings (shippings.invoice_id)',
                    'productions (productions.client_invoice_id)',
                    'client_payments (client_payments.client_invoice_id)',
                ],
            ],
            'client_payments' => [
                'description' => 'Client settlements & collections (PCGM 5141/5161)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'client_invoice_id -> client_invoices.id',
                    'client_id -> clients.id',
                ],
            ],
            'warehouses' => [
                'description' => 'Cold storage chambers & warehouses',
                'soft_deletes' => true,
                'belongs_to' => ['warehouse_category_id -> warehouse_categories.id'],
                'has_many' => [
                    'warehouse_balances (warehouse_id)',
                    'sejour_rates (warehouse_id)',
                    'storage_invoices (warehouse_id)',
                    'fish_type_waps (warehouse_id)',
                    'package_type_stocks (warehouse_id)',
                ],
            ],
            'warehouse_balances' => [
                'description' => 'Lot-level remaining stock balances in warehouses',
                'soft_deletes' => true,
                'belongs_to' => [
                    'warehouse_id -> warehouses.id',
                    'package_type_id -> package_types.id',
                ],
                'has_many' => ['warehouse_balance_operations (warehouse_balance_id)'],
                'morph_to' => ['stockable (stockable_type, stockable_id)', 'source (source_type, source_id)'],
            ],
            'warehouse_balance_operations' => [
                'description' => 'Stock-out / consumption operations deducting from warehouse_balances',
                'soft_deletes' => true,
                'belongs_to' => ['warehouse_balance_id -> warehouse_balances.id'],
                'morph_to' => ['source (source_type, source_id)'],
            ],
            'warehouse_transfers' => [
                'description' => 'Inter-warehouse stock transfers',
                'soft_deletes' => true,
                'has_many' => ['detail_warehouse_transfers (warehouse_transfer_id)'],
                'belongs_to_many' => ['trucks via warehouse_transfer_truck (warehouse_transfer_id, truck_id)'],
            ],
            'detail_warehouse_transfers' => [
                'description' => 'Transfer lines moving stock between source_warehouse_id and destination_warehouse_id',
                'soft_deletes' => true,
                'belongs_to' => [
                    'warehouse_transfer_id -> warehouse_transfers.id',
                    'warehouse_transfer_category_id -> warehouse_transfer_categories.id',
                    'source_warehouse_id -> warehouses.id',
                    'destination_warehouse_id -> warehouses.id',
                    'package_type_id -> package_types.id',
                    'truck_id -> trucks.id',
                ],
            ],
            'inventories' => [
                'description' => 'Physical inventory count headers',
                'soft_deletes' => true,
                'has_many' => ['detail_inventories (inventory_id)'],
            ],
            'detail_inventories' => [
                'description' => 'Physical inventory count lines',
                'soft_deletes' => true,
                'belongs_to' => [
                    'inventory_id -> inventories.id',
                    'detail_inventory_category_id -> detail_inventory_categories.id',
                    'warehouse_id -> warehouses.id',
                    'package_type_id -> package_types.id',
                ],
            ],
            'workforces' => [
                'description' => 'Factory workers (NOTE: worker name column is full_name, not name)',
                'soft_deletes' => true,
                'has_many' => [
                    'fortnight_activities (workforce_id)',
                    'workforce_movements (workforce_id)',
                    'workforce_fortnight_payments (workforce_id)',
                ],
                'belongs_to_many' => ['teams via team_workforce (team_id, workforce_id)'],
            ],
            'corporals' => [
                'description' => 'Team leaders / caporaux (name column is full_name)',
                'soft_deletes' => true,
                'has_many' => ['teams (corporal_id)', 'fortnight_activities (corporal_id)'],
                'belongs_to_many' => ['sections via section_corporals (section_id, corporal_id)'],
            ],
            'sections' => [
                'description' => 'Factory workshops / sections',
                'soft_deletes' => true,
                'has_many' => ['fortnight_activities (section_id)'],
                'belongs_to_many' => ['corporals via section_corporals (section_id, corporal_id)'],
            ],
            'teams' => [
                'description' => 'Workforce teams led by a corporal',
                'soft_deletes' => true,
                'belongs_to' => ['corporal_id -> corporals.id'],
                'belongs_to_many' => ['workforces via team_workforce (team_id, workforce_id)'],
            ],
            'fortnight_activities' => [
                'description' => 'Daily worker attendance & wages per quinzaine (Q1 = days 1-15, Q2 = days 16-end; NO table named fortnights)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'workforce_id -> workforces.id',
                    'section_id -> sections.id',
                    'corporal_id -> corporals.id',
                ],
            ],
            'workforce_movements' => [
                'description' => 'Worker absences, departures & return movements',
                'soft_deletes' => true,
                'belongs_to' => ['workforce_id -> workforces.id', 'created_by -> users.id'],
            ],
            'static_charges' => [
                'description' => 'Recurring / fixed overhead charges (rent, electricity, insurance)',
                'soft_deletes' => true,
                'belongs_to' => ['created_by -> users.id'],
            ],
            'sejour_rates' => [
                'description' => 'Cold-storage daily rate per KG and handling service fee per warehouse',
                'soft_deletes' => true,
                'belongs_to' => ['warehouse_id -> warehouses.id'],
            ],
            'storage_invoices' => [
                'description' => 'Cold-storage occupancy billing headers',
                'soft_deletes' => true,
                'belongs_to' => [
                    'warehouse_id -> warehouses.id',
                    'supplier_id -> suppliers.id',
                    'generated_by -> users.id',
                ],
                'has_many' => ['storage_invoice_lines (storage_invoice_id)'],
            ],
            'order_transfers' => [
                'description' => 'Bank wire transfer orders (Ordres de virement)',
                'soft_deletes' => true,
                'belongs_to' => ['created_by -> users.id'],
                'has_many' => ['order_transfer_beneficiaries (order_transfer_id)'],
            ],
            'fish_types' => [
                'description' => 'Fish species taxonomy (name_fr, name_en, name_es, type: fresh|frozen)',
                'soft_deletes' => true,
                'belongs_to' => [
                    'fish_family_id -> fish_families.id',
                    'fish_process_type_id -> fish_process_types.id',
                ],
                'has_many' => ['fish_type_waps (fish_type_id)'],
            ],
            'fish_type_waps' => [
                'description' => 'Weighted Average Price (PMP/WAP) rules per fish_type_id, warehouse_id, date window',
                'soft_deletes' => true,
                'belongs_to' => ['fish_type_id -> fish_types.id', 'warehouse_id -> warehouses.id'],
            ],
            'package_types' => [
                'description' => 'Packaging & carton types',
                'soft_deletes' => true,
                'has_many' => [
                    'package_secondary_configs (package_type_id)',
                    'package_type_components (package_type_id)',
                    'package_type_stocks (package_type_id)',
                ],
            ],
            'guano_types' => [
                'description' => 'Fishmeal / fish oil / guano by-product types',
                'soft_deletes' => true,
            ],
            'custom_charts' => [
                'description' => 'Dynamic analytics charts & series configuration',
                'soft_deletes' => true,
                'belongs_to' => ['created_by -> users.id'],
                'has_many' => ['custom_chart_series (custom_chart_id)'],
            ],
            'cost_configurations' => [
                'description' => 'Custom industrial cost & margin evaluation formulas',
                'soft_deletes' => true,
                'belongs_to' => ['created_by -> users.id'],
            ],
        ];
    }

    private const CORE_COMPACT_TABLES = [
        'charges', 'charge_categories', 'detail_charges', 'detail_charge_categories', 'static_charges',
        'productions', 'production_categories', 'detail_productions', 'detail_production_categories', 'quality_controls',
        'shippings', 'shipping_categories', 'detail_shippings', 'detail_shipping_categories',
        'supplier_invoices', 'supplier_payments', 'suppliers',
        'client_invoices', 'client_payments', 'clients',
        'warehouses', 'warehouse_balances', 'warehouse_balance_operations', 'warehouse_transfers', 'detail_warehouse_transfers',
        'inventories', 'detail_inventories', 'sejour_rates', 'storage_invoices', 'order_transfers',
        'workforces', 'corporals', 'sections', 'teams', 'fortnight_activities', 'workforce_fortnight_payments', 'workforce_movements',
        'fish_types', 'fish_families', 'fish_type_waps', 'package_types', 'guano_types',
        'trucks', 'ships', 'fisheries', 'origins', 'bank_names', 'custom_charts', 'cost_configurations',
    ];

    private const FOCUSED_ANCHOR_TABLES = [
        'charges', 'charge_categories', 'suppliers',
        'shippings', 'clients',
        'client_invoices', 'supplier_invoices', 'storage_invoices',
        'warehouses', 'warehouse_balances',
        'productions', 'workforces',
    ];

    private const SKIP_COMPACT_COLUMNS = [
        'created_at', 'updated_at', 'description', 'notes', 'logo_image', 'image',
        'website', 'postal_code', 'address', 'email', 'phone', 'name_es',
        'secondary_packaging_details', 'previous_team_ids', 'metadata', 'options',
        'print_counter', 'allow_invoice', 'productivity_color', 'scientific_name',
    ];

    /**
     * Build a structured LLM-ready database schema & relationships prompt from live inspection.
     * When $compact is true, keeps output lean (~9-12 KB) to fit 16k-context local LLMs cleanly.
     */
    public function getFormattedSchemaPrompt(bool $compact = true): string
    {
        $schema = $this->getSchemaMetadata();
        $tables = $schema['tables'] ?? [];
        $relationships = $schema['relationships'] ?? $this->getEloquentRelationshipsMap();

        $selectedTables = $compact ? self::CORE_COMPACT_TABLES : array_keys($tables);

        return $this->formatSelectedSchemaPrompt(
            $selectedTables,
            $tables,
            $relationships,
            $compact,
            '=== LIVE MYSQL 8 SCHEMA (main_project) ===',
            true
        );
    }

    /**
     * Return a focused, compact (~14-18 table) schema prompt tailored to the user question
     * so single and multi-SQL generation stay fast and well within small context budgets.
     */
    public function getFocusedSqlSchemaPrompt(string $question): string
    {
        $schema = $this->getSchemaMetadata();
        $tables = $schema['tables'] ?? [];
        $relationships = $schema['relationships'] ?? $this->getEloquentRelationshipsMap();

        $normalized = strtr(mb_strtolower($question, 'UTF-8'), [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o',
            'û' => 'u', 'ü' => 'u', 'ù' => 'u',
            'ç' => 'c',
        ]);

        $domainMap = [
            '/(charge|achat|purchase|fournisseur|supplier|marey|bateau|navire|ship\b|origine|origin|pecherie|fishery)/' => [
                'detail_charges', 'fish_types', 'static_charges', 'origins', 'fisheries', 'ships',
            ],
            '/(shipp|vente|sale|export|client|expedition|livraison|marge|margin|revenue|chiffre)/' => [
                'shipping_categories', 'detail_shippings', 'fish_types', 'client_payments',
            ],
            '/(prod|usine|factory|congel|frais|qualit|grade|rebut|yield|rendement|carton|emball|pack|guano|farine)/' => [
                'production_categories', 'detail_productions', 'quality_controls', 'fish_types', 'package_types', 'guano_types',
            ],
            '/(factur|invoic|paiement|payment|reglement|tresorerie|banque|bank|virement|espece|cash|69-21|age|impay|creance|dette|recouvr|plafond)/' => [
                'supplier_payments', 'client_payments', 'order_transfers', 'bank_names', 'static_charges',
            ],
            '/(stock|entrepot|chambre|frigo|warehouse|balance|transfert|transfer|inventaire|inventory|sejour|wap|pmp)/' => [
                'warehouse_balance_operations', 'sejour_rates', 'warehouse_transfers', 'inventories', 'fish_type_waps', 'fish_types',
            ],
            '/(ouvrier|employ|personnel|workforce|quinzaine|fortnight|salaire|paie|cnss|amo|caporal|corporal|section|team|equipe|absence)/' => [
                'fortnight_activities', 'workforce_fortnight_payments', 'workforce_movements', 'sections', 'corporals',
            ],
            '/(espece|species|poisson|fish|poulpe|sardine|calamar|prix|price|cout|cost)/' => [
                'fish_types', 'fish_families', 'fish_type_waps', 'package_types',
            ],
        ];

        $matchedLists = [];
        foreach ($domainMap as $pattern => $candidates) {
            if (preg_match($pattern, $normalized)) {
                $matchedLists[] = $candidates;
            }
        }

        // Round-robin across matched domains so one keyword never crowds out payments/sales/stock/payroll tables
        $matchedExtras = [];
        $maxListLen = empty($matchedLists) ? 0 : max(array_map('count', $matchedLists));
        for ($round = 0; $round < $maxListLen; $round++) {
            foreach ($matchedLists as $list) {
                if (isset($list[$round])) {
                    $matchedExtras[] = $list[$round];
                }
            }
        }

        $fallbackDefaults = [
            'supplier_payments', 'client_payments', 'fish_types',
            'static_charges', 'fortnight_activities', 'warehouse_balance_operations',
        ];

        $ordered = array_values(array_unique(array_merge(
            self::FOCUSED_ANCHOR_TABLES,
            $matchedExtras,
            $fallbackDefaults
        )));

        $selectedTables = [];
        foreach ($ordered as $tbl) {
            if (isset($tables[$tbl]) && !in_array($tbl, self::BLOCKED_TABLES, true)) {
                $selectedTables[] = $tbl;
            }
            if (count($selectedTables) >= 16) {
                break;
            }
        }

        // Preserve any explicit anchor even if schema inspection is partial, when available in $tables
        if (empty($selectedTables)) {
            $selectedTables = array_slice(self::FOCUSED_ANCHOR_TABLES, 0, 14);
        }

        return $this->formatSelectedSchemaPrompt(
            $selectedTables,
            $tables,
            $relationships,
            true,
            '=== FOCUSED MYSQL 8 SCHEMA (main_project) ===',
            true
        );
    }

    /**
     * Format a selected list of database tables and relationships into an LLM-ready schema block.
     */
    private function formatSelectedSchemaPrompt(
        array $selectedTables,
        array $tables,
        array $relationships,
        bool $compact,
        string $header,
        bool $includeFkSummary
    ): string {
        $lines = [];
        $lines[] = $header;
        $lines[] = 'Dialect: MySQL 8.0 (ONLY_FULL_GROUP_BY enabled).';
        $lines[] = 'Rules: (1) Include all non-aggregated SELECT/ORDER BY cols in GROUP BY or wrap with ANY_VALUE()/MAX(). (2) Add WHERE deleted_at IS NULL on [SD] tables. (3) Aggregate payments in subqueries before joining invoices (prevent Cartesian multiplication). (4) stockable_type = \'App\\\\Models\\\\FishType\' | \'App\\\\Models\\\\GuanoType\' | \'App\\\\Models\\\\PackageType\'.';
        $lines[] = '';
        $lines[] = '--- TABLES & COLUMNS ([SD]=SoftDeletes, *=PK, ^=FK/Index) ---';

        $selectedLookup = array_flip($selectedTables);
        $renderedTables = [];

        foreach ($selectedTables as $tableName) {
            if (!isset($tables[$tableName]) || in_array($tableName, self::BLOCKED_TABLES, true)) {
                continue;
            }
            $meta = $tables[$tableName];
            $colSummary = [];
            foreach ($meta['columns'] as $colName => $colInfo) {
                if (in_array($colName, self::SENSITIVE_COLUMNS, true)) {
                    continue;
                }
                if ($compact && (in_array($colName, self::SKIP_COMPACT_COLUMNS, true) || str_starts_with($colName, 'enable_') || str_starts_with($colName, 'allow_'))) {
                    continue;
                }
                $type = $colInfo['data_type'] ?? 'varchar';
                $enumValues = $colInfo['enum_values'] ?? null;
                if (!empty($enumValues) && is_array($enumValues)) {
                    $shortType = "enum('" . implode("','", $enumValues) . "')";
                } else {
                    $shortType = match ($type) {
                        'bigint', 'int', 'smallint', 'tinyint' => 'int',
                        'decimal', 'double', 'float' => 'dec',
                        'varchar', 'text', 'longtext', 'enum' => 'str',
                        'timestamp', 'datetime' => 'dt',
                        default => $type,
                    };
                }
                $tag = !empty($colInfo['is_primary']) ? '*' : (!empty($colInfo['key']) && $colInfo['key'] === 'MUL' ? '^' : '');
                if ($compact && !empty($enumValues)) {
                    $colSummary[] = "{$colName}:{$shortType}{$tag}";
                } else {
                    $colSummary[] = $compact ? "{$colName}{$tag}" : "{$colName}:{$shortType}{$tag}";
                }
            }

            $softFlag = isset($meta['columns']['deleted_at']) ? '[SD]' : '';
            $lines[] = "- {$tableName}{$softFlag}: " . implode(', ', $colSummary);
            $renderedTables[] = $tableName;
        }

        if ($includeFkSummary) {
            $lines[] = '';
            $lines[] = '--- KEY ELOQUENT RELATIONSHIPS & GOTCHAS ---';
            foreach ($renderedTables as $table) {
                if (!isset($relationships[$table]) || !isset($selectedLookup[$table])) {
                    continue;
                }
                $rel = $relationships[$table];
                $parts = [$rel['description'] ?? ''];
                if (!empty($rel['belongs_to'])) {
                    $parts[] = 'FKs: ' . implode(', ', $rel['belongs_to']);
                }
                if (!empty($rel['morph_to'])) {
                    $parts[] = implode(', ', $rel['morph_to']);
                }
                $lines[] = "* {$table}: " . implode(' | ', array_filter($parts));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Return all non-blocked writeable table names so CRUD intent classification
     * can still recognize target tables even when a user lacks CRUD permissions.
     *
     * @return array<int, string>
     */
    public function allWriteableTablesForClassification(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(self::TABLE_REGISTRY),
            self::SUPER_ADMIN_ONLY_TABLES
        )));
    }

    /**
     * Return a focused schema subset with exact enum(...) values, required markers,
     * column comments, unique indexes, and real active FK ID samples for CRUD generation.
     */
    public function getSchemaForTables(array $tableNames, bool $includeValidFkSamples = true): string
    {
        $schema = $this->getSchemaMetadata();
        $tables = $schema['tables'] ?? [];
        $relationships = $schema['relationships'] ?? $this->getEloquentRelationshipsMap();
        $lines = ['=== FOCUSED SCHEMA (exact enum values, *=required on insert) ==='];
        $renderedTables = [];

        foreach ($tableNames as $t) {
            if (!isset($tables[$t]) || in_array($t, self::BLOCKED_TABLES, true)) {
                continue;
            }
            $renderedTables[] = $t;
            $cols = [];
            foreach ($tables[$t]['columns'] as $colName => $colInfo) {
                if (in_array($colName, self::SENSITIVE_COLUMNS, true)) {
                    continue;
                }
                $enumValues = $colInfo['enum_values'] ?? null;
                if (!empty($enumValues) && is_array($enumValues)) {
                    $typeLabel = "enum('" . implode("','", $enumValues) . "')";
                } else {
                    $typeLabel = (string) ($colInfo['column_type'] ?: ($colInfo['data_type'] ?? 'varchar'));
                }
                $isReq = ($colInfo['nullable'] === false)
                    && ($colInfo['default'] === null)
                    && empty($colInfo['auto_increment'])
                    && empty($colInfo['is_primary'])
                    && !in_array($colName, ['created_at', 'updated_at', 'deleted_at'], true);
                $reqMark = $isReq ? '*' : '';

                $comment = trim(preg_replace('/\s+/', ' ', (string) ($colInfo['comment'] ?? '')));
                $commentHint = ($comment !== '' && (!empty($enumValues) || str_contains(strtolower($comment), 'q1')))
                    ? ' [' . mb_substr($comment, 0, 100, 'UTF-8') . ']'
                    : '';

                $cols[] = "{$colName}:{$typeLabel}{$reqMark}{$commentHint}";
            }

            $softFlag = isset($tables[$t]['columns']['deleted_at']) ? '[SD]' : '';
            $lines[] = "- {$t}{$softFlag}: " . implode(', ', $cols);

            $fkDescriptions = $relationships[$t]['belongs_to'] ?? [];
            if (empty($fkDescriptions) && !empty($tables[$t]['foreign_keys'])) {
                $fkDescriptions = array_map(
                    fn ($fk) => "{$fk['column']} -> {$fk['referenced_table']}.{$fk['referenced_column']}",
                    $tables[$t]['foreign_keys']
                );
            }
            if (!empty($fkDescriptions)) {
                $lines[] = '  FKs: ' . implode(', ', $fkDescriptions);
            }

            if (!empty($tables[$t]['unique_indexes'])) {
                $uniqParts = [];
                foreach ($tables[$t]['unique_indexes'] as $idxCols) {
                    $uniqParts[] = '(' . implode(',', $idxCols) . ')';
                }
                $lines[] = '  Unique: ' . implode(', ', $uniqParts);
            }

            if ($t === 'fortnight_activities') {
                $lines[] = "  Rules: fortnight_period MUST be 'Q1' (day 1-15) or 'Q2' (day 16-end); set workforce_id + section_id and/or corporal_id.";
            }
        }

        if ($includeValidFkSamples && !empty($renderedTables)) {
            $fkSampleLines = $this->getValidFkSamplesForTables($renderedTables, $tables);
            if (!empty($fkSampleLines)) {
                $lines[] = '--- Valid FK IDs (use ONLY existing active IDs, never invent missing IDs) ---';
                foreach ($fkSampleLines as $sampleLine) {
                    $lines[] = $sampleLine;
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Explicit alias returning enriched schema + valid FK lookup samples for AI CRUD proposals.
     */
    public function getCrudSchemaContext(array $tableNames): string
    {
        return $this->getSchemaForTables($tableNames, true);
    }

    /**
     * Sample active parent IDs and display labels for foreign-key columns present on $tableNames.
     *
     * @return array<int, string>
     */
    private function getValidFkSamplesForTables(array $tableNames, array $schemaTables): array
    {
        $targetTables = [];
        foreach ($tableNames as $t) {
            if (!isset($schemaTables[$t]['columns'])) {
                continue;
            }
            foreach ($schemaTables[$t]['foreign_keys'] ?? [] as $fk) {
                $ref = (string) ($fk['referenced_table'] ?? '');
                if ($ref !== '' && !in_array($ref, self::BLOCKED_TABLES, true) && !in_array($ref, self::SUPER_ADMIN_ONLY_TABLES, true)) {
                    $targetTables[$ref] = true;
                }
            }
            foreach (array_keys($schemaTables[$t]['columns']) as $colName) {
                if (isset(self::LOGICAL_FOREIGN_KEYS[$colName])) {
                    $ref = self::LOGICAL_FOREIGN_KEYS[$colName]['table'];
                    if (!in_array($ref, self::BLOCKED_TABLES, true) && !in_array($ref, self::SUPER_ADMIN_ONLY_TABLES, true)) {
                        $targetTables[$ref] = true;
                    }
                }
            }
        }

        $sampleLines = [];
        foreach (array_slice(array_keys($targetTables), 0, 12) as $refTable) {
            if (!isset($schemaTables[$refTable]['columns'])) {
                continue;
            }
            $cols = $schemaTables[$refTable]['columns'];
            if (!isset($cols['id'])) {
                continue;
            }
            $labelCol = null;
            foreach (['full_name', 'name', 'name_fr', 'name_en', 'invoice_number', 'transfer_number', 'registration_plate'] as $candidate) {
                if (isset($cols[$candidate])) {
                    $labelCol = $candidate;
                    break;
                }
            }

            try {
                $q = DB::table($refTable);
                if (isset($cols['deleted_at'])) {
                    $q->whereNull('deleted_at');
                }
                $totalActive = (clone $q)->count();
                if ($totalActive === 0) {
                    $sampleLines[] = "- {$refTable}: (0 active rows)";
                    continue;
                }
                $minId = (clone $q)->min('id');
                $maxId = (clone $q)->max('id');
                $selectCols = $labelCol ? ['id', $labelCol] : ['id'];
                $rows = $q->select($selectCols)->orderBy('id', 'asc')->limit(12)->get();

                $items = [];
                foreach ($rows as $r) {
                    $arr = (array) $r;
                    $lbl = $labelCol && !empty($arr[$labelCol]) ? ':' . mb_substr((string) $arr[$labelCol], 0, 24, 'UTF-8') : '';
                    $items[] = $arr['id'] . $lbl;
                }
                $sampleLines[] = "- {$refTable} (active={$totalActive}, id {$minId}..{$maxId}): [" . implode(', ', $items) . ']';
            } catch (Throwable) {
                // Skip lookup failure cleanly
            }
        }

        return $sampleLines;
    }

    /**
     * Clean markdown code fences, comments, smart quotes, and trailing semicolons from SQL.
     */
    public function sanitizeSql(string $rawSql): string
    {
        $sql = trim($rawSql);

        if (preg_match('/```(?:sql|mysql)?\s*([\s\S]*?)\s*```/i', $sql, $matches)) {
            $sql = trim($matches[1]);
        }

        // Normalize smart quotes and non-breaking spaces
        $sql = str_replace(
            ["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{00A0}"],
            ["'", "'", '"', '"', ' '],
            $sql
        );

        // Strip SQL comments safely outside string literals and normalize polymorphic single backslashes
        $sql = $this->stripCommentsAndNormalizeLiterals($sql);
        $sql = rtrim(trim($sql), ';');

        return trim($sql);
    }

    /**
     * Validate that an SQL query is strictly a single, read-only SELECT or CTE (WITH ... SELECT) query.
     *
     * @return array{valid: bool, sql: string, error: ?string}
     */
    public function validateSelectQuery(string $rawSql): array
    {
        $sql = $this->sanitizeSql($rawSql);

        if ($sql === '') {
            return ['valid' => false, 'sql' => '', 'error' => 'SQL query is empty.'];
        }

        // Remove string literals so keyword/semicolon checks cannot false-positive on literal values
        $stripped = $this->maskStringLiterals($sql);

        if (str_contains($stripped, ';')) {
            return ['valid' => false, 'sql' => $sql, 'error' => 'Multiple SQL statements are forbidden.'];
        }

        if (!preg_match('/^\s*(?:\(\s*)*(?:SELECT|WITH)\b/i', $stripped)) {
            return ['valid' => false, 'sql' => $sql, 'error' => 'Only read-only SELECT or WITH (CTE) queries are allowed.'];
        }

        $forbiddenPattern = '/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|REPLACE|RENAME|GRANT|REVOKE|LOCK|UNLOCK|CALL|EXECUTE|EXEC|PREPARE|DEALLOCATE|HANDLER|LOAD_FILE|INTO\s+OUTFILE|INTO\s+DUMPFILE|SLEEP|BENCHMARK|GET_LOCK|SET|SHOW|USE|PRAGMA|ATTACH|DETACH|VACUUM)\b/i';
        if (preg_match($forbiddenPattern, $stripped, $m)) {
            return ['valid' => false, 'sql' => $sql, 'error' => "Forbidden SQL keyword detected: {$m[1]}."];
        }

        $blockedTablesPattern = '/\b(personal_access_tokens|password_resets|password_reset_tokens|sessions|push_subscriptions|failed_jobs|jobs|job_batches)\b/i';
        if (preg_match($blockedTablesPattern, $stripped, $m)) {
            return ['valid' => false, 'sql' => $sql, 'error' => "Access to restricted table '{$m[1]}' is forbidden."];
        }

        if (preg_match('/\busers\b/i', $stripped) && preg_match('/\b(password|remember_token)\b/i', $stripped)) {
            return ['valid' => false, 'sql' => $sql, 'error' => 'Selecting credential columns from users is forbidden.'];
        }

        return ['valid' => true, 'sql' => $sql, 'error' => null];
    }

    public function isSafeSelectQuery(string $rawSql): bool
    {
        return $this->validateSelectQuery($rawSql)['valid'];
    }

    /**
     * Ensure non-bounded SELECT queries carry a protective LIMIT clause without corrupting
     * parenthesized sub-SELECTs, CTEs, or UNION branches that already terminate with LIMIT.
     */
    public function enforceRowLimit(string $sql, int $maxRows = self::DEFAULT_MAX_SELECT_ROWS): string
    {
        $maxRows = max(1, min($maxRows, 1000));
        $trimmed = trim($sql);
        $masked = $this->maskStringLiterals($trimmed);

        // If query already ends with LIMIT N (optionally followed by OFFSET/comma and closing parens e.g. "(SELECT ... LIMIT 10)"), keep as-is
        if (preg_match('/\bLIMIT\s+\d+(?:\s*,\s*\d+|\s+OFFSET\s+\d+)?(?:\s*\))*\s*$/i', $masked)) {
            return $sql;
        }

        // Single-row ungrouped aggregates don't need LIMIT (only when not a UNION query)
        $hasGroupBy = (bool) preg_match('/\bGROUP\s+BY\b/i', $masked);
        $hasUnion = (bool) preg_match('/\bUNION\b/i', $masked);
        $hasAggregateOnly = !$hasGroupBy && !$hasUnion && (bool) preg_match('/^\s*(?:\(\s*)*SELECT\s+(?:COALESCE\s*\(\s*)?(?:COUNT|SUM|AVG|MIN|MAX)\s*\(/i', $masked);
        if ($hasAggregateOnly) {
            return $sql;
        }

        // If the entire statement is wrapped in one redundant outer (...) pair without depth-0 UNION, unwrap before appending LIMIT
        if (!$hasUnion && $this->hasWholeStatementOuterParens($masked)) {
            $trimmed = trim(substr($trimmed, 1, -1));
        }

        return rtrim($trimmed) . " LIMIT {$maxRows}";
    }

    /**
     * Execute up to 4 independent read-only SELECT queries safely via executeSelectQuery()
     * for multi-angle / multi-chart dashboards without slow monolithic UNION ALL queries.
     *
     * @param array<int|string, array<string, mixed>> $queries
     * @return array{
     *   success: bool,
     *   datasets: array<string, array<string, mixed>>,
     *   combined_sql: string,
     *   total_rows: int,
     *   preview_rows: array<int, array<string, mixed>>,
     *   failed_queries: array<int, array<string, mixed>>,
     *   errors: array<int, string>,
     *   execution_ms: float
     * }
     */
    public function executeMultiSelectQueries(array $queries, int $maxRowsPerQuery = 60): array
    {
        $startedAt = microtime(true);
        $maxRowsPerQuery = max(1, min($maxRowsPerQuery, self::DEFAULT_MAX_SELECT_ROWS));
        $cappedQueries = array_slice(array_values($queries), 0, 4);

        $datasets = [];
        $combinedSuccessSql = [];
        $combinedAttemptedSql = [];
        $totalRows = 0;
        $previewRows = [];
        $failedQueries = [];
        $errors = [];

        foreach ($cappedQueries as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }

            $rawKey = trim((string) ($item['key'] ?? ''));
            $key = preg_replace('/[^a-zA-Z0-9_]+/', '_', strtolower($rawKey)) ?: ('dataset_' . ($idx + 1));
            $key = trim($key, '_') ?: ('dataset_' . ($idx + 1));
            if (isset($datasets[$key])) {
                $key .= '_' . ($idx + 1);
            }

            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                $title = ucwords(str_replace('_', ' ', $key));
            }

            $rawSql = trim((string) ($item['sql'] ?? ($item['query'] ?? '')));
            if ($rawSql === '') {
                $errorMsg = 'Empty SQL query.';
                $datasets[$key] = [
                    'key' => $key,
                    'title' => $title,
                    'sql' => '',
                    'row_count' => 0,
                    'columns' => [],
                    'execution_ms' => 0.0,
                    'rows' => [],
                    'error' => $errorMsg,
                    'success' => false,
                ];
                $failedQueries[] = [
                    'key' => $key,
                    'title' => $title,
                    'sql' => '',
                    'error' => $errorMsg,
                ];
                $errors[] = "[{$key}] {$errorMsg}";
                continue;
            }

            $exec = $this->executeSelectQuery($rawSql, $maxRowsPerQuery);
            $effectiveSql = $exec['sql'] !== '' ? $exec['sql'] : $rawSql;
            $datasets[$key] = [
                'key' => $key,
                'title' => $title,
                'sql' => $effectiveSql,
                'row_count' => (int) ($exec['row_count'] ?? 0),
                'columns' => $exec['columns'] ?? [],
                'execution_ms' => (float) ($exec['execution_ms'] ?? 0.0),
                'rows' => $exec['rows'] ?? [],
                'error' => $exec['error'] ?? null,
                'success' => (bool) ($exec['success'] ?? false),
            ];

            $commentedSql = "-- [{$key}] {$title}\n" . rtrim($effectiveSql, ';') . ';';
            $combinedAttemptedSql[] = $commentedSql;

            if ($exec['success']) {
                $combinedSuccessSql[] = $commentedSql;
                $totalRows += (int) $exec['row_count'];
                foreach (array_slice($exec['rows'], 0, 15) as $row) {
                    if (count($previewRows) < 60) {
                        $previewRows[] = $row;
                    }
                }
            } else {
                $err = (string) ($exec['error'] ?? 'SQL execution failed.');
                $failedQueries[] = [
                    'key' => $key,
                    'title' => $title,
                    'sql' => $effectiveSql,
                    'error' => $err,
                ];
                $errors[] = "[{$key}] {$err}";
            }
        }

        $sqlParts = !empty($combinedSuccessSql) ? $combinedSuccessSql : $combinedAttemptedSql;

        return [
            'success' => !empty($datasets) && count($failedQueries) < count($datasets),
            'datasets' => $datasets,
            'combined_sql' => implode("\n\n", $sqlParts),
            'total_rows' => $totalRows,
            'preview_rows' => $previewRows,
            'failed_queries' => $failedQueries,
            'errors' => $errors,
            'execution_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ];
    }

    private function hasWholeStatementOuterParens(string $masked): bool
    {
        $len = strlen($masked);
        if ($len < 2 || $masked[0] !== '(' || $masked[$len - 1] !== ')') {
            return false;
        }

        $depth = 0;
        for ($i = 0; $i < $len; $i++) {
            if ($masked[$i] === '(') {
                $depth++;
            } elseif ($masked[$i] === ')') {
                $depth--;
                if ($depth === 0 && $i < $len - 1) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    /**
     * Execute a read-only SELECT/WITH query safely with validation, limit guardrail, and timing.
     *
     * @return array{
     *   success: bool,
     *   sql: string,
     *   rows: array<int, array<string, mixed>>,
     *   row_count: int,
     *   columns: array<int, string>,
     *   execution_ms: float,
     *   error: ?string
     * }
     */
    public function executeSelectQuery(string $rawSql, int $maxRows = self::DEFAULT_MAX_SELECT_ROWS): array
    {
        $startedAt = microtime(true);
        $validation = $this->validateSelectQuery($rawSql);

        if (!$validation['valid']) {
            return [
                'success' => false,
                'sql' => $validation['sql'],
                'rows' => [],
                'row_count' => 0,
                'columns' => [],
                'execution_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => $validation['error'],
            ];
        }

        $safeSql = $this->enforceRowLimit($validation['sql'], $maxRows);

        try {
            $rawRows = DB::select($safeSql);
            $rows = array_map(function ($row) {
                $assoc = (array) $row;
                foreach (self::SENSITIVE_COLUMNS as $sensitive) {
                    unset($assoc[$sensitive]);
                }
                return $assoc;
            }, $rawRows);

            $columns = !empty($rows) ? array_keys($rows[0]) : [];

            return [
                'success' => true,
                'sql' => $safeSql,
                'rows' => $rows,
                'row_count' => count($rows),
                'columns' => $columns,
                'execution_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => null,
            ];
        } catch (Throwable $e) {
            Log::warning('[AiDatabaseService] SELECT execution failed', [
                'sql' => $safeSql,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'sql' => $safeSql,
                'rows' => [],
                'row_count' => 0,
                'columns' => [],
                'execution_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Return whitelisted table names a given user is permitted to mutate via AI CRUD.
     */
    public function getAllowedCrudTablesForUser(User $user): array
    {
        $allowed = [];
        foreach ($this->getAllKnownTableConfigs($user) as $table => $config) {
            foreach (['insert', 'update', 'delete'] as $op) {
                $check = $this->canUserExecuteCrud($user, $table, $op);
                if ($check['allowed']) {
                    $allowed[$table][] = $op;
                }
            }
        }
        return $allowed;
    }

    /**
     * Authorize a user for a CRUD operation on a specific table using strict Role RBAC + profile guards.
     *
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   reason_code: ?string,
     *   required_permission: ?string,
     *   role_name: ?string
     * }
     */
    public function canUserExecuteCrud(User $user, string $table, string $operation): array
    {
        $roleName = $user->role?->name ?? 'No Role';
        $op = strtolower(trim($operation));
        $resolved = $this->resolveTableName($table);
        if ($resolved !== '') {
            $table = $resolved;
        }

        if (!$user->is_active) {
            return [
                'allowed' => false,
                'reason' => 'User account is disabled.',
                'reason_code' => 'user_inactive',
                'required_permission' => null,
                'role_name' => $roleName,
            ];
        }

        if (in_array($table, self::BLOCKED_TABLES, true)) {
            return [
                'allowed' => false,
                'reason' => "Table '{$table}' is protected and cannot be modified by AI.",
                'reason_code' => 'table_blocked',
                'required_permission' => null,
                'role_name' => $roleName,
            ];
        }

        if (in_array($table, self::SUPER_ADMIN_ONLY_TABLES, true) && !$user->isSuperAdmin()) {
            $reqPerm = self::SUPER_ADMIN_REQUIRED_PERMISSIONS[$table] ?? 'super_admin';
            return [
                'allowed' => false,
                'reason' => "Permission denied: table '{$table}' requires Super Admin privileges ('{$reqPerm}').",
                'reason_code' => 'super_admin_required',
                'required_permission' => $reqPerm,
                'role_name' => $roleName,
            ];
        }

        $config = $this->resolveTableConfig($table, $user);
        if (!$config) {
            return [
                'allowed' => false,
                'reason' => "Table '{$table}' is not whitelisted for direct AI CRUD.",
                'reason_code' => 'table_not_whitelisted',
                'required_permission' => null,
                'role_name' => $roleName,
            ];
        }

        if ($user->isSuperAdmin()) {
            return [
                'allowed' => true,
                'reason' => null,
                'reason_code' => null,
                'required_permission' => null,
                'role_name' => $roleName,
            ];
        }

        // Strict Role RBAC check (/admin/users Role permissions authoritatively govern AI CRUD).
        // Legacy users.allowed_ai_crud has a stale 9-model SQL default and no /admin/users UI,
        // so it must never block or bypass permissions assigned to the user's Role.
        $permKey = $this->resolvePermissionKeyForTable($table, $config, $op);
        $hasPrimaryPermission = $user->role && (!$permKey || $user->hasPermission($permKey));
        $hasAlternativePermission = false;

        if (!$hasPrimaryPermission && $user->role && !empty($config['permission_alternatives_by_op'][$op])) {
            foreach ($config['permission_alternatives_by_op'][$op] as $altKey) {
                if ($user->hasPermission($altKey)) {
                    $hasAlternativePermission = true;
                    break;
                }
            }
        }

        if (!$hasPrimaryPermission && !$hasAlternativePermission) {
            return [
                'allowed' => false,
                'reason' => "Permission denied: role '{$roleName}' does not have '{$permKey}' permission to {$op} in '{$table}'.",
                'reason_code' => 'permission_denied',
                'required_permission' => $permKey,
                'role_name' => $roleName,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'reason_code' => null,
            'required_permission' => $permKey,
            'role_name' => $roleName,
        ];
    }

    private function resolvePermissionKeyForTable(string $table, array $config, string $operation): ?string
    {
        if (isset(self::SUPER_ADMIN_REQUIRED_PERMISSIONS[$table])) {
            return self::SUPER_ADMIN_REQUIRED_PERMISSIONS[$table];
        }

        if (!empty($config['permission_exact'])) {
            return $config['permission_exact'];
        }

        if (!empty($config['permission_module'])) {
            $rbacSuffix = match ($operation) {
                'insert' => 'create',
                'update' => 'edit',
                'delete' => 'delete',
                default => 'view',
            };
            return "{$config['permission_module']}.{$rbacSuffix}";
        }

        return null;
    }

    /**
     * Validate a proposed CRUD action thoroughly (RBAC, column types, enums, FK targets,
     * unique indexes, bulk limits, and table business rules) before displaying confirmation or executing it.
     *
     * @return array{
     *   valid: bool,
     *   error: ?string,
     *   reason_code?: ?string,
     *   permission_denied?: bool,
     *   required_permission?: ?string,
     *   role_name?: ?string,
     *   normalized: array
     * }
     */
    public function validateCrudProposal(User $user, array $action): array
    {
        $opRaw = strtolower(trim((string) ($action['action'] ?? $action['type'] ?? $action['operation'] ?? $action['intent'] ?? '')));
        $op = match ($opRaw) {
            'create', 'insert', 'add' => 'insert',
            'update', 'edit', 'modify' => 'update',
            'delete', 'remove', 'destroy' => 'delete',
            default => '',
        };

        if ($op === '') {
            return ['valid' => false, 'error' => 'Unsupported CRUD action type. Expected insert, update, or delete.', 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
        }

        $table = $this->resolveTableName((string) ($action['table'] ?? $action['target_table'] ?? $action['model'] ?? ''));
        if ($table === '' || !Schema::hasTable($table)) {
            return ['valid' => false, 'error' => "Target table '{$table}' does not exist.", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
        }

        $auth = $this->canUserExecuteCrud($user, $table, $op);
        if (!$auth['allowed']) {
            $fallbackCfg = $this->resolveTableConfig($table, $user)
                ?? self::TABLE_REGISTRY[$table]
                ?? ['model' => str_replace(' ', '', ucwords(str_replace('_', ' ', rtrim($table, 's'))))];

            return [
                'valid' => false,
                'error' => $auth['reason'],
                'reason_code' => $auth['reason_code'],
                'permission_denied' => true,
                'required_permission' => $auth['required_permission'],
                'role_name' => $auth['role_name'],
                'normalized' => [
                    'action' => $op,
                    'table' => $table,
                    'config' => $fallbackCfg,
                ],
            ];
        }

        $schema = $this->getSchemaMetadata();
        $schemaTables = $schema['tables'] ?? [];
        $columns = $schemaTables[$table]['columns'] ?? [];
        if (empty($columns)) {
            return ['valid' => false, 'error' => "Unable to inspect columns for table '{$table}'.", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
        }

        $config = $this->resolveTableConfig($table, $user);
        $fkCache = [];

        if ($op === 'insert') {
            $records = [];
            if (!empty($action['records']) && is_array($action['records'])) {
                $records = array_is_list($action['records']) ? $action['records'] : [$action['records']];
            } elseif (isset($action['data']) && is_array($action['data']) && !empty($action['data'])) {
                $records = array_is_list($action['data']) ? $action['data'] : [$action['data']];
            }

            if (empty($records)) {
                return ['valid' => false, 'error' => 'Insert action requires at least one record in records or data.', 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
            }

            $sanitizedRecords = [];
            $seenUniqueHashes = [];
            foreach ($records as $idx => $row) {
                if (!is_array($row)) {
                    return ['valid' => false, 'error' => "Record at index {$idx} must be an associative array.", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }
                $prepared = $this->prepareRowData($table, $columns, $config, $row, $user, true, $schemaTables);
                if (!$prepared['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx}: {$prepared['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $fkCheck = $this->validateForeignKeysForRow($table, $prepared['data'], $schemaTables, $fkCache);
                if (!$fkCheck['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx}: {$fkCheck['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $uniqCheck = $this->validateUniqueConstraints($table, $prepared['data'], $schemaTables, null, $seenUniqueHashes);
                if (!$uniqCheck['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx}: {$uniqCheck['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $bizCheck = $this->validateTableBusinessRules($table, 'insert', $prepared['data'], [], $schemaTables);
                if (!$bizCheck['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx}: {$bizCheck['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $sanitizedRecords[] = $prepared['data'];
            }

            return [
                'valid' => true,
                'error' => null,
                'reason_code' => null,
                'permission_denied' => false,
                'required_permission' => $auth['required_permission'],
                'role_name' => $auth['role_name'],
                'normalized' => [
                    'action' => 'insert',
                    'table' => $table,
                    'config' => $config,
                    'columns' => $columns,
                    'records' => $sanitizedRecords,
                    'affected_count' => count($sanitizedRecords),
                    'where' => [],
                ],
            ];
        }

        // Per-record bulk UPDATE: records: [{id: 1, ...}, {id: 2, ...}]
        if ($op === 'update' && !empty($action['records']) && is_array($action['records']) && empty($action['data']) && empty($action['values'])) {
            if (!isset($columns['id'])) {
                return ['valid' => false, 'error' => "Per-record bulk update requires an 'id' column on '{$table}'.", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
            }

            $rawRecords = array_is_list($action['records']) ? $action['records'] : [$action['records']];
            $updates = [];
            $previewRecords = [];
            $seenUniqueHashes = [];
            $allUpdateIds = [];

            foreach ($rawRecords as $idx => $row) {
                if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int) $row['id'] <= 0) {
                    return ['valid' => false, 'error' => "Record #{$idx}: per-record update requires a positive numeric 'id'.", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $recId = (int) $row['id'];
                $fields = $row;
                unset($fields['id'], $fields['created_at'], $fields['updated_at'], $fields['deleted_at']);
                if (empty($fields)) {
                    return ['valid' => false, 'error' => "Record #{$idx} (id={$recId}): no updatable columns provided.", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $prepared = $this->prepareRowData($table, $columns, $config, $fields, $user, false, $schemaTables);
                if (!$prepared['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx} (id={$recId}): {$prepared['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $fkCheck = $this->validateForeignKeysForRow($table, $prepared['data'], $schemaTables, $fkCache);
                if (!$fkCheck['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx} (id={$recId}): {$fkCheck['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $recWhere = ['id' => $recId];
                $uniqCheck = $this->validateUniqueConstraints($table, $prepared['data'], $schemaTables, $recWhere, $seenUniqueHashes);
                if (!$uniqCheck['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx} (id={$recId}): {$uniqCheck['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $bizCheck = $this->validateTableBusinessRules($table, 'update', $prepared['data'], $recWhere, $schemaTables);
                if (!$bizCheck['valid']) {
                    return ['valid' => false, 'error' => "Record #{$idx} (id={$recId}): {$bizCheck['error']}", 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
                }

                $updates[] = ['id' => $recId, 'data' => $prepared['data']];
                if (count($previewRecords) < self::SAMPLE_RECORDS_LIMIT) {
                    $previewRecords[] = array_merge(['id' => $recId], $prepared['data']);
                }
                if (count($allUpdateIds) < self::SAMPLE_IDS_LIMIT) {
                    $allUpdateIds[] = $recId;
                }
            }

            return [
                'valid' => true,
                'error' => null,
                'reason_code' => null,
                'permission_denied' => false,
                'required_permission' => $auth['required_permission'],
                'role_name' => $auth['role_name'],
                'normalized' => [
                    'action' => 'update',
                    'mode' => 'per_record',
                    'table' => $table,
                    'config' => $config,
                    'columns' => $columns,
                    'data' => [],
                    'updates' => $updates,
                    'records' => $previewRecords,
                    'affected_count' => count($updates),
                    'where' => ['id' => array_values(array_unique($allUpdateIds))],
                    'force' => (bool) ($action['force'] ?? false),
                ],
            ];
        }

        // Uniform UPDATE or DELETE require strict validated WHERE conditions or id/ids (or explicit all:true opt-in)
        $parsedWhere = $this->parseWhereConditions($action, $columns, $op);
        if (!$parsedWhere['valid']) {
            return ['valid' => false, 'error' => $parsedWhere['error'], 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
        }
        $where = $parsedWhere['where'];
        if (empty($where)) {
            return ['valid' => false, 'error' => ucfirst($op) . ' requires an explicit non-empty where clause or id/ids filter.', 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
        }

        $hasSoft = isset($columns['deleted_at']);
        $matchCount = $this->buildWhereQuery($table, $where, $hasSoft)->count();

        $updateData = [];
        if ($op === 'update') {
            $rawData = $action['data'] ?? ($action['values'] ?? []);
            if (!is_array($rawData) || empty($rawData)) {
                return ['valid' => false, 'error' => 'Update action requires non-empty data fields.', 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
            }
            $prepared = $this->prepareRowData($table, $columns, $config, $rawData, $user, false, $schemaTables);
            if (!$prepared['valid']) {
                return ['valid' => false, 'error' => $prepared['error'], 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
            }
            $updateData = $prepared['data'];

            $fkCheck = $this->validateForeignKeysForRow($table, $updateData, $schemaTables, $fkCache);
            if (!$fkCheck['valid']) {
                return ['valid' => false, 'error' => $fkCheck['error'], 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
            }

            $dummyUniqueHashes = [];
            $uniqCheck = $this->validateUniqueConstraints($table, $updateData, $schemaTables, $where, $dummyUniqueHashes);
            if (!$uniqCheck['valid']) {
                return ['valid' => false, 'error' => $uniqCheck['error'], 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
            }
        }

        $bizCheck = $this->validateTableBusinessRules($table, $op, $updateData, $where, $schemaTables);
        if (!$bizCheck['valid']) {
            return ['valid' => false, 'error' => $bizCheck['error'], 'reason_code' => 'validation_error', 'permission_denied' => false, 'normalized' => []];
        }

        return [
            'valid' => true,
            'error' => null,
            'reason_code' => null,
            'permission_denied' => false,
            'required_permission' => $auth['required_permission'],
            'role_name' => $auth['role_name'],
            'normalized' => [
                'action' => $op,
                'mode' => 'uniform',
                'table' => $table,
                'config' => $config,
                'columns' => $columns,
                'data' => $updateData,
                'where' => $where,
                'affected_count' => $matchCount,
                'force' => (bool) ($action['force'] ?? false),
            ],
        ];
    }

    /**
     * Execute direct insert/update/delete inside a DB transaction (scalable to unlimited rows),
     * dispatch ModelChanged + AuditLog + Notification + Cache invalidation, and return a Rule 5 Summary Snackbar payload.
     *
     * @return array{
     *   success: bool,
     *   action: string,
     *   broadcast_action?: string,
     *   table: string,
     *   model?: string,
     *   affected_count: int,
     *   record_id: ?int,
     *   record_ids?: array<int, int>,
     *   records?: array<int, array<string, mixed>>,
     *   summary_fields: array<string, mixed>,
     *   title: string,
     *   message: string,
     *   error?: string,
     *   reason_code?: ?string,
     *   permission_denied?: bool,
     *   required_permission?: ?string,
     *   role_name?: ?string
     * }
     */
    public function executeCrudAction(User $user, array $action): array
    {
        @set_time_limit(0);

        $validation = $this->validateCrudProposal($user, $action);
        if (!$validation['valid']) {
            $isDenied = (bool) ($validation['permission_denied'] ?? false);
            return [
                'success' => false,
                'action' => (string) ($validation['normalized']['action'] ?? $action['action'] ?? $action['type'] ?? $action['operation'] ?? $action['intent'] ?? 'unknown'),
                'table' => (string) ($validation['normalized']['table'] ?? $action['table'] ?? ''),
                'model' => $validation['normalized']['config']['model'] ?? null,
                'affected_count' => 0,
                'record_id' => null,
                'summary_fields' => [],
                'title' => $isDenied ? 'Permission Denied' : 'AI Action Rejected',
                'message' => $validation['error'] ?? 'Validation failed.',
                'error' => $validation['error'] ?? 'Validation failed.',
                'reason_code' => $validation['reason_code'] ?? 'validation_error',
                'permission_denied' => $isDenied,
                'required_permission' => $validation['required_permission'] ?? null,
                'role_name' => $validation['role_name'] ?? ($user->role?->name ?? 'No Role'),
            ];
        }

        $norm = $validation['normalized'];
        $op = $norm['action'];
        $table = $norm['table'];
        $config = $norm['config'];
        $columns = $norm['columns'];
        $modelName = $config['model'];
        $hasSoftDeletes = isset($columns['deleted_at']);
        $hasUpdatedAt = isset($columns['updated_at']);
        $hasIdCol = isset($columns['id']);

        try {
            $txResult = DB::transaction(function () use ($op, $table, $norm, $columns, $hasSoftDeletes, $hasUpdatedAt, $hasIdCol, $user) {
                $affectedCount = 0;
                $sampleIds = [];
                $auditIds = [];
                $oldRecordsById = [];
                $newRecordsById = [];
                $recalculatedCharges = [];
                $warehouseTouched = false;
                $precomputedTotals = null;
                $now = Carbon::now();

                if ($op === 'insert') {
                    $records = $norm['records'];
                    $affectedCount = count($records);
                    $precomputedTotals = $this->computeRowArrayTotals($records);

                    if ($affectedCount <= 100) {
                        foreach ($records as $idx => $row) {
                            $id = (int) DB::table($table)->insertGetId($row);
                            $auditIds[] = $id;
                            if (count($sampleIds) < self::SAMPLE_IDS_LIMIT) {
                                $sampleIds[] = $id;
                            }
                            if ($idx < self::SAMPLE_RECORDS_LIMIT) {
                                $fresh = (array) DB::table($table)->where('id', $id)->first();
                                $newRecordsById[$id] = $this->sanitizeRecordForBroadcast($fresh);
                            }
                        }
                    } else {
                        $preMaxId = $hasIdCol ? (int) (DB::table($table)->max('id') ?? 0) : 0;
                        foreach (array_chunk($records, self::BULK_CHUNK_SIZE) as $chunk) {
                            DB::table($table)->insert($chunk);
                        }
                        if ($hasIdCol) {
                            $sampleRows = DB::table($table)
                                ->where('id', '>', $preMaxId)
                                ->orderBy('id', 'asc')
                                ->limit(self::SAMPLE_IDS_LIMIT)
                                ->get();
                            foreach ($sampleRows as $idx => $sRow) {
                                $sArr = (array) $sRow;
                                $sid = (int) ($sArr['id'] ?? 0);
                                if ($sid > 0) {
                                    $sampleIds[] = $sid;
                                    if ($affectedCount <= self::AUDIT_CHUNK_THRESHOLD) {
                                        $auditIds[] = $sid;
                                    }
                                    if ($idx < self::SAMPLE_RECORDS_LIMIT) {
                                        $newRecordsById[$sid] = $this->sanitizeRecordForBroadcast($sArr);
                                    }
                                }
                            }
                            if ($affectedCount > self::AUDIT_INDIVIDUAL_THRESHOLD && $affectedCount <= self::AUDIT_CHUNK_THRESHOLD && count($auditIds) < $affectedCount) {
                                $auditIds = DB::table($table)
                                    ->where('id', '>', $preMaxId)
                                    ->orderBy('id', 'asc')
                                    ->limit($affectedCount)
                                    ->pluck('id')
                                    ->map(fn ($id) => (int) $id)
                                    ->all();
                            }
                        }
                    }

                    if ($table === 'detail_charges' && $affectedCount > 0) {
                        $touchedChargeIds = [];
                        foreach ($records as $r) {
                            if (!empty($r['charge_id'])) {
                                $touchedChargeIds[(int) $r['charge_id']] = true;
                            }
                        }
                        $recalculatedCharges = $this->recalculateParentCharges(array_keys($touchedChargeIds));
                    }

                    $broadcastAction = 'created';
                } elseif ($op === 'update') {
                    if (($norm['mode'] ?? 'uniform') === 'per_record') {
                        $updates = $norm['updates'] ?? [];
                        $touchedChargeIds = [];
                        $totalAmount = 0.0;
                        $totalWeight = 0.0;
                        $hasAmount = false;
                        $hasWeight = false;

                        foreach ($updates as $item) {
                            $recId = (int) $item['id'];
                            $recQuery = DB::table($table)->where('id', $recId);
                            if ($hasSoftDeletes) {
                                $recQuery->whereNull('deleted_at');
                            }
                            $existing = $recQuery->first();
                            if (!$existing) {
                                continue;
                            }
                            $rowArr = (array) $existing;
                            $affectedCount++;

                            if ($affectedCount <= self::AUDIT_CHUNK_THRESHOLD) {
                                $auditIds[] = $recId;
                            }
                            if (count($sampleIds) < self::SAMPLE_IDS_LIMIT) {
                                $sampleIds[] = $recId;
                            }
                            if (count($oldRecordsById) < self::SAMPLE_RECORDS_LIMIT) {
                                $oldRecordsById[$recId] = $this->sanitizeRecordForBroadcast($rowArr);
                            }

                            $payload = $item['data'];
                            if ($table === 'detail_charges') {
                                $payload = $this->applyDetailChargeCalculationsForUpdate($payload, $rowArr);
                                if (!empty($rowArr['charge_id'])) {
                                    $touchedChargeIds[(int) $rowArr['charge_id']] = true;
                                }
                                if (!empty($payload['charge_id'])) {
                                    $touchedChargeIds[(int) $payload['charge_id']] = true;
                                }
                            }
                            if ($hasUpdatedAt) {
                                $payload['updated_at'] = $now;
                            }
                            DB::table($table)->where('id', $recId)->update($payload);

                            $uArr = (array) DB::table($table)->where('id', $recId)->first();
                            $this->accumulateRowTotals($uArr, $totalAmount, $totalWeight, $hasAmount, $hasWeight);
                            if (count($newRecordsById) < self::SAMPLE_RECORDS_LIMIT) {
                                $newRecordsById[$recId] = $this->sanitizeRecordForBroadcast($uArr);
                            }
                        }

                        $precomputedTotals = $this->formatAccumulatedTotals($totalAmount, $totalWeight, $hasAmount, $hasWeight);
                        if ($table === 'detail_charges' && !empty($touchedChargeIds)) {
                            $recalculatedCharges = $this->recalculateParentCharges(array_keys($touchedChargeIds));
                        }
                    } else {
                        $baseQuery = $this->buildWhereQuery($table, $norm['where'], $hasSoftDeletes);
                        $affectedCount = (clone $baseQuery)->count();

                        if ($affectedCount > 0) {
                            $touchedChargeIds = [];
                            if ($table === 'detail_charges') {
                                $touchedChargeIds = (clone $baseQuery)
                                    ->whereNotNull('charge_id')
                                    ->distinct()
                                    ->pluck('charge_id')
                                    ->map(fn ($id) => (int) $id)
                                    ->all();
                                if (!empty($norm['data']['charge_id'])) {
                                    $touchedChargeIds[] = (int) $norm['data']['charge_id'];
                                    $touchedChargeIds = array_values(array_unique($touchedChargeIds));
                                }
                            }

                            $captureLimit = $affectedCount <= self::AUDIT_INDIVIDUAL_THRESHOLD
                                ? self::AUDIT_INDIVIDUAL_THRESHOLD
                                : self::SAMPLE_RECORDS_LIMIT;

                            $sampleRows = (clone $baseQuery)
                                ->when($hasIdCol, fn ($q) => $q->orderBy('id', 'asc'))
                                ->limit(self::SAMPLE_IDS_LIMIT)
                                ->get();
                            foreach ($sampleRows as $idx => $sRow) {
                                $sArr = (array) $sRow;
                                $sid = (int) ($sArr['id'] ?? 0);
                                if ($sid > 0) {
                                    $sampleIds[] = $sid;
                                }
                                $recKey = $sid > 0 ? $sid : $idx;
                                if (count($oldRecordsById) < $captureLimit) {
                                    $oldRecordsById[$recKey] = $this->sanitizeRecordForBroadcast($sArr);
                                }
                            }

                            if ($affectedCount <= self::AUDIT_CHUNK_THRESHOLD && $hasIdCol) {
                                if ($affectedCount <= self::SAMPLE_IDS_LIMIT) {
                                    $auditIds = $sampleIds;
                                } else {
                                    $auditIds = (clone $baseQuery)->orderBy('id', 'asc')->pluck('id')->map(fn ($id) => (int) $id)->all();
                                }
                            }

                            $payload = $norm['data'];
                            if ($hasUpdatedAt) {
                                $payload['updated_at'] = $now;
                            }

                            $needsDetailChargePerRowCalc = $table === 'detail_charges'
                                && !(array_key_exists('total_price', $payload) && $payload['total_price'] !== null && (float) $payload['total_price'] != 0.0)
                                && (array_key_exists('weight', $payload) || array_key_exists('unit_price', $payload) || array_key_exists('nbr_box', $payload));

                            if ($needsDetailChargePerRowCalc && $hasIdCol) {
                                (clone $baseQuery)->orderBy('id', 'asc')->chunkById(self::BULK_CHUNK_SIZE, function ($chunk) use ($table, $norm, $hasUpdatedAt, $now) {
                                    foreach ($chunk as $row) {
                                        $rowArr = (array) $row;
                                        $id = (int) ($rowArr['id'] ?? 0);
                                        if ($id <= 0) {
                                            continue;
                                        }
                                        $rowPayload = $this->applyDetailChargeCalculationsForUpdate($norm['data'], $rowArr);
                                        if ($hasUpdatedAt) {
                                            $rowPayload['updated_at'] = $now;
                                        }
                                        DB::table($table)->where('id', $id)->update($rowPayload);
                                    }
                                });
                            } else {
                                (clone $baseQuery)->update($payload);
                            }

                            $afterQuery = $this->buildWhereQuery($table, $norm['where'], $hasSoftDeletes);
                            $precomputedTotals = $this->computeSqlTotalsForQuery(clone $afterQuery, $columns);

                            if (!empty($sampleIds)) {
                                $updatedSampleRows = DB::table($table)
                                    ->whereIn('id', array_slice($sampleIds, 0, $captureLimit))
                                    ->orderBy('id', 'asc')
                                    ->get();
                                foreach ($updatedSampleRows as $uRow) {
                                    $uArr = (array) $uRow;
                                    $sid = (int) ($uArr['id'] ?? 0);
                                    if ($sid > 0) {
                                        $newRecordsById[$sid] = $this->sanitizeRecordForBroadcast($uArr);
                                    }
                                }
                            } else {
                                $updatedSampleRows = (clone $afterQuery)->limit($captureLimit)->get();
                                foreach ($updatedSampleRows as $idx => $uRow) {
                                    $newRecordsById[$idx] = $this->sanitizeRecordForBroadcast((array) $uRow);
                                }
                            }

                            if ($table === 'detail_charges' && !empty($touchedChargeIds)) {
                                $recalculatedCharges = $this->recalculateParentCharges($touchedChargeIds);
                            }
                        }
                    }
                    $broadcastAction = 'updated';
                } else { // delete
                    $baseQuery = $this->buildWhereQuery($table, $norm['where'], $hasSoftDeletes);
                    $affectedCount = (clone $baseQuery)->count();

                    if ($affectedCount > 0) {
                        if ($table === 'users' && $hasIdCol && (clone $baseQuery)->where('id', $user->id)->exists()) {
                            throw new \RuntimeException('You cannot delete your own user account.');
                        }

                        $precomputedTotals = $this->computeSqlTotalsForQuery(clone $baseQuery, $columns);

                        $captureLimit = $affectedCount <= self::AUDIT_INDIVIDUAL_THRESHOLD
                            ? self::AUDIT_INDIVIDUAL_THRESHOLD
                            : self::SAMPLE_RECORDS_LIMIT;

                        $sampleRows = (clone $baseQuery)
                            ->when($hasIdCol, fn ($q) => $q->orderBy('id', 'asc'))
                            ->limit(self::SAMPLE_IDS_LIMIT)
                            ->get();
                        foreach ($sampleRows as $idx => $sRow) {
                            $sArr = (array) $sRow;
                            $sid = (int) ($sArr['id'] ?? 0);
                            if ($sid > 0) {
                                $sampleIds[] = $sid;
                            }
                            $recKey = $sid > 0 ? $sid : $idx;
                            if (count($oldRecordsById) < $captureLimit) {
                                $oldRecordsById[$recKey] = $this->sanitizeRecordForBroadcast($sArr);
                            }
                        }

                        if ($affectedCount <= self::AUDIT_CHUNK_THRESHOLD && $hasIdCol) {
                            if ($affectedCount <= self::SAMPLE_IDS_LIMIT) {
                                $auditIds = $sampleIds;
                            } else {
                                $auditIds = (clone $baseQuery)->orderBy('id', 'asc')->pluck('id')->map(fn ($id) => (int) $id)->all();
                            }
                        }

                        $forceDelete = (bool) ($norm['force'] && $user->isSuperAdmin());
                        $touchedChargeIds = [];

                        if ($table === 'charges' && $hasIdCol) {
                            (clone $baseQuery)->select(['id'])->orderBy('id', 'asc')->chunkById(self::BULK_CHUNK_SIZE, function ($chargeChunk) use (&$warehouseTouched, $forceDelete, $now) {
                                $chunkChargeIds = $chargeChunk->pluck('id')->map(fn ($id) => (int) $id)->all();
                                if (empty($chunkChargeIds)) {
                                    return;
                                }
                                DB::table('detail_charges')
                                    ->select(['id'])
                                    ->whereIn('charge_id', $chunkChargeIds)
                                    ->whereNull('deleted_at')
                                    ->orderBy('id', 'asc')
                                    ->chunkById(self::BULK_CHUNK_SIZE, function ($dcChunk) use (&$warehouseTouched, $forceDelete, $now) {
                                        $dcIds = $dcChunk->pluck('id')->map(fn ($id) => (int) $id)->all();
                                        if (empty($dcIds)) {
                                            return;
                                        }
                                        if ($this->reverseDetailChargeWarehouseOperations($dcIds)) {
                                            $warehouseTouched = true;
                                        }
                                        if ($forceDelete) {
                                            DB::table('detail_charges')->whereIn('id', $dcIds)->delete();
                                        } else {
                                            DB::table('detail_charges')->whereIn('id', $dcIds)->update(['deleted_at' => $now, 'updated_at' => $now]);
                                        }
                                    });
                            });
                        } elseif ($table === 'detail_charges') {
                            $touchedChargeIds = (clone $baseQuery)
                                ->whereNotNull('charge_id')
                                ->distinct()
                                ->pluck('charge_id')
                                ->map(fn ($id) => (int) $id)
                                ->all();

                            if ($hasIdCol) {
                                (clone $baseQuery)->select(['id'])->orderBy('id', 'asc')->chunkById(self::BULK_CHUNK_SIZE, function ($dcChunk) use (&$warehouseTouched) {
                                    $dcIds = $dcChunk->pluck('id')->map(fn ($id) => (int) $id)->all();
                                    if (!empty($dcIds) && $this->reverseDetailChargeWarehouseOperations($dcIds)) {
                                        $warehouseTouched = true;
                                    }
                                });
                            }
                        }

                        if ($hasSoftDeletes && !$forceDelete) {
                            $softPayload = ['deleted_at' => $now];
                            if ($hasUpdatedAt) {
                                $softPayload['updated_at'] = $now;
                            }
                            (clone $baseQuery)->update($softPayload);
                        } else {
                            (clone $baseQuery)->delete();
                        }

                        if ($table === 'detail_charges' && !empty($touchedChargeIds)) {
                            $recalculatedCharges = $this->recalculateParentCharges($touchedChargeIds);
                        }
                    }
                    $broadcastAction = 'deleted';
                }

                return [
                    'broadcast_action' => $broadcastAction,
                    'affected_count' => $affectedCount,
                    'sample_ids' => array_slice($sampleIds, 0, self::SAMPLE_IDS_LIMIT),
                    'audit_ids' => $auditIds,
                    'old_records' => $oldRecordsById,
                    'new_records' => $newRecordsById,
                    'recalculated_charges' => $recalculatedCharges,
                    'warehouse_touched' => $warehouseTouched,
                    'precomputed_totals' => $precomputedTotals,
                ];
            });

            $affectedCount = (int) $txResult['affected_count'];
            $sampleIds = $txResult['sample_ids'];
            $broadcastAction = $txResult['broadcast_action'];
            $primaryId = $sampleIds[0] ?? null;

            $recordsList = $broadcastAction === 'deleted'
                ? array_values($txResult['old_records'])
                : array_values($txResult['new_records']);
            $recordsList = array_slice($recordsList, 0, self::SAMPLE_RECORDS_LIMIT);

            $summaryFields = $this->buildRule5SummaryFields(
                $table,
                $config,
                $recordsList,
                $op,
                $affectedCount,
                $txResult['precomputed_totals'] ?? null
            );

            $verb = match ($op) {
                'insert' => 'created',
                'update' => 'updated',
                'delete' => 'deleted',
            };

            $title = "{$modelName} {$verb}";
            $message = $affectedCount > 0
                ? "{$affectedCount} {$modelName} record(s) {$verb} in {$table}."
                : "No matching {$modelName} records found in {$table}.";

            if ($affectedCount > 0) {
                $this->dispatchChangeNotificationsAndAudit(
                    $user,
                    $modelName,
                    $broadcastAction,
                    $sampleIds,
                    $txResult['audit_ids'],
                    $txResult['old_records'],
                    $txResult['new_records'],
                    $affectedCount,
                    $message,
                    $summaryFields,
                    $norm['where'] ?? []
                );

                // Sync parent Charge totals and WarehouseBalance caches cleanly without duplicate snackbar popups
                foreach (array_slice($txResult['recalculated_charges'] ?? [], 0, self::SAMPLE_RECORDS_LIMIT, true) as $parentChargeId => $parentChargeData) {
                    try {
                        broadcast(new ModelChanged(
                            'Charge',
                            'updated',
                            (int) $parentChargeId,
                            $user->name ?? 'System',
                            array_merge($parentChargeData, ['_via_ai' => false, 'parent_recalculated' => true]),
                            $user->id,
                            'charges.view'
                        ))->toOthers();
                    } catch (Throwable $e) {
                        Log::warning('[AiDatabaseService] Parent Charge broadcast skipped: ' . $e->getMessage());
                    }
                }

                if (!empty($txResult['warehouse_touched'])) {
                    try {
                        broadcast(new ModelChanged(
                            'WarehouseBalance',
                            'updated',
                            (int) ($primaryId ?? 0),
                            $user->name ?? 'System',
                            ['_via_ai' => false, 'source_table' => $table, 'affected_ids' => array_slice($sampleIds, 0, 50)],
                            $user->id,
                            'warehouses.view'
                        ))->toOthers();
                    } catch (Throwable $e) {
                        Log::warning('[AiDatabaseService] WarehouseBalance broadcast skipped: ' . $e->getMessage());
                    }
                }
            }

            try {
                Cache::forget('auth_bootstrap_data');
                if (!in_array(config('cache.default'), ['file', 'array'], true)) {
                    Cache::store('file')->forget('auth_bootstrap_data');
                }
            } catch (Throwable $e) {
                Log::warning('[AiDatabaseService] auth_bootstrap_data cache clear skipped: ' . $e->getMessage());
            }

            return [
                'success' => $affectedCount > 0,
                'action' => $op,
                'broadcast_action' => $broadcastAction,
                'table' => $table,
                'model' => $modelName,
                'affected_count' => $affectedCount,
                'record_id' => $primaryId,
                'record_ids' => $sampleIds,
                'records' => $recordsList,
                'summary_fields' => $summaryFields,
                'title' => $title,
                'message' => $message,
            ];
        } catch (Throwable $e) {
            Log::error('[AiDatabaseService] CRUD execution error', [
                'table' => $table,
                'action' => $op,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            $friendly = $this->formatDatabaseExceptionMessage($e, $table);

            return [
                'success' => false,
                'action' => $op,
                'table' => $table,
                'model' => $modelName,
                'affected_count' => 0,
                'record_id' => null,
                'summary_fields' => [],
                'title' => "{$modelName} {$op} failed",
                'message' => $friendly,
                'error' => $friendly,
                'reason_code' => 'database_error',
                'permission_denied' => false,
            ];
        }
    }

    /**
     * Dispatch ModelChanged WebSocket events, AuditLog entries, and Notification records.
     * Preserves per-row behavior up to 25 rows and scales cleanly to bulk summaries above 25 rows.
     */
    private function dispatchChangeNotificationsAndAudit(
        User $actor,
        string $modelName,
        string $broadcastAction,
        array $sampleIds,
        array $auditIds,
        array $oldRecordsById,
        array $newRecordsById,
        int $affectedCount = 1,
        string $summaryText = '',
        array $summaryFields = [],
        array $whereFilter = []
    ): void {
        $permissionMap = Notification::permissionMap();
        $permissionKey = $permissionMap[$modelName] ?? '';
        $actorName = $actor->name ?? 'System';
        $actorId = $actor->id;

        // Pre-fetch eligible users ONCE instead of per-row
        $eligibleUsers = [];
        if ($permissionKey !== '') {
            try {
                $eligibleUsers = User::where('is_active', true)
                    ->where('id', '!=', $actorId)
                    ->with('role')
                    ->get()
                    ->filter(fn (User $u) => $u->hasPermission($permissionKey))
                    ->values()
                    ->all();
            } catch (Throwable $e) {
                Log::warning('[AiDatabaseService] Failed loading notification recipients: ' . $e->getMessage());
            }
        }

        // Small operations (<= 25 rows): preserve exact per-row ModelChanged + AuditLog + Notification behavior
        if ($affectedCount <= self::AUDIT_INDIVIDUAL_THRESHOLD && !empty($auditIds)) {
            foreach (array_values($auditIds) as $idx => $recordId) {
                $oldData = $oldRecordsById[$recordId] ?? [];
                $newData = $newRecordsById[$recordId] ?? [];
                $payloadData = $broadcastAction === 'deleted' ? [] : $newData;

                $broadcastRecordData = array_merge($payloadData, [
                    '_via_ai' => ($idx === 0),
                    'affected_count' => $affectedCount,
                    'summary' => $summaryText,
                    'summary_fields' => $summaryFields,
                ]);

                try {
                    broadcast(new ModelChanged(
                        $modelName,
                        $broadcastAction,
                        (int) $recordId,
                        $actorName,
                        $broadcastRecordData,
                        $actorId,
                        $permissionKey
                    ))->toOthers();
                } catch (Throwable $e) {
                    Log::warning('[AiDatabaseService] ModelChanged broadcast skipped: ' . $e->getMessage());
                }

                try {
                    AuditLog::create([
                        'user_id' => $actorId,
                        'user_name' => $actorName,
                        'auditable_type' => $modelName,
                        'auditable_id' => (int) $recordId,
                        'action' => $broadcastAction,
                        'old_values' => $broadcastAction === 'created' ? null : $oldData,
                        'new_values' => $broadcastAction === 'deleted' ? null : $newData,
                        'created_at' => now(),
                    ]);
                } catch (Throwable $e) {
                    Log::warning('[AiDatabaseService] AuditLog creation failed: ' . $e->getMessage());
                }

                if ($permissionKey !== '' && !empty($eligibleUsers)) {
                    $this->insertNotificationsForUsers(
                        $eligibleUsers,
                        $modelName,
                        $broadcastAction,
                        (int) $recordId,
                        $payloadData ?: $oldData,
                        $actorName,
                        $actorId,
                        $permissionKey
                    );
                }
            }

            return;
        }

        // Bulk operations (> 25 rows): 1 summary WebSocket event + chunked or summary AuditLog + 1 Notification per user
        $bulkIds = array_slice(array_values(array_map('intval', $sampleIds)), 0, 100);
        $primaryId = (int) ($bulkIds[0] ?? 0);
        $sampleRecord = $broadcastAction === 'deleted'
            ? (reset($oldRecordsById) ?: [])
            : (reset($newRecordsById) ?: []);

        $summaryBroadcastData = array_merge(
            $broadcastAction === 'deleted' ? [] : (is_array($sampleRecord) ? $sampleRecord : []),
            [
                '_via_ai' => true,
                'is_bulk' => true,
                'affected_count' => $affectedCount,
                'bulk_ids' => $bulkIds,
                'summary' => $summaryText,
                'summary_fields' => $summaryFields,
            ]
        );

        try {
            broadcast(new ModelChanged(
                $modelName,
                $broadcastAction,
                $primaryId,
                $actorName,
                $summaryBroadcastData,
                $actorId,
                $permissionKey
            ))->toOthers();
        } catch (Throwable $e) {
            Log::warning('[AiDatabaseService] Bulk ModelChanged broadcast skipped: ' . $e->getMessage());
        }

        try {
            $now = now();
            if ($affectedCount <= self::AUDIT_CHUNK_THRESHOLD && count($auditIds) === $affectedCount) {
                $bulkAuditMeta = json_encode(['bulk_operation' => true, 'affected_count' => $affectedCount, 'filter' => $whereFilter], JSON_UNESCAPED_UNICODE);
                $auditRows = [];
                foreach ($auditIds as $recordId) {
                    $auditRows[] = [
                        'user_id' => $actorId,
                        'user_name' => $actorName,
                        'auditable_type' => $modelName,
                        'auditable_id' => (int) $recordId,
                        'action' => $broadcastAction,
                        'old_values' => $broadcastAction === 'created'
                            ? null
                            : (isset($oldRecordsById[$recordId]) ? json_encode($oldRecordsById[$recordId], JSON_UNESCAPED_UNICODE) : $bulkAuditMeta),
                        'new_values' => $broadcastAction === 'deleted'
                            ? null
                            : (isset($newRecordsById[$recordId]) ? json_encode($newRecordsById[$recordId], JSON_UNESCAPED_UNICODE) : $bulkAuditMeta),
                        'created_at' => $now,
                    ];
                }
                foreach (array_chunk($auditRows, self::BULK_CHUNK_SIZE) as $chunk) {
                    AuditLog::insert($chunk);
                }
            } else {
                $summaryMeta = [
                    'bulk_operation' => true,
                    'affected_count' => $affectedCount,
                    'filter' => $whereFilter,
                    'sample_ids' => $bulkIds,
                    'summary_fields' => $summaryFields,
                ];
                AuditLog::create([
                    'user_id' => $actorId,
                    'user_name' => $actorName,
                    'auditable_type' => $modelName,
                    'auditable_id' => $primaryId,
                    'action' => $broadcastAction,
                    'old_values' => $broadcastAction === 'created' ? null : $summaryMeta,
                    'new_values' => $broadcastAction === 'deleted' ? null : $summaryMeta,
                    'created_at' => $now,
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('[AiDatabaseService] Bulk AuditLog creation failed: ' . $e->getMessage());
        }

        if ($permissionKey !== '' && !empty($eligibleUsers)) {
            $notifPayload = [
                'affected_count' => $affectedCount,
                'summary' => $summaryText,
                'total_weight' => $summaryFields['total_weight_kg'] ?? ($sampleRecord['total_weight'] ?? ($sampleRecord['weight'] ?? null)),
                'total_price' => $summaryFields['total_amount_dh'] ?? ($sampleRecord['total_price'] ?? ($sampleRecord['amount'] ?? null)),
                'date' => $sampleRecord['date'] ?? null,
            ];
            $this->insertNotificationsForUsers(
                $eligibleUsers,
                $modelName,
                $broadcastAction,
                $primaryId,
                $notifPayload,
                $actorName,
                $actorId,
                $permissionKey
            );
        }
    }

    /**
     * @param array<int, User> $eligibleUsers
     */
    private function insertNotificationsForUsers(
        array $eligibleUsers,
        string $model,
        string $action,
        int $recordId,
        array $data,
        string $actorName,
        int $actorId,
        string $permissionKey
    ): void {
        if (empty($eligibleUsers)) {
            return;
        }

        try {
            $snapshot = array_filter([
                'date' => $data['date'] ?? null,
                'tracking' => $data['tracking_number']
                    ?? ($data['reception_tracking_number'] ?? ($data['shipping_tracking_number'] ?? null)),
                'weight' => $data['total_weight'] ?? ($data['weight'] ?? null),
                'price' => $data['total_price'] ?? ($data['amount'] ?? ($data['total_amount'] ?? null)),
                'affected_count' => $data['affected_count'] ?? null,
                'summary' => $data['summary'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $notifications = [];
            $now = now();
            $encodedSnapshot = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
            foreach ($eligibleUsers as $eligible) {
                $notifications[] = [
                    'user_id' => $eligible->id,
                    'type' => $model,
                    'action' => $action,
                    'record_id' => $recordId,
                    'data' => $encodedSnapshot,
                    'actor_name' => $actorName,
                    'actor_id' => $actorId,
                    'permission_key' => $permissionKey,
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (!empty($notifications)) {
                Notification::insert($notifications);
            }
        } catch (Throwable $e) {
            Log::warning('[AiDatabaseService] Notification creation failed: ' . $e->getMessage());
        }
    }

    private function buildRule5SummaryFields(
        string $table,
        array $config,
        array $records,
        string $op,
        int $affectedCount,
        ?array $precomputedTotals = null
    ): array {
        $summary = [
            'table' => $table,
            'model' => $config['model'],
            'operation' => $op,
            'affected_count' => $affectedCount,
        ];

        $first = $records[0] ?? [];
        foreach ($config['summary_columns'] ?? [] as $col) {
            if (array_key_exists($col, $first) && $first[$col] !== null && $first[$col] !== '') {
                $summary[$col] = $first[$col];
            }
        }

        $totals = $precomputedTotals ?? $this->computeRowArrayTotals($records);
        if (isset($totals['total_amount_dh'])) {
            $summary['total_amount_dh'] = $totals['total_amount_dh'];
        }
        if (isset($totals['total_weight_kg'])) {
            $summary['total_weight_kg'] = $totals['total_weight_kg'];
        }

        return $summary;
    }

    private function computeRowArrayTotals(array $records): array
    {
        $totalAmount = 0.0;
        $totalWeight = 0.0;
        $hasAmount = false;
        $hasWeight = false;

        foreach ($records as $r) {
            if (is_array($r)) {
                $this->accumulateRowTotals($r, $totalAmount, $totalWeight, $hasAmount, $hasWeight);
            }
        }

        return $this->formatAccumulatedTotals($totalAmount, $totalWeight, $hasAmount, $hasWeight);
    }

    private function accumulateRowTotals(array $r, float &$totalAmount, float &$totalWeight, bool &$hasAmount, bool &$hasWeight): void
    {
        foreach (['total_price', 'amount', 'total_amount', 'price'] as $amtCol) {
            if (isset($r[$amtCol]) && is_numeric($r[$amtCol])) {
                $totalAmount += (float) $r[$amtCol];
                $hasAmount = true;
                break;
            }
        }
        foreach (['total_weight', 'weight', 'remaining_weight'] as $wtCol) {
            if (isset($r[$wtCol]) && is_numeric($r[$wtCol])) {
                $totalWeight += (float) $r[$wtCol];
                $hasWeight = true;
                break;
            }
        }
    }

    private function formatAccumulatedTotals(float $totalAmount, float $totalWeight, bool $hasAmount, bool $hasWeight): array
    {
        $out = [];
        if ($hasAmount) {
            $out['total_amount_dh'] = round($totalAmount, 2);
        }
        if ($hasWeight) {
            $out['total_weight_kg'] = round($totalWeight, 2);
        }
        return $out;
    }

    private function computeSqlTotalsForQuery($query, array $columns): array
    {
        $amtCol = null;
        foreach (['total_price', 'amount', 'total_amount', 'price'] as $candidate) {
            if (isset($columns[$candidate])) {
                $amtCol = $candidate;
                break;
            }
        }

        $wtCol = null;
        foreach (['total_weight', 'weight', 'remaining_weight'] as $candidate) {
            if (isset($columns[$candidate])) {
                $wtCol = $candidate;
                break;
            }
        }

        if ($amtCol === null && $wtCol === null) {
            return [];
        }

        $selects = [];
        if ($amtCol !== null) {
            $selects[] = "SUM({$amtCol}) as __sum_amount";
        }
        if ($wtCol !== null) {
            $selects[] = "SUM({$wtCol}) as __sum_weight";
        }

        $row = (array) $query->selectRaw(implode(', ', $selects))->first();
        $out = [];
        if ($amtCol !== null && isset($row['__sum_amount']) && is_numeric($row['__sum_amount'])) {
            $out['total_amount_dh'] = round((float) $row['__sum_amount'], 2);
        }
        if ($wtCol !== null && isset($row['__sum_weight']) && is_numeric($row['__sum_weight'])) {
            $out['total_weight_kg'] = round((float) $row['__sum_weight'], 2);
        }

        return $out;
    }

    /**
     * @param array<int, int> $chargeIds
     * @return array<int, array<string, mixed>>
     */
    private function recalculateParentCharges(array $chargeIds): array
    {
        $recalculated = [];
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $chargeIds), fn ($id) => $id > 0)));
        foreach (array_chunk($uniqueIds, self::BULK_CHUNK_SIZE) as $chunk) {
            $charges = Charge::whereIn('id', $chunk)->get();
            foreach ($charges as $charge) {
                $charge->recalculateTotals();
                $freshCharge = $charge->fresh();
                if ($freshCharge) {
                    $recalculated[(int) $charge->id] = $this->sanitizeRecordForBroadcast($freshCharge->toArray());
                }
            }
        }
        return $recalculated;
    }

    private function prepareRowData(
        string $table,
        array $columns,
        array $config,
        array $rawRow,
        User $user,
        bool $isInsert,
        array $schemaTables = []
    ): array {
        $clean = [];
        $jsonCols = $config['json_columns'] ?? [];
        $now = Carbon::now();

        foreach ($rawRow as $col => $val) {
            if ($col === 'id' || $col === 'created_at' || $col === 'updated_at' || $col === 'deleted_at') {
                continue;
            }

            if (!isset($columns[$col])) {
                return ['valid' => false, 'error' => "Column '{$col}' does not exist on table '{$table}'.", 'data' => []];
            }

            if ($table === 'users' && $col === 'password' && is_string($val) && $val !== '') {
                $val = Hash::make($val);
            }

            $colMeta = $columns[$col];

            // Normalize JSON / array fields before scalar type validation
            if (is_array($val) || in_array($col, $jsonCols, true)) {
                if (is_array($val)) {
                    $val = json_encode($val, JSON_UNESCAPED_UNICODE);
                } elseif (is_string($val) && $val !== '' && !str_starts_with(trim($val), '[') && !str_starts_with(trim($val), '{')) {
                    if (str_contains($col, 'tracking_number') || str_contains($col, '_ids')) {
                        $val = json_encode([$val], JSON_UNESCAPED_UNICODE);
                    }
                }
            } else {
                $normalized = $this->normalizeAndValidateColumnValue($table, $col, $val, $colMeta);
                if (!$normalized['valid']) {
                    return ['valid' => false, 'error' => $normalized['error'], 'data' => []];
                }
                $val = $normalized['value'];
            }

            $clean[$col] = $val;
        }

        if ($isInsert) {
            if (isset($columns['created_by']) && !array_key_exists('created_by', $clean)) {
                $clean['created_by'] = $user->id;
            }
            if (isset($columns['generated_by']) && !array_key_exists('generated_by', $clean)) {
                $clean['generated_by'] = $user->id;
            }
            if (isset($columns['created_at']) && !array_key_exists('created_at', $clean)) {
                $clean['created_at'] = $now;
            }
            if (isset($columns['updated_at']) && !array_key_exists('updated_at', $clean)) {
                $clean['updated_at'] = $now;
            }

            // Auto-derive fortnight_activities.fortnight_period from date (days 1-15 => Q1, 16-end => Q2) when omitted
            if ($table === 'fortnight_activities' && (!array_key_exists('fortnight_period', $clean) || $clean['fortnight_period'] === null || $clean['fortnight_period'] === '') && !empty($clean['date'])) {
                $day = (int) date('j', strtotime((string) $clean['date']));
                $clean['fortnight_period'] = $day <= 15 ? 'Q1' : 'Q2';
            }

            // Mirror DetailCharge::booted() auto-calculations when inserting detail_charges directly
            if ($table === 'detail_charges') {
                $clean = $this->applyDetailChargeCalculationsForInsert($clean);
            }

            // Verify non-nullable columns without defaults are supplied
            foreach ($columns as $colName => $colMeta) {
                if (!empty($colMeta['is_primary']) || !empty($colMeta['auto_increment'])) {
                    continue;
                }
                if (in_array($colName, ['created_at', 'updated_at', 'deleted_at'], true)) {
                    continue;
                }
                $isRequired = ($colMeta['nullable'] === false) && ($colMeta['default'] === null);
                if ($isRequired && !array_key_exists($colName, $clean)) {
                    return ['valid' => false, 'error' => "Missing required column '{$colName}' for insert into '{$table}'.", 'data' => []];
                }
            }
        }

        if (empty($clean)) {
            return ['valid' => false, 'error' => 'No valid columns provided.', 'data' => []];
        }

        return ['valid' => true, 'error' => null, 'data' => $clean];
    }

    /**
     * Validate and normalize a single column value against live schema metadata
     * (ENUM literals + aliases, booleans, ints/unsigned, decimals, dates/datetimes, varchar length, NOT NULL).
     *
     * @return array{valid: bool, value: mixed, error: ?string}
     */
    private function normalizeAndValidateColumnValue(string $table, string $col, mixed $val, array $colMeta): array
    {
        $nullable = (bool) ($colMeta['nullable'] ?? true);
        $dataType = strtolower((string) ($colMeta['data_type'] ?? 'varchar'));
        $columnType = strtolower((string) ($colMeta['column_type'] ?? $dataType));
        $enumValues = $colMeta['enum_values'] ?? null;
        $maxLength = $colMeta['max_length'] ?? null;
        $isUnsigned = (bool) ($colMeta['unsigned'] ?? false) || str_ends_with($col, '_id');

        if ($val === null || (is_string($val) && trim($val) === '' && !in_array($dataType, ['varchar', 'char', 'text', 'longtext', 'mediumtext'], true))) {
            if (!$nullable) {
                return ['valid' => false, 'value' => null, 'error' => "Column '{$table}.{$col}' cannot be null or empty."];
            }
            return ['valid' => true, 'value' => null, 'error' => null];
        }

        if (!empty($enumValues) && is_array($enumValues)) {
            return $this->normalizeEnumValue($table, $col, $val, $enumValues);
        }

        $isBoolean = $dataType === 'boolean'
            || $dataType === 'bool'
            || str_starts_with($columnType, 'tinyint(1)')
            || preg_match('/^(is|has|can|enable|allow)_/', $col);

        if ($isBoolean) {
            if (is_bool($val)) {
                return ['valid' => true, 'value' => $val ? 1 : 0, 'error' => null];
            }
            if (is_int($val) && ($val === 0 || $val === 1)) {
                return ['valid' => true, 'value' => $val, 'error' => null];
            }
            $boolStr = strtolower(trim((string) $val));
            if (in_array($boolStr, ['1', 'true', 'yes', 'oui', 'si'], true)) {
                return ['valid' => true, 'value' => 1, 'error' => null];
            }
            if (in_array($boolStr, ['0', 'false', 'no', 'non'], true)) {
                return ['valid' => true, 'value' => 0, 'error' => null];
            }
            return ['valid' => false, 'value' => $val, 'error' => "Invalid boolean value '" . (string) $val . "' for '{$table}.{$col}'."];
        }

        if (in_array($dataType, ['bigint', 'int', 'integer', 'mediumint', 'smallint', 'tinyint'], true)) {
            if (is_bool($val) || is_array($val) || !is_numeric($val) || (string) (int) $val !== trim((string) $val) && (float) $val != (int) $val) {
                return ['valid' => false, 'value' => $val, 'error' => "Column '{$table}.{$col}' expects an integer; got '" . (is_scalar($val) ? (string) $val : gettype($val)) . "'."];
            }
            $intVal = (int) $val;
            if ($isUnsigned && $intVal < 0) {
                return ['valid' => false, 'value' => $val, 'error' => "Column '{$table}.{$col}' must be >= 0 (got {$intVal})."];
            }
            return ['valid' => true, 'value' => $intVal, 'error' => null];
        }

        if (in_array($dataType, ['decimal', 'numeric', 'float', 'double', 'real'], true)) {
            if (is_bool($val) || is_array($val) || !is_numeric($val)) {
                return ['valid' => false, 'value' => $val, 'error' => "Column '{$table}.{$col}' expects a numeric value; got '" . (is_scalar($val) ? (string) $val : gettype($val)) . "'."];
            }
            $floatVal = (float) $val;
            if ($isUnsigned && $floatVal < 0) {
                return ['valid' => false, 'value' => $val, 'error' => "Column '{$table}.{$col}' must be >= 0 (got {$floatVal})."];
            }
            if (!empty($colMeta['numeric_precision']) && isset($colMeta['numeric_scale'])) {
                $intDigits = max(1, (int) $colMeta['numeric_precision'] - (int) $colMeta['numeric_scale']);
                $maxAbs = pow(10, $intDigits);
                if (abs($floatVal) >= $maxAbs) {
                    return ['valid' => false, 'value' => $val, 'error' => "Numeric value {$floatVal} exceeds precision {$colMeta['numeric_precision']},{$colMeta['numeric_scale']} for '{$table}.{$col}'."];
                }
            }
            return ['valid' => true, 'value' => $floatVal, 'error' => null];
        }

        if (in_array($dataType, ['date', 'datetime', 'timestamp'], true)) {
            if (!is_string($val) && !is_numeric($val)) {
                return ['valid' => false, 'value' => $val, 'error' => "Invalid date value for '{$table}.{$col}'."];
            }
            $rawDate = trim((string) $val);
            if ($rawDate === '' || preg_match('/^\d+$/', $rawDate)) {
                return ['valid' => false, 'value' => $val, 'error' => "Invalid date string '{$rawDate}' for '{$table}.{$col}' (expected YYYY-MM-DD)."];
            }
            try {
                $parsed = Carbon::parse($rawDate);
                $formatted = $dataType === 'date' ? $parsed->format('Y-m-d') : $parsed->format('Y-m-d H:i:s');
                return ['valid' => true, 'value' => $formatted, 'error' => null];
            } catch (Throwable) {
                return ['valid' => false, 'value' => $val, 'error' => "Unparseable date '{$rawDate}' for '{$table}.{$col}'."];
            }
        }

        if (is_scalar($val)) {
            $strVal = (string) $val;
            if ($maxLength !== null && $maxLength > 0 && mb_strlen($strVal, 'UTF-8') > $maxLength) {
                return ['valid' => false, 'value' => $val, 'error' => "Value for '{$table}.{$col}' exceeds max length of {$maxLength} characters."];
            }
            return ['valid' => true, 'value' => $strVal, 'error' => null];
        }

        return ['valid' => false, 'value' => $val, 'error' => "Unsupported value type for '{$table}.{$col}'."];
    }

    /**
     * Match ENUM literals case-insensitively plus universal/domain aliases, failing clearly otherwise.
     *
     * @return array{valid: bool, value: mixed, error: ?string}
     */
    private function normalizeEnumValue(string $table, string $col, mixed $val, array $enumValues): array
    {
        if (!is_scalar($val)) {
            return ['valid' => false, 'value' => $val, 'error' => "Invalid non-scalar enum value for '{$table}.{$col}'."];
        }

        $raw = trim((string) $val);
        foreach ($enumValues as $allowed) {
            if (strcasecmp($allowed, $raw) === 0) {
                return ['valid' => true, 'value' => $allowed, 'error' => null];
            }
        }

        $key = strtolower(strtr($raw, [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'à' => 'a', 'â' => 'a', 'î' => 'i', 'ô' => 'o', 'û' => 'u', 'ç' => 'c',
        ]));

        $aliasSets = [
            'fortnight_period' => [
                'Q1' => ['first', '1st', 'premiere', 'premier', '1ere', 'q1', 'p1', '1', 'first_half', 'first half', 'first fortnight', '1st fortnight', 'quinzaine 1', '1ere quinzaine', 'premiere quinzaine'],
                'Q2' => ['second', '2nd', 'deuxieme', '2eme', 'q2', 'p2', '2', 'second_half', 'second half', 'second fortnight', '2nd fortnight', 'quinzaine 2', '2eme quinzaine', 'deuxieme quinzaine'],
            ],
            'sex' => [
                'male' => ['m', 'man', 'homme', 'hombre', 'masculin', 'h'],
                'female' => ['f', 'woman', 'femme', 'mujer', 'feminin'],
            ],
            'payment_type' => [
                'cash' => ['espece', 'especes', 'liquide', 'efectivo'],
                'check' => ['cheque', 'chèque'],
                'bank_transfer' => ['virement', 'transfer', 'wire', 'transferencia'],
                'bill_of_exchange' => ['effet', 'lcn', 'traite', 'lettre de change'],
                'offset' => ['compensation', 'avoir'],
            ],
            'type_invoice' => [
                'local' => ['national', 'domestic', 'maroc', 'morocco'],
                'export' => ['international', 'foreign', 'etranger'],
            ],
        ];

        $colAliases = $aliasSets[$col] ?? [];
        foreach ($colAliases as $canonical => $aliases) {
            if (in_array($canonical, $enumValues, true) && in_array($key, $aliases, true)) {
                return ['valid' => true, 'value' => $canonical, 'error' => null];
            }
        }

        return [
            'valid' => false,
            'value' => $val,
            'error' => "Invalid value '{$raw}' for column '{$table}.{$col}'. Allowed values: ['" . implode("', '", $enumValues) . "'].",
        ];
    }

    /**
     * Verify every non-null FK / logical *_id column references an active non-deleted parent record.
     *
     * @return array{valid: bool, error: ?string}
     */
    private function validateForeignKeysForRow(string $table, array $rowData, array $schemaTables, array &$fkCache): array
    {
        $fkMap = [];
        foreach ($schemaTables[$table]['foreign_keys'] ?? [] as $fk) {
            $fkMap[$fk['column']] = [
                'table' => $fk['referenced_table'],
                'column' => $fk['referenced_column'] ?: 'id',
            ];
        }
        foreach ($rowData as $col => $unused) {
            if (!isset($fkMap[$col]) && isset(self::LOGICAL_FOREIGN_KEYS[$col])) {
                $fkMap[$col] = self::LOGICAL_FOREIGN_KEYS[$col];
            }
        }

        foreach ($rowData as $col => $val) {
            if ($val === null || !isset($fkMap[$col])) {
                continue;
            }
            $refTable = $fkMap[$col]['table'];
            $refCol = $fkMap[$col]['column'];
            if (!isset($schemaTables[$refTable])) {
                continue;
            }

            $cacheKey = "{$refTable}.{$refCol}:{$val}";
            if (!array_key_exists($cacheKey, $fkCache)) {
                $query = DB::table($refTable)->where($refCol, $val);
                if (isset($schemaTables[$refTable]['columns']['deleted_at'])) {
                    $query->whereNull('deleted_at');
                }
                $fkCache[$cacheKey] = $query->exists();
            }

            if (!$fkCache[$cacheKey]) {
                return [
                    'valid' => false,
                    'error' => "Foreign key reference not found: {$table}.{$col} = {$val} does not exist (or was deleted) in '{$refTable}'.",
                ];
            }
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * Pre-check single and composite unique indexes against existing rows and earlier rows in the same batch (O(1) hash lookup).
     *
     * @return array{valid: bool, error: ?string}
     */
    private function validateUniqueConstraints(
        string $table,
        array $rowData,
        array $schemaTables,
        ?array $updateWhere = null,
        array &$seenUniqueHashes = []
    ): array {
        $uniqueIndexes = $schemaTables[$table]['unique_indexes'] ?? [];
        if (empty($uniqueIndexes)) {
            return ['valid' => true, 'error' => null];
        }

        $excludeIds = [];
        $hasSoft = isset($schemaTables[$table]['columns']['deleted_at']);
        if (!empty($updateWhere)) {
            $excludeIds = $this->buildWhereQuery($table, $updateWhere, $hasSoft)
                ->limit(self::BULK_CHUNK_SIZE + 1)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        foreach ($uniqueIndexes as $indexName => $indexCols) {
            $values = [];
            $allPresentAndNonNull = true;
            foreach ($indexCols as $idxCol) {
                if (!array_key_exists($idxCol, $rowData) || $rowData[$idxCol] === null) {
                    $allPresentAndNonNull = false;
                    break;
                }
                $values[$idxCol] = $rowData[$idxCol];
            }

            if (!$allPresentAndNonNull || empty($values)) {
                continue;
            }

            // O(1) intra-batch duplicate check via associative hash map
            $hashKey = $indexName . "\0" . implode("\0", array_map(
                fn ($k, $v) => $k . '=' . (string) $v,
                array_keys($values),
                $values
            ));
            if (isset($seenUniqueHashes[$hashKey])) {
                $pairs = implode(', ', array_map(fn ($k, $v) => "{$k}='{$v}'", array_keys($values), $values));
                return ['valid' => false, 'error' => "Duplicate value in batch for unique constraint ({$pairs}) on '{$table}'."];
            }
            $seenUniqueHashes[$hashKey] = true;

            $q = DB::table($table);
            foreach ($values as $c => $v) {
                $q->where($c, $v);
            }
            if (!empty($excludeIds) && count($excludeIds) <= self::BULK_CHUNK_SIZE) {
                $q->whereNotIn('id', $excludeIds);
            } elseif (!empty($excludeIds)) {
                // Fallback when update filter matches more rows: verify matched ID is not outside update filter
                $existingId = $q->value('id');
                if ($existingId !== null) {
                    $inFilter = $this->buildWhereQuery($table, $updateWhere, $hasSoft)->where('id', $existingId)->exists();
                    if (!$inFilter) {
                        $pairs = implode(', ', array_map(fn ($k, $v) => "{$k}='{$v}'", array_keys($values), $values));
                        return ['valid' => false, 'error' => "Duplicate entry: record with {$pairs} already exists in '{$table}'."];
                    }
                }
                continue;
            }

            if ($q->exists()) {
                $pairs = implode(', ', array_map(fn ($k, $v) => "{$k}='{$v}'", array_keys($values), $values));
                return ['valid' => false, 'error' => "Duplicate entry: record with {$pairs} already exists in '{$table}'."];
            }
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * Validate table-specific business invariants (e.g., fortnight_activities period alignment & paid lock,
     * and invoiced Charge / DetailCharge immutability) using streaming cursor() / distinct queries (< 1 MB RAM).
     *
     * @return array{valid: bool, error: ?string}
     */
    private function validateTableBusinessRules(
        string $table,
        string $operation,
        array $rowData,
        array $where,
        array $schemaTables
    ): array {
        $hasSoft = isset($schemaTables[$table]['columns']['deleted_at']);

        if ($table === 'charges' && in_array($operation, ['update', 'delete'], true)) {
            $lockedCharge = $this->buildWhereQuery('charges', $where, $hasSoft)
                ->whereNotNull('invoice_id')
                ->first();
            if ($lockedCharge) {
                return [
                    'valid' => false,
                    'error' => "Cannot {$operation} charge #{$lockedCharge->id}: it is linked to supplier invoice #{$lockedCharge->invoice_id} and cannot be modified.",
                ];
            }
            return ['valid' => true, 'error' => null];
        }

        if ($table === 'detail_charges') {
            if ($operation === 'insert') {
                $chargeId = (int) ($rowData['charge_id'] ?? 0);
                if ($chargeId > 0) {
                    $parent = DB::table('charges')->where('id', $chargeId)->whereNull('deleted_at')->first();
                    if ($parent && $parent->invoice_id !== null) {
                        return [
                            'valid' => false,
                            'error' => "Cannot insert detail_charge: parent charge #{$parent->id} is linked to supplier invoice #{$parent->invoice_id} and cannot be modified.",
                        ];
                    }
                }
                return ['valid' => true, 'error' => null];
            }

            $chargeIds = $this->buildWhereQuery('detail_charges', $where, $hasSoft)
                ->whereNotNull('charge_id')
                ->distinct()
                ->pluck('charge_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if ($operation === 'update' && !empty($rowData['charge_id'])) {
                $chargeIds[] = (int) $rowData['charge_id'];
                $chargeIds = array_values(array_unique($chargeIds));
            }
            foreach (array_chunk($chargeIds, self::BULK_CHUNK_SIZE) as $chunk) {
                $lockedParent = DB::table('charges')
                    ->whereIn('id', $chunk)
                    ->whereNull('deleted_at')
                    ->whereNotNull('invoice_id')
                    ->first();
                if ($lockedParent) {
                    return [
                        'valid' => false,
                        'error' => "Cannot {$operation} detail_charge: parent charge #{$lockedParent->id} is linked to supplier invoice #{$lockedParent->invoice_id} and cannot be modified.",
                    ];
                }
            }
            return ['valid' => true, 'error' => null];
        }

        if ($table !== 'fortnight_activities') {
            return ['valid' => true, 'error' => null];
        }

        if ($operation === 'insert') {
            if (empty($rowData['section_id']) && empty($rowData['corporal_id'])) {
                return ['valid' => false, 'error' => "fortnight_activities requires at least one of 'section_id' or 'corporal_id'."];
            }

            $dateStr = (string) ($rowData['date'] ?? '');
            $period = (string) ($rowData['fortnight_period'] ?? '');
            $day = (int) date('j', strtotime($dateStr));
            $expectedPeriod = $day <= 15 ? 'Q1' : 'Q2';
            if ($period !== '' && $period !== $expectedPeriod) {
                return [
                    'valid' => false,
                    'error' => "fortnight_period '{$period}' conflicts with date '{$dateStr}' (days 1-15 must be Q1, days 16-end must be Q2).",
                ];
            }

            $wfId = (int) ($rowData['workforce_id'] ?? 0);
            $year = (int) date('Y', strtotime($dateStr));
            $month = (int) date('n', strtotime($dateStr));
            if ($this->isFortnightPeriodPaid($wfId, $year, $month, $expectedPeriod, $schemaTables)) {
                return [
                    'valid' => false,
                    'error' => "Cannot insert fortnight activity: payment for workforce #{$wfId} ({$year}-" . str_pad((string) $month, 2, '0', STR_PAD_LEFT) . " {$expectedPeriod}) is already marked as paid.",
                ];
            }

            return ['valid' => true, 'error' => null];
        }

        // Preload paid periods map ONCE in O(1) query so validating 175,000+ rows stays fast & < 1 MB RAM
        $paidPeriodsMap = $this->loadPaidFortnightPeriodsMap($schemaTables);

        if ($operation === 'delete') {
            if (empty($paidPeriodsMap)) {
                return ['valid' => true, 'error' => null];
            }

            foreach ($this->buildWhereQuery($table, $where, $hasSoft)
                ->select(['id', 'workforce_id', 'date', 'fortnight_period'])
                ->cursor() as $existing) {
                $oldDate = (string) $existing->date;
                $oldDay = (int) date('j', strtotime($oldDate));
                $oldPeriod = (string) ($existing->fortnight_period ?: ($oldDay <= 15 ? 'Q1' : 'Q2'));
                $oldWfId = (int) $existing->workforce_id;
                $oldYear = (int) date('Y', strtotime($oldDate));
                $oldMonth = (int) date('n', strtotime($oldDate));

                if (isset($paidPeriodsMap["{$oldWfId}:{$oldYear}:{$oldMonth}:{$oldPeriod}"])) {
                    return [
                        'valid' => false,
                        'error' => "Cannot {$operation} fortnight activity #{$existing->id}: payment for workforce #{$oldWfId} ({$oldYear}-" . str_pad((string) $oldMonth, 2, '0', STR_PAD_LEFT) . " {$oldPeriod}) is already paid.",
                    ];
                }
            }

            return ['valid' => true, 'error' => null];
        }

        // UPDATE on fortnight_activities via lazy cursor()
        foreach ($this->buildWhereQuery($table, $where, $hasSoft)
            ->select(['id', 'workforce_id', 'date', 'fortnight_period', 'section_id', 'corporal_id'])
            ->cursor() as $existing) {
            $oldDate = (string) $existing->date;
            $oldDay = (int) date('j', strtotime($oldDate));
            $oldPeriod = (string) ($existing->fortnight_period ?: ($oldDay <= 15 ? 'Q1' : 'Q2'));
            $oldWfId = (int) $existing->workforce_id;
            $oldYear = (int) date('Y', strtotime($oldDate));
            $oldMonth = (int) date('n', strtotime($oldDate));

            if (isset($paidPeriodsMap["{$oldWfId}:{$oldYear}:{$oldMonth}:{$oldPeriod}"])) {
                return [
                    'valid' => false,
                    'error' => "Cannot {$operation} fortnight activity #{$existing->id}: payment for workforce #{$oldWfId} ({$oldYear}-" . str_pad((string) $oldMonth, 2, '0', STR_PAD_LEFT) . " {$oldPeriod}) is already paid.",
                ];
            }

            $effSection = array_key_exists('section_id', $rowData) ? $rowData['section_id'] : $existing->section_id;
            $effCorporal = array_key_exists('corporal_id', $rowData) ? $rowData['corporal_id'] : $existing->corporal_id;
            if (empty($effSection) && empty($effCorporal)) {
                return ['valid' => false, 'error' => "fortnight_activities requires at least one of 'section_id' or 'corporal_id'."];
            }

            $effDate = (string) ($rowData['date'] ?? $oldDate);
            $effDay = (int) date('j', strtotime($effDate));
            $expectedEffPeriod = $effDay <= 15 ? 'Q1' : 'Q2';
            $effPeriod = (string) ($rowData['fortnight_period'] ?? (array_key_exists('date', $rowData) ? $expectedEffPeriod : $oldPeriod));
            if ($effPeriod !== $expectedEffPeriod) {
                return [
                    'valid' => false,
                    'error' => "fortnight_period '{$effPeriod}' conflicts with date '{$effDate}' (days 1-15 must be Q1, days 16-end must be Q2).",
                ];
            }

            $effWfId = (int) ($rowData['workforce_id'] ?? $oldWfId);
            $effYear = (int) date('Y', strtotime($effDate));
            $effMonth = (int) date('n', strtotime($effDate));
            if (isset($paidPeriodsMap["{$effWfId}:{$effYear}:{$effMonth}:{$expectedEffPeriod}"])) {
                return [
                    'valid' => false,
                    'error' => "Cannot move fortnight activity to paid period: workforce #{$effWfId} ({$effYear}-" . str_pad((string) $effMonth, 2, '0', STR_PAD_LEFT) . " {$expectedEffPeriod}) is already paid.",
                ];
            }
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * @return array<string, true>
     */
    private function loadPaidFortnightPeriodsMap(array $schemaTables): array
    {
        if (!isset($schemaTables['workforce_fortnight_payments'])) {
            return [];
        }

        $q = DB::table('workforce_fortnight_payments')
            ->select(['workforce_id', 'year', 'month', 'fortnight_period'])
            ->where('is_paid', true);

        if (isset($schemaTables['workforce_fortnight_payments']['columns']['deleted_at'])) {
            $q->whereNull('deleted_at');
        }

        $map = [];
        foreach ($q->cursor() as $row) {
            $map["{$row->workforce_id}:{$row->year}:{$row->month}:{$row->fortnight_period}"] = true;
        }

        return $map;
    }

    /**
     * Mirror DetailCharge::booted() auto-calculations on insert (total_price, unit_price, weight_invoice).
     */
    private function applyDetailChargeCalculationsForInsert(array $clean): array
    {
        $w = isset($clean['weight']) ? (float) $clean['weight'] : 0.0;
        $up = isset($clean['unit_price']) ? (float) $clean['unit_price'] : 0.0;
        $nbr = isset($clean['nbr_box']) ? (float) $clean['nbr_box'] : 0.0;
        $tp = isset($clean['total_price']) ? (float) $clean['total_price'] : 0.0;

        if ($w > 0 && $up > 0 && (!array_key_exists('total_price', $clean) || $clean['total_price'] === null || $tp == 0.0)) {
            $clean['total_price'] = round($w * $up, 2);
        } elseif ($nbr > 0 && $up > 0 && $w == 0.0 && (!array_key_exists('total_price', $clean) || $clean['total_price'] === null || $tp == 0.0)) {
            $clean['total_price'] = round($nbr * $up, 2);
        } elseif ($w > 0 && $tp > 0 && (!array_key_exists('unit_price', $clean) || $clean['unit_price'] === null || $up == 0.0)) {
            $clean['unit_price'] = round($tp / $w, 2);
        }

        if ((!array_key_exists('weight_invoice', $clean) || $clean['weight_invoice'] === null || $clean['weight_invoice'] === '') && $w > 0) {
            $clean['weight_invoice'] = $clean['weight'];
        }

        return $clean;
    }

    /**
     * Recompute detail_charges total_price / unit_price / weight_invoice on partial updates when omitted.
     */
    private function applyDetailChargeCalculationsForUpdate(array $payload, array $existingRow): array
    {
        $w = array_key_exists('weight', $payload) ? (float) ($payload['weight'] ?? 0) : (float) ($existingRow['weight'] ?? 0);
        $up = array_key_exists('unit_price', $payload) ? (float) ($payload['unit_price'] ?? 0) : (float) ($existingRow['unit_price'] ?? 0);
        $nbr = array_key_exists('nbr_box', $payload) ? (float) ($payload['nbr_box'] ?? 0) : (float) ($existingRow['nbr_box'] ?? 0);
        $hasExplicitTotal = array_key_exists('total_price', $payload) && $payload['total_price'] !== null && (float) $payload['total_price'] != 0.0;

        if (!$hasExplicitTotal && (array_key_exists('weight', $payload) || array_key_exists('unit_price', $payload) || array_key_exists('nbr_box', $payload))) {
            if ($w > 0 && $up > 0) {
                $payload['total_price'] = round($w * $up, 2);
            } elseif ($nbr > 0 && $up > 0 && $w == 0.0) {
                $payload['total_price'] = round($nbr * $up, 2);
            }
        } elseif ($hasExplicitTotal && !array_key_exists('unit_price', $payload) && $w > 0) {
            $tp = (float) $payload['total_price'];
            if ($tp > 0) {
                $payload['unit_price'] = round($tp / $w, 2);
            }
        }

        if (array_key_exists('weight', $payload) && !array_key_exists('weight_invoice', $payload) && $w > 0) {
            $payload['weight_invoice'] = $payload['weight'];
        }

        return $payload;
    }

    /**
     * Reverse WarehouseBalance and WarehouseBalanceOperation records linked to deleted DetailCharge IDs.
     */
    private function reverseDetailChargeWarehouseOperations(array $detailChargeIds): bool
    {
        if (empty($detailChargeIds)) {
            return false;
        }

        $touched = false;

        $balances = WarehouseBalance::where('source_type', 'DetailCharge')
            ->whereIn('source_id', $detailChargeIds)
            ->get();
        foreach ($balances as $balance) {
            $balance->delete();
            $touched = true;
        }

        $ops = WarehouseBalanceOperation::where('source_type', 'DetailCharge')
            ->whereIn('source_id', $detailChargeIds)
            ->get();
        foreach ($ops as $op) {
            $balance = $op->warehouseBalance;
            $op->delete();
            if ($balance) {
                $balance->recalculateRemaining();
            }
            $touched = true;
        }

        return $touched;
    }

    private function isFortnightPeriodPaid(int $workforceId, int $year, int $month, string $period, array $schemaTables): bool
    {
        if ($workforceId <= 0 || !isset($schemaTables['workforce_fortnight_payments'])) {
            return false;
        }

        $q = DB::table('workforce_fortnight_payments')
            ->where('workforce_id', $workforceId)
            ->where('year', $year)
            ->where('month', $month)
            ->where('fortnight_period', $period)
            ->where('is_paid', true);

        if (isset($schemaTables['workforce_fortnight_payments']['columns']['deleted_at'])) {
            $q->whereNull('deleted_at');
        }

        return $q->exists();
    }

    private function formatDatabaseExceptionMessage(Throwable $e, string $table): string
    {
        $raw = $e->getMessage();

        if (str_contains($raw, '1265') || stripos($raw, 'Data truncated') !== false || stripos($raw, 'CHECK constraint failed') !== false) {
            if (preg_match("/column\s+'([^']+)'|CHECK constraint failed:\s*([a-zA-Z0-9_]+)/i", $raw, $m)) {
                $col = $m[1] ?: $m[2];
                return "Invalid value for column '{$table}.{$col}' (enum or data format rejected by database).";
            }
            return "Invalid enum or column value rejected by database for table '{$table}'.";
        }

        if (str_contains($raw, '1452') || stripos($raw, 'FOREIGN KEY constraint failed') !== false) {
            return "Invalid foreign key reference on '{$table}': referenced parent record does not exist.";
        }

        if (str_contains($raw, '1451') || stripos($raw, 'Cannot delete or update a parent row') !== false) {
            return "Cannot delete or modify record in '{$table}' because other records depend on it.";
        }

        if (str_contains($raw, '1062') || stripos($raw, 'Duplicate entry') !== false || stripos($raw, 'UNIQUE constraint failed') !== false) {
            return "Duplicate entry violates a unique constraint on '{$table}'.";
        }

        if (str_contains($raw, '1048') || stripos($raw, 'cannot be null') !== false || stripos($raw, 'NOT NULL constraint failed') !== false) {
            return "Missing required non-null value for table '{$table}'.";
        }

        return $raw;
    }

    /**
     * Strictly parse and validate WHERE conditions (supporting $-prefixed operators, range/alias operators,
     * YYYY-MM date shorthand, explicit all:true opt-in, and failing on unknown columns or operators).
     *
     * @return array{valid: bool, where: array<string, mixed>, error: ?string}
     */
    private function parseWhereConditions(array $action, array $columns, string $operation = 'update'): array
    {
        $where = [];
        $explicitAll = ($action['all'] ?? false) === true;

        if (array_key_exists('where', $action) && $action['where'] !== null && $action['where'] !== []) {
            if (!is_array($action['where'])) {
                return ['valid' => false, 'where' => [], 'error' => 'Invalid where clause: expected an object of column filters.'];
            }

            foreach ($action['where'] as $col => $val) {
                $colStr = (string) $col;
                if (in_array(strtolower($colStr), ['all', '__all'], true)) {
                    if ($val === true || $val === 1 || $val === 'true') {
                        $explicitAll = true;
                        continue;
                    }
                    if ($val === false || $val === 0 || $val === 'false') {
                        continue;
                    }
                    return ['valid' => false, 'where' => [], 'error' => "Invalid boolean value for whole-table flag 'all' in where filter."];
                }

                if (!isset($columns[$colStr])) {
                    return ['valid' => false, 'where' => [], 'error' => "Unknown column '{$colStr}' in where filter. Use actual schema column names only."];
                }

                $normalized = $this->normalizeWhereConditionValue($colStr, $val, $columns[$colStr]);
                if (!$normalized['valid']) {
                    return ['valid' => false, 'where' => [], 'error' => $normalized['error']];
                }
                $where[$colStr] = $normalized['value'];
            }
        }

        if (isset($action['id'])) {
            if (!isset($columns['id'])) {
                return ['valid' => false, 'where' => [], 'error' => "Column 'id' does not exist on this table."];
            }
            if (is_numeric($action['id'])) {
                $where['id'] = (int) $action['id'];
            } elseif (is_string($action['id']) && str_contains($action['id'], ',')) {
                $parsed = $this->parseIdList($action['id']);
                if (empty($parsed)) {
                    return ['valid' => false, 'where' => [], 'error' => "Invalid comma-separated id list '{$action['id']}'."];
                }
                $where['id'] = $parsed;
            }
        }

        if (!empty($action['ids'])) {
            if (!isset($columns['id'])) {
                return ['valid' => false, 'where' => [], 'error' => "Column 'id' does not exist on this table."];
            }
            $parsed = $this->parseIdList($action['ids']);
            if (empty($parsed)) {
                return ['valid' => false, 'where' => [], 'error' => 'Invalid ids filter: expected positive numeric IDs.'];
            }
            $where['id'] = $parsed;
        }

        if ($operation === 'delete' && empty($where) && !empty($action['records']) && is_array($action['records']) && isset($columns['id'])) {
            $recIds = [];
            foreach ($action['records'] as $rec) {
                if (is_array($rec) && isset($rec['id']) && is_numeric($rec['id']) && (int) $rec['id'] > 0) {
                    $recIds[] = (int) $rec['id'];
                } elseif (is_numeric($rec) && (int) $rec > 0) {
                    $recIds[] = (int) $rec;
                }
            }
            $recIds = array_values(array_unique($recIds));
            if (!empty($recIds)) {
                $where['id'] = $recIds;
            }
        }

        if (empty($where)) {
            if ($explicitAll) {
                return ['valid' => true, 'where' => ['__all' => true], 'error' => null];
            }
            return ['valid' => false, 'where' => [], 'error' => ucfirst($operation) . ' requires an explicit non-empty where clause or id/ids filter.'];
        }

        return ['valid' => true, 'where' => $where, 'error' => null];
    }

    /**
     * @return array{valid: bool, value: mixed, error: ?string}
     */
    private function normalizeWhereConditionValue(string $col, mixed $val, array $colMeta = []): array
    {
        $isIdCol = $col === 'id' || str_ends_with($col, '_id');
        $dataType = strtolower((string) ($colMeta['data_type'] ?? 'varchar'));
        $isDateCol = in_array($dataType, ['date', 'datetime', 'timestamp'], true);
        $isDateTimeCol = in_array($dataType, ['datetime', 'timestamp'], true);

        if ($val === null) {
            return ['valid' => true, 'value' => null, 'error' => null];
        }

        // Expand YYYY-MM scalar shorthand on date/datetime/timestamp columns to full month bounds
        if ($isDateCol && is_string($val) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', trim($val), $m)) {
            $start = "{$m[1]}-{$m[2]}-01";
            $endDay = date('t', strtotime($start));
            $end = "{$m[1]}-{$m[2]}-{$endDay}";
            if ($isDateTimeCol) {
                $start .= ' 00:00:00';
                $end .= ' 23:59:59';
            }
            return [
                'valid' => true,
                'value' => [
                    '__ops' => [
                        ['op' => '>=', 'value' => $start],
                        ['op' => '<=', 'value' => $end],
                    ],
                ],
                'error' => null,
            ];
        }

        if (is_string($val) && $isIdCol && str_contains($val, ',')) {
            $parsed = $this->parseIdList($val);
            if (empty($parsed)) {
                return ['valid' => false, 'value' => null, 'error' => "Invalid comma-separated ID list for '{$col}'."];
            }
            return ['valid' => true, 'value' => $parsed, 'error' => null];
        }

        if (!is_array($val)) {
            return ['valid' => true, 'value' => ($isIdCol && is_numeric($val)) ? (int) $val : $val, 'error' => null];
        }

        // Plain list e.g. [1, 2, 3]
        if (array_is_list($val)) {
            if (empty($val)) {
                return ['valid' => false, 'value' => null, 'error' => "Empty list filter for column '{$col}'."];
            }
            if ($isIdCol) {
                $parsed = $this->parseIdList($val);
                if (empty($parsed)) {
                    return ['valid' => false, 'value' => null, 'error' => "Invalid numeric ID list for '{$col}'."];
                }
                return ['valid' => true, 'value' => $parsed, 'error' => null];
            }
            return ['valid' => true, 'value' => array_values($val), 'error' => null];
        }

        // Idempotent round-trip support when Confirm & Execute sends back normalized ['__ops' => [...]]
        if (count($val) === 1 && array_key_exists('__ops', $val) && is_array($val['__ops'])) {
            $revalidatedOps = [];
            foreach ($val['__ops'] as $entry) {
                if (!is_array($entry) || !isset($entry['op'])) {
                    return [
                        'valid' => false,
                        'value' => null,
                        'error' => "Malformed normalized operator entry for column '{$col}'.",
                    ];
                }
                $revalidated = $this->normalizeWhereConditionValue($col, [(string) $entry['op'] => $entry['value'] ?? null], $colMeta);
                if (!$revalidated['valid']) {
                    return $revalidated;
                }
                $normVal = $revalidated['value'];
                if (is_array($normVal) && array_key_exists('__ops', $normVal)) {
                    foreach ($normVal['__ops'] as $subOp) {
                        $revalidatedOps[] = $subOp;
                    }
                } elseif (is_array($normVal)) {
                    $revalidatedOps[] = ['op' => 'in', 'value' => $normVal];
                }
            }
            if (empty($revalidatedOps)) {
                return ['valid' => false, 'value' => null, 'error' => "Empty operator filter for column '{$col}'."];
            }
            return ['valid' => true, 'value' => ['__ops' => $revalidatedOps], 'error' => null];
        }

        // Operator map e.g. {"$gte": "2026-11-01", "$lte": "2026-11-30"}, {"between": [...]}, {"in": [...]}
        $ops = [];
        foreach ($val as $rawOpKey => $opVal) {
            $stripped = ltrim(strtolower(trim((string) $rawOpKey)), '$');
            $normKey = str_replace(['-', ' '], '_', $stripped);

            $canonOp = match ($normKey) {
                '>=', 'gte', 'min', 'from', 'start' => '>=',
                '<=', 'lte', 'max', 'to', 'end' => '<=',
                '>', 'gt' => '>',
                '<', 'lt' => '<',
                '=', 'eq' => '=',
                '!=', '<>', 'ne', 'neq' => '!=',
                'in' => 'in',
                'nin', 'not_in' => 'not_in',
                'between' => 'between',
                'not_between' => 'not_between',
                'like' => 'like',
                'contains' => 'contains',
                'not_like' => 'not_like',
                'is_null', 'null' => 'is_null',
                'is_not_null', 'not_null' => 'is_not_null',
                default => '',
            };

            if ($canonOp === '') {
                return [
                    'valid' => false,
                    'value' => null,
                    'error' => "Unsupported operator '{$rawOpKey}' in where filter for column '{$col}'.",
                ];
            }

            if ($canonOp === 'in' || $canonOp === 'not_in') {
                $list = $isIdCol
                    ? $this->parseIdList($opVal)
                    : (is_array($opVal)
                        ? array_values($opVal)
                        : array_values(array_filter(array_map('trim', explode(',', (string) $opVal)), fn ($x) => $x !== '')));
                if (empty($list)) {
                    return [
                        'valid' => false,
                        'value' => null,
                        'error' => "Operator '{$rawOpKey}' for column '{$col}' requires a non-empty list of values.",
                    ];
                }
                if ($canonOp === 'in' && count($val) === 1) {
                    return ['valid' => true, 'value' => $list, 'error' => null];
                }
                $ops[] = ['op' => $canonOp, 'value' => $list];
                continue;
            }

            if ($canonOp === 'between' || $canonOp === 'not_between') {
                $bounds = is_array($opVal)
                    ? array_values($opVal)
                    : array_map('trim', explode(',', (string) $opVal));
                if (count($bounds) !== 2 || !is_scalar($bounds[0]) || !is_scalar($bounds[1]) || (string) $bounds[0] === '' || (string) $bounds[1] === '') {
                    return [
                        'valid' => false,
                        'value' => null,
                        'error' => "Operator '{$rawOpKey}' for column '{$col}' requires exactly 2 boundary values.",
                    ];
                }
                if ($isDateTimeCol && is_string($bounds[1]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($bounds[1]))) {
                    $bounds[1] = trim($bounds[1]) . ' 23:59:59';
                }
                $ops[] = ['op' => $canonOp, 'value' => [$bounds[0], $bounds[1]]];
                continue;
            }

            if ($canonOp === 'contains') {
                $pattern = (string) $opVal;
                if (!str_contains($pattern, '%')) {
                    $pattern = '%' . $pattern . '%';
                }
                $ops[] = ['op' => 'like', 'value' => $pattern];
                continue;
            }

            if ($canonOp === '<=' && $isDateTimeCol && is_string($opVal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($opVal))) {
                $opVal = trim($opVal) . ' 23:59:59';
            }

            $ops[] = ['op' => $canonOp, 'value' => $opVal];
        }

        if (empty($ops)) {
            return ['valid' => false, 'value' => null, 'error' => "Empty operator filter for column '{$col}'."];
        }

        return ['valid' => true, 'value' => ['__ops' => $ops], 'error' => null];
    }

    /**
     * @return array<int, int>
     */
    private function parseIdList(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($items as $item) {
            $trimmed = is_scalar($item) ? trim((string) $item) : '';
            if ($trimmed !== '' && is_numeric($trimmed) && (int) $trimmed > 0) {
                $ids[] = (int) $trimmed;
            }
        }

        return array_values(array_unique($ids));
    }

    private function buildWhereQuery(string $table, array $where, bool $hasSoftDeletes)
    {
        $query = DB::table($table);
        if ($hasSoftDeletes) {
            $query->whereNull('deleted_at');
        }

        foreach ($where as $col => $val) {
            if ($col === '__all') {
                continue;
            }

            if (is_array($val) && array_key_exists('__ops', $val)) {
                foreach ($val['__ops'] as $entry) {
                    $op = $entry['op'] ?? '';
                    $opVal = $entry['value'] ?? null;
                    switch ($op) {
                        case 'in':
                            if (empty($opVal) || !is_array($opVal)) {
                                $query->whereRaw('1 = 0');
                            } else {
                                $query->whereIn($col, $opVal);
                            }
                            break;
                        case 'not_in':
                            if (!empty($opVal) && is_array($opVal)) {
                                $query->whereNotIn($col, $opVal);
                            }
                            break;
                        case 'between':
                            $query->whereBetween($col, [$opVal[0], $opVal[1]]);
                            break;
                        case 'not_between':
                            $query->whereNotBetween($col, [$opVal[0], $opVal[1]]);
                            break;
                        case 'is_null':
                            ($opVal === false || $opVal === 0 || $opVal === 'false')
                                ? $query->whereNotNull($col)
                                : $query->whereNull($col);
                            break;
                        case 'is_not_null':
                            ($opVal === false || $opVal === 0 || $opVal === 'false')
                                ? $query->whereNull($col)
                                : $query->whereNotNull($col);
                            break;
                        case '=':
                            $opVal === null ? $query->whereNull($col) : $query->where($col, '=', $opVal);
                            break;
                        case '!=':
                            $opVal === null ? $query->whereNotNull($col) : $query->where($col, '!=', $opVal);
                            break;
                        case '>':
                            $query->where($col, '>', $opVal);
                            break;
                        case '>=':
                            $query->where($col, '>=', $opVal);
                            break;
                        case '<':
                            $query->where($col, '<', $opVal);
                            break;
                        case '<=':
                            $query->where($col, '<=', $opVal);
                            break;
                        case 'like':
                            $query->where($col, 'like', (string) $opVal);
                            break;
                        case 'not_like':
                            $query->where($col, 'not like', (string) $opVal);
                            break;
                    }
                }
            } elseif (is_array($val)) {
                if (empty($val)) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn($col, array_values($val));
                }
            } elseif ($val === null) {
                $query->whereNull($col);
            } else {
                $query->where($col, $val);
            }
        }

        return $query;
    }

    private function sanitizeRecordForBroadcast(array $row): array
    {
        foreach (self::SENSITIVE_COLUMNS as $sensitive) {
            unset($row[$sensitive]);
        }
        return $row;
    }

    /**
     * Resolve exact table names, Laravel Model class names, camelCase/PascalCase names,
     * plural/singular forms, domain ERP aliases, and bounded typos (levenshtein <= 3)
     * into a canonical database table name.
     */
    public function resolveTableName(string $tableOrModel): string
    {
        $input = trim($tableOrModel, " \t\n\r\0\x0B`'\"");
        if ($input === '') {
            return '';
        }

        // Strip Eloquent namespace prefix if supplied (e.g. App\Models\DetailCharge)
        if (str_contains($input, '\\')) {
            $parts = explode('\\', $input);
            $input = trim((string) end($parts));
        }

        $normalizedSep = strtolower(preg_replace('/[\s\-]+/', '_', $input) ?? $input);
        $normalizedSep = preg_replace('/_+/', '_', trim($normalizedSep, '_')) ?? $normalizedSep;

        if (isset(self::TABLE_REGISTRY[$normalizedSep]) || in_array($normalizedSep, self::SUPER_ADMIN_ONLY_TABLES, true) || in_array($normalizedSep, self::BLOCKED_TABLES, true) || Schema::hasTable($normalizedSep)) {
            return $normalizedSep;
        }

        $domainAliases = [
            'charge_article' => 'detail_charges',
            'charge_articles' => 'detail_charges',
            'article_charge' => 'detail_charges',
            'articles_charge' => 'detail_charges',
            'charge_line' => 'detail_charges',
            'charge_lines' => 'detail_charges',
            'detail_charge' => 'detail_charges',
            'details_charge' => 'detail_charges',
            'detailcharge' => 'detail_charges',
            'detailcharges' => 'detail_charges',
            'production_article' => 'detail_productions',
            'production_articles' => 'detail_productions',
            'article_production' => 'detail_productions',
            'detail_production' => 'detail_productions',
            'detailproduction' => 'detail_productions',
            'shipping_article' => 'detail_shippings',
            'shipping_articles' => 'detail_shippings',
            'article_shipping' => 'detail_shippings',
            'detail_shipping' => 'detail_shippings',
            'detailshipping' => 'detail_shippings',
            'inventory_article' => 'detail_inventories',
            'inventory_articles' => 'detail_inventories',
            'detail_inventory' => 'detail_inventories',
            'detail_warehouse_transfer' => 'detail_warehouse_transfers',
            'transfer_article' => 'detail_warehouse_transfers',
            'forntight_activities' => 'fortnight_activities',
            'fornight_activities' => 'fortnight_activities',
            'fortnight_activity' => 'fortnight_activities',
            'forntight_activity' => 'fortnight_activities',
            'fornight_activity' => 'fortnight_activities',
            'fortnight' => 'fortnight_activities',
            'fortnights' => 'fortnight_activities',
            'quinzaine' => 'fortnight_activities',
            'quinzaines' => 'fortnight_activities',
            'quincena' => 'fortnight_activities',
            'quincenas' => 'fortnight_activities',
            'pointage' => 'fortnight_activities',
            'pointages' => 'fortnight_activities',
            'guano_production_types' => 'guano_types',
            'guano_production_type' => 'guano_types',
            'guano' => 'guano_types',
            'banks' => 'bank_names',
            'bank' => 'bank_names',
            'workers' => 'workforces',
            'worker' => 'workforces',
            'employees' => 'workforces',
            'employee' => 'workforces',
            'ouvriers' => 'workforces',
            'ouvrier' => 'workforces',
            'caporal' => 'corporals',
            'caporaux' => 'corporals',
            'wire_transfer' => 'order_transfers',
            'wire_transfers' => 'order_transfers',
            'virement' => 'order_transfers',
            'virements' => 'order_transfers',
            'fixed_charge' => 'static_charges',
            'fixed_charges' => 'static_charges',
            'stock_balance' => 'warehouse_balances',
            'stock_balances' => 'warehouse_balances',
        ];

        if (isset($domainAliases[$normalizedSep])) {
            return $domainAliases[$normalizedSep];
        }

        // Map PascalCase/camelCase model names (e.g. Charge, SupplierInvoice, StaticCharge) -> table name
        foreach (self::TABLE_REGISTRY as $table => $cfg) {
            if (strcasecmp($cfg['model'], $input) === 0) {
                return $table;
            }
        }

        // Convert camelCase/PascalCase to snake_case (e.g. forntightActivities -> forntight_activities)
        $snakeRaw = preg_replace('/(?<!^)[A-Z]/', '_$0', preg_replace('/[\s\-]+/', '_', $input) ?? $input) ?? $input;
        $snake = strtolower(preg_replace('/_+/', '_', trim($snakeRaw, '_')) ?? $snakeRaw);

        if (isset($domainAliases[$snake])) {
            return $domainAliases[$snake];
        }

        $candidates = [$snake, $snake . 's', $snake . 'es'];
        if (str_ends_with($snake, 'y') && strlen($snake) > 1) {
            $candidates[] = substr($snake, 0, -1) . 'ies';
        }
        if (str_ends_with($snake, 'ies') && strlen($snake) > 3) {
            $candidates[] = substr($snake, 0, -3) . 'y';
        }
        if (str_ends_with($snake, 's') && strlen($snake) > 1) {
            $candidates[] = substr($snake, 0, -1);
        }

        foreach (array_unique($candidates) as $candidate) {
            if (isset($domainAliases[$candidate])) {
                return $domainAliases[$candidate];
            }
            if (isset(self::TABLE_REGISTRY[$candidate]) || in_array($candidate, self::SUPER_ADMIN_ONLY_TABLES, true) || Schema::hasTable($candidate)) {
                return $candidate;
            }
        }

        // Bounded fuzzy matching (levenshtein <= 3) against known writeable + super-admin tables
        $probeLen = strlen($snake);
        if ($probeLen >= 4) {
            $maxDist = $probeLen >= 9 ? 3 : ($probeLen >= 6 ? 2 : 1);
            $knownTables = array_values(array_unique(array_merge(
                array_keys(self::TABLE_REGISTRY),
                self::SUPER_ADMIN_ONLY_TABLES
            )));
            $probeVariants = array_values(array_unique(array_filter([
                $snake,
                $snake . 's',
                str_ends_with($snake, 'y') ? substr($snake, 0, -1) . 'ies' : null,
            ])));

            $bestDist = $maxDist + 1;
            $bestMatches = [];

            foreach ($knownTables as $known) {
                $minTableDist = $maxDist + 1;
                foreach ($probeVariants as $probe) {
                    if (abs(strlen($probe) - strlen($known)) > $maxDist) {
                        continue;
                    }
                    $dist = levenshtein($probe, $known);
                    if ($dist < $minTableDist) {
                        $minTableDist = $dist;
                    }
                }

                if ($minTableDist <= $maxDist) {
                    if ($minTableDist < $bestDist) {
                        $bestDist = $minTableDist;
                        $bestMatches = [$known];
                    } elseif ($minTableDist === $bestDist) {
                        $bestMatches[] = $known;
                    }
                }
            }

            if (count($bestMatches) === 1) {
                return $bestMatches[0];
            }
        }

        return $snake !== '' ? $snake : $normalizedSep;
    }

    private function resolveTableConfig(string $table, User $user): ?array
    {
        if (isset(self::TABLE_REGISTRY[$table])) {
            return self::TABLE_REGISTRY[$table];
        }

        if (in_array($table, self::SUPER_ADMIN_ONLY_TABLES, true) && $user->isSuperAdmin()) {
            $model = str_replace(' ', '', ucwords(str_replace('_', ' ', rtrim($table, 's'))));
            return [
                'model' => $model,
                'permission_module' => null,
                'ai_keys' => [$model],
                'json_columns' => [],
                'summary_columns' => ['id'],
            ];
        }

        return null;
    }

    private function getAllKnownTableConfigs(User $user): array
    {
        $configs = self::TABLE_REGISTRY;
        if ($user->isSuperAdmin()) {
            foreach (self::SUPER_ADMIN_ONLY_TABLES as $t) {
                $configs[$t] = $this->resolveTableConfig($t, $user);
            }
        }
        return $configs;
    }

    private function inspectMySqlInformationSchema(): array
    {
        $columns = DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY, EXTRA, COLUMN_COMMENT '
            . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION'
        );

        $fks = DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, CONSTRAINT_NAME '
            . 'FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL '
            . 'ORDER BY TABLE_NAME, COLUMN_NAME'
        );

        $uniqueRows = DB::select(
            "SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS "
            . "WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0 AND INDEX_NAME != 'PRIMARY' "
            . 'ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
        );

        $tableMetaRows = DB::select(
            'SELECT TABLE_NAME, TABLE_COMMENT, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
        );

        $tables = [];
        foreach ($tableMetaRows as $tm) {
            $tName = $tm->TABLE_NAME;
            $tables[$tName] = [
                'comment' => $tm->TABLE_COMMENT ?? '',
                'approx_rows' => (int) ($tm->TABLE_ROWS ?? 0),
                'columns' => [],
                'foreign_keys' => [],
                'unique_indexes' => [],
            ];
        }

        foreach ($columns as $col) {
            $tName = $col->TABLE_NAME;
            if (!isset($tables[$tName])) {
                $tables[$tName] = [
                    'comment' => '',
                    'approx_rows' => 0,
                    'columns' => [],
                    'foreign_keys' => [],
                    'unique_indexes' => [],
                ];
            }
            $parsedMeta = $this->parseColumnTypeMetadata((string) $col->COLUMN_TYPE, (string) $col->DATA_TYPE);
            $tables[$tName]['columns'][$col->COLUMN_NAME] = array_merge([
                'name' => $col->COLUMN_NAME,
                'column_type' => $col->COLUMN_TYPE,
                'data_type' => $col->DATA_TYPE,
                'nullable' => strtoupper((string) $col->IS_NULLABLE) === 'YES',
                'default' => $col->COLUMN_DEFAULT,
                'key' => $col->COLUMN_KEY,
                'is_primary' => $col->COLUMN_KEY === 'PRI',
                'auto_increment' => str_contains(strtolower((string) $col->EXTRA), 'auto_increment'),
                'comment' => $col->COLUMN_COMMENT ?? '',
            ], $parsedMeta);
        }

        foreach ($uniqueRows as $u) {
            if (isset($tables[$u->TABLE_NAME])) {
                $tables[$u->TABLE_NAME]['unique_indexes'][$u->INDEX_NAME][] = $u->COLUMN_NAME;
            }
        }

        $allForeignKeys = [];
        foreach ($fks as $fk) {
            $entry = [
                'table' => $fk->TABLE_NAME,
                'column' => $fk->COLUMN_NAME,
                'referenced_table' => $fk->REFERENCED_TABLE_NAME,
                'referenced_column' => $fk->REFERENCED_COLUMN_NAME,
                'constraint' => $fk->CONSTRAINT_NAME,
            ];
            $allForeignKeys[] = $entry;
            if (isset($tables[$fk->TABLE_NAME])) {
                $tables[$fk->TABLE_NAME]['foreign_keys'][] = $entry;
            }
        }

        return [
            'driver' => DB::getDriverName(),
            'database' => DB::getDatabaseName(),
            'tables' => $tables,
            'foreign_keys' => $allForeignKeys,
            'relationships' => $this->getEloquentRelationshipsMap(),
        ];
    }

    private function inspectSqliteSchema(): array
    {
        $tableRows = DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        $tables = [];
        $allForeignKeys = [];

        foreach ($tableRows as $tRow) {
            $tName = $tRow->name;
            $createSql = (string) ($tRow->sql ?? '');

            // Extract enum values compiled by Laravel SQLite grammar: check ("col" in ('Q1', 'Q2'))
            $sqliteEnums = [];
            if ($createSql !== '' && preg_match_all('/check\s*\(\s*["`\[]?([a-zA-Z0-9_]+)["`\]]?\s+in\s*\(([^)]+)\)\s*\)/i', $createSql, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    if (preg_match_all("/'((?:[^']|'')*)'/", $m[2], $valMatches)) {
                        $sqliteEnums[$m[1]] = array_map(fn ($v) => str_replace("''", "'", $v), $valMatches[1]);
                    }
                }
            }

            $colRows = DB::select("PRAGMA table_info(\"{$tName}\")");
            $cols = [];
            foreach ($colRows as $c) {
                $rawType = strtolower((string) ($c->type ?? 'text'));
                $dataType = preg_replace('/\(.*\)/', '', $rawType);
                $isPk = (int) ($c->pk ?? 0) > 0;
                $overrideEnums = $sqliteEnums[$c->name] ?? null;
                $parsedMeta = $this->parseColumnTypeMetadata($rawType, $overrideEnums ? 'enum' : $dataType, $overrideEnums);
                $colTypeDisplay = $overrideEnums
                    ? "enum('" . implode("','", $overrideEnums) . "')"
                    : $rawType;

                $cols[$c->name] = array_merge([
                    'name' => $c->name,
                    'column_type' => $colTypeDisplay,
                    'data_type' => $overrideEnums ? 'enum' : $dataType,
                    'nullable' => ((int) ($c->notnull ?? 0) === 0) && !$isPk,
                    'default' => $c->dflt_value,
                    'key' => $isPk ? 'PRI' : '',
                    'is_primary' => $isPk,
                    'auto_increment' => $isPk && str_contains($rawType, 'int'),
                    'comment' => '',
                ], $parsedMeta);
            }

            $uniqueIndexes = [];
            $idxRows = DB::select("PRAGMA index_list(\"{$tName}\")");
            foreach ($idxRows as $idx) {
                if ((int) ($idx->unique ?? 0) === 1 && ($idx->origin ?? '') !== 'pk') {
                    $idxName = (string) $idx->name;
                    $idxInfo = DB::select("PRAGMA index_info(\"{$idxName}\")");
                    $idxCols = [];
                    foreach ($idxInfo as $infoCol) {
                        if (!empty($infoCol->name)) {
                            $idxCols[] = (string) $infoCol->name;
                        }
                    }
                    if (!empty($idxCols)) {
                        $uniqueIndexes[$idxName] = $idxCols;
                    }
                }
            }

            $fkRows = DB::select("PRAGMA foreign_key_list(\"{$tName}\")");
            $tableFks = [];
            foreach ($fkRows as $fk) {
                $entry = [
                    'table' => $tName,
                    'column' => $fk->from,
                    'referenced_table' => $fk->table,
                    'referenced_column' => $fk->to,
                    'constraint' => "fk_{$tName}_{$fk->from}",
                ];
                $tableFks[] = $entry;
                $allForeignKeys[] = $entry;
            }

            $tables[$tName] = [
                'comment' => '',
                'approx_rows' => 0,
                'columns' => $cols,
                'foreign_keys' => $tableFks,
                'unique_indexes' => $uniqueIndexes,
            ];
        }

        return [
            'driver' => 'sqlite',
            'database' => DB::getDatabaseName(),
            'tables' => $tables,
            'foreign_keys' => $allForeignKeys,
            'relationships' => $this->getEloquentRelationshipsMap(),
        ];
    }

    /**
     * Parse structured constraints (enum values, max varchar length, unsigned, decimal precision/scale)
     * from SQL COLUMN_TYPE or SQLite type definitions.
     *
     * @return array{
     *   enum_values: ?array<int, string>,
     *   max_length: ?int,
     *   unsigned: bool,
     *   numeric_precision: ?int,
     *   numeric_scale: ?int
     * }
     */
    private function parseColumnTypeMetadata(string $columnType, string $dataType, ?array $overrideEnums = null): array
    {
        $enumValues = $overrideEnums;
        if ($enumValues === null && preg_match('/^enum\s*\((.*)\)$/i', trim($columnType), $m)) {
            if (preg_match_all("/'((?:\\\\.|''|[^'])*)'/", $m[1], $valMatches)) {
                $enumValues = array_map(
                    fn ($v) => str_replace(["''", "\\'"], ["'", "'"], $v),
                    $valMatches[1]
                );
            }
        }

        $maxLength = null;
        if (in_array(strtolower($dataType), ['varchar', 'char'], true) && preg_match('/\((\d+)\)/', $columnType, $mLen)) {
            $maxLength = (int) $mLen[1];
        }

        $precision = null;
        $scale = null;
        if (in_array(strtolower($dataType), ['decimal', 'numeric'], true) && preg_match('/\((\d+)\s*,\s*(\d+)\)/', $columnType, $mDec)) {
            $precision = (int) $mDec[1];
            $scale = (int) $mDec[2];
        }

        $unsigned = str_contains(strtolower($columnType), 'unsigned');

        return [
            'enum_values' => $enumValues,
            'max_length' => $maxLength,
            'unsigned' => $unsigned,
            'numeric_precision' => $precision,
            'numeric_scale' => $scale,
        ];
    }

    private function schemaCacheKey(): string
    {
        return 'ai_assistant_db_schema_v2_' . DB::getDriverName() . '_' . md5((string) DB::getDatabaseName());
    }

    /**
     * Strip SQL comments outside quoted literals and ensure polymorphic Model strings use escaped backslashes.
     */
    private function stripCommentsAndNormalizeLiterals(string $sql): string
    {
        $len = strlen($sql);
        $out = '';
        $inQuote = null;
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($inQuote !== null) {
                $out .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $out .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === $inQuote) {
                    if ($next === $inQuote) {
                        $out .= $next;
                        $i += 2;
                        continue;
                    }
                    $inQuote = null;
                }
                $i++;
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $inQuote = $ch;
                $out .= $ch;
                $i++;
                continue;
            }

            // Line comments: -- ... or # ...
            if (($ch === '-' && $next === '-') || $ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= ' ';
                continue;
            }

            // Block comments: /* ... */
            if ($ch === '/' && $next === '*') {
                $i += 2;
                while ($i < $len - 1 && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i += 2;
                $out .= ' ';
                continue;
            }

            $out .= $ch;
            $i++;
        }

        // Fix unescaped App\Models\... inside SQL strings to App\\Models\\...
        return preg_replace("/(?<!\\\\)App\\\\Models\\\\([A-Za-z0-9_]+)/", 'App\\\\Models\\\\$1', $out) ?? $out;
    }

    private function maskStringLiterals(string $sql): string
    {
        return preg_replace("/'(?:\\\\.|''|[^'])*'|\"(?:\\\\.|\"\"|[^\"])*\"/", "''", $sql) ?? $sql;
    }
}
