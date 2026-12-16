import { describe, it, expect, afterEach, vi } from 'vitest';
import { ref, reactive, nextTick } from 'vue';
import {
  workerTablePipeline,
  workerHierarchyPipeline,
  useWarehouseWorkerTable,
  useWarehouseHierarchyWorker,
  runOneShotTableWorker,
} from './useWarehouseWorkerTable.js';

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

describe('workerTablePipeline (pure)', () => {
  const sampleSnapshots = [
    { __idx: 0, f: { name: 'Sardine', wh: 'Chambre 2', partner: 'Atlas', qty: '100' }, s: ['Sardine', 'Chambre 2', 'Atlas'], n: { qty: 100, price: 200 } },
    { __idx: 1, f: { name: 'Sardine', wh: 'Chambre 10', partner: '-', qty: '250' }, s: ['Sardine', 'Chambre 10'], n: { qty: 250, price: 500 } },
    { __idx: 2, f: { name: 'Mackerel', wh: 'Chambre 2', partner: 'Atlas', qty: '50' }, s: ['Mackerel', 'Chambre 2', 'Atlas'], n: { qty: 50, price: 150 } },
    { __idx: 3, f: { name: 'Tuna', wh: 'Chambre 1', partner: '', qty: '-20' }, s: ['Tuna', 'Chambre 1'], n: { qty: -20, price: -40 } },
  ];

  it('handles empty and malformed payloads safely', () => {
    const resEmpty = workerTablePipeline({});
    expect(resEmpty).toEqual({
      indices: [],
      optionsByCol: {},
      countsByCol: {},
      totals: {},
      filteredCount: 0,
      totalCount: 0,
    });

    const resNull = workerTablePipeline(null);
    expect(resNull.filteredCount).toBe(0);
    expect(resNull.totalCount).toBe(0);
  });

  it('performs global search, cascading facets (including "-" and excluding ""), and totals', () => {
    const res = workerTablePipeline({
      rows: sampleSnapshots,
      filterKeys: ['name', 'wh', 'partner'],
      searchKeys: ['name', 'wh', 'partner'],
      numKeys: ['qty', 'price'],
      searchQuery: '  sardine ',
      colFilters: {},
      colSorts: [],
    });

    expect(res.indices).toEqual([0, 1]);
    expect(res.filteredCount).toBe(2);
    expect(res.totalCount).toBe(4);
    expect(res.totals).toEqual({ qty: 350, price: 700 });
    expect(res.optionsByCol.wh).toEqual(['Chambre 2', 'Chambre 10']); // natural numeric sort
    expect(res.optionsByCol.partner).toEqual(['-', 'Atlas']); // "-" included
    expect(res.countsByCol.partner).toEqual({ '-': 1, Atlas: 1 });
  });

  it('computes cascading facets using ONLY other columns filters', () => {
    const res = workerTablePipeline({
      rows: sampleSnapshots,
      filterKeys: ['name', 'wh', 'partner'],
      searchKeys: ['name', 'wh', 'partner'],
      numKeys: ['qty'],
      searchQuery: '',
      colFilters: { name: ['Sardine'], wh: ['Chambre 2'] },
      colSorts: [],
    });

    expect(res.indices).toEqual([0]);
    // For 'name', only wh='Chambre 2' applies -> Mackerel + Sardine
    expect(res.optionsByCol.name).toEqual(['Mackerel', 'Sardine']);
    expect(res.countsByCol.name).toEqual({ Mackerel: 1, Sardine: 1 });
    // For 'wh', only name='Sardine' applies -> Chambre 2 + Chambre 10
    expect(res.optionsByCol.wh).toEqual(['Chambre 2', 'Chambre 10']);
    expect(res.countsByCol.wh).toEqual({ 'Chambre 2': 1, 'Chambre 10': 1 });
    // For 'partner', both name='Sardine' and wh='Chambre 2' apply -> Atlas only
    expect(res.optionsByCol.partner).toEqual(['Atlas']);
    expect(res.countsByCol.partner).toEqual({ Atlas: 1 });
    // Unfiltered partner excludes empty string "" from row 3 when unfiltered
    const allRes = workerTablePipeline({
      rows: sampleSnapshots,
      filterKeys: ['partner'],
      numKeys: [],
    });
    expect(allRes.optionsByCol.partner).toEqual(['-', 'Atlas']);
  });

  it('sorts multi-column numeric and natural string columns', () => {
    const res = workerTablePipeline({
      rows: sampleSnapshots,
      filterKeys: [],
      numKeys: ['qty'],
      colFilters: {},
      colSorts: [
        { key: 'name', dir: 'asc', numeric: false },
        { key: 'qty', dir: 'desc', numeric: true },
      ],
    });
    // Mackerel (2), Sardine qty 250 (1), Sardine qty 100 (0), Tuna (3)
    expect(res.indices).toEqual([2, 1, 0, 3]);

    const numAsc = workerTablePipeline({
      rows: sampleSnapshots,
      filterKeys: [],
      numKeys: ['qty'],
      colSorts: [{ key: 'qty', dir: 'asc', numeric: true }],
    });
    // -20 (3), 50 (2), 100 (0), 250 (1)
    expect(numAsc.indices).toEqual([3, 2, 0, 1]);
  });
});

