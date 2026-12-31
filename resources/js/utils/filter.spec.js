import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { ref, reactive, readonly } from 'vue';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';
import {
  sanitizeWorkerPayload,
  filterWorkerFn,
  createListWorker,
  extractColumnOptions,
  extractAdvFilterOptions,
  filterDetailsByAdvFilter,
  getDetailMatchKey,
  filterDetailsForItem,
  computeDetailTotalsForItems,
} from './filter.js';
import {
  filterDetailsByAdvFilter as listWorkerFilterDetailsByAdvFilter,
  getDetailMatchKey as listWorkerGetDetailMatchKey,
  filterDetailsForItem as listWorkerFilterDetailsForItem,
  computeDetailTotalsForItems as listWorkerComputeDetailTotalsForItems,
} from './listDataWorker.js';
import { useFishProcessType } from '../stores/FishProcessType.js';
import {
  gqlGetCharges,
  gqlGetProductions,
  gqlGetShippings,
} from '../services/appGraphql.js';

const originalWorker = globalThis.Worker;
const originalCreateObjectURL = globalThis.URL?.createObjectURL;
const originalRevokeObjectURL = globalThis.URL?.revokeObjectURL;

afterEach(() => {
  if (originalWorker === undefined) {
    delete globalThis.Worker;
  } else {
    globalThis.Worker = originalWorker;
  }
  if (globalThis.URL) {
    if (originalCreateObjectURL) globalThis.URL.createObjectURL = originalCreateObjectURL;
    else delete globalThis.URL.createObjectURL;
    if (originalRevokeObjectURL) globalThis.URL.revokeObjectURL = originalRevokeObjectURL;
    else delete globalThis.URL.revokeObjectURL;
  }
  vi.restoreAllMocks();
});

const baseLookups = {
  cats: [
    { id: 10, name: 'Reception', name_en: 'Reception', name_fr: 'Réception' },
    { id: 20, name: 'Export', name_en: 'Export', name_fr: 'Export' },
  ],
  fishFamilies: [
    { id: 1, name: 'Pelagic', name_en: 'Pelagic', name_fr: 'Pélagique' },
    { id: 2, name: 'Cephalopod', name_en: 'Cephalopod', name_fr: 'Céphalopode' },
  ],
  fishProcessTypes: [
    { id: 1, name: 'Entier', productivity_color: '#1E88E5' },
    { id: 2, name: 'HGT', productivity_color: '#43A047' },
    { id: 3, name: 'Filet', productivity_color: '#FB8C00' },
    { id: 4, name: 'HG', productivity_color: '#8E24AA' },
  ],
  fishTypes: [
    {
      id: 101,
      name: 'Sardine Entier',
      name_en: 'Sardine Whole',
      name_fr: 'Sardine Entier',
      fish_family_id: 1,
      type: 'fresh',
      fish_process_type_id: 1,
      scientific_name: 'Sardina pilchardus',
    },
    {
      id: 102,
      name: 'Mackerel HGT',
      name_en: 'Mackerel HGT',
      name_fr: 'Maquereau HGT',
      fish_family_id: 1,
      type: 'frozen',
      fish_process_type_id: 2,
      scientific_name: 'Scomber scombrus',
    },
    {
      id: 103,
      name: 'Octopus Filet',
      name_en: 'Octopus Fillet',
      name_fr: 'Poulpe Filet',
      fish_family_id: 2,
      type: 'frozen',
      fish_process_type_id: 3,
      scientific_name: 'Octopus vulgaris',
    },
    {
      id: 104,
      name: 'Tuna HG',
      name_en: 'Tuna HG',
      name_fr: 'Thon HG',
      fish_family_id: 1,
      type: 'frozen',
      fish_process_type_id: 4,
      scientific_name: 'Thunnus thynnus',
    },
  ],
  guanoTypes: [{ id: 201, name: 'Fish Meal', scientific_name: 'Guano A' }],
  packageTypes: [{ id: 301, name: 'Carton 20kg', type_emballage: 'Carton', size: 20 }],
  warehouses: [
    { id: 1, name: 'Chambre 1' },
    { id: 2, name: 'Chambre 2' },
  ],
};

function makeChargeItems() {
  return [
    {
      id: 1,
      date: '2026-03-10',
      charge_category_id: 10,
      total_weight: 1000,
      total_weight_invoice: 980,
      total_price: 5000,
      _is_invoiced: true,
      _suppliers: 'Atlas Fish',
      detail_charges: [
        {
          id: 11,
          warehouse_id: 1,
          stockable_type: 'App\\Models\\FishType',
          stockable_id: 101,
          // Has stockable with fish_process_type_id directly
          stockable: {
            id: 101,
            name: 'Sardine Entier',
            fish_family_id: 1,
            type: 'fresh',
            fish_process_type_id: 1,
            fish_process_type: { id: 1, name: 'Entier', productivity_color: '#1E88E5' },
          },
        },
      ],
    },
    {
      id: 2,
      date: '2026-03-11',
      charge_category_id: 10,
      total_weight: 2000,
      total_weight_invoice: 2000,
      total_price: 14000,
      _is_invoiced: false,
      _suppliers: 'Oceanic',
      detail_charges: [
        {
          id: 12,
          warehouse_id: '2', // string warehouse_id
          stockable_type: 'FishType',
          stockable_id: '102', // string stockable_id
          // Bug regression: stockable has fish_family_id but NO fish_process_type_id -> must fall back to ftLookup!
          stockable: {
            id: '102',
            name: 'Mackerel HGT',
            fish_family_id: '1',
            type: 'frozen',
          },
        },
      ],
    },
    {
      id: 3,
      date: '2026-04-02',
      charge_category_id: 20,
      total_weight: 500,
      total_weight_invoice: 500,
      total_price: 8000,
      _is_invoiced: true,
      _suppliers: 'Cephalo Co',
      detail_charges: [
        {
          id: 13,
          warehouse_id: 2,
          stockable_type: 'App\\Models\\FishType',
          stockable_id: 103,
          // Only nested stockable.fish_process_type.id (string) present, no fish_process_type_id scalar
          stockable: {
            id: 103,
            name: 'Octopus Filet',
            fish_family_id: 2,
            type: 'frozen',
            fish_process_type: { id: '3', name: 'Filet', productivity_color: '#FB8C00' },
          },
        },
        {
          id: 14,
          warehouse_id: 2,
          stockable_type: 'App\\Models\\GuanoType',
          stockable_id: 201,
          stockable: { id: 201, name: 'Fish Meal' },
        },
      ],
    },
    {
      id: 4,
      date: '2026-04-05',
      charge_category_id: 20,
      total_weight: 300,
      total_weight_invoice: 300,
      total_price: 1200,
      _is_invoiced: false,
      _suppliers: 'Guano & Carton Ltd',
      detail_charges: [
        {
          id: 15,
          warehouse_id: 1,
          stockable_type: 'GuanoType',
          stockable_id: 201,
          stockable: { id: 201, name: 'Fish Meal' },
        },
        {
          id: 16,
          warehouse_id: 1,
          stockable_type: 'PackageType',
          stockable_id: 301,
          stockable: { id: 301, name: 'Carton 20kg' },
        },
        {
          id: 17,
          warehouse_id: 1,
          stockable_type: null,
          stockable_id: null,
          stockable: null,
          article_description: 'Ice blocks manual text',
        },
      ],
    },
  ];
}

function makeProductionItems() {
  return [
    {
      id: 101,
      date: '2026-03-15',
      production_category_id: 10,
      production_type: 'frozen',
      total_weight: 1500,
      total_price: 9000,
      total_secondary_packaging_cost: 250,
      _is_invoiced: true,
      detail_productions: [
        {
          id: 1001,
          warehouse_id: 1,
          stockable_type: 'App\\Models\\FishType',
          stockable_id: 102,
          stockable: {
            id: 102,
            name: 'Mackerel HGT',
            fish_family_id: 1,
            type: 'frozen',
            fish_process_type_id: '2',
            fish_process_type: { id: 2, name: 'HGT' },
          },
        },
      ],
    },
    {
      id: 102,
      date: '2026-03-16',
      production_category_id: 20,
      production_type: 'guano',
      total_weight: 600,
      total_price: 1800,
      total_secondary_packaging_cost: 0,
      _is_invoiced: false,
      detail_productions: [
        {
          id: 1002,
          warehouse_id: 2,
          stockable_type: 'App\\Models\\GuanoType',
          stockable_id: 201,
          stockable: { id: 201, name: 'Fish Meal' },
        },
      ],
    },
    {
      id: 103,
      date: '2026-04-01',
      production_category_id: 10,
      production_type: 'frozen',
      total_weight: 900,
      total_price: 11000,
      total_secondary_packaging_cost: 120,
      _is_invoiced: false,
      detail_productions: [
        {
          id: 1003,
          warehouse_id: 2,
          stockable_type: 'FishType',
          stockable_id: 103,
          stockable: null, // Pure ftLookup fallback
        },
      ],
    },
  ];
}

function makeShippingItems() {
  return [
    {
      id: 201,
      date: '2026-05-01',
      shipping_category_id: 20,
      total_weight: 4000,
      total_price: 32000,
      _is_invoiced: true,
      _clients: 'EuroFish SA',
      detail_shippings: [
        {
          id: 2001,
          warehouse_id: 1,
          stockable_type: 'App\\Models\\FishType',
          stockable_id: 101,
          stockable: {
            id: 101,
            name: 'Sardine Entier',
            fish_family_id: 1,
            type: 'fresh',
            fish_process_type_id: 1,
          },
        },
      ],
    },
    {
      id: 202,
      date: '2026-05-02',
      shipping_category_id: 20,
      total_weight: 2500,
      total_price: 21000,
      _is_invoiced: false,
      _clients: 'Nordic Sea',
      detail_shippings: [
        {
          id: 2002,
          warehouse_id: 2,
          stockable_type: 'FishType',
          stockable_id: 104,
          stockable: {
            id: 104,
            name: 'Tuna HG',
            fish_family_id: 1,
            type: 'frozen',
            fish_process_type: { id: 4, name: 'HG' },
          },
        },
      ],
    },
    {
      id: 203,
      date: '2026-05-03',
      shipping_category_id: 10,
      total_weight: 100,
      total_price: 400,
      _is_invoiced: false,
      _clients: 'Pack Co',
      detail_shippings: [
        {
          id: 2003,
          warehouse_id: 1,
          stockable_type: 'PackageType',
          stockable_id: 301,
          stockable: { id: 301, name: 'Carton 20kg' },
        },
      ],
    },
  ];
}

