import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { createSSRApp, h } from 'vue';
import { renderToString } from '@vue/server-renderer';
import { createPinia, setActivePinia } from 'pinia';
import { createI18n } from 'vue-i18n';
import axios from 'axios';

const ROOT_DIR = process.cwd();

const {
  localStorageMap,
  sessionStorageMap,
} = vi.hoisted(() => {
  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
  }
  if (typeof globalThis.window.addEventListener !== 'function') {
    globalThis.window.addEventListener = () => {};
    globalThis.window.removeEventListener = () => {};
  }
  if (!globalThis.window.location) {
    globalThis.window.location = {
      origin: 'https://villamar.jupiter.local',
      pathname: '/',
      reload: vi.fn(),
    };
  }
  if (typeof globalThis.window.matchMedia !== 'function') {
    globalThis.window.matchMedia = () => ({
      matches: false,
      addListener: () => {},
      removeListener: () => {},
      addEventListener: () => {},
      removeEventListener: () => {},
    });
  }
  if (typeof globalThis.ResizeObserver === 'undefined') {
    globalThis.ResizeObserver = class {
      observe() {}
      unobserve() {}
      disconnect() {}
    };
  }

  const lMap = new Map();
  globalThis.localStorage = {
    getItem: (k) => (lMap.has(k) ? lMap.get(k) : null),
    setItem: (k, v) => lMap.set(k, String(v)),
    removeItem: (k) => lMap.delete(k),
    clear: () => lMap.clear(),
  };

  const sMap = new Map();
  globalThis.sessionStorage = {
    getItem: (k) => (sMap.has(k) ? sMap.get(k) : null),
    setItem: (k, v) => sMap.set(k, String(v)),
    removeItem: (k) => sMap.delete(k),
    clear: () => sMap.clear(),
    get length() {
      return sMap.size;
    },
  };

  if (typeof globalThis.navigator === 'undefined') {
    Object.defineProperty(globalThis, 'navigator', {
      value: { onLine: true, userAgent: 'vitest' },
      writable: true,
      configurable: true,
    });
  }

  return { localStorageMap: lMap, sessionStorageMap: sMap };
});

vi.mock('@/echo.js', () => ({
  initSocket: vi.fn(),
  disconnectSocket: vi.fn(),
}));

vi.mock('@/plugins/i18n', () => ({
  default: {
    global: {
      locale: { value: 'en' },
      t: (key) => key,
    },
  },
}));

vi.mock('@/router', () => ({
  default: {
    currentRoute: { value: { name: 'kpi_dashboard' } },
    push: vi.fn(() => Promise.resolve()),
    replace: vi.fn(() => Promise.resolve()),
  },
}));

vi.mock('vue/server-renderer', async () => {
  const mod = await import('@vue/server-renderer');
  return mod;
});

vi.mock('v-calendar/style.css', () => ({}));
vi.mock('v-calendar', () => ({
  DatePicker: {
    name: 'DatePicker',
    props: ['modelValue', 'color', 'columns', 'isDark', 'locale'],
    render() {
      return h('div', { class: 'mock-date-picker', 'data-color': this.color });
    },
  },
}));

import mitt from '@/plugins/mitt.js';
import routes from '@/router/routes.js';
import { useAuth } from '@/stores/Auth.js';
import { useMain } from '@/stores/Main.js';
import {
  useKpiDashboard,
  isRelevantKpiModelEvent,
  resetKpiDashboardInFlightGuards,
} from '@/stores/KpiDashboard.js';
import { clearAppCachesOnAuthBoundary } from '@/services/pwaCacheCleanup.js';
import NavigationDrawer from '@/components/schema/NavigationDrawer.vue';
import KpiDashboardPage from '@/components/kpi_dashboard/index.vue';
import KpiCardGrid from '@/components/kpi_dashboard/KpiCardGrid.vue';
import KpiChartsPanel from '@/components/kpi_dashboard/KpiChartsPanel.vue';
import KpiDrillDownDialog from '@/components/kpi_dashboard/KpiDrillDownDialog.vue';
import KpiSkeleton from '@/components/kpi_dashboard/KpiSkeleton.vue';

const enDict = JSON.parse(fs.readFileSync(path.join(ROOT_DIR, 'resources/js/locales/en/app.json'), 'utf8'));
const frDict = JSON.parse(fs.readFileSync(path.join(ROOT_DIR, 'resources/js/locales/fr/app.json'), 'utf8'));
const esDict = JSON.parse(fs.readFileSync(path.join(ROOT_DIR, 'resources/js/locales/es/app.json'), 'utf8'));