describe('useWarehouseWorkerTable', () => {
  const columns = [
    { key: 'lot', title: 'Lot', valueGetter: (r) => r.lot },
    { key: 'species', title: 'Species', valueGetter: (r) => r.species },
    { key: 'chamber', title: 'Chamber', valueGetter: (r) => r.chamber },
    { key: 'qty', title: 'Qty', numeric: true, valueGetter: (r) => String(r.qty), numGetter: (r) => r.qty },
  ];

  const makeRows = () => [
    { id: 1, lot: 'LOT-10', species: 'Sardine', chamber: 'C1', qty: 120, extra_cost: 15 },
    { id: 2, lot: 'LOT-2', species: 'Sardine', chamber: 'C2', qty: 80, extra_cost: 10 },
    { id: 3, lot: 'LOT-3', species: 'Mackerel', chamber: 'C1', qty: 200, extra_cost: 25 },
    { id: 4, lot: 'LOT-4', species: 'Anchovy', chamber: null, qty: 40, extra_cost: 5 },
  ];

  it('filters, cascades facets, computes totals (including extra sumKeys), and exposes chips', async () => {
    const rows = ref(makeRows());
    const searchQuery = ref('');

    const tbl = useWarehouseWorkerTable({
      rows,
      columns,
      searchQuery,
      sumKeys: ['qty', 'extra_cost'],
      defaultSort: [{ key: 'lot', dir: 'asc' }],
    });

    // Natural sort: LOT-2, LOT-3, LOT-4, LOT-10
    expect(tbl.filteredRows.value.map((r) => r.lot)).toEqual(['LOT-2', 'LOT-3', 'LOT-4', 'LOT-10']);
    expect(tbl.workerTotals.value).toEqual({ qty: 440, extra_cost: 55 });
    expect(tbl.filterOpts('chamber')).toEqual(['-', 'C1', 'C2']);
    expect(tbl.filterCountsFor('chamber')).toEqual({ '-': 1, C1: 2, C2: 1 });
    expect(tbl.activeFilterCount.value).toBe(0);
    expect(tbl.activeFilterChips.value).toEqual([]);

    // Apply column filter
    tbl.colFilters.species = ['Sardine'];
    await nextTick();
    expect(tbl.filteredRows.value.map((r) => r.id)).toEqual([2, 1]);
    expect(tbl.workerTotals.value).toEqual({ qty: 200, extra_cost: 25 });
    expect(tbl.activeFilterCount.value).toBe(1);
    expect(tbl.activeFilterChips.value).toEqual([
      { key: 'species', title: 'Species', count: 1, values: ['Sardine'] },
    ]);
    // Cascading options for chamber narrow to C1, C2 (no '-')
    expect(tbl.filterOpts('chamber')).toEqual(['C1', 'C2']);
    // Own column still retains all species options
    expect(tbl.filterOpts('species')).toEqual(['Anchovy', 'Mackerel', 'Sardine']);

    // Search + clearFilter + clearAllFilters
    searchQuery.value = 'LOT-10';
    await nextTick();
    expect(tbl.filteredRows.value.map((r) => r.id)).toEqual([1]);

    searchQuery.value = '';
    await nextTick();
    tbl.clearFilter('species');
    await nextTick();
    expect(tbl.filteredRows.value).toHaveLength(4);

    tbl.colFilters.chamber = ['C1'];
    tbl.colFilters.species = ['Mackerel'];
    await nextTick();
    expect(tbl.activeFilterCount.value).toBe(2);
    tbl.clearAllFilters();
    await nextTick();
    expect(tbl.activeFilterCount.value).toBe(0);
    expect(tbl.filteredRows.value).toHaveLength(4);
  });

  it('supports single & shift multi-column sorting and clearSorts', async () => {
    const rows = ref(makeRows());
    const tbl = useWarehouseWorkerTable({ rows, columns });

    tbl.toggleSort('species');
    await nextTick();
    expect(tbl.getSortDir('species')).toBe('asc');
    expect(tbl.getSortIdx('species')).toBe(1);

    // Shift-click adds secondary numeric sort
    tbl.toggleSort('qty', { shiftKey: true });
    await nextTick();
    expect(tbl.getSortIdx('species')).toBe(1);
    expect(tbl.getSortIdx('qty')).toBe(2);
    expect(tbl.getSortDir('qty')).toBe('asc');
    expect(tbl.filteredRows.value.map((r) => r.id)).toEqual([4, 3, 2, 1]);

    // Toggle qty to desc
    tbl.toggleSort('qty', { shiftKey: true });
    await nextTick();
    expect(tbl.getSortDir('qty')).toBe('desc');
    expect(tbl.filteredRows.value.map((r) => r.id)).toEqual([4, 3, 1, 2]);

    // Non-shift click replaces sorts
    tbl.toggleSort('lot');
    await nextTick();
    expect(tbl.getSortDir('species')).toBeNull();
    expect(tbl.getSortDir('lot')).toBe('asc');

    tbl.clearSorts();
    await nextTick();
    expect(tbl.colSorts.value).toEqual([]);
  });

  it('handles empty rows and runSeq stability with out-of-order async Worker responses', async () => {
    const rows = ref([]);
    const tblEmpty = useWarehouseWorkerTable({ rows, columns, sumKeys: ['qty'] });
    expect(tblEmpty.filteredRows.value).toEqual([]);
    expect(tblEmpty.workerTotals.value).toEqual({ qty: 0 });

    // Simulate browser Web Worker with out-of-order responses + CSP fallback
    const postedWorkers = [];
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:mock-worker');
    globalThis.URL.revokeObjectURL = vi.fn();
    globalThis.Worker = class MockWorker {
      constructor() {
        this.onmessage = null;
        this.onerror = null;
        postedWorkers.push(this);
      }
      postMessage(msg) {
        this.lastPayload = msg[0][0];
      }
      terminate() {
        this.terminated = true;
      }
    };

    const searchQuery = ref('');
    const asyncRows = ref(makeRows());
    const tbl = useWarehouseWorkerTable({ rows: asyncRows, columns, searchQuery, sumKeys: ['qty'] });

    // Initial worker (#0) is running
    expect(tbl.isWorkerBusy.value).toBe(true);
    const w0 = postedWorkers[0];

    // Trigger newer search before w0 finishes
    searchQuery.value = 'Mackerel';
    await nextTick();
    const w1 = postedWorkers[1];
    expect(w0.terminated).toBe(true);

    // w1 resolves with fresh Mackerel result
    const freshRes = workerTablePipeline(w1.lastPayload);
    w1.onmessage({ data: ['SUCCESS', freshRes] });
    await nextTick();
    await Promise.resolve();
    expect(tbl.filteredRows.value.map((r) => r.species)).toEqual(['Mackerel']);
    expect(tbl.isWorkerBusy.value).toBe(false);

    // Even if an older worker emits stale data afterwards, runSeq ignores it
    const staleRes = workerTablePipeline(w0.lastPayload);
    w0.onmessage({ data: ['SUCCESS', staleRes] });
    await nextTick();
    expect(tbl.filteredRows.value.map((r) => r.species)).toEqual(['Mackerel']);

    // Simulate Worker constructor throwing (e.g. CSP blocked) -> graceful sync fallback
    globalThis.Worker = class BlockedWorker {
      constructor() {
        throw new Error('CSP blocked Worker');
      }
    };
    searchQuery.value = 'Anchovy';
    await nextTick();
    await Promise.resolve();
    expect(tbl.filteredRows.value.map((r) => r.species)).toEqual(['Anchovy']);
    expect(tbl.isWorkerBusy.value).toBe(false);
  });
});

