/**
 * Utility for resolving route titles, module sections, icons, colors, sibling links,
 * and segmented-pill tab sub-view metadata.
 */
import i18n from '@/plugins/i18n';

export const MODULE_DEFINITIONS = [
  {
    key: 'billing_supplier',
    sectionKey: 'supplier_invoices',
    fallbackSection: 'Supplier Invoices',
    color: '#E65100',
    icon: 'mdi-file-document-multiple',
    routes: [
      { name: 'list_supplier_invoice', titleKey: 'list_supplier_invoice', fallbackTitle: 'Invoices List', icon: 'mdi-file-document-multiple' },
      { name: 'supplier_payment_orders', titleKey: 'supplier_payment_orders', fallbackTitle: 'Payment Orders', icon: 'mdi-bank-transfer-out' },
      { name: 'supplier_settlement', titleKey: 'supplier_settlement', fallbackTitle: 'Supplier Settlement', icon: 'mdi-cash-register' },
      { name: 'view_supplier_invoice', titleKey: 'view_supplier_invoice', fallbackTitle: 'View Supplier Invoice', icon: 'mdi-file-document-outline', hiddenFromSiblings: true },
      { name: 'view_supplier_payment_order', titleKey: 'view_supplier_payment_order', fallbackTitle: 'View Payment Order', icon: 'mdi-file-sign', hiddenFromSiblings: true },
    ]
  },
  {
    key: 'billing_client',
    sectionKey: 'client_invoics',
    fallbackSection: 'Client Invoices',
    color: '#00838F',
    icon: 'mdi-file-document-multiple',
    routes: [
      { name: 'list_client_invoice', titleKey: 'list_client_invoice', fallbackTitle: 'Invoices List', icon: 'mdi-file-document-multiple' },
      { name: 'client_settlement', titleKey: 'client_settlement', fallbackTitle: 'Client Settlement', icon: 'mdi-cash-register' },
      { name: 'order_transfers_page', titleKey: 'order_transfers', fallbackTitle: 'Order Transfers', icon: 'mdi-bank-transfer' },
      { name: 'view_client_invoice', titleKey: 'view_client_invoice', fallbackTitle: 'View Client Invoice', icon: 'mdi-file-document-outline', hiddenFromSiblings: true },
    ]
  },
  {
    key: 'accounting_fec',
    sectionKey: 'billing_finance',
    fallbackSection: 'Billing & Finance',
    color: '#7B1FA2',
    icon: 'mdi-book-open-page-variant-outline',
    routes: [
      { name: 'accounting_fec', titleKey: 'accounting_fec', fallbackTitle: 'FEC & Accounting', icon: 'mdi-book-open-page-variant-outline' },
    ]
  },
  {
    key: 'charges',
    sectionKey: 'charges',
    fallbackSection: 'Charges',
    color: '#42A5F5',
    icon: 'mdi-truck-cargo-container',
    routes: [
      { name: 'list_charge', titleKey: 'list_charge', fallbackTitle: 'Charges List', icon: 'mdi-truck-cargo-container' },
      { name: 'add_charge', titleKey: 'add_charge', fallbackTitle: 'Add Charge', icon: 'mdi-plus-circle-outline' },
      { name: 'edit_charge', titleKey: 'edit', fallbackTitle: 'Edit Charge', icon: 'mdi-pencil-outline', hiddenFromSiblings: true },
      { name: 'view_charge', titleKey: 'view_charge', fallbackTitle: 'View Charge', icon: 'mdi-eye-outline', hiddenFromSiblings: true },
    ]
  },
  {
    key: 'production',
    sectionKey: 'production',
    fallbackSection: 'Production',
    color: '#00897B',
    icon: 'mdi-factory',
    routes: [
      { name: 'production_list', titleKey: 'production_list', fallbackTitle: 'Production List', icon: 'mdi-factory' },
      { name: 'add_production', titleKey: 'add_production', fallbackTitle: 'Add Production', icon: 'mdi-plus-circle-outline' },
      { name: 'charge_production_management', titleKey: 'charge_production_management', fallbackTitle: 'Linked Charges', icon: 'mdi-link-variant' },
      { name: 'production_packaging_statistics', query: { tab: 'packaging_statistics' }, titleKey: 'production_packaging_statistics', fallbackTitle: 'Packaging Statistics', icon: 'mdi-chart-box-outline' },
      { name: 'edit_production', titleKey: 'edit_production', fallbackTitle: 'Edit Production', icon: 'mdi-pencil-outline', hiddenFromSiblings: true },
      { name: 'view_production', titleKey: 'view_production', fallbackTitle: 'View Production', icon: 'mdi-eye-outline', hiddenFromSiblings: true },
    ]
  },
  {
    key: 'shippings',
    sectionKey: 'shippings',
    fallbackSection: 'Shippings',
    color: '#4643a0',
    icon: 'mdi-package-variant-closed',
    routes: [
      { name: 'list_shipping', titleKey: 'list_shipping', fallbackTitle: 'Shippings List', icon: 'mdi-package-variant-closed' },
      { name: 'add_shipping', titleKey: 'add_shipping', fallbackTitle: 'Add Shipping', icon: 'mdi-plus-circle-outline' },
      { name: 'edit_shipping', titleKey: 'edit', fallbackTitle: 'Edit Shipping', icon: 'mdi-pencil-outline', hiddenFromSiblings: true },
      { name: 'view_shipping', titleKey: 'view_shipping', fallbackTitle: 'View Shipping', icon: 'mdi-eye-outline', hiddenFromSiblings: true },
    ]
  },
  {
    key: 'warehouses',
    sectionKey: 'warehouses',
    fallbackSection: 'Warehouses',
    color: '#a21ee5',
    icon: 'mdi-warehouse',
    routes: [
      { name: 'warehouses', titleKey: 'dashboard', fallbackTitle: 'Warehouse Dashboard', icon: 'mdi-warehouse', hiddenFromSiblings: true },
      { name: 'warehouses_company', titleKey: 'warehouses_company', fallbackTitle: 'Company Stock', icon: 'mdi-factory', color: '#a21ee5' },
      { name: 'warehouses_client', titleKey: 'warehouses_client', fallbackTitle: 'Client Stock', icon: 'mdi-account-tie-outline', color: '#9742f5' },
      { name: 'warehouses_packaging', titleKey: 'warehouses_packaging', fallbackTitle: 'Packaging Stock', icon: 'mdi-package-variant-closed', color: '#7C3AED' },
      { name: 'warehouses_wap_analytics', titleKey: 'warehouses_wap_analytics', fallbackTitle: 'Article WAP Analytics', icon: 'mdi-chart-timeline-variant-shimmer', color: '#c015b4' },
      { name: 'storage_invoices', titleKey: 'storage_invoices', fallbackTitle: 'Storage Invoices', icon: 'mdi-receipt-text-outline', color: '#c015b4' },
    ]
  },
  {
    key: 'inventory',
    sectionKey: 'inventory',
    fallbackSection: 'Inventory',
    color: '#6D4C41',
    icon: 'mdi-clipboard-text-clock-outline',
    routes: [
      { name: 'list_inventory', titleKey: 'list_inventory', fallbackTitle: 'Inventory List', icon: 'mdi-clipboard-text-clock-outline' },
      { name: 'add_inventory', titleKey: 'add_inventory', fallbackTitle: 'Add Inventory', icon: 'mdi-sticker-plus-outline' },
      { name: 'edit_inventory', titleKey: 'edit', fallbackTitle: 'Edit Inventory', icon: 'mdi-pencil-outline', hiddenFromSiblings: true },
    ]
  },
  {
    key: 'warehouse_transfers',
    sectionKey: 'warehouse_transfers',
    fallbackSection: 'Warehouse Transfers',
    color: '#F9A825',
    icon: 'mdi-swap-horizontal',
    routes: [
      { name: 'list_warehouse_transfer', titleKey: 'list_warehouse_transfer', fallbackTitle: 'Transfers List', icon: 'mdi-swap-horizontal' },
      { name: 'list_warehouse_transfer', query: { tab: 'add' }, titleKey: 'add_warehouse_transfer', fallbackTitle: 'Add Transfer', icon: 'mdi-plus-circle-outline', isSiblingOnly: true },
      { name: 'edit_warehouse_transfer', titleKey: 'edit', fallbackTitle: 'Edit Transfer', icon: 'mdi-pencil-outline', hiddenFromSiblings: true },
    ]
  },
  {
    key: 'spare_parts',
    sectionKey: 'spare_parts_management',
    fallbackSection: 'Spare Parts',
    color: '#2563EB',
    icon: 'mdi-tools',
    routes: [
      { name: 'spare_parts_management', titleKey: 'spare_parts_management', fallbackTitle: 'Spare Parts Store', icon: 'mdi-tools' },
    ]
  },
  {
    key: 'quality_control',
    sectionKey: 'quality_control',
    fallbackSection: 'Quality Control',
    color: '#0E7490',
    icon: 'mdi-clipboard-check-outline',
    routes: [
      { name: 'quality_control', titleKey: 'quality_control_list', fallbackTitle: 'Quality Control List', icon: 'mdi-clipboard-check-outline' },
    ]
  },
  {
    key: 'workforce',
    sectionKey: 'workforce',
    fallbackSection: 'Workforce',
    color: '#1565C0',
    icon: 'mdi-account-multiple',
    routes: [
      { name: 'workforce_management', titleKey: 'workforce_management', fallbackTitle: 'Workforce', icon: 'mdi-account-multiple' },
      { name: 'fortnight_management', titleKey: 'fortnight_management', fallbackTitle: 'Fortnight Management', icon: 'mdi-calendar-month' },
      { name: 'corporal_management', titleKey: 'corporal_management', fallbackTitle: 'Corporals', icon: 'mdi-account-tie' },
      { name: 'team_management', titleKey: 'team_management', fallbackTitle: 'Teams', icon: 'mdi-account-group' },
      { name: 'section_management', titleKey: 'section_management', fallbackTitle: 'Sections', icon: 'mdi-sitemap-outline' },
      { name: 'workforce_absence_movement', titleKey: 'workforce_absence_movement_title', fallbackTitle: 'Absence & Movements', icon: 'mdi-account-clock-outline' },
      { name: 'workforce_statistics', titleKey: 'workforce_statistics', fallbackTitle: 'Statistics', icon: 'mdi-chart-bar' },
    ]
  },
  {
    key: 'core_analytics',
    sectionKey: 'core_analytics',
    fallbackSection: 'Analytics & Core',
    color: '#1E88E5',
    icon: 'mdi-chart-box-outline',
    routes: [
      { name: 'index', titleKey: 'home', fallbackTitle: 'Home', icon: 'mdi-home-variant-outline' },
      { name: 'main_dashboard', titleKey: 'main_dashboard', fallbackTitle: 'Main Dashboard', icon: 'mdi-chart-box-outline' },
      { name: 'kpi_dashboard', titleKey: 'kpi_dashboard', fallbackTitle: 'KPI Dashboard', icon: 'mdi-view-dashboard-variant-outline', color: '#7B1FA2' },
      { name: 'jupiter_dashboard', titleKey: 'jupiter_dashboard', fallbackTitle: 'Jupiter Dashboard', icon: 'mdi-orbit-variant' },
      { name: 'user_statistics', titleKey: 'user_statistics', fallbackTitle: 'User Statistics', icon: 'mdi-chart-timeline-variant-shimmer' },
    ]
  },
  {
    key: 'system_administration',
    sectionKey: 'system_administration',
    fallbackSection: 'System & Administration',
    color: '#5C6BC0',
    icon: 'mdi-cog-outline',
    routes: [
      { name: 'admin_users', titleKey: 'user_management', fallbackTitle: 'User Management', icon: 'mdi-shield-account' },
      { name: 'audit_logs', titleKey: 'audit_log_center', fallbackTitle: 'Audit Log Center', icon: 'mdi-shield-search', color: '#7B1FA2' },
      { name: 'profile_settings', titleKey: 'my_profile', fallbackTitle: 'My Profile', icon: 'mdi-account-cog-outline' },
      { name: 'warehouse_management', titleKey: 'warehouse_management', fallbackTitle: 'Warehouses Setting', icon: 'mdi-warehouse' },
      { name: 'fish_management', titleKey: 'fish_management', fallbackTitle: 'Fish Setting', icon: 'mdi-fish' },
      { name: 'charge_management', titleKey: 'charge_management', fallbackTitle: 'Charges Setting', icon: 'mdi-shape-outline' },
      { name: 'shipping_management', titleKey: 'shipping_management', fallbackTitle: 'Shipping Setting', icon: 'mdi-tag-multiple-outline' },
      { name: 'production_management', titleKey: 'production_management', fallbackTitle: 'Production Setting', icon: 'mdi-cog-outline' },
      { name: 'quality_management', titleKey: 'quality_management', fallbackTitle: 'Quality Management', icon: 'mdi-clipboard-check-multiple-outline', color: '#0E7490' },
      { name: 'detail_inventory_category_management', titleKey: 'detail_inventory_category_management', fallbackTitle: 'Inventory Categories', icon: 'mdi-clipboard-text-clock-outline' },
      { name: 'warehouse_transfer_category_management', titleKey: 'warehouse_transfer_category_management', fallbackTitle: 'Transfer Categories', icon: 'mdi-swap-horizontal' },
      { name: 'guano_management', titleKey: 'guano_management', fallbackTitle: 'Guano Setting', icon: 'mdi-leaf' },
      { name: 'package_management', titleKey: 'package_management', fallbackTitle: 'Package Setting', icon: 'mdi-package-variant-closed' },
      { name: 'bank_name_management', titleKey: 'bank_name_management', fallbackTitle: 'Bank Names', icon: 'mdi-bank' },
      { name: 'company_settings', titleKey: 'company_settings', fallbackTitle: 'Company Settings', icon: 'mdi-domain' },
      { name: 'fortnight_settings', titleKey: 'fortnight_settings', fallbackTitle: 'Fortnight Settings', icon: 'mdi-calendar-clock' },
      { name: 'chart_management', titleKey: 'chart_management', fallbackTitle: 'Custom Charts', icon: 'mdi-chart-areaspline' },
      { name: 'static_charge_management', titleKey: 'static_charge_management', fallbackTitle: 'Static Charges', icon: 'mdi-cash-lock-open' },
      { name: 'cost_configuration_management', titleKey: 'cost_configuration_management', fallbackTitle: 'Cost Configuration', icon: 'mdi-calculator-variant-outline' },
      { name: 'client_management', titleKey: 'client_management', fallbackTitle: 'Client Management', icon: 'mdi-account-tie' },
      { name: 'supplier_management', titleKey: 'supplier_management', fallbackTitle: 'Supplier Management', icon: 'mdi-truck-delivery' },
    ]
  }
];