function findRouteByName(list, targetName) {
  for (const r of list || []) {
    if (r?.name === targetName) return r;
    if (Array.isArray(r?.children)) {
      const found = findRouteByName(r.children, targetName);
      if (found) return found;
    }
  }
  return null;
}

function createTestI18n(locale = 'en') {
  return createI18n({
    legacy: true,
    locale,
    fallbackLocale: 'en',
    messages: {
      en: enDict,
      fr: frDict,
      es: esDict,
    },
  });
}

function registerVuetifyStubs(app) {
  const passThrough = (tag = 'div', cls = '') => ({
    inheritAttrs: false,
    render() {
      return h(tag, { class: cls, ...this.$attrs }, this.$slots.default ? this.$slots.default() : []);
    },
  });

  app.component('v-row', passThrough('div', 'v-row'));
  app.component('v-col', {
    inheritAttrs: false,
    props: ['cols', 'sm', 'md', 'lg', 'xl'],
    render() {
      const classes = [
        this.cols ? `v-col-${this.cols}` : '',
        this.sm ? `v-col-sm-${this.sm}` : '',
        this.md ? `v-col-md-${this.md}` : '',
        this.lg ? `v-col-lg-${this.lg}` : '',
        this.xl ? `v-col-xl-${this.xl}` : '',
      ].filter(Boolean).join(' ');
      return h('div', { class: classes, ...this.$attrs }, this.$slots.default ? this.$slots.default() : []);
    },
  });

  for (const name of [
    'v-card',
    'v-card-text',
    'v-card-actions',
    'v-alert',
    'v-btn',
    'v-chip',
    'v-icon',
    'v-divider',
    'v-table',
    'v-pagination',
    'v-text-field',
    'v-select',
    'v-autocomplete',
    'v-expand-transition',
    'v-progress-linear',
    'v-skeleton-loader',
  ]) {
    app.component(name, passThrough('div', name));
  }

  app.component('v-tooltip', {
    inheritAttrs: false,
    render() {
      return h('div', { class: 'v-tooltip' }, [
        this.$slots.activator ? this.$slots.activator({ props: {} }) : null,
        this.$slots.default ? this.$slots.default() : null,
      ]);
    },
  });

  app.component('v-dialog', {
    inheritAttrs: false,
    props: ['modelValue'],
    render() {
      if (!this.modelValue) return null;
      return h('div', { class: 'v-dialog', ...this.$attrs }, this.$slots.default ? this.$slots.default() : []);
    },
  });

  app.component('v-snackbar', {
    inheritAttrs: false,
    props: ['modelValue'],
    render() {
      if (!this.modelValue) return null;
      return h('div', { class: 'v-snackbar', ...this.$attrs }, [
        this.$slots.default ? this.$slots.default() : null,
        this.$slots.actions ? this.$slots.actions() : null,
      ]);
    },
  });
}

async function renderComponentSsr(component, props = {}, { pinia, locale = 'en' } = {}) {
  const app = createSSRApp({
    render: () => h(component, props),
  });
  app.use(pinia || createPinia());
  app.use(createTestI18n(locale));
  registerVuetifyStubs(app);
  app.component('apexchart', {
    props: ['type', 'height', 'options', 'series'],
    render() {
      return h('div', {
        class: 'mock-apexchart',
        'data-type': this.type,
        'data-labels': JSON.stringify(this.options?.labels || this.options?.xaxis?.categories || []),
      });
    },
  });
  app.config.globalProperties.$vuetify = {
    display: { xs: false, mdAndUp: true, width: 1280 },
  };
  app.config.globalProperties.$route = { name: 'kpi_dashboard', query: {} };
  app.config.globalProperties.$router = {
    push: vi.fn(() => Promise.resolve()),
    replace: vi.fn(() => Promise.resolve()),
  };
  return renderToString(app);
}