describe('useWarehouseHierarchyWorker & workerHierarchyPipeline', () => {
  const sampleGroups = () => [
    {
      group_key: 'FishFamily:1',
      name: 'Pelagic',
      group_type: 'fish_family',
      stock_in_qty: 300,
      remaining_qty: 200,
      articles: [
        { article_key: 'FishType:1', name: 'Sardine', unit: 'Kg', stock_in_qty: 200, remaining_qty: 150 },
        { article_key: 'FishType:2', name: 'Mackerel', unit: 'Kg', stock_in_qty: 100, remaining_qty: 50 },
      ],
    },
    {
      group_key: 'FishFamily:2',
      name: 'Cephalopod',
      group_type: 'fish_family',
      stock_in_qty: 120,
      remaining_qty: 90,
      articles: [
        { article_key: 'FishType:3', name: 'Octopus', unit: 'Kg', stock_in_qty: 120, remaining_qty: 90 },
      ],
    },
  ];

  const groupColumns = [
    { key: 'name', title: 'Classification', valueGetter: (g) => g.name },
    { key: 'remaining_qty', title: 'Remaining', numeric: true, valueGetter: (g) => String(g.remaining_qty), numGetter: (g) => g.remaining_qty },
  ];

  const articleColumns = [
    { key: 'name', title: 'Article', valueGetter: (a) => a.name },
    { key: 'remaining_qty', title: 'Remaining', numeric: true, valueGetter: (a) => String(a.remaining_qty), numGetter: (a) => a.remaining_qty },
  ];

  it('handles empty groups safely', () => {
    const emptyRes = workerHierarchyPipeline({ groups: [] });
    expect(emptyRes.matchedGroups).toEqual([]);
    expect(emptyRes.totals.groupCount).toBe(0);
    expect(emptyRes.totals.articleCount).toBe(0);
  });

  it('keeps parent group visible when article matches search or articleColFilters, and keeps all articles when group matches search', async () => {
    const groups = ref(sampleGroups());
    const searchQuery = ref('');

    const hw = useWarehouseHierarchyWorker({
      groups,
      groupColumns,
      articleColumns,
      groupSumKeys: ['stock_in_qty', 'remaining_qty'],
      articleSumKeys: ['stock_in_qty', 'remaining_qty'],
      searchQuery,
    });

    expect(hw.filteredGroups.value).toHaveLength(2);
    expect(hw.workerTotals.value.groupCount).toBe(2);
    expect(hw.workerTotals.value.articleCount).toBe(3);
    expect(hw.workerTotals.value.articles.remaining_qty).toBe(290);

    // Group match keeps ALL its articles when no articleColFilters
    searchQuery.value = 'Pelagic';
    await nextTick();
    expect(hw.filteredGroups.value).toHaveLength(1);
    expect(hw.filteredGroups.value[0].articles.map((a) => a.name)).toEqual(['Sardine', 'Mackerel']);

    // Article-only match keeps parent group visible with ONLY matching article
    searchQuery.value = 'Octopus';
    await nextTick();
    expect(hw.filteredGroups.value).toHaveLength(1);
    expect(hw.filteredGroups.value[0].name).toBe('Cephalopod');
    expect(hw.filteredGroups.value[0].articles.map((a) => a.name)).toEqual(['Octopus']);
    expect(hw.workerTotals.value.articles.remaining_qty).toBe(90);

    // Article column filter keeps parent group visible & updates group facet options
    searchQuery.value = '';
    hw.articleColFilters.name = ['Mackerel'];
    await nextTick();
    expect(hw.filteredGroups.value).toHaveLength(1);
    expect(hw.filteredGroups.value[0].name).toBe('Pelagic');
    expect(hw.filteredGroups.value[0].articles.map((a) => a.name)).toEqual(['Mackerel']);
    expect(hw.groupFilterOpts('name')).toEqual(['Pelagic']);
    expect(hw.articleFilterOpts('name')).toEqual(['Mackerel', 'Octopus', 'Sardine']);

    // Group filter narrows Tier 2 article options and excludes parent even if article filter matched
    hw.groupColFilters.name = ['Cephalopod'];
    await nextTick();
    expect(hw.filteredGroups.value).toEqual([]);
    expect(hw.articleFilterOpts('name')).toEqual(['Octopus']);

    // Active filter chips & clearFilter / clearAllFilters
    expect(hw.activeFilterCount.value).toBe(2);
    expect(hw.activeFilterChips.value.map((c) => c.tier)).toEqual(['group', 'article']);
    hw.clearFilter('name', 'group');
    await nextTick();
    expect(hw.filteredGroups.value).toHaveLength(1);
    hw.clearAllFilters();
    await nextTick();
    expect(hw.activeFilterCount.value).toBe(0);
    expect(hw.filteredGroups.value).toHaveLength(2);
  });

  it('sorts both Tier 1 groups and Tier 2 articles', async () => {
    const groups = ref(sampleGroups());
    const hw = useWarehouseHierarchyWorker({
      groups,
      groupColumns,
      articleColumns,
      groupSumKeys: ['remaining_qty'],
      articleSumKeys: ['remaining_qty'],
    });

    hw.toggleGroupSort('remaining_qty');
    hw.toggleArticleSort('remaining_qty');
    await nextTick();

    expect(hw.getGroupSortDir('remaining_qty')).toBe('asc');
    expect(hw.getGroupSortIdx('remaining_qty')).toBe(1);
    expect(hw.getArticleSortDir('remaining_qty')).toBe('asc');
    expect(hw.getArticleSortIdx('remaining_qty')).toBe(1);

    // Cephalopod (90) before Pelagic (200); Mackerel (50) before Sardine (150)
    expect(hw.filteredGroups.value.map((g) => g.name)).toEqual(['Cephalopod', 'Pelagic']);
    expect(hw.filteredGroups.value[1].articles.map((a) => a.name)).toEqual(['Mackerel', 'Sardine']);
  });
});