describe('filterWorkerFn (pure — charge, production, shipping)', () => {
  it('filters charges by single and multi fishProcessTypes with numeric & string IDs, ftLookup fallback, nested fish_process_type.id, and excludes non-fish rows', () => {
    // Single numeric ID (2 = HGT) — tests ftLookup fallback when stockable has fish_family_id but no fish_process_type_id AND string stockable_id "102"
    const resSingle = filterWorkerFn({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      chartMode: 'daily',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(resSingle.filteredIds).toEqual([2]);
    expect(resSingle.totals.totalWeight).toBe(2000);
    expect(resSingle.totals.totalWeightInvoice).toBe(2000);
    expect(resSingle.totals.totalPrice).toBe(14000);
    expect(resSingle.totals.totalNotInvoiced).toBe(1);
    expect(resSingle.totals.totalInvoiced).toBe(0);
    expect(resSingle.categoryStats).toEqual([
      { id: 10, name: 'Reception', weight: 2000, weightInvoice: 2000, price: 14000, count: 1 },
    ]);
    expect(resSingle.chartBuckets).toEqual({
      '2026-03-11': { w: 2000, p: 14000 },
    });

    // Multi string IDs (["1", "3"] = Entier + Filet) — includes mixed FishType+GuanoType row #3, excludes pure Guano/Package/null row #4
    const resMulti = filterWorkerFn({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      chartMode: 'monthly',
      advFilter: { fishProcessTypes: ['1', '3'] },
    });
    expect(resMulti.filteredIds).toEqual([1, 3]);
    expect(resMulti.totals.totalWeight).toBe(1500);
    expect(resMulti.totals.totalWeightInvoice).toBe(1480);
    expect(resMulti.totals.totalPrice).toBe(13000);
    expect(resMulti.totals.totalInvoiced).toBe(2);
    expect(resMulti.totals.totalInvoiceWeight).toBe(1500);
    expect(resMulti.totals.totalInvoicePrice).toBe(13000);
    expect(resMulti.categoryStats).toHaveLength(2);
    expect(resMulti.chartBuckets).toEqual({
      '2026-03': { w: 1000, p: 5000 },
      '2026-04': { w: 500, p: 8000 },
    });
  });

  it('filters productions by fishProcessTypes (string & numeric, stockable vs ftLookup) and recalculates totals/categoryStats/chartBuckets', () => {
    const res = filterWorkerFn({
      ...baseLookups,
      items: makeProductionItems(),
      moduleType: 'production',
      langCode: 'fr',
      chartMode: 'monthly',
      advFilter: { fishProcessTypes: ['2', 3] },
    });

    expect(res.filteredIds).toEqual([101, 103]);
    expect(res.totals.totalWeight).toBe(2400);
    expect(res.totals.totalPrice).toBe(20000);
    expect(res.totals.totalSecondaryPackagingCost).toBe(370);
    expect(res.totals.totalInvoiced).toBe(1);
    expect(res.totals.totalNotInvoiced).toBe(1);
    expect(res.totals.totalInvoiceWeight).toBe(1500);
    expect(res.totals.totalInvoicePrice).toBe(9000);
    expect(res.categoryStats).toEqual([
      {
        id: 10,
        name: 'Réception',
        weight: 2400,
        price: 20000,
        invoiceWeight: 1500,
        invoicePrice: 9000,
        count: 2,
      },
    ]);
    expect(res.chartBuckets).toEqual({
      '2026-03': { w: 1500, p: 9000 },
      '2026-04': { w: 900, p: 11000 },
    });
  });

  it('filters shippings by fishProcessTypes (including nested stockable.fish_process_type.id) and excludes non-fish rows', () => {
    const res = filterWorkerFn({
      ...baseLookups,
      items: makeShippingItems(),
      moduleType: 'shipping',
      langCode: 'en',
      chartMode: 'yearly',
      advFilter: { fishProcessTypes: ['4'] },
    });

    expect(res.filteredIds).toEqual([202]);
    expect(res.totals.totalWeight).toBe(2500);
    expect(res.totals.totalPrice).toBe(21000);
    expect(res.categoryStats).toEqual([
      { id: 20, name: 'Export', weight: 2500, price: 21000, count: 1 },
    ]);
    expect(res.chartBuckets).toEqual({
      '2026': { w: 2500, p: 21000 },
    });
  });

  it('cascades advFilterOptions across warehouses, fishFamilies, fishFreshFrozen, and fishProcessTypes while preserving selected IDs with count 0', () => {
    // Filter to Warehouse 1 ONLY (which has only Sardine Entier: family 1, fresh, processType 1)
    // while processType 2 (HGT) is STILL selected -> must be preserved with count: 0 and real label 'HGT'!
    const payload = {
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      advFilter: {
        warehouses: ['1'],
        fishFamilies: [1],
        fishFreshFrozen: ['fresh'],
        fishProcessTypes: [2],
      },
    };

    const res = filterWorkerFn(payload);
    // No detail in Warehouse 1 has processType 2 -> filteredIds is []
    expect(res.filteredIds).toEqual([]);

    // Warehouse 1 cascading: only Pelagic (1) family, only fresh state, only Entier (1) non-zero + preserved HGT (2) with count 0!
    expect(res.advFilterOptions.fishFamilies.map((o) => ({ v: o.value, c: o.count }))).toEqual([
      { v: 1, c: 1 },
    ]);
    expect(res.advFilterOptions.fishFreshFrozen.map((o) => ({ v: o.value, c: o.count }))).toEqual([
      { v: 'fresh', c: 1 },
    ]);
    expect(res.advFilterOptions.fishProcessTypes).toEqual([
      { value: 1, title: 'Entier (1)', rawTitle: 'Entier', count: 1 },
      { value: 2, title: 'HGT (0)', rawTitle: 'HGT', count: 0 },
    ]);
    // Because fishProcessTypes=[2] is active, no fishTypes in Warehouse 1 match -> []
    expect(res.advFilterOptions.fishTypes).toEqual([]);

    // Verify extractAdvFilterOptions produces identical cascading & preserved 0-count behavior
    const syncAdv = extractAdvFilterOptions(
      makeChargeItems(),
      payload.advFilter,
      baseLookups,
      'en'
    );
    expect(syncAdv.fishFamilies).toEqual(res.advFilterOptions.fishFamilies);
    expect(syncAdv.fishFreshFrozen).toEqual(res.advFilterOptions.fishFreshFrozen);
    expect(syncAdv.fishProcessTypes).toEqual(res.advFilterOptions.fishProcessTypes);
    expect(syncAdv.fishTypes).toEqual(res.advFilterOptions.fishTypes);

    // Even on empty items array, selected fishProcessTypes remain preserved with count: 0 and resolved name
    const emptyRes = filterWorkerFn({
      ...baseLookups,
      items: [],
      moduleType: 'charge',
      advFilter: { fishProcessTypes: ['3'] },
    });
    expect(emptyRes.advFilterOptions.fishProcessTypes).toEqual([
      { value: 3, title: 'Filet (0)', rawTitle: 'Filet', count: 0 },
    ]);
  });

  it('matches fish process type names via searchQuery across charge, production, and shipping modes', () => {
    const chargeSearch = filterWorkerFn({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      searchQuery: 'filet',
    });
    expect(chargeSearch.filteredIds).toEqual([3]);

    // Production item 103 has stockable: null -> processTypeName resolved via ftLookup + procLookup ('Filet')
    const prodSearch = filterWorkerFn({
      ...baseLookups,
      items: makeProductionItems(),
      moduleType: 'production',
      searchQuery: '  FILET ',
    });
    expect(prodSearch.filteredIds).toEqual([103]);

    // Shipping item 201 has fish_process_type_id: 1 (no nested fish_process_type object) -> matched via procLookup ('Entier')
    const shipSearch = filterWorkerFn({
      ...baseLookups,
      items: makeShippingItems(),
      moduleType: 'shipping',
      searchQuery: 'entier',
    });
    expect(shipSearch.filteredIds).toEqual([201]);
  });

  it('serializes filterWorkerFn with zero external closures (Blob Web Worker compatible)', () => {
    const isolated = new Function(`return (${filterWorkerFn.toString()})`)();
    const res = isolated({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      advFilter: { warehouses: [2], fishProcessTypes: ['2', 3] },
    });

    expect(res.filteredIds).toEqual([2, 3]);
    expect(res.totals.totalWeight).toBe(2500);
    expect(res.advFilterOptions.fishProcessTypes.map((o) => o.value).sort()).toEqual([2, 3]);
  });
});

describe('sanitizeWorkerPayload', () => {
  it('deeply unwraps nested Vue 3 reactive/ref/readonly Proxies, strips functions/symbols/internals, and passes structuredClone with zero DataCloneError', () => {
    const sym = Symbol('meta');
    const nestedReactive = reactive({
      moduleType: 'charge',
      searchQuery: ref('HGT'),
      advFilter: reactive({
        warehouses: reactive([1, 2]),
        fishProcessTypes: reactive([2, '3']),
        helperFn: () => 'strip-me',
      }),
      colFilters: reactive({
        date: reactive(['2026-03-11']),
      }),
      colSorts: reactive([reactive({ key: 'date', dir: 'desc' })]),
      items: reactive([
        reactive({
          id: 2,
          date: '2026-03-11',
          createdAtDate: new Date('2026-03-11T00:00:00Z'),
          [sym]: 'ignored-symbol',
          __v_internal_flag: true,
          compute: () => 42,
          detail_charges: reactive([
            readonly(
              reactive({
                id: 12,
                warehouse_id: 2,
                stockable_type: 'FishType',
                stockable_id: 102,
                stockable: reactive({
                  id: 102,
                  fish_process_type_id: 2,
                  fish_process_type: reactive({ id: 2, name: 'HGT' }),
                }),
              })
            ),
          ]),
        }),
      ]),
      fishProcessTypes: reactive([reactive({ id: 2, name: 'HGT' })]),
    });

    // Confirm raw Vue Proxy actually fails native structuredClone (reproduces real browser DataCloneError)
    expect(() => structuredClone(nestedReactive)).toThrow();

    // Sanitized payload MUST pass native structuredClone cleanly!
    const sanitized = sanitizeWorkerPayload(nestedReactive);
    let cloned;
    expect(() => {
      cloned = structuredClone(sanitized);
    }).not.toThrow();

    expect(cloned.searchQuery).toBe('HGT');
    expect(cloned.advFilter.fishProcessTypes).toEqual([2, '3']);
    expect(cloned.advFilter.helperFn).toBeUndefined();
    expect(cloned.items[0].compute).toBeUndefined();
    expect(cloned.items[0].__v_internal_flag).toBeUndefined();
    expect(cloned.items[0].createdAtDate).toBeInstanceOf(Date);
    expect(cloned.items[0].detail_charges[0].stockable.fish_process_type.name).toBe('HGT');
  });

  it('handles circular references safely without stack overflow', () => {
    const a = reactive({ id: 1, name: 'Loop' });
    a.self = a;
    const sanitized = sanitizeWorkerPayload(a);
    expect(sanitized.id).toBe(1);
    expect(sanitized.self).toBe(sanitized);
    expect(() => structuredClone(sanitized)).not.toThrow();
  });
});

describe('createListWorker (MockWorker off-main-thread, cancellation, terminate, CSP fallback)', () => {
  it('executes off-main-thread via MockWorker with structuredClone verification on reactive Vue payloads', async () => {
    const postedWorkers = [];
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-list-worker');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class MockWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
        this.terminated = false;
        this.lastPayload = null;
        postedWorkers.push(this);
      }
      postMessage(msg) {
        // Real browser Worker.postMessage runs structuredClone; throws DataCloneError on raw Vue Proxies!
        const cloned = structuredClone(msg);
        this.lastPayload = cloned[0][0];
      }
      terminate() {
        this.terminated = true;
      }
    };

    const worker = createListWorker({ window: globalThis });
    const reactivePayload = reactive({
      ...baseLookups,
      items: reactive(makeChargeItems()),
      moduleType: 'charge',
      advFilter: reactive({ fishProcessTypes: reactive([2]) }),
    });

    const promise = worker.run(reactivePayload);
    expect(worker.isRunning.value).toBe(true);
    expect(worker.status.value).toBe('RUNNING');
    expect(postedWorkers).toHaveLength(1);

    const w0 = postedWorkers[0];
    const workerComputed = filterWorkerFn(w0.lastPayload);
    w0.onmessage({ data: ['SUCCESS', workerComputed] });

    const res = await promise;
    expect(res.filteredIds).toEqual([2]);
    expect(worker.isRunning.value).toBe(false);
    expect(worker.status.value).toBe('SUCCESS');
  });

  it('terminates stale worker on rapid back-to-back run() calls and returns null WITHOUT running sync fallback on cancelled calls', async () => {
    const postedWorkers = [];
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-list-worker');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class MockWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
        this.terminated = false;
        this.lastPayload = null;
        postedWorkers.push(this);
      }
      postMessage(msg) {
        const cloned = structuredClone(msg);
        this.lastPayload = cloned[0][0];
      }
      terminate() {
        this.terminated = true;
      }
    };

    const worker = createListWorker({ window: globalThis });

    const p1 = worker.run({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [1] },
    });
    const w1 = postedWorkers[0];
    expect(worker.isRunning.value).toBe(true);

    // Rapid second call supersedes p1 before w1 responds
    const p2 = worker.run({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [3] },
    });
    const w2 = postedWorkers[1];

    expect(w1.terminated).toBe(true);
    expect(await p1).toBeNull();
    expect(worker.isRunning.value).toBe(true);

    // Even if stale w1 emits late onerror or onmessage, it is ignored cleanly
    w1.onerror?.({ preventDefault() {} });
    w1.onmessage?.({ data: ['SUCCESS', { filteredIds: [999] }] });

    // w2 completes with fresh result
    const freshRes = filterWorkerFn(w2.lastPayload);
    w2.onmessage({ data: ['SUCCESS', freshRes] });

    const res2 = await p2;
    expect(res2.filteredIds).toEqual([3]);
    expect(worker.isRunning.value).toBe(false);
  });

  it('never executes synchronous fallback on cancelled calls even when terminate() triggers worker onerror', async () => {
    const postedWorkers = [];
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-reject-on-terminate');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class RejectOnTerminateWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
        this.terminated = false;
        this.lastPayload = null;
        postedWorkers.push(this);
      }
      postMessage(msg) {
        this.lastPayload = structuredClone(msg)[0][0];
      }
      terminate() {
        if (this.terminated) return;
        this.terminated = true;
        // Simulate browser delivering an async worker error on termination — MUST NOT fall back synchronously!
        queueMicrotask(() => {
          this.onerror?.({ preventDefault() {}, message: 'Worker terminated' });
        });
      }
    };

    const worker = createListWorker({ window: globalThis });
    const p1 = worker.run({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [1] },
    });

    const p2 = worker.run({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
    });

    expect(postedWorkers[0].terminated).toBe(true);
    // If sync fallback had erroneously fired on p1's catch, p1 would have resolved to { filteredIds: [1] } instead of null!
    expect(await p1).toBeNull();

    const w2 = postedWorkers[1];
    w2.onmessage({ data: ['SUCCESS', filterWorkerFn(w2.lastPayload)] });
    const res2 = await p2;
    expect(res2.filteredIds).toEqual([2]);
    expect(worker.isRunning.value).toBe(false);
  });

  it('cancels superseded debounced run() calls and resolves them to null', async () => {
    delete globalThis.Worker;
    const worker = createListWorker({ window: globalThis });

    const p1 = worker.run(
      {
        ...baseLookups,
        items: makeChargeItems(),
        moduleType: 'charge',
        advFilter: { fishProcessTypes: [1] },
      },
      50
    );
    const p2 = worker.run(
      {
        ...baseLookups,
        items: makeChargeItems(),
        moduleType: 'charge',
        advFilter: { fishProcessTypes: [2] },
      },
      10
    );

    const [res1, res2] = await Promise.all([p1, p2]);
    expect(res1).toBeNull();
    expect(res2.filteredIds).toEqual([2]);
    expect(worker.isRunning.value).toBe(false);
  });

  it('invalidates in-flight runs when terminate() is called and returns null without sync fallback', async () => {
    const postedWorkers = [];
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-list-worker');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class MockWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
        this.terminated = false;
        postedWorkers.push(this);
      }
      postMessage(msg) {
        this.lastPayload = structuredClone(msg)[0][0];
      }
      terminate() {
        this.terminated = true;
      }
    };

    const worker = createListWorker({ window: globalThis });
    const p1 = worker.run({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [1] },
    });

    expect(worker.isRunning.value).toBe(true);
    worker.terminate();

    expect(postedWorkers[0].terminated).toBe(true);
    expect(await p1).toBeNull();
    expect(worker.isRunning.value).toBe(false);
  });

  it('falls back cleanly to synchronous filterWorkerFn when Worker is CSP-blocked, errors while active, or unavailable (SSR)', async () => {
    // 1. CSP-blocked Worker constructor throws
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-blocked');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class BlockedWorker {
      constructor() {
        throw new Error('CSP blocked Worker');
      }
    };

    const worker = createListWorker({ window: globalThis });
    const blockedRes = await worker.run({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(blockedRes.filteredIds).toEqual([2]);
    expect(worker.isRunning.value).toBe(false);

    // 2. Worker runtime onerror while seq === runSeq -> sync fallback
    globalThis.Worker = class ErroringWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
      }
      postMessage() {
        queueMicrotask(() => {
          this.onerror?.({ preventDefault() {}, message: 'Worker crashed' });
        });
      }
      terminate() {}
    };
    const errRes = await worker.run({
      ...baseLookups,
      items: makeChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [1] },
    });
    expect(errRes.filteredIds).toEqual([1]);
    expect(worker.isRunning.value).toBe(false);

    // 3. typeof Worker === 'undefined' (SSR / Node) -> sync execution
    delete globalThis.Worker;
    const ssrWorker = createListWorker({ window: globalThis });
    const ssrRes = await ssrWorker.execute({
      ...baseLookups,
      items: makeShippingItems(),
      moduleType: 'shipping',
      advFilter: { fishProcessTypes: [4] },
    });
    expect(ssrRes.filteredIds).toEqual([202]);
    expect(ssrWorker.isRunning.value).toBe(false);
  });
});