const WAREHOUSE_HUB_TAB_META = {
  lots: {
    titleKey: 'nav_tab_lot_ledger',
    fallbackTitleKey: 'wh_mode_lots',
    fallbackTitle: 'Lot Ledger',
    icon: 'mdi-barcode-scan',
  },
  statistics: {
    titleKey: 'wh_mode_statistics',
    fallbackTitleKey: 'statistics',
    fallbackTitle: 'Statistics',
    icon: 'mdi-chart-timeline-variant-shimmer',
  },
};

const PRODUCTION_TAB_META = {
  list: {
    titleKey: 'production_list',
    fallbackTitle: 'Production List',
    icon: 'mdi-factory',
  },
  add: {
    titleKey: 'add_production',
    fallbackTitle: 'Add Production',
    icon: 'mdi-plus-circle-outline',
  },
  packaging_statistics: {
    titleKey: 'production_packaging_statistics',
    fallbackTitle: 'Packaging Statistics',
    icon: 'mdi-chart-box-outline',
  },
};

const SUPPLIER_INVOICE_TAB_META = {
  payment_orders: {
    titleKey: 'nav_tab_payment_orders',
    fallbackTitleKey: 'payment_orders',
    fallbackTitle: 'Payment Orders',
    icon: 'mdi-bank-transfer-out',
  },
  rapport_a_nouveau: {
    titleKey: 'nav_tab_rapport_a_nouveau',
    fallbackTitleKey: 'rapport_a_nouveau',
    fallbackTitle: 'Opening Balance (RAN)',
    icon: 'mdi-book-open-page-variant-outline',
  },
};

