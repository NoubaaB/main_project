/**
 * CSP-Safe Declarative UI Component Normalizer, Route Resolver, MDI Guard,
 * and Theme-Adaptive ApexCharts Sanitizer for the BluePrintFish AI Assistant.
 *
 * SECURITY: Contains ZERO `eval`, ZERO `new Function`, and ZERO raw HTML execution.
 */
import { MODULE_DEFINITIONS, getRouteMetadata } from '@/utils/routeMetadata.js';

export const DEFAULT_MDI_ICON = 'mdi-chart-box-outline';
export const AI_PRIMARY_COLOR = '#42A5F5';
export const AI_HERO_GRADIENT = 'linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%)';

export const AI_CHART_PALETTE = [
  '#1565C0',
  '#42A5F5',
  '#00897B',
  '#F59E0B',
  '#6366F1',
  '#EC4899',
  '#10B981',
  '#E65100',
  '#00838F',
  '#8B5CF6',
];

export const CIRCULAR_CHART_TYPES = new Set(['pie', 'donut', 'radialBar', 'polarArea']);
export const CARTESIAN_CHART_TYPES = new Set(['bar', 'line', 'area', 'radar', 'heatmap', 'scatter', 'treemap']);

const MDI_VALID_REGEX = /^mdi-[a-z0-9]+(?:-[a-z0-9]+)*$/;

const MDI_ALIAS_MAP = {
  // Semantic short names & common LLM hallucinations -> verified @mdi/font v7.4.47 names
  money: 'mdi-cash-multiple',
  'mdi-money': 'mdi-cash-multiple',
  cash: 'mdi-cash-multiple',
  currency: 'mdi-cash-multiple',
  revenue: 'mdi-cash-check',
  price: 'mdi-cash-multiple',
  dollar: 'mdi-currency-usd',
  'mdi-dollar': 'mdi-currency-usd',
  euro: 'mdi-currency-eur',
  'mdi-euro': 'mdi-currency-eur',
  dh: 'mdi-cash-multiple',
  mad: 'mdi-cash-multiple',
  weight: 'mdi-scale-balance',
  kg: 'mdi-weight-kilogram',
  scale: 'mdi-scale-balance',
  fish: 'mdi-fish',
  charge: 'mdi-truck-cargo-container',
  charges: 'mdi-truck-cargo-container',
  production: 'mdi-factory',
  factory: 'mdi-factory',
  shipping: 'mdi-package-variant-closed',
  shippings: 'mdi-package-variant-closed',
  truck: 'mdi-truck-delivery',
  warehouse: 'mdi-warehouse',
  warehouses: 'mdi-warehouse',
  storage: 'mdi-warehouse',
  inventory: 'mdi-clipboard-text-clock-outline',
  transfer: 'mdi-swap-horizontal',
  transfers: 'mdi-swap-horizontal',
  spare_parts: 'mdi-tools',
  spare_part: 'mdi-tools',
  parts: 'mdi-tools',
  tools: 'mdi-tools',
  maintenance: 'mdi-wrench-cog-outline',
  invoice: 'mdi-file-document-outline',
  invoices: 'mdi-file-document-multiple',
  receipt: 'mdi-receipt-text-outline',
  'mdi-receipt': 'mdi-receipt-text-outline',
  'mdi-receipt-outline': 'mdi-receipt-text-outline',
  users: 'mdi-account-group-outline',
  'mdi-users': 'mdi-account-group-outline',
  workers: 'mdi-account-group-outline',
  workforce: 'mdi-account-group-outline',
  user: 'mdi-account-outline',
  'mdi-user': 'mdi-account-outline',
  supplier: 'mdi-truck-delivery',
  client: 'mdi-account-tie',
  calendar: 'mdi-calendar-month-outline',
  date: 'mdi-calendar-month-outline',
  clock: 'mdi-clock-outline',
  chart: 'mdi-chart-box-outline',
  analytics: 'mdi-chart-box-outline',
  'mdi-analytics': 'mdi-chart-box-outline',
  'mdi-bar-chart': 'mdi-chart-bar',
  'mdi-line-chart': 'mdi-chart-line',
  'mdi-pie-chart': 'mdi-chart-pie',
  'mdi-chart-pie-outline': 'mdi-chart-pie',
  'mdi-chart-bar-stacked': 'mdi-chart-bar',
  bar: 'mdi-chart-bar',
  line: 'mdi-chart-line',
  area: 'mdi-chart-areaspline',
  pie: 'mdi-chart-pie',
  donut: 'mdi-chart-donut',
  scatter: 'mdi-chart-scatter-plot',
  trend_up: 'mdi-trending-up',
  'mdi-trend-up': 'mdi-trending-up',
  up: 'mdi-trending-up',
  trend_down: 'mdi-trending-down',
  'mdi-trend-down': 'mdi-trending-down',
  down: 'mdi-trending-down',
  alert: 'mdi-alert-outline',
  warning: 'mdi-alert-outline',
  'mdi-warning': 'mdi-alert-outline',
  error: 'mdi-alert-circle-outline',
  danger: 'mdi-alert-circle-outline',
  'mdi-danger': 'mdi-alert-circle-outline',
  success: 'mdi-check-circle-outline',
  check: 'mdi-check-circle-outline',
  'mdi-check-mark': 'mdi-check-circle-outline',
  info: 'mdi-information-outline',
  bell: 'mdi-bell-ring-outline',
  trigger: 'mdi-bell-ring-outline',
  excel: 'mdi-microsoft-excel',
  'mdi-excel': 'mdi-microsoft-excel',
  spreadsheet: 'mdi-microsoft-excel',
  csv: 'mdi-file-delimited-outline',
  export: 'mdi-file-download-outline',
  download: 'mdi-file-download-outline',
  table: 'mdi-table-large',
  database: 'mdi-database-search-outline',
  sql: 'mdi-database-search-outline',
  route: 'mdi-open-in-new',
  link: 'mdi-open-in-new',
  open: 'mdi-open-in-new',
  'mdi-arrow-up-right': 'mdi-arrow-top-right',
  dashboard: 'mdi-view-dashboard-outline',
  'mdi-dashboard': 'mdi-view-dashboard-outline',
  home: 'mdi-home-variant-outline',
  settings: 'mdi-cog-outline',
  'mdi-settings': 'mdi-cog-outline',
  cog: 'mdi-cog-outline',
  domain: 'mdi-domain',
  building: 'mdi-domain',
  'mdi-building': 'mdi-domain',
  boxes: 'mdi-package-variant-closed',
  'mdi-boxes': 'mdi-package-variant-closed',
  robot: 'mdi-robot-outline',
  ai: 'mdi-robot-outline',
  brain: 'mdi-brain',
  sparkles: 'mdi-creation',
  percent: 'mdi-percent-outline',
  'mdi-percent-box': 'mdi-percent-outline',
  tax: 'mdi-percent-outline',
  tva: 'mdi-percent-outline',
  calculator: 'mdi-calculator-variant-outline',
};

