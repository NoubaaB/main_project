import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createApp, defineComponent, h, KeepAlive, nextTick, reactive } from 'vue';
import { createRouter, createMemoryHistory, NavigationFailureType } from 'vue-router';
import { createPinia, setActivePinia } from 'pinia';
import fs from 'node:fs';
import path from 'node:path';

const {
  localStorageMap,
  popstateListeners,
  keydownListeners,
  historyStateBox,
} = vi.hoisted(() => {
  const lMap = new Map();
  const popListeners = new Set();
  const keyListeners = new Set();
  const hState = { position: 0 };

  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
  }

  globalThis.window.addEventListener = (type, fn) => {
    if (type === 'popstate') popListeners.add(fn);
    if (type === 'keydown') keyListeners.add(fn);
  };
  globalThis.window.removeEventListener = (type, fn) => {
    if (type === 'popstate') popListeners.delete(fn);
    if (type === 'keydown') keyListeners.delete(fn);
  };
  globalThis.window.dispatchEvent = (evt) => {
    if (evt?.type === 'popstate') {
      for (const fn of popListeners) fn(evt);
    }
    if (evt?.type === 'keydown') {
      for (const fn of keyListeners) fn(evt);
    }
    return true;
  };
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

  Object.defineProperty(globalThis.window, 'history', {
    value: {
      get state() {
        return hState;
      },
    },
    configurable: true,
    writable: true,
  });

  globalThis.localStorage = {
    getItem: (k) => (lMap.has(k) ? lMap.get(k) : null),
    setItem: (k, v) => lMap.set(k, String(v)),
    removeItem: (k) => lMap.delete(k),
    clear: () => lMap.clear(),
  };

  if (typeof globalThis.sessionStorage === 'undefined') {
    const sMap = new Map();
    globalThis.sessionStorage = {
      getItem: (k) => (sMap.has(k) ? sMap.get(k) : null),
      setItem: (k, v) => sMap.set(k, String(v)),
      removeItem: (k) => sMap.delete(k),
      clear: () => sMap.clear(),
    };
  }

  if (typeof globalThis.navigator === 'undefined') {
    Object.defineProperty(globalThis, 'navigator', {
      value: { onLine: true, userAgent: 'vitest' },
      writable: true,
      configurable: true,
    });
  }

  return {
    localStorageMap: lMap,
    popstateListeners: popListeners,
    keydownListeners: keyListeners,
    historyStateBox: hState,
  };
});

vi.mock('@/plugins/i18n', async () => {
  const nodeFs = await import('node:fs');
  const nodePath = await import('node:path');
  const dict = JSON.parse(
    nodeFs.readFileSync(nodePath.join(process.cwd(), 'locals/en.json'), 'utf8')
  );
  return {
    default: {
      global: {
        locale: { value: 'en' },
        te: (key) => Object.prototype.hasOwnProperty.call(dict, key),
        t: (key) => (Object.prototype.hasOwnProperty.call(dict, key) ? dict[key] : key),
      },
    },
  };
});

vi.mock('@/echo.js', () => ({
  initSocket: vi.fn(),
  disconnectSocket: vi.fn(),
}));

vi.mock('vue/server-renderer', async () => {
  const mod = await import('@vue/server-renderer');
  return mod;
});

vi.mock('annyang', () => ({
  default: { setLanguage: vi.fn() },
}));

const enDict = JSON.parse(
  fs.readFileSync(path.join(process.cwd(), 'locals/en.json'), 'utf8')
);

import NavigationDrawer from '@/components/schema/NavigationDrawer.vue';
import SystemBar from '@/components/schema/SystemBar.vue';

import { useNavigationHistory } from '@/stores/NavigationHistory';
import { getRouteMetadata, TAB_METADATA, MODULE_DEFINITIONS } from '@/utils/routeMetadata';
import {
  matchesRouteName,
  areQueriesEqual,
  buildSegmentedTabQuery,
  createSegmentedTabMixin,
  useSegmentedTabRoute,
} from '@/composables/useSegmentedTabRoute';

const DummyComp = defineComponent({
  name: 'DummyRouteView',
  render() {
    return h('div');
  },
});

function createTestRouter(extraRoutes = []) {
  const routes = [
    { path: '/', name: 'index', component: DummyComp },
    { path: '/charges/list_charge', name: 'list_charge', component: DummyComp },
    { path: '/charges/add_charge', name: 'add_charge', component: DummyComp },
    { path: '/production/list', name: 'production_list', component: DummyComp },
    { path: '/shippings/list_shipping', name: 'list_shipping', component: DummyComp },
    { path: '/inventory/list', name: 'list_inventory', component: DummyComp },
    { path: '/inventory/add', name: 'add_inventory', component: DummyComp },
    { path: '/warehouse-transfers/list', name: 'list_warehouse_transfer', component: DummyComp },
    { path: '/order-transfers', name: 'order_transfers_page', component: DummyComp },
    { path: '/warehouses/company', name: 'warehouses_company', component: DummyComp },
    { path: '/warehouses/clients', name: 'warehouses_client', component: DummyComp },
    { path: '/warehouses/packaging', name: 'warehouses_packaging', component: DummyComp },
    { path: '/supplier_invoice/list_supplier_invoice', name: 'list_supplier_invoice', component: DummyComp },
    { path: '/supplier_invoice/payment_orders', name: 'supplier_payment_orders', component: DummyComp },
    { path: '/client_invoice/list_client_invoice', name: 'list_client_invoice', component: DummyComp },
    { path: '/accounting/fec', name: 'accounting_fec', component: DummyComp },
    { path: '/spare-parts', name: 'spare_parts_management', component: DummyComp },
    { path: '/admin/users', name: 'admin_users', component: DummyComp },
    { path: '/audit-logs', name: 'audit_logs', component: DummyComp },
    { path: '/auth/login', name: 'login', component: DummyComp },
    ...extraRoutes,
  ];
  return createRouter({
    history: createMemoryHistory(),
    routes,
  });
}