/**
 * Declarative metadata for all Group A segmented-pill sub-views keyed by:
 *   routeName -> query.tab -> { titleKey, fallbackTitleKey?, fallbackTitle, icon, color? }
 */
export const TAB_METADATA = {
  // 1. Charges
  list_charge: {
    add: {
      titleKey: 'add_charge',
      fallbackTitle: 'Add Charge',
      icon: 'mdi-sticker-plus-outline',
    },
    reminders: {
      titleKey: 'my_reminders',
      fallbackTitle: 'My Reminders',
      icon: 'mdi-bell-ring-outline',
    },
  },
  // 2. Production
  production_list: PRODUCTION_TAB_META,
  production_packaging_statistics: PRODUCTION_TAB_META,
  // 3. Shippings
  list_shipping: {
    add: {
      titleKey: 'add_shipping',
      fallbackTitle: 'Add Shipping',
      icon: 'mdi-plus-circle-outline',
    },
  },
  // 4. Inventory
  list_inventory: {
    init_stock: {
      titleKey: 'nav_tab_init_stock',
      fallbackTitleKey: 'init_warehouse_stock',
      fallbackTitle: 'Initialize Stock to 0',
      icon: 'mdi-restore-alert',
    },
  },
  // 5. Warehouse Transfers
  list_warehouse_transfer: {
    add: {
      titleKey: 'add_warehouse_transfer',
      fallbackTitle: 'Add Transfer',
      icon: 'mdi-plus-circle-outline',
    },
  },
  // 6. Order Transfers
  order_transfers_page: {
    add: {
      titleKey: 'add_order_transfer',
      fallbackTitle: 'Add Order Transfer',
      icon: 'mdi-plus-circle-outline',
    },
  },
  // 7. Warehouses Hub (Company / Client / Packaging)
  warehouses_company: WAREHOUSE_HUB_TAB_META,
  warehouses_client: WAREHOUSE_HUB_TAB_META,
  warehouses_packaging: WAREHOUSE_HUB_TAB_META,
  // 8. Supplier Invoices
  list_supplier_invoice: SUPPLIER_INVOICE_TAB_META,
  supplier_payment_orders: SUPPLIER_INVOICE_TAB_META,
  // 9. Client Invoices
  list_client_invoice: {
    rapport_a_nouveau: {
      titleKey: 'nav_tab_rapport_a_nouveau',
      fallbackTitleKey: 'rapport_a_nouveau',
      fallbackTitle: 'Opening Balance (RAN)',
      icon: 'mdi-book-open-page-variant-outline',
    },
  },
  // 10. Supplier Settlement
  supplier_settlement: {
    analytics: {
      titleKey: 'analytics',
      fallbackTitle: 'Analytics',
      icon: 'mdi-chart-bar',
    },
  },
  // 11. Client Settlement
  client_settlement: {
    analytics: {
      titleKey: 'analytics',
      fallbackTitle: 'Analytics',
      icon: 'mdi-chart-bar',
    },
  },
  // 12. FEC & Accounting
  accounting_fec: {
    entries: {
      titleKey: 'fec_tab_entries',
      fallbackTitle: 'Journal Entries',
      icon: 'mdi-book-multiple-outline',
    },
    accounts: {
      titleKey: 'fec_tab_accounts',
      fallbackTitle: 'CGNC Plan & Mappings',
      icon: 'mdi-file-tree-outline',
    },
    backfill: {
      titleKey: 'fec_tab_backfill',
      fallbackTitle: 'Backfill & Opening',
      icon: 'mdi-database-sync-outline',
    },
  },
  // 13. Spare Parts Store
  spare_parts_management: {
    movements: {
      titleKey: 'spare_parts_movements_journal',
      fallbackTitle: 'Stock Movements Journal',
      icon: 'mdi-swap-vertical-bold',
    },
    categories: {
      titleKey: 'spare_parts_categories_locations',
      fallbackTitle: 'Categories & Locations',
      icon: 'mdi-shape-outline',
    },
  },
  // 14. User & Role Management
  admin_users: {
    roles: {
      titleKey: 'roles',
      fallbackTitle: 'Roles',
      icon: 'mdi-shield-lock-outline',
    },
    mail: {
      titleKey: 'nav_tab_mail_recovery',
      fallbackTitleKey: 'mail_and_recovery',
      fallbackTitle: 'Mail & Recovery',
      icon: 'mdi-email-lock-outline',
    },
  },
  // 15. Audit Log Center
  audit_logs: {
    general_audit: {
      titleKey: 'nav_tab_general_audit',
      fallbackTitleKey: 'audit_source_general_audit',
      fallbackTitle: 'General Audit',
      icon: 'mdi-history',
    },
    ai_mutations: {
      titleKey: 'nav_tab_ai_mutations',
      fallbackTitleKey: 'audit_source_ai_mutations',
      fallbackTitle: 'AI Mutations',
      icon: 'mdi-robot-outline',
    },
    accounting_journal: {
      titleKey: 'nav_tab_accounting_journal',
      fallbackTitleKey: 'audit_source_accounting_journal',
      fallbackTitle: 'Accounting Journal',
      icon: 'mdi-book-open-page-variant-outline',
    },
    ai_tool_calls: {
      titleKey: 'nav_tab_ai_tool_calls',
      fallbackTitleKey: 'audit_source_ai_tool_calls',
      fallbackTitle: 'AI Tool Calls',
      icon: 'mdi-console-line',
    },
  },
  // 16. Fortnight Management
  fortnight_management: {
    calendar: {
      titleKey: 'calendar_and_entry',
      fallbackTitle: 'Calendar & Entry',
      icon: 'mdi-calendar-month-outline',
    },
    breakdown: {
      titleKey: 'activity_breakdown',
      fallbackTitle: 'Activity Breakdown',
      icon: 'mdi-chart-box-outline',
    },
  },
  // 17. Workforce Absence & Movements
  workforce_absence_movement: {
    absent: {
      titleKey: 'absent',
      fallbackTitle: 'Absent',
      icon: 'mdi-account-alert-outline',
    },
    active: {
      titleKey: 'active',
      fallbackTitle: 'Active',
      icon: 'mdi-account-check-outline',
    },
    left_company: {
      titleKey: 'left_company',
      fallbackTitle: 'Left Company',
      icon: 'mdi-account-arrow-right-outline',
    },
  },
  // 18. Param: Charges
  charge_management: {
    details: {
      titleKey: 'detail_charge_categories',
      fallbackTitle: 'Detail Categories',
      icon: 'mdi-format-list-checks',
    },
  },
  // 19. Param: Production
  production_management: {
    details: {
      titleKey: 'detail_production_categories',
      fallbackTitle: 'Detail Categories',
      icon: 'mdi-format-list-checks',
    },
  },
  // 20. Param: Shipping
  shipping_management: {
    details: {
      titleKey: 'detail_shipping_categories',
      fallbackTitle: 'Detail Categories',
      icon: 'mdi-format-list-checks',
    },
  },
  // 21. Param: Fish
  fish_management: {
    types: {
      titleKey: 'fish_types',
      fallbackTitle: 'Fish Types',
      icon: 'mdi-fish',
    },
    process_types: {
      titleKey: 'process_types',
      fallbackTitle: 'Process Types',
      icon: 'mdi-cog-outline',
    },
  },
  // 22. Param: Warehouses
  warehouse_management: {
    categories: {
      titleKey: 'categories',
      fallbackTitle: 'Categories',
      icon: 'mdi-tag-multiple-outline',
    },
    sejour: {
      titleKey: 'sejour_rates',
      fallbackTitle: 'Storage Tariff',
      icon: 'mdi-calendar-clock',
    },
  },
  // 23. Param: Fortnight Settings
  fortnight_settings: {
    absence: {
      titleKey: 'absence_settings',
      fallbackTitle: 'Absence Settings',
      icon: 'mdi-account-clock-outline',
    },
    info: {
      titleKey: 'how_it_works',
      fallbackTitle: 'How It Works',
      icon: 'mdi-information-outline',
    },
  },
  // 24. Param: Static Charges
  static_charge_management: {
    info: {
      titleKey: 'how_it_works',
      fallbackTitle: 'How It Works',
      icon: 'mdi-information-outline',
    },
  },
  // 25. Param: Custom Charts
  chart_management: {
    studio: {
      titleKey: 'chart_studio',
      fallbackTitle: 'Chart Studio',
      icon: 'mdi-pencil-ruler',
    },
    templates: {
      titleKey: 'quick_templates',
      fallbackTitle: 'Starter Templates',
      icon: 'mdi-creation',
    },
  },
  // 26. Quality Control Hub
  quality_control: {
    all: {
      titleKey: 'qc_tab_all',
      fallbackTitle: 'All Inspections',
      icon: 'mdi-clipboard-list-outline',
    },
    pending: {
      titleKey: 'qc_tab_pending',
      fallbackTitle: 'Pending Approvals',
      icon: 'mdi-clock-alert-outline',
    },
    analytics: {
      titleKey: 'qc_tab_analytics',
      fallbackTitle: 'Quality Analytics',
      icon: 'mdi-chart-arc',
    },
  },
  // 27. Param: Quality Management
  quality_management: {
    parameters: {
      titleKey: 'qm_tab_parameters',
      fallbackTitle: 'Parameters Catalog',
      icon: 'mdi-tune-variant',
    },
    templates: {
      titleKey: 'qm_tab_templates',
      fallbackTitle: 'Inspection Templates',
      icon: 'mdi-clipboard-text-multiple-outline',
    },
    policy: {
      titleKey: 'qm_tab_policy',
      fallbackTitle: 'QC Policy & Certificate',
      icon: 'mdi-shield-check-outline',
    },
  },
};