describe('useFishProcessType Pinia store', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it('supports updateFishProcessType in-place (by Number(id)) and append, plus backwards-compatible add/delete', () => {
    const store = useFishProcessType();
    store.addFishProcessType({ id: 1, name: 'Entier', productivity_color: '#1E88E5' });
    store.addFishProcessType({ id: 2, name: 'HGT', productivity_color: '#43A047' });
    expect(store.getList).toHaveLength(2);

    // Update existing using string ID "2"
    store.updateFishProcessType({ id: '2', name: 'HGT Premium', productivity_color: '#00897B' });
    expect(store.list).toHaveLength(2);
    expect(store.list[1].name).toBe('HGT Premium');
    expect(store.list[1].productivity_color).toBe('#00897B');

    // Append when ID not found
    store.updateFishProcessType({ id: 3, name: 'Filet', productivity_color: '#FB8C00' });
    expect(store.list).toHaveLength(3);

    // Backwards-compatible delete
    store.deleteFishProcessType({ id: 1 });
    expect(store.list.map((i) => Number(i.id))).toEqual([2, 3]);
  });

  it('deduplicates concurrent ensureLoaded() calls, skips fetch when list is populated, and handles errors without throwing', async () => {
    const store = useFishProcessType();

    let resolveReq;
    const getSpy = vi.spyOn(axios, 'get').mockImplementation(
      () =>
        new Promise((resolve) => {
          resolveReq = resolve;
        })
    );

    const p1 = store.ensureLoaded();
    const p2 = store.ensureLoaded();
    expect(getSpy).toHaveBeenCalledTimes(1);
    expect(getSpy).toHaveBeenCalledWith('/api/fish-process-types');

    resolveReq({
      data: {
        fish_process_types: [
          { id: 1, name: 'Entier' },
          { id: 2, name: 'HGT' },
        ],
      },
    });

    const [r1, r2] = await Promise.all([p1, p2]);
    expect(r1).toHaveLength(2);
    expect(r2).toHaveLength(2);
    expect(store.list).toHaveLength(2);

    // Already populated -> no additional network call
    const r3 = await store.ensureLoaded();
    expect(r3).toHaveLength(2);
    expect(getSpy).toHaveBeenCalledTimes(1);

    // Error handling when empty -> resolves gracefully without unhandled rejection
    const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {});
    store.list = [];
    getSpy.mockRejectedValueOnce(new Error('Network error'));
    const failedRes = await store.ensureLoaded();
    expect(failedRes).toEqual([]);
    expect(store.loading).toBe(false);
    expect(warnSpy).toHaveBeenCalled();
  });
});

describe('appGraphql fish_process_type selection & variable support', () => {
  it('requests fish_family_id, fish_process_type_id, fish_process_type and forwards normalized fish_process_type_ids on charges, productions, and shippings', async () => {
    const postSpy = vi.spyOn(axios, 'post').mockImplementation(async (_url, body) => {
      if (body.query.includes('GetCharges')) return { data: { data: { charges: [{ id: 1 }] } } };
      if (body.query.includes('GetProductions')) return { data: { data: { productions: [{ id: 2 }] } } };
      if (body.query.includes('GetShippings')) return { data: { data: { shippings: [{ id: 3 }] } } };
      return { data: { data: {} } };
    });

    const charges = await gqlGetCharges({ fish_process_type_ids: ['2', 3, '2'] });
    const productions = await gqlGetProductions({ fish_process_type_ids: [1] });
    const shippings = await gqlGetShippings({});

    expect(charges).toEqual([{ id: 1 }]);
    expect(productions).toEqual([{ id: 2 }]);
    expect(shippings).toEqual([{ id: 3 }]);

    expect(postSpy).toHaveBeenCalledTimes(3);
    for (let i = 0; i < 3; i++) {
      const payload = postSpy.mock.calls[i][1];
      expect(payload.query).toContain('fish_family_id');
      expect(payload.query).toContain('fish_process_type_id');
      expect(payload.query).toContain('fish_process_type { id name productivity_color }');
      expect(payload.query).toContain('$fish_process_type_ids: [Int]');
    }
    expect(postSpy.mock.calls[0][1].variables.fish_process_type_ids).toEqual([2, 3]);
    expect(postSpy.mock.calls[1][1].variables.fish_process_type_ids).toEqual([1]);
    expect(postSpy.mock.calls[2][1].variables.fish_process_type_ids).toBeNull();
  });
});