describe('NavigationHistory Store — Segmented Pill Stack, pendingTargetIndex, popstate & fullPath Deduplication', () => {
  let activeStore = null;

  beforeEach(() => {
    setActivePinia(createPinia());
    localStorageMap.clear();
    popstateListeners.clear();
    keydownListeners.clear();
    historyStateBox.position = 0;
    activeStore = null;
  });

  afterEach(() => {
    if (activeStore) {
      activeStore.teardown();
      activeStore = null;
    }
    vi.restoreAllMocks();
  });

  it('returns to /charges/list_charge?tab=add ("Add Charge") on SystemBar goBack() after visiting another page', async () => {
    const router = createTestRouter();
    await router.push({ name: 'list_charge' });
    await router.isReady();

    const store = useNavigationHistory();
    activeStore = store;
    store.init(router);

    expect(store.currentPage.fullPath).toBe('/charges/list_charge');
    expect(store.currentPage.title).toBe(enDict.list_charge);

    // Click Add Charge segmented pill -> pushes ?tab=add
    await router.push({ name: 'list_charge', query: { tab: 'add' } });
    expect(store.currentPage.fullPath).toBe('/charges/list_charge?tab=add');
    expect(store.currentPage.title).toBe(enDict.add_charge);
    expect(store.previousPage.fullPath).toBe('/charges/list_charge');

    // Navigate to another page (Production List)
    await router.push({ name: 'production_list' });
    expect(store.currentPage.fullPath).toBe('/production/list');
    expect(store.previousPage.fullPath).toBe('/charges/list_charge?tab=add');
    expect(store.previousPage.title).toBe(enDict.add_charge);

    // SystemBar Go Back -> MUST return to /charges/list_charge?tab=add ("Add Charge"), NOT /charges/list_charge!
    await store.goBack(router);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge?tab=add');
    expect(store.currentIndex).toBe(1);
    expect(store.currentPage.fullPath).toBe('/charges/list_charge?tab=add');
    expect(store.currentPage.title).toBe(enDict.add_charge);
    expect(store.canGoBack).toBe(true);
    expect(store.canGoForward).toBe(true);
    expect(store.nextPage.fullPath).toBe('/production/list');
    expect(store.previousPage.fullPath).toBe('/charges/list_charge');
  });

  it('fixes the findIndex bug on repeated visits: List -> Add -> List -> Production -> goBack() -> goBack()', async () => {
    const router = createTestRouter();
    await router.push({ name: 'list_charge' });
    await router.isReady();

    const store = useNavigationHistory();
    activeStore = store;
    store.init(router);

    // [0] /charges/list_charge
    // [1] /charges/list_charge?tab=add
    await router.push({ name: 'list_charge', query: { tab: 'add' } });
    // [2] /charges/list_charge
    await router.push({ name: 'list_charge' });
    // [3] /production/list
    await router.push({ name: 'production_list' });

    expect(store.stack.map((s) => s.fullPath)).toEqual([
      '/charges/list_charge',
      '/charges/list_charge?tab=add',
      '/charges/list_charge',
      '/production/list',
    ]);
    expect(store.currentIndex).toBe(3);

    // 1st goBack(): 3 -> 2 (/charges/list_charge) — MUST NOT jump to index 0!
    await store.goBack(router);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge');
    expect(store.currentIndex).toBe(2);
    expect(store.canGoBack).toBe(true);
    expect(store.previousPage.fullPath).toBe('/charges/list_charge?tab=add');
    expect(store.previousPage.title).toBe(enDict.add_charge);

    // 2nd goBack(): 2 -> 1 (/charges/list_charge?tab=add)
    await store.goBack(router);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge?tab=add');
    expect(store.currentIndex).toBe(1);
    expect(store.currentPage.title).toBe(enDict.add_charge);
    expect(store.canGoBack).toBe(true);

    // 3rd goBack(): 1 -> 0 (/charges/list_charge)
    await store.goBack(router);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge');
    expect(store.currentIndex).toBe(0);
    expect(store.canGoBack).toBe(false);
    expect(store.forwardStack.map((s) => s.fullPath)).toEqual([
      '/charges/list_charge?tab=add',
      '/charges/list_charge',
      '/production/list',
    ]);
  });

  it('preserves forwardStack on goBack() -> goForward() -> jumpTo(), and never gets pendingTargetIndex stuck on NavigationFailure or rejection', async () => {
    let blockNextAdmin = false;
    const router = createTestRouter([
      {
        path: '/guarded',
        name: 'guarded_page',
        component: DummyComp,
        beforeEnter: () => {
          if (blockNextAdmin) return false;
          return true;
        },
      },
    ]);

    await router.push({ name: 'list_charge' });
    await router.isReady();

    const store = useNavigationHistory();
    activeStore = store;
    store.init(router);

    await router.push({ name: 'guarded_page' });
    await router.push({ name: 'production_list' });
    expect(store.currentIndex).toBe(2);

    // 1. Aborted NavigationFailure during goBack() -> pendingTargetIndex MUST reset cleanly, currentIndex stays 2
    blockNextAdmin = true;
    const failure = await store.goBack(router);
    expect(failure).toBeTruthy();
    expect(failure.type & NavigationFailureType.aborted).toBeTruthy();
    expect(store.pendingTargetIndex).toBeNull();
    expect(store.currentIndex).toBe(2);
    expect(router.currentRoute.value.fullPath).toBe('/production/list');

    // Subsequent real navigation is NOT eaten!
    await router.push({ name: 'list_shipping', query: { tab: 'add' } });
    expect(store.currentIndex).toBe(3);
    expect(store.currentPage.fullPath).toBe('/shippings/list_shipping?tab=add');

    // 2. Normal goBack() -> goForward() preserves forwardStack cleanly
    blockNextAdmin = false;
    await store.goBack(router);
    expect(store.currentIndex).toBe(2);
    expect(store.forwardStack).toHaveLength(1);
    expect(store.forwardStack[0].fullPath).toBe('/shippings/list_shipping?tab=add');

    await store.goForward(router);
    expect(store.currentIndex).toBe(3);
    expect(router.currentRoute.value.fullPath).toBe('/shippings/list_shipping?tab=add');

    // 3. jumpTo(0) lands cleanly on index 0 and keeps forward stack of length 3
    await store.jumpTo(0, router);
    expect(store.currentIndex).toBe(0);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge');
    expect(store.forwardStack).toHaveLength(3);

    // 4. Rejected router.push clears pendingTargetIndex cleanly
    const rejectingRouter = {
      currentRoute: router.currentRoute,
      push: vi.fn(() => Promise.reject(new Error('network chunk failed'))),
    };
    await store.goForward(rejectingRouter);
    expect(store.pendingTargetIndex).toBeNull();
    expect(store.currentIndex).toBe(0);
  });

  it('falls through cleanly when a route guard redirects during goBack()', async () => {
    let redirectAdmin = false;
    const router = createTestRouter([
      {
        path: '/protected-section',
        name: 'protected_section',
        component: DummyComp,
        beforeEnter: () => (redirectAdmin ? { name: 'index' } : true),
      },
    ]);

    await router.push({ name: 'list_charge' });
    await router.isReady();

    const store = useNavigationHistory();
    activeStore = store;
    store.init(router);

    await router.push({ name: 'protected_section' });
    await router.push({ name: 'production_list' });
    expect(store.currentIndex).toBe(2);

    // Going back to protected_section now redirects to '/'
    redirectAdmin = true;
    await store.goBack(router);
    expect(router.currentRoute.value.fullPath).toBe('/');
    expect(store.pendingTargetIndex).toBeNull();
    expect(store.currentPage.fullPath).toBe('/');
  });

  it('syncs native Browser Back / Forward (popstate) without destroying forwardStack', async () => {
    const router = createTestRouter();
    await router.push({ name: 'list_charge' });
    await router.isReady();

    const store = useNavigationHistory();
    activeStore = store;
    historyStateBox.position = 0;
    store.init(router);

    // Simulate browser position increments on normal pushes
    historyStateBox.position = 1;
    await router.push({ name: 'list_charge', query: { tab: 'add' } });

    historyStateBox.position = 2;
    await router.push({ name: 'list_charge' });

    historyStateBox.position = 3;
    await router.push({ name: 'production_list' });

    expect(store.currentIndex).toBe(3);

    // Native Browser Back: position 3 -> 2 (/charges/list_charge)
    historyStateBox.position = 2;
    window.dispatchEvent({ type: 'popstate' });
    await router.push({ name: 'list_charge' });

    expect(store.currentIndex).toBe(2);
    expect(store.forwardStack.map((s) => s.fullPath)).toEqual(['/production/list']);

    // Native Browser Back again: position 2 -> 1 (/charges/list_charge?tab=add)
    historyStateBox.position = 1;
    window.dispatchEvent({ type: 'popstate' });
    await router.push({ name: 'list_charge', query: { tab: 'add' } });

    expect(store.currentIndex).toBe(1);
    expect(store.currentPage.title).toBe(enDict.add_charge);
    expect(store.forwardStack.map((s) => s.fullPath)).toEqual([
      '/charges/list_charge',
      '/production/list',
    ]);

    // Native Browser Forward: position 1 -> 2 (/charges/list_charge)
    historyStateBox.position = 2;
    window.dispatchEvent({ type: 'popstate' });
    await router.push({ name: 'list_charge' });

    expect(store.currentIndex).toBe(2);
    expect(store.forwardStack.map((s) => s.fullPath)).toEqual(['/production/list']);

    // Native Browser Forward: position 2 -> 3 (/production/list)
    historyStateBox.position = 3;
    window.dispatchEvent({ type: 'popstate' });
    await router.push({ name: 'production_list' });
    expect(store.currentIndex).toBe(3);

    // Multi-step Browser Back (delta -2): position 3 (/production/list) -> 1 (/charges/list_charge?tab=add)
    historyStateBox.position = 1;
    window.dispatchEvent({ type: 'popstate' });
    await router.push({ name: 'list_charge', query: { tab: 'add' } });

    expect(store.currentIndex).toBe(1);
    expect(store.currentPage.title).toBe(enDict.add_charge);
    expect(store.forwardStack.map((s) => s.fullPath)).toEqual([
      '/charges/list_charge',
      '/production/list',
    ]);

    // Keyboard shortcuts: Alt+ArrowLeft (Back), Alt+ArrowRight (Forward), Ctrl+H (Toggle Menu)
    const preventBack = vi.fn();
    window.dispatchEvent({ type: 'keydown', altKey: true, key: 'ArrowLeft', preventDefault: preventBack });
    await new Promise((r) => setTimeout(r, 10));
    expect(preventBack).toHaveBeenCalledTimes(1);
    expect(store.currentIndex).toBe(0);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge');

    const preventFwd = vi.fn();
    window.dispatchEvent({ type: 'keydown', altKey: true, key: 'ArrowRight', preventDefault: preventFwd });
    await new Promise((r) => setTimeout(r, 10));
    expect(preventFwd).toHaveBeenCalledTimes(1);
    expect(store.currentIndex).toBe(1);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge?tab=add');

    const preventHist = vi.fn();
    expect(store.historyMenuOpen).toBe(false);
    window.dispatchEvent({ type: 'keydown', ctrlKey: true, shiftKey: false, key: 'h', preventDefault: preventHist });
    expect(preventHist).toHaveBeenCalledTimes(1);
    expect(store.historyMenuOpen).toBe(true);
  });

  it('deduplicates recentPages, pinnedPages, togglePin, and isPinned strictly by fullPath and migrates legacy localStorage', async () => {
    // Seed legacy localStorage entries missing fullPath
    localStorage.setItem(
      'jupiter_nav_recents',
      JSON.stringify([
        { name: 'production_list', path: '/production/list', title: 'Production List' },
        { name: 'broken_empty_entry' },
      ])
    );
    localStorage.setItem(
      'jupiter_nav_pinned',
      JSON.stringify([
        { name: 'list_shipping', path: '/shippings/list_shipping', title: 'Shippings List' },
      ])
    );

    const router = createTestRouter();
    await router.push({ name: 'list_charge' });
    await router.isReady();

    const store = useNavigationHistory();
    activeStore = store;
    // Migrated legacy entries must have fullPath populated
    expect(store.recentPages[0].fullPath).toBe('/production/list');
    expect(store.pinnedPages[0].fullPath).toBe('/shippings/list_shipping');

    store.init(router);
    await router.push({ name: 'list_charge', query: { tab: 'add' } });
    await router.push({ name: 'list_charge', query: { tab: 'reminders' } });

    const chargeRecents = store.recentPages.filter((p) => p.name === 'list_charge');
    expect(chargeRecents.map((p) => p.fullPath)).toEqual([
      '/charges/list_charge?tab=reminders',
      '/charges/list_charge?tab=add',
      '/charges/list_charge',
    ]);
    expect(chargeRecents.map((p) => p.title)).toEqual([
      enDict.my_reminders,
      enDict.add_charge,
      enDict.list_charge,
    ]);

    // Pinning ?tab=add must NOT mark base list_charge or ?tab=reminders as pinned
    const addEntry = chargeRecents.find((p) => p.fullPath === '/charges/list_charge?tab=add');
    const listEntry = chargeRecents.find((p) => p.fullPath === '/charges/list_charge');
    store.togglePin(addEntry);

    expect(store.isPinned('/charges/list_charge?tab=add')).toBe(true);
    expect(store.isPinned('/charges/list_charge')).toBe(false);
    expect(store.isPinned('/charges/list_charge?tab=reminders')).toBe(false);

    // Pinning base list_charge keeps BOTH pinned independently
    store.togglePin(listEntry);
    expect(store.isPinned('/charges/list_charge?tab=add')).toBe(true);
    expect(store.isPinned('/charges/list_charge')).toBe(true);

    // Unpinning ?tab=add leaves base list_charge pinned
    store.togglePin(addEntry);
    expect(store.isPinned('/charges/list_charge?tab=add')).toBe(false);
    expect(store.isPinned('/charges/list_charge')).toBe(true);
  });
});