describe('Stage 9B Frontend Zero-Bypass RBAC, Route & NavigationDrawer Gating', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it('denies hasExplicitPermission for is_super_admin=true, manage wildcards, and inactive users without verbatim keys', () => {
    const auth = useAuth();

    // Super Admin with wildcards but WITHOUT dashboard.view or charges.view
    auth.user = {
      id: 1,
      name: 'Super Admin',
      is_active: true,
      role: {
        id: 1,
        name: 'Super Admin',
        is_super_admin: true,
        permissions: ['dashboard.manage', 'charges.manage', '*'],
      },
    };

    expect(auth.hasExplicitPermission('dashboard.view')).toBe(false);
    expect(auth.hasExplicitPermission('charges.view')).toBe(false);
    expect(auth.hasExplicitPermission('warehouses.view')).toBe(false);

    // Inactive user WITH explicit dashboard.view MUST still be denied
    auth.user = {
      id: 2,
      name: 'Disabled User',
      is_active: false,
      role: {
        id: 2,
        name: 'Analyst',
        is_super_admin: false,
        permissions: ['dashboard.view', 'charges.view'],
      },
    };
    expect(auth.hasExplicitPermission('dashboard.view')).toBe(false);
    expect(auth.hasExplicitPermission('charges.view')).toBe(false);

    // Active user with verbatim dashboard.view + charges.view succeeds
    auth.user = {
      id: 3,
      name: 'Active Analyst',
      is_active: true,
      role: {
        id: 3,
        name: 'Analyst',
        is_super_admin: false,
        permissions: ['dashboard.view', 'charges.view'],
      },
    };
    expect(auth.hasExplicitPermission('dashboard.view')).toBe(true);
    expect(auth.hasExplicitPermission('charges.view')).toBe(true);
    expect(auth.hasExplicitPermission('warehouses.view')).toBe(false);
  });

  it('blocks /kpi-dashboard route beforeEnter and hides NavigationDrawer item without explicit dashboard.view', () => {
    const auth = useAuth();
    const kpiRoute = findRouteByName(routes, 'kpi_dashboard');
    expect(kpiRoute).toBeTruthy();
    expect(typeof kpiRoute.beforeEnter).toBe('function');

    // 1. Super Admin without dashboard.view -> redirected to index + omitted from NavigationDrawer
    auth.user = {
      id: 10,
      is_active: true,
      role: {
        id: 10,
        name: 'Super Admin',
        is_super_admin: true,
        permissions: ['dashboard.manage', 'charges.view'],
      },
    };

    const nextBlocked = vi.fn();
    kpiRoute.beforeEnter({ name: 'kpi_dashboard' }, { name: 'index' }, nextBlocked);
    expect(nextBlocked).toHaveBeenCalledWith({ name: 'index' });

    const navVm = {
      auth,
      t: (k) => k,
      get rawSections() {
        return NavigationDrawer.computed.rawSections.call(this);
      },
    };
    const sectionsWithoutPerm = NavigationDrawer.computed.visibleSections.call(navVm);
    const allNavIds1 = sectionsWithoutPerm.flatMap((s) => s.items.map((i) => i.id));
    expect(allNavIds1).not.toContain('kpi_dashboard');

    // 2. Inactive user with dashboard.view -> redirected to index + omitted from NavigationDrawer
    auth.user.is_active = false;
    auth.user.role.permissions = ['dashboard.view'];
    const nextInactive = vi.fn();
    kpiRoute.beforeEnter({ name: 'kpi_dashboard' }, { name: 'index' }, nextInactive);
    expect(nextInactive).toHaveBeenCalledWith({ name: 'index' });

    const sectionsInactive = NavigationDrawer.computed.visibleSections.call(navVm);
    expect(sectionsInactive.flatMap((s) => s.items.map((i) => i.id))).not.toContain('kpi_dashboard');

    // 3. Active user WITH verbatim dashboard.view -> allowed + visible with #7B1FA2
    auth.user.is_active = true;
    const nextAllowed = vi.fn();
    kpiRoute.beforeEnter({ name: 'kpi_dashboard' }, { name: 'index' }, nextAllowed);
    expect(nextAllowed).toHaveBeenCalledWith();

    const sectionsAllowed = NavigationDrawer.computed.visibleSections.call(navVm);
    const kpiNavItem = sectionsAllowed.flatMap((s) => s.items).find((i) => i.id === 'kpi_dashboard');
    expect(kpiNavItem).toBeTruthy();
    expect(kpiNavItem.color).toBe('#7B1FA2');
    expect(kpiNavItem.explicitPerm).toBe(true);
  });
});