const KNOWN_ROUTE_CATALOG = [
  { name: 'index', path: '/', icon: 'mdi-home-variant-outline', color: '#1E88E5' },
  { name: 'main_dashboard', path: '/main-dashboard', icon: 'mdi-chart-box-outline', color: '#1E88E5' },
  { name: 'jupiter_dashboard', path: '/jupiter-dashboard', icon: 'mdi-orbit-variant', color: '#1E88E5' },
  { name: 'user_statistics', path: '/user-statistics', icon: 'mdi-chart-timeline-variant-shimmer', color: '#1E88E5' },
  { name: 'profile_settings', path: '/profile', icon: 'mdi-account-cog-outline', color: '#5C6BC0' },
  { name: 'admin_users', path: '/admin/users', icon: 'mdi-shield-account', color: '#5C6BC0' },
  // Charges
  { name: 'list_charge', path: '/charges/list_charge', icon: 'mdi-truck-cargo-container', color: '#42A5F5' },
  { name: 'add_charge', path: '/charges/add_charge', icon: 'mdi-plus-circle-outline', color: '#42A5F5' },
  // Production
  { name: 'production_list', path: '/production/list', icon: 'mdi-factory', color: '#00897B' },
  { name: 'add_production', path: '/production/add', icon: 'mdi-plus-circle-outline', color: '#00897B' },
  { name: 'charge_production_management', path: '/production/charge-management', icon: 'mdi-link-variant', color: '#00897B' },
  // Shippings
  { name: 'list_shipping', path: '/shippings/list_shipping', icon: 'mdi-package-variant-closed', color: '#4643a0' },
  { name: 'add_shipping', path: '/shippings/add_shipping', icon: 'mdi-plus-circle-outline', color: '#4643a0' },
  // Inventory & Transfers
  { name: 'list_inventory', path: '/inventory/list', icon: 'mdi-clipboard-text-clock-outline', color: '#6D4C41' },
  { name: 'add_inventory', path: '/inventory/add', icon: 'mdi-sticker-plus-outline', color: '#6D4C41' },
  { name: 'list_warehouse_transfer', path: '/warehouse-transfers/list', icon: 'mdi-swap-horizontal', color: '#F9A825' },
  // Spare Parts Storekeeper
  { name: 'spare_parts_management', path: '/spare-parts', icon: 'mdi-tools', color: '#2563EB' },
  // Invoices & Settlements
  { name: 'list_supplier_invoice', path: '/supplier_invoice/list_supplier_invoice', icon: 'mdi-file-document-multiple', color: '#E65100' },
  { name: 'supplier_payment_orders', path: '/supplier_invoice/payment_orders', icon: 'mdi-bank-transfer-out', color: '#E65100' },
  { name: 'supplier_settlement', path: '/supplier_invoice/supplier_settlement', icon: 'mdi-cash-register', color: '#E65100' },
  { name: 'list_client_invoice', path: '/client_invoice/list_client_invoice', icon: 'mdi-file-document-multiple', color: '#00838F' },
  { name: 'client_settlement', path: '/client_invoice/client_settlement', icon: 'mdi-cash-register', color: '#00838F' },
  { name: 'order_transfers_page', path: '/order-transfers', icon: 'mdi-bank-transfer', color: '#00838F' },
  // Warehouses
  { name: 'warehouses', path: '/warehouses', icon: 'mdi-warehouse', color: '#a21ee5' },
  { name: 'storage_invoices', path: '/storage-invoices', icon: 'mdi-receipt-text-outline', color: '#a21ee5' },
  // Workforce
  { name: 'workforce_management', path: '/workforce/management', icon: 'mdi-account-multiple', color: '#1565C0' },
  { name: 'corporal_management', path: '/workforce/corporals', icon: 'mdi-account-tie', color: '#1565C0' },
  { name: 'team_management', path: '/workforce/teams', icon: 'mdi-account-group', color: '#1565C0' },
  { name: 'section_management', path: '/workforce/sections', icon: 'mdi-sitemap-outline', color: '#1565C0' },
  { name: 'fortnight_management', path: '/workforce/fortnight', icon: 'mdi-calendar-month', color: '#1565C0' },
  { name: 'workforce_statistics', path: '/workforce/statistics', icon: 'mdi-chart-bar', color: '#1565C0' },
  { name: 'workforce_absence_movement', path: '/workforce/absence-movement', icon: 'mdi-account-clock-outline', color: '#1565C0' },
  // Parameters
  { name: 'warehouse_management', path: '/parameters/warehouse-management', icon: 'mdi-warehouse', color: '#5C6BC0' },
  { name: 'fish_management', path: '/parameters/fish-management', icon: 'mdi-fish', color: '#5C6BC0' },
  { name: 'charge_management', path: '/parameters/charge-management', icon: 'mdi-shape-outline', color: '#5C6BC0' },
  { name: 'shipping_management', path: '/parameters/shipping-management', icon: 'mdi-tag-multiple-outline', color: '#5C6BC0' },
  { name: 'production_management', path: '/parameters/production-management', icon: 'mdi-cog-outline', color: '#5C6BC0' },
  { name: 'detail_inventory_category_management', path: '/parameters/detail-inventory-category-management', icon: 'mdi-clipboard-text-clock-outline', color: '#5C6BC0' },
  { name: 'warehouse_transfer_category_management', path: '/parameters/warehouse-transfer-category-management', icon: 'mdi-swap-horizontal', color: '#5C6BC0' },
  { name: 'guano_management', path: '/parameters/guano-management', icon: 'mdi-leaf', color: '#5C6BC0' },
  { name: 'package_management', path: '/parameters/package-management', icon: 'mdi-package-variant-closed', color: '#5C6BC0' },
  { name: 'bank_name_management', path: '/parameters/bank-name-management', icon: 'mdi-bank', color: '#5C6BC0' },
  { name: 'company_settings', path: '/parameters/company-settings', icon: 'mdi-domain', color: '#5C6BC0' },
  { name: 'fortnight_settings', path: '/parameters/fortnight-settings', icon: 'mdi-calendar-clock', color: '#5C6BC0' },
  { name: 'chart_management', path: '/parameters/chart-management', icon: 'mdi-chart-areaspline', color: '#5C6BC0' },
  { name: 'static_charge_management', path: '/parameters/static-charge-management', icon: 'mdi-cash-lock-open', color: '#5C6BC0' },
  { name: 'cost_configuration_management', path: '/parameters/cost-configuration-management', icon: 'mdi-calculator-variant-outline', color: '#5C6BC0' },
  { name: 'client_management', path: '/parameters/client-management', icon: 'mdi-account-tie', color: '#5C6BC0' },
  { name: 'supplier_management', path: '/parameters/supplier-management', icon: 'mdi-truck-delivery', color: '#5C6BC0' },
];

const ROUTE_PATH_ALIASES = {
  '/charges': '/charges/list_charge',
  '/charges/list': '/charges/list_charge',
  '/charges/create': '/charges/add_charge',
  '/productions': '/production/list',
  '/productions/list': '/production/list',
  '/productions/create': '/production/add',
  '/productions/add': '/production/add',
  '/production/add_production': '/production/add',
  '/shippings': '/shippings/list_shipping',
  '/shippings/list': '/shippings/list_shipping',
  '/shippings/create': '/shippings/add_shipping',
  '/inventory': '/inventory/list',
  '/warehouse-transfers': '/warehouse-transfers/list',
  '/warehouse_transfer': '/warehouse-transfers/list',
  '/warehouse_transfers': '/warehouse-transfers/list',
  '/spare_parts': '/spare-parts',
  '/spare-parts/catalog': '/spare-parts',
  '/spare-parts/movements': '/spare-parts',
  '/spare-parts/categories': '/spare-parts',
  '/spare-part-movements': '/spare-parts',
  '/magasin-pieces': '/spare-parts',
  '/supplier_invoice': '/supplier_invoice/list_supplier_invoice',
  '/list_supplier_invoice': '/supplier_invoice/list_supplier_invoice',
  '/client_invoice': '/client_invoice/list_client_invoice',
  '/list_client_invoice': '/client_invoice/list_client_invoice',
  '/workforce': '/workforce/management',
  '/workforces': '/workforce/management',
  '/fortnight': '/workforce/fortnight',
  '/fortnights': '/workforce/fortnight',
  '/workforce/fortnights': '/workforce/fortnight',
  '/workforce_absence_movement': '/workforce/absence-movement',
  '/dashboard': '/main-dashboard',
  '/dashboards': '/main-dashboard',
  '/clients': '/parameters/client-management',
  '/suppliers': '/parameters/supplier-management',
  '/charge_category': '/parameters/charge-management',
  '/shipping_category': '/parameters/shipping-management',
  '/production_category': '/parameters/production-management',
};

const ALLOWED_VUETIFY_TAGS = new Set([
  'v-row',
  'v-col',
  'v-card',
  'v-card-title',
  'v-card-subtitle',
  'v-card-text',
  'v-card-actions',
  'v-sheet',
  'v-avatar',
  'v-chip',
  'v-icon',
  'v-btn',
  'v-alert',
  'v-divider',
  'v-progress-linear',
  'v-progress-circular',
  'v-list',
  'v-list-item',
  'v-list-item-title',
  'v-list-item-subtitle',
  'v-table',
  'v-tabs',
  'v-tab',
  'v-badge',
  'v-spacer',
  'div',
  'span',
  'p',
  'strong',
  'small',
]);

const ALLOWED_VUETIFY_PROPS = new Set([
  'cols', 'xs', 'sm', 'md', 'lg', 'xl',
  'dense', 'noGutters', 'no-gutters', 'align', 'justify',
  'variant', 'color', 'bgColor', 'bg-color', 'size', 'density', 'rounded', 'elevation', 'border',
  'icon', 'prependIcon', 'prepend-icon', 'appendIcon', 'append-icon',
  'title', 'subtitle', 'text', 'type', 'modelValue', 'model-value',
  'value', 'max', 'height', 'width', 'minWidth', 'min-width', 'maxWidth', 'max-width',
  'class', 'block', 'disabled', 'tonal', 'flat', 'outlined', 'closable',
  'lines', 'striped', 'hover', 'inline', 'dot', 'content', 'indeterminate',
]);

const NON_FUNCTION_APEX_KEYS = new Set(['formatter', 'custom']);

/**
 * Safely resolve an MDI icon string to a guaranteed valid mdi-* token.
 */
export function resolveMdiIcon(icon, fallback = DEFAULT_MDI_ICON) {
  const safeFallback = typeof fallback === 'string' && MDI_VALID_REGEX.test(fallback)
    ? fallback
    : DEFAULT_MDI_ICON;

  if (!icon || typeof icon !== 'string') {
    return safeFallback;
  }

  let cleaned = icon
    .trim()
    .toLowerCase()
    .replace(/^mdi[:\s]+/, 'mdi-')
    .replace(/[_\s]+/g, '-')
    .replace(/[^a-z0-9-]/g, '')
    .replace(/-+/g, '-')
    .replace(/^-|-$/g, '');

  if (!cleaned) {
    return safeFallback;
  }

  if (MDI_ALIAS_MAP[cleaned]) {
    return MDI_ALIAS_MAP[cleaned];
  }

  if (!cleaned.startsWith('mdi-')) {
    const withPrefix = `mdi-${cleaned}`;
    if (MDI_ALIAS_MAP[withPrefix]) {
      return MDI_ALIAS_MAP[withPrefix];
    }
    cleaned = withPrefix;
  }

  if (MDI_ALIAS_MAP[cleaned]) {
    return MDI_ALIAS_MAP[cleaned];
  }

  if (cleaned.length > 64 || !MDI_VALID_REGEX.test(cleaned)) {
    return safeFallback;
  }

  return cleaned;
}

/**
 * Convert arbitrary input to a finite number safely.
 */
export function toFiniteNumber(val, fallback = 0) {
  if (typeof val === 'number') {
    return Number.isFinite(val) ? val : fallback;
  }
  if (typeof val === 'boolean' || val === null || val === undefined) {
    return fallback;
  }
  const str = String(val)
    .replace(/\u00A0|\u202F/g, '')
    .replace(/\s+/g, '')
    .replace(/,/g, '.')
    .replace(/[^0-9.-]/g, '');
  if (!str || str === '-' || str === '.') {
    return fallback;
  }
  const parsed = Number(str);
  return Number.isFinite(parsed) ? parsed : fallback;
}