describe('routeMetadata.js — Tab-Aware Titles/Icons, Complete MODULE_DEFINITIONS & Sibling Fix', () => {
  it('resolves tab-aware titles & icons across all 25 Group A segmented-pill sections while preserving parent section & color', () => {
    const cases = [
      { name: 'list_charge', tab: 'add', expectedTitle: enDict.add_charge, color: '#42A5F5' },
      { name: 'list_charge', tab: 'reminders', expectedTitle: enDict.my_reminders, color: '#42A5F5' },
      { name: 'production_list', tab: 'add', expectedTitle: enDict.add_production, color: '#00897B' },
      { name: 'list_shipping', tab: 'add', expectedTitle: enDict.add_shipping, color: '#4643a0' },
      { name: 'list_inventory', tab: 'init_stock', expectedIcon: 'mdi-restore-alert', color: '#6D4C41' },
      { name: 'list_warehouse_transfer', tab: 'add', expectedTitle: enDict.add_warehouse_transfer, color: '#F9A825' },
      { name: 'order_transfers_page', tab: 'add', expectedTitle: enDict.add_order_transfer, color: '#00838F' },
      { name: 'warehouses_company', tab: 'lots', expectedIcon: 'mdi-barcode-scan', color: '#a21ee5' },
      { name: 'warehouses_client', tab: 'statistics', expectedIcon: 'mdi-chart-timeline-variant-shimmer', color: '#9742f5' },
      { name: 'warehouses_packaging', tab: 'lots', expectedIcon: 'mdi-barcode-scan', color: '#7C3AED' },
      { name: 'list_supplier_invoice', tab: 'payment_orders', expectedIcon: 'mdi-bank-transfer-out', color: '#E65100' },
      { name: 'list_supplier_invoice', tab: 'rapport_a_nouveau', expectedIcon: 'mdi-book-open-page-variant-outline', color: '#E65100' },
      { name: 'list_client_invoice', tab: 'rapport_a_nouveau', expectedIcon: 'mdi-book-open-page-variant-outline', color: '#00838F' },
      { name: 'supplier_settlement', tab: 'analytics', expectedTitle: enDict.analytics, color: '#E65100' },
      { name: 'client_settlement', tab: 'analytics', expectedTitle: enDict.analytics, color: '#00838F' },
      { name: 'accounting_fec', tab: 'entries', expectedTitle: enDict.fec_tab_entries, color: '#7B1FA2' },
      { name: 'accounting_fec', tab: 'accounts', expectedTitle: enDict.fec_tab_accounts, color: '#7B1FA2' },
      { name: 'accounting_fec', tab: 'backfill', expectedTitle: enDict.fec_tab_backfill, color: '#7B1FA2' },
      { name: 'spare_parts_management', tab: 'movements', expectedTitle: enDict.spare_parts_movements_journal, color: '#2563EB' },
      { name: 'spare_parts_management', tab: 'categories', expectedTitle: enDict.spare_parts_categories_locations, color: '#2563EB' },
      { name: 'admin_users', tab: 'roles', expectedTitle: enDict.roles, color: '#5C6BC0' },
      { name: 'admin_users', tab: 'mail', expectedIcon: 'mdi-email-lock-outline', color: '#5C6BC0' },
      { name: 'audit_logs', tab: 'ai_mutations', expectedIcon: 'mdi-robot-outline', color: '#7B1FA2' },
      { name: 'audit_logs', tab: 'accounting_journal', expectedIcon: 'mdi-book-open-page-variant-outline', color: '#7B1FA2' },
      { name: 'audit_logs', tab: 'ai_tool_calls', expectedIcon: 'mdi-console-line', color: '#7B1FA2' },
      { name: 'fortnight_management', tab: 'calendar', expectedTitle: enDict.calendar_and_entry, color: '#1565C0' },
      { name: 'fortnight_management', tab: 'breakdown', expectedTitle: enDict.activity_breakdown, color: '#1565C0' },
      { name: 'workforce_absence_movement', tab: 'absent', expectedTitle: enDict.absent, color: '#1565C0' },
      { name: 'workforce_absence_movement', tab: 'active', expectedTitle: enDict.active, color: '#1565C0' },
      { name: 'workforce_absence_movement', tab: 'left_company', expectedTitle: enDict.left_company, color: '#1565C0' },
      { name: 'charge_management', tab: 'details', expectedTitle: enDict.detail_charge_categories, color: '#5C6BC0' },
      { name: 'production_management', tab: 'details', expectedTitle: enDict.detail_production_categories, color: '#5C6BC0' },
      { name: 'shipping_management', tab: 'details', expectedTitle: enDict.detail_shipping_categories, color: '#5C6BC0' },
      { name: 'fish_management', tab: 'types', expectedTitle: enDict.fish_types, color: '#5C6BC0' },
      { name: 'fish_management', tab: 'process_types', expectedTitle: enDict.process_types, color: '#5C6BC0' },
      { name: 'warehouse_management', tab: 'categories', expectedTitle: enDict.categories, color: '#5C6BC0' },
      { name: 'warehouse_management', tab: 'sejour', expectedTitle: enDict.sejour_rates, color: '#5C6BC0' },
      { name: 'fortnight_settings', tab: 'absence', expectedTitle: enDict.absence_settings, color: '#5C6BC0' },
      { name: 'fortnight_settings', tab: 'info', expectedTitle: enDict.how_it_works, color: '#5C6BC0' },
      { name: 'static_charge_management', tab: 'info', expectedTitle: enDict.how_it_works, color: '#5C6BC0' },
      { name: 'chart_management', tab: 'studio', expectedTitle: enDict.chart_studio, color: '#5C6BC0' },
      { name: 'chart_management', tab: 'templates', expectedTitle: enDict.quick_templates, color: '#5C6BC0' },
    ];

    for (const tc of cases) {
      expect(TAB_METADATA[tc.name]?.[tc.tab], `Missing TAB_METADATA[${tc.name}][${tc.tab}]`).toBeTruthy();
      const meta = getRouteMetadata({ name: tc.name, query: { tab: tc.tab } });
      expect(meta.color).toBe(tc.color);
      expect(meta.moduleKey).toBeTruthy();
      expect(meta.tab).toBe(tc.tab);
      if (tc.expectedTitle) expect(meta.title).toBe(tc.expectedTitle);
      if (tc.expectedIcon) expect(meta.icon).toBe(tc.expectedIcon);
    }
  });

  it('maps newly added MODULE_DEFINITIONS routes and replaces dead add_warehouse_transfer sibling with query tab=add', () => {
    const mappedRoutes = [
      'warehouses_company',
      'warehouses_client',
      'warehouses_packaging',
      'warehouses_wap_analytics',
      'kpi_dashboard',
      'view_charge',
      'view_production',
      'view_shipping',
      'edit_production',
      'view_client_invoice',
    ];
    for (const rName of mappedRoutes) {
      const meta = getRouteMetadata(rName);
      expect(meta.moduleKey, `${rName} must map to a real module`).not.toBeNull();
      expect(meta.section, `${rName} must not fall back to Jupiter`).not.toBe('Jupiter');
    }

    // Dead add_warehouse_transfer route name must NOT appear anywhere in MODULE_DEFINITIONS
    const allRouteNames = MODULE_DEFINITIONS.flatMap((m) => m.routes.map((r) => r.name));
    expect(allRouteNames).not.toContain('add_warehouse_transfer');

    // On list_warehouse_transfer (base), sibling should point to { name: 'list_warehouse_transfer', query: { tab: 'add' } }
    const baseWtMeta = getRouteMetadata({ name: 'list_warehouse_transfer', query: {} });
    expect(baseWtMeta.siblings).toEqual([
      expect.objectContaining({
        name: 'list_warehouse_transfer',
        query: { tab: 'add' },
      }),
    ]);

    // On list_warehouse_transfer?tab=add, sibling should point back to base list_warehouse_transfer (no tab)
    const addWtMeta = getRouteMetadata({ name: 'list_warehouse_transfer', query: { tab: 'add' } });
    expect(addWtMeta.siblings).toEqual([
      expect.objectContaining({
        name: 'list_warehouse_transfer',
      }),
    ]);
    expect(addWtMeta.siblings[0].query).toBeUndefined();
  });
});

