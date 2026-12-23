<?php

namespace App\Services\Kpi;

/**
 * Authoritative catalog of all 15 grounded Stage 9B ERP KPIs.
 *
 * Every KPI requires `dashboard.view` PLUS its module-specific explicit permission(s)
 * (`requireAll: true`), checked strictly via KpiPermissionGuard (zero Super Admin bypass).
 */
class KpiCatalogRegistry
{
    public const ALL_PERMISSION_KEYS = [
        'dashboard.view',
        'charges.view',
        'production.view',
        'shippings.view',
        'warehouses.view',
        'warehouses.storage_invoices',
        'warehouse_transfers.view',
        'client_invoices.view',
        'client_invoices.settlement',
        'supplier_invoices.view',
        'supplier_invoices.settlement',
        'workforce.statistics',
        'spare_parts.view',
        'accounting.fec.view',
    ];

    public const KPI_IDS = [
        'charges_purchases_ht',
        'production_output_volume',
        'production_yield_equilibrium',
        'shippings_sales_volume',
        'warehouse_merchandise_stock',
        'warehouse_storage_revenue',
        'warehouse_transfers_volume',
        'client_invoicing_revenue',
        'client_settlement_receivables',
        'supplier_invoicing_payables',
        'supplier_settlement_payables',
        'workforce_payroll_activity',
        'spare_parts_mro_stock',
        'accounting_fec_ledger',
        'operational_trading_spread',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return [
            'charges_purchases_ht' => [
                'id' => 'charges_purchases_ht',
                'category' => 'procurement',
                'required_permissions' => ['dashboard.view', 'charges.view'],
                'currency' => 'MAD',
                'tax_basis' => 'HT_AND_TTC',
                'unit' => 'MAD',
                'route_name' => 'list_charge',
            ],
            'production_output_volume' => [
                'id' => 'production_output_volume',
                'category' => 'production',
                'required_permissions' => ['dashboard.view', 'production.view'],
                'currency' => 'MAD',
                'tax_basis' => 'HT',
                'unit' => 'kg',
                'route_name' => 'production_list',
            ],
            'production_yield_equilibrium' => [
                'id' => 'production_yield_equilibrium',
                'category' => 'production',
                'required_permissions' => ['dashboard.view', 'production.view', 'charges.view'],
                'currency' => null,
                'tax_basis' => 'NONE',
                'unit' => '%',
                'route_name' => 'production_list',
            ],
            'shippings_sales_volume' => [
                'id' => 'shippings_sales_volume',
                'category' => 'sales',
                'required_permissions' => ['dashboard.view', 'shippings.view'],
                'currency' => 'MAD',
                'tax_basis' => 'HT',
                'unit' => 'MAD',
                'route_name' => 'list_shipping',
            ],
            'warehouse_merchandise_stock' => [
                'id' => 'warehouse_merchandise_stock',
                'category' => 'warehouses',
                'required_permissions' => ['dashboard.view', 'warehouses.view'],
                'currency' => 'MAD',
                'tax_basis' => 'NONE',
                'unit' => 'kg',
                'route_name' => 'warehouses_company',
            ],
            'warehouse_storage_revenue' => [
                'id' => 'warehouse_storage_revenue',
                'category' => 'storage_billing',
                'required_permissions' => ['dashboard.view', 'warehouses.storage_invoices'],
                'currency' => 'MAD',
                'tax_basis' => 'HT_AND_TTC',
                'unit' => 'MAD',
                'route_name' => 'storage_invoices',
            ],
            'warehouse_transfers_volume' => [
                'id' => 'warehouse_transfers_volume',
                'category' => 'logistics',
                'required_permissions' => ['dashboard.view', 'warehouse_transfers.view'],
                'currency' => null,
                'tax_basis' => 'NONE',
                'unit' => 'kg',
                'route_name' => 'list_warehouse_transfer',
            ],
            'client_invoicing_revenue' => [
                'id' => 'client_invoicing_revenue',
                'category' => 'client_invoicing',
                'required_permissions' => ['dashboard.view', 'client_invoices.view'],
                'currency' => 'MAD',
                'tax_basis' => 'HT_AND_TTC',
                'unit' => 'MAD',
                'route_name' => 'list_client_invoice',
            ],
            'client_settlement_receivables' => [
                'id' => 'client_settlement_receivables',
                'category' => 'client_settlement',
                'required_permissions' => ['dashboard.view', 'client_invoices.settlement'],
                'currency' => 'MAD',
                'tax_basis' => 'TTC',
                'unit' => 'MAD',
                'route_name' => 'client_settlement',
            ],
            'supplier_invoicing_payables' => [
                'id' => 'supplier_invoicing_payables',
                'category' => 'supplier_invoicing',
                'required_permissions' => ['dashboard.view', 'supplier_invoices.view'],
                'currency' => 'MAD',
                'tax_basis' => 'HT_AND_TTC',
                'unit' => 'MAD',
                'route_name' => 'list_supplier_invoice',
            ],
            'supplier_settlement_payables' => [
                'id' => 'supplier_settlement_payables',
                'category' => 'supplier_settlement',
                'required_permissions' => ['dashboard.view', 'supplier_invoices.settlement'],
                'currency' => 'MAD',
                'tax_basis' => 'TTC',
                'unit' => 'MAD',
                'route_name' => 'supplier_settlement',
            ],
            'workforce_payroll_activity' => [
                'id' => 'workforce_payroll_activity',
                'category' => 'workforce',
                'required_permissions' => ['dashboard.view', 'workforce.statistics'],
                'currency' => 'MAD',
                'tax_basis' => 'NONE',
                'unit' => 'MAD',
                'route_name' => 'workforce_statistics',
            ],
            'spare_parts_mro_stock' => [
                'id' => 'spare_parts_mro_stock',
                'category' => 'spare_parts',
                'required_permissions' => ['dashboard.view', 'spare_parts.view'],
                'currency' => 'MAD',
                'tax_basis' => 'NONE',
                'unit' => 'MAD',
                'route_name' => 'spare_parts_management',
            ],
            'accounting_fec_ledger' => [
                'id' => 'accounting_fec_ledger',
                'category' => 'accounting',
                'required_permissions' => ['dashboard.view', 'accounting.fec.view'],
                'currency' => 'MAD',
                'tax_basis' => 'NONE',
                'unit' => 'MAD',
                'route_name' => 'accounting_fec',
            ],
            'operational_trading_spread' => [
                'id' => 'operational_trading_spread',
                'category' => 'cross_module',
                'required_permissions' => ['dashboard.view', 'shippings.view', 'charges.view', 'workforce.statistics'],
                'currency' => 'MAD',
                'tax_basis' => 'HT',
                'unit' => 'MAD',
                'route_name' => 'jupiter_dashboard',
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $kpiId): ?array
    {
        $all = $this->all();

        return $all[$kpiId] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function requiredPermissionsFor(string $kpiId): array
    {
        $def = $this->find($kpiId);

        return $def ? $def['required_permissions'] : [];
    }
}