/**
 * Infer formatting unit ('currency', 'kg', 'ton', 'percent', 'integer', 'number') from a hint string.
 * Uses strict non-letter boundaries so substrings like "ht" inside "weight" NEVER false-match currency.
 */
export function detectUnitFromHint(hint, fallback = 'number') {
  if (!hint || typeof hint !== 'string') return fallback;
  const h = hint.toLowerCase().trim();
  if (!h) return fallback;

  if (['currency', 'dh', 'dhs', 'mad', 'dirham', 'dirhams', 'money', 'price', 'amount', 'eur', 'usd'].includes(h)) return 'currency';
  if (['kg', 'kilogram', 'kilograms', 'weight', 'poids', 'peso'].includes(h)) return 'kg';
  if (['ton', 'tons', 'tonne', 'tonnes', 't'].includes(h)) return 'ton';
  if (['percent', '%', 'pct', 'rate', 'ratio', 'yield'].includes(h)) return 'percent';
  if (['integer', 'int', 'count', 'qty'].includes(h)) return 'integer';

  // Match weight/kg and ton with strict non-letter boundaries before checking currency/ht
  if (/(?:^|[^a-z])(kg|kilogram|kilograms|weight|poids|tonnage|biomass|peso)(?:[^a-z]|$)/.test(h)) return 'kg';
  if (/(?:^|[^a-z])(ton|tons|tonne|tonnes)(?:[^a-z]|$)/.test(h)) return 'ton';
  if (/%|(?:^|[^a-z])(percent|pct|pourcent|yield|rendement|taux|rate|fill_rate|share)(?:[^a-z]|$)/.test(h)) return 'percent';
  if (/(?:^|[^a-z])(dh|dhs|mad|dirham|dirhams|price|amount|cost|total_price|ttc|ht|tva|revenue|montant|prix|facture|balance|solde|currency|eur|usd)(?:[^a-z]|$)/.test(h)) return 'currency';
  if (/(?:^|[^a-z])(count|rows|total_rows|nombre|nb|qty|quantity|records|boxes)(?:[^a-z]|$)/.test(h)) return 'integer';

  return fallback;
}

/**
 * Format numeric values cleanly for DH / kg / % / numbers across tooltips, axes, KPIs, and tables.
 */
export function formatAiMetricValue(val, unit = 'number', options = {}) {
  if (val === null || val === undefined || val === '') {
    return '—';
  }
  const num = typeof val === 'number' ? val : toFiniteNumber(val, NaN);
  if (!Number.isFinite(num)) {
    return String(val);
  }

  const normalizedUnit = detectUnitFromHint(String(unit || ''), 'number');
  const currencyLabel = options.currencyLabel || 'DH';
  const isInteger = Math.abs(num - Math.round(num)) < 1e-9;

  const formattedNum = new Intl.NumberFormat('fr-FR', {
    minimumFractionDigits: normalizedUnit === 'currency' ? (isInteger ? 0 : 2) : (normalizedUnit === 'integer' ? 0 : (isInteger ? 0 : 2)),
    maximumFractionDigits: normalizedUnit === 'integer' ? 0 : 2,
  })
    .format(num)
    .replace(/\u202F|\u00A0/g, ' ');

  if (normalizedUnit === 'currency') return `${formattedNum} ${currencyLabel}`;
  if (normalizedUnit === 'kg') return `${formattedNum} kg`;
  if (normalizedUnit === 'ton') return `${formattedNum} t`;
  if (normalizedUnit === 'percent') return `${formattedNum}%`;
  return formattedNum;
}

/**
 * Sanitize color strings (hex or rgb/rgba) with safe theme-friendly fallback.
 */
export function resolveSafeColor(color, fallback = AI_PRIMARY_COLOR) {
  if (!color || typeof color !== 'string') return fallback;
  const trimmed = color.trim();
  if (/^#[0-9a-fA-F]{3,8}$/.test(trimmed)) return trimmed;
  if (/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(\s*,\s*(0|1|0?\.\d+))?\s*\)$/.test(trimmed)) return trimmed;
  if (/^(primary|secondary|success|warning|error|info|teal|blue|indigo|cyan|orange|amber|purple|brown|red-lighten-1|blue-darken-2|teal-darken-1)$/.test(trimmed)) {
    return trimmed;
  }
  return fallback;
}

/**
 * Resolve an internal app route path or route name safely against known ERP routes.
 */
export function resolveSafeRoute(input) {
  if (!input) return null;
  const rawObj = typeof input === 'string' ? { route_path: input } : input;
  if (typeof rawObj !== 'object') return null;

  const rawPath = String(rawObj.route_path || rawObj.routePath || rawObj.path || rawObj.to || '').trim();
  const rawName = String(rawObj.route_name || rawObj.routeName || rawObj.name || '').trim();

  // Reject unsafe URLs
  if (rawPath && (/^(?:javascript|data|vbscript):/i.test(rawPath) || /^https?:\/\//i.test(rawPath) || rawPath.startsWith('//'))) {
    return null;
  }

  let cleanPath = rawPath;
  if (cleanPath && !cleanPath.startsWith('/') && !rawName) {
    cleanPath = `/${cleanPath}`;
  }

  // Strip query string temporarily for catalog lookup
  const [pathOnly, queryStr] = cleanPath.split('?');
  const normalizedPathOnly = pathOnly ? (ROUTE_PATH_ALIASES[pathOnly.toLowerCase()] || pathOnly) : '';

  let matched = null;
  if (rawName) {
    matched = KNOWN_ROUTE_CATALOG.find(r => r.name === rawName);
  }
  if (!matched && normalizedPathOnly) {
    matched = KNOWN_ROUTE_CATALOG.find(r => r.path === normalizedPathOnly)
      || KNOWN_ROUTE_CATALOG.find(r => normalizedPathOnly.startsWith(r.path) && r.path !== '/');
  }

  // Fallback check against dynamic detail routes like /charges/view_charge/12
  const dynamicValidPattern = /^\/(?:charges\/(?:edit_charge|view_charge)|production\/(?:edit|view)|shippings\/(?:edit_shipping|view_shipping)|inventory\/edit|warehouse-transfers\/edit)\/\d+$/i;
  const isKnownStatic = Boolean(matched);
  const isKnownDynamic = dynamicValidPattern.test(normalizedPathOnly);

  if (!isKnownStatic && !isKnownDynamic && !normalizedPathOnly) {
    return null;
  }

  const finalPath = normalizedPathOnly
    ? (queryStr ? `${normalizedPathOnly}?${queryStr}` : normalizedPathOnly)
    : matched.path;

  const meta = matched ? getRouteMetadata(matched.name) : null;

  // Also cross-check MODULE_DEFINITIONS for exact title/icon if available
  let moduleTitle = meta?.title || '';
  if (!moduleTitle && matched) {
    for (const mod of MODULE_DEFINITIONS) {
      const mRoute = mod.routes.find(r => r.name === matched.name);
      if (mRoute) {
        moduleTitle = mRoute.fallbackTitle;
        break;
      }
    }
  }

  return {
    routePath: finalPath,
    routeName: matched?.name || rawName || null,
    query: rawObj.query && typeof rawObj.query === 'object' ? { ...rawObj.query } : undefined,
    icon: resolveMdiIcon(rawObj.icon || meta?.icon || matched?.icon, 'mdi-open-in-new'),
    color: resolveSafeColor(rawObj.color || meta?.color || matched?.color, AI_PRIMARY_COLOR),
    section: meta?.section || 'Jupiter',
    defaultTitle: moduleTitle || finalPath,
    valid: isKnownStatic || isKnownDynamic,
  };
}

/**
 * Normalize ApexCharts type strings and extract horizontal/stacked flags.
 */
export function normalizeApexChartType(rawType, rawOptions = {}) {
  const raw = String(rawType || rawOptions?.chart?.type || 'bar').trim();
  const lower = raw.toLowerCase();

  let type = 'bar';
  let isHorizontal = Boolean(rawOptions?.plotOptions?.bar?.horizontal);
  let isStacked = Boolean(rawOptions?.chart?.stacked);

  if (lower === 'column' || lower === 'bar') {
    type = 'bar';
  } else if (lower === 'horizontal_bar' || lower === 'horizontalbar') {
    type = 'bar';
    isHorizontal = true;
  } else if (lower === 'stacked_bar' || lower === 'stackedbar') {
    type = 'bar';
    isStacked = true;
  } else if (lower === 'doughnut' || lower === 'donut') {
    type = 'donut';
  } else if (lower === 'radialbar' || lower === 'radial_bar' || lower === 'radial' || lower === 'gauge') {
    type = 'radialBar';
  } else if (lower === 'polararea' || lower === 'polar_area' || lower === 'polar') {
    type = 'polarArea';
  } else if (lower === 'mixed' || lower === 'combo') {
    type = 'line';
  } else if (CIRCULAR_CHART_TYPES.has(raw) || CARTESIAN_CHART_TYPES.has(raw)) {
    type = raw;
  } else if (CIRCULAR_CHART_TYPES.has(lower) || CARTESIAN_CHART_TYPES.has(lower)) {
    type = lower;
  }

  return { type, isHorizontal, isStacked, originalType: raw };
}

/**
 * Normalize circular chart series (`pie`, `donut`, `radialBar`, `polarArea`) into a flat finite number[].
 */
export function normalizeCircularSeries(series, categories = []) {
  if (series === null || series === undefined) return [];

  let items = [];
  if (Array.isArray(series)) {
    items = series;
  } else if (typeof series === 'object' && Array.isArray(series.data)) {
    items = series.data;
  } else if (typeof series === 'object' && Array.isArray(series.values)) {
    items = series.values;
  } else if (typeof series === 'number') {
    return Number.isFinite(series) ? [series] : [];
  } else {
    return [];
  }

  if (items.length === 0) return [];

  // Unwrap [{ name: 'Series 1', data: [10, 20, 30] }]
  if (items.length === 1 && items[0] && typeof items[0] === 'object' && Array.isArray(items[0].data)) {
    items = items[0].data;
  } else if (items.every(it => it && typeof it === 'object' && Array.isArray(it.data))) {
    // Multiple series objects passed to circular chart -> sum each or unwrap first if only labels align
    if (Array.isArray(categories) && categories.length === items[0].data.length && items.length === 1) {
      items = items[0].data;
    } else {
      items = items.map(it => it.data.reduce((acc, v) => acc + toFiniteNumber(v, 0), 0));
    }
  }

  const out = items.map((entry) => {
    if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
      const candidate = entry.value ?? entry.y ?? entry.total ?? entry.amount ?? entry.count ?? 0;
      return Math.max(0, toFiniteNumber(candidate, 0));
    }
    return Math.max(0, toFiniteNumber(entry, 0));
  });

  if (Array.isArray(categories) && categories.length > 0 && out.length > categories.length) {
    return out.slice(0, categories.length);
  }
  return out;
}