describe('detail-level filtering (filterWorkerFn + filterDetailsByAdvFilter + getDetailMatchKey)', () => {
  function makeMixedChargeItems() {
    return [
      {
        id: '501', // GraphQL string parent ID
        date: '2026-06-10',
        charge_category_id: 10,
        total_weight: 3000,
        total_weight_invoice: 2950,
        total_price: 25000,
        _is_invoiced: true,
        _suppliers: 'Mixed Charge Supplier',
        detail_charges: [
          {
            id: '101', // GraphQL string ID — Entier
            warehouse_id: 1,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 101,
            weight: 600,
            weight_invoice: 590,
            total_price: 3000,
            nbr_box: 30,
            package_type_id: 301,
            stockable: {
              id: 101,
              name: 'Sardine Entier',
              fish_family_id: 1,
              type: 'fresh',
              fish_process_type_id: 1,
              fish_process_type: { id: 1, name: 'Entier' },
            },
          },
          {
            id: 102, // REST numeric ID — HGT via ftLookup fallback (stockable omits fish_process_type_id)
            warehouse_id: '2',
            stockable_type: 'FishType',
            stockable_id: '102',
            weight: 800,
            weight_invoice: 780,
            total_price: 7200,
            nbr_box: 40,
            package_type_id: 301,
            stockable: {
              id: '102',
              name: 'Mackerel HGT',
              fish_family_id: '1',
              type: 'frozen',
            },
          },
          {
            id: '103', // GraphQL string ID — Filet via nested stockable.fish_process_type.id
            warehouse_id: 2,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 103,
            weight: 450,
            weight_invoice: 440,
            total_price: 6750,
            nbr_box: 22,
            package_type_id: null,
            stockable: {
              id: 103,
              name: 'Octopus Filet',
              fish_family_id: 2,
              type: 'frozen',
              fish_process_type: { id: '3', name: 'Filet' },
            },
          },
          {
            id: 104,
            warehouse_id: 2,
            stockable_type: 'App\\Models\\GuanoType',
            stockable_id: 201,
            weight: 500,
            weight_invoice: 500,
            total_price: 2500,
            nbr_box: 10,
            stockable: { id: 201, name: 'Fish Meal' },
          },
          {
            id: 105,
            warehouse_id: 1,
            stockable_type: 'PackageType',
            stockable_id: 301,
            weight: 150,
            weight_invoice: 140,
            total_price: 1550,
            nbr_box: 100,
            stockable: { id: 301, name: 'Carton 20kg' },
          },
          {
            id: 106,
            warehouse_id: 1,
            stockable_type: null,
            stockable_id: null,
            stockable: null,
            article_description: 'Manual Ice Service',
            weight: 500,
            weight_invoice: 500,
            total_price: 4000,
            nbr_box: 0,
          },
        ],
      },
      {
        id: 502,
        date: '2026-06-11',
        charge_category_id: 20,
        total_weight: 400,
        total_weight_invoice: 400,
        total_price: 3600,
        _is_invoiced: false,
        _suppliers: 'HGT Only Supplier',
        detail_charges: [
          {
            id: null, // Unsaved / ID-less detail row -> key '__idx_0'
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 102,
            stockable: null, // Pure ftLookup fallback -> HGT (2)
            weight: 400,
            weight_invoice: 390,
            total_price: 3600,
            nbr_box: 20,
          },
          {
            // undefined id -> key '__idx_1'
            warehouse_id: 1,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            stockable: { id: 201, name: 'Fish Meal' },
            weight: 100,
            weight_invoice: 100,
            total_price: 500,
            nbr_box: 5,
          },
        ],
      },
    ];
  }

  function makeMixedProductionItems() {
    return [
      {
        id: 601,
        date: '2026-06-12',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 2200,
        total_price: 19000,
        total_secondary_packaging_cost: 620,
        _is_invoiced: true,
        detail_productions: [
          {
            id: '6001',
            warehouse_id: 1,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 101,
            weight: 500,
            total_price: 2500,
            nbr_box: 25,
            secondary_packaging_cost: 100,
            stockable: { id: 101, fish_family_id: 1, type: 'fresh', fish_process_type_id: 1 },
          },
          {
            id: 6002,
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 102,
            weight: 700,
            total_price: 6300,
            nbr_box: 35,
            secondary_packaging_cost: 210,
            stockable: { id: 102, fish_family_id: 1, type: 'frozen', fish_process_type_id: '2' },
          },
          {
            id: '6003',
            warehouse_id: 2,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 103,
            weight: 400,
            total_price: 6400,
            nbr_box: 20,
            secondary_packaging_cost: 180,
            stockable: null, // Pure ftLookup fallback -> Filet (3)
          },
          {
            id: 6004,
            warehouse_id: 2,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            weight: 300,
            total_price: 1800,
            nbr_box: 12,
            secondary_packaging_cost: 60,
            stockable: { id: 201, name: 'Fish Meal' },
          },
          {
            id: 6005,
            warehouse_id: 1,
            stockable_type: 'PackageType',
            stockable_id: 301,
            weight: 200,
            total_price: 1200,
            nbr_box: 50,
            secondary_packaging_cost: 40,
            stockable: { id: 301, name: 'Carton 20kg' },
          },
          {
            id: 6006,
            warehouse_id: 1,
            stockable_type: null,
            stockable_id: null,
            stockable: null,
            article_description: 'Handling labor',
            weight: 100,
            total_price: 800,
            nbr_box: 0,
            secondary_packaging_cost: 30,
          },
        ],
      },
    ];
  }

  function makeMixedShippingItems() {
    return [
      {
        id: '701',
        date: '2026-06-15',
        shipping_category_id: 20,
        total_weight: 2600,
        total_price: 24500,
        _is_invoiced: false,
        _clients: 'Global Sea Foods',
        detail_shippings: [
          {
            id: '7001',
            warehouse_id: 1,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 101,
            weight: 600,
            total_price: 4200,
            nbr_box: 30,
            stockable: { id: 101, fish_family_id: 1, type: 'fresh', fish_process_type_id: 1 },
          },
          {
            id: '7002',
            warehouse_id: 2,
            stockable_type: 'FishType',
            stockable_id: 102,
            weight: 900,
            total_price: 8100,
            nbr_box: 45,
            stockable: { id: 102, fish_family_id: 1, type: 'frozen', fish_process_type_id: 2 },
          },
          {
            id: 7003,
            warehouse_id: 2,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 103,
            weight: 500,
            total_price: 7500,
            nbr_box: 25,
            stockable: { id: 103, fish_family_id: 2, type: 'frozen', fish_process_type: { id: '3', name: 'Filet' } },
          },
          {
            id: 7004,
            warehouse_id: 2,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            weight: 300,
            total_price: 1800,
            nbr_box: 15,
            stockable: { id: 201, name: 'Fish Meal' },
          },
          {
            id: 7005,
            warehouse_id: 1,
            stockable_type: 'PackageType',
            stockable_id: 301,
            weight: 200,
            total_price: 1900,
            nbr_box: 80,
            stockable: { id: 301, name: 'Carton 20kg' },
          },
          {
            id: 7006,
            warehouse_id: 1,
            stockable_type: null,
            stockable_id: null,
            stockable: null,
            article_description: 'Port documentation fee',
            weight: 100,
            total_price: 1000,
            nbr_box: 0,
          },
        ],
      },
    ];
  }

  it('returns hasDetailFilter=false and null detail maps when unfiltered across charge, production, shipping, and empty lists', () => {
    const scenarios = [
      { moduleType: 'charge', items: makeMixedChargeItems(), advFilter: { fishProcessTypes: [] } },
      { moduleType: 'production', items: makeMixedProductionItems(), advFilter: {} },
      { moduleType: 'shipping', items: makeMixedShippingItems(), advFilter: null },
      { moduleType: 'charge', items: [], advFilter: { fishProcessTypes: [] } },
    ];

    for (const sc of scenarios) {
      const res = filterWorkerFn({
        ...baseLookups,
        items: sc.items,
        moduleType: sc.moduleType,
        langCode: 'en',
        advFilter: sc.advFilter,
      });
      expect(res.hasDetailFilter).toBe(false);
      expect(res.filteredDetailIdsByParent).toBeNull();
      expect(res.filteredDetailStatsByParent).toBeNull();
    }

    // Empty items WITH an active filter still returns consistent object maps
    const emptyActive = filterWorkerFn({
      ...baseLookups,
      items: [],
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(emptyActive.hasDetailFilter).toBe(true);
    expect(emptyActive.filteredDetailIdsByParent).toEqual({});
    expect(emptyActive.filteredDetailStatsByParent).toEqual({});
  });

  it('filters mixed-detail charge, production, and shipping parents by single fishProcessTypes: [2] (HGT) with exact detail IDs, detail stats, and untouched parent totals', () => {
    // 1. Charge
    const chargeRes = filterWorkerFn({
      ...baseLookups,
      items: makeMixedChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(chargeRes.hasDetailFilter).toBe(true);
    expect(chargeRes.filteredIds).toEqual(['501', 502]);
    // Parent-level totals MUST stay unchanged (3000 + 400 = 3400, 2950 + 400 = 3350, 25000 + 3600 = 28600)
    expect(chargeRes.totals.totalWeight).toBe(3400);
    expect(chargeRes.totals.totalWeightInvoice).toBe(3350);
    expect(chargeRes.totals.totalPrice).toBe(28600);
    // Detail-level output: ONLY HGT details ('102' on 501, '__idx_0' on 502)
    expect(chargeRes.filteredDetailIdsByParent).toEqual({
      '501': ['102'],
      '502': ['__idx_0'],
    });
    expect(chargeRes.filteredDetailStatsByParent['501']).toEqual({
      matchedCount: 1,
      totalCount: 6,
      weight: 800,
      weightInvoice: 780,
      price: 7200,
      boxes: 40,
      secondaryPackagingCost: 0,
      isDetailNarrowed: true,
    });
    expect(chargeRes.filteredDetailStatsByParent['502']).toEqual({
      matchedCount: 1,
      totalCount: 2,
      weight: 400,
      weightInvoice: 390,
      price: 3600,
      boxes: 20,
      secondaryPackagingCost: 0,
      isDetailNarrowed: true,
    });

    // 2. Production
    const prodRes = filterWorkerFn({
      ...baseLookups,
      items: makeMixedProductionItems(),
      moduleType: 'production',
      langCode: 'en',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(prodRes.hasDetailFilter).toBe(true);
    expect(prodRes.filteredIds).toEqual([601]);
    expect(prodRes.totals.totalWeight).toBe(2200);
    expect(prodRes.totals.totalSecondaryPackagingCost).toBe(620);
    expect(prodRes.filteredDetailIdsByParent).toEqual({
      '601': ['6002'],
    });
    expect(prodRes.filteredDetailStatsByParent['601']).toEqual({
      matchedCount: 1,
      totalCount: 6,
      weight: 700,
      weightInvoice: 0,
      price: 6300,
      boxes: 35,
      secondaryPackagingCost: 210,
      isDetailNarrowed: true,
    });

    // 3. Shipping
    const shipRes = filterWorkerFn({
      ...baseLookups,
      items: makeMixedShippingItems(),
      moduleType: 'shipping',
      langCode: 'en',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(shipRes.hasDetailFilter).toBe(true);
    expect(shipRes.filteredIds).toEqual(['701']);
    expect(shipRes.totals.totalWeight).toBe(2600);
    expect(shipRes.filteredDetailIdsByParent).toEqual({
      '701': ['7002'],
    });
    expect(shipRes.filteredDetailStatsByParent['701']).toEqual({
      matchedCount: 1,
      totalCount: 6,
      weight: 900,
      weightInvoice: 0,
      price: 8100,
      boxes: 45,
      secondaryPackagingCost: 0,
      isDetailNarrowed: true,
    });
  });

  it('filters mixed-detail parents by multi-select fishProcessTypes (numeric [2, 3] and string ["2", "3"]) with GraphQL string detail IDs and exact summed stats', () => {
    const chargeMultiNum = filterWorkerFn({
      ...baseLookups,
      items: makeMixedChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      advFilter: { fishProcessTypes: [2, 3] },
    });
    const chargeMultiStr = filterWorkerFn({
      ...baseLookups,
      items: makeMixedChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      advFilter: { fishProcessTypes: ['2', '3'] },
    });
    expect(chargeMultiStr.filteredDetailIdsByParent).toEqual(chargeMultiNum.filteredDetailIdsByParent);
    expect(chargeMultiStr.filteredDetailStatsByParent).toEqual(chargeMultiNum.filteredDetailStatsByParent);

    expect(chargeMultiStr.filteredDetailIdsByParent).toEqual({
      '501': ['102', '103'],
      '502': ['__idx_0'],
    });
    expect(chargeMultiStr.filteredDetailStatsByParent['501']).toEqual({
      matchedCount: 2,
      totalCount: 6,
      weight: 1250, // 800 + 450
      weightInvoice: 1220, // 780 + 440
      price: 13950, // 7200 + 6750
      boxes: 62, // 40 + 22
      secondaryPackagingCost: 0,
      isDetailNarrowed: true,
    });

    // Production multi-select string IDs
    const prodMulti = filterWorkerFn({
      ...baseLookups,
      items: makeMixedProductionItems(),
      moduleType: 'production',
      advFilter: { fishProcessTypes: ['2', '3'] },
    });
    expect(prodMulti.filteredDetailIdsByParent).toEqual({
      '601': ['6002', '6003'],
    });
    expect(prodMulti.filteredDetailStatsByParent['601']).toEqual({
      matchedCount: 2,
      totalCount: 6,
      weight: 1100, // 700 + 400
      weightInvoice: 0,
      price: 12700, // 6300 + 6400
      boxes: 55, // 35 + 20
      secondaryPackagingCost: 390, // 210 + 180
      isDetailNarrowed: true,
    });

    // Shipping multi-select string IDs
    const shipMulti = filterWorkerFn({
      ...baseLookups,
      items: makeMixedShippingItems(),
      moduleType: 'shipping',
      advFilter: { fishProcessTypes: ['2', '3'] },
    });
    expect(shipMulti.filteredDetailIdsByParent).toEqual({
      '701': ['7002', '7003'],
    });
    expect(shipMulti.filteredDetailStatsByParent['701']).toEqual({
      matchedCount: 2,
      totalCount: 6,
      weight: 1400, // 900 + 500
      weightInvoice: 0,
      price: 15600, // 8100 + 7500
      boxes: 70, // 45 + 25
      secondaryPackagingCost: 0,
      isDetailNarrowed: true,
    });
  });

  it('respects strict intersections for combined multi-filters (fishProcessTypes + warehouses / fishFamilies / fishFreshFrozen / colFilters)', () => {
    // 1. fishProcessTypes [2, 3] + warehouses [2]:
    //    Charge 501 has HGT (wh 2) + Filet (wh 2) -> both match!
    //    Charge 502 has HGT (wh 1) -> excluded!
    const whAndProc = filterWorkerFn({
      ...baseLookups,
      items: makeMixedChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: ['2', '3'], warehouses: ['2'] },
    });
    expect(whAndProc.filteredIds).toEqual(['501']);
    expect(whAndProc.filteredDetailIdsByParent).toEqual({ '501': ['102', '103'] });
    expect(Object.keys(whAndProc.filteredDetailStatsByParent)).toEqual(['501']);

    // 2. fishProcessTypes [2, 3] + fishFamilies [2] (Cephalopod) + fishFreshFrozen ['frozen']:
    //    Only Octopus Filet (id '103') matches!
    const famAndFreshAndProc = filterWorkerFn({
      ...baseLookups,
      items: makeMixedChargeItems(),
      moduleType: 'charge',
      advFilter: {
        fishProcessTypes: [2, 3],
        fishFamilies: ['2'],
        fishFreshFrozen: ['FROZEN'],
      },
    });
    expect(famAndFreshAndProc.filteredIds).toEqual(['501']);
    expect(famAndFreshAndProc.filteredDetailIdsByParent).toEqual({ '501': ['103'] });
    expect(famAndFreshAndProc.filteredDetailStatsByParent['501']).toEqual({
      matchedCount: 1,
      totalCount: 6,
      weight: 450,
      weightInvoice: 440,
      price: 6750,
      boxes: 22,
      secondaryPackagingCost: 0,
      isDetailNarrowed: true,
    });

    // 3. Production: fishProcessTypes [2, 3] + warehouses [2]:
    //    6002 (HGT) is in wh 1 -> excluded; 6003 (Filet) is in wh 2 -> matches!
    const prodWhAndProc = filterWorkerFn({
      ...baseLookups,
      items: makeMixedProductionItems(),
      moduleType: 'production',
      advFilter: { fishProcessTypes: [2, 3], warehouses: [2] },
    });
    expect(prodWhAndProc.filteredDetailIdsByParent).toEqual({ '601': ['6003'] });
    expect(prodWhAndProc.filteredDetailStatsByParent['601']).toEqual({
      matchedCount: 1,
      totalCount: 6,
      weight: 400,
      weightInvoice: 0,
      price: 6400,
      boxes: 20,
      secondaryPackagingCost: 180,
      isDetailNarrowed: true,
    });

    // 4. Parent dropped by colFilters MUST NOT appear in filteredDetailIdsByParent
    const withColFilter = filterWorkerFn({
      ...baseLookups,
      items: makeMixedChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
      colFilters: { date: ['2026-06-11'] },
    });
    expect(withColFilter.filteredIds).toEqual([502]);
    expect(Object.keys(withColFilter.filteredDetailIdsByParent)).toEqual(['502']);
    expect(withColFilter.filteredDetailIdsByParent['501']).toBeUndefined();
  });

  it('maintains 100% parity between filterWorkerFn detail keys and filterDetailsByAdvFilter() sync fallback (including ID-less rows and listDataWorker re-exports)', () => {
    // Re-exports from listDataWorker.js MUST point to exact same functions
    expect(listWorkerFilterDetailsByAdvFilter).toBe(filterDetailsByAdvFilter);
    expect(listWorkerGetDetailMatchKey).toBe(getDetailMatchKey);

    // getDetailMatchKey edge cases
    expect(getDetailMatchKey({ id: 11 }, 0)).toBe('11');
    expect(getDetailMatchKey({ id: '11' }, 0)).toBe('11');
    expect(getDetailMatchKey({ id: 0 }, 3)).toBe('0');
    expect(getDetailMatchKey({ id: null }, 2)).toBe('__idx_2');
    expect(getDetailMatchKey({ id: undefined }, 4)).toBe('__idx_4');
    expect(getDetailMatchKey({ id: '' }, 5)).toBe('__idx_5');
    expect(getDetailMatchKey(null, 1)).toBe('__idx_1');

    const chargeItems = makeMixedChargeItems();
    const filterCases = [
      { fishProcessTypes: [2] },
      { fishProcessTypes: ['2', '3'] },
      { fishProcessTypes: [1, 2, 3], warehouses: [1] },
      { fishFamilies: [1], fishFreshFrozen: ['fresh'] },
      { articleTypes: ['GuanoType', 'PackageType'] },
      { warehouses: [2] },
      { packageTypes: [301] },
    ];

    for (const advFilter of filterCases) {
      const workerRes = filterWorkerFn({
        ...baseLookups,
        items: chargeItems,
        moduleType: 'charge',
        advFilter,
      });

      for (const parent of chargeItems) {
        const parentKey = String(parent.id);
        const rawDetails = parent.detail_charges;
        const syncMatched = filterDetailsByAdvFilter(rawDetails, advFilter, {
          fishTypes: baseLookups.fishTypes,
          fishProcessTypes: baseLookups.fishProcessTypes,
        });
        const syncMatchedKeys = [];
        for (let i = 0; i < rawDetails.length; i++) {
          if (syncMatched.includes(rawDetails[i])) {
            syncMatchedKeys.push(getDetailMatchKey(rawDetails[i], i));
          }
        }

        if (workerRes.filteredIds.includes(parent.id)) {
          expect(workerRes.filteredDetailIdsByParent[parentKey]).toEqual(syncMatchedKeys);
          expect(workerRes.filteredDetailStatsByParent[parentKey].matchedCount).toBe(syncMatched.length);
        } else {
          expect(syncMatched).toHaveLength(0);
          expect(workerRes.filteredDetailIdsByParent[parentKey]).toBeUndefined();
        }
      }
    }

    // Unfiltered / empty / null safety on sync helper (and non-mutation)
    const raw = chargeItems[0].detail_charges;
    const unfiltered = filterDetailsByAdvFilter(raw, { fishProcessTypes: [] }, baseLookups);
    expect(unfiltered).toEqual(raw);
    expect(unfiltered).not.toBe(raw);
    expect(filterDetailsByAdvFilter(raw, null, baseLookups)).toEqual(raw);
    expect(filterDetailsByAdvFilter(null, { fishProcessTypes: [2] }, baseLookups)).toEqual([]);

    // Reactive Vue Proxy inputs work seamlessly on sync helper
    const reactiveDetails = reactive(makeMixedChargeItems()[1].detail_charges);
    const reactiveAdv = reactive({ fishProcessTypes: reactive(['2']) });
    const reactiveMatched = filterDetailsByAdvFilter(reactiveDetails, reactiveAdv, {
      fishTypes: reactive(baseLookups.fishTypes),
      fishProcessTypes: reactive(baseLookups.fishProcessTypes),
    });
    expect(reactiveMatched).toHaveLength(1);
    expect(getDetailMatchKey(reactiveMatched[0], 0)).toBe('__idx_0');
  });

  it('passes zero-closure Blob Web Worker serialization, sanitizeWorkerPayload Vue Proxy test, and MockWorker off-main-thread execution with additive detail maps', async () => {
    // 1. Zero-closure Blob Worker check
    const isolated = new Function(`return (${filterWorkerFn.toString()})`)();
    const isolatedRes = isolated({
      ...baseLookups,
      items: makeMixedChargeItems(),
      moduleType: 'charge',
      advFilter: { fishProcessTypes: ['2', 3] },
    });
    expect(isolatedRes.hasDetailFilter).toBe(true);
    expect(isolatedRes.filteredDetailIdsByParent).toEqual({
      '501': ['102', '103'],
      '502': ['__idx_0'],
    });

    // 2. MockWorker off-main-thread execution with reactive Vue Proxy payload & structuredClone
    const postedWorkers = [];
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-detail-worker');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class MockDetailWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
        this.terminated = false;
        this.lastPayload = null;
        postedWorkers.push(this);
      }
      postMessage(msg) {
        const cloned = structuredClone(msg);
        this.lastPayload = cloned[0][0];
      }
      terminate() {
        this.terminated = true;
      }
    };

    const worker = createListWorker({ window: globalThis });
    const reactivePayload = reactive({
      ...baseLookups,
      items: reactive(makeMixedProductionItems()),
      moduleType: 'production',
      advFilter: reactive({ fishProcessTypes: reactive(['2', '3']) }),
    });

    // Ensure sanitized payload passes native structuredClone
    const sanitized = sanitizeWorkerPayload(reactivePayload);
    expect(() => structuredClone(sanitized)).not.toThrow();

    const promise = worker.run(reactivePayload);
    expect(postedWorkers).toHaveLength(1);
    const w0 = postedWorkers[0];
    const computedRes = isolated(w0.lastPayload);
    // Verify worker result itself is structured-cloneable back to main thread
    const clonedBack = structuredClone(computedRes);
    w0.onmessage({ data: ['SUCCESS', clonedBack] });

    const res = await promise;
    expect(res.hasDetailFilter).toBe(true);
    expect(res.filteredDetailIdsByParent).toEqual({ '601': ['6002', '6003'] });
    expect(res.filteredDetailStatsByParent['601']).toEqual({
      matchedCount: 2,
      totalCount: 6,
      weight: 1100,
      weightInvoice: 0,
      price: 12700,
      boxes: 55,
      secondaryPackagingCost: 390,
      isDetailNarrowed: true,
    });
    expect(worker.isRunning.value).toBe(false);
  });
});

describe('filtered detail-level summary totals (detailTotals, detailStatsByParent, filterDetailsForItem, computeDetailTotalsForItems)', () => {
  function makeSummaryChargeItems() {
    return [
      {
        id: '801',
        date: '2026-07-01',
        charge_category_id: 10,
        total_weight: 2100,
        total_weight_invoice: 2050,
        total_price: 18500,
        _is_invoiced: true,
        _suppliers: 'Atlantic Marine',
        _origin: 'Dakhla',
        detail_charges: [
          {
            id: '8001',
            warehouse_id: 1,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 101,
            weight: 600,
            weight_invoice: 580,
            unit_price: 5,
            total_price: 3000,
            nbr_box: 30,
            package_type_id: 301,
            stockable: {
              id: 101,
              name: 'Sardine Entier',
              fish_family_id: 1,
              type: 'fresh',
              fish_process_type_id: 1,
              fish_process_type: { id: 1, name: 'Entier' },
            },
          },
          {
            id: 8002,
            warehouse_id: 2,
            stockable_type: 'FishType',
            stockable_id: '102',
            weight: 700,
            weight_invoice: 690,
            unit_price: 10,
            total_price: 7000,
            nbr_box: 35,
            package_type_id: 301,
            stockable: {
              id: '102',
              name: 'Mackerel HGT',
              fish_family_id: 1,
              type: 'frozen',
            },
          },
          {
            id: '8003',
            warehouse_id: 2,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 103,
            weight: 400,
            weight_invoice: 390,
            unit_price: 15,
            total_price: 6000,
            nbr_box: 20,
            stockable: {
              id: 103,
              name: 'Octopus Filet',
              fish_family_id: 2,
              type: 'frozen',
              fish_process_type: { id: '3', name: 'Filet' },
            },
          },
          {
            id: 8004,
            warehouse_id: 2,
            stockable_type: 'App\\Models\\GuanoType',
            stockable_id: 201,
            weight: 250,
            weight_invoice: 240,
            unit_price: 6,
            total_price: 1500,
            nbr_box: 10,
            stockable: { id: 201, name: 'Fish Meal' },
          },
          {
            id: 8005,
            warehouse_id: 1,
            stockable_type: 'PackageType',
            stockable_id: 301,
            weight: 100,
            weight_invoice: 100,
            unit_price: 8,
            total_price: 800,
            nbr_box: 40,
            stockable: { id: 301, name: 'Carton 20kg' },
          },
          {
            id: 8006,
            warehouse_id: 1,
            stockable_type: null,
            stockable_id: null,
            stockable: null,
            article_description: 'Special Ice Crushing Service',
            weight: 50,
            weight_invoice: 50,
            total_price: 200,
            nbr_box: 0,
          },
        ],
      },
      {
        id: 802,
        date: '2026-07-02',
        charge_category_id: 20,
        total_weight: 500,
        total_weight_invoice: 500,
        total_price: 4500,
        _is_invoiced: false,
        _suppliers: 'Filet Express Co',
        _origin: 'Agadir',
        detail_charges: [
          {
            id: null,
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 102,
            stockable: null, // Pure ftLookup fallback -> Mackerel HGT (processType 2)
            weight: 300,
            weight_invoice: 295,
            total_price: 3000,
            nbr_box: 15,
          },
          {
            id: 8008,
            warehouse_id: 2,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            stockable: { id: 201, name: 'Fish Meal' },
            weight: 200,
            weight_invoice: 200,
            total_price: 1500,
            nbr_box: 8,
          },
        ],
      },
    ];
  }

  function makeSummaryProductionItems() {
    return [
      {
        id: 901,
        date: '2026-07-05',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 1600,
        total_price: 15100,
        total_secondary_packaging_cost: 490,
        _is_invoiced: true,
        _suppliers: 'Atlas Plant',
        detail_productions: [
          {
            id: '9001',
            warehouse_id: 1,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 101,
            weight: 500,
            total_price: 3000,
            nbr_box: 25,
            secondary_packaging_cost: 120.5,
            stockable: { id: 101, fish_family_id: 1, type: 'fresh', fish_process_type_id: 1 },
          },
          {
            id: 9002,
            warehouse_id: 2,
            stockable_type: 'FishType',
            stockable_id: 102,
            weight: 600,
            total_price: 6000,
            nbr_box: 30,
            secondary_packaging_cost: 189.5,
            stockable: { id: 102, fish_family_id: 1, type: 'frozen', fish_process_type_id: 2 },
          },
          {
            id: 9003,
            warehouse_id: 2,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 103,
            weight: 300,
            total_price: 4900,
            nbr_box: 15,
            secondary_packaging_cost: 140,
            stockable: null, // Pure ftLookup fallback -> Octopus Filet (3)
          },
          {
            id: 9004,
            warehouse_id: 1,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            weight: 200,
            total_price: 1200,
            nbr_box: 10,
            secondary_packaging_cost: 40,
            stockable: { id: 201, name: 'Fish Meal' },
          },
        ],
      },
      {
        id: 902,
        date: '2026-07-06',
        production_category_id: 20,
        production_type: 'guano',
        total_weight: 450,
        total_price: 2700,
        total_secondary_packaging_cost: 75,
        _is_invoiced: false,
        _suppliers: 'Guano Plant',
        detail_productions: [
          {
            id: 9005,
            warehouse_id: 2,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            weight: 450,
            total_price: 2700,
            nbr_box: 18,
            secondary_packaging_cost: 75,
            stockable: { id: 201, name: 'Fish Meal' },
          },
        ],
      },
    ];
  }

  function makeSummaryShippingItems() {
    return [
      {
        id: '951',
        date: '2026-07-10',
        shipping_category_id: 20,
        total_weight: 1900,
        total_price: 17400,
        _is_invoiced: true,
        _clients: 'Iberia Seafood',
        detail_shippings: [
          {
            id: '9501',
            warehouse_id: 1,
            stockable_type: 'App\\Models\\FishType',
            stockable_id: 101,
            weight: 400,
            total_price: 2800,
            nbr_box: 20,
            stockable: { id: 101, fish_family_id: 1, type: 'fresh', fish_process_type_id: 1 },
          },
          {
            id: 9502,
            warehouse_id: 2,
            stockable_type: 'FishType',
            stockable_id: 104,
            weight: 900,
            total_price: 9900,
            nbr_box: 45,
            stockable: {
              id: 104,
              fish_family_id: 1,
              type: 'frozen',
              fish_process_type: { id: 4, name: 'HG' },
            },
          },
          {
            id: 9503,
            warehouse_id: 1,
            stockable_type: 'PackageType',
            stockable_id: 301,
            weight: 600,
            total_price: 4700,
            nbr_box: 120,
            stockable: { id: 301, name: 'Carton 20kg' },
          },
        ],
      },
    ];
  }

  it('always populates detailTotals and detailStatsByParent when unfiltered across charge, production, shipping, and empty lists', () => {
    // 1. Charge unfiltered
    const chargeRes = filterWorkerFn({
      ...baseLookups,
      items: makeSummaryChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      advFilter: {},
    });
    expect(chargeRes.hasDetailFilter).toBe(false);
    expect(chargeRes.filteredDetailIdsByParent).toBeNull();
    expect(chargeRes.filteredDetailStatsByParent).toBeNull();
    expect(chargeRes.detailStatsByParent['801']).toEqual({
      matchedCount: 6,
      totalCount: 6,
      weight: 2100,
      weightInvoice: 2050,
      price: 18500,
      boxes: 135,
      secondaryPackagingCost: 0,
      isDetailNarrowed: false,
    });
    expect(chargeRes.detailStatsByParent['802']).toEqual({
      matchedCount: 2,
      totalCount: 2,
      weight: 500,
      weightInvoice: 495,
      price: 4500,
      boxes: 23,
      secondaryPackagingCost: 0,
      isDetailNarrowed: false,
    });
    expect(chargeRes.detailTotals).toEqual({
      totalWeight: 2600,
      totalWeightInvoice: 2545,
      totalPrice: 23000,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 158,
      matchedDetailCount: 8,
      totalDetailCount: 8,
      isDetailFiltered: false,
    });

    // 2. Production unfiltered (weightInvoice MUST stay 0, secondaryPackagingCost summed)
    const prodRes = filterWorkerFn({
      ...baseLookups,
      items: makeSummaryProductionItems(),
      moduleType: 'production',
      langCode: 'en',
    });
    expect(prodRes.hasDetailFilter).toBe(false);
    expect(prodRes.detailTotals).toEqual({
      totalWeight: 2050,
      totalWeightInvoice: 0,
      totalPrice: 17800,
      totalSecondaryPackagingCost: 565,
      totalBoxes: 98,
      matchedDetailCount: 5,
      totalDetailCount: 5,
      isDetailFiltered: false,
    });
    expect(prodRes.detailStatsByParent['901'].isDetailNarrowed).toBe(false);
    expect(prodRes.detailStatsByParent['902'].isDetailNarrowed).toBe(false);

    // 3. Shipping unfiltered (weightInvoice === 0, secondaryPackagingCost === 0)
    const shipRes = filterWorkerFn({
      ...baseLookups,
      items: makeSummaryShippingItems(),
      moduleType: 'shipping',
      langCode: 'en',
    });
    expect(shipRes.hasDetailFilter).toBe(false);
    expect(shipRes.detailTotals).toEqual({
      totalWeight: 1900,
      totalWeightInvoice: 0,
      totalPrice: 17400,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 185,
      matchedDetailCount: 3,
      totalDetailCount: 3,
      isDetailFiltered: false,
    });

    // 4. Empty items (unfiltered & filtered)
    const emptyUnfiltered = filterWorkerFn({
      ...baseLookups,
      items: [],
      moduleType: 'charge',
    });
    expect(emptyUnfiltered.detailStatsByParent).toEqual({});
    expect(emptyUnfiltered.detailTotals).toEqual({
      totalWeight: 0,
      totalWeightInvoice: 0,
      totalPrice: 0,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 0,
      matchedDetailCount: 0,
      totalDetailCount: 0,
      isDetailFiltered: false,
    });

    const emptyFiltered = filterWorkerFn({
      ...baseLookups,
      items: [],
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(emptyFiltered.detailStatsByParent).toEqual({});
    expect(emptyFiltered.detailTotals.isDetailFiltered).toBe(true);
  });

  it('computes exact detailTotals across all advFilter dimensions (fishProcessTypes, articleTypes, warehouses, fishFamilies, fishFreshFrozen, fishTypes, guanoTypes, packageTypes) and colFilters', () => {
    const chargeItems = makeSummaryChargeItems();

    // 1. Single fishProcessTypes [2] (HGT: detail 8002 on 801 + null-id detail on 802)
    const procSingle = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(procSingle.detailTotals).toEqual({
      totalWeight: 1000, // 700 + 300
      totalWeightInvoice: 985, // 690 + 295
      totalPrice: 10000, // 7000 + 3000
      totalSecondaryPackagingCost: 0,
      totalBoxes: 50, // 35 + 15
      matchedDetailCount: 2,
      totalDetailCount: 8,
      isDetailFiltered: true,
    });
    // Parent totals remain untouched (2100 + 500 = 2600)
    expect(procSingle.totals.totalWeight).toBe(2600);

    // 2. Multi fishProcessTypes ['2', '3'] (HGT + Filet)
    const procMulti = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { fishProcessTypes: ['2', '3'] },
    });
    expect(procMulti.detailTotals).toEqual({
      totalWeight: 1400, // 700 + 400 + 300
      totalWeightInvoice: 1375, // 690 + 390 + 295
      totalPrice: 16000, // 7000 + 6000 + 3000
      totalSecondaryPackagingCost: 0,
      totalBoxes: 70, // 35 + 20 + 15
      matchedDetailCount: 3,
      totalDetailCount: 8,
      isDetailFiltered: true,
    });

    // 3. articleTypes ['GuanoType', 'PackageType']
    const byArtTypes = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { articleTypes: ['GuanoType', 'PackageType'] },
    });
    expect(byArtTypes.detailTotals).toEqual({
      totalWeight: 550, // 250 + 100 + 200
      totalWeightInvoice: 540, // 240 + 100 + 200
      totalPrice: 3800, // 1500 + 800 + 1500
      totalSecondaryPackagingCost: 0,
      totalBoxes: 58, // 10 + 40 + 8
      matchedDetailCount: 3,
      totalDetailCount: 8,
      isDetailFiltered: true,
    });

    // 4. warehouses [2]
    const byWh = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { warehouses: ['2'] },
    });
    expect(byWh.detailTotals).toEqual({
      totalWeight: 1550, // 700 + 400 + 250 + 200
      totalWeightInvoice: 1520, // 690 + 390 + 240 + 200
      totalPrice: 16000, // 7000 + 6000 + 1500 + 1500
      totalSecondaryPackagingCost: 0,
      totalBoxes: 73, // 35 + 20 + 10 + 8
      matchedDetailCount: 4,
      totalDetailCount: 8,
      isDetailFiltered: true,
    });

    // 5. fishFamilies [2] (Cephalopod -> only Octopus Filet 8003)
    const byFam = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { fishFamilies: [2] },
    });
    expect(byFam.detailTotals).toEqual({
      totalWeight: 400,
      totalWeightInvoice: 390,
      totalPrice: 6000,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 20,
      matchedDetailCount: 1,
      totalDetailCount: 6,
      isDetailFiltered: true,
    });

    // 6. fishFreshFrozen ['fresh'] (only Sardine Entier 8001)
    const byFresh = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { fishFreshFrozen: ['fresh'] },
    });
    expect(byFresh.detailTotals).toEqual({
      totalWeight: 600,
      totalWeightInvoice: 580,
      totalPrice: 3000,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 30,
      matchedDetailCount: 1,
      totalDetailCount: 6,
      isDetailFiltered: true,
    });

    // 7. fishTypes [101, 103]
    const byFishTypes = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { fishTypes: [101, '103'] },
    });
    expect(byFishTypes.detailTotals).toEqual({
      totalWeight: 1000, // 600 + 400
      totalWeightInvoice: 970, // 580 + 390
      totalPrice: 9000, // 3000 + 6000
      totalSecondaryPackagingCost: 0,
      totalBoxes: 50, // 30 + 20
      matchedDetailCount: 2,
      totalDetailCount: 6,
      isDetailFiltered: true,
    });

    // 8. guanoTypes [201]
    const byGuano = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { guanoTypes: [201] },
    });
    expect(byGuano.detailTotals).toEqual({
      totalWeight: 450, // 250 + 200
      totalWeightInvoice: 440, // 240 + 200
      totalPrice: 3000, // 1500 + 1500
      totalSecondaryPackagingCost: 0,
      totalBoxes: 18, // 10 + 8
      matchedDetailCount: 2,
      totalDetailCount: 8,
      isDetailFiltered: true,
    });

    // 9. packageTypes [301] (matches FishType rows with package_type_id=301 AND PackageType row with stockable_id=301)
    const byPkg = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { packageTypes: [301] },
    });
    expect(byPkg.filteredDetailIdsByParent).toEqual({ '801': ['8001', '8002', '8005'] });
    expect(byPkg.detailTotals).toEqual({
      totalWeight: 1400, // 600 + 700 + 100
      totalWeightInvoice: 1370, // 580 + 690 + 100
      totalPrice: 10800, // 3000 + 7000 + 800
      totalSecondaryPackagingCost: 0,
      totalBoxes: 105, // 30 + 35 + 40
      matchedDetailCount: 3,
      totalDetailCount: 6,
      isDetailFiltered: true,
    });

    // 10. colFilters + advFilter combined (drops parent 801, keeps only 802)
    const colAndAdv = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
      colFilters: { date: ['2026-07-02'] },
    });
    expect(colAndAdv.filteredIds).toEqual([802]);
    expect(Object.keys(colAndAdv.detailStatsByParent)).toEqual(['802']);
    expect(colAndAdv.detailTotals).toEqual({
      totalWeight: 300,
      totalWeightInvoice: 295,
      totalPrice: 3000,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 15,
      matchedDetailCount: 1,
      totalDetailCount: 2,
      isDetailFiltered: true,
    });

    // 11. Production & Shipping advFilter detailTotals
    const prodFiltered = filterWorkerFn({
      ...baseLookups,
      items: makeSummaryProductionItems(),
      moduleType: 'production',
      advFilter: { fishProcessTypes: [2, 3] },
    });
    expect(prodFiltered.detailTotals).toEqual({
      totalWeight: 900, // 600 + 300
      totalWeightInvoice: 0,
      totalPrice: 10900, // 6000 + 4900
      totalSecondaryPackagingCost: 329.5, // 189.5 + 140
      totalBoxes: 45, // 30 + 15
      matchedDetailCount: 2,
      totalDetailCount: 4,
      isDetailFiltered: true,
    });

    const shipFiltered = filterWorkerFn({
      ...baseLookups,
      items: makeSummaryShippingItems(),
      moduleType: 'shipping',
      advFilter: { fishProcessTypes: [4] },
    });
    expect(shipFiltered.detailTotals).toEqual({
      totalWeight: 900,
      totalWeightInvoice: 0,
      totalPrice: 9900,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 45,
      matchedDetailCount: 1,
      totalDetailCount: 3,
      isDetailFiltered: true,
    });
  });

  it('distinguishes parent-match searchQuery vs detail-only searchQuery (and mixed search + colFilters + advFilter combinations)', () => {
    const chargeItems = makeSummaryChargeItems();

    // 1. Pure parent-level search ('Atlantic Marine' matches parent 801 _suppliers ONLY)
    const parentOnly = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      searchQuery: 'atlantic marine',
    });
    expect(parentOnly.filteredIds).toEqual(['801']);
    expect(parentOnly.hasDetailFilter).toBe(false);
    expect(parentOnly.filteredDetailIdsByParent).toBeNull();
    expect(parentOnly.filteredDetailStatsByParent).toBeNull();
    expect(parentOnly.detailStatsByParent['801'].isDetailNarrowed).toBe(false);
    expect(parentOnly.detailTotals).toEqual({
      totalWeight: 2100,
      totalWeightInvoice: 2050,
      totalPrice: 18500,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 135,
      matchedDetailCount: 6,
      totalDetailCount: 6,
      isDetailFiltered: false,
    });

    // 2. Detail-only search by article_description ('ice crushing')
    const byDesc = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      searchQuery: 'ice crushing',
    });
    expect(byDesc.filteredIds).toEqual(['801']);
    expect(byDesc.hasDetailFilter).toBe(true);
    expect(byDesc.filteredDetailIdsByParent).toEqual({ '801': ['8006'] });
    expect(byDesc.detailStatsByParent['801'].isDetailNarrowed).toBe(true);
    expect(byDesc.detailTotals).toEqual({
      totalWeight: 50,
      totalWeightInvoice: 50,
      totalPrice: 200,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 0,
      matchedDetailCount: 1,
      totalDetailCount: 6,
      isDetailFiltered: true,
    });

    // 3. Detail-only search by stockable lookup name ('Mackerel' -> detail 8002 on 801, null-id detail on 802)
    const byStockable = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      searchQuery: 'mackerel',
    });
    expect(byStockable.filteredIds).toEqual(['801', 802]);
    expect(byStockable.hasDetailFilter).toBe(true);
    expect(byStockable.filteredDetailIdsByParent).toEqual({
      '801': ['8002'],
      '802': ['__idx_0'],
    });
    expect(byStockable.detailTotals).toEqual({
      totalWeight: 1000,
      totalWeightInvoice: 985,
      totalPrice: 10000,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 50,
      matchedDetailCount: 2,
      totalDetailCount: 8,
      isDetailFiltered: true,
    });

    // 4. Detail-only search by warehouse lookup name ('Chambre 2' -> whLookup[2] even without dc.warehouse object!)
    const byWhName = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      searchQuery: 'chambre 2',
    });
    expect(byWhName.hasDetailFilter).toBe(true);
    expect(byWhName.filteredDetailIdsByParent).toEqual({
      '801': ['8002', '8003', '8004'],
      '802': ['8008'],
    });
    expect(byWhName.detailTotals.totalWeight).toBe(1550);
    expect(byWhName.detailTotals.matchedDetailCount).toBe(4);

    // 5. Mixed search: 'Filet' matches parent 802 on _suppliers ('Filet Express Co' -> NOT detail-narrowed!)
    //    AND matches parent 801 ONLY on detail 8003 ('Octopus Filet' -> detail-narrowed!)
    const mixedSearch = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      searchQuery: 'filet',
    });
    expect(mixedSearch.filteredIds).toEqual(['801', 802]);
    expect(mixedSearch.hasDetailFilter).toBe(true);
    expect(mixedSearch.filteredDetailIdsByParent).toEqual({
      '801': ['8003'], // narrowed to matching detail ONLY
      '802': ['__idx_0', '8008'], // parent matched -> ALL detail keys included!
    });
    expect(mixedSearch.detailStatsByParent['801'].isDetailNarrowed).toBe(true);
    expect(mixedSearch.detailStatsByParent['802'].isDetailNarrowed).toBe(false);
    expect(mixedSearch.filteredDetailStatsByParent).toEqual(mixedSearch.detailStatsByParent);
    expect(mixedSearch.detailTotals).toEqual({
      totalWeight: 900, // 400 (narrowed 801) + 500 (all of 802)
      totalWeightInvoice: 885, // 390 + 495
      totalPrice: 10500, // 6000 + 4500
      totalSecondaryPackagingCost: 0,
      totalBoxes: 43, // 20 + 23
      matchedDetailCount: 3, // 1 + 2
      totalDetailCount: 8, // 6 + 2
      isDetailFiltered: true,
    });

    // 6. If colFilters drops the detail-only parent (801), only parent-matched 802 survives -> hasDetailFilter becomes false!
    const droppedDetailOnly = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      searchQuery: 'filet',
      colFilters: { date: ['2026-07-02'] },
    });
    expect(droppedDetailOnly.filteredIds).toEqual([802]);
    expect(droppedDetailOnly.hasDetailFilter).toBe(false);
    expect(droppedDetailOnly.filteredDetailIdsByParent).toBeNull();
    expect(droppedDetailOnly.filteredDetailStatsByParent).toBeNull();
    expect(droppedDetailOnly.detailTotals.isDetailFiltered).toBe(false);
    expect(droppedDetailOnly.detailTotals.totalWeight).toBe(500);

    // 7. Combined detail-only searchQuery ('sardine') + conflicting advFilter ({ fishProcessTypes: [2] }):
    //    No single detail on 801 is both Sardine AND HGT -> contributes 0 (never falls back to parent totals!)
    const conflictingDetailFilters = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      searchQuery: 'sardine',
      advFilter: { fishProcessTypes: [2] },
    });
    expect(conflictingDetailFilters.detailStatsByParent['801']).toEqual({
      matchedCount: 0,
      totalCount: 6,
      weight: 0,
      weightInvoice: 0,
      price: 0,
      boxes: 0,
      secondaryPackagingCost: 0,
      isDetailNarrowed: true,
    });
    expect(conflictingDetailFilters.detailTotals).toEqual({
      totalWeight: 0,
      totalWeightInvoice: 0,
      totalPrice: 0,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 0,
      matchedDetailCount: 0,
      totalDetailCount: 6,
      isDetailFiltered: true,
    });
  });

  it('handles per-detail edge formulas: charge weight_invoice null fallback vs explicit 0, production/shipping weightInvoice=0, missing total_price fallback, package_count fallback, and empty-detail legacy fallback', () => {
    // 1. Charge per-detail formula edge cases
    const edgeCharges = [
      {
        id: 1001,
        date: '2026-08-01',
        charge_category_id: 10,
        total_weight: 9999,
        total_weight_invoice: 9999,
        total_price: 9999,
        detail_charges: [
          {
            // weight_invoice is null -> falls back to weight (100.1)
            // total_price is null -> weight > 0 -> weight * unit_price = 100.1 * 3.33 = 333.333
            id: 1,
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 101,
            weight: 100.1,
            weight_invoice: null,
            unit_price: 3.33,
            total_price: null,
            nbr_box: null,
            package_count: 5, // fallback when nbr_box is null
          },
          {
            // weight_invoice is explicit 0 -> MUST stay 0 (NOT fall back to weight!)
            // total_price is explicit 0 -> MUST stay 0 (NOT fall back to weight * unit_price!)
            id: 2,
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 102,
            weight: 200,
            weight_invoice: 0,
            unit_price: 10,
            total_price: 0,
            nbr_box: 0,
            package_count: 99, // MUST NOT override explicit nbr_box = 0
          },
          {
            // weight_invoice is '' -> falls back to weight (0)
            // weight is 0, total_price is undefined -> falls back to boxes * unit_price = 12 * 12.5 = 150
            id: 3,
            warehouse_id: 1,
            stockable_type: 'PackageType',
            stockable_id: 301,
            weight: 0,
            weight_invoice: '',
            unit_price: 12.5,
            total_price: undefined,
            nbr_box: 12,
          },
          {
            // weight_invoice is string '0' -> explicit 0 stays 0!
            // total_price is '' -> falls back to weight * unit_price = 50 * 4 = 200
            id: 4,
            warehouse_id: 1,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            weight: 50,
            weight_invoice: '0',
            unit_price: 4,
            total_price: '',
            nbr_box: 2,
          },
        ],
      },
      {
        // Legacy empty-detail charge row
        id: 1002,
        date: '2026-08-02',
        charge_category_id: 10,
        total_weight: 750.5,
        total_weight_invoice: null, // fallback to parent total_weight (750.5)
        total_price: 4125.25,
        detail_charges: [],
      },
      {
        // Legacy empty-detail charge row with explicit total_weight_invoice = 700
        id: 1003,
        date: '2026-08-03',
        charge_category_id: 10,
        total_weight: 800,
        total_weight_invoice: 700,
        total_price: 5000,
        detail_charges: [],
      },
    ];

    const chargeEdgeRes = filterWorkerFn({
      ...baseLookups,
      items: edgeCharges,
      moduleType: 'charge',
    });

    expect(chargeEdgeRes.detailStatsByParent['1001']).toEqual({
      matchedCount: 4,
      totalCount: 4,
      weight: 350.1, // 100.1 + 200 + 0 + 50
      weightInvoice: 100.1, // 100.1 + 0 + 0 + 0
      price: 683.33, // round2(333.333 + 0 + 150 + 200)
      boxes: 19, // 5 + 0 + 12 + 2
      secondaryPackagingCost: 0,
      isDetailNarrowed: false,
    });
    // Legacy empty-detail rows use parent totals when unfiltered!
    expect(chargeEdgeRes.detailStatsByParent['1002']).toEqual({
      matchedCount: 0,
      totalCount: 0,
      weight: 750.5,
      weightInvoice: 750.5,
      price: 4125.25,
      boxes: 0,
      secondaryPackagingCost: 0,
      isDetailNarrowed: false,
    });
    expect(chargeEdgeRes.detailStatsByParent['1003']).toEqual({
      matchedCount: 0,
      totalCount: 0,
      weight: 800,
      weightInvoice: 700,
      price: 5000,
      boxes: 0,
      secondaryPackagingCost: 0,
      isDetailNarrowed: false,
    });
    expect(chargeEdgeRes.detailTotals).toEqual({
      totalWeight: 1900.6,
      totalWeightInvoice: 1550.6,
      totalPrice: 9808.58,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 19,
      matchedDetailCount: 4,
      totalDetailCount: 4,
      isDetailFiltered: false,
    });

    // When advFilter is active, empty-detail legacy rows are excluded / contribute 0
    const filteredLegacy = computeDetailTotalsForItems([edgeCharges[1], edgeCharges[2]], {
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [1] },
      lookups: baseLookups,
    });
    expect(filteredLegacy).toEqual({
      totalWeight: 0,
      totalWeightInvoice: 0,
      totalPrice: 0,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 0,
      matchedDetailCount: 0,
      totalDetailCount: 0,
      isDetailFiltered: true,
    });

    // 2. Production & Shipping: weightInvoice MUST stay 0 even on legacy empty-detail rows or details with weight_invoice set
    const legacyProd = [
      {
        id: 2001,
        date: '2026-08-05',
        production_category_id: 10,
        total_weight: 1200,
        total_weight_invoice: 1200,
        total_price: 9600,
        total_secondary_packaging_cost: 315.4,
        detail_productions: [],
      },
    ];
    const prodLegacyRes = filterWorkerFn({
      ...baseLookups,
      items: legacyProd,
      moduleType: 'production',
    });
    expect(prodLegacyRes.detailTotals).toEqual({
      totalWeight: 1200,
      totalWeightInvoice: 0,
      totalPrice: 9600,
      totalSecondaryPackagingCost: 315.4,
      totalBoxes: 0,
      matchedDetailCount: 0,
      totalDetailCount: 0,
      isDetailFiltered: false,
    });

    const legacyShip = [
      {
        id: 3001,
        date: '2026-08-06',
        shipping_category_id: 20,
        total_weight: 950,
        total_weight_invoice: 950,
        total_price: 7600,
        total_secondary_packaging_cost: 99,
        detail_shippings: [],
      },
    ];
    const shipLegacyRes = filterWorkerFn({
      ...baseLookups,
      items: legacyShip,
      moduleType: 'shipping',
    });
    expect(shipLegacyRes.detailTotals).toEqual({
      totalWeight: 950,
      totalWeightInvoice: 0,
      totalPrice: 7600,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 0,
      matchedDetailCount: 0,
      totalDetailCount: 0,
      isDetailFiltered: false,
    });
  });

  it('maintains 1:1 parity between filterWorkerFn, filterDetailsForItem, and computeDetailTotalsForItems (fast path, hybrid WS-patch path, full sync path, reactive proxies, non-mutation)', () => {
    // Re-exports from listDataWorker.js MUST reference identical functions
    expect(listWorkerFilterDetailsForItem).toBe(filterDetailsForItem);
    expect(listWorkerComputeDetailTotalsForItems).toBe(computeDetailTotalsForItems);

    const moduleDatasets = [
      { moduleType: 'charge', items: makeSummaryChargeItems() },
      { moduleType: 'production', items: makeSummaryProductionItems() },
      { moduleType: 'shipping', items: makeSummaryShippingItems() },
    ];

    const scenarios = [
      { advFilter: null, searchQuery: '' },
      { advFilter: { fishProcessTypes: [1] }, searchQuery: '' },
      { advFilter: { fishProcessTypes: ['2', '3'] }, searchQuery: '' },
      { advFilter: { warehouses: [2] }, searchQuery: '' },
      { advFilter: { articleTypes: ['GuanoType', 'PackageType'] }, searchQuery: '' },
      { advFilter: null, searchQuery: 'filet' },
      { advFilter: null, searchQuery: 'chambre 2' },
      { advFilter: null, searchQuery: 'atlantic' },
      { advFilter: { warehouses: [2] }, searchQuery: 'filet' },
    ];

    for (const ds of moduleDatasets) {
      const snapshotBefore = JSON.stringify(ds.items);

      for (const sc of scenarios) {
        const workerRes = filterWorkerFn({
          ...baseLookups,
          items: ds.items,
          moduleType: ds.moduleType,
          langCode: 'en',
          advFilter: sc.advFilter,
          searchQuery: sc.searchQuery,
        });

        const survivingItems = ds.items.filter((it) => workerRes.filteredIds.includes(it.id));

        // 1. Per-item parity: filterDetailsForItem === workerRes.detailStatsByParent[id]
        for (const it of survivingItems) {
          const itemRes = filterDetailsForItem(it, {
            moduleType: ds.moduleType,
            advFilter: sc.advFilter,
            searchQuery: sc.searchQuery,
            lookups: baseLookups,
            lang: 'en',
          });
          const workerStat = workerRes.detailStatsByParent[String(it.id)];
          expect({
            matchedCount: itemRes.matchedCount,
            totalCount: itemRes.totalCount,
            weight: itemRes.weight,
            weightInvoice: itemRes.weightInvoice,
            price: itemRes.price,
            boxes: itemRes.boxes,
            secondaryPackagingCost: itemRes.secondaryPackagingCost,
            isDetailNarrowed: itemRes.isDetailNarrowed,
          }).toEqual(workerStat);
        }

        // 2. Fast O(N) path with detailStatsByParent === workerRes.detailTotals
        const fastTotals = computeDetailTotalsForItems(survivingItems, {
          moduleType: ds.moduleType,
          advFilter: sc.advFilter,
          searchQuery: sc.searchQuery,
          lookups: baseLookups,
          lang: 'en',
          detailStatsByParent: workerRes.detailStatsByParent,
        });
        expect(fastTotals).toEqual(workerRes.detailTotals);

        // 3. Full sync path WITHOUT detailStatsByParent === workerRes.detailTotals
        const syncTotals = computeDetailTotalsForItems(survivingItems, {
          moduleType: ds.moduleType,
          advFilter: sc.advFilter,
          searchQuery: sc.searchQuery,
          lookups: baseLookups,
          lang: 'en',
        });
        expect(syncTotals).toEqual(workerRes.detailTotals);
      }

      // Non-mutation guarantee: original items and nested details untouched!
      expect(JSON.stringify(ds.items)).toBe(snapshotBefore);
    }

    // 4. Hybrid path (simulating invoiceStatusFilter subset + newly WS-patched row missing from detailStatsByParent)
    const chargeItems = makeSummaryChargeItems();
    const workerRes = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
    });
    const wsPatchedCharge = {
      id: 803,
      date: '2026-07-03',
      charge_category_id: 10,
      total_weight: 250,
      total_weight_invoice: 250,
      total_price: 2500,
      _is_invoiced: true,
      detail_charges: [
        {
          id: 8099,
          warehouse_id: 1,
          stockable_type: 'FishType',
          stockable_id: 102,
          weight: 250,
          weight_invoice: null, // fallback to 250
          unit_price: 10,
          total_price: null, // fallback to 2500
          nbr_box: 12,
        },
      ],
    };
    const invoicedSubsetWithWsRow = [chargeItems[0], wsPatchedCharge]; // 801 in map, 803 missing -> computed via sync fallback
    const hybridTotals = computeDetailTotalsForItems(invoicedSubsetWithWsRow, {
      moduleType: 'charge',
      advFilter: { fishProcessTypes: [2] },
      lookups: baseLookups,
      lang: 'en',
      detailStatsByParent: workerRes.detailStatsByParent,
    });
    expect(hybridTotals).toEqual({
      totalWeight: 950, // 700 (from worker map for 801) + 250 (sync fallback for 803)
      totalWeightInvoice: 940, // 690 + 250
      totalPrice: 9500, // 7000 + 2500
      totalSecondaryPackagingCost: 0,
      totalBoxes: 47, // 35 + 12
      matchedDetailCount: 2,
      totalDetailCount: 7, // 6 + 1
      isDetailFiltered: true,
    });

    // 5. Reactive Vue Proxy inputs + null safety
    const reactiveItems = reactive(makeSummaryChargeItems());
    const reactiveAdv = reactive({ fishProcessTypes: reactive(['2', '3']) });
    const reactiveTotals = computeDetailTotalsForItems(reactiveItems, {
      moduleType: 'charge',
      advFilter: reactiveAdv,
      lookups: {
        cats: reactive(baseLookups.cats),
        fishTypes: reactive(baseLookups.fishTypes),
        fishProcessTypes: reactive(baseLookups.fishProcessTypes),
        warehouses: reactive(baseLookups.warehouses),
      },
      lang: 'en',
    });
    expect(reactiveTotals.totalWeight).toBe(1400);
    expect(reactiveTotals.isDetailFiltered).toBe(true);

    expect(filterDetailsForItem(null, { moduleType: 'charge' })).toEqual({
      details: [],
      matchedCount: 0,
      totalCount: 0,
      isDetailNarrowed: false,
      weight: 0,
      weightInvoice: 0,
      price: 0,
      boxes: 0,
      secondaryPackagingCost: 0,
    });
    expect(computeDetailTotalsForItems(null, { advFilter: { fishProcessTypes: [2] } })).toEqual({
      totalWeight: 0,
      totalWeightInvoice: 0,
      totalPrice: 0,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 0,
      matchedDetailCount: 0,
      totalDetailCount: 0,
      isDetailFiltered: true,
    });
  });

  it('passes zero-closure Blob Web Worker serialization and MockWorker off-main-thread execution with detailTotals and detailStatsByParent', async () => {
    // 1. Strict zero-closure evaluation via new Function (identical to Blob Web Worker)
    const isolated = new Function(`return (${filterWorkerFn.toString()})`)();
    const isolatedRes = isolated({
      ...baseLookups,
      items: makeSummaryChargeItems(),
      moduleType: 'charge',
      langCode: 'en',
      searchQuery: 'filet',
    });
    expect(isolatedRes.hasDetailFilter).toBe(true);
    expect(isolatedRes.detailTotals).toEqual({
      totalWeight: 900,
      totalWeightInvoice: 885,
      totalPrice: 10500,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 43,
      matchedDetailCount: 3,
      totalDetailCount: 8,
      isDetailFiltered: true,
    });
    expect(() => structuredClone(isolatedRes)).not.toThrow();

    // 2. Full createListWorker + sanitizeWorkerPayload + MockWorker roundtrip
    const postedWorkers = [];
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-tfoot-worker');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class MockTfootWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
        this.terminated = false;
        this.lastPayload = null;
        postedWorkers.push(this);
      }
      postMessage(msg) {
        const cloned = structuredClone(msg);
        this.lastPayload = cloned[0][0];
      }
      terminate() {
        this.terminated = true;
      }
    };

    const worker = createListWorker({ window: globalThis });
    const reactivePayload = reactive({
      ...baseLookups,
      items: reactive(makeSummaryProductionItems()),
      moduleType: 'production',
      langCode: 'en',
      searchQuery: ref('filet'),
    });

    const promise = worker.run(reactivePayload);
    expect(postedWorkers).toHaveLength(1);
    const w0 = postedWorkers[0];
    const computedRes = isolated(w0.lastPayload);
    w0.onmessage({ data: ['SUCCESS', structuredClone(computedRes)] });

    const res = await promise;
    expect(res.hasDetailFilter).toBe(true);
    expect(res.filteredIds).toEqual([901]);
    expect(res.filteredDetailIdsByParent).toEqual({ '901': ['9003'] });
    expect(res.detailStatsByParent['901']).toEqual({
      matchedCount: 1,
      totalCount: 4,
      weight: 300,
      weightInvoice: 0,
      price: 4900,
      boxes: 15,
      secondaryPackagingCost: 140,
      isDetailNarrowed: true,
    });
    expect(res.detailTotals).toEqual({
      totalWeight: 300,
      totalWeightInvoice: 0,
      totalPrice: 4900,
      totalSecondaryPackagingCost: 140,
      totalBoxes: 15,
      matchedDetailCount: 1,
      totalDetailCount: 4,
      isDetailFiltered: true,
    });
    expect(worker.isRunning.value).toBe(false);
  });
});

