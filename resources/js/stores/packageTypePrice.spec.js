import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

vi.hoisted(() => {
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
  if (typeof globalThis.localStorage === 'undefined') {
    const map = new Map();
    globalThis.localStorage = {
      getItem: (k) => (map.has(k) ? map.get(k) : null),
      setItem: (k, v) => map.set(k, String(v)),
      removeItem: (k) => map.delete(k),
      clear: () => map.clear(),
    };
  }
  if (typeof globalThis.navigator === 'undefined') {
    Object.defineProperty(globalThis, 'navigator', {
      value: { onLine: true, userAgent: 'vitest' },
      writable: true,
      configurable: true,
    });
  }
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
    currentRoute: { value: { name: 'package_management' } },
    push: vi.fn(() => Promise.resolve()),
    replace: vi.fn(() => Promise.resolve()),
  },
}));

import {
  usePackageType,
  normalizePriceRule,
  resetPackageTypePricesInFlight,
  round2,
} from '@/stores/PackageType.js';
import { useAuth } from '@/stores/Auth.js';
import { useOnlineUsers } from '@/stores/OnlineUsers.js';
import { useWarehouse } from '@/stores/Warehouse.js';
import { isRelevantKpiModelEvent } from '@/stores/KpiDashboard.js';
import mitt from '@/plugins/mitt.js';