/**
 * Extract aligned string labels for circular charts (`pie`, `donut`, `radialBar`, `polarArea`).
 */
export function extractCircularLabels(series, categories = []) {
  if (Array.isArray(categories) && categories.length > 0) {
    return categories.map(c => String(c ?? ''));
  }

  const items = Array.isArray(series) ? series : [];
  if (items.length === 0) return [];

  if (items.length === 1 && items[0] && typeof items[0] === 'object' && Array.isArray(items[0].data)) {
    return items[0].data.map((pt, idx) => (
      (pt && typeof pt === 'object' ? (pt.label || pt.name || pt.x) : null) || `Item ${idx + 1}`
    ));
  }

  if (items.every(it => it && typeof it === 'object' && !Array.isArray(it))) {
    return items.map((it, idx) => String(it.label ?? it.name ?? it.x ?? `Item ${idx + 1}`));
  }

  return items.map((_, idx) => `Item ${idx + 1}`);
}

/**
 * Normalize cartesian series (`bar`, `line`, `area`, `radar`, `heatmap`, `scatter`, `treemap`).
 */
export function normalizeCartesianSeries(series, categories = [], chartType = 'bar') {
  if (!series) return [];

  let list = Array.isArray(series) ? series : [series];
  if (list.length === 0) return [];

  // Flat numeric array: [10, 20, 30] -> [{ name: 'Value', data: [10, 20, 30] }]
  if (list.every(item => typeof item !== 'object' || item === null)) {
    list = [{ name: 'Value', data: list }];
  } else if (list.every(item => item && typeof item === 'object' && !Array.isArray(item.data))) {
    // Array of point objects [{ label/x, value/y }]
    const points = list.map((pt, idx) => ({
      x: String(pt.x ?? pt.label ?? pt.name ?? categories[idx] ?? `#${idx + 1}`),
      y: toFiniteNumber(pt.y ?? pt.value ?? pt.amount ?? pt.total ?? 0, 0),
    }));
    if (chartType === 'treemap' || chartType === 'heatmap' || chartType === 'scatter') {
      return [{ name: 'Data', data: points }];
    }
    return [{ name: 'Value', data: points.map(p => p.y) }];
  }

  return list.map((s, idx) => {
    const rawData = Array.isArray(s.data) ? s.data : [];
    let normalizedData;

    if (chartType === 'scatter') {
      normalizedData = rawData.map((pt, pIdx) => {
        if (Array.isArray(pt)) {
          return [toFiniteNumber(pt[0], pIdx), toFiniteNumber(pt[1], 0)];
        }
        if (pt && typeof pt === 'object') {
          return { x: toFiniteNumber(pt.x, pIdx), y: toFiniteNumber(pt.y ?? pt.value, 0) };
        }
        return [pIdx, toFiniteNumber(pt, 0)];
      });
    } else if (chartType === 'treemap' || chartType === 'heatmap') {
      normalizedData = rawData.map((pt, pIdx) => {
        if (pt && typeof pt === 'object' && !Array.isArray(pt)) {
          return {
            x: String(pt.x ?? pt.label ?? pt.name ?? categories[pIdx] ?? `#${pIdx + 1}`),
            y: toFiniteNumber(pt.y ?? pt.value, 0),
          };
        }
        return {
          x: String(categories[pIdx] ?? `#${pIdx + 1}`),
          y: toFiniteNumber(pt, 0),
        };
      });
    } else {
      normalizedData = rawData.map((pt) => {
        if (pt === null && (chartType === 'line' || chartType === 'area')) {
          return null;
        }
        if (pt && typeof pt === 'object' && !Array.isArray(pt)) {
          const val = pt.y ?? pt.value ?? pt.amount ?? pt.total;
          return val === null && (chartType === 'line' || chartType === 'area')
            ? null
            : toFiniteNumber(val, 0);
        }
        return toFiniteNumber(pt, 0);
      });
    }

    const out = {
      name: String(s.name || s.label || `Series ${idx + 1}`),
      data: normalizedData,
    };

    if (s.type && ['column', 'bar', 'line', 'area'].includes(String(s.type).toLowerCase())) {
      out.type = String(s.type).toLowerCase() === 'bar' ? 'column' : String(s.type).toLowerCase();
    }
    if (s.color && typeof s.color === 'string' && /^#[0-9a-fA-F]{3,8}$/.test(s.color.trim())) {
      out.color = s.color.trim();
    }

    return out;
  });
}

/**
 * Recursively clone a plain object and strip any non-function `formatter`, `custom`,
 * or invalid `events` callbacks so ApexCharts never crashes with `TypeError: d is not a function`
 * or `total.formatter is not a function`.
 */
function stripUnsafeApexCallbacks(value, depth = 0) {
  if (depth > 12 || value === null || value === undefined) return undefined;
  if (typeof value === 'function') return value;
  if (typeof value !== 'object') return value;

  if (Array.isArray(value)) {
    return value.map(item => stripUnsafeApexCallbacks(item, depth + 1)).filter(v => v !== undefined);
  }

  const out = {};
  for (const [key, val] of Object.entries(value)) {
    if (key === '__proto__' || key === 'constructor' || key === 'prototype') continue;

    if (NON_FUNCTION_APEX_KEYS.has(key)) {
      if (typeof val === 'function') {
        out[key] = val;
      }
      // Drop string/boolean/object formatters cleanly
      continue;
    }

    if (key === 'events' && val && typeof val === 'object' && !Array.isArray(val)) {
      const cleanEvents = {};
      for (const [evName, evFn] of Object.entries(val)) {
        if (typeof evFn === 'function') {
          cleanEvents[evName] = evFn;
        }
      }
      if (Object.keys(cleanEvents).length > 0) {
        out.events = cleanEvents;
      }
      continue;
    }

    const cleaned = stripUnsafeApexCallbacks(val, depth + 1);
    if (cleaned !== undefined) {
      out[key] = cleaned;
    }
  }
  return out;
}

/**
 * Build a bulletproof, theme-adaptive ApexCharts options object.
 */