describe('Stage 9B KpiDashboard Store Coalescing, Filters, Auth Boundary Reset & WS Relevance', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    resetKpiDashboardInFlightGuards();
    localStorageMap.clear();
    sessionStorageMap.clear();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('coalesces concurrent fetchOverview calls and respects warehouse filter permission gating', async () => {
    const auth = useAuth();
    auth.user = {
      id: 7,
      is_active: true,
      role: { id: 7, is_super_admin: false, permissions: ['dashboard.view', 'charges.view'] },
    };

    const store = useKpiDashboard();
    // Attempting to set warehouse_id without warehouses.view strips warehouse params
    store.setFilters({
      date_start: '2026-01-01',
      date_end: '2026-06-01', // > 92 days -> auto-switches daily -> monthly
      granularity: 'daily',
      warehouse_id: 99,
      stock_regime: 'company',
    });

    expect(store.filters.granularity).toBe('monthly');
    expect(store.filters.warehouse_id).toBeNull();
    expect(store.filters.stock_regime).toBe('all');

    let resolveGet;
    const pendingGet = new Promise((res) => {
      resolveGet = res;
    });
    const getSpy = vi.spyOn(axios, 'get').mockReturnValue(pendingGet);

    const p1 = store.fetchOverview();
    const p2 = store.fetchOverview();

    expect(getSpy).toHaveBeenCalledTimes(1);
    const passedParams = getSpy.mock.calls[0][1].params;
    expect(passedParams).toEqual({
      date_start: '2026-01-01',
      date_end: '2026-06-01',
      granularity: 'monthly',
      fiscal_year: 2026,
    });
    expect(passedParams).not.toHaveProperty('warehouse_id');
    expect(passedParams).not.toHaveProperty('stock_regime');

    const mockOverview = {
      ok: true,
      last_updated_at: '2026-06-01T12:00:00Z',
      period: { date_start: '2026-01-01', date_end: '2026-06-01', granularity: 'monthly' },
      permissions: { 'dashboard.view': true, 'charges.view': true },
      available_filters: { warehouses: [], stock_regimes: [] },
      kpis: [{ id: 'charges_purchases_ht', category: 'procurement', metrics: { total_ht_mad: 1000 } }],
      charts: {},
      meta: { fiscal_context: { company_city: 'Dakhla', applies_tva: false, default_tva_rate: 0 } },
    };
    resolveGet({ data: mockOverview });

    const [r1, r2] = await Promise.all([p1, p2]);
    expect(r1).toEqual(mockOverview);
    expect(r2).toEqual(mockOverview);
    expect(store.kpis).toHaveLength(1);
    expect(store.lastUpdatedAt).toBe('2026-06-01T12:00:00Z');

    // Now grant warehouses.view and verify warehouse_id + stock_regime ARE sent
    auth.user = {
      id: 7,
      is_active: true,
      role: { id: 8, is_super_admin: false, permissions: ['dashboard.view', 'warehouses.view'] },
    };
    store.syncWithAuth(auth);
    store.setFilters({ warehouse_id: 5, stock_regime: 'third_party' });
    getSpy.mockResolvedValueOnce({ data: { ...mockOverview, kpis: [] } });
    await store.fetchOverview({ force: true });

    expect(getSpy).toHaveBeenCalledTimes(2);
    expect(getSpy.mock.calls[1][1].params).toMatchObject({
      warehouse_id: 5,
      stock_regime: 'third_party',
    });
  });

  it('clears KpiDashboard store state completely on clearAppCachesOnAuthBoundary and runtime permission revocation', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuth(pinia);
    const store = useKpiDashboard(pinia);

    auth.user = {
      id: 15,
      is_active: true,
      role: { id: 3, is_super_admin: false, permissions: ['dashboard.view', 'charges.view'] },
    };
    store.overview = { ok: true, kpis: [{ id: 'charges_purchases_ht', metrics: {} }], charts: {} };
    store.lastUpdatedAt = '2026-06-15T10:00:00Z';
    store._boundUserKey = '15:3:charges.view|dashboard.view';
    store.drillDown.open = true;
    store.drillDown.kpiId = 'charges_purchases_ht';
    store.drillDown.rows = [{ id: 1 }];

    // 1. Auth boundary cleanup clears KpiDashboard completely
    await clearAppCachesOnAuthBoundary({ pinia });
    expect(store.overview).toBeNull();
    expect(store.lastUpdatedAt).toBeNull();
    expect(store._boundUserKey).toBe('');
    expect(store.drillDown.open).toBe(false);
    expect(store.drillDown.rows).toEqual([]);

    // 2. Runtime permission revocation via syncWithAuth resets state
    auth.user = {
      id: 16,
      is_active: true,
      role: { id: 4, is_super_admin: false, permissions: ['dashboard.view', 'charges.view'] },
    };
    store.syncWithAuth(auth);
    store.overview = { ok: true, kpis: [{ id: 'charges_purchases_ht', metrics: {} }], charts: {} };
    store.drillDown.open = true;

    // Remove dashboard.view from role
    auth.user = {
      id: 16,
      is_active: true,
      role: { id: 4, is_super_admin: false, permissions: ['charges.view'] },
    };
    const revResult = store.syncWithAuth(auth);
    expect(revResult.revoked).toBe(true);
    expect(store.overview).toBeNull();
    expect(store.drillDown.open).toBe(false);
  });

  it('filters WebSocket model-changed events strictly by explicit module permission', () => {
    const auth = useAuth();
    auth.user = {
      id: 21,
      is_active: true,
      role: {
        id: 21,
        is_super_admin: true, // Super Admin MUST NOT bypass
        permissions: ['dashboard.view', 'charges.view'],
      },
    };

    expect(isRelevantKpiModelEvent('Charge', auth)).toBe(true);
    expect(isRelevantKpiModelEvent('App\\Models\\Charge', auth)).toBe(true);
    expect(isRelevantKpiModelEvent('SparePart', auth)).toBe(false);
    expect(isRelevantKpiModelEvent('AccountingEntry', auth)).toBe(false);

    // Without dashboard.view -> false for everything
    auth.user.role.permissions = ['charges.view', 'spare_parts.view'];
    expect(isRelevantKpiModelEvent('Charge', auth)).toBe(false);
  });
});

