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
    currentRoute: { value: { name: 'audit_logs' } },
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
  useAuditLogs,
  REDACTED_SENTINEL,
  computeAuthBindingKey,
  isRelevantAuditModelEvent,
  resetAuditLogsInFlightGuards,
} from '@/stores/AuditLogs.js';
import { clearAppCachesOnAuthBoundary } from '@/services/pwaCacheCleanup.js';
import NavigationDrawer from '@/components/schema/NavigationDrawer.vue';
import CommandPalette from '@/components/schema/CommandPalette.vue';
import AuditLogCenter from '@/components/audit_logs/index.vue';
import AuditDetailDialog from '@/components/audit_logs/AuditDetailDialog.vue';
import AuditSkeleton from '@/components/audit_logs/AuditSkeleton.vue';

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

async function renderComponentSsr(component, props = {}, { pinia, locale = 'en', xs = false } = {}) {
  const app = createSSRApp({
    render: () => h(component, props),
  });
  app.use(pinia || createPinia());
  app.use(createTestI18n(locale));
  registerVuetifyStubs(app);
  app.config.globalProperties.$vuetify = {
    display: { xs, mdAndUp: !xs, width: xs ? 390 : 1280 },
  };
  app.config.globalProperties.$route = { name: 'audit_logs', query: {} };
  app.config.globalProperties.$router = {
    push: vi.fn(() => Promise.resolve()),
    replace: vi.fn(() => Promise.resolve()),
  };
  return renderToString(app);
}

describe('Stage 9C Frontend Zero-Bypass RBAC, Route, NavigationDrawer & CommandPalette Gating', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it('blocks /audit-logs route and hides NavigationDrawer & CommandPalette items for is_super_admin=true without explicit audit permissions', () => {
    const auth = useAuth();
    const auditRoute = findRouteByName(routes, 'audit_logs');
    expect(auditRoute).toBeTruthy();
    expect(typeof auditRoute.beforeEnter).toBe('function');

    // 1. Super Admin WITHOUT any of the 4 explicit audit permissions -> denied everywhere
    auth.user = {
      id: 1,
      name: 'Super Admin',
      is_active: true,
      role: {
        id: 1,
        name: 'Super Admin',
        is_super_admin: true,
        permissions: ['dashboard.view', 'charges.view', 'users.roles', '*'],
      },
    };

    const nextBlocked = vi.fn();
    auditRoute.beforeEnter({ name: 'audit_logs' }, { name: 'index' }, nextBlocked);
    expect(nextBlocked).toHaveBeenCalledWith({ name: 'index' });

    const navVm = {
      auth,
      t: (k) => k,
      get rawSections() {
        return NavigationDrawer.computed.rawSections.call(this);
      },
    };
    const navIdsWithoutPerm = NavigationDrawer.computed.visibleSections.call(navVm)
      .flatMap((s) => s.items.map((i) => i.id));
    expect(navIdsWithoutPerm).not.toContain('audit_logs');

    const cmdVm = {
      auth,
      lang: 'en',
      $t: (k) => k,
      $te: () => false,
    };
    cmdVm.t = CommandPalette.methods.t.bind(cmdVm);
    const cmdRoutesWithoutPerm = CommandPalette.computed.catalog.call(cmdVm).map((i) => i.routeName);
    expect(cmdRoutesWithoutPerm).not.toContain('audit_logs');

    // 2. Inactive user WITH explicit users.manage -> still denied
    auth.user = {
      id: 2,
      name: 'Inactive Admin',
      is_active: false,
      role: { id: 2, is_super_admin: false, permissions: ['users.manage'] },
    };
    const nextInactive = vi.fn();
    auditRoute.beforeEnter({ name: 'audit_logs' }, { name: 'index' }, nextInactive);
    expect(nextInactive).toHaveBeenCalledWith({ name: 'index' });
    expect(
      NavigationDrawer.computed.visibleSections.call(navVm).flatMap((s) => s.items.map((i) => i.id))
    ).not.toContain('audit_logs');
    expect(CommandPalette.computed.catalog.call(cmdVm).map((i) => i.routeName)).not.toContain('audit_logs');

    // 3. Active user WITH any explicit audit permission (e.g. accounting.fec.view) -> allowed & visible with #7B1FA2
    for (const explicitPerm of ['users.manage', 'ai.mutations.view_audit', 'accounting.fec.view', 'ai_prompt.view']) {
      auth.user = {
        id: 3,
        name: 'Authorized Auditor',
        is_active: true,
        role: { id: 3, is_super_admin: false, permissions: [explicitPerm] },
      };

      const nextAllowed = vi.fn();
      auditRoute.beforeEnter({ name: 'audit_logs' }, { name: 'index' }, nextAllowed);
      expect(nextAllowed).toHaveBeenCalledWith();

      const navItem = NavigationDrawer.computed.visibleSections.call(navVm)
        .flatMap((s) => s.items)
        .find((i) => i.id === 'audit_logs');
      expect(navItem).toBeTruthy();
      expect(navItem.color).toBe('#7B1FA2');

      const cmdItem = CommandPalette.computed.catalog.call(cmdVm)
        .find((i) => i.routeName === 'audit_logs');
      expect(cmdItem).toBeTruthy();
      expect(cmdItem.color).toBe('#7B1FA2');
    }
  });
});