export function sanitizeApexChartOptions(rawOptions = {}, unit = 'number', isDark = false) {
  const safeInput = (rawOptions && typeof rawOptions === 'object' && !Array.isArray(rawOptions))
    ? stripUnsafeApexCallbacks(rawOptions) || {}
    : {};

  const resolvedUnit = detectUnitFromHint(String(unit || ''), 'number');
  const { type: chartType, isHorizontal, isStacked } = normalizeApexChartType(safeInput.chart?.type, safeInput);
  const isCircular = CIRCULAR_CHART_TYPES.has(chartType);

  const textPrimary = isDark ? '#E2E8F0' : '#1E293B';
  const textSecondary = isDark ? '#94A3B8' : '#475569';
  const gridBorder = isDark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)';
  const surfaceBorder = isDark ? '#131B2E' : '#FFFFFF';

  const safeColors = Array.isArray(safeInput.colors) && safeInput.colors.length > 0
    ? safeInput.colors.map(c => resolveSafeColor(c, AI_PRIMARY_COLOR))
    : AI_CHART_PALETTE;

  const baseChart = {
    ...(safeInput.chart || {}),
    type: chartType,
    background: 'transparent',
    foreColor: textPrimary,
    fontFamily: "'Inter', 'Roboto', sans-serif",
    stacked: isStacked,
    toolbar: {
      show: safeInput.chart?.toolbar?.show ?? true,
      tools: {
        download: true,
        selection: false,
        zoom: !isCircular && chartType !== 'radar',
        zoomin: !isCircular && chartType !== 'radar',
        zoomout: !isCircular && chartType !== 'radar',
        pan: false,
        reset: !isCircular && chartType !== 'radar',
        ...(safeInput.chart?.toolbar?.tools || {}),
      },
    },
    animations: {
      enabled: true,
      speed: 450,
      ...(safeInput.chart?.animations || {}),
    },
  };

  const formatVal = (val) => formatAiMetricValue(val, resolvedUnit);

  const sanitizedTooltip = {
    ...(safeInput.tooltip || {}),
    theme: isDark ? 'dark' : 'light',
    style: {
      fontSize: '12px',
      fontFamily: "'Inter', 'Roboto', sans-serif",
      ...(safeInput.tooltip?.style || {}),
    },
    y: {
      ...(safeInput.tooltip?.y || {}),
      formatter: typeof safeInput.tooltip?.y?.formatter === 'function'
        ? safeInput.tooltip.y.formatter
        : (val) => formatVal(val),
    },
  };

  const sanitizedLegend = {
    position: isCircular ? 'bottom' : 'top',
    horizontalAlign: 'center',
    fontSize: '12px',
    fontWeight: 600,
    ...(safeInput.legend || {}),
    labels: {
      ...(safeInput.legend?.labels || {}),
      colors: textPrimary,
    },
    markers: {
      size: 6,
      offsetX: -2,
      ...(safeInput.legend?.markers || {}),
    },
    itemMargin: {
      horizontal: 10,
      vertical: 4,
      ...(safeInput.legend?.itemMargin || {}),
    },
  };

  const sanitizedOptions = {
    ...safeInput,
    chart: baseChart,
    colors: safeColors,
    theme: {
      mode: isDark ? 'dark' : 'light',
    },
    tooltip: sanitizedTooltip,
    legend: sanitizedLegend,
    noData: {
      text: safeInput.noData?.text || 'No data',
      align: 'center',
      verticalAlign: 'middle',
      style: {
        color: textSecondary,
        fontSize: '13px',
      },
    },
  };

  // Safe DataLabels
  if (isCircular) {
    sanitizedOptions.dataLabels = {
      enabled: safeInput.dataLabels?.enabled ?? true,
      style: {
        fontSize: '12px',
        fontWeight: 600,
        colors: ['#FFFFFF'],
        ...(safeInput.dataLabels?.style || {}),
      },
      dropShadow: { enabled: false },
      ...(safeInput.dataLabels || {}),
      formatter: typeof safeInput.dataLabels?.formatter === 'function'
        ? safeInput.dataLabels.formatter
        : (val) => `${toFiniteNumber(val, 0).toFixed(1)}%`,
    };
  } else {
    sanitizedOptions.dataLabels = {
      enabled: Boolean(safeInput.dataLabels?.enabled),
      style: {
        fontSize: '11px',
        fontWeight: 600,
        colors: [textPrimary],
        ...(safeInput.dataLabels?.style || {}),
      },
      ...(safeInput.dataLabels || {}),
    };
    if (sanitizedOptions.dataLabels.enabled && typeof sanitizedOptions.dataLabels.formatter !== 'function') {
      sanitizedOptions.dataLabels.formatter = (val) => formatVal(val);
    }
  }

  // PlotOptions tailored per chart type
  const existingPlot = safeInput.plotOptions && typeof safeInput.plotOptions === 'object' ? safeInput.plotOptions : {};
  sanitizedOptions.plotOptions = { ...existingPlot };

  if (chartType === 'bar') {
    sanitizedOptions.plotOptions.bar = {
      borderRadius: 6,
      columnWidth: '55%',
      borderRadiusApplication: 'end',
      ...(existingPlot.bar || {}),
      horizontal: isHorizontal,
    };
    sanitizedOptions.stroke = {
      show: true,
      width: 1,
      colors: ['transparent'],
      ...(safeInput.stroke || {}),
    };
  } else if (chartType === 'line' || chartType === 'area') {
    sanitizedOptions.stroke = {
      curve: 'smooth',
      width: chartType === 'area' ? 2.5 : 3,
      ...(safeInput.stroke || {}),
    };
    if (chartType === 'area') {
      sanitizedOptions.fill = {
        type: 'gradient',
        gradient: {
          shadeIntensity: 1,
          opacityFrom: isDark ? 0.42 : 0.36,
          opacityTo: 0.04,
          stops: [0, 92, 100],
        },
        ...(safeInput.fill || {}),
      };
    }
  } else if (chartType === 'donut' || chartType === 'pie' || chartType === 'polarArea') {
    sanitizedOptions.stroke = {
      show: true,
      width: 2,
      colors: [surfaceBorder],
      ...(safeInput.stroke || {}),
    };

    if (chartType === 'donut') {
      const existingDonut = existingPlot.pie?.donut || {};
      const existingLabels = existingDonut.labels || {};
      sanitizedOptions.plotOptions.pie = {
        ...(existingPlot.pie || {}),
        donut: {
          size: '64%',
          ...existingDonut,
          labels: {
            show: existingLabels.show ?? true,
            ...existingLabels,
            name: {
              show: true,
              fontSize: '12px',
              fontWeight: 600,
              color: textSecondary,
              ...(existingLabels.name || {}),
            },
            value: {
              show: true,
              fontSize: '15px',
              fontWeight: 700,
              color: textPrimary,
              ...(existingLabels.value || {}),
              formatter: typeof existingLabels.value?.formatter === 'function'
                ? existingLabels.value.formatter
                : (v) => formatVal(v),
            },
            total: {
              show: existingLabels.total?.show ?? true,
              label: existingLabels.total?.label || 'Total',
              fontSize: '12px',
              fontWeight: 700,
              color: textSecondary,
              ...(existingLabels.total || {}),
              formatter: typeof existingLabels.total?.formatter === 'function'
                ? existingLabels.total.formatter
                : (w) => {
                  const totals = w?.globals?.seriesTotals;
                  if (!Array.isArray(totals) || totals.length === 0) return formatVal(0);
                  const sum = totals.reduce((acc, n) => acc + toFiniteNumber(n, 0), 0);
                  return formatVal(sum);
                },
            },
          },
        },
      };
    }
  } else if (chartType === 'radialBar') {
    const existingRadial = existingPlot.radialBar || {};
    const existingDataLabels = existingRadial.dataLabels || {};
    sanitizedOptions.plotOptions.radialBar = {
      hollow: { size: '56%', ...(existingRadial.hollow || {}) },
      track: {
        background: isDark ? 'rgba(255,255,255,0.08)' : 'rgba(15,23,42,0.08)',
        ...(existingRadial.track || {}),
      },
      ...existingRadial,
      dataLabels: {
        show: true,
        ...existingDataLabels,
        name: {
          show: true,
          fontSize: '12px',
          color: textSecondary,
          ...(existingDataLabels.name || {}),
        },
        value: {
          show: true,
          fontSize: '15px',
          fontWeight: 700,
          color: textPrimary,
          ...(existingDataLabels.value || {}),
          formatter: typeof existingDataLabels.value?.formatter === 'function'
            ? existingDataLabels.value.formatter
            : (v) => `${toFiniteNumber(v, 0).toFixed(1)}%`,
        },
        total: {
          show: Boolean(existingDataLabels.total?.show),
          label: existingDataLabels.total?.label || 'Total',
          color: textSecondary,
          ...(existingDataLabels.total || {}),
          formatter: typeof existingDataLabels.total?.formatter === 'function'
            ? existingDataLabels.total.formatter
            : (w) => {
              const totals = w?.globals?.seriesTotals;
              if (!Array.isArray(totals) || totals.length === 0) return '0%';
              const avg = totals.reduce((acc, n) => acc + toFiniteNumber(n, 0), 0) / totals.length;
              return `${avg.toFixed(1)}%`;
            },
        },
      },
    };
  } else if (chartType === 'radar') {
    sanitizedOptions.plotOptions.radar = {
      ...(existingPlot.radar || {}),
      polygons: {
        strokeColors: gridBorder,
        connectorColors: gridBorder,
        fill: { colors: [isDark ? 'rgba(255,255,255,0.02)' : 'rgba(15,23,42,0.02)', 'transparent'] },
        ...(existingPlot.radar?.polygons || {}),
      },
    };
  }

  // Cartesian Axes & Grid
  if (isCircular) {
    delete sanitizedOptions.xaxis;
    delete sanitizedOptions.yaxis;
    delete sanitizedOptions.grid;
  } else {
    sanitizedOptions.grid = {
      borderColor: gridBorder,
      strokeDashArray: 4,
      padding: { top: 4, right: 12, bottom: 0, left: 10 },
      ...(safeInput.grid || {}),
    };

    const existingX = safeInput.xaxis && typeof safeInput.xaxis === 'object' ? safeInput.xaxis : {};
    sanitizedOptions.xaxis = {
      ...existingX,
      labels: {
        rotate: -20,
        trim: true,
        maxHeight: 68,
        ...(existingX.labels || {}),
        style: {
          fontSize: '11px',
          fontWeight: 500,
          ...(existingX.labels?.style || {}),
          colors: textSecondary,
        },
      },
      axisBorder: {
        color: gridBorder,
        ...(existingX.axisBorder || {}),
      },
      axisTicks: {
        color: gridBorder,
        ...(existingX.axisTicks || {}),
      },
    };

    const normalizeSingleYAxis = (yAxisObj) => {
      const yObj = yAxisObj && typeof yAxisObj === 'object' ? yAxisObj : {};
      return {
        ...yObj,
        title: {
          ...(yObj.title || {}),
          style: {
            fontSize: '11px',
            fontWeight: 600,
            ...(yObj.title?.style || {}),
            color: textSecondary,
          },
        },
        labels: {
          ...(yObj.labels || {}),
          style: {
            fontSize: '11px',
            ...(yObj.labels?.style || {}),
            colors: textSecondary,
          },
          formatter: typeof yObj.labels?.formatter === 'function'
            ? yObj.labels.formatter
            : (val) => (isHorizontal ? String(val ?? '') : formatVal(val)),
        },
      };
    };

    if (Array.isArray(safeInput.yaxis)) {
      sanitizedOptions.yaxis = safeInput.yaxis.map(normalizeSingleYAxis);
    } else {
      sanitizedOptions.yaxis = normalizeSingleYAxis(safeInput.yaxis);
    }

    if (isHorizontal && sanitizedOptions.xaxis?.labels && typeof sanitizedOptions.xaxis.labels.formatter !== 'function') {
      sanitizedOptions.xaxis.labels.formatter = (val) => formatVal(val);
    }
  }

  return sanitizedOptions;
}