describe('_qc_status header filter indexing, counts, filtering, and search across production, charge, and shipping', () => {
  function makeQcProductionItems() {
    return [
      {
        id: 5001,
        date: '2026-09-01',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 1000,
        total_price: 8000,
        _qc_status: 'Conforming',
        detail_productions: [
          {
            id: 50011,
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 101,
            weight: 1000,
            total_price: 8000,
            nbr_box: 50,
          },
        ],
      },
      {
        id: 5002,
        date: '2026-09-02',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 700,
        total_price: 5600,
        _qc_status: 'Not Inspected',
        detail_productions: [
          {
            id: 50021,
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 102,
            weight: 700,
            total_price: 5600,
            nbr_box: 35,
          },
        ],
      },
      {
        id: 5003,
        date: '2026-09-03',
        production_category_id: 20,
        production_type: 'frozen',
        total_weight: 450,
        total_price: 4050,
        _qc_status: 'Not Inspected',
        detail_productions: [
          {
            id: 50031,
            warehouse_id: 2,
            stockable_type: 'FishType',
            stockable_id: 103,
            weight: 450,
            total_price: 4050,
            nbr_box: 20,
          },
        ],
      },
      {
        id: 5004,
        date: '2026-09-04',
        production_category_id: 20,
        production_type: 'guano',
        total_weight: 300,
        total_price: 1500,
        _qc_status: 'Non-Conforming',
        detail_productions: [
          {
            id: 50041,
            warehouse_id: 2,
            stockable_type: 'GuanoType',
            stockable_id: 201,
            weight: 300,
            total_price: 1500,
            nbr_box: 10,
          },
        ],
      },
      {
        id: 5005,
        date: '2026-09-05',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 200,
        total_price: 1200,
        _qc_status: null, // Unmapped/null stays '-' and is excluded from filterOptions
        detail_productions: [],
      },
    ];
  }

  it('indexes and counts _qc_status values from the full dataset and filters accurately for Conforming, Not Inspected, both, and Non-Conforming', () => {
    const items = makeQcProductionItems();
    const allHeaderKeys = ['date', 'production_category_id', '_qc_status'];

    // 1. Unfiltered indexing & counts (null excluded)
    const baseRes = filterWorkerFn({
      ...baseLookups,
      items,
      moduleType: 'production',
      langCode: 'en',
      allHeaderKeys,
    });
    expect(baseRes.filterOptions._qc_status).toEqual([
      'Conforming',
      'Non-Conforming',
      'Not Inspected',
    ]);
    expect(baseRes.filterOptionCounts._qc_status).toEqual({
      Conforming: 1,
      'Not Inspected': 2,
      'Non-Conforming': 1,
    });
    expect(baseRes.filteredIds).toEqual([5001, 5002, 5003, 5004, 5005]);

    // 2. Filter by "Conforming" ONLY — options & counts MUST stay intact from full dataset
    const conformingRes = filterWorkerFn({
      ...baseLookups,
      items,
      moduleType: 'production',
      langCode: 'en',
      allHeaderKeys,
      colFilters: { _qc_status: ['Conforming'] },
    });
    expect(conformingRes.filteredIds).toEqual([5001]);
    expect(conformingRes.totals.totalWeight).toBe(1000);
    expect(conformingRes.filterOptionCounts._qc_status).toEqual({
      Conforming: 1,
      'Not Inspected': 2,
      'Non-Conforming': 1,
    });

    // 3. Filter by "Not Inspected" ONLY
    const notInspectedRes = filterWorkerFn({
      ...baseLookups,
      items,
      moduleType: 'production',
      langCode: 'en',
      allHeaderKeys,
      colFilters: { _qc_status: ['Not Inspected'] },
    });
    expect(notInspectedRes.filteredIds).toEqual([5002, 5003]);
    expect(notInspectedRes.totals.totalWeight).toBe(1150);

    // 4. Filter by BOTH "Conforming" and "Not Inspected"
    const bothRes = filterWorkerFn({
      ...baseLookups,
      items,
      moduleType: 'production',
      langCode: 'en',
      allHeaderKeys,
      colFilters: { _qc_status: ['Conforming', 'Not Inspected'] },
    });
    expect(bothRes.filteredIds).toEqual([5001, 5002, 5003]);
    expect(bothRes.totals.totalWeight).toBe(2150);

    // 5. Filter by additional status "Non-Conforming"
    const failRes = filterWorkerFn({
      ...baseLookups,
      items,
      moduleType: 'production',
      langCode: 'en',
      allHeaderKeys,
      colFilters: { _qc_status: ['Non-Conforming'] },
    });
    expect(failRes.filteredIds).toEqual([5004]);
    expect(failRes.totals.totalPrice).toBe(1500);

    // 6. extractColumnOptions sync helper parity (also skips null / blank)
    const syncCols = extractColumnOptions(items, ['_qc_status']);
    expect(syncCols.options._qc_status).toEqual(['Conforming', 'Non-Conforming', 'Not Inspected']);
    expect(syncCols.counts._qc_status).toEqual({
      Conforming: 1,
      'Not Inspected': 2,
      'Non-Conforming': 1,
    });
  });

  it('matches _qc_status via searchQuery and colFilters across charge, production, and shipping (worker + sync parity + Blob Worker)', async () => {
    const chargeItems = [
      { id: 1, date: '2026-09-01', charge_category_id: 10, total_weight: 500, total_price: 2500, _qc_status: 'Conforme', detail_charges: [{ id: 11, warehouse_id: 1, stockable_type: 'FishType', stockable_id: 101, weight: 500, weight_invoice: 500, total_price: 2500, nbr_box: 25 }] },
      { id: 2, date: '2026-09-02', charge_category_id: 10, total_weight: 400, total_price: 2000, _qc_status: 'Non contrôlé', detail_charges: [{ id: 12, warehouse_id: 1, stockable_type: 'FishType', stockable_id: 102, weight: 400, weight_invoice: 400, total_price: 2000, nbr_box: 20 }] },
    ];
    const shippingItems = [
      { id: 10, date: '2026-09-01', shipping_category_id: 20, total_weight: 800, total_price: 6400, _qc_status: 'Conforming', detail_shippings: [{ id: 101, warehouse_id: 1, stockable_type: 'FishType', stockable_id: 101, weight: 800, total_price: 6400, nbr_box: 40 }] },
      { id: 11, date: '2026-09-02', shipping_category_id: 20, total_weight: 300, total_price: 2400, _qc_status: 'No inspeccionado', detail_shippings: [{ id: 102, warehouse_id: 2, stockable_type: 'FishType', stockable_id: 104, weight: 300, total_price: 2400, nbr_box: 15 }] },
    ];

    // Charge search & colFilter in FR
    const chargeSearch = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      langCode: 'fr',
      allHeaderKeys: ['_qc_status'],
      searchQuery: 'non contrôlé',
    });
    expect(chargeSearch.filteredIds).toEqual([2]);
    expect(chargeSearch.hasDetailFilter).toBe(false); // parent-level match, NOT detail-narrowed
    const chargeSyncDetail = filterDetailsForItem(chargeItems[1], {
      moduleType: 'charge',
      searchQuery: 'non contrôlé',
      lookups: baseLookups,
      lang: 'fr',
    });
    expect(chargeSyncDetail.isDetailNarrowed).toBe(false);
    expect(chargeSyncDetail.matchedCount).toBe(1);

    const chargeCol = filterWorkerFn({
      ...baseLookups,
      items: chargeItems,
      moduleType: 'charge',
      langCode: 'fr',
      allHeaderKeys: ['_qc_status'],
      colFilters: { _qc_status: ['Conforme'] },
    });
    expect(chargeCol.filteredIds).toEqual([1]);
    expect(chargeCol.filterOptionCounts._qc_status).toEqual({
      Conforme: 1,
      'Non contrôlé': 1,
    });

    // Production search on _qc_status
    const prodItems = makeQcProductionItems();
    const prodSearch = filterWorkerFn({
      ...baseLookups,
      items: prodItems,
      moduleType: 'production',
      langCode: 'en',
      searchQuery: 'not inspected',
    });
    expect(prodSearch.filteredIds).toEqual([5002, 5003]);
    expect(prodSearch.hasDetailFilter).toBe(false);
    const prodSyncTotals = computeDetailTotalsForItems([prodItems[1], prodItems[2]], {
      moduleType: 'production',
      searchQuery: 'not inspected',
      lookups: baseLookups,
      lang: 'en',
    });
    expect(prodSyncTotals).toEqual(prodSearch.detailTotals);

    // Shipping search & colFilter
    const shipSearch = filterWorkerFn({
      ...baseLookups,
      items: shippingItems,
      moduleType: 'shipping',
      langCode: 'es',
      allHeaderKeys: ['_qc_status'],
      searchQuery: 'no inspeccionado',
    });
    expect(shipSearch.filteredIds).toEqual([11]);
    expect(shipSearch.hasDetailFilter).toBe(false);

    // Blob Worker serialization + createListWorker sync fallback parity
    const isolated = new Function(`return (${filterWorkerFn.toString()})`)();
    const isolatedRes = isolated({
      ...baseLookups,
      items: prodItems,
      moduleType: 'production',
      allHeaderKeys: ['_qc_status'],
      colFilters: { _qc_status: ['Not Inspected'] },
    });
    expect(isolatedRes.filteredIds).toEqual([5002, 5003]);
    expect(isolatedRes.filterOptions._qc_status).toEqual(['Conforming', 'Non-Conforming', 'Not Inspected']);

    delete globalThis.Worker;
    const worker = createListWorker({ window: globalThis });
    const workerRes = await worker.run({
      ...baseLookups,
      items: prodItems,
      moduleType: 'production',
      allHeaderKeys: ['_qc_status'],
      colFilters: { _qc_status: ['Conforming', 'Non-Conforming'] },
    });
    expect(workerRes.filteredIds).toEqual([5001, 5004]);
    expect(workerRes.filterOptionCounts._qc_status).toEqual({
      Conforming: 1,
      'Not Inspected': 2,
      'Non-Conforming': 1,
    });
  });
});