describe('useSegmentedTabRoute.js — Mixin, Composable & Keep-Alive Isolation', () => {
  it('validates matchesRouteName, areQueriesEqual, and buildSegmentedTabQuery helpers', () => {
    expect(matchesRouteName('list_charge', 'list_charge')).toBe(true);
    expect(matchesRouteName('list_charge', ['list_charge', 'add_charge'])).toBe(true);
    expect(matchesRouteName('production_list', ['list_charge', 'add_charge'])).toBe(false);
    expect(matchesRouteName(null, 'list_charge')).toBe(false);
    expect(matchesRouteName('list_charge', null)).toBe(false);

    expect(areQueriesEqual({ year: '2026', tab: 'entries' }, { tab: 'entries', year: '2026' })).toBe(true);
    expect(areQueriesEqual({ year: '2026' }, { year: '2026', tab: undefined })).toBe(true);
    expect(areQueriesEqual({ year: '2026', tab: 'entries' }, { year: '2026' })).toBe(false);

    expect(buildSegmentedTabQuery({ year: '2026' }, 'tab', 'entries')).toEqual({
      year: '2026',
      tab: 'entries',
    });
    expect(buildSegmentedTabQuery({ year: '2026', tab: 'entries' }, 'tab', null)).toEqual({
      year: '2026',
    });
  });

  it('prevents deactivated <keep-alive> ListCharge mixin from clobbering foreign route queries and re-syncs stale activeTab on activated()', async () => {
    const router = createTestRouter();
    await router.push({ name: 'list_charge' });
    await router.isReady();

    const pushSpy = vi.spyOn(router, 'push');
    const replaceSpy = vi.spyOn(router, 'replace');
    const syncedEvents = [];

    const mixin = createSegmentedTabMixin({
      routeNames: 'list_charge',
      prop: 'activeTab',
      param: 'tab',
      defaultTab: 0,
      toQuery: (v) => (v === 1 ? 'add' : v === 2 ? 'reminders' : null),
      fromQuery: (q) => (q === 'add' ? 1 : q === 'reminders' ? 2 : 0),
      isAllowed: (v, vm) => (v === 1 ? vm.canCreate : true),
      onTabSynced: (val, vm, meta) => syncedEvents.push({ val, ...meta }),
    });

    // Build a realistic Options API vm bound to live reactive router.currentRoute
    const vm = reactive({
      canCreate: true,
      activeTab: 0,
      $options: {},
      get $route() {
        return router.currentRoute.value;
      },
      $router: router,
      $nextTick: (cb) => nextTick(cb),
    });
    Object.entries(mixin.methods).forEach(([k, fn]) => {
      vm[k] = fn.bind(vm);
    });

    // Mount ListCharge
    mixin.created.call(vm);
    mixin.mounted.call(vm);
    expect(vm._segTabActive).toBe(true);
    expect(vm.activeTab).toBe(0);

    // User clicks "Add Charge" pill -> pushes ?tab=add via router.push (NEVER replace!)
    await vm.pushSegmentedTab(1);
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge?tab=add');
    expect(vm.activeTab).toBe(1);
    expect(replaceSpy).not.toHaveBeenCalled();

    // User leaves ListCharge -> <keep-alive> deactivates it
    mixin.deactivated.call(vm);
    expect(vm._segTabActive).toBe(false);

    pushSpy.mockClear();
    replaceSpy.mockClear();

    // Navigate to foreign routes WITH query params (this is what previously caused catastrophic query wipe!)
    await router.push({ name: 'list_supplier_invoice', query: { tab: 'payment_orders', createPaymentOrderFor: '42' } });
    // Simulate Vue 3 firing deactivated component's '$route.fullPath' watcher
    mixin.watch['$route.fullPath'].call(vm);
    // Even simulate activeTab watcher firing while deactivated
    mixin.watch.activeTab.call(vm, 0, 1);
    await nextTick();

    // Foreign route query MUST remain 100% intact and ListCharge must NOT have called push or replace!
    expect(router.currentRoute.value.fullPath).toBe('/supplier_invoice/list_supplier_invoice?tab=payment_orders&createPaymentOrderFor=42');
    expect(pushSpy).toHaveBeenCalledTimes(1); // Only our explicit router.push above
    expect(replaceSpy).not.toHaveBeenCalled();
    expect(vm.activeTab).toBe(1);

    // Now test returning from /production/list?tab=add -> /charges/list_charge?tab=add with stale activeTab=0
    await router.push({ name: 'production_list', query: { tab: 'add' } });
    mixin.watch['$route.fullPath'].call(vm);
    vm.activeTab = 0; // simulate stale local tab state

    pushSpy.mockClear();
    await router.push({ name: 'list_charge', query: { tab: 'add' } });
    // <keep-alive> re-activates ListCharge
    mixin.activated.call(vm);
    await nextTick();

    // activeTab MUST re-sync to 1 WITHOUT pushing a duplicate route!
    expect(vm._segTabActive).toBe(true);
    expect(vm.activeTab).toBe(1);
    expect(pushSpy).toHaveBeenCalledTimes(1); // Only the navigation back itself, zero duplicate push
    expect(replaceSpy).not.toHaveBeenCalled();

    // Permission check: unauthorized user deep-linking to ?tab=add falls back to defaultTab=0
    vm.canCreate = false;
    vm.syncSegmentedTabFromRoute('route');
    await nextTick();
    expect(vm.activeTab).toBe(0);
  });

  it('preserves unrelated query params (year, supplier_id, invoice_id, edit) and skips redundant pushes', async () => {
    const router = createTestRouter();
    await router.push({ name: 'accounting_fec', query: { year: '2025' } });
    await router.isReady();

    const pushSpy = vi.spyOn(router, 'push');

    const ctrl = useSegmentedTabRoute({
      routeNames: 'accounting_fec',
      param: 'tab',
      defaultTab: 'export',
      toQuery: (v) => (v === 'export' ? null : v),
      fromQuery: (q) => (['entries', 'accounts', 'backfill'].includes(q) ? q : 'export'),
      route: router.currentRoute.value,
      router,
    });

    // Wait: router.currentRoute.value is replaced on navigation; pass reactive proxy to currentRoute
    const reactiveRoute = reactive({
      get name() { return router.currentRoute.value.name; },
      get path() { return router.currentRoute.value.path; },
      get fullPath() { return router.currentRoute.value.fullPath; },
      get query() { return router.currentRoute.value.query; },
      get params() { return router.currentRoute.value.params; },
    });

    const fec = useSegmentedTabRoute({
      routeNames: 'accounting_fec',
      param: 'tab',
      defaultTab: 'export',
      toQuery: (v) => (v === 'export' ? null : v),
      fromQuery: (q) => (['entries', 'accounts', 'backfill'].includes(q) ? q : 'export'),
      route: reactiveRoute,
      router,
    });
    fec._lifecycle.mount();
    expect(fec.activeTab.value).toBe('export');

    pushSpy.mockClear();
    // Clicking 'entries' pushes tab=entries while preserving year=2025
    await fec.setSegmentedTab('entries');
    expect(router.currentRoute.value.query).toEqual({ year: '2025', tab: 'entries' });
    expect(pushSpy).toHaveBeenCalledTimes(1);

    // Clicking 'entries' again is a no-op (skips identical query push)
    await fec.setSegmentedTab('entries');
    expect(pushSpy).toHaveBeenCalledTimes(1);

    // Switching back to default 'export' removes ONLY tab while preserving year=2025
    await fec.setSegmentedTab('export');
    expect(router.currentRoute.value.query).toEqual({ year: '2025' });
    expect(pushSpy).toHaveBeenCalledTimes(2);

    // Deactivated composable ignores foreign route changes
    fec._lifecycle.deactivate();
    pushSpy.mockClear();
    await router.push({ name: 'list_charge', query: { tab: 'reminders' } });
    await nextTick();
    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge?tab=reminders');
    expect(pushSpy).toHaveBeenCalledTimes(1);
    expect(fec.activeTab.value).toBe('export');
    void ctrl;
  });

  it('supports custom getTab/setTab (warehouses scopeCache pattern) across multiple routeNames', async () => {
    const router = createTestRouter();
    await router.push({ name: 'warehouses_company' });
    await router.isReady();

    const scopeCache = reactive({
      company: { mode: 'dashboard' },
      client: { mode: 'dashboard' },
      packaging: { mode: 'dashboard' },
    });

    const reactiveRoute = reactive({
      get name() { return router.currentRoute.value.name; },
      get path() { return router.currentRoute.value.path; },
      get fullPath() { return router.currentRoute.value.fullPath; },
      get query() { return router.currentRoute.value.query; },
      get params() { return router.currentRoute.value.params; },
    });

    const getScope = () => {
      if (reactiveRoute.name === 'warehouses_client') return 'client';
      if (reactiveRoute.name === 'warehouses_packaging') return 'packaging';
      return 'company';
    };

    const navHistory = useNavigationHistory();
    navHistory.init(router);

    const wh = useSegmentedTabRoute({
      routeNames: ['warehouses_company', 'warehouses_client', 'warehouses_packaging'],
      defaultTab: 'dashboard',
      toQuery: (v) => (v === 'dashboard' ? null : v),
      fromQuery: (q) => (['lots', 'statistics'].includes(q) ? q : 'dashboard'),
      getTab: () => scopeCache[getScope()].mode,
      setTab: (val) => { scopeCache[getScope()].mode = val; },
      route: reactiveRoute,
      router,
    });
    wh._lifecycle.mount();

    // Switch Company warehouse to 'lots' -> pushes /warehouses/company?tab=lots
    await wh.setSegmentedTab('lots');
    expect(scopeCache.company.mode).toBe('lots');
    expect(router.currentRoute.value.fullPath).toBe('/warehouses/company?tab=lots');
    expect(navHistory.currentPage.icon).toBe('mdi-barcode-scan');

    // Navigate to Client warehouse -> client scope is 'dashboard' while company keeps 'lots'
    await router.push({ name: 'warehouses_client' });
    await nextTick();
    expect(scopeCache.client.mode).toBe('dashboard');
    expect(scopeCache.company.mode).toBe('lots');

    // SystemBar Go Back -> returns to /warehouses/company?tab=lots with mode='lots'
    await navHistory.goBack(router);
    await nextTick();
    expect(router.currentRoute.value.fullPath).toBe('/warehouses/company?tab=lots');
    expect(scopeCache.company.mode).toBe('lots');

    navHistory.teardown();
  });

  it('integrates real Vue Router + NavigationHistory + createSegmentedTabMixin end-to-end', async () => {
    const router = createTestRouter();
    await router.push({ name: 'list_charge' });
    await router.isReady();

    const navHistory = useNavigationHistory();
    navHistory.init(router);

    const mixin = createSegmentedTabMixin({
      routeNames: 'list_charge',
      prop: 'activeTab',
      defaultTab: 0,
      toQuery: (v) => (v === 1 ? 'add' : v === 2 ? 'reminders' : null),
      fromQuery: (q) => (q === 'add' ? 1 : q === 'reminders' ? 2 : 0),
    });

    const vm = reactive({
      activeTab: 0,
      $options: {},
      get $route() { return router.currentRoute.value; },
      $router: router,
      $nextTick: (cb) => nextTick(cb),
    });
    Object.entries(mixin.methods).forEach(([k, fn]) => {
      vm[k] = fn.bind(vm);
    });

    mixin.created.call(vm);
    mixin.mounted.call(vm);

    // 1. Charge List -> Add Charge pill
    await vm.pushSegmentedTab(1);
    expect(navHistory.currentPage.fullPath).toBe('/charges/list_charge?tab=add');
    expect(navHistory.currentPage.title).toBe(enDict.add_charge);

    // 2. Navigate away to Production List (deactivates ListCharge)
    mixin.deactivated.call(vm);
    await router.push({ name: 'production_list' });
    expect(navHistory.currentPage.fullPath).toBe('/production/list');
    expect(navHistory.previousPage.title).toBe(enDict.add_charge);

    // 3. Click SystemBar Go Back -> lands on /charges/list_charge?tab=add and re-activates ListCharge on tab 1
    await navHistory.goBack(router);
    mixin.activated.call(vm);
    await nextTick();

    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge?tab=add');
    expect(vm.activeTab).toBe(1);
    expect(navHistory.currentPage.title).toBe(enDict.add_charge);

    // 4. Click SystemBar Go Back again -> lands on /charges/list_charge (tab 0)
    await navHistory.goBack(router);
    mixin.watch['$route.fullPath'].call(vm);
    await nextTick();

    expect(router.currentRoute.value.fullPath).toBe('/charges/list_charge');
    expect(vm.activeTab).toBe(0);
    expect(navHistory.currentPage.title).toBe(enDict.list_charge);

    navHistory.teardown();
  });
});