/**
 * Normalize an `apex_chart` UI component cleanly.
 */
export function normalizeApexChartComponent(raw, isDark = false) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const rawOptions = src.options && typeof src.options === 'object' ? src.options : {};
  const { type, isHorizontal, isStacked } = normalizeApexChartType(
    src.chart_type || src.chartType || rawOptions.chart?.type || 'bar',
    rawOptions
  );

  const unit = detectUnitFromHint(
    String(src.unit || src.measure_unit || src.format || src.title || ''),
    'number'
  );
  const rawCategories = Array.isArray(src.categories)
    ? src.categories
    : (Array.isArray(src.labels)
      ? src.labels
      : (Array.isArray(rawOptions.xaxis?.categories)
        ? rawOptions.xaxis.categories
        : (Array.isArray(rawOptions.labels) ? rawOptions.labels : [])));

  const isCircular = CIRCULAR_CHART_TYPES.has(type);
  const series = isCircular
    ? normalizeCircularSeries(src.series ?? src.data ?? [], rawCategories)
    : normalizeCartesianSeries(src.series ?? src.data ?? [], rawCategories, type);

  const labels = isCircular
    ? extractCircularLabels(src.series ?? src.data ?? [], rawCategories)
    : rawCategories.map(c => String(c ?? ''));

  const mergedOptions = {
    ...rawOptions,
    chart: {
      ...(rawOptions.chart || {}),
      type,
      stacked: src.stacked !== undefined ? Boolean(src.stacked) : isStacked,
    },
    plotOptions: {
      ...(rawOptions.plotOptions || {}),
      bar: {
        ...(rawOptions.plotOptions?.bar || {}),
        horizontal: src.horizontal !== undefined ? Boolean(src.horizontal) : isHorizontal,
      },
    },
    ...(Array.isArray(src.colors) && src.colors.length ? { colors: src.colors } : {}),
    ...(isCircular
      ? { labels }
      : {
          xaxis: {
            ...(rawOptions.xaxis || {}),
            categories: labels,
          },
        }),
  };

  return {
    type: 'apex_chart',
    title: String(src.title || ''),
    subtitle: String(src.subtitle || ''),
    chartType: type,
    categories: labels,
    series,
    unit,
    height: Math.max(180, Math.min(560, toFiniteNumber(src.height, 260))),
    stacked: Boolean(mergedOptions.chart.stacked),
    horizontal: Boolean(mergedOptions.plotOptions.bar.horizontal),
    colors: Array.isArray(src.colors) ? src.colors.map(c => resolveSafeColor(c, AI_PRIMARY_COLOR)) : [],
    options: sanitizeApexChartOptions(mergedOptions, unit, isDark),
  };
}

/**
 * Normalize `kpi_cards`.
 */
export function normalizeKpiCards(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const list = Array.isArray(src.cards)
    ? src.cards
    : (Array.isArray(src.items) ? src.items : (Array.isArray(src.kpis) ? src.kpis : []));

  const cards = list
    .filter(item => item && typeof item === 'object')
    .map((c, idx) => {
      const label = String(c.label ?? c.title ?? c.name ?? `Metric ${idx + 1}`);
      const unit = detectUnitFromHint(String(c.unit || c.format || label), 'number');
      const rawVal = c.value ?? c.amount ?? c.total ?? c.count ?? 0;
      const numericVal = typeof rawVal === 'number' ? rawVal : toFiniteNumber(rawVal, NaN);
      const formattedValue = c.formatted_value
        ? String(c.formatted_value)
        : (c.formattedValue
          ? String(c.formattedValue)
          : (Number.isFinite(numericVal) ? formatAiMetricValue(numericVal, unit) : String(rawVal)));

      const rawTrend = c.trend ?? c.change ?? c.delta ?? null;
      let trendText = '';
      let trendDirection = 'neutral';
      if (rawTrend !== null && rawTrend !== undefined && rawTrend !== '') {
        if (typeof rawTrend === 'number') {
          trendText = `${rawTrend > 0 ? '+' : ''}${rawTrend.toFixed(1)}%`;
          trendDirection = rawTrend > 0 ? 'up' : (rawTrend < 0 ? 'down' : 'neutral');
        } else {
          const str = String(rawTrend).trim();
          const lower = str.toLowerCase();
          if (lower === 'up' || lower === 'down' || lower === 'neutral') {
            trendDirection = lower;
            if (c.change !== null && c.change !== undefined && c.change !== '') {
              trendText = typeof c.change === 'number'
                ? `${c.change > 0 ? '+' : ''}${c.change.toFixed(1)}%`
                : String(c.change);
            } else {
              trendText = lower === 'up' ? '▲' : (lower === 'down' ? '▼' : '');
            }
          } else {
            trendText = str;
            if (trendText.startsWith('+')) trendDirection = 'up';
            else if (trendText.startsWith('-')) trendDirection = 'down';
          }
        }
      }

      const route = (c.route_path || c.routePath || c.route_name || c.path || c.to)
        ? resolveSafeRoute(c)
        : null;

      return {
        label,
        value: rawVal,
        formattedValue,
        unit,
        trend: trendText,
        trendDirection,
        icon: resolveMdiIcon(c.icon, 'mdi-chart-box-outline'),
        color: resolveSafeColor(c.color, AI_CHART_PALETTE[idx % AI_CHART_PALETTE.length]),
        subtitle: String(c.subtitle || c.hint || c.caption || ''),
        route,
      };
    });

  return {
    type: 'kpi_cards',
    title: String(src.title || ''),
    subtitle: String(src.subtitle || ''),
    cards,
  };
}

/**
 * Normalize `data_table`.
 * Builds headers BEFORE normalizing rows so positional array rows (`[['A', 1200]]`) map cleanly to keyed objects.
 */
export function normalizeDataTable(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const rawRowsInput = Array.isArray(src.rows)
    ? src.rows
    : (Array.isArray(src.items) ? src.items : (Array.isArray(src.data) ? src.data : []));

  const validRawRows = rawRowsInput.filter(r => r && typeof r === 'object');
  const rawCols = Array.isArray(src.columns)
    ? src.columns
    : (Array.isArray(src.headers) ? src.headers : []);

  let headers = [];
  if (rawCols.length > 0) {
    headers = rawCols.map((col, idx) => {
      if (typeof col === 'string') {
        const unit = detectUnitFromHint(col, 'text');
        return {
          key: col,
          title: col.replace(/[_-]+/g, ' ').replace(/\b\w/g, ch => ch.toUpperCase()),
          align: unit !== 'text' ? 'end' : 'start',
          sortable: true,
          format: unit !== 'text' ? unit : 'text',
          unit,
        };
      }
      const key = String(col.key ?? col.value ?? col.field ?? `col_${idx}`);
      const title = String(col.label ?? col.title ?? col.text ?? key.replace(/[_-]+/g, ' ').replace(/\b\w/g, ch => ch.toUpperCase()));
      const unit = detectUnitFromHint(String(col.format || col.unit || key), 'text');
      const align = ['start', 'center', 'end'].includes(col.align)
        ? col.align
        : (unit !== 'text' ? 'end' : 'start');
      return {
        key,
        title,
        align,
        sortable: col.sortable !== false,
        format: String(col.format || (unit !== 'text' ? unit : 'text')),
        unit,
      };
    });
  } else if (validRawRows.length > 0) {
    const firstRow = validRawRows[0];
    if (Array.isArray(firstRow)) {
      const maxCols = Math.max(...validRawRows.map(r => (Array.isArray(r) ? r.length : 0)));
      headers = Array.from({ length: maxCols }, (_, idx) => {
        const sampleVal = validRawRows.find(r => Array.isArray(r) && r[idx] !== null && r[idx] !== undefined)?.[idx];
        const isNum = typeof sampleVal === 'number';
        return {
          key: `col_${idx}`,
          title: `Col ${idx + 1}`,
          align: isNum ? 'end' : 'start',
          sortable: true,
          format: isNum ? 'number' : 'text',
          unit: isNum ? 'number' : 'text',
        };
      });
    } else {
      headers = Object.keys(firstRow).map((key) => {
        const sampleVal = validRawRows.find(r => !Array.isArray(r) && r[key] !== null && r[key] !== undefined)?.[key];
        const isNum = typeof sampleVal === 'number';
        const unit = detectUnitFromHint(key, isNum ? 'number' : 'text');
        return {
          key,
          title: key.replace(/[_-]+/g, ' ').replace(/\b\w/g, ch => ch.toUpperCase()),
          align: isNum || unit !== 'text' ? 'end' : 'start',
          sortable: true,
          format: unit,
          unit,
        };
      });
    }
  }

  const rows = validRawRows.map((r) => {
    if (Array.isArray(r)) {
      const mapped = {};
      const colCount = Math.max(headers.length, r.length);
      for (let idx = 0; idx < colCount; idx++) {
        const key = headers[idx]?.key || `col_${idx}`;
        mapped[key] = r[idx] !== undefined ? r[idx] : null;
      }
      return mapped;
    }
    return r;
  });

  return {
    type: 'data_table',
    title: String(src.title || ''),
    subtitle: String(src.subtitle || ''),
    headers,
    rows,
    searchable: src.searchable !== false,
    sortable: src.sortable !== false,
    pageSize: Math.max(5, Math.min(50, toFiniteNumber(src.page_size ?? src.pageSize, 10))),
    summary: src.summary && typeof src.summary === 'object' ? src.summary : null,
  };
}