describe('usePackageType — Package Unit Price Rules & Resolvers', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    resetPackageTypePricesInFlight();
    vi.restoreAllMocks();
  });

  afterEach(() => {
    resetPackageTypePricesInFlight();
    vi.restoreAllMocks();
  });

  it('normalizes, deduplicates, sorts rules (date_start DESC, id DESC), and bumps priceVersion on setPrices', () => {
    const store = usePackageType();
    expect(store.pricesLoaded).toBe(false);
    expect(store.priceVersion).toBe(0);

    store.setPrices([
      {
        id: 10,
        package_type_id: 1,
        date_start: '2026-01-01T00:00:00.000000Z',
        date_end: null,
        purchase_unit_price: '5.5000',
        selling_unit_price: '8.0000',
        production_unit_price: '6.2500',
        notes: 'Baseline',
      },
      {
        id: 12,
        package_type_id: 1,
        date_start: '2026-03-01',
        date_end: '2026-03-31',
        purchase_unit_price: '7.1000',
        selling_unit_price: null,
        production_unit_price: null,
        notes: 'March promo',
      },
      {
        id: 11,
        package_type_id: 1,
        date_start: '2026-03-01',
        date_end: '2026-03-31',
        purchase_unit_price: '6.9000',
        selling_unit_price: null,
        production_unit_price: null,
      },
      // Duplicate id=10 should overwrite earlier entry
      {
        id: 10,
        package_type_id: 1,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: '5.7500',
        selling_unit_price: '8.0000',
        production_unit_price: '6.2500',
        notes: 'Baseline updated',
      },
    ]);

    expect(store.pricesLoaded).toBe(true);
    expect(store.priceVersion).toBe(1);
    expect(store.prices.map((r) => r.id)).toEqual([12, 11, 10]);
    expect(store.prices[2].purchase_unit_price).toBe(5.75);
    expect(store.prices[2].is_ongoing).toBe(true);
    expect(store.prices[0].is_ongoing).toBe(false);
  });

  it('prefers dated active rules over ongoing rules and supports per-role inheritance', () => {
    const store = usePackageType();
    store.setPrices([
      {
        id: 1,
        package_type_id: 4,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: 5.0,
        selling_unit_price: 8.5,
        production_unit_price: 6.0,
      },
      {
        id: 2,
        package_type_id: 4,
        date_start: '2026-06-01',
        date_end: '2026-06-30',
        purchase_unit_price: 6.4,
        selling_unit_price: null,
        production_unit_price: null,
      },
      {
        id: 3,
        package_type_id: 4,
        date_start: '2026-05-01',
        date_end: null,
        purchase_unit_price: 5.5,
        selling_unit_price: 9.0,
        production_unit_price: null,
      },
    ]);

    // Inside dated range (2026-06-15):
    // - purchase_unit_price comes from dated rule #2 (6.4)
    // - selling_unit_price inherits from newest active ongoing rule #3 (9.0)
    // - production_unit_price inherits from ongoing rule #1 (6.0) since #2 and #3 leave it null
    const purchaseRule = store.resolvePriceRule(4, '2026-06-15', 'purchase_unit_price');
    const sellingRule = store.resolvePriceRule(4, '2026-06-15', 'selling_unit_price');
    const prodRule = store.resolvePriceRule(4, '2026-06-15', 'production_unit_price');

    expect(purchaseRule?.id).toBe(2);
    expect(sellingRule?.id).toBe(3);
    expect(prodRule?.id).toBe(1);

    expect(store.resolveUnitPrice(4, '2026-06-15', 'purchase_unit_price')).toBe(6.4);
    expect(store.resolveUnitPrice(4, '2026-06-15', 'selling_unit_price')).toBe(9.0);
    expect(store.resolveUnitPrice(4, '2026-06-15', 'production_unit_price')).toBe(6.0);

    // Inclusive boundary checks for dated rule #2
    expect(store.resolveUnitPrice(4, '2026-06-01', 'purchase_unit_price')).toBe(6.4);
    expect(store.resolveUnitPrice(4, '2026-06-30', 'purchase_unit_price')).toBe(6.4);

    // Outside dated range (2026-07-01): falls back to ongoing #3 for purchase (5.5)
    expect(store.resolveUnitPrice(4, '2026-07-01', 'purchase_unit_price')).toBe(5.5);

    // Before earliest rule (2025-12-31): returns null for all roles
    expect(store.resolvePriceRule(4, '2025-12-31', 'purchase_unit_price')).toBeNull();
    expect(store.resolveUnitPrice(4, '2025-12-31', 'purchase_unit_price')).toBeNull();
    expect(store.resolveUnitPrice(4, '2025-12-31', 'selling_unit_price')).toBeNull();
    expect(store.resolveUnitPrice(4, '2025-12-31', 'production_unit_price')).toBeNull();

    // getCurrentPricesForPackage aggregates all 3 roles + rules cleanly
    const current = store.getCurrentPricesForPackage(4, '2026-06-15');
    expect(current.purchase).toBe(6.4);
    expect(current.selling).toBe(9.0);
    expect(current.production).toBe(6.0);
    expect(current.purchaseRule?.id).toBe(2);
    expect(current.sellingRule?.id).toBe(3);
    expect(current.productionRule?.id).toBe(1);
  });

  it('resolves tie-breaks by newest date_start DESC then highest id DESC and accepts 0 unit price', () => {
    const store = usePackageType();
    store.setPrices([
      {
        id: 20,
        package_type_id: 7,
        date_start: '2026-04-01',
        date_end: '2026-04-30',
        purchase_unit_price: 10.0,
        selling_unit_price: null,
        production_unit_price: 0,
      },
      {
        id: 25,
        package_type_id: 7,
        date_start: '2026-04-01',
        date_end: '2026-04-20',
        purchase_unit_price: 11.25,
        selling_unit_price: null,
        production_unit_price: null,
      },
      {
        id: 21,
        package_type_id: 7,
        date_start: '2026-04-10',
        date_end: '2026-04-15',
        purchase_unit_price: 12.0,
        selling_unit_price: null,
        production_unit_price: null,
      },
    ]);

    // 2026-04-12: newest date_start (#21, 2026-04-10) beats #25 & #20
    expect(store.resolvePriceRule(7, '2026-04-12', 'purchase_unit_price')?.id).toBe(21);
    expect(store.resolveUnitPrice(7, '2026-04-12', 'purchase_unit_price')).toBe(12.0);

    // 2026-04-18: #21 expired; #25 and #20 share date_start 2026-04-01 -> highest id (#25) wins
    expect(store.resolvePriceRule(7, '2026-04-18', 'purchase_unit_price')?.id).toBe(25);
    expect(store.resolveUnitPrice(7, '2026-04-18', 'purchase_unit_price')).toBe(11.25);

    // 0 production price is valid (not treated as null)
    expect(store.resolveUnitPrice(7, '2026-04-18', 'production_unit_price')).toBe(0);
  });

  it('checkPriceMismatch handles exact match, 0.005 rounding match, IEEE-754 cent boundaries, and higher/lower mismatches', () => {
    const store = usePackageType();
    store.setPrices([
      {
        id: 100,
        package_type_id: 2,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: 12.5,
        selling_unit_price: 10.005,
        production_unit_price: 10.0,
      },
    ]);

    // Exact match
    const exact = store.checkPriceMismatch(2, '2026-05-10', 'purchase_unit_price', 12.5);
    expect(exact).toMatchObject({
      expected: 12.5,
      mismatch: false,
      diff: 0,
      direction: null,
    });
    expect(exact.rule?.id).toBe(100);

    // Sub-cent / 0.005 rounding match:
    // 10.005 configured (4-dec DB) vs 10.01 entered (2-dec DetailShipping) -> both round2 to 10.01 => MATCH!
    const roundingHalfUpMatch = store.checkPriceMismatch(2, '2026-05-10', 'selling_unit_price', 10.01);
    expect(round2(10.005)).toBe(10.01);
    expect(roundingHalfUpMatch).toMatchObject({
      expected: 10.005,
      mismatch: false,
      diff: 0,
      direction: null,
    });

    // Sub-half-cent match: 12.50 vs 12.504 -> both round2 to 12.50 => MATCH!
    const subCentMatch = store.checkPriceMismatch(2, '2026-05-10', 'purchase_unit_price', 12.504);
    expect(subCentMatch.mismatch).toBe(false);
    expect(subCentMatch.direction).toBeNull();

    // IEEE-754 tricky cent boundary: 10.01 - 10.00 === 0.009999999999999787 in float, must STILL flag mismatch!
    const oneCentHigher = store.checkPriceMismatch(2, '2026-05-10', 'production_unit_price', 10.01);
    expect(oneCentHigher).toMatchObject({
      expected: 10.0,
      mismatch: true,
      diff: 0.01,
      direction: 'higher',
    });

    const oneCentLower = store.checkPriceMismatch(2, '2026-05-10', 'production_unit_price', 9.99);
    expect(oneCentLower).toMatchObject({
      expected: 10.0,
      mismatch: true,
      diff: -0.01,
      direction: 'lower',
    });

    // Higher mismatch
    const higher = store.checkPriceMismatch(2, '2026-05-10', 'purchase_unit_price', 15.25);
    expect(higher).toMatchObject({
      expected: 12.5,
      mismatch: true,
      diff: 2.75,
      direction: 'higher',
    });

    // Lower mismatch
    const lower = store.checkPriceMismatch(2, '2026-05-10', 'purchase_unit_price', 9.1);
    expect(lower).toMatchObject({
      expected: 12.5,
      mismatch: true,
      diff: -3.4,
      direction: 'lower',
    });

    // No rule for date / unknown package -> no mismatch, expected null, is_readonly false
    const noRule = store.checkPriceMismatch(999, '2026-05-10', 'purchase_unit_price', 15);
    expect(noRule).toEqual({
      expected: null,
      is_readonly: false,
      mismatch: false,
      diff: null,
      direction: null,
      rule: null,
    });

    // Null entered price when rule exists -> expected populated, mismatch false
    const emptyEntered = store.checkPriceMismatch(2, '2026-05-10', 'purchase_unit_price', null);
    expect(emptyEntered.expected).toBe(12.5);
    expect(emptyEntered.mismatch).toBe(false);
    expect(emptyEntered.diff).toBeNull();
  });

  it('patchPriceFromWs handles created, updated, and deleted events and increments priceVersion', () => {
    const store = usePackageType();
    store.setPrices([
      {
        id: 1,
        package_type_id: 3,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: 4.0,
        selling_unit_price: 7.0,
        production_unit_price: 5.0,
      },
    ]);
    const v1 = store.priceVersion;

    // Created: dated override
    store.patchPriceFromWs('created', 2, {
      id: 2,
      package_type_id: 3,
      date_start: '2026-02-01',
      date_end: '2026-02-28',
      purchase_unit_price: 4.8,
      selling_unit_price: null,
      production_unit_price: null,
    });
    expect(store.priceVersion).toBe(v1 + 1);
    expect(store.prices).toHaveLength(2);
    expect(store.resolveUnitPrice(3, '2026-02-15', 'purchase_unit_price')).toBe(4.8);

    // Updated: modify dated override price
    store.patchPriceFromWs('updated', 2, {
      id: 2,
      package_type_id: 3,
      date_start: '2026-02-01',
      date_end: '2026-02-28',
      purchase_unit_price: 5.25,
      selling_unit_price: 7.9,
      production_unit_price: null,
    });
    expect(store.priceVersion).toBe(v1 + 2);
    expect(store.prices).toHaveLength(2);
    expect(store.resolveUnitPrice(3, '2026-02-15', 'purchase_unit_price')).toBe(5.25);
    expect(store.resolveUnitPrice(3, '2026-02-15', 'selling_unit_price')).toBe(7.9);

    // Deleted: falls back to ongoing rule #1
    store.patchPriceFromWs('deleted', 2, null);
    expect(store.priceVersion).toBe(v1 + 3);
    expect(store.prices).toHaveLength(1);
    expect(store.resolveUnitPrice(3, '2026-02-15', 'purchase_unit_price')).toBe(4.0);
    expect(store.resolveUnitPrice(3, '2026-02-15', 'selling_unit_price')).toBe(7.0);
  });

  it('ensurePricesLoaded deduplicates concurrent in-flight requests and skips refetch when loaded unless forced', async () => {
    const store = usePackageType();
    const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({
      data: {
        package_type_prices: [
          {
            id: 50,
            package_type_id: 1,
            date_start: '2026-01-01',
            date_end: null,
            purchase_unit_price: 3.5,
            selling_unit_price: 6.0,
            production_unit_price: 4.2,
          },
        ],
      },
    });

    const [p1, p2] = await Promise.all([
      store.ensurePricesLoaded(),
      store.ensurePricesLoaded(),
    ]);

    expect(getSpy).toHaveBeenCalledTimes(1);
    expect(getSpy).toHaveBeenCalledWith('/api/package-type-prices');
    expect(p1).toHaveLength(1);
    expect(p2).toHaveLength(1);
    expect(store.pricesLoaded).toBe(true);

    // Subsequent non-forced call should not hit network
    await store.ensurePricesLoaded();
    expect(getSpy).toHaveBeenCalledTimes(1);

    // Forced call refreshes
    await store.ensurePricesLoaded(true);
    expect(getSpy).toHaveBeenCalledTimes(2);
  });

  it('hydrates package_type_prices via Auth.init_local_store and registers PackageTypePrice in KPI permission map', () => {
    const auth = useAuth();
    const pkgStore = usePackageType();

    auth.init_local_store({
      data: {
        suppliers: [],
        ships: [],
        fish_types: [],
        fish_families: [],
        package_types: [{ id: 9, name_en: 'Carton 20kg', name_fr: 'Carton 20kg' }],
        package_type_prices: [
          {
            id: 77,
            package_type_id: 9,
            date_start: '2026-01-01',
            date_end: null,
            purchase_unit_price: 8.5,
            selling_unit_price: 11.0,
            production_unit_price: 9.25,
          },
        ],
        guano_types: [],
        warehouses: [],
        warehouse_categories: [],
        charge_categories: [],
        shipping_categories: [],
        clients: [],
        fisheries: [],
        origins: [],
        formulas: [],
        trucks: [],
      },
    });

    expect(pkgStore.pricesLoaded).toBe(true);
    expect(pkgStore.resolveUnitPrice(9, '2026-06-01', 'purchase_unit_price')).toBe(8.5);
    expect(pkgStore.resolveUnitPrice(9, '2026-06-01', 'selling_unit_price')).toBe(11.0);
    expect(pkgStore.resolveUnitPrice(9, '2026-06-01', 'production_unit_price')).toBe(9.25);

    const kpiAuthProd = { user: { is_active: true, role: { permissions: ['dashboard.view', 'production.view'] } } };
    const kpiAuthNone = { user: { is_active: true, role: { permissions: ['dashboard.view'] } } };
    expect(isRelevantKpiModelEvent('PackageTypePrice', kpiAuthProd)).toBe(true);
    expect(isRelevantKpiModelEvent('PackageTypePrice', kpiAuthNone)).toBe(false);
  });

  it('wires PackageTypePrice WebSocket updates through OnlineUsers and Warehouse stores', () => {
    const onlineUsers = useOnlineUsers();
    const pkgStore = usePackageType();
    const whStore = useWarehouse();

    whStore.initSync();
    const beforeHub = whStore.hubVersion;
    const beforeLot = whStore.lotVersion;

    onlineUsers.updateLocalStore({
      model: 'PackageTypePrice',
      action: 'created',
      record_id: 91,
      record_data: {
        id: 91,
        package_type_id: 5,
        date_start: '2026-02-01',
        date_end: null,
        purchase_unit_price: 4.5,
        selling_unit_price: 6.75,
        production_unit_price: 5.1,
      },
    });

    expect(pkgStore.resolveUnitPrice(5, '2026-03-01', 'purchase_unit_price')).toBe(4.5);
    expect(pkgStore.resolveUnitPrice(5, '2026-03-01', 'selling_unit_price')).toBe(6.75);
    expect(pkgStore.resolveUnitPrice(5, '2026-03-01', 'production_unit_price')).toBe(5.1);

    mitt.emit('model-changed', {
      model: 'PackageTypePrice',
      action: 'updated',
      record_id: 91,
      record_data: { id: 91, package_type_id: 5, date_start: '2026-02-01', date_end: null, purchase_unit_price: 4.9 },
    });

    expect(whStore.hubVersion).toBe(beforeHub + 1);
    expect(whStore.lotVersion).toBe(beforeLot + 1);
  });

  it('normalizes is_readonly cleanly across normalizePriceRule, setPrices, and patchPriceFromWs', () => {
    expect(
      normalizePriceRule({
        id: 201,
        package_type_id: 1,
        date_start: '2026-01-01',
        purchase_unit_price: 5.0,
        is_readonly: true,
      })?.is_readonly
    ).toBe(true);

    expect(
      normalizePriceRule({
        id: 202,
        package_type_id: 1,
        date_start: '2026-01-01',
        purchase_unit_price: 5.0,
        is_readonly: 1,
      })?.is_readonly
    ).toBe(true);

    expect(
      normalizePriceRule({
        id: 203,
        package_type_id: 1,
        date_start: '2026-01-01',
        purchase_unit_price: 5.0,
        is_readonly: 0,
      })?.is_readonly
    ).toBe(false);

    expect(
      normalizePriceRule({
        id: 204,
        package_type_id: 1,
        date_start: '2026-01-01',
        purchase_unit_price: 5.0,
      })?.is_readonly
    ).toBe(false);

    const store = usePackageType();
    store.setPrices([
      {
        id: 210,
        package_type_id: 6,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: 4.0,
        selling_unit_price: 7.0,
        production_unit_price: 5.0,
        is_readonly: false,
      },
    ]);
    expect(store.prices[0].is_readonly).toBe(false);

    store.patchPriceFromWs('updated', 210, {
      id: 210,
      package_type_id: 6,
      date_start: '2026-01-01',
      date_end: null,
      purchase_unit_price: 4.0,
      selling_unit_price: 7.0,
      production_unit_price: 5.0,
      is_readonly: true,
    });
    expect(store.prices[0].is_readonly).toBe(true);
  });

  it('exposes purchaseIsReadonly, sellingIsReadonly, and productionIsReadonly per role in getCurrentPricesForPackage', () => {
    const store = usePackageType();
    store.setPrices([
      {
        id: 301,
        package_type_id: 8,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: 5.0,
        selling_unit_price: 9.0,
        production_unit_price: 6.0,
        is_readonly: false,
      },
      {
        id: 302,
        package_type_id: 8,
        date_start: '2026-06-01',
        date_end: '2026-06-30',
        purchase_unit_price: 5.8,
        selling_unit_price: null,
        production_unit_price: 6.5,
        is_readonly: true,
      },
    ]);

    // Inside dated readonly override: purchase & production inherit from #302 (readonly), selling inherits from #301 (optional)
    const june = store.getCurrentPricesForPackage(8, '2026-06-15');
    expect(june.purchase).toBe(5.8);
    expect(june.selling).toBe(9.0);
    expect(june.production).toBe(6.5);
    expect(june.purchaseIsReadonly).toBe(true);
    expect(june.sellingIsReadonly).toBe(false);
    expect(june.productionIsReadonly).toBe(true);

    // Outside dated override: all roles come from ongoing optional #301
    const july = store.getCurrentPricesForPackage(8, '2026-07-10');
    expect(july.purchaseIsReadonly).toBe(false);
    expect(july.sellingIsReadonly).toBe(false);
    expect(july.productionIsReadonly).toBe(false);

    // Package without rules: all readonly flags false
    const empty = store.getCurrentPricesForPackage(999, '2026-06-15');
    expect(empty.purchaseIsReadonly).toBe(false);
    expect(empty.sellingIsReadonly).toBe(false);
    expect(empty.productionIsReadonly).toBe(false);
  });

  it('returns is_readonly true/false accurately from checkPriceMismatch for match, mismatch, and null entered prices', () => {
    const store = usePackageType();
    store.setPrices([
      {
        id: 401,
        package_type_id: 11,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: 10.0,
        selling_unit_price: 14.0,
        production_unit_price: null,
        is_readonly: true,
      },
      {
        id: 402,
        package_type_id: 11,
        date_start: '2026-01-01',
        date_end: null,
        purchase_unit_price: null,
        selling_unit_price: null,
        production_unit_price: 11.5,
        is_readonly: false,
      },
    ]);

    // Readonly exact match
    expect(store.checkPriceMismatch(11, '2026-05-01', 'purchase_unit_price', 10.0)).toMatchObject({
      expected: 10.0,
      is_readonly: true,
      mismatch: false,
      diff: 0,
      direction: null,
    });

    // Readonly mismatch (e.g. legacy item)
    expect(store.checkPriceMismatch(11, '2026-05-01', 'selling_unit_price', 15.25)).toMatchObject({
      expected: 14.0,
      is_readonly: true,
      mismatch: true,
      diff: 1.25,
      direction: 'higher',
    });

    // Readonly with null entered price still reports is_readonly: true
    expect(store.checkPriceMismatch(11, '2026-05-01', 'purchase_unit_price', null)).toMatchObject({
      expected: 10.0,
      is_readonly: true,
      mismatch: false,
      diff: null,
      direction: null,
    });

    // Optional rule returns is_readonly: false
    expect(store.checkPriceMismatch(11, '2026-05-01', 'production_unit_price', 12.0)).toMatchObject({
      expected: 11.5,
      is_readonly: false,
      mismatch: true,
      diff: 0.5,
      direction: 'higher',
    });
  });
});