describe('Stage 9C AuditLogs Pinia Store Logic, Deduplication, Auth Boundary & WS Relevance', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    resetAuditLogsInFlightGuards();
    localStorageMap.clear();
    sessionStorageMap.clear();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('handles fetchSources, fetchLogs, source switching, filter/pagination, actorsForActiveSource, and in-flight deduplication', async () => {
    const auth = useAuth();
    auth.user = {
      id: 11,
      name: 'Auditor',
      is_active: true,
      role: { id: 5, is_super_admin: false, permissions: ['users.manage', 'accounting.fec.view'] },
    };

    const store = useAuditLogs();

    let resolveSources;
    const sourcesPromise = new Promise((res) => { resolveSources = res; });
    let resolveLogs;
    const logsPromise = new Promise((res) => { resolveLogs = res; });

    const getSpy = vi.spyOn(axios, 'get').mockImplementation((url) => {
      if (url === '/api/audit/sources') return sourcesPromise;
      if (url === '/api/audit/logs') return logsPromise;
      return Promise.resolve({ data: {} });
    });

    // Concurrent fetchSources deduplicated into 1 network call
    const s1 = store.fetchSources();
    const s2 = store.fetchSources();
    expect(getSpy).toHaveBeenCalledTimes(1);

    resolveSources({
      data: {
        ok: true,
        sources: [
          { key: 'general_audit', can_view_all_actors: true, can_view_sql: false, tamper_evident: false, immutable: false },
          { key: 'accounting_journal', can_view_all_actors: true, can_view_sql: false, tamper_evident: true, immutable: true },
        ],
        permissions: { 'users.manage': true, 'accounting.fec.view': true, 'ai.view_sql': false },
        filter_options: {
          actions: ['created', 'updated'],
          entity_types: ['Charge'],
          journals: [{ code: 'VT', label: 'Ventes' }],
          fiscal_years: [2026],
          actors_by_source: {
            general_audit: [{ id: 11, name: 'Auditor' }],
            accounting_journal: [{ id: 22, name: 'Accountant' }],
          },
        },
      },
    });

    await Promise.all([s1, s2]);
    expect(store.sourcesLoaded).toBe(true);
    expect(store.activeSource).toBe('general_audit');
    expect(store.actorsForActiveSource).toEqual([{ id: 11, name: 'Auditor' }]);

    // Concurrent fetchLogs with identical params deduplicated
    const l1 = store.fetchLogs();
    const l2 = store.fetchLogs();
    expect(getSpy).toHaveBeenCalledTimes(2); // 1 sources + 1 logs

    resolveLogs({
      data: {
        ok: true,
        source: 'general_audit',
        logs: [{ id: 90, source: 'general_audit', actor_name: 'Auditor', action: 'created', entity_type: 'Charge', entity_id: 5 }],
        meta: { current_page: 1, last_page: 3, per_page: 25, total: 60 },
        last_updated_at: '2026-12-23T10:00:00Z',
      },
    });
    await Promise.all([l1, l2]);
    expect(store.logs).toHaveLength(1);
    expect(store.meta.total).toBe(60);

    // Filter & pagination updates
    store.setFilters({ action: 'created', per_page: 500 }); // clamped to 100
    expect(store.filters.per_page).toBe(100);
    expect(store.filters.page).toBe(1);

    store.setFilters({ page: 2 });
    expect(store.filters.page).toBe(2);

    // Source switching clears source-specific filters & updates actorsForActiveSource
    store.setActiveSource('accounting_journal');
    expect(store.activeSource).toBe('accounting_journal');
    expect(store.filters.action).toBeNull();
    expect(store.filters.page).toBe(1);
    expect(store.actorsForActiveSource).toEqual([{ id: 22, name: 'Accountant' }]);

    // resetFilters restores defaults
    store.resetFilters();
    expect(store.filters.search).toBe('');
    expect(store.filters.actor_id).toBeNull();
  });

  it('resets store on syncWithAuth revocation/user-switch and wipes completely on clearAppCachesOnAuthBoundary()', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuth(pinia);
    const store = useAuditLogs(pinia);

    auth.user = {
      id: 10,
      name: 'User A',
      is_active: true,
      role: { id: 1, is_super_admin: false, permissions: ['users.manage', 'charges.view'] },
    };

    const keyA = computeAuthBindingKey(auth);
    expect(keyA).toBe('10:1:charges.view|users.manage');

    store.syncWithAuth(auth);
    store.sources = [{ key: 'general_audit' }];
    store.activeSource = 'general_audit';
    store.sourcesLoaded = true;
    store.logs = [{ id: 1, action: 'created' }];
    store.detailOpen = true;
    store.selectedLog = { id: 1 };

    // 1. User switch resets stale source/logs and marks stale
    auth.user = {
      id: 20,
      name: 'User B',
      is_active: true,
      role: { id: 2, is_super_admin: false, permissions: ['accounting.fec.view'] },
    };
    const switchResult = store.syncWithAuth(auth);
    expect(switchResult).toEqual({ revoked: false, changed: true });
    expect(store.sources).toEqual([]);
    expect(store.logs).toEqual([]);
    expect(store.detailOpen).toBe(false);
    expect(store.sourcesLoaded).toBe(false);

    // 2. Permission revocation resets everything immediately
    store.sources = [{ key: 'accounting_journal' }];
    store.logs = [{ id: 2 }];
    auth.user = {
      id: 20,
      name: 'User B',
      is_active: true,
      role: { id: 2, is_super_admin: false, permissions: ['charges.view'] },
    };
    const revokeResult = store.syncWithAuth(auth);
    expect(revokeResult).toEqual({ revoked: true, changed: true });
    expect(store.sources).toEqual([]);
    expect(store.logs).toEqual([]);
    expect(store._boundUserKey).toBe('');

    // 3. clearAppCachesOnAuthBoundary wipes AuditLogs store
    auth.user = {
      id: 30,
      name: 'User C',
      is_active: true,
      role: { id: 3, is_super_admin: false, permissions: ['users.manage'] },
    };
    store.syncWithAuth(auth);
    store.sources = [{ key: 'general_audit' }];
    store.logs = [{ id: 99 }];
    store.detailOpen = true;

    await clearAppCachesOnAuthBoundary({ pinia });
    expect(store.sources).toEqual([]);
    expect(store.logs).toEqual([]);
    expect(store.detailOpen).toBe(false);
    expect(store._boundUserKey).toBe('');
  });

  it('filters WebSocket model-changed events strictly by explicit permissions and refreshes on KeepAlive activated()', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuth(pinia);
    const store = useAuditLogs(pinia);

    // Super admin without explicit perms -> always false
    auth.user = {
      id: 1,
      is_active: true,
      role: { id: 1, is_super_admin: true, permissions: ['dashboard.view'] },
    };
    expect(isRelevantAuditModelEvent('Charge', auth, 'general_audit')).toBe(false);
    expect(isRelevantAuditModelEvent('PasswordResetLog', auth, 'general_audit')).toBe(false);

    // users.manage + charges.view -> Charge allowed on general_audit, SparePart denied, AccountingEntry denied
    auth.user = {
      id: 2,
      is_active: true,
      role: { id: 2, is_super_admin: false, permissions: ['users.manage', 'charges.view'] },
    };
    expect(isRelevantAuditModelEvent('Charge', auth, 'general_audit')).toBe(true);
    expect(isRelevantAuditModelEvent('App\\Models\\Charge', auth, 'general_audit')).toBe(true);
    expect(isRelevantAuditModelEvent('SparePart', auth, 'general_audit')).toBe(false);
    expect(isRelevantAuditModelEvent('PasswordResetLog', auth, 'general_audit')).toBe(false);
    expect(isRelevantAuditModelEvent('AiMutationAuditLog', auth, 'ai_mutations')).toBe(false);

    // KeepAlive deactivated -> onModelChanged marks stale -> activated() triggers silent refresh
    vi.useFakeTimers();
    const fetchSpy = vi.spyOn(store, 'fetchLogs').mockResolvedValue({ ok: true, logs: [] });
    store.syncWithAuth(auth);
    store.activeSource = 'general_audit';

    const vmMock = {
      auth,
      auditStore: store,
      _isActive: false,
      _wsRefreshTimer: null,
      _lastWsSeq: 0,
      hasAnyAuditAccess: true,
      $router: { replace: vi.fn(() => Promise.resolve()) },
      $t: (k) => k,
      onModelChanged: AuditLogCenter.methods.onModelChanged,
      showSummarySnackbar: vi.fn(),
    };

    vmMock.onModelChanged({ model: 'Charge', action: 'created', user_name: 'Alice', is_local: false });
    expect(store.stale).toBe(true);
    expect(fetchSpy).not.toHaveBeenCalled();

    AuditLogCenter.activated.call(vmMock);
    expect(vmMock._isActive).toBe(true);
    expect(fetchSpy).toHaveBeenCalledWith({ force: true, silent: true });

    // When active, remote authorized event triggers debounced refresh + Summary Snackbar
    fetchSpy.mockClear();
    vmMock.onModelChanged({ model: 'Charge', action: 'updated', user_name: 'Bob', is_local: false });
    await vi.advanceTimersByTimeAsync(500);
    expect(fetchSpy).toHaveBeenCalledWith({ force: true, silent: true });
    expect(vmMock.showSummarySnackbar).toHaveBeenCalled();

    vi.useRealTimers();
  });
});