/**
 * Normalize `route_buttons`.
 */
export function normalizeRouteButtons(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const list = Array.isArray(src.buttons)
    ? src.buttons
    : (Array.isArray(src.items) ? src.items : (Array.isArray(src.routes) ? src.routes : []));

  const buttons = list
    .map((item) => {
      const safeRoute = resolveSafeRoute(item);
      if (!safeRoute) return null;
      const obj = typeof item === 'string' ? {} : item;
      return {
        label: String(obj.label || obj.title || obj.text || safeRoute.defaultTitle),
        routePath: safeRoute.routePath,
        routeName: safeRoute.routeName,
        query: safeRoute.query,
        icon: resolveMdiIcon(obj.icon || safeRoute.icon, 'mdi-open-in-new'),
        color: resolveSafeColor(obj.color || safeRoute.color, AI_PRIMARY_COLOR),
        variant: ['flat', 'tonal', 'outlined', 'text', 'elevated'].includes(obj.variant) ? obj.variant : 'tonal',
        description: String(obj.description || obj.subtitle || ''),
        moduleSection: safeRoute.section,
      };
    })
    .filter(Boolean);

  return {
    type: 'route_buttons',
    title: String(src.title || ''),
    subtitle: String(src.subtitle || ''),
    buttons,
  };
}

/**
 * Normalize `comparison_grid`.
 */
export function normalizeComparisonGrid(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const list = Array.isArray(src.rows)
    ? src.rows
    : (Array.isArray(src.items) ? src.items : []);

  const rows = list
    .filter(r => r && typeof r === 'object')
    .map((r, idx) => {
      const label = String(r.label ?? r.metric ?? r.title ?? `Metric ${idx + 1}`);
      const unit = detectUnitFromHint(String(r.unit || r.format || label), 'number');
      const leftNum = toFiniteNumber(r.left ?? r.current ?? r.a ?? 0, 0);
      const rightNum = toFiniteNumber(r.right ?? r.previous ?? r.b ?? 0, 0);
      const maxVal = Math.max(Math.abs(leftNum), Math.abs(rightNum), 1);

      const deltaVal = r.delta !== undefined ? toFiniteNumber(r.delta, leftNum - rightNum) : (leftNum - rightNum);
      let deltaPercent = r.delta_percent ?? r.deltaPercent ?? null;
      if (deltaPercent === null && rightNum !== 0) {
        deltaPercent = ((leftNum - rightNum) / Math.abs(rightNum)) * 100;
      }

      return {
        label,
        unit,
        icon: resolveMdiIcon(r.icon, 'mdi-compare-horizontal'),
        leftValue: leftNum,
        rightValue: rightNum,
        leftFormatted: formatAiMetricValue(leftNum, unit),
        rightFormatted: formatAiMetricValue(rightNum, unit),
        leftRatio: Math.round((Math.abs(leftNum) / maxVal) * 100),
        rightRatio: Math.round((Math.abs(rightNum) / maxVal) * 100),
        delta: deltaVal,
        deltaFormatted: `${deltaVal > 0 ? '+' : ''}${formatAiMetricValue(deltaVal, unit)}`,
        deltaPercent: deltaPercent !== null ? Number(toFiniteNumber(deltaPercent, 0).toFixed(1)) : null,
        better: ['left', 'right', 'neutral', 'up', 'down'].includes(r.better)
          ? r.better
          : (deltaVal > 0 ? 'up' : (deltaVal < 0 ? 'down' : 'neutral')),
      };
    });

  return {
    type: 'comparison_grid',
    title: String(src.title || ''),
    subtitle: String(src.subtitle || ''),
    leftLabel: String(src.left_label || src.leftLabel || 'Current'),
    rightLabel: String(src.right_label || src.rightLabel || 'Previous'),
    rows,
  };
}

/**
 * Normalize `alert_banner`.
 */
export function normalizeAlertBanner(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const rawVariant = String(src.variant || src.severity || src.status || 'info').toLowerCase();
  const variant = ['info', 'success', 'warning', 'error'].includes(rawVariant) ? rawVariant : 'info';

  const defaultIconByVariant = {
    info: 'mdi-information-outline',
    success: 'mdi-check-circle-outline',
    warning: 'mdi-alert-outline',
    error: 'mdi-alert-circle-outline',
  };

  const route = (src.route_path || src.routePath || src.route_name || src.path)
    ? resolveSafeRoute(src)
    : null;

  return {
    type: 'alert_banner',
    variant,
    title: String(src.title || ''),
    message: String(src.message ?? src.text ?? src.description ?? ''),
    icon: resolveMdiIcon(src.icon, defaultIconByVariant[variant]),
    route,
    routeLabel: String(src.route_label || src.routeLabel || route?.defaultTitle || ''),
  };
}