describe('runOneShotTableWorker', () => {
  it('executes workerTablePipeline with reactive Vue Proxies sanitized and handles concurrent calls', async () => {
    const reactiveFilters = reactive({ status: ['Active'] });
    const reactiveSorts = ref([{ key: 'qty', dir: 'desc', numeric: true }]);

    const payloadA = {
      rows: [
        { __idx: 0, f: { lot: 'L1', status: 'Active' }, s: ['L1', 'Active'], n: { qty: 10 } },
        { __idx: 1, f: { lot: 'L2', status: 'Empty' }, s: ['L2', 'Empty'], n: { qty: 50 } },
        { __idx: 2, f: { lot: 'L3', status: 'Active' }, s: ['L3', 'Active'], n: { qty: 30 } },
      ],
      filterKeys: ['lot', 'status'],
      searchKeys: ['lot', 'status'],
      numKeys: ['qty'],
      searchQuery: '',
      colFilters: reactiveFilters,
      colSorts: reactiveSorts.value,
    };

    const payloadB = {
      rows: [{ __idx: 0, f: { lot: 'B1' }, s: ['B1'], n: { qty: 7 } }],
      filterKeys: ['lot'],
      numKeys: ['qty'],
      searchQuery: '',
      colFilters: {},
      colSorts: [],
    };

    const [resA, resB] = await Promise.all([
      runOneShotTableWorker(payloadA),
      runOneShotTableWorker(payloadB),
    ]);

    expect(resA.indices).toEqual([2, 0]);
    expect(resA.totals).toEqual({ qty: 40 });
    expect(resA.optionsByCol.status).toEqual(['Active', 'Empty']);
    expect(resB.indices).toEqual([0]);
    expect(resB.totals).toEqual({ qty: 7 });
  });

  it('falls back to synchronous execution if Worker throws in browser environment', async () => {
    globalThis.Worker = class BrokenWorker {
      constructor() {
        throw new Error('Worker disabled');
      }
    };

    const res = await runOneShotTableWorker({
      rows: [{ __idx: 0, f: { lot: 'X1' }, s: ['X1'], n: { qty: 12 } }],
      filterKeys: ['lot'],
      numKeys: ['qty'],
    });

    expect(res.indices).toEqual([0]);
    expect(res.totals).toEqual({ qty: 12 });
  });

  it('serializes workerTablePipeline and workerHierarchyPipeline with zero outer closures', () => {
    const isolatedFlat = new Function(`return (${workerTablePipeline.toString()})`)();
    const flatRes = isolatedFlat({
      rows: [{ __idx: 0, f: { a: 'hello' }, s: ['hello'], n: { v: 3 } }],
      filterKeys: ['a'],
      numKeys: ['v'],
      searchQuery: 'hel',
      colFilters: {},
      colSorts: [],
    });
    expect(flatRes.indices).toEqual([0]);
    expect(flatRes.totals).toEqual({ v: 3 });

    const isolatedHier = new Function(`return (${workerHierarchyPipeline.toString()})`)();
    const hierRes = isolatedHier({
      groups: [
        {
          __idx: 0,
          f: { name: 'Fam' },
          s: ['Fam'],
          n: { qty: 5 },
          articles: [{ __idx: 0, f: { name: 'Art' }, s: ['Art'], n: { qty: 5 } }],
        },
      ],
      groupFilterKeys: ['name'],
      articleFilterKeys: ['name'],
      groupNumKeys: ['qty'],
      articleNumKeys: ['qty'],
      searchQuery: 'art',
    });
    expect(hierRes.matchedGroups).toEqual([{ __idx: 0, articleIndices: [0] }]);
    expect(hierRes.totals.articles).toEqual({ qty: 5 });
  });
});