describe('SystemBar & NavigationDrawer Tab-Aware Contracts', () => {
  it('SystemBar isCurrentPage compares strictly by fullPath and navigateToSibling supports sibling query params', () => {
    const pushSpy = vi.fn(() => Promise.resolve());
    const vm = {
      $route: { name: 'list_charge', path: '/charges/list_charge', fullPath: '/charges/list_charge?tab=add' },
      $router: { push: pushSpy },
    };

    expect(
      SystemBar.methods.isCurrentPage.call(vm, { name: 'list_charge', fullPath: '/charges/list_charge?tab=add' })
    ).toBe(true);
    expect(
      SystemBar.methods.isCurrentPage.call(vm, { name: 'list_charge', fullPath: '/charges/list_charge' })
    ).toBe(false);
    expect(
      SystemBar.methods.isCurrentPage.call(vm, { name: 'list_charge', fullPath: '/charges/list_charge?tab=reminders' })
    ).toBe(false);

    // Sibling with query param (e.g. Add Warehouse Transfer)
    SystemBar.methods.navigateToSibling.call(vm, {
      name: 'list_warehouse_transfer',
      query: { tab: 'add' },
    });
    expect(pushSpy).toHaveBeenCalledWith({
      name: 'list_warehouse_transfer',
      query: { tab: 'add' },
    });

    // Sibling without query param
    SystemBar.methods.navigateToSibling.call(vm, { name: 'production_list' });
    expect(pushSpy).toHaveBeenCalledWith({ name: 'production_list' });
  });

  it('NavigationDrawer keeps active highlighting consistent for ?tab=add, ?tab=reminders, ?tab=payment_orders, and production/inventory sub-routes', () => {
    const check = (route, checks) => {
      const vm = { $route: route };
      for (const [routeName, expected] of Object.entries(checks)) {
        expect(
          NavigationDrawer.methods.isRouteActive.call(vm, routeName),
          `isRouteActive(${routeName}) on ${route.name}?tab=${route.query?.tab || ''}`
        ).toBe(expected);
      }
      return NavigationDrawer.methods.resolveEffectiveNavRoute.call(vm);
    };

    // 1. list_charge?tab=add highlights add_charge, NOT list_charge
    expect(
      check({ name: 'list_charge', query: { tab: 'add' } }, {
        list_charge: false,
        add_charge: true,
      })
    ).toBe('add_charge');

    // 2. list_charge?tab=reminders keeps list_charge active
    expect(
      check({ name: 'list_charge', query: { tab: 'reminders' } }, {
        list_charge: true,
        add_charge: false,
      })
    ).toBe('list_charge');

    // 3. list_shipping?tab=add highlights add_shipping, NOT list_shipping
    expect(
      check({ name: 'list_shipping', query: { tab: 'add' } }, {
        list_shipping: false,
        add_shipping: true,
      })
    ).toBe('add_shipping');

    // 4. list_supplier_invoice?tab=payment_orders highlights supplier_payment_orders
    expect(
      check({ name: 'list_supplier_invoice', query: { tab: 'payment_orders' } }, {
        list_supplier_invoice: false,
        supplier_payment_orders: true,
      })
    ).toBe('supplier_payment_orders');

    // 5. list_supplier_invoice?tab=rapport_a_nouveau keeps list_supplier_invoice active
    expect(
      check({ name: 'list_supplier_invoice', query: { tab: 'rapport_a_nouveau' } }, {
        list_supplier_invoice: true,
        supplier_payment_orders: false,
      })
    ).toBe('list_supplier_invoice');

    // 6. production_list?tab=add, view_production, edit_production keep production_list active
    expect(
      check({ name: 'production_list', query: { tab: 'add' } }, { production_list: true })
    ).toBe('production_list');
    expect(
      check({ name: 'view_production', query: {} }, { production_list: true })
    ).toBe('production_list');
    expect(
      check({ name: 'edit_production', query: {} }, { production_list: true })
    ).toBe('production_list');

    // 7. list_inventory?tab=init_stock and list_warehouse_transfer?tab=add stay active
    expect(
      check({ name: 'list_inventory', query: { tab: 'init_stock' } }, { list_inventory: true })
    ).toBe('list_inventory');
    expect(
      check({ name: 'list_warehouse_transfer', query: { tab: 'add' } }, { list_warehouse_transfer: true })
    ).toBe('list_warehouse_transfer');
  });
});