function translate(key, fallback, fallbackKey = null) {
  if (key && i18n?.global?.te && i18n.global.te(key)) {
    const val = i18n.global.t(key);
    if (val && val !== key) return val;
  }
  if (fallbackKey && i18n?.global?.te && i18n.global.te(fallbackKey)) {
    const val = i18n.global.t(fallbackKey);
    if (val && val !== fallbackKey) return val;
  }
  if (key && !i18n?.global?.te && typeof i18n?.global?.t === 'function') {
    const val = i18n.global.t(key);
    if (val && val !== key) return val;
  }
  return fallback || key;
}

function extractTabKey(route) {
  if (!route || typeof route !== 'object') return '';
  const raw = route.query?.tab;
  const val = Array.isArray(raw) ? raw[0] : raw;
  if (val === undefined || val === null || val === '') return '';
  return String(val);
}

/**
 * Returns metadata for a route: { title, section, icon, color, moduleKey, siblings, tab }
 */
export function getRouteMetadata(route) {
  const routeName = typeof route === 'string' ? route : route?.name;
  if (!routeName) {
    return {
      title: 'Page',
      section: 'App',
      icon: 'mdi-file-document-outline',
      color: '#1E88E5',
      moduleKey: null,
      siblings: [],
      tab: null,
    };
  }

  const tabKey = extractTabKey(route);
  const tabMeta = tabKey ? TAB_METADATA[routeName]?.[tabKey] || null : null;

  // Look for route inside MODULE_DEFINITIONS
  for (const mod of MODULE_DEFINITIONS) {
    const match = mod.routes.find((r) => r.name === routeName && !r.isSiblingOnly);
    if (match) {
      const section = translate(mod.sectionKey, mod.fallbackSection);
      const baseTitle = translate(match.titleKey, match.fallbackTitle);
      const title = tabMeta
        ? translate(tabMeta.titleKey, tabMeta.fallbackTitle, tabMeta.fallbackTitleKey)
        : baseTitle;
      const icon = tabMeta?.icon || match.icon;
      const color = tabMeta?.color || match.color || mod.color;

      const siblings = mod.routes
        .filter((r) => {
          if (r.hiddenFromSiblings) return false;
          const rTab = r.query?.tab ? String(r.query.tab) : '';
          if (r.name === routeName && rTab === tabKey) return false;
          return true;
        })
        .map((r) => ({
          name: r.name,
          ...(r.query ? { query: { ...r.query } } : {}),
          title: translate(r.titleKey, r.fallbackTitle, r.fallbackTitleKey),
          icon: r.icon,
          color: r.color || mod.color,
        }));

      return {
        title,
        section,
        icon,
        color,
        moduleKey: mod.key,
        siblings,
        tab: tabKey || null,
      };
    }
  }

  // Fallback for unmapped routes (still respects TAB_METADATA if registered)
  const formatted = String(routeName)
    .replace(/[_-]/g, ' ')
    .replace(/\b\w/g, (l) => l.toUpperCase());

  return {
    title: tabMeta
      ? translate(tabMeta.titleKey, tabMeta.fallbackTitle, tabMeta.fallbackTitleKey)
      : formatted,
    section: 'Jupiter',
    icon: tabMeta?.icon || 'mdi-file-document-outline',
    color: tabMeta?.color || '#1E88E5',
    moduleKey: null,
    siblings: [],
    tab: tabKey || null,
  };
}
