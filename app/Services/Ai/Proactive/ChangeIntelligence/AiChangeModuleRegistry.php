<?php

namespace App\Services\Ai\Proactive\ChangeIntelligence;

use Illuminate\Support\Str;

/**
 * Authoritative Domain Module Registry for Stage 6 Real-Time Change Intelligence.
 *
 * Maps ERP database tables and Eloquent model basenames to:
 *  - module key
 *  - exact Role.php RBAC view permission arrays (OR semantics)
 *  - strict per-table allowlisted operational/audit columns
 *  - record/warehouse/partner scope columns for isolation checks
 *  - ERP frontend deep-link route
 *  - sensitivity classification & financial/stock/security flags
 *
 * Also maintains the strict exclusion list of internal, AI, notification, session,
 * job, cache, and push tables that must NEVER be evaluated (preventing feedback loops).
 */
class AiChangeModuleRegistry
{
    /**
     * System, AI, notification, audit, push, and queue tables excluded from change evaluation.
     *
     * @var array<int, string>
     */
    public const EXCLUDED_TABLES = [
        'ai_triggers',
        'ai_trigger_logs',
        'ai_conversations',
        'ai_messages',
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
        'notifications',
        'audit_logs',
        'push_subscriptions',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
        'password_resets',
        'password_reset_tokens',
        'password_reset_logs',
        'personal_access_tokens',
        'chat_messages',
        'chat_conversations',
        'websockets_statistics_entries',
        'accounting_accounts',
        'accounting_journals',
        'accounting_account_mappings',
        'accounting_entry_sequences',
        'accounting_entries',
        'accounting_fec_settings',
        'accounting_fec_exports',
    ];

    /**
     * Explicit Eloquent model basename -> table name mapping.
     *
     * @var array<string, string>
     */
    private const MODEL_TO_TABLE = [
        'Charge' => 'charges',
        'DetailCharge' => 'detail_charges',
        'ChargeCategory' => 'charge_categories',
        'DetailChargeCategory' => 'detail_charge_categories',
        'StaticCharge' => 'static_charges',
        'Production' => 'productions',
        'DetailProduction' => 'detail_productions',
        'ProductionCategory' => 'production_categories',
        'DetailProductionCategory' => 'detail_production_categories',
        'Formula' => 'formulas',
        'QualityControl' => 'quality_controls',
        'QualityControlItem' => 'quality_control_items',
        'QualityParameter' => 'quality_parameters',
        'QualityTemplate' => 'quality_templates',
        'QualitySetting' => 'quality_settings',
        'Shipping' => 'shippings',
        'DetailShipping' => 'detail_shippings',
        'ShippingCategory' => 'shipping_categories',
        'DetailShippingCategory' => 'detail_shipping_categories',
        'Warehouse' => 'warehouses',
        'WarehouseBalance' => 'warehouse_balances',
        'WarehouseBalanceOperation' => 'warehouse_balance_operations',
        'WarehouseCategory' => 'warehouse_categories',
        'WarehouseStockReset' => 'warehouse_stock_resets',
        'SejourRate' => 'sejour_rates',
        'StorageInvoice' => 'storage_invoices',
        'StorageInvoiceLine' => 'storage_invoice_lines',
        'WarehouseTransfer' => 'warehouse_transfers',
        'DetailWarehouseTransfer' => 'detail_warehouse_transfers',
        'WarehouseTransferCategory' => 'warehouse_transfer_categories',
        'Inventory' => 'inventories',
        'DetailInventory' => 'detail_inventories',
        'DetailInventoryCategory' => 'detail_inventory_categories',
        'SparePart' => 'spare_parts',
        'SparePartCategory' => 'spare_part_categories',
        'SparePartMovement' => 'spare_part_movements',
        'SparePartInvoiceItem' => 'spare_part_invoice_items',
        'ClientInvoice' => 'client_invoices',
        'ClientPayment' => 'client_payments',
        'ClientFiscalYearClosing' => 'client_fiscal_year_closings',
        'ClientFiscalYearClosingLine' => 'client_fiscal_year_closing_lines',
        'SupplierInvoice' => 'supplier_invoices',
        'SupplierPayment' => 'supplier_payments',
        'SupplierPaymentOrder' => 'supplier_payment_orders',
        'SupplierPaymentOrderInvoice' => 'supplier_payment_order_invoices',
        'FiscalYearClosing' => 'fiscal_year_closings',
        'FiscalYearClosingLine' => 'fiscal_year_closing_lines',
        'RapportANouveau' => 'rapport_a_nouveaus',
        'ProfitAndLossAccount' => 'profit_and_loss_accounts',
        'OrderTransfer' => 'order_transfers',
        'OrderTransferBeneficiary' => 'order_transfer_beneficiaries',
        'Workforce' => 'workforces',
        'WorkforceMovement' => 'workforce_movements',
        'WorkforceFortnightPayment' => 'workforce_fortnight_payments',
        'FortnightActivity' => 'fortnight_activities',
        'FortnightSetting' => 'fortnight_settings',
        'Corporal' => 'corporals',
        'Team' => 'teams',
        'Section' => 'sections',
        'Client' => 'clients',
        'Supplier' => 'suppliers',
        'MergedProvider' => 'merged_providers',
        'User' => 'users',
        'Role' => 'roles',
        'CompanySetting' => 'company_settings',
        'InvoiceLayoutSetting' => 'invoice_layout_settings',
        'CostConfiguration' => 'cost_configurations',
        'FishType' => 'fish_types',
        'FishFamily' => 'fish_families',
        'FishProcessType' => 'fish_process_types',
        'FishTypeWap' => 'fish_type_waps',
        'GuanoType' => 'guano_types',
        'PackageType' => 'package_types',
        'PackageTypeComponent' => 'package_type_components',
        'PackageTypeStock' => 'package_type_stocks',
        'PackageSecondaryConfig' => 'package_secondary_configs',
        'Fishery' => 'fisheries',
        'Ship' => 'ships',
        'Origin' => 'origins',
        'Truck' => 'trucks',
        'BankName' => 'bank_names',
        'CustomChart' => 'custom_charts',
        'CustomChartSeries' => 'custom_chart_series',
        'RecordIssue' => 'record_issues',
    ];