describe('Stage 9B UI States, Responsive Layout, Locale Formatting & WebSocket Snackbar', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('renders Loading, Empty, Error, Stale, Incomplete, Last Updated, Period, and Responsive Grid cleanly without color="info"', async () => {
    // 1. Source audit across all kpi_dashboard/*.vue: #7B1FA2 present, ZERO color="info" / text-info / type="info"
    const kpiDir = path.join(ROOT_DIR, 'resources/js/components/kpi_dashboard');
    const vueFiles = fs.readdirSync(kpiDir).filter((f) => f.endsWith('.vue'));
    expect(vueFiles.length).toBeGreaterThanOrEqual(5);

    let hasPurpleAccent = false;
    for (const file of vueFiles) {
      const content = fs.readFileSync(path.join(kpiDir, file), 'utf8');
      if (content.includes('#7B1FA2')) hasPurpleAccent = true;
      expect(content, `${file} must NOT use color="info"`).not.toMatch(/color\s*=\s*["']info["']/i);
      expect(content, `${file} must NOT use text-info`).not.toMatch(/\btext-info\b/i);
      expect(content, `${file} must NOT use type="info"`).not.toMatch(/type\s*=\s*["']info["']/i);
    }
    expect(hasPurpleAccent).toBe(true);

    // 2. Loading skeleton renders accessible role="status" and responsive grid columns
    const skelHtml = await renderComponentSsr(KpiSkeleton, { cardCount: 4, chartCount: 2 });
    expect(skelHtml).toContain('role="status"');
    expect(skelHtml).toContain('aria-busy="true"');
    expect(skelHtml).toContain('v-col-12');
    expect(skelHtml).toContain('v-col-sm-6');
    expect(skelHtml).toContain('v-col-lg-4');
    expect(skelHtml).toContain('v-col-xl-3');

    // 3. Empty (0 permitted KPIs), Error + Retry, and Stale banners in index.vue
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuth(pinia);
    const main = useMain(pinia);
    const kpiStore = useKpiDashboard(pinia);
    main.lang = { code: 'en', short: 'en' };
    auth.user = {
      id: 30,
      is_active: true,
      role: { id: 30, is_super_admin: false, permissions: ['dashboard.view'] },
    };
    kpiStore.filters = {
      date_start: '2026-06-01',
      date_end: '2026-06-30',
      granularity: 'daily',
      warehouse_id: null,
      stock_regime: 'all',
      fiscal_year: 2026,
    };
    kpiStore.lastUpdatedAt = '2026-06-15T14:30:00Z';
    kpiStore.stale = true;
    kpiStore.error = 'kpi_error_generic';
    kpiStore.overview = {
      ok: true,
      last_updated_at: '2026-06-15T14:30:00Z',
      period: { date_start: '2026-06-01', date_end: '2026-06-30', granularity: 'daily' },
      permissions: { 'dashboard.view': true },
      available_filters: { warehouses: [], stock_regimes: [] },
      kpis: [],
      charts: {},
      meta: { fiscal_context: { company_city: 'Dakhla', applies_tva: false, default_tva_rate: 0 } },
    };

    const emptyErrorHtml = await renderComponentSsr(KpiDashboardPage, {}, { pinia, locale: 'en' });
    expect(emptyErrorHtml).toContain(enDict.kpi_stale_banner);
    expect(emptyErrorHtml).toContain(enDict.kpi_error_title);
    expect(emptyErrorHtml).toContain(enDict.retry);
    expect(emptyErrorHtml).toContain(enDict.kpi_empty_no_permissions_title);
    expect(emptyErrorHtml).toContain(enDict.kpi_last_updated_short);
    expect(emptyErrorHtml).toContain('Dakhla');

    // 4. Incomplete KPI card renders incomplete reason + '—' without fabricating values + responsive columns
    const cardsHtml = await renderComponentSsr(
      KpiCardGrid,
      {
        locale: 'fr',
        weightUnit: 'tonnes',
        kpis: [
          {
            id: 'production_yield_equilibrium',
            category: 'production',
            status: 'incomplete',
            incomplete: true,
            unavailable_reason: 'missing_fresh_reception_baseline',
            currency: null,
            tax_basis: 'NONE',
            unit: '%',
            metrics: {
              fresh_reception_kg: 0,
              frozen_weight_kg: 1500,
              guano_weight_kg: 200,
              equilibrium_kg: 1700,
              frozen_yield_pct: null,
              guano_ratio_pct: 13.33,
            },
            drill_down: { route_name: 'production_list', api_endpoint: '/api/kpi/drill-down/production_yield_equilibrium' },
          },
        ],
      },
      { locale: 'fr' }
    );
    expect(cardsHtml).toContain(frDict.kpi_status_incomplete);
    expect(cardsHtml).toContain(frDict.kpi_reason_missing_fresh_reception_baseline);
    expect(cardsHtml).toContain('v-col-12 v-col-sm-6 v-col-lg-4 v-col-xl-3');
    expect(cardsHtml).toContain('—'); // null yield NOT fabricated
    expect(cardsHtml).toContain('1,700 t'); // French decimal comma & tonnes conversion
    expect(cardsHtml).toContain('13,33%');

    // 5. KpiChartsPanel: zero decorative charts when empty; locale-aware categories/units when populated
    const noChartsHtml = await renderComponentSsr(KpiChartsPanel, { charts: {} }, { locale: 'en' });
    expect(noChartsHtml).not.toContain('mock-apexchart');

    const chartSample = {
      operations_value_timeseries: {
        chart_type: 'line',
        title_key: 'kpi_chart_operations_timeseries',
        categories: ['2026-06-15'],
        series: [{ key: 'charges_ht', label_key: 'kpi_series_charges_ht', unit: 'MAD', data: [12500.5] }],
      },
    };
    const frChartsHtml = await renderComponentSsr(
      KpiChartsPanel,
      { charts: chartSample, locale: 'fr', weightUnit: 'kg' },
      { locale: 'fr' }
    );
    expect(frChartsHtml).toContain('mock-apexchart');
    expect(frChartsHtml).toContain(frDict.kpi_chart_operations_timeseries);

    // Verify chart options formatter uses locale-aware unit translation
    const chartVm = {
      locale: 'fr',
      isDark: false,
      weightUnit: 'tonnes',
      donutSelectedSeries: {},
      $t: (k) => frDict[k] || k,
      $te: (k) => Object.prototype.hasOwnProperty.call(frDict, k),
      get intlLocale() { return KpiChartsPanel.computed.intlLocale.call(this); },
      ...KpiChartsPanel.methods,
    };
    expect(chartVm.formatChartValue(2.5, 'kg')).toContain(frDict.kpi_unit_tonnes);
    expect(chartVm.convertValueForDisplay(2500, 'kg')).toBe(2.5);

    // 6. DrillDownDialog renders columns & rows cleanly
    const drillHtml = await renderComponentSsr(
      KpiDrillDownDialog,
      {
        locale: 'en',
        periodLabel: 'Jun 01, 2026 → Jun 30, 2026',
        drillDown: {
          open: true,
          kpiId: 'charges_purchases_ht',
          routeName: 'list_charge',
          loading: false,
          error: null,
          columns: [
            { key: 'date', label_key: 'kpi_col_date', type: 'date' },
            { key: 'reference', label_key: 'kpi_col_reference', type: 'text' },
            { key: 'amount_ht_mad', label_key: 'kpi_col_amount_ht', type: 'currency' },
          ],
          rows: [
            { id: 1, date: '2026-06-15', reference: 'REC-101', amount_ht_mad: 40000 },
          ],
          meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
          stream: 'all',
        },
      },
      { locale: 'en' }
    );
    expect(drillHtml).toContain('REC-101');
  });

  it('triggers debounced overview refresh and Summary Snackbar on authorized WebSocket model-changed events only', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuth(pinia);
    const kpiStore = useKpiDashboard(pinia);

    auth.user = {
      id: 40,
      is_active: true,
      role: { id: 40, is_super_admin: false, permissions: ['dashboard.view', 'charges.view'] },
    };

    const fetchSpy = vi.spyOn(kpiStore, 'fetchOverview').mockResolvedValue({
      ok: true,
      kpis: [{ id: 'charges_purchases_ht', metrics: {} }],
      charts: {},
    });

    const vmMock = {
      auth,
      kpiStore,
      _isActive: true,
      _wsRefreshTimer: null,
      summarySnackbar: { show: false, title: '', detail: '', actor: '', isRemote: false, icon: '', iconColor: '' },
      snackbarProgress: 100,
      snackbarTimer: null,
      $t: (k, params) => (params ? `${k}:${JSON.stringify(params)}` : k),
      get hasDashboardView() { return true; },
      onModelChanged: KpiDashboardPage.methods.onModelChanged,
      showSummarySnackbar: KpiDashboardPage.methods.showSummarySnackbar,
      closeSummarySnackbar: KpiDashboardPage.methods.closeSummarySnackbar,
    };

    // 1. Unauthorized module event (SparePart without spare_parts.view) -> ignored
    vmMock.onModelChanged({ model: 'SparePart', action: 'updated', user_name: 'Bob', is_local: false });
    await vi.advanceTimersByTimeAsync(500);
    expect(fetchSpy).not.toHaveBeenCalled();
    expect(vmMock.summarySnackbar.show).toBe(false);

    // 2. Authorized remote Charge event -> debounces 400ms, refreshes, opens Summary Snackbar
    vmMock.onModelChanged({ model: 'Charge', action: 'created', user_name: 'Alice', is_local: false });
    await vi.advanceTimersByTimeAsync(450);
    expect(fetchSpy).toHaveBeenCalledWith({ force: true, silent: true });
    expect(vmMock.summarySnackbar.show).toBe(true);
    expect(vmMock.summarySnackbar.isRemote).toBe(true);
    expect(vmMock.summarySnackbar.actor).toBe('Alice');

    vmMock.closeSummarySnackbar();
  });
});

describe('Stage 9A Service Worker Non-Caching Proof for KPI API Endpoints', () => {
  it('NEVER caches /api/kpi/overview, /api/kpi/kpis/*, or /api/kpi/drill-down/* in public/service-worker.js', async () => {
    const swSource = fs.readFileSync(path.join(ROOT_DIR, 'public/service-worker.js'), 'utf8');
    const listeners = new Map();
    const putSpy = vi.fn();
    const mockCaches = {
      open: vi.fn(async () => ({ put: putSpy, addAll: vi.fn(async () => {}) })),
      keys: vi.fn(async () => []),
      delete: vi.fn(async () => true),
      match: vi.fn(async () => undefined),
    };

    const selfObj = {
      location: { origin: 'https://villamar.jupiter.local' },
      addEventListener: (type, fn) => {
        if (!listeners.has(type)) listeners.set(type, []);
        listeners.get(type).push(fn);
      },
      clients: { claim: vi.fn(async () => {}), matchAll: vi.fn(async () => []) },
    };

    vm.runInNewContext(swSource, {
      self: selfObj,
      caches: mockCaches,
      clients: selfObj.clients,
      fetch: vi.fn(),
      URL,
      Set,
      Promise,
      Error,
      Object,
      String,
      Boolean,
      Array,
      Date,
      encodeURIComponent,
      console,
    });

    const kpiUrls = [
      '/api/kpi/overview',
      '/API/KPI/OVERVIEW',
      '/api/kpi/overview?date_start=2026-06-01&date_end=2026-06-30#section',
      '/api/kpi/kpis/charges_purchases_ht',
      '/api/kpi/drill-down/charges_purchases_ht?page=1&per_page=25',
    ];

    for (const urlPath of kpiUrls) {
      const req = {
        url: `https://villamar.jupiter.local${urlPath}`,
        method: 'GET',
        mode: 'cors',
        headers: { has: () => false, get: () => null },
      };

      expect(selfObj.isNeverCacheRequest(req, req.url)).toBe(true);
      expect(selfObj.isAllowlistedStaticAsset(req.url)).toBe(false);

      let responded = false;
      for (const fn of listeners.get('fetch') || []) {
        fn({
          request: req,
          respondWith: () => {
            responded = true;
          },
        });
      }
      expect(responded).toBe(false);
    }

    // Even isCacheableStaticResponse rejects no-store/private responses
    expect(selfObj.isCacheableStaticResponse({
      ok: true,
      status: 200,
      type: 'basic',
      headers: {
        get: (h) => (String(h).toLowerCase() === 'cache-control' ? 'no-store, private' : null),
      },
    })).toBe(false);
    expect(putSpy).not.toHaveBeenCalled();
  });

  it('switches daily granularity to monthly strictly above 92 inclusive days in KpiDashboard store', () => {
    setActivePinia(createPinia());
    const auth = useAuth();
    auth.user = {
      id: 77,
      is_active: true,
      role: { id: 77, is_super_admin: false, permissions: ['dashboard.view'] },
    };

    const store = useKpiDashboard();
    // 2026-01-01 to 2026-04-02 = 92 days inclusive -> keeps daily
    store.setFilters({
      date_start: '2026-01-01',
      date_end: '2026-04-02',
      granularity: 'daily',
    });
    expect(store.dateSpanDays).toBe(92);
    expect(store.filters.granularity).toBe('daily');

    // 2026-01-01 to 2026-04-03 = 93 days inclusive -> auto-switches to monthly
    store.setFilters({
      date_start: '2026-01-01',
      date_end: '2026-04-03',
      granularity: 'daily',
    });
    expect(store.dateSpanDays).toBe(93);
    expect(store.filters.granularity).toBe('monthly');
  });
});

describe('Stage 9B Full en/fr/es Locale Key Parity Check', () => {
  it('maintains 100% key parity across locals/{en,es,fr}.json and resources/js/locales/{en,es,fr}/app.json', () => {
    const files = [
      'locals/en.json',
      'locals/es.json',
      'locals/fr.json',
      'resources/js/locales/en/app.json',
      'resources/js/locales/es/app.json',
      'resources/js/locales/fr/app.json',
    ];

    const dicts = files.map((f) => ({
      file: f,
      data: JSON.parse(fs.readFileSync(path.join(ROOT_DIR, f), 'utf8')),
    }));

    const baseKeys = Object.keys(dicts[0].data).sort();
    for (const entry of dicts) {
      const keys = Object.keys(entry.data).sort();
      expect(keys, `Key mismatch in ${entry.file}`).toEqual(baseKeys);
    }

    const requiredKpiKeys = [
      'kpi_dashboard',
      'kpi_dashboard_subtitle',
      'kpi_readonly_badge',
      'kpi_last_updated_short',
      'kpi_title_charges_purchases_ht',
      'kpi_title_production_output_volume',
      'kpi_title_production_yield_equilibrium',
      'kpi_title_shippings_sales_volume',
      'kpi_title_warehouse_merchandise_stock',
      'kpi_title_warehouse_storage_revenue',
      'kpi_title_warehouse_transfers_volume',
      'kpi_title_client_invoicing_revenue',
      'kpi_title_client_settlement_receivables',
      'kpi_title_supplier_invoicing_payables',
      'kpi_title_supplier_settlement_payables',
      'kpi_title_workforce_payroll_activity',
      'kpi_title_spare_parts_mro_stock',
      'kpi_title_accounting_fec_ledger',
      'kpi_title_operational_trading_spread',
      'kpi_reason_missing_wap_valuation',
      'kpi_reason_missing_fresh_reception_baseline',
      'kpi_chart_operations_timeseries',
      'kpi_col_amount_ht',
    ];

    for (const entry of dicts) {
      for (const k of requiredKpiKeys) {
        expect(typeof entry.data[k], `Missing ${k} in ${entry.file}`).toBe('string');
        expect(entry.data[k].trim().length, `Empty ${k} in ${entry.file}`).toBeGreaterThan(0);
      }
    }
  });
});