function sanitizeStyleObject(rawStyle) {
  if (!rawStyle || typeof rawStyle !== 'object' || Array.isArray(rawStyle)) return undefined;
  const safe = {};
  const blockedProps = new Set(['behavior', 'mozbinding', '-moz-binding']);
  for (const [k, v] of Object.entries(rawStyle)) {
    if (blockedProps.has(k.toLowerCase())) continue;
    const strVal = String(v ?? '');
    if (/expression\(|javascript:|vbscript:|data:text\/html/i.test(strVal)) continue;
    safe[k] = strVal;
  }
  return Object.keys(safe).length > 0 ? safe : undefined;
}

/**
 * Build a strictly CSP-safe declarative Vuetify 3 component config tree (ZERO eval / new Function).
 */
export function buildVuetifyComponentConfig(rawNode, depth = 0, budget = { count: 0 }) {
  if (!rawNode || depth > 8 || budget.count >= 150) return null;
  if (typeof rawNode === 'string' || typeof rawNode === 'number') {
    budget.count += 1;
    return { tag: 'span', props: {}, text: String(rawNode), children: [] };
  }
  if (typeof rawNode !== 'object' || Array.isArray(rawNode)) return null;

  budget.count += 1;

  const rawTag = String(rawNode.component || rawNode.tag || 'div').trim().toLowerCase();
  const tag = ALLOWED_VUETIFY_TAGS.has(rawTag) ? rawTag : 'div';

  const safeProps = {};
  if (rawNode.props && typeof rawNode.props === 'object') {
    for (const [k, v] of Object.entries(rawNode.props)) {
      if (k.startsWith('on') || k === 'innerHTML' || k === 'outerHTML' || k === 'v-html') continue;
      if (k === 'style') {
        const cleanStyle = sanitizeStyleObject(v);
        if (cleanStyle) safeProps.style = cleanStyle;
        continue;
      }
      if (!ALLOWED_VUETIFY_PROPS.has(k)) continue;
      if (k === 'icon' || k === 'prependIcon' || k === 'prepend-icon' || k === 'appendIcon' || k === 'append-icon') {
        safeProps[k] = resolveMdiIcon(String(v || ''));
      } else if (k === 'color' || k === 'bgColor' || k === 'bg-color') {
        safeProps[k] = resolveSafeColor(String(v || ''), AI_PRIMARY_COLOR);
      } else if (typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean') {
        safeProps[k] = v;
      }
    }
  }

  let text = rawNode.text !== undefined && rawNode.text !== null ? String(rawNode.text) : '';
  if (tag === 'v-icon') {
    text = resolveMdiIcon(text || safeProps.icon || 'mdi-information-outline');
  }

  const route = (rawNode.route_path || rawNode.routePath || rawNode.props?.to || rawNode.props?.routePath)
    ? resolveSafeRoute({
        route_path: rawNode.route_path || rawNode.routePath || rawNode.props?.to || rawNode.props?.routePath,
        route_name: rawNode.route_name || rawNode.routeName,
      })
    : null;

  const prompt = rawNode.prompt || rawNode.props?.prompt ? String(rawNode.prompt || rawNode.props?.prompt) : null;

  const rawChildren = Array.isArray(rawNode.children) ? rawNode.children : [];
  const children = rawChildren
    .map(ch => buildVuetifyComponentConfig(ch, depth + 1, budget))
    .filter(Boolean);

  return {
    tag,
    props: safeProps,
    text,
    route,
    prompt,
    children,
  };
}

/**
 * Normalize `custom_vuetify`.
 */
export function normalizeCustomVuetify(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const rawNodes = Array.isArray(src.nodes)
    ? src.nodes
    : (Array.isArray(src.children)
      ? src.children
      : (src.root ? [src.root] : (src.node ? [src.node] : (src.component || src.tag ? [src] : []))));

  const budget = { count: 0 };
  const nodes = rawNodes
    .map(n => buildVuetifyComponentConfig(n, 0, budget))
    .filter(Boolean);

  return {
    type: 'custom_vuetify',
    title: String(src.title || ''),
    subtitle: String(src.subtitle || ''),
    nodes,
  };
}

/**
 * Strictly validate an AI export download URL.
 * Only relative `/api/ai/exports/...` paths are permitted — rejects external URLs,
 * protocol-relative URLs, `javascript:` / `data:` schemes, and path traversal.
 */
export function resolveSafeExportUrl(url) {
  if (!url || typeof url !== 'string') return '';
  const trimmed = url.trim();
  if (!trimmed) return '';
  if (!trimmed.startsWith('/api/ai/exports/')) return '';
  if (/^(?:https?:|javascript:|data:|vbscript:|\/\/)/i.test(trimmed)) return '';
  if (trimmed.includes('..') || /[\r\n\0]/.test(trimmed)) return '';
  return trimmed;
}

/**
 * Normalize `file_export` (server-side CSV/Excel download card).
 */
export function normalizeFileExport(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  const exportUuid = String(src.export_uuid ?? src.export_id ?? src.uuid ?? '').trim();
  const safeUuid = /^[a-zA-Z0-9_-]{4,128}$/.test(exportUuid) ? exportUuid : '';

  const hasExplicitXlsxUrl = src.xlsx_url !== undefined || src.xlsxUrl !== undefined;
  const hasExplicitCsvUrl = src.csv_url !== undefined || src.csvUrl !== undefined;

  const rawXlsxUrl = hasExplicitXlsxUrl ? (src.xlsx_url ?? src.xlsxUrl) : '';
  const rawCsvUrl = hasExplicitCsvUrl ? (src.csv_url ?? src.csvUrl) : '';

  let xlsxUrl = hasExplicitXlsxUrl && String(rawXlsxUrl || '').trim() !== ''
    ? resolveSafeExportUrl(String(rawXlsxUrl))
    : '';
  let csvUrl = hasExplicitCsvUrl && String(rawCsvUrl || '').trim() !== ''
    ? resolveSafeExportUrl(String(rawCsvUrl))
    : '';

  const requestedFormats = Array.isArray(src.formats)
    ? [...new Set(
        src.formats
          .map((f) => String(f || '').trim().toLowerCase())
          .filter((f) => f === 'xlsx' || f === 'csv')
      )]
    : [];

  const desiredFormats = requestedFormats.length > 0 ? requestedFormats : ['xlsx', 'csv'];

  // Synthesize safe internal download URLs from export_uuid only when explicit URL was omitted
  if (!xlsxUrl && (!hasExplicitXlsxUrl || String(rawXlsxUrl || '').trim() === '') && safeUuid && desiredFormats.includes('xlsx')) {
    xlsxUrl = `/api/ai/exports/${encodeURIComponent(safeUuid)}/download?format=xlsx`;
  }
  if (!csvUrl && (!hasExplicitCsvUrl || String(rawCsvUrl || '').trim() === '') && safeUuid && desiredFormats.includes('csv')) {
    csvUrl = `/api/ai/exports/${encodeURIComponent(safeUuid)}/download?format=csv`;
  }

  const effectiveFormats = desiredFormats.filter((fmt) =>
    (fmt === 'xlsx' && Boolean(xlsxUrl)) || (fmt === 'csv' && Boolean(csvUrl))
  );

  const columns = Array.isArray(src.columns)
    ? src.columns
        .map((c) => {
          if (typeof c === 'string') return c.trim();
          if (c && typeof c === 'object') return String(c.label ?? c.title ?? c.key ?? '').trim();
          return '';
        })
        .filter(Boolean)
    : [];

  const parseSize = (val) => {
    if (val === null || val === undefined || val === '') return null;
    const n = toFiniteNumber(val, NaN);
    return Number.isFinite(n) && n > 0 ? Math.floor(n) : null;
  };

  const rowCount = Math.max(0, Math.floor(toFiniteNumber(src.row_count ?? src.rowCount ?? 0, 0)));
  const filenameBase = String(src.filename_base ?? src.filenameBase ?? '').trim();
  const xlsxSizeBytes = parseSize(src.xlsx_size_bytes ?? src.xlsxSizeBytes);
  const csvSizeBytes = parseSize(src.csv_size_bytes ?? src.csvSizeBytes);
  const rawExpires = src.expires_at ?? src.expiresAt ?? null;
  const expiresAt = rawExpires ? String(rawExpires).trim() : null;

  return {
    type: 'file_export',
    export_uuid: exportUuid,
    exportUuid,
    title: String(src.title || ''),
    subtitle: String(src.subtitle || ''),
    filename_base: filenameBase,
    filenameBase,
    row_count: rowCount,
    rowCount,
    truncated: Boolean(src.truncated),
    columns,
    formats: effectiveFormats,
    xlsx_url: xlsxUrl,
    xlsxUrl,
    csv_url: csvUrl,
    csvUrl,
    xlsx_size_bytes: xlsxSizeBytes,
    xlsxSizeBytes,
    csv_size_bytes: csvSizeBytes,
    csvSizeBytes,
    expires_at: expiresAt,
    expiresAt,
  };
}

/**
 * Normalize any single UI component descriptor into a canonical typed object.
 */
export function normalizeUiComponent(raw, index = 0, isDark = false) {
  if (!raw || typeof raw !== 'object') return null;
  const rawType = String(raw.type || raw.component_type || raw.kind || '').trim().toLowerCase();

  // 1. Explicit type match always takes priority over structural heuristics
  if (['file_export', 'data_export', 'export_card', 'download_export'].includes(rawType)) {
    const comp = normalizeFileExport(raw);
    return comp.formats.length > 0 && (comp.xlsx_url || comp.csv_url)
      ? { id: raw.id || `ui-${index}-export`, ...comp }
      : null;
  }

  if (['kpi_cards', 'kpi', 'kpis', 'kpi_grid', 'stat_cards', 'summary_cards', 'metrics'].includes(rawType)) {
    const comp = normalizeKpiCards(raw);
    return comp.cards.length > 0 ? { id: raw.id || `ui-${index}-kpi`, ...comp } : null;
  }

  if (['comparison_grid', 'comparison', 'compare', 'diff_grid'].includes(rawType)) {
    const comp = normalizeComparisonGrid(raw);
    return comp.rows.length > 0 ? { id: raw.id || `ui-${index}-compare`, ...comp } : null;
  }

  if (['data_table', 'table', 'v_data_table', 'datatable'].includes(rawType)) {
    const comp = normalizeDataTable(raw);
    return (comp.rows.length > 0 || comp.headers.length > 0) ? { id: raw.id || `ui-${index}-table`, ...comp } : null;
  }

  if (['apex_chart', 'chart', 'apexchart', 'graph', 'visualization'].includes(rawType)) {
    const comp = normalizeApexChartComponent(raw, isDark);
    return { id: raw.id || `ui-${index}-chart`, ...comp };
  }

  if (['route_buttons', 'routes', 'navigation_buttons', 'action_buttons', 'buttons', 'quick_links'].includes(rawType)) {
    const comp = normalizeRouteButtons(raw);
    return comp.buttons.length > 0 ? { id: raw.id || `ui-${index}-routes`, ...comp } : null;
  }

  if (['alert_banner', 'alert', 'banner', 'notice', 'callout'].includes(rawType)) {
    const comp = normalizeAlertBanner(raw);
    return comp.message || comp.title ? { id: raw.id || `ui-${index}-alert`, ...comp } : null;
  }

  if (['custom_vuetify', 'vuetify', 'vuetify_tree', 'custom', 'card_layout'].includes(rawType)) {
    const comp = normalizeCustomVuetify(raw);
    return comp.nodes.length > 0 ? { id: raw.id || `ui-${index}-vuetify`, ...comp } : null;
  }

  // 2. Fallback structural inference when `type` is omitted
  if (!rawType && (raw.export_uuid || raw.export_id || raw.xlsx_url || raw.csv_url)) {
    const comp = normalizeFileExport(raw);
    return comp.formats.length > 0 && (comp.xlsx_url || comp.csv_url)
      ? { id: raw.id || `ui-${index}-export`, ...comp }
      : null;
  }
  if (Array.isArray(raw.cards)) {
    const comp = normalizeKpiCards(raw);
    return comp.cards.length > 0 ? { id: raw.id || `ui-${index}-kpi`, ...comp } : null;
  }
  if (raw.chart_type || raw.chartType || Array.isArray(raw.series)) {
    const comp = normalizeApexChartComponent(raw, isDark);
    return { id: raw.id || `ui-${index}-chart`, ...comp };
  }
  if (Array.isArray(raw.buttons)) {
    const comp = normalizeRouteButtons(raw);
    return comp.buttons.length > 0 ? { id: raw.id || `ui-${index}-routes`, ...comp } : null;
  }
  if (Array.isArray(raw.rows)) {
    const comp = normalizeDataTable(raw);
    return (comp.rows.length > 0 || comp.headers.length > 0) ? { id: raw.id || `ui-${index}-table`, ...comp } : null;
  }
  if (raw.root || raw.node || Array.isArray(raw.nodes)) {
    const comp = normalizeCustomVuetify(raw);
    return comp.nodes.length > 0 ? { id: raw.id || `ui-${index}-vuetify`, ...comp } : null;
  }

  return null;
}

/**
 * Normalize a list (or JSON string / wrapper object) of `ui_components`.
 */
export function normalizeUiComponentsList(rawList, isDark = false) {
  let target = rawList;
  if (typeof target === 'string') {
    const trimmed = target.trim();
    if (!trimmed) return [];
    try {
      target = JSON.parse(trimmed);
    } catch {
      return [];
    }
  }

  if (target && typeof target === 'object' && !Array.isArray(target)) {
    if (Array.isArray(target.ui_components)) {
      target = target.ui_components;
    } else if (Array.isArray(target.components)) {
      target = target.components;
    } else {
      target = [target];
    }
  }

  if (!Array.isArray(target)) return [];

  return target
    .map((item, idx) => normalizeUiComponent(item, idx, isDark))
    .filter(Boolean);
}