describe('secondaryPackagingStats packaging consumption cleanup & aggregation', () => {
  it('omits zeroed legacy PackageSecondaryConfig rows on empty datasets and productions without packaging', () => {
    const legacyZeroSeeds = {
      caisses: { key: 'caisses', name: 'caisses', unit: 'U', qte: 0, total_cost: 0, unit_price: 0, is_custom: false },
      cellophane: { key: 'cellophane', name: 'cellophane', unit: 'Kg', qte: 0, total_cost: 0, unit_price: 0, is_custom: false },
      plastique: { key: 'plastique', name: 'plastique', unit: 'Kg', qte: 0, total_cost: 0, unit_price: 0, is_custom: false },
      strapex: { key: 'strapex', name: 'strapex', unit: 'm', qte: 0, total_cost: 0, unit_price: 0, is_custom: false },
      palletes: { key: 'palletes', name: 'palletes', unit: 'U', qte: 0, total_cost: 0, unit_price: 0, is_custom: false },
      scotch: { key: 'scotch', name: 'scotch', unit: 'Rouleau', qte: 0, total_cost: 0, unit_price: 0, is_custom: false },
    };

    // 1. Empty items list -> components MUST be [] (never 6 zeroed legacy rows)
    const emptyRes = filterWorkerFn({
      ...baseLookups,
      items: [],
      moduleType: 'production',
      secondaryPackagingComps: legacyZeroSeeds,
    });
    expect(emptyRes.secondaryPackagingStats).toEqual({
      components: [],
      grandTotal: 0,
      totalBoxes: 0,
      manualCount: 0,
      autoCount: 0,
      noneCount: 0,
    });

    // 2. Non-empty production with zero packaging -> components MUST be []
    const noneRes = filterWorkerFn({
      ...baseLookups,
      items: [
        {
          id: 7001,
          date: '2026-09-10',
          production_category_id: 20,
          production_type: 'guano',
          total_weight: 500,
          total_price: 2000,
          total_secondary_packaging_cost: 0,
          secondary_packaging_mode: 'none',
          secondary_packaging_breakdown: null,
          detail_production_packages: [],
          detail_productions: [],
        },
      ],
      moduleType: 'production',
      secondaryPackagingComps: legacyZeroSeeds,
    });
    expect(noneRes.secondaryPackagingStats.components).toEqual([]);
    expect(noneRes.secondaryPackagingStats.grandTotal).toBe(0);
    expect(noneRes.secondaryPackagingStats.noneCount).toBe(1);
  });

  it('aggregates strictly from user-entered packaging articles (secondary_packaging_breakdown & detail_production_packages), ignores legacy automatic detail_productions.secondary_packaging_details, and sorts by total_cost DESC, qte DESC', () => {
    const pkgLookups = {
      ...baseLookups,
      packageTypes: [
        { id: 301, name: 'Carton 20kg', name_en: 'Carton 20kg', name_fr: 'Carton 20kg' },
        { id: 302, name: 'Polybag 1kg', name_en: 'Polybag 1kg', name_fr: 'Sachet 1kg' },
        { id: 303, name: 'Stretch Film', name_en: 'Stretch Film', name_fr: 'Film étirable' },
      ],
    };

    const items = [
      {
        // Production A: manual mode WITH backend secondary_packaging_breakdown AND detail_production_packages
        // MUST aggregate from breakdown ONLY (zero double-counting!) and skip any 0-qty/0-cost entries.
        id: 7101,
        date: '2026-09-12',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 1000,
        total_price: 9000,
        total_secondary_packaging_cost: 530,
        secondary_packaging_mode: 'manual',
        secondary_packaging_breakdown: {
          mode: 'manual',
          nbr_box: 50,
          consumed_quantity: 150,
          total_cost: 530,
          components: [
            { key: 'pkg_301', name: 'Carton 20kg', unit: 'pcs', qte: 50, unit_price: 8, total_cost: 400, is_custom: true, package_type_id: 301 },
            { key: 'pkg_302', name: 'Polybag 1kg', unit: 'pcs', qte: 100, unit_price: 1.3, total_cost: 130, is_custom: true, package_type_id: 302 },
            { key: 'scotch', name: 'scotch', unit: 'Rouleau', qte: 0, unit_price: 0, total_cost: 0, is_custom: false, package_type_id: null },
          ],
        },
        detail_production_packages: [
          { id: 1, package_type_id: 301, nbr_box: 50, multiplier: 1, consumed_quantity: 50 },
          { id: 2, package_type_id: 302, nbr_box: 50, multiplier: 2, consumed_quantity: 100 },
        ],
        detail_productions: [],
      },
      {
        // Production B: manual mode WITHOUT breakdown -> falls back cleanly to detail_production_packages
        id: 7102,
        date: '2026-09-13',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 600,
        total_price: 5400,
        total_secondary_packaging_cost: 240,
        secondary_packaging_mode: 'manual',
        secondary_packaging_breakdown: null,
        detail_production_packages: [
          { id: 3, package_type_id: 301, nbr_box: 30, multiplier: 1, consumed_quantity: 30, unit_price: 8, total_cost: 240 },
          { id: 4, package_type_id: 303, nbr_box: 10, multiplier: 1, consumed_quantity: 10, unit_price: 0, total_cost: 0 },
        ],
        detail_productions: [],
      },
      {
        // Production C: legacy automatic record with detail_productions.secondary_packaging_details
        // and NO user-entered detail_production_packages -> MUST NOT be counted as Packaging Consumption!
        id: 7103,
        date: '2026-09-14',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 400,
        total_price: 3600,
        total_secondary_packaging_cost: 150,
        secondary_packaging_mode: 'automatic',
        secondary_packaging_breakdown: null,
        detail_production_packages: [],
        detail_productions: [
          {
            id: 71031,
            warehouse_id: 1,
            stockable_type: 'FishType',
            stockable_id: 102,
            weight: 400,
            total_price: 3600,
            nbr_box: 25,
            secondary_packaging_cost: 150,
            secondary_packaging_details: {
              nbr_box: 25,
              caisses_qte: 1,
              caisses_price: 6,
              cellophane_qte: 0,
              cellophane_price: 0,
              plastique_qte: 0,
              plastique_price: 0,
              strapex_qte: 0,
              strapex_price: 0,
              palletes_qte: 0,
              palletes_price: 0,
              scotch_qte: 0,
              scotch_price: 0,
            },
          },
        ],
      },
      {
        // Production D: user-entered detail_production_packages WITH stale automatic breakdown
        // -> MUST resolve to manual and aggregate from detail_production_packages, ignoring stale automatic breakdown!
        id: 7104,
        date: '2026-09-15',
        production_category_id: 10,
        production_type: 'frozen',
        total_weight: 200,
        total_price: 1800,
        total_secondary_packaging_cost: 80,
        secondary_packaging_mode: null,
        secondary_packaging_breakdown: {
          mode: 'automatic',
          nbr_box: 99,
          total_cost: 999,
          components: [
            { key: 'caisses', name: 'caisses', unit: 'U', qte: 99, unit_price: 10, total_cost: 990, is_custom: false, package_type_id: null },
          ],
        },
        detail_production_packages: [
          { id: 5, package_type_id: 301, nbr_box: 10, multiplier: 1, consumed_quantity: 10, unit_price: 8, total_cost: 80 },
        ],
        detail_productions: [],
      },
    ];

    const res = filterWorkerFn({
      ...pkgLookups,
      items,
      moduleType: 'production',
      langCode: 'en',
    });

    const stats = res.secondaryPackagingStats;
    expect(stats.manualCount).toBe(3); // 7101, 7102, 7104
    expect(stats.autoCount).toBe(0);
    expect(stats.noneCount).toBe(1); // 7103 legacy automatic ignored
    expect(stats.totalBoxes).toBe(100); // 50 + (30 + 10) + 10
    expect(stats.grandTotal).toBe(850); // 530 + 240 + 80

    // ONLY user-entered non-zero components emitted; sorted by total_cost DESC, qte DESC!
    // pkg_301: 720 (50+30+10=90), pkg_302: 130 (100), pkg_303: 0 cost / 10 qte — ZERO legacy 'caisses'!
    expect(stats.components.map((c) => c.key)).toEqual(['pkg_301', 'pkg_302', 'pkg_303']);
    expect(stats.components).toEqual([
      { key: 'pkg_301', name: 'Carton 20kg', unit: 'pcs', qte: 90, total_cost: 720, unit_price: 8, is_custom: true, package_type_id: 301 },
      { key: 'pkg_302', name: 'Polybag 1kg', unit: 'pcs', qte: 100, total_cost: 130, unit_price: 1.3, is_custom: true, package_type_id: 302 },
      { key: 'pkg_303', name: 'Stretch Film', unit: 'pcs', qte: 10, total_cost: 0, unit_price: 0, is_custom: true, package_type_id: 303 },
    ]);

    // Verify Blob Worker zero-closure serialization stays clean after cleanup
    const isolated = new Function(`return (${filterWorkerFn.toString()})`)();
    const isoRes = isolated({
      ...pkgLookups,
      items,
      moduleType: 'production',
      langCode: 'en',
    });
    expect(isoRes.secondaryPackagingStats).toEqual(stats);
  });
});