describe('Stage 9C UI States, Object Summary, Redacted Chip, XSS Safety, Design Rules & Responsive/i18n', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('enforces #7B1FA2 accent, ZERO color="info"/text-info/type="info", and ZERO v-html across components/audit_logs/*.vue', () => {
    const auditDir = path.join(ROOT_DIR, 'resources/js/components/audit_logs');
    const vueFiles = fs.readdirSync(auditDir).filter((f) => f.endsWith('.vue'));
    expect(vueFiles.length).toBeGreaterThanOrEqual(3);

    let hasPurpleAccent = false;
    for (const file of vueFiles) {
      const content = fs.readFileSync(path.join(auditDir, file), 'utf8');
      if (content.includes('#7B1FA2')) hasPurpleAccent = true;
      expect(content, `${file} must NOT use v-html`).not.toMatch(/\bv-html\b/i);
      expect(content, `${file} must NOT use color="info"`).not.toMatch(/color\s*=\s*["']info["']/i);
      expect(content, `${file} must NOT use text-info`).not.toMatch(/\btext-info\b/i);
      expect(content, `${file} must NOT use type="info"`).not.toMatch(/type\s*=\s*["']info["']/i);
    }
    expect(hasPurpleAccent).toBe(true);
  });

  it('renders loading skeleton, empty, empty-filtered, error+retry, restricted 403, and object summary without [object Object]', async () => {
    // 1. AuditSkeleton accessible state
    const skelHtml = await renderComponentSsr(AuditSkeleton, { rowCount: 4 });
    expect(skelHtml).toContain('role="status"');
    expect(skelHtml).toContain('aria-busy="true"');

    // 2. Restricted access 403 state
    const piniaRestricted = createPinia();
    setActivePinia(piniaRestricted);
    const authRestricted = useAuth(piniaRestricted);
    authRestricted.user = { id: 1, is_active: true, role: { id: 1, is_super_admin: true, permissions: [] } };
    const restrictedHtml = await renderComponentSsr(AuditLogCenter, {}, { pinia: piniaRestricted, locale: 'en' });
    expect(restrictedHtml).toContain(enDict.audit_restricted_title);

    // 3. Loading skeleton inside AuditLogCenter
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuth(pinia);
    const main = useMain(pinia);
    const store = useAuditLogs(pinia);
    main.lang = { code: 'en', short: 'en' };
    auth.user = { id: 2, is_active: true, role: { id: 2, is_super_admin: false, permissions: ['users.manage'] } };

    store.sourcesLoaded = true;
    store.sources = [{ key: 'general_audit' }];
    store.activeSource = 'general_audit';
    store.loading = true;
    store.logs = [];
    const loadingHtml = await renderComponentSsr(AuditLogCenter, {}, { pinia, locale: 'en' });
    expect(loadingHtml).toContain('audit-skel-root');

    // 4. Empty state (no filters)
    store.loading = false;
    store.logs = [];
    const emptyHtml = await renderComponentSsr(AuditLogCenter, {}, { pinia, locale: 'en' });
    expect(emptyHtml).toContain(enDict.audit_empty_title);

    // 5. Empty-filtered state with clear filters button
    store.setFilters({ action: 'deleted' });
    const emptyFilteredHtml = await renderComponentSsr(AuditLogCenter, {}, { pinia, locale: 'en' });
    expect(emptyFilteredHtml).toContain(enDict.audit_empty_filtered_title);
    expect(emptyFilteredHtml).toContain(enDict.clear_filters);

    // 6. Error + retry banner
    store.resetFilters();
    store.error = 'audit_error_generic';
    store.errorStatus = 500;
    const errorHtml = await renderComponentSsr(AuditLogCenter, {}, { pinia, locale: 'en' });
    expect(errorHtml).toContain(enDict.audit_error_title);
    expect(errorHtml).toContain(enDict.retry);

    // 7. general_audit object summary renders cleanly without [object Object], on both desktop and mobile
    store.error = null;
    store.errorStatus = null;
    store.logs = [
      {
        id: 42,
        source: 'general_audit',
        actor_name: 'Alice',
        action: 'updated',
        entity_type: 'Charge',
        entity_id: 99,
        summary: { changed_count: 2, changed_keys: ['amount', 'description'] },
        created_at: '2026-12-23T09:15:00Z',
      },
    ];
    store.meta = { current_page: 1, last_page: 1, per_page: 25, total: 1 };

    const listHtml = await renderComponentSsr(AuditLogCenter, {}, { pinia, locale: 'en' });
    expect(listHtml).not.toContain('[object Object]');
    expect(listHtml).toContain('amount, description');
    expect(listHtml).toContain('d-none d-md-block');
    expect(listHtml).toContain('d-md-none');
    expect(listHtml).toContain('audit-mobile-card');

    const mobileHtml = await renderComponentSsr(AuditLogCenter, {}, { pinia, locale: 'fr', xs: true });
    expect(mobileHtml).not.toContain('[object Object]');
    expect(mobileHtml).toContain('audit-mobile-card');
  });

  it('renders AuditDetailDialog with translated [REDACTED] chip, zero edit/delete/export buttons, and strict XSS escaping', async () => {
    const xssScript = '<script>alert(1)</script>';
    const xssImg = '<img src=x onerror=alert(1)>';

    const detailHtml = await renderComponentSsr(
      AuditDetailDialog,
      {
        open: true,
        source: 'general_audit',
        locale: 'fr',
        loading: false,
        error: null,
        log: {
          id: 101,
          source: 'general_audit',
          actor_name: `Hacker ${xssScript}`,
          action: 'updated',
          entity_type: 'Charge',
          entity_id: 55,
          summary: { changed_count: 2, changed_keys: ['password', 'description'] },
          changed_keys: ['password', 'description'],
          old_values: {
            password: REDACTED_SENTINEL,
            description: xssImg,
          },
          new_values: {
            password: REDACTED_SENTINEL,
            description: `Safe ${xssScript}`,
          },
          created_at: '2026-12-23T10:30:00Z',
        },
      },
      { locale: 'fr' }
    );

    // No [object Object]
    expect(detailHtml).not.toContain('[object Object]');

    // Translated redacted chip present
    expect(detailHtml).toContain(frDict.audit_redacted_value);
    expect(detailHtml).toContain('audit-redacted-chip');

    // XSS payloads must be escaped, never injected as raw <script> or <img> elements
    expect(detailHtml).not.toContain('<script>');
    expect(detailHtml).not.toContain('<img ');
    expect(detailHtml).toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
    expect(detailHtml).toContain('&lt;img src=x onerror=alert(1)&gt;');

    // Strictly read-only footer: zero edit/delete/export buttons
    const lowerHtml = detailHtml.toLowerCase();
    expect(lowerHtml).not.toContain('mdi-delete');
    expect(lowerHtml).not.toContain('mdi-pencil');
    expect(lowerHtml).not.toContain('mdi-download');
    expect(lowerHtml).not.toContain('mdi-export');
    expect(detailHtml).toContain(frDict.close);
    expect(detailHtml).toContain(frDict.audit_readonly_badge);
  });

  it('maintains 100% key parity across all 6 locale files for Stage 9C keys', () => {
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
      expect(Object.keys(entry.data).sort(), `Key mismatch in ${entry.file}`).toEqual(baseKeys);
    }

    const requiredAuditKeys = [
      'audit_log_center',
      'audit_readonly_badge',
      'audit_restricted_title',
      'audit_source_general_audit',
      'audit_source_ai_mutations',
      'audit_source_accounting_journal',
      'audit_source_ai_tool_calls',
      'audit_redacted_value',
      'audit_changed_fields_summary',
      'audit_detail_title',
      'audit_empty_title',
      'audit_empty_filtered_title',
      'audit_error_title',
    ];

    for (const entry of dicts) {
      for (const key of requiredAuditKeys) {
        expect(typeof entry.data[key], `Missing ${key} in ${entry.file}`).toBe('string');
        expect(entry.data[key].trim().length, `Empty ${key} in ${entry.file}`).toBeGreaterThan(0);
      }
    }
  });
});

describe('Stage 9A Service Worker Non-Caching Proof for Stage 9C Audit Endpoints', () => {
  it('NEVER caches /api/audit/sources, /api/audit/logs, or /api/audit/logs/general_audit/1 in public/service-worker.js', () => {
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

    const auditUrls = [
      '/api/audit/sources',
      '/API/AUDIT/SOURCES',
      '/api/audit/logs',
      '/api/audit/logs?source=general_audit&page=1&per_page=25',
      '/api/audit/logs/general_audit/1',
    ];

    for (const urlPath of auditUrls) {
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
});