    /**
     * Authoritative per-table metadata registry.
     *
     * Every permission string MUST exist in App\Models\Role::allPermissionKeys().
     * Every allowlisted column MUST exclude passwords, tokens, secrets, IBAN/RIB, phones, emails, CIN/CNI/CNSS.
     *
     * @var array<string, array<string, mixed>>
     */
    private const TABLE_REGISTRY = [
        // ──────────────────────────────────────────────────────────────────
        // CHARGES
        // ──────────────────────────────────────────────────────────────────
        'charges' => [
            'model_name' => 'Charge',
            'module' => 'charges',
            'permissions' => ['charges.view'],
            'allowlisted_fields' => [
                'id', 'date', 'total_price', 'tva_rate', 'tva_amount', 'total_ttc',
                'total_weight', 'charge_category_id', 'reception_tracking_number',
                'tracking_onp_numbers', 'fishery_id', 'ship_id', 'origin_id',
                'description', 'supplier_id', 'allow_invoice', 'invoice_id',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['supplier_id'],
            'target_route' => '/charges/list_charge',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_charges' => [
            'model_name' => 'DetailCharge',
            'module' => 'charges',
            'permissions' => ['charges.view'],
            'allowlisted_fields' => [
                'id', 'charge_id', 'detail_charge_category_id', 'article_description',
                'stockable_type', 'stockable_id', 'weight', 'unit_price', 'total_price',
                'weight_invoice', 'package_type_id', 'nbr_box', 'warehouse_id',
                'warehouse_operation', 'truck_id', 'supplier_id',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id', 'supplier_id'],
            'target_route' => '/charges/list_charge',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'charges',
        ],

        // ──────────────────────────────────────────────────────────────────
        // PRODUCTIONS & QUALITY CONTROL
        // ──────────────────────────────────────────────────────────────────
        'productions' => [
            'model_name' => 'Production',
            'module' => 'productions',
            'permissions' => ['production.view'],
            'allowlisted_fields' => [
                'id', 'date', 'total_price', 'total_secondary_packaging_cost', 'total_weight',
                'fresh_reception_weight', 'frozen_production_weight', 'guano_production_weight',
                'equilibrium', 'equilibrium_status', 'production_category_id',
                'reception_tracking_number', 'description', 'tracking_onp_numbers',
                'production_tracking_number', 'production_type', 'fishery_id', 'ship_id',
                'origin_id', 'charge_id', 'supplier_id', 'client_id', 'allow_invoice',
                'supplier_invoice_id', 'client_invoice_id',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['supplier_id', 'client_id'],
            'target_route' => '/production/list',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_productions' => [
            'model_name' => 'DetailProduction',
            'module' => 'productions',
            'permissions' => ['production.view'],
            'allowlisted_fields' => [
                'id', 'production_id', 'detail_production_category_id', 'article_description',
                'stockable_type', 'stockable_id', 'weight', 'unit_price', 'total_price',
                'secondary_packaging_cost', 'package_type_id', 'nbr_box', 'warehouse_id',
                'warehouse_operation', 'truck_id',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/production/list',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'productions',
        ],
        'quality_controls' => [
            'model_name' => 'QualityControl',
            'module' => 'quality_control',
            'permissions' => ['quality_control.view', 'production.view'],
            'allowlisted_fields' => [
                'id', 'reference_code', 'source_type', 'production_id', 'charge_id', 'shipping_id',
                'quality_template_id', 'lot_id', 'species', 'quantity_kg', 'catch_date',
                'storage_type', 'inspection_type', 'inspector_name', 'inspection_date',
                'temperature', 'overall_grade', 'decision', 'conformity_status', 'conformity_score',
                'evaluated_params_count', 'failed_params_count', 'warning_params_count',
                'critical_failed', 'notes', 'corrective_action',
                'reinspection_required', 'approved_by', 'approval_status', 'approved_at', 'created_by',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/quality-control',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'productions',
        ],
        'quality_control_items' => [
            'model_name' => 'QualityControlItem',
            'module' => 'quality_control',
            'permissions' => ['quality_control.view', 'production.view'],
            'allowlisted_fields' => [
                'id', 'quality_control_id', 'quality_parameter_id', 'parameter_code',
                'parameter_type', 'check_name', 'result', 'status', 'is_critical_breach',
                'value', 'numeric_value', 'boolean_value', 'unit', 'display_order', 'notes',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/quality-control',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => 'quality_controls',
        ],
        'quality_parameters' => [
            'model_name' => 'QualityParameter',
            'module' => 'settings',
            'permissions' => ['settings.quality', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'code', 'category', 'name_fr', 'name_en', 'name_es', 'input_type',
                'unit', 'min_value', 'max_value', 'warning_min', 'warning_max', 'target_value',
                'is_active', 'is_required', 'is_critical', 'is_system', 'weight_score',
                'display_order', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/quality-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'quality_templates' => [
            'model_name' => 'QualityTemplate',
            'module' => 'settings',
            'permissions' => ['settings.quality', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'code', 'name_fr', 'name_en', 'name_es', 'source_module',
                'storage_type', 'default_inspection_type', 'is_default', 'is_active',
                'is_system', 'display_order', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/quality-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'quality_settings' => [
            'model_name' => 'QualitySetting',
            'module' => 'settings',
            'permissions' => ['settings.quality', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'enable_qc_on_productions', 'enable_qc_on_charges', 'enable_qc_on_shippings',
                'auto_evaluate_decision', 'evaluation_mode', 'auto_reject_on_critical_fail',
                'auto_reject_on_non_admis', 'auto_reinspection_on_warning', 'min_pass_score_percent',
                'min_warning_score_percent', 'fresh_temp_min', 'fresh_temp_max',
                'frozen_temp_min', 'frozen_temp_max', 'lock_production_on_approved_qc',
                'reference_prefix', 'regulatory_standard_label', 'updated_by',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/quality-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],

        // ──────────────────────────────────────────────────────────────────
        // SHIPPINGS / SALES
        // ──────────────────────────────────────────────────────────────────
        'shippings' => [
            'model_name' => 'Shipping',
            'module' => 'shippings',
            'permissions' => ['shippings.view'],
            'allowlisted_fields' => [
                'id', 'date', 'total_price', 'tva_rate', 'tva_amount', 'total_ttc',
                'total_weight', 'shipping_category_id', 'shipping_tracking_number',
                'tracking_onp_numbers', 'description', 'fishery_id', 'ship_id',
                'origin_id', 'direction', 'client_id', 'allow_invoice', 'invoice_id',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['client_id'],
            'target_route' => '/shippings/list_shipping',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_shippings' => [
            'model_name' => 'DetailShipping',
            'module' => 'shippings',
            'permissions' => ['shippings.view'],
            'allowlisted_fields' => [
                'id', 'shipping_id', 'detail_shipping_category_id', 'article_description',
                'stockable_type', 'stockable_id', 'weight', 'unit_price', 'total_price',
                'package_type_id', 'nbr_box', 'warehouse_id', 'warehouse_operation',
                'truck_id', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/shippings/list_shipping',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'shippings',
        ],

        // ──────────────────────────────────────────────────────────────────
        // WAREHOUSES, STOCK BALANCES, TRANSFERS & INVENTORIES
        // ──────────────────────────────────────────────────────────────────
        'warehouses' => [
            'model_name' => 'Warehouse',
            'module' => 'warehouses',
            'permissions' => ['warehouses.view'],
            'allowlisted_fields' => [
                'id', 'name', 'description', 'warehouse_category_id', 'warehouse_type',
                'stock_type', 'client_id', 'supplier_id', 'has_sejour',
                'operation_service_fee', 'wap_days', 'wap_sells_count',
                'is_allow_price', 'allow_production_effect', 'total_weight',
                'is_carton_source', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_type', 'stock_type', 'client_id', 'supplier_id'],
            'target_route' => '/warehouses/company',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'warehouse_balances' => [
            'model_name' => 'WarehouseBalance',
            'module' => 'warehouses',
            'permissions' => ['warehouses.view'],
            'allowlisted_fields' => [
                'id', 'warehouse_id', 'stockable_type', 'stockable_id',
                'reception_tracking_number', 'warehouse_operation', 'date',
                'total_weight', 'remaining_weight', 'total_price', 'unit_price',
                'package_count', 'package_type_id', 'supplier_name', 'origin_name',
                'fishery_name', 'client_name', 'source_type', 'source_id',
                'is_finished', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/warehouses/company',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'warehouses',
        ],
        'warehouse_balance_operations' => [
            'model_name' => 'WarehouseBalanceOperation',
            'module' => 'warehouses',
            'permissions' => ['warehouses.view'],
            'allowlisted_fields' => [
                'id', 'warehouse_balance_id', 'date', 'weight', 'unit_price',
                'total_price', 'wap_override', 'package_count', 'source_type',
                'source_id', 'client_name', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/warehouses/company',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'warehouse_balances',
        ],
        'warehouse_stock_resets' => [
            'model_name' => 'WarehouseStockReset',
            'module' => 'warehouses',
            'permissions' => ['warehouses.view', 'inventory.view'],
            'allowlisted_fields' => [
                'id', 'warehouse_id', 'reset_date', 'reason', 'created_by',
                'total_weight_cleared', 'total_price_cleared', 'articles_count',
                'balances_affected_count', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/inventory/list',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'sejour_rates' => [
            'model_name' => 'SejourRate',
            'module' => 'warehouses',
            'permissions' => ['warehouses.sejour_rates', 'warehouses.view'],
            'allowlisted_fields' => [
                'id', 'warehouse_id', 'start_date', 'end_date',
                'daily_rate_per_kg', 'service_unit_price', 'weight_unit',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/warehouses/clients',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'warehouses',
        ],
        'storage_invoices' => [
            'model_name' => 'StorageInvoice',
            'module' => 'warehouses',
            'permissions' => ['warehouses.storage_invoices', 'warehouses.view'],
            'allowlisted_fields' => [
                'id', 'warehouse_id', 'supplier_id', 'invoice_number', 'year', 'month',
                'total_stock_in_kg', 'total_stock_out_kg', 'manipulation_in_amount',
                'manipulation_out_amount', 'sejour_amount', 'total_ht', 'tva_rate',
                'tva_amount', 'total_amount', 'service_unit_price', 'daily_rate_per_kg',
                'weight_unit', 'status', 'print_counter', 'generated_by',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id', 'supplier_id'],
            'target_route' => '/storage-invoices',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'storage_invoice_lines' => [
            'model_name' => 'StorageInvoiceLine',
            'module' => 'warehouses',
            'permissions' => ['warehouses.storage_invoices', 'warehouses.view'],
            'allowlisted_fields' => [
                'id', 'storage_invoice_id', 'label', 'description',
                'quantity_kg', 'quantity_days', 'unit_price', 'total_amount',
                'sort_order', 'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/storage-invoices',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'storage_invoices',
        ],
        'package_type_stocks' => [
            'model_name' => 'PackageTypeStock',
            'module' => 'warehouses',
            'permissions' => ['warehouses.view', 'settings.packages'],
            'allowlisted_fields' => [
                'id', 'warehouse_id', 'package_type_id', 'quantity',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/warehouses/packaging',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'warehouse_transfers' => [
            'model_name' => 'WarehouseTransfer',
            'module' => 'warehouse_transfers',
            'permissions' => ['warehouse_transfers.view'],
            'allowlisted_fields' => [
                'id', 'date', 'total_weight', 'transfer_tracking_number',
                'description', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/warehouse-transfers/list',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_warehouse_transfers' => [
            'model_name' => 'DetailWarehouseTransfer',
            'module' => 'warehouse_transfers',
            'permissions' => ['warehouse_transfers.view'],
            'allowlisted_fields' => [
                'id', 'warehouse_transfer_id', 'warehouse_transfer_category_id',
                'stockable_type', 'stockable_id', 'weight', 'source_warehouse_id',
                'source_tracking_number', 'destination_warehouse_id',
                'package_type_id', 'nbr_box', 'truck_id',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['source_warehouse_id', 'destination_warehouse_id'],
            'target_route' => '/warehouse-transfers/list',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'warehouse_transfers',
        ],
        'inventories' => [
            'model_name' => 'Inventory',
            'module' => 'inventory',
            'permissions' => ['inventory.view'],
            'allowlisted_fields' => [
                'id', 'date', 'inventory_tracking_number', 'description',
                'total_weight', 'total_price', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/inventory/list',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_inventories' => [
            'model_name' => 'DetailInventory',
            'module' => 'inventory',
            'permissions' => ['inventory.view'],
            'allowlisted_fields' => [
                'id', 'inventory_id', 'detail_inventory_category_id',
                'article_description', 'stockable_type', 'stockable_id',
                'weight', 'unit_price', 'total_price', 'package_type_id',
                'nbr_box', 'warehouse_id', 'warehouse_operation',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/inventory/list',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'inventories',
        ],

        // ──────────────────────────────────────────────────────────────────
        // SPARE PARTS STOREKEEPER (MRO)
        // ──────────────────────────────────────────────────────────────────
        'spare_parts' => [
            'model_name' => 'SparePart',
            'module' => 'spare_parts',
            'permissions' => ['spare_parts.view'],
            'allowlisted_fields' => [
                'id', 'reference', 'oem_reference', 'barcode', 'name',
                'spare_part_category_id', 'supplier_id', 'warehouse_id',
                'bin_location', 'brand', 'machine_compatibility', 'unit',
                'current_stock', 'min_stock', 'max_stock', 'unit_price',
                'condition', 'is_active', 'notes', 'created_by',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id', 'supplier_id'],
            'target_route' => '/spare-parts',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'spare_part_movements' => [
            'model_name' => 'SparePartMovement',
            'module' => 'spare_parts',
            'permissions' => ['spare_parts.view'],
            'allowlisted_fields' => [
                'id', 'reference', 'spare_part_id', 'type', 'quantity',
                'quantity_delta', 'stock_before', 'stock_after', 'unit_cost',
                'total_cost', 'date', 'supplier_id', 'supplier_invoice_id',
                'client_invoice_id', 'section_id', 'workforce_id',
                'recipient_name', 'machine_name', 'work_order_ref',
                'reason', 'notes', 'created_by', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['section_id', 'supplier_id', 'warehouse_id'],
            'target_route' => '/spare-parts',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'spare_parts',
        ],
        'spare_part_categories' => [
            'model_name' => 'SparePartCategory',
            'module' => 'spare_parts',
            'permissions' => ['spare_parts.view'],
            'allowlisted_fields' => [
                'id', 'name', 'name_fr', 'name_en', 'name_es', 'code',
                'icon', 'color', 'description', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/spare-parts',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'spare_part_invoice_items' => [
            'model_name' => 'SparePartInvoiceItem',
            'module' => 'spare_parts',
            'permissions' => ['spare_parts.view', 'supplier_invoices.view', 'client_invoices.view'],
            'allowlisted_fields' => [
                'id', 'supplier_invoice_id', 'client_invoice_id', 'spare_part_id',
                'spare_part_movement_id', 'date', 'reference', 'part_reference',
                'designation', 'unit', 'quantity', 'unit_price', 'total_price',
                'notes', 'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/spare-parts',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],

        // ──────────────────────────────────────────────────────────────────
        // CLIENT INVOICES & SETTLEMENTS
        // ──────────────────────────────────────────────────────────────────
        'client_invoices' => [
            'model_name' => 'ClientInvoice',
            'module' => 'client_invoices',
            'permissions' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'date', 'due_date', 'payment_delay_days', 'type_invoice',
                'tracking_numbers', 'client_id', 'client_ids', 'total_price',
                'tax_percentage', 'tva_amount', 'subtotal_ht', 'total_ttc',
                'total_weight', 'print_counter', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['client_id'],
            'target_route' => '/client_invoice/list_client_invoice',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'client_payments' => [
            'model_name' => 'ClientPayment',
            'module' => 'client_invoices',
            'permissions' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'date', 'client_invoice_id', 'client_id', 'payment_type',
                'amount', 'reference', 'bank_name', 'due_date', 'notes',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['client_id'],
            'target_route' => '/client_invoice/client_settlement',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'client_invoices',
        ],
        'client_fiscal_year_closings' => [
            'model_name' => 'ClientFiscalYearClosing',
            'module' => 'client_invoices',
            'permissions' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'year', 'closing_date', 'total_invoices', 'total_payments',
                'carried_forward', 'is_closed', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/client_invoice/client_settlement',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'client_fiscal_year_closing_lines' => [
            'model_name' => 'ClientFiscalYearClosingLine',
            'module' => 'client_invoices',
            'permissions' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'client_fiscal_year_closing_id', 'client_id',
                'total_invoices', 'total_payments', 'carry_forward', 'balance',
                'created_at', 'updated_at',
            ],
            'scope_fields' => ['client_id'],
            'target_route' => '/client_invoice/client_settlement',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'client_fiscal_year_closings',
        ],

        // ──────────────────────────────────────────────────────────────────
        // SUPPLIER INVOICES, PAYMENT ORDERS & SETTLEMENTS
        // ──────────────────────────────────────────────────────────────────
        'supplier_invoices' => [
            'model_name' => 'SupplierInvoice',
            'module' => 'supplier_invoices',
            'permissions' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'date', 'due_date', 'payment_delay_days', 'tracking_numbers',
                'type_invoice', 'total_price', 'tax_percentage', 'tva_amount',
                'subtotal_ht', 'total_ttc', 'total_weight', 'print_counter',
                'supplier_id', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['supplier_id'],
            'target_route' => '/supplier_invoice/list_supplier_invoice',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'supplier_payments' => [
            'model_name' => 'SupplierPayment',
            'module' => 'supplier_invoices',
            'permissions' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'date', 'supplier_invoice_id', 'supplier_id', 'payment_type',
                'amount', 'reference', 'bank_name', 'due_date', 'notes',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['supplier_id'],
            'target_route' => '/supplier_invoice/supplier_settlement',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'supplier_invoices',
        ],
        'supplier_payment_orders' => [
            'model_name' => 'SupplierPaymentOrder',
            'module' => 'supplier_invoices',
            'permissions' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            // Strictly excludes payer_rib, payer_iban, payer_swift, beneficiary_rib, beneficiary_iban, beneficiary_swift, beneficiary_address
            'allowlisted_fields' => [
                'id', 'order_number', 'date', 'execution_date', 'supplier_id',
                'payment_method', 'currency', 'total_amount', 'charge_bearer',
                'city', 'beneficiary_name', 'beneficiary_ice', 'motif', 'notes',
                'status', 'print_counter', 'created_by', 'approved_by',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['supplier_id'],
            'target_route' => '/supplier_invoice/payment_orders',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'supplier_payment_order_invoices' => [
            'model_name' => 'SupplierPaymentOrderInvoice',
            'module' => 'supplier_invoices',
            'permissions' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'supplier_payment_order_id', 'supplier_invoice_id',
                'allocated_amount', 'invoice_reference', 'invoice_date',
                'invoice_due_date', 'invoice_total_ttc', 'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/supplier_invoice/payment_orders',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'supplier_payment_orders',
        ],
        'fiscal_year_closings' => [
            'model_name' => 'FiscalYearClosing',
            'module' => 'supplier_invoices',
            'permissions' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'year', 'closing_date', 'total_invoices', 'total_payments',
                'carried_forward', 'is_closed', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/supplier_invoice/supplier_settlement',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'fiscal_year_closing_lines' => [
            'model_name' => 'FiscalYearClosingLine',
            'module' => 'supplier_invoices',
            'permissions' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            'allowlisted_fields' => [
                'id', 'fiscal_year_closing_id', 'supplier_id',
                'invoice_total', 'payment_total', 'balance', 'created_at', 'updated_at',
            ],
            'scope_fields' => ['supplier_id'],
            'target_route' => '/supplier_invoice/supplier_settlement',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'fiscal_year_closings',
        ],

        // ──────────────────────────────────────────────────────────────────
        // ACCOUNTING & ORDER TRANSFERS
        // ──────────────────────────────────────────────────────────────────
        'rapport_a_nouveaus' => [
            'model_name' => 'RapportANouveau',
            'module' => 'accounting',
            'permissions' => ['accounting.chef', 'supplier_invoices.view', 'client_invoices.view'],
            'allowlisted_fields' => [
                'id', 'partner_type', 'partner_id', 'year', 'mode',
                'auto_amount', 'manual_amount', 'effective_amount', 'label',
                'color', 'notes', 'configured_by', 'configured_at',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/supplier_invoice/list_supplier_invoice',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'profit_and_loss_accounts' => [
            'model_name' => 'ProfitAndLossAccount',
            'module' => 'accounting',
            'permissions' => ['accounting.chef', 'supplier_invoices.view', 'client_invoices.view'],
            'allowlisted_fields' => [
                'id', 'date', 'fiscal_year', 'period_label', 'sales_revenue',
                'other_income', 'total_revenue', 'cost_of_goods_sold',
                'operating_expenses', 'administrative_expenses', 'marketing_expenses',
                'financial_expenses', 'tax_expenses', 'total_expenses',
                'gross_profit', 'net_profit', 'accountable_type', 'accountable_id',
                'notes', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/main-dashboard',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'order_transfers' => [
            'model_name' => 'OrderTransfer',
            'module' => 'order_transfers',
            'permissions' => ['order_transfers.view'],
            'allowlisted_fields' => [
                'id', 'transfer_number', 'date', 'motif', 'amount', 'currency',
                'created_by', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/order-transfers',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'order_transfer_beneficiaries' => [
            'model_name' => 'OrderTransferBeneficiary',
            'module' => 'order_transfers',
            'permissions' => ['order_transfers.view'],
            'allowlisted_fields' => [
                'id', 'order_transfer_id', 'beneficiary_type', 'beneficiary_id',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/order-transfers',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => 'order_transfers',
        ],

        // ──────────────────────────────────────────────────────────────────
        // WORKFORCE / HUMAN RESOURCES
        // ──────────────────────────────────────────────────────────────────
        'workforces' => [
            'model_name' => 'Workforce',
            'module' => 'workforce',
            'permissions' => ['workforce.view'],
            // Strictly excludes cni, cnss_id
            'allowlisted_fields' => [
                'id', 'full_name', 'matricule', 'nationality', 'sex',
                'is_migrant', 'salary_statement', 'fixed_daily_pay', 'daily_price',
                'status', 'departure_date', 'departure_reason', 'return_date',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/workforce/management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'workforce_movements' => [
            'model_name' => 'WorkforceMovement',
            'module' => 'workforce',
            'permissions' => ['workforce.view', 'workforce.absence'],
            'allowlisted_fields' => [
                'id', 'workforce_id', 'type', 'start_date', 'end_date',
                'days_count', 'reason', 'notes', 'restored_teams',
                'created_by', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/workforce/absence-movement',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => 'workforces',
        ],
        'fortnight_activities' => [
            'model_name' => 'FortnightActivity',
            'module' => 'workforce',
            'permissions' => ['workforce.view', 'workforce.fortnight'],
            'allowlisted_fields' => [
                'id', 'workforce_id', 'date', 'fortnight_period',
                'section_id', 'corporal_id', 'price', 'is_fixed_price',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['section_id'],
            'target_route' => '/workforce/fortnight',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'workforce_fortnight_payments' => [
            'model_name' => 'WorkforceFortnightPayment',
            'module' => 'workforce',
            'permissions' => ['workforce.view', 'workforce.fortnight'],
            'allowlisted_fields' => [
                'id', 'workforce_id', 'year', 'month', 'fortnight_period',
                'is_paid', 'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/workforce/fortnight',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'corporals' => [
            'model_name' => 'Corporal',
            'module' => 'workforce',
            'permissions' => ['workforce.view', 'workforce.corporals'],
            // Strictly excludes cni
            'allowlisted_fields' => [
                'id', 'full_name', 'sex', 'is_quinzaine', 'daily_price',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/workforce/corporals',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'teams' => [
            'model_name' => 'Team',
            'module' => 'workforce',
            'permissions' => ['workforce.view', 'workforce.teams'],
            'allowlisted_fields' => [
                'id', 'name', 'corporal_id', 'description',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/workforce/teams',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'sections' => [
            'model_name' => 'Section',
            'module' => 'workforce',
            'permissions' => ['workforce.view', 'workforce.sections'],
            'allowlisted_fields' => [
                'id', 'name', 'daily_price', 'is_price_modifiable',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/workforce/sections',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'fortnight_settings' => [
            'model_name' => 'FortnightSetting',
            'module' => 'workforce',
            'permissions' => ['workforce.fortnight', 'settings.fortnight', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'date_start', 'date_end', 'q1_max_salary', 'q2_max_salary',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/fortnight-settings',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],

        // ──────────────────────────────────────────────────────────────────
        // PARTNERS (CLIENTS & SUPPLIERS)
        // ──────────────────────────────────────────────────────────────────
        'clients' => [
            'model_name' => 'Client',
            'module' => 'partners',
            'permissions' => ['shippings.view', 'client_invoices.view', 'settings.manage'],
            // Strictly excludes phone, email, address, postal_code, bank_name, bank_agency, bank_account_holder, rib, iban, swift_code
            'allowlisted_fields' => [
                'id', 'name', 'ice', 'payment_delay_days', 'city', 'country',
                'active_status', 'enable_plafond', 'plafond_amount',
                'block_on_plafond', 'plafond_mode', 'plafond_blocking_scope',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/client-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'suppliers' => [
            'model_name' => 'Supplier',
            'module' => 'partners',
            'permissions' => ['charges.view', 'supplier_invoices.view', 'spare_parts.view', 'settings.manage'],
            // Strictly excludes phone, email, address, postal_code, bank_name, bank_agency, bank_account_holder, rib, iban, swift_code
            'allowlisted_fields' => [
                'id', 'name', 'ice', 'payment_delay_days', 'city', 'country',
                'active_status', 'enable_plafond', 'plafond_amount',
                'block_on_plafond', 'plafond_mode', 'plafond_blocking_scope',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/supplier-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],

        // ──────────────────────────────────────────────────────────────────
        // USERS, ROLES & SECURITY SETTINGS
        // ──────────────────────────────────────────────────────────────────
        'users' => [
            'model_name' => 'User',
            'module' => 'users',
            'permissions' => ['users.manage'],
            // Strictly excludes email, password, remember_token, email_verified_at
            'allowlisted_fields' => [
                'id', 'name', 'role_id', 'is_active', 'can_select_ai_model',
                'default_ai_model', 'can_recover_password', 'daily_recovery_limit',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/admin/users',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => true,
            'header_table' => null,
        ],
        'roles' => [
            'model_name' => 'Role',
            'module' => 'users',
            'permissions' => ['users.manage', 'users.roles'],
            'allowlisted_fields' => [
                'id', 'name', 'is_super_admin', 'permissions', 'default_ai_model',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/admin/users',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => true,
            'header_table' => null,
        ],

        // ──────────────────────────────────────────────────────────────────
        // SETTINGS & MASTER PARAMETERS
        // ──────────────────────────────────────────────────────────────────
        'company_settings' => [
            'model_name' => 'CompanySetting',
            'module' => 'settings',
            'permissions' => ['settings.company', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'key', 'value', 'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/company-settings',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => true,
            'header_table' => null,
        ],
        'mail_settings' => [
            'model_name' => 'MailSetting',
            'module' => 'settings',
            'permissions' => ['users.manage', 'settings.company'],
            // Strictly excludes password, api_key, username, webhook_url, from_address
            'allowlisted_fields' => [
                'id', 'mailer', 'port', 'encryption', 'transport', 'is_active',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/company-settings',
            'sensitivity' => 'high',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => true,
            'header_table' => null,
        ],
        'invoice_layout_settings' => [
            'model_name' => 'InvoiceLayoutSetting',
            'module' => 'settings',
            'permissions' => ['settings.company', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'invoice_type', 'header_style', 'footer_style',
                'footer_show_director', 'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/company-settings',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'cost_configurations' => [
            'model_name' => 'CostConfiguration',
            'module' => 'settings',
            'permissions' => ['settings.cost_configuration', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'unit', 'variables',
                'formula', 'description', 'enabled', 'show_in_chart', 'chart_color',
                'created_by', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/cost-configuration-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'static_charges' => [
            'model_name' => 'StaticCharge',
            'module' => 'settings',
            'permissions' => ['settings.static_charges', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_en', 'name_fr', 'name_es', 'amount',
                'date_range_type', 'date_start', 'date_end', 'description',
                'is_active', 'created_by', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/static-charge-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'charge_categories' => [
            'model_name' => 'ChargeCategory',
            'module' => 'settings',
            'permissions' => ['settings.charges', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'name_fr', 'name_en', 'name_es', 'description',
                'is_production', 'enable_invoices', 'enable_quality_control', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/charge-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_charge_categories' => [
            'model_name' => 'DetailChargeCategory',
            'module' => 'settings',
            'permissions' => ['settings.charges', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'description',
                'article_type', 'warehouse_operation', 'include_in_invoice',
                'charge_category_id', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/charge-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'production_categories' => [
            'model_name' => 'ProductionCategory',
            'module' => 'settings',
            'permissions' => ['settings.production', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'name_fr', 'name_en', 'name_es', 'description',
                'enable_invoices', 'enable_quality_control',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/production-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_production_categories' => [
            'model_name' => 'DetailProductionCategory',
            'module' => 'settings',
            'permissions' => ['settings.production', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'description',
                'article_type', 'warehouse_operation', 'include_in_invoice',
                'allow_secondary_packaging', 'production_category_id',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/production-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'formulas' => [
            'model_name' => 'Formula',
            'module' => 'settings',
            'permissions' => ['settings.production', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'description',
                'expressions', 'enabled', 'type', 'created_by',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/production-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'shipping_categories' => [
            'model_name' => 'ShippingCategory',
            'module' => 'settings',
            'permissions' => ['settings.shippings', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'name_fr', 'name_en', 'name_es', 'description',
                'enable_direction', 'enable_invoices', 'enable_quality_control',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/shipping-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_shipping_categories' => [
            'model_name' => 'DetailShippingCategory',
            'module' => 'settings',
            'permissions' => ['settings.shippings', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'description',
                'article_type', 'warehouse_operation', 'include_in_invoice',
                'shipping_category_id', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/shipping-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'warehouse_categories' => [
            'model_name' => 'WarehouseCategory',
            'module' => 'settings',
            'permissions' => ['settings.warehouses', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'description', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/warehouse-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'detail_inventory_categories' => [
            'model_name' => 'DetailInventoryCategory',
            'module' => 'settings',
            'permissions' => ['settings.inventory_categories', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'description',
                'article_type', 'warehouse_operation',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/detail-inventory-category-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'warehouse_transfer_categories' => [
            'model_name' => 'WarehouseTransferCategory',
            'module' => 'settings',
            'permissions' => ['settings.transfer_categories', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'description',
                'article_type', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/warehouse-transfer-category-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'fish_types' => [
            'model_name' => 'FishType',
            'module' => 'settings',
            'permissions' => ['settings.fish', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice',
                'scientific_name', 'description', 'process', 'type',
                'fish_family_id', 'fish_process_type_id', 'productivity_color',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/fish-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'fish_families' => [
            'model_name' => 'FishFamily',
            'module' => 'settings',
            'permissions' => ['settings.fish', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/fish-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'fish_process_types' => [
            'model_name' => 'FishProcessType',
            'module' => 'settings',
            'permissions' => ['settings.fish', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'description', 'productivity_color',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/fish-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'fish_type_waps' => [
            'model_name' => 'FishTypeWap',
            'module' => 'settings',
            'permissions' => ['settings.fish', 'settings.manage', 'warehouses.view'],
            'allowlisted_fields' => [
                'id', 'fish_type_id', 'warehouse_id', 'date_start', 'date_end',
                'wap', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => ['warehouse_id'],
            'target_route' => '/parameters/fish-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => true,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'guano_types' => [
            'model_name' => 'GuanoType',
            'module' => 'settings',
            'permissions' => ['settings.guano', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice',
                'scientific_name', 'description', 'process',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/guano-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'package_types' => [
            'model_name' => 'PackageType',
            'module' => 'settings',
            'permissions' => ['settings.packages', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice',
                'size', 'description', 'type_emballage',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/package-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'package_type_components' => [
            'model_name' => 'PackageTypeComponent',
            'module' => 'settings',
            'permissions' => ['settings.packages', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'package_type_id', 'target_package_type_id', 'multiplier',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/package-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'package_secondary_configs' => [
            'model_name' => 'PackageSecondaryConfig',
            'module' => 'settings',
            'permissions' => ['settings.packages', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'package_type_id', 'date_start', 'date_end', 'unit_cost',
                'caisses_qte', 'caisses_price', 'cellophane_qte', 'cellophane_price',
                'plastique_qte', 'plastique_price', 'strapex_qte', 'strapex_price',
                'palletes_qte', 'palletes_price', 'scotch_qte', 'scotch_price',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/package-management',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'fisheries' => [
            'model_name' => 'Fishery',
            'module' => 'settings',
            'permissions' => ['settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'name_fr', 'name_en', 'name_es',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/company-settings',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'ships' => [
            'model_name' => 'Ship',
            'module' => 'settings',
            'permissions' => ['settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'imo_number', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/company-settings',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'origins' => [
            'model_name' => 'Origin',
            'module' => 'settings',
            'permissions' => ['settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'description', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/company-settings',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'trucks' => [
            'model_name' => 'Truck',
            'module' => 'settings',
            'permissions' => ['settings.manage'],
            'allowlisted_fields' => [
                'id', 'registration_plate', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/company-settings',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'bank_names' => [
            'model_name' => 'BankName',
            'module' => 'settings',
            'permissions' => ['settings.banks', 'settings.manage'],
            'allowlisted_fields' => [
                'id', 'name', 'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/bank-name-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'custom_charts' => [
            'model_name' => 'CustomChart',
            'module' => 'settings',
            'permissions' => ['settings.charts', 'settings.manage', 'dashboard.view'],
            'allowlisted_fields' => [
                'id', 'title', 'icon', 'chart_type', 'date_range_type',
                'fixed_month', 'fixed_year', 'display_type', 'display_order',
                'grid_cols', 'is_active', 'visibility', 'created_by',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/chart-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
        'custom_chart_series' => [
            'model_name' => 'CustomChartSeries',
            'module' => 'settings',
            'permissions' => ['settings.charts', 'settings.manage', 'dashboard.view'],
            'allowlisted_fields' => [
                'id', 'custom_chart_id', 'name', 'series_type', 'color',
                'measure_unit', 'is_visible', 'data_source', 'aggregate_field',
                'aggregate_function', 'group_by', 'is_formula', 'sort_order',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/parameters/chart-management',
            'sensitivity' => 'low',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => 'custom_charts',
        ],

        // ──────────────────────────────────────────────────────────────────
        // RECORD ISSUES
        // ──────────────────────────────────────────────────────────────────
        'record_issues' => [
            'model_name' => 'RecordIssue',
            'module' => 'record_issues',
            'permissions' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view'],
            'allowlisted_fields' => [
                'id', 'record_type', 'record_id', 'bon_reference', 'bon_date',
                'description', 'status', 'resolution_note', 'reported_by',
                'bon_creator_id', 'resolved_by', 'resolved_at',
                'created_at', 'updated_at',
            ],
            'scope_fields' => [],
            'target_route' => '/main-dashboard',
            'sensitivity' => 'medium',
            'is_financial_or_stock_critical' => false,
            'is_security_table' => false,
            'header_table' => null,
        ],
    ];

    /**
     * Normalize a table name or Eloquent model class/basename into a lowercase table key.
     */
    public function normalizeTableName(string $tableOrModel): string
    {
        $raw = trim($tableOrModel, " \t\n\r\0\x0B`\"[]");
        if ($raw === '') {
            return '';
        }

        if (str_contains($raw, '\\')) {
            $basename = class_basename($raw);
            if ($basename !== '' && isset(self::MODEL_TO_TABLE[$basename])) {
                return self::MODEL_TO_TABLE[$basename];
            }
            if ($basename !== '') {
                return Str::snake(Str::pluralStudly($basename));
            }
        }

        if (isset(self::MODEL_TO_TABLE[$raw])) {
            return self::MODEL_TO_TABLE[$raw];
        }

        $lower = strtolower($raw);
        if (str_contains($lower, '.')) {
            $parts = explode('.', $lower, 2);
            $lower = trim($parts[1] ?? '', " \t\n\r\0\x0B`\"[]");
        }

        if (isset(self::TABLE_REGISTRY[$lower]) || in_array($lower, self::EXCLUDED_TABLES, true)) {
            return $lower;
        }

        foreach (self::MODEL_TO_TABLE as $modelName => $tableName) {
            if (strcasecmp($modelName, $raw) === 0) {
                return $tableName;
            }
        }

        return $lower;
    }

    /**
     * Determine whether a table or model is explicitly excluded from change evaluation.
     */
    public function isExcluded(string $tableOrModel): bool
    {
        $table = $this->normalizeTableName($tableOrModel);
        if ($table === '') {
            return true;
        }

        if (
            str_starts_with($table, 'ai_')
            || str_starts_with($table, 'pma__')
            || str_starts_with($table, 'sqlite_')
        ) {
            return true;
        }

        return in_array($table, self::EXCLUDED_TABLES, true);
    }

    /**
     * Resolve full module metadata for a table or model, or null if excluded/unmapped (default-deny).
     *
     * @return array<string, mixed>|null
     */
    public function resolve(string $tableOrModel): ?array
    {
        $table = $this->normalizeTableName($tableOrModel);
        if ($table === '' || $this->isExcluded($table)) {
            return null;
        }

        if (!isset(self::TABLE_REGISTRY[$table])) {
            return null;
        }

        return array_merge(
            ['table' => $table],
            self::TABLE_REGISTRY[$table]
        );
    }

    public function has(string $tableOrModel): bool
    {
        return $this->resolve($tableOrModel) !== null;
    }

    public function moduleFor(string $tableOrModel): ?string
    {
        $meta = $this->resolve($tableOrModel);

        return $meta !== null ? (string) $meta['module'] : null;
    }

    /**
     * Exact Role.php permissions (OR semantics matching AiProactivePermissionGuard::hasPermissionOrAny).
     *
     * @return array<int, string>
     */
    public function permissionsFor(string $tableOrModel): array
    {
        $meta = $this->resolve($tableOrModel);

        return $meta !== null ? array_values((array) ($meta['permissions'] ?? [])) : [];
    }

    /**
     * Strict allowlist of safe operational/audit columns for a table.
     *
     * @return array<int, string>
     */
    public function allowlistedFieldsFor(string $tableOrModel): array
    {
        $meta = $this->resolve($tableOrModel);

        return $meta !== null ? array_values((array) ($meta['allowlisted_fields'] ?? [])) : [];
    }

    /**
     * Scope columns used for warehouse/department/partner isolation checks.
     *
     * @return array<int, string>
     */
    public function scopeFieldsFor(string $tableOrModel): array
    {
        $meta = $this->resolve($tableOrModel);

        return $meta !== null ? array_values((array) ($meta['scope_fields'] ?? [])) : [];
    }

    /**
     * Resolve ERP frontend deep-link route for a table and optional record/scope context.
     *
     * @param array<string, mixed> $scopeContext
     */
    public function targetRouteFor(string $tableOrModel, int|string|null $recordId = null, array $scopeContext = []): string
    {
        $meta = $this->resolve($tableOrModel);
        if ($meta === null) {
            return '/main-dashboard';
        }

        $table = (string) $meta['table'];
        $baseRoute = (string) ($meta['target_route'] ?? '/main-dashboard');
        $id = (is_numeric($recordId) && (int) $recordId > 0) ? (int) $recordId : null;

        if ($table === 'warehouses' || $table === 'warehouse_balances') {
            $stockType = strtolower(trim((string) ($scopeContext['stock_type'] ?? '')));
            $warehouseType = strtolower(trim((string) ($scopeContext['warehouse_type'] ?? '')));
            if ($stockType === 'third_party' || $warehouseType === 'third_party') {
                return '/warehouses/clients';
            }
            if ($stockType === 'spare_parts') {
                return '/spare-parts';
            }
            if (!empty($scopeContext['is_carton_source'])) {
                return '/warehouses/packaging';
            }

            return '/warehouses/company';
        }

        if ($id === null) {
            return $baseRoute;
        }

        return match ($table) {
            'charges' => "/charges/view_charge/{$id}",
            'productions' => "/production/view/{$id}",
            'shippings' => "/shippings/view_shipping/{$id}",
            'inventories' => "/inventory/edit/{$id}",
            'warehouse_transfers' => "/warehouse-transfers/edit/{$id}",
            default => $baseRoute,
        };
    }

    /**
     * Return all mapped table names.
     *
     * @return array<int, string>
     */
    public function allTables(): array
    {
        return array_keys(self::TABLE_REGISTRY);
    }

    /**
     * Return all excluded table names.
     *
     * @return array<int, string>
     */
    public function excludedTables(): array
    {
        return self::EXCLUDED_TABLES;
    }

    /**
     * Return the complete registry map keyed by table name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $out = [];
        foreach (self::TABLE_REGISTRY as $table => $meta) {
            $out[$table] = array_merge(['table' => $table], $meta);
        }

        return $out;
    }
}
