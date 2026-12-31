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
    currentRoute: { value: { name: 'guano_management' } },
    push: vi.fn(() => Promise.resolve()),
    replace: vi.fn(() => Promise.resolve()),
  },
}));

import {
  useGuanoType,
  resetGuanoTypePricesInFlight,
  normalizeCategoryIds,
  round2,
  resolveGuanoPriceRuleFromList,
  resolveGuanoUnitPriceFromList,
  checkGuanoPriceMismatchFromList,
  getCurrentGuanoPricesFromList,
} from '@/stores/GuanoType.js';
import { useAuth } from '@/stores/Auth.js';
import { useOnlineUsers } from '@/stores/OnlineUsers.js';
import { useWarehouse } from '@/stores/Warehouse.js';
import { isRelevantKpiModelEvent } from '@/stores/KpiDashboard.js';
import mitt from '@/plugins/mitt.js';

describe('useGuanoType — Guano Unit Price Rules & 4-Tier Precedence Resolvers', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    resetGuanoTypePricesInFlight();
    vi.restoreAllMocks();
  });

  afterEach(() => {
    resetGuanoTypePricesInFlight();
    vi.restoreAllMocks();
  });

  it('preserves Pinia store ID "GuanoType" and normalizes, deduplicates, sorts rules (date_start DESC, id DESC), normalizes category_ids, and bumps priceVersion', () => {
    const store = useGuanoType();
    expect(store.$id).toBe('GuanoType');
    expect(store.pricesLoaded).toBe(false);
    expect(store.priceVersion).toBe(0);

    store.setPrices([
      {
        id: 10,
        guano_type_id: 1,
        module: 'charge',
        category_ids: [],
        date_start: '2026-01-01T00:00:00.000000Z',
        date_end: null,
        unit_price: '12.5000',
        is_readonly: 0,
        notes: 'Baseline charge',
      },
      {
        id: 12,
        guano_type_id: 1,
        module: 'CHARGE',
        category_ids: [5, '2', 5, 0, -1],
        date_start: '2026-03-01',
        date_end: '2026-03-31',
        unit_price: '15.2500',
        is_readonly: 1,
        notes: 'March promo',
      },
      {
        id: 11,
        guano_type_id: 1,
        module: 'charge',
        category_ids: '[3, 1]',
        date_start: '2026-03-01',
        date_end: '2026-03-31',
        unit_price: '14.0000',
        is_readonly: false,
      },
      // Duplicate id=10 overwrites earlier entry
      {
        id: 10,
        guano_type_id: 1,
        module: 'charge',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: '13.0000',
        is_readonly: true,
        notes: 'Baseline updated',
      },
    ]);

    expect(store.pricesLoaded).toBe(true);
    expect(store.priceVersion).toBe(1);
    expect(store.prices.map((r) => r.id)).toEqual([12, 11, 10]);
    expect(store.prices[0].category_ids).toEqual([2, 5]);
    expect(store.prices[0].scope).toBe('categories');
    expect(store.prices[0].is_readonly).toBe(true);
    expect(store.prices[0].is_ongoing).toBe(false);
    expect(store.prices[1].category_ids).toEqual([1, 3]);
    expect(store.prices[2].category_ids).toBeNull();
    expect(store.prices[2].scope).toBe('global');
    expect(store.prices[2].unit_price).toBe(13.0);
    expect(store.prices[2].is_ongoing).toBe(true);
    expect(normalizeCategoryIds([])).toBeNull();
    expect(normalizeCategoryIds([9, 3, 9])).toEqual([3, 9]);
  });

  it('enforces exact 4-tier precedence: category dated > category ongoing > module global dated > module global ongoing', () => {
    const store = useGuanoType();
    store.setPrices([
      // Tier 4: Module-wide Ongoing
      {
        id: 1,
        guano_type_id: 7,
        module: 'charge',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 10.0,
        is_readonly: false,
      },
      // Tier 3: Module-wide Dated
      {
        id: 2,
        guano_type_id: 7,
        module: 'charge',
        category_ids: null,
        date_start: '2026-06-01',
        date_end: '2026-06-30',
        unit_price: 11.5,
        is_readonly: false,
      },
      // Tier 2: Category-specific Ongoing (multi-category array [3, 5])
      {
        id: 3,
        guano_type_id: 7,
        module: 'charge',
        category_ids: [3, 5],
        date_start: '2026-02-01',
        date_end: null,
        unit_price: 13.0,
        is_readonly: true,
      },
      // Tier 1: Category-specific Dated (category 5 only)
      {
        id: 4,
        guano_type_id: 7,
        module: 'charge',
        category_ids: [5],
        date_start: '2026-06-10',
        date_end: '2026-06-20',
        unit_price: 15.75,
        is_readonly: true,
      },
    ]);

    // Tier 1 wins for category 5 during 2026-06-10..2026-06-20 (inclusive boundaries)
    expect(store.resolvePriceRule(7, 'charge', 5, '2026-06-15')?.id).toBe(4);
    expect(store.resolveUnitPrice(7, 'charge', 5, '2026-06-10')).toBe(15.75);
    expect(store.resolveUnitPrice(7, 'charge', 5, '2026-06-20')).toBe(15.75);
    expect(resolveGuanoPriceRuleFromList(store.prices, 7, 'charge', 5, '2026-06-15')?.id).toBe(4);
    expect(resolveGuanoUnitPriceFromList(store.prices, 7, 'charge', 5, '2026-06-15')).toBe(15.75);

    // Tier 2 beats Tier 3 (Category-specific Ongoing beats Module-wide Dated!)
    // On 2026-06-15 for category 3: rule #3 (cat ongoing) MUST beat rule #2 (global dated)!
    expect(store.resolvePriceRule(7, 'charge', 3, '2026-06-15')?.id).toBe(3);
    expect(store.resolveUnitPrice(7, 'charge', 3, '2026-06-15')).toBe(13.0);

    // After Tier 1 expires on 2026-06-25, category 5 drops to Tier 2 (rule #3), still beating Tier 3 (rule #2)
    expect(store.resolvePriceRule(7, 'charge', 5, '2026-06-25')?.id).toBe(3);

    // Non-matching category (category 99) falls back to Module-wide Dated (Tier 3) during June
    expect(store.resolvePriceRule(7, 'charge', 99, '2026-06-15')?.id).toBe(2);
    expect(store.resolveUnitPrice(7, 'charge', 99, '2026-06-15')).toBe(11.5);

    // Null category also uses Module-wide Dated (Tier 3) during June
    expect(store.resolvePriceRule(7, 'charge', null, '2026-06-15')?.id).toBe(2);

    // Outside dated window (2026-07-05), non-matching category 99 falls back to Module-wide Ongoing (Tier 4)
    expect(store.resolvePriceRule(7, 'charge', 99, '2026-07-05')?.id).toBe(1);
    expect(store.resolveUnitPrice(7, 'charge', 99, '2026-07-05')).toBe(10.0);

    // Before earliest rule (2025-12-31): returns null
    expect(store.resolvePriceRule(7, 'charge', 5, '2025-12-31')).toBeNull();
    expect(store.resolveUnitPrice(7, 'charge', 5, '2025-12-31')).toBeNull();
  });

  it('enforces tie-breaks (date_start DESC, id DESC), module isolation, and zero unit prices', () => {
    const store = useGuanoType();
    store.setPrices([
      {
        id: 20,
        guano_type_id: 9,
        module: 'production',
        category_ids: [4],
        date_start: '2026-04-01',
        date_end: '2026-04-30',
        unit_price: 8.0,
        is_readonly: false,
      },
      {
        id: 25,
        guano_type_id: 9,
        module: 'production',
        category_ids: [4],
        date_start: '2026-04-01',
        date_end: '2026-04-20',
        unit_price: 8.75,
        is_readonly: true,
      },
      {
        id: 21,
        guano_type_id: 9,
        module: 'production',
        category_ids: [4],
        date_start: '2026-04-10',
        date_end: '2026-04-15',
        unit_price: 9.5,
        is_readonly: false,
      },
      {
        id: 30,
        guano_type_id: 9,
        module: 'shipping',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 0,
        is_readonly: true,
      },
    ]);

    // 2026-04-12: newest date_start (#21, 2026-04-10) beats #25 & #20
    expect(store.resolvePriceRule(9, 'production', 4, '2026-04-12')?.id).toBe(21);
    expect(store.resolveUnitPrice(9, 'production', 4, '2026-04-12')).toBe(9.5);

    // 2026-04-18: #21 expired; #25 and #20 share date_start -> highest id (#25) wins
    expect(store.resolvePriceRule(9, 'production', 4, '2026-04-18')?.id).toBe(25);
    expect(store.resolveUnitPrice(9, 'production', 4, '2026-04-18')).toBe(8.75);

    // Strict module isolation: charge has NO rules, production rules do not leak into charge/shipping
    expect(store.resolvePriceRule(9, 'charge', 4, '2026-04-12')).toBeNull();
    expect(store.resolvePriceRule(9, 'invalid_module', 4, '2026-04-12')).toBeNull();

    // Shipping zero unit price is valid and preserved as 0 (not null)
    expect(store.resolveUnitPrice(9, 'shipping', 4, '2026-04-12')).toBe(0);
    expect(store.resolvePriceRule(9, 'shipping', 4, '2026-04-12')?.is_readonly).toBe(true);
  });

  it('getCurrentPricesForGuano aggregates charge, production, and shipping snapshots with categoryRulesCount', () => {
    const store = useGuanoType();
    store.setPrices([
      {
        id: 1,
        guano_type_id: 3,
        module: 'charge',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 12.0,
        is_readonly: true,
      },
      {
        id: 2,
        guano_type_id: 3,
        module: 'charge',
        category_ids: [1, 2],
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 14.5,
        is_readonly: false,
      },
      {
        id: 3,
        guano_type_id: 3,
        module: 'charge',
        category_ids: [3],
        date_start: '2026-02-01',
        date_end: '2026-02-28',
        unit_price: 15.0,
        is_readonly: false,
      },
      {
        id: 4,
        guano_type_id: 3,
        module: 'production',
        category_ids: [10],
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 18.0,
        is_readonly: false,
      },
      {
        id: 5,
        guano_type_id: 3,
        module: 'shipping',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 22.5,
        is_readonly: false,
      },
    ]);

    const snap = store.getCurrentPricesForGuano(3, '2026-05-15');
    expect(snap).toEqual(getCurrentGuanoPricesFromList(store.prices, 3, '2026-05-15'));
    expect(snap.charge).toMatchObject({
      unit_price: 12.0,
      is_readonly: true,
      categoryRulesCount: 1, // rule #2 active, rule #3 expired
    });
    expect(snap.charge.rule?.id).toBe(1);

    expect(snap.production).toMatchObject({
      rule: null,
      unit_price: null,
      is_readonly: false,
      categoryRulesCount: 1, // rule #4 active category-only rule
    });

    expect(snap.shipping).toMatchObject({
      unit_price: 22.5,
      is_readonly: false,
      categoryRulesCount: 0,
    });
    expect(snap.shipping.rule?.id).toBe(5);
  });

  it('checkPriceMismatch handles is_readonly, exact match, 0.005 rounding, cent boundaries, and higher/lower', () => {
    const store = useGuanoType();
    store.setPrices([
      {
        id: 100,
        guano_type_id: 2,
        module: 'charge',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 12.5,
        is_readonly: false,
      },
      {
        id: 101,
        guano_type_id: 2,
        module: 'shipping',
        category_ids: [8],
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 10.005,
        is_readonly: true,
      },
      {
        id: 102,
        guano_type_id: 2,
        module: 'production',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 10.0,
        is_readonly: false,
      },
    ]);

    // Exact match
    const exact = store.checkPriceMismatch(2, 'charge', null, '2026-05-10', 12.5);
    expect(exact).toEqual(checkGuanoPriceMismatchFromList(store.prices, 2, 'charge', null, '2026-05-10', 12.5));
    expect(exact).toMatchObject({
      expected: 12.5,
      is_readonly: false,
      mismatch: false,
      diff: 0,
      direction: null,
    });
    expect(exact.rule?.id).toBe(100);

    // 0.005 half-up rounding match + is_readonly true
    const halfUpMatch = store.checkPriceMismatch(2, 'shipping', 8, '2026-05-10', 10.01);
    expect(round2(10.005)).toBe(10.01);
    expect(halfUpMatch).toMatchObject({
      expected: 10.005,
      is_readonly: true,
      mismatch: false,
      diff: 0,
      direction: null,
    });
    expect(halfUpMatch.rule?.id).toBe(101);

    // Sub-cent tolerance: 12.504 vs 12.50 -> match
    const subCent = store.checkPriceMismatch(2, 'charge', null, '2026-05-10', 12.504);
    expect(subCent.mismatch).toBe(false);
    expect(subCent.direction).toBeNull();

    // Exact 1-cent higher / lower boundaries (IEEE-754 safe)
    const oneCentHigher = store.checkPriceMismatch(2, 'production', null, '2026-05-10', 10.01);
    expect(oneCentHigher).toMatchObject({
      expected: 10.0,
      is_readonly: false,
      mismatch: true,
      diff: 0.01,
      direction: 'higher',
    });

    const oneCentLower = store.checkPriceMismatch(2, 'production', null, '2026-05-10', 9.99);
    expect(oneCentLower).toMatchObject({
      expected: 10.0,
      is_readonly: false,
      mismatch: true,
      diff: -0.01,
      direction: 'lower',
    });

    // Higher & lower mismatches
    const higher = store.checkPriceMismatch(2, 'charge', null, '2026-05-10', 16.0);
    expect(higher).toMatchObject({
      expected: 12.5,
      is_readonly: false,
      mismatch: true,
      diff: 3.5,
      direction: 'higher',
    });

    const lower = store.checkPriceMismatch(2, 'shipping', 8, '2026-05-10', 8.25);
    expect(lower).toMatchObject({
      expected: 10.005,
      is_readonly: true,
      mismatch: true,
      diff: -1.76,
      direction: 'lower',
    });

    // No rule for date/guano -> expected null, is_readonly false, mismatch false
    const noRule = store.checkPriceMismatch(999, 'charge', 1, '2026-05-10', 15);
    expect(noRule).toEqual({
      expected: null,
      is_readonly: false,
      mismatch: false,
      diff: null,
      direction: null,
      rule: null,
    });

    // Null entered price when readonly rule exists -> preserves expected & is_readonly, mismatch false
    const emptyEntered = store.checkPriceMismatch(2, 'shipping', 8, '2026-05-10', null);
    expect(emptyEntered).toMatchObject({
      expected: 10.005,
      is_readonly: true,
      mismatch: false,
      diff: null,
      direction: null,
    });
  });

  it('patchPriceFromWs and socket convenience helpers handle created, updated, deleted events and bump priceVersion', () => {
    const store = useGuanoType();
    store.setPrices([
      {
        id: 1,
        guano_type_id: 4,
        module: 'charge',
        category_ids: null,
        date_start: '2026-01-01',
        date_end: null,
        unit_price: 9.0,
        is_readonly: false,
      },
    ]);
    const v1 = store.priceVersion;

    // Created: category-specific dated override
    store.patchPriceFromWs('created', 2, {
      id: 2,
      guano_type_id: 4,
      module: 'charge',
      category_ids: [6],
      date_start: '2026-02-01',
      date_end: '2026-02-28',
      unit_price: 11.2,
      is_readonly: true,
    });
    expect(store.priceVersion).toBe(v1 + 1);
    expect(store.prices).toHaveLength(2);
    expect(store.resolveUnitPrice(4, 'charge', 6, '2026-02-15')).toBe(11.2);
    expect(store.resolvePriceRule(4, 'charge', 6, '2026-02-15')?.is_readonly).toBe(true);

    // Updated: modify price & enforcement mode
    store.patchPriceFromWs('updated', 2, {
      id: 2,
      guano_type_id: 4,
      module: 'charge',
      category_ids: [6, 7],
      date_start: '2026-02-01',
      date_end: '2026-02-28',
      unit_price: 12.75,
      is_readonly: false,
    });
    expect(store.priceVersion).toBe(v1 + 2);
    expect(store.prices).toHaveLength(2);
    expect(store.resolveUnitPrice(4, 'charge', 7, '2026-02-15')).toBe(12.75);
    expect(store.resolvePriceRule(4, 'charge', 7, '2026-02-15')?.is_readonly).toBe(false);

    // Deleted: falls back to global ongoing rule #1
    store.patchPriceFromWs('deleted', 2, null);
    expect(store.priceVersion).toBe(v1 + 3);
    expect(store.prices).toHaveLength(1);
    expect(store.resolveUnitPrice(4, 'charge', 6, '2026-02-15')).toBe(9.0);

    // Convenience socket helpers
    store.upsertPriceFromSocket({
      id: 3,
      guano_type_id: 4,
      module: 'shipping',
      category_ids: null,
      date_start: '2026-01-01',
      date_end: null,
      unit_price: 21.0,
      is_readonly: true,
    });
    expect(store.priceVersion).toBe(v1 + 4);
    expect(store.resolveUnitPrice(4, 'shipping', null, '2026-02-15')).toBe(21.0);

    store.removePriceFromSocket(3);
    expect(store.priceVersion).toBe(v1 + 5);
    expect(store.resolveUnitPrice(4, 'shipping', null, '2026-02-15')).toBeNull();
  });

  it('ensurePricesLoaded deduplicates concurrent in-flight requests and skips refetch unless forced', async () => {
    const store = useGuanoType();
    const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({
      data: {
        guano_type_prices: [
          {
            id: 50,
            guano_type_id: 1,
            module: 'production',
            category_ids: null,
            date_start: '2026-01-01',
            date_end: null,
            unit_price: 14.25,
            is_readonly: true,
          },
        ],
      },
    });

    const [p1, p2] = await Promise.all([
      store.ensurePricesLoaded(),
      store.ensurePricesLoaded(),
    ]);

    expect(getSpy).toHaveBeenCalledTimes(1);
    expect(getSpy).toHaveBeenCalledWith('/api/guano-type-prices');
    expect(p1).toHaveLength(1);
    expect(p2).toHaveLength(1);
    expect(store.pricesLoaded).toBe(true);

    // Subsequent non-forced call skips network
    await store.ensurePricesLoaded();
    expect(getSpy).toHaveBeenCalledTimes(1);

    // Forced call refreshes
    await store.ensurePricesLoaded(true);
    expect(getSpy).toHaveBeenCalledTimes(2);
  });

  it('supports CRUD store actions (fetchPrices, addPrice, updatePrice, deletePrice)', async () => {
    const store = useGuanoType();
    const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({
      data: {
        guano_type_prices: [
          {
            id: 60,
            guano_type_id: 8,
            module: 'charge',
            category_ids: null,
            date_start: '2026-01-01',
            date_end: null,
            unit_price: 4.5,
            is_readonly: false,
          },
        ],
      },
    });
    const postSpy = vi.spyOn(axios, 'post').mockResolvedValue({
      data: {
        guano_type_price: {
          id: 61,
          guano_type_id: 8,
          module: 'production',
          category_ids: [2],
          date_start: '2026-02-01',
          date_end: null,
          unit_price: 6.25,
          is_readonly: true,
        },
      },
    });
    const putSpy = vi.spyOn(axios, 'put').mockResolvedValue({
      data: {
        guano_type_price: {
          id: 61,
          guano_type_id: 8,
          module: 'production',
          category_ids: [2],
          date_start: '2026-02-01',
          date_end: null,
          unit_price: 7.0,
          is_readonly: false,
        },
      },
    });
    const deleteSpy = vi.spyOn(axios, 'delete').mockResolvedValue({ data: { message: 'deleted' } });

    await store.fetchPrices();
    expect(getSpy).toHaveBeenCalledWith('/api/guano-type-prices', undefined);
    expect(store.prices).toHaveLength(1);

    await store.addPrice({ guano_type_id: 8, module: 'production', category_ids: [2], date_start: '2026-02-01', unit_price: 6.25, is_readonly: true });
    expect(postSpy).toHaveBeenCalledWith('/api/guano-type-prices', expect.objectContaining({ guano_type_id: 8, unit_price: 6.25 }));
    expect(store.resolveUnitPrice(8, 'production', 2, '2026-03-01')).toBe(6.25);

    await store.updatePrice(61, { unit_price: 7.0, is_readonly: false });
    expect(putSpy).toHaveBeenCalledWith('/api/guano-type-prices/61', expect.objectContaining({ unit_price: 7.0 }));
    expect(store.resolveUnitPrice(8, 'production', 2, '2026-03-01')).toBe(7.0);

    await store.deletePrice(61);
    expect(deleteSpy).toHaveBeenCalledWith('/api/guano-type-prices/61');
    expect(store.resolveUnitPrice(8, 'production', 2, '2026-03-01')).toBeNull();
  });

  it('hydrates guano_type_prices via Auth.init_local_store and registers GuanoTypePrice in KPI permission map', () => {
    const auth = useAuth();
    const guanoStore = useGuanoType();

    auth.init_local_store({
      data: {
        suppliers: [],
        ships: [],
        fish_types: [],
        fish_families: [],
        package_types: [],
        guano_types: [{ id: 14, name_en: 'Fish Meal', name_fr: 'Farine de poisson' }],
        guano_type_prices: [
          {
            id: 88,
            guano_type_id: 14,
            module: 'charge',
            category_ids: null,
            date_start: '2026-01-01',
            date_end: null,
            unit_price: 7.5,
            is_readonly: false,
          },
          {
            id: 89,
            guano_type_id: 14,
            module: 'shipping',
            category_ids: [3],
            date_start: '2026-01-01',
            date_end: null,
            unit_price: 16.0,
            is_readonly: true,
          },
        ],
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

    expect(guanoStore.pricesLoaded).toBe(true);
    expect(guanoStore.resolveUnitPrice(14, 'charge', null, '2026-06-01')).toBe(7.5);
    expect(guanoStore.resolveUnitPrice(14, 'shipping', 3, '2026-06-01')).toBe(16.0);
    expect(guanoStore.resolvePriceRule(14, 'shipping', 3, '2026-06-01')?.is_readonly).toBe(true);
    expect(guanoStore.getPricesForGuano(14)).toHaveLength(2);

    const kpiAuthCharge = { user: { is_active: true, role: { permissions: ['dashboard.view', 'charges.view'] } } };
    const kpiAuthProd = { user: { is_active: true, role: { permissions: ['dashboard.view', 'production.view'] } } };
    const kpiAuthShip = { user: { is_active: true, role: { permissions: ['dashboard.view', 'shippings.view'] } } };
    const kpiAuthWh = { user: { is_active: true, role: { permissions: ['dashboard.view', 'warehouses.view'] } } };
    const kpiAuthNone = { user: { is_active: true, role: { permissions: ['dashboard.view'] } } };

    expect(isRelevantKpiModelEvent('GuanoTypePrice', kpiAuthCharge)).toBe(true);
    expect(isRelevantKpiModelEvent('GuanoTypePrice', kpiAuthProd)).toBe(true);
    expect(isRelevantKpiModelEvent('GuanoTypePrice', kpiAuthShip)).toBe(true);
    expect(isRelevantKpiModelEvent('GuanoTypePrice', kpiAuthWh)).toBe(true);
    expect(isRelevantKpiModelEvent('GuanoTypePrice', kpiAuthNone)).toBe(false);
  });

  it('wires GuanoTypePrice WebSocket updates through OnlineUsers and Warehouse stores', () => {
    const onlineUsers = useOnlineUsers();
    const guanoStore = useGuanoType();
    const whStore = useWarehouse();

    whStore.initSync();
    const beforeHub = whStore.hubVersion;
    const beforeLot = whStore.lotVersion;

    onlineUsers.updateLocalStore({
      model: 'GuanoTypePrice',
      action: 'created',
      record_id: 95,
      record_data: {
        id: 95,
        guano_type_id: 5,
        module: 'production',
        category_ids: [2],
        date_start: '2026-02-01',
        date_end: null,
        unit_price: 19.5,
        is_readonly: true,
      },
    });

    expect(guanoStore.resolveUnitPrice(5, 'production', 2, '2026-03-01')).toBe(19.5);
    expect(guanoStore.resolvePriceRule(5, 'production', 2, '2026-03-01')?.is_readonly).toBe(true);

    mitt.emit('model-changed', {
      model: 'GuanoTypePrice',
      action: 'updated',
      record_id: 95,
      record_data: {
        id: 95,
        guano_type_id: 5,
        module: 'production',
        category_ids: [2],
        date_start: '2026-02-01',
        date_end: null,
        unit_price: 20.25,
        is_readonly: true,
      },
    });

    expect(whStore.hubVersion).toBe(beforeHub + 1);
    expect(whStore.lotVersion).toBe(beforeLot + 1);
  });
});
