import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { reactive, computed, watch, nextTick } from 'vue';
import { parse, compileScript, compileTemplate, compileStyle } from '@vue/compiler-sfc';

const mockSnackbars = [];
const mockMainStore = {
  lang: { short: 'en', code: 'en' },
  add_snackbar: vi.fn((payload) => {
    mockSnackbars.push(payload);
  }),
};

vi.mock('vue/server-renderer', () => ({
  ssrRenderAttrs: () => '',
  ssrRenderClass: () => '',
  ssrRenderStyle: () => '',
  ssrRenderComponent: () => '',
  ssrRenderSlot: () => '',
  ssrRenderList: () => '',
  ssrInterpolate: () => '',
  ssrRenderAttr: () => '',
  ssrIncludeBooleanAttr: () => '',
}));

vi.mock('@/components/common/TableColumnFilter.vue', () => ({
  default: { name: 'TableColumnFilter' },
}));
vi.mock('@/components/common/TableColumnManager.vue', () => ({
  default: { name: 'TableColumnManager' },
}));
vi.mock('@/components/common/TableEmptyState.vue', () => ({
  default: { name: 'TableEmptyState' },
}));

vi.mock('@/stores/Main', () => ({
  useMain: () => mockMainStore,
}));

import ErpDataTable, {
  parseHexColor,
  isLightHexColor,
  lightenHexForDark,
  DENSITY_ROW_HEIGHTS,
} from './ErpDataTable.vue';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '../../../..');

function createMockStorage() {
  const store = new Map();
  return {
    getItem: vi.fn((k) => (store.has(k) ? store.get(k) : null)),
    setItem: vi.fn((k, v) => {
      store.set(k, String(v));
    }),
    removeItem: vi.fn((k) => {
      store.delete(k);
    }),
    clear: vi.fn(() => {
      store.clear();
    }),
    _map: store,
  };
}

function createMockWindowAndDocument() {
  const captureListeners = new Map();
  const bubbleListeners = new Map();
  const dispatchedEvents = [];

  const mockWin = {
    addEventListener: vi.fn((type, fn, capture = false) => {
      const bucket = capture ? captureListeners : bubbleListeners;
      if (!bucket.has(type)) bucket.set(type, new Set());
      bucket.get(type).add(fn);
    }),
    removeEventListener: vi.fn((type, fn, capture = false) => {
      const bucket = capture ? captureListeners : bubbleListeners;
      bucket.get(type)?.delete(fn);
    }),
    dispatchEvent: vi.fn((ev) => {
      dispatchedEvents.push(ev);
      return true;
    }),
    requestAnimationFrame: vi.fn((cb) => {
      cb();
      return 1;
    }),
    cancelAnimationFrame: vi.fn(),
    ResizeObserver: undefined,
    _captureListeners: captureListeners,
    _bubbleListeners: bubbleListeners,
    _dispatchedEvents: dispatchedEvents,
  };

  const bodyClasses = new Set();
  const docElClasses = new Set();
  const mockDoc = {
    body: {
      style: { overflow: '', cursor: '', userSelect: '' },
      classList: {
        add: vi.fn((c) => bodyClasses.add(c)),
        remove: vi.fn((c) => bodyClasses.delete(c)),
        contains: (c) => bodyClasses.has(c),
      },
    },
    documentElement: {
      classList: {
        add: vi.fn((c) => docElClasses.add(c)),
        remove: vi.fn((c) => docElClasses.delete(c)),
        contains: (c) => docElClasses.has(c),
      },
    },
  };

  return { mockWin, mockDoc, bodyClasses };
}

/**
 * Instantiates ErpDataTable's real Options API reactivity (props + data + computed + methods + watchers + lifecycle)
 * cleanly in Node Vitest without requiring jsdom or @vue/test-utils.
 */
function createErpTableVm(
  propsInput = {},
  { inDialog = false, containerHeight = 420, route = null } = {}
) {
  const emitted = {};
  const propDefs = ErpDataTable.props || {};
  const resolvedProps = {};

  for (const [key, def] of Object.entries(propDefs)) {
    if (key in propsInput && propsInput[key] !== undefined) {
      resolvedProps[key] = propsInput[key];
    } else if (def && 'default' in def) {
      const isFuncProp = def.type === Function || (Array.isArray(def.type) && def.type.includes(Function));
      resolvedProps[key] = typeof def.default === 'function' && !isFuncProp ? def.default() : def.default;
    } else {
      resolvedProps[key] = undefined;
    }
  }

  const state = reactive(resolvedProps);
  const rawData = ErpDataTable.data.call(state);
  Object.assign(state, rawData);

  const vm = state;
  vm.$t = (k) => k;
  vm.$nextTick = (cb) => (cb ? nextTick().then(cb) : nextTick());
  vm.$emit = (event, ...args) => {
    if (!emitted[event]) emitted[event] = [];
    emitted[event].push(args);
  };
  vm.$watch = (source, cb, opts) => watch(source, cb, { flush: 'sync', ...(opts || {}) });
  if (route) {
    vm.$route = route;
  }
  vm.$refs = {
    tableWrap: {
      clientHeight: containerHeight,
      scrollWidth: 1200,
      scrollTop: 0,
      isConnected: true,
    },
  };
  vm.$el = {
    closest: (selector) => (inDialog && selector === '.v-overlay__content' ? {} : null),
  };

  // Bind real methods
  for (const [name, fn] of Object.entries(ErpDataTable.methods || {})) {
    vm[name] = fn.bind(vm);
  }

  // Bind real Vue computed properties
  const computedRefs = {};
  for (const [name, def] of Object.entries(ErpDataTable.computed || {})) {
    const getter = typeof def === 'function' ? def : def.get;
    computedRefs[name] = computed(() => getter.call(vm));
    Object.defineProperty(vm, name, {
      enumerable: true,
      configurable: true,
      get() {
        return computedRefs[name].value;
      },
    });
  }

  // Wire watchers from ErpDataTable.watch
  const stopHandles = [];
  for (const [key, def] of Object.entries(ErpDataTable.watch || {})) {
    const handler = typeof def === 'function' ? def : def.handler;
    const opts = typeof def === 'object' ? { deep: def.deep, immediate: def.immediate, flush: 'sync' } : { flush: 'sync' };
    const stop = watch(
      () => vm[key],
      (newVal, oldVal) => handler.call(vm, newVal, oldVal),
      opts
    );
    stopHandles.push(stop);
  }

  // Run mounted lifecycle
  ErpDataTable.mounted.call(vm);

  return {
    vm,
    emitted,
    deactivate() {
      ErpDataTable.deactivated.call(vm);
    },
    activate() {
      ErpDataTable.activated.call(vm);
    },
    unmount() {
      ErpDataTable.beforeUnmount.call(vm);
      stopHandles.forEach((s) => s());
    },
  };
}

let origWindow;
let origDocument;
let origLocalStorage;
let origRAF;
let origCAF;

beforeEach(() => {
  origWindow = globalThis.window;
  origDocument = globalThis.document;
  origLocalStorage = globalThis.localStorage;
  origRAF = globalThis.requestAnimationFrame;
  origCAF = globalThis.cancelAnimationFrame;

  const { mockWin, mockDoc } = createMockWindowAndDocument();
  globalThis.window = mockWin;
  globalThis.document = mockDoc;
  globalThis.localStorage = createMockStorage();
  globalThis.requestAnimationFrame = mockWin.requestAnimationFrame;
  globalThis.cancelAnimationFrame = mockWin.cancelAnimationFrame;

  mockSnackbars.length = 0;
  mockMainStore.add_snackbar.mockClear();
});

afterEach(() => {
  globalThis.window = origWindow;
  globalThis.document = origDocument;
  globalThis.localStorage = origLocalStorage;
  globalThis.requestAnimationFrame = origRAF;
  globalThis.cancelAnimationFrame = origCAF;
  vi.restoreAllMocks();
});

describe('ErpDataTable SFC Compilation, Contract & App SCSS Integration', () => {
  const sfcPath = path.join(ROOT_DIR, 'resources/js/components/common/ErpDataTable.vue');
  const sfcSource = fs.readFileSync(sfcPath, 'utf8');
  const appScssSource = fs.readFileSync(path.join(ROOT_DIR, 'resources/css/app.scss'), 'utf8');

  it('compiles template, script, and scoped styles with @vue/compiler-sfc with zero errors', () => {
    const { descriptor, errors } = parse(sfcSource, { filename: 'ErpDataTable.vue' });
    expect(errors).toEqual([]);
    const compiledScript = compileScript(descriptor, { id: 'erp-data-table-spec' });
    const compiledTpl = compileTemplate({
      source: descriptor.template.content,
      filename: 'ErpDataTable.vue',
      id: 'erp-data-table-spec',
      compilerOptions: { bindingMetadata: compiledScript.bindings },
    });
    expect(compiledTpl.errors).toEqual([]);
    for (const styleBlock of descriptor.styles) {
      const compiledStyle = compileStyle({
        source: styleBlock.content,
        filename: 'ErpDataTable.vue',
        id: 'data-v-erp-dt',
        scoped: styleBlock.scoped,
      });
      expect(compiledStyle.errors).toEqual([]);
    }
  });

  it('contains ZERO forbidden info color usages and implements all required slots, methods, and CSS hooks', () => {
    expect(sfcSource).not.toMatch(/color\s*=\s*['"]info['"]/);
    expect(sfcSource).not.toMatch(/color\s*:\s*['"]info['"]/);
    expect(sfcSource).not.toContain('text-info');

    // Required child components & template hooks
    expect(sfcSource).toContain('<TableColumnFilter');
    expect(sfcSource).toContain('<TableColumnManager');
    expect(sfcSource).toContain('<TableEmptyState');
    expect(sfcSource).toContain('class="erp-dt-table-wrap"');
    expect(sfcSource).toContain('<Teleport');
    expect(sfcSource).toContain(':to="fullscreenTeleportTarget || \'body\'"');
    expect(sfcSource).toContain(':disabled="!isExpandedView || effectiveFullscreenInDialog || !fullscreenTeleportTarget"');
    expect(sfcSource).toMatch(/class="erp-dt-container"[\s\S]{0,120}:style="rootCssVars"/);
    expect(sfcSource).toMatch(/\.erp-dt-root,\s*\.erp-dt-container\s*\{[^}]*font-family:\s*'Inter',\s*sans-serif;/);
    expect(sfcSource).toContain('erp-dt-fullscreen-mode');
    expect(sfcSource).toMatch(/\.erp-dt-fullscreen-mode\s*\{[^}]*z-index:\s*999\s*!important/);
    expect(sfcSource).toContain('erp-th-dragover');
    expect(sfcSource).toContain('virtual-spacer-row');
    expect(sfcSource).toContain('z-index: 2500 !important');
    expect(sfcSource).toContain('this.$route?.fullPath');
    expect(sfcSource).toMatch(/deactivated\(\)\s*\{[\s\S]*?this\.exitExpandedView\(\)/);

    // Required slots
    for (const slotName of [
      ':name="`item.${h.key}`"',
      'name="toolbar-left-extra"',
      'name="toolbar-right-extra"',
      'name="toolbar-below"',
      'name="bulk-actions"',
      'name="fullscreen-kpis"',
      'name="expanded-row"',
      'name="footer"',
      ':name="`footer.${h.key}`"',
      'name="loading"',
      'name="no-data"',
    ]) {
      expect(sfcSource).toContain(slotName);
    }

    // #toolbar-below lives inside .erp-dt-toolbar (so it stays in fullscreen container) with required slot props
    const toolbarMatch = sfcSource.match(
      /<div[^>]*class="erp-dt-toolbar[^"]*"[^>]*>[\s\S]*?<slot[\s\S]*?name="toolbar-below"[\s\S]*?<\/slot>[\s\S]*?<\/div>\s*\n\s*<!-- Active Multi-Sorts Strip -->/
    );
    expect(toolbarMatch).toBeTruthy();
    const toolbarBelowMatch = sfcSource.match(/<slot\s+name="toolbar-below"[\s\S]*?<\/slot>/);
    expect(toolbarBelowMatch).toBeTruthy();
    for (const propBinding of [
      ':selected="selected"',
      ':selected-items="selectedItems"',
      ':clear-selection="clearSelection"',
      ':filtered-items="sortedItems"',
      ':is-fullscreen="isExpandedView"',
    ]) {
      expect(toolbarBelowMatch[0]).toContain(propBinding);
    }

    // row-contextmenu emit declaration & <tr class="erp-dt-row"> binding
    expect(ErpDataTable.emits).toContain('row-contextmenu');
    expect(sfcSource).toContain('@contextmenu="$emit(\'row-contextmenu\', { item, event: $event })"');

    // Exposed methods
    for (const methodName of [
      'clearAllFilters',
      'clearColFilters',
      'clearColSorts',
      'resetTableConfig',
      'exportToExcel',
      'exportToCsv',
    ]) {
      expect(typeof ErpDataTable.methods[methodName]).toBe('function');
    }

    // app.scss integration: sleek scrollbar (light + dark) & fullscreen drawer transition list
    const scrollbarWrapMatches = appScssSource.match(/\.erp-dt-table-wrap,/g) || [];
    expect(scrollbarWrapMatches.length).toBeGreaterThanOrEqual(2);
    expect(appScssSource).toContain('.erp-dt-fullscreen-mode,');
  });
});

describe('ErpDataTable — Zero Pagination by Default & Optional Pagination', () => {
  const headers = [
    { key: 'name', title: 'Name' },
    { key: 'code', title: 'Code' },
    { key: 'actions', title: 'Actions' },
  ];

  it('defaults showPagination to false and renders ALL rows directly when <= virtualThreshold', () => {
    const items = Array.from({ length: 40 }, (_, i) => ({
      id: i + 1,
      name: `Item ${i + 1}`,
      code: `C-${i + 1}`,
    }));

    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_zero_pagination',
      headers,
      items,
    });

    expect(vm.showPagination).toBe(false);
    expect(vm.isVirtualActive).toBe(false);
    expect(vm.renderedItems).toHaveLength(40);
    expect(vm.virtualTopHeight).toBe(0);
    expect(vm.virtualBottomHeight).toBe(0);
    expect(vm.rowIndexOffset).toBe(0);

    unmount();
  });

  it('supports optional client pagination when showPagination is explicitly enabled', () => {
    const items = Array.from({ length: 35 }, (_, i) => ({
      id: i + 1,
      name: `Item ${i + 1}`,
      code: `C-${i + 1}`,
    }));

    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_opt_pagination',
      headers,
      items,
      showPagination: true,
      itemsPerPage: 10,
    });

    expect(vm.isVirtualActive).toBe(false);
    expect(vm.totalPages).toBe(4);
    expect(vm.renderedItems).toHaveLength(10);
    expect(vm.rowIndexOffset).toBe(0);

    vm.currentPage = 2;
    expect(vm.renderedItems[0].id).toBe(11);
    expect(vm.rowIndexOffset).toBe(10);

    vm.currentPage = 4;
    expect(vm.renderedItems).toHaveLength(5);

    unmount();
  });
});

describe('ErpDataTable — Header Column Filtering (Scalars, Falsy Booleans, Multi-Tag Arrays)', () => {
  const headers = [
    { key: 'name', title: 'Name' },
    { key: 'enabled', title: 'Enabled' },
    { key: 'rate', title: 'Rate' },
    { key: 'regimes', title: 'Allowed Regimes' },
    { key: 'warehouses', title: 'Warehouses' },
    { key: 'actions', title: 'Actions' },
  ];

  const items = [
    {
      id: 1,
      name: 'Alpha',
      enabled: true,
      rate: 0,
      regimes: ['Company Stock', 'Packaging Stock'],
      warehouses: [{ name: 'Chambre 1' }, { name: 'Chambre 2' }],
    },
    {
      id: 2,
      name: 'Beta',
      enabled: false,
      rate: 15,
      regimes: ['Client Custody'],
      warehouses: [{ name: 'Chambre 2' }, { name: 'Chambre 2' }], // duplicate within same row
    },
    {
      id: 3,
      name: 'Gamma',
      enabled: false,
      rate: 0,
      regimes: ['Company Stock'],
      warehouses: [],
    },
  ];

  it('never skips falsy booleans (false/No) or zero (0) and computes full-dataset counts', () => {
    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_falsy_filters',
      headers,
      items,
      getColumnValue: (item, key) => {
        if (key === 'enabled') return item.enabled; // returns boolean false!
        if (key === 'rate') return item.rate; // returns number 0!
        if (key === 'regimes') return item.regimes; // returns string[]!
        return undefined;
      },
    });

    // Boolean false is preserved in options & counts
    expect(vm.getFilterOptions('enabled')).toEqual(['false', 'true']);
    expect(vm.getFilterCounts('enabled')).toEqual({ false: 2, true: 1 });

    // Numeric 0 is preserved in options & counts
    expect(vm.getFilterOptions('rate')).toEqual(['0', '15']);
    expect(vm.getFilterCounts('rate')).toEqual({ '0': 2, '15': 1 });

    // Filter by false returns Beta & Gamma while keeping 'true' option & count intact
    vm.onColFilterUpdate('enabled', ['false']);
    expect(vm.sortedItems.map((r) => r.name)).toEqual(['Beta', 'Gamma']);
    expect(vm.getFilterOptions('enabled')).toEqual(['false', 'true']);
    expect(vm.getFilterCounts('enabled')).toEqual({ false: 2, true: 1 });

    // Also test 'No' / 'Yes' string mapping for booleans
    const { vm: vmNo, unmount: unmountNo } = createErpTableVm({
      tableKey: 'test_no_label_filter',
      headers,
      items,
      getColumnValue: (item, key) => {
        if (key === 'enabled') return item.enabled ? 'Yes' : 'No';
        return undefined;
      },
    });
    expect(vmNo.getFilterOptions('enabled')).toEqual(['No', 'Yes']);
    vmNo.onColFilterUpdate('enabled', ['No']);
    expect(vmNo.sortedItems.map((r) => r.name)).toEqual(['Beta', 'Gamma']);

    unmount();
    unmountNo();
  });

  it('splits multi-tag array values into individual options, deduplicates per row, matches ANY tag, and renders removable filter chips', () => {
    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_multitag_filters',
      headers,
      items,
      getColumnValue: (item, key) => {
        if (key === 'regimes') return item.regimes;
        return undefined;
      },
    });

    // Multi-tag array from getColumnValue
    expect(vm.getFilterOptions('regimes')).toEqual([
      'Client Custody',
      'Company Stock',
      'Packaging Stock',
    ]);
    expect(vm.getFilterCounts('regimes')).toEqual({
      'Client Custody': 1,
      'Company Stock': 2,
      'Packaging Stock': 1,
    });

    // Multi-tag object array fallback (deduplicates duplicate Chambre 2 inside row Beta)
    expect(vm.getFilterOptions('warehouses')).toEqual(['Chambre 1', 'Chambre 2']);
    expect(vm.getFilterCounts('warehouses')).toEqual({ 'Chambre 1': 1, 'Chambre 2': 2 });

    // Filter by single tag inside multi-tag row
    vm.onColFilterUpdate('regimes', ['Packaging Stock']);
    expect(vm.sortedItems.map((r) => r.name)).toEqual(['Alpha']);

    // Filter by multiple tags (OR within column -> matches ANY tag)
    vm.onColFilterUpdate('regimes', ['Packaging Stock', 'Client Custody', 'Company Stock']);
    expect(vm.sortedItems.map((r) => r.name)).toEqual(['Alpha', 'Beta', 'Gamma']);

    // Active filter chip formats `Column: val1, val2 (+N)`
    expect(vm.activeColFilterChips).toHaveLength(1);
    expect(vm.activeColFilterChips[0].label).toBe(
      'Allowed Regimes: Packaging Stock, Client Custody (+1)'
    );

    // 1-click remove single column filter
    vm.removeColFilter('regimes');
    expect(vm.activeColFilterChips).toEqual([]);
    expect(vm.sortedItems).toHaveLength(3);

    // Multiple column filters + clearColFilters()
    vm.onColFilterUpdate('regimes', ['Company Stock']);
    vm.onColFilterUpdate('warehouses', ['Chambre 1']);
    expect(vm.sortedItems.map((r) => r.name)).toEqual(['Alpha']);
    expect(vm.activeColFilterChips).toHaveLength(2);

    vm.clearColFilters();
    expect(vm.activeColFilterChips).toEqual([]);
    expect(vm.sortedItems).toHaveLength(3);

    unmount();
  });
});

describe('ErpDataTable — Single & Multi-Column Priority Sorting', () => {
  const headers = [
    { key: 'group', title: 'Group' },
    { key: 'qty', title: 'Quantity' },
    { key: 'label', title: 'Label' },
  ];

  const items = [
    { id: 1, group: 'B', qty: 100, label: 'LOT-10' },
    { id: 2, group: 'A', qty: 20, label: 'LOT-2' },
    { id: 3, group: 'A', qty: 5, label: 'LOT-1' },
    { id: 4, group: 'B', qty: null, label: '' },
    { id: 5, group: 'A', qty: 200, label: 'LOT-20' },
  ];

  it('cycles single sort asc -> desc -> clear and supports Shift/Ctrl/Meta multi-sort with priority badges', () => {
    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_sorting',
      headers,
      items,
    });

    // Single click: asc -> desc -> clear
    vm.toggleSort('qty');
    expect(vm.colSorts).toEqual([{ key: 'qty', dir: 'asc' }]);
    expect(vm.sortDir('qty')).toBe('asc');
    expect(vm.sortIdx('qty')).toBe(1);
    // Numeric ascending; null stays at bottom
    expect(vm.sortedItems.map((r) => r.id)).toEqual([3, 2, 1, 5, 4]);

    vm.toggleSort('qty');
    expect(vm.colSorts).toEqual([{ key: 'qty', dir: 'desc' }]);
    // Numeric descending; null STILL stays at bottom
    expect(vm.sortedItems.map((r) => r.id)).toEqual([5, 1, 2, 3, 4]);

    vm.toggleSort('qty');
    expect(vm.colSorts).toEqual([]);

    // Multi-sort via Shift+Click
    vm.toggleSort('group');
    vm.toggleSort('qty', { shiftKey: true });
    expect(vm.colSorts).toEqual([
      { key: 'group', dir: 'asc' },
      { key: 'qty', dir: 'asc' },
    ]);
    expect(vm.sortIdx('group')).toBe(1);
    expect(vm.sortIdx('qty')).toBe(2);
    // Group A (5, 20, 200), Group B (100, null)
    expect(vm.sortedItems.map((r) => r.id)).toEqual([3, 2, 5, 1, 4]);

    // Click chip toggles direction (asc <-> desc) without removing
    vm.toggleSortDirection('qty');
    expect(vm.colSorts).toEqual([
      { key: 'group', dir: 'asc' },
      { key: 'qty', dir: 'desc' },
    ]);
    // Group A (200, 20, 5), Group B (100, null)
    expect(vm.sortedItems.map((r) => r.id)).toEqual([5, 2, 3, 1, 4]);

    // Ctrl+Click / toggleMultiSort adds 3rd sort
    vm.toggleSort('label', { ctrlKey: true });
    expect(vm.sortIdx('label')).toBe(3);

    // Remove single sort chip & clear all sorts
    vm.removeColSort('qty');
    expect(vm.colSorts.map((s) => s.key)).toEqual(['group', 'label']);
    expect(vm.sortIdx('label')).toBe(2);

    vm.clearColSorts();
    expect(vm.colSorts).toEqual([]);

    unmount();
  });

  it('respects custom getSortValue and natural string sorting', () => {
    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_custom_sort',
      headers,
      items: items.slice(0, 3),
      getSortValue: (item, key) => {
        if (key === 'label') return item.qty * -1; // inverse custom key
        return undefined;
      },
    });

    vm.toggleSort('label');
    // qty 100 (-100), 20 (-20), 5 (-5)
    expect(vm.sortedItems.map((r) => r.id)).toEqual([1, 2, 3]);
    unmount();
  });
});

describe('ErpDataTable — Reorder, Visibility Guard, Pinning Offsets, and localStorage Persistence', () => {
  const headers = [
    { key: 'code', title: 'Code', width: 120 },
    { key: 'name', title: 'Name', width: 200 },
    { key: 'category', title: 'Category', width: 150 },
    { key: 'notes', title: 'Notes', width: 180, visible: false },
    { key: 'actions', title: 'Actions', width: 148 },
  ];

  it('auto-fixes actions right, respects initial visible:false, enforces at-least-one-visible guard, and reorders via drag & manager', () => {
    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_cols_layout',
      headers,
      items: [],
    });

    const actHeader = vm.allNormalizedHeaders.find((h) => h.key === 'actions');
    expect(actHeader.fixed).toBe(true);
    expect(actHeader.fixedPosition).toBe('right');
    expect(actHeader.sortable).toBe(false);
    expect(actHeader.filterable).toBe(false);

    // Initial hidden from visible: false
    expect(vm.hiddenColumns).toEqual(['notes']);
    expect(vm.visibleHeaders.map((h) => h.key)).toEqual(['code', 'name', 'category', 'actions']);

    // Show all, then try hiding until 1 remains
    vm.showAllColumns();
    expect(vm.hiddenColumns).toEqual([]);
    vm.hideAllColumns();
    expect(vm.visibleHeaders.filter((h) => !h.fixed)).toHaveLength(1);

    // Guard prevents hiding the last visible toggleable column
    const lastKey = vm.visibleHeaders.find((h) => !h.fixed).key;
    vm.toggleColumnVisibility(lastKey);
    expect(vm.visibleHeaders.filter((h) => !h.fixed)).toHaveLength(1);
    expect(mockMainStore.add_snackbar).toHaveBeenCalledWith(
      expect.objectContaining({ color: 'warning' })
    );

    // Drag-and-drop reorder ignores fixed 'actions', reorders toggleable columns
    vm.showAllColumns();
    vm.onDragStart('category');
    vm.onDragOver('actions');
    expect(vm.dragOverCol).toBeNull();
    vm.onDragOver('code');
    expect(vm.dragOverCol).toBe('code');
    vm.onDrop('code');
    expect(vm.columnOrder).toEqual(['category', 'code', 'name', 'notes']);

    // Column manager reorder & move up/down
    vm.onColumnManagerReorder({ fromKey: 'notes', toKey: 'code' });
    expect(vm.columnOrder).toEqual(['category', 'notes', 'code', 'name']);
    vm.moveColumnUp('code');
    expect(vm.columnOrder).toEqual(['category', 'code', 'notes', 'name']);
    vm.moveColumnDown('category');
    expect(vm.columnOrder).toEqual(['code', 'category', 'notes', 'name']);

    unmount();
  });

  it('calculates exact left/right sticky pin offsets & boundary shadows and persists/resets via localStorage', () => {
    const { vm, unmount } = createErpTableVm({
      tableKey: 'param_fish_types',
      headers,
      items: [],
      selectable: true,
      color: '#00897B',
    });

    vm.showAllColumns();
    vm.setPin('code', 'left');
    vm.setPin('category', 'right');
    vm.setTableDensity('dense');

    // Visual order: [code (left), name, notes, category (right), actions (fixed right)]
    expect(vm.visibleHeaders.map((h) => h.key)).toEqual([
      'code',
      'name',
      'notes',
      'category',
      'actions',
    ]);

    // Left sticky offsets: __checkbox (0px, width 50px, no shadow) -> code (50px, width 120px, left shadow!)
    expect(vm.thPinStyles.__checkbox.left).toBe('0px');
    expect(vm.thPinStyles.__checkbox.boxShadow).toBe('none');
    expect(vm.thPinStyles.code.left).toBe('50px');
    expect(vm.thPinStyles.code.boxShadow).toContain('--table-pin-shadow-left');
    expect(vm.cellPinStyles.code.left).toBe('50px');
    expect(vm.tfootPinStyles.code.left).toBe('50px');

    // Right sticky offsets: actions (0px, width 148px, no shadow) -> category (148px, width 150px, right shadow!)
    expect(vm.thPinStyles.actions.right).toBe('0px');
    expect(vm.thPinStyles.actions.boxShadow).toBe('none');
    expect(vm.thPinStyles.category.right).toBe('148px');
    expect(vm.thPinStyles.category.boxShadow).toContain('--table-pin-shadow-right');
    expect(vm.cellPinStyles.category.right).toBe('148px');
    expect(vm.tfootPinStyles.category.right).toBe('148px');

    // Verify saved in localStorage under blueprintfish_erp_table_${tableKey}
    const savedRaw = globalThis.localStorage.getItem('blueprintfish_erp_table_param_fish_types');
    expect(savedRaw).toBeTruthy();
    const saved = JSON.parse(savedRaw);
    expect(saved.pinState).toEqual({ code: 'left', category: 'right' });
    expect(saved.tableDensity).toBe('dense');

    unmount();

    // Fresh instance with same tableKey restores persisted layout
    const { vm: vm2, unmount: unmount2 } = createErpTableVm({
      tableKey: 'param_fish_types',
      headers,
      items: [],
      color: '#00897B',
    });
    expect(vm2.pinState).toEqual({ code: 'left', category: 'right' });
    expect(vm2.tableDensity).toBe('dense');

    // Reset restores defaults and notifies with module accent color (NOT 'info')
    vm2.resetTableConfig();
    expect(vm2.pinState).toEqual({});
    expect(vm2.tableDensity).toBe('compact');
    expect(vm2.hiddenColumns).toEqual(['notes']);
    expect(mockMainStore.add_snackbar).toHaveBeenCalledWith(
      expect.objectContaining({ color: '#00897B' })
    );

    unmount2();
  });

  it('respects minWidth fallback in getDefaultColWidth, pinning, and tableMinWidthStyle for horizontal scroll under fixed layout', () => {
    const minWidthHeaders = [
      { key: 'code', title: 'Code', width: 120 },
      { key: 'variables', title: 'Variables', minWidth: 280 },
      { key: 'formula', title: 'Formula', minWidth: 240 },
      { key: 'actions', title: 'Actions', width: 120 },
    ];

    const { vm, unmount } = createErpTableVm({
      tableKey: 'test_min_width_layout',
      headers: minWidthHeaders,
      items: [],
      selectable: true,
    });

    // minWidth fallback works when width is omitted (never snaps to 145px)
    expect(vm.getDefaultColWidth('variables')).toBe(280);
    expect(vm.getColWidth('variables')).toBe(280);
    expect(vm.thPinStyles.variables.width).toBe('280px');
    expect(vm.thPinStyles.variables.minWidth).toBe('280px');
    expect(vm.thPinStyles.variables.maxWidth).toBeUndefined();

    // tableMinWidthStyle sums checkbox (50) + 120 + 280 + 240 + 120 = 810px
    expect(vm.tableMinWidthStyle).toEqual({ minWidth: '810px' });

    // Pinning a minWidth-only column preserves its 280px width instead of snapping to 145px
    vm.setPin('variables', 'left');
    expect(vm.thPinStyles.variables.left).toBe('50px');
    expect(vm.thPinStyles.variables.width).toBe('280px');
    expect(vm.cellPinStyles.variables.width).toBe('280px');
    expect(vm.tfootPinStyles.variables.width).toBe('280px');

    // Hiding a column updates tableMinWidthStyle dynamically (810 - 240 = 570px)
    vm.toggleColumnVisibility('formula');
    expect(vm.tableMinWidthStyle).toEqual({ minWidth: '570px' });

    unmount();
  });
});

describe('ErpDataTable — Quick Search, External Filters & Dynamic Hex Contrast Theming', () => {
  const headers = [
    { key: 'name', title: 'Name' },
    { key: 'code', title: 'Code' },
  ];
  const items = [
    { id: 1, name: 'Sardine', code: 'SAR-01', extra_note: 'Atlantic Pelagic' },
    { id: 2, name: 'Mackerel', code: 'MAC-02', extra_note: 'Frozen Block' },
  ];

  it('filters via quick search & emits update:search, tracks externalFilterCount, and emits clear-filters', () => {
    const { vm, emitted, unmount } = createErpTableVm({
      tableKey: 'test_search_ext',
      headers,
      items,
      searchFields: ['extra_note'],
      externalFilterCount: 2,
    });

    expect(vm.totalActiveFilterCount).toBe(2);

    vm.onSearchInput('pelagic');
    expect(emitted['update:search']).toEqual([['pelagic']]);
    expect(vm.sortedItems.map((i) => i.name)).toEqual(['Sardine']);
    expect(vm.totalActiveFilterCount).toBe(3);

    vm.clearAllFilters();
    expect(vm.effectiveSearch).toBe('');
    expect(vm.sortedItems).toHaveLength(2);
    expect(emitted['clear-filters']).toHaveLength(1);

    unmount();
  });

  it('computes dynamic accent CSS vars and picks dark foreground for light hex colors like #F9A825', () => {
    expect(parseHexColor('#F9A825')).toEqual({ hex: '#F9A825', r: 249, g: 168, b: 37 });
    expect(isLightHexColor('#F9A825')).toBe(true);
    expect(isLightHexColor('#42A5F5')).toBe(false);
    expect(isLightHexColor('#00897B')).toBe(false);
    expect(isLightHexColor('#4643a0')).toBe(false);
    expect(isLightHexColor('#a21ee5')).toBe(false);
    expect(isLightHexColor('#E65100')).toBe(false);
    expect(isLightHexColor('#00838F')).toBe(false);
    expect(lightenHexForDark(parseHexColor('#00897B'))).toMatch(/^#[0-9A-F]{6}$/);

    const { vm: yellowVm, unmount: u1 } = createErpTableVm({
      tableKey: 'test_yellow',
      headers,
      items,
      color: '#F9A825',
    });
    expect(yellowVm.accentForeground).toBe('#1a1a1a');
    expect(yellowVm.rootCssVars['--erp-accent']).toBe('#F9A825');
    expect(yellowVm.rootCssVars['--erp-accent-rgb']).toBe('249, 168, 37');
    expect(yellowVm.rootCssVars['--erp-tfoot-accent']).toBe('#F9A825');
    expect(yellowVm.rootCssVars['--erp-tfoot-rgb']).toBe('249, 168, 37');

    const { vm: purpleVm, unmount: u2 } = createErpTableVm({
      tableKey: 'test_purple',
      headers,
      items,
      color: '#a21ee5',
    });
    expect(purpleVm.accentForeground).toBe('#FFFFFF');
    expect(purpleVm.rootCssVars['--erp-accent']).toBe('#A21EE5');
    expect(purpleVm.rootCssVars['--erp-accent-rgb']).toBe('162, 30, 229');

    u1();
    u2();
  });
});

describe('ErpDataTable — Virtual Windowing & Dialog-Safe Fullscreen Escape Capture', () => {
  const headers = [
    { key: 'name', title: 'Name' },
    { key: 'val', title: 'Value' },
  ];

  it('activates virtual windowing above virtualThreshold with density-synced row heights, ResizeObserver updates, and disables when rows expand', async () => {
    let resizeCallback = null;
    const observeSpy = vi.fn();
    const disconnectSpy = vi.fn();
    globalThis.window.ResizeObserver = class MockResizeObserver {
      constructor(cb) {
        resizeCallback = cb;
      }
      observe(el) {
        observeSpy(el);
      }
      disconnect() {
        disconnectSpy();
      }
    };

    const bigItems = Array.from({ length: 200 }, (_, i) => ({
      id: i + 1,
      name: `Row ${i + 1}`,
      val: i * 10,
    }));

    const { vm, unmount } = createErpTableVm(
      {
        tableKey: 'test_virtual',
        headers,
        items: bigItems,
        virtualize: true,
        virtualThreshold: 50,
        defaultDensity: 'compact',
        expandable: true,
      },
      { containerHeight: 420 }
    );

    await nextTick();
    expect(observeSpy).toHaveBeenCalledWith(vm.$refs.tableWrap);

    // Compact rowHeight = 42, containerHeight = 420 -> inView = 10, buffer = 8 -> [0, 18)
    expect(DENSITY_ROW_HEIGHTS).toEqual({ comfortable: 52, compact: 42, dense: 34 });
    expect(vm.isVirtualActive).toBe(true);
    expect(vm.virtualRowHeight).toBe(42);
    expect(vm.virtualStartIndex).toBe(0);
    expect(vm.virtualEndIndex).toBe(18);
    expect(vm.renderedItems).toHaveLength(18);
    expect(vm.virtualTopHeight).toBe(0);
    expect(vm.virtualBottomHeight).toBe((200 - 18) * 42);

    // ResizeObserver updates container height dynamically (e.g. 630px -> inView = 15, end = 23)
    resizeCallback([{ target: vm.$refs.tableWrap, contentRect: { height: 630 } }]);
    expect(vm.tableContainerHeight).toBe(630);
    expect(vm.virtualEndIndex).toBe(23);

    // Restore 420px height and scroll down to 2100px (row 50) -> start = 42, end = 68
    resizeCallback([{ target: vm.$refs.tableWrap, contentRect: { height: 420 } }]);
    vm.onTableScroll({ target: { scrollTop: 2100 } });
    expect(vm.virtualStartIndex).toBe(42);
    expect(vm.virtualEndIndex).toBe(68);
    expect(vm.rowIndexOffset).toBe(42);
    expect(vm.renderedItems[0].id).toBe(43);
    expect(vm.virtualTopHeight).toBe(42 * 42);
    expect(vm.virtualBottomHeight).toBe((200 - 68) * 42);

    // Switch density -> rowHeight updates dynamically
    vm.setTableDensity('comfortable');
    expect(vm.virtualRowHeight).toBe(52);
    vm.setTableDensity('dense');
    expect(vm.virtualRowHeight).toBe(34);

    // Expanding a row disables virtual windowing cleanly
    vm.toggleExpand(1, bigItems[0]);
    expect(vm.expandedIds).toEqual(['1']);
    expect(vm.isVirtualActive).toBe(false);
    expect(vm.renderedItems).toHaveLength(200);

    // Collapsing re-enables virtual windowing
    vm.toggleExpand(1, bigItems[0]);
    expect(vm.expandedIds).toEqual([]);
    expect(vm.isVirtualActive).toBe(true);

    unmount();
    expect(disconnectSpy).toHaveBeenCalledTimes(1);
  });

  it('clamps column resize between 70px and 600px, isolates multi-table instances, handles selection & UTF-8 BOM CSV export', () => {
    const tableHeaders = [
      { key: 'name', title: 'Name', width: 150 },
      { key: 'amount', title: 'Amount', width: 120 },
      { key: 'actions', title: 'Actions' },
    ];
    const items = [
      { id: 1, name: 'Row "A"', amount: 100, locked: false },
      { id: 2, name: 'Row B', amount: 250, locked: true },
    ];

    const instA = createErpTableVm({
      tableKey: 'hub_tab_alpha',
      headers: tableHeaders,
      items,
      selectable: true,
      selected: [],
      isRowSelectable: (r) => !r.locked,
      getExportValue: (item, key) => (key === 'amount' ? `${item.amount} MAD` : undefined),
    });
    const instB = createErpTableVm({
      tableKey: 'hub_tab_beta',
      headers: tableHeaders,
      items,
    });

    // Multi-instance isolation: changes on instA never affect instB
    instA.vm.onColFilterUpdate('name', ['Row "A"']);
    instA.vm.toggleSort('amount');
    instA.vm.setPin('name', 'left');
    expect(instB.vm.colFilters).toEqual({});
    expect(instB.vm.colSorts).toEqual([]);
    expect(instB.vm.pinState).toEqual({});

    // Column resize clamping: 70..600px
    instA.vm.startColResize('name', {
      pageX: 200,
      preventDefault: vi.fn(),
      stopPropagation: vi.fn(),
      currentTarget: null,
    });
    const moveHandlers = [...globalThis.window._bubbleListeners.get('mousemove')];
    const upHandlers = [...globalThis.window._bubbleListeners.get('mouseup')];
    expect(moveHandlers).toHaveLength(1);
    expect(upHandlers).toHaveLength(1);

    // Drag far left -> clamps to 70px
    moveHandlers[0]({ pageX: -500 });
    expect(instA.vm.colWidths.name).toBe(70);

    // Drag far right -> clamps to 600px
    moveHandlers[0]({ pageX: 2000 });
    expect(instA.vm.colWidths.name).toBe(600);

    // Release persists width
    upHandlers[0]();
    expect(instA.vm.isColResizing).toBe(false);
    const savedA = JSON.parse(globalThis.localStorage.getItem('blueprintfish_erp_table_hub_tab_alpha'));
    expect(savedA.colWidths.name).toBe(600);

    // Selection respects isRowSelectable
    instA.vm.clearColFilters();
    instA.vm.toggleSelectAll(true);
    expect(instA.emitted['update:selected']).toEqual([[[1]]]);

    // CSV export emits UTF-8 BOM, escapes quotes, excludes 'actions', and uses getExportValue
    const createdBlobs = [];
    const OrigBlob = globalThis.Blob;
    globalThis.Blob = class MockBlob {
      constructor(parts, opts) {
        this.parts = parts;
        this.opts = opts;
        createdBlobs.push(this);
      }
    };
    const origCreateObjectURL = globalThis.URL.createObjectURL;
    const origRevokeObjectURL = globalThis.URL.revokeObjectURL;
    globalThis.URL.createObjectURL = vi.fn(() => 'blob:erp-csv');
    globalThis.URL.revokeObjectURL = vi.fn();
    const clickSpy = vi.fn();
    const fakeAnchor = { setAttribute: vi.fn(), click: clickSpy };
    globalThis.document.createElement = vi.fn(() => fakeAnchor);
    globalThis.document.body.appendChild = vi.fn();
    globalThis.document.body.removeChild = vi.fn();

    instA.vm.exportToCsv('test_export.csv');
    expect(clickSpy).toHaveBeenCalledTimes(1);
    expect(createdBlobs).toHaveLength(1);
    const csvText = createdBlobs[0].parts[0];
    expect(csvText.startsWith('\uFEFF')).toBe(true);
    expect(csvText).toContain('"Name","Amount"');
    expect(csvText).not.toContain('Actions');
    expect(csvText).toContain('"Row ""A""","100 MAD"');

    globalThis.Blob = OrigBlob;
    globalThis.URL.createObjectURL = origCreateObjectURL;
    globalThis.URL.revokeObjectURL = origRevokeObjectURL;

    instA.unmount();
    instB.unmount();
  });

  it('auto-detects dialog context and captures Escape in capture phase without closing parent v-dialog', () => {
    const { vm, unmount } = createErpTableVm(
      {
        tableKey: 'test_dialog_fs',
        headers,
        items: [{ id: 1, name: 'Row 1', val: 10 }],
      },
      { inDialog: true }
    );

    // Auto-detected inside .v-overlay__content
    expect(vm.detectedInDialog).toBe(true);
    expect(vm.effectiveFullscreenInDialog).toBe(true);

    // Keydown listener was registered in CAPTURE phase (3rd arg === true)
    expect(globalThis.window.addEventListener).toHaveBeenCalledWith(
      'keydown',
      expect.any(Function),
      true
    );

    const captureHandlers = [...globalThis.window._captureListeners.get('keydown')];
    expect(captureHandlers).toHaveLength(1);
    const onKeydown = captureHandlers[0];

    // Pressing Escape when NOT expanded does NOT stop propagation (dialog can close normally)
    const evNotExpanded = {
      key: 'Escape',
      preventDefault: vi.fn(),
      stopPropagation: vi.fn(),
      stopImmediatePropagation: vi.fn(),
    };
    onKeydown(evNotExpanded);
    expect(evNotExpanded.preventDefault).not.toHaveBeenCalled();
    expect(evNotExpanded.stopPropagation).not.toHaveBeenCalled();

    // Enter fullscreen mode
    vm.toggleExpandedView();
    expect(vm.isExpandedView).toBe(true);
    expect(globalThis.document.body.style.overflow).toBe('hidden');

    // Pressing Escape while expanded exits fullscreen AND swallows the event so parent v-dialog stays open
    const evExpanded = {
      key: 'Escape',
      preventDefault: vi.fn(),
      stopPropagation: vi.fn(),
      stopImmediatePropagation: vi.fn(),
    };
    onKeydown(evExpanded);
    expect(vm.isExpandedView).toBe(false);
    expect(evExpanded.preventDefault).toHaveBeenCalledTimes(1);
    expect(evExpanded.stopPropagation).toHaveBeenCalledTimes(1);
    expect(evExpanded.stopImmediatePropagation).toHaveBeenCalledTimes(1);
    expect(globalThis.document.body.style.overflow).toBe('');

    // Unmount detaches capture listener
    unmount();
    expect(globalThis.window.removeEventListener).toHaveBeenCalledWith(
      'keydown',
      expect.any(Function),
      true
    );
  });
});

describe('ErpDataTable — Fullscreen Teleport Target, Route/Deactivated Cleanup & Embedded Parameter Wrappers', () => {
  const headers = [
    { key: 'name', title: 'Name' },
    { key: 'val', title: 'Value' },
  ];

  it('resolveFullscreenTeleportTarget returns .v-main when present and not in dialog, and returns null safely otherwise', () => {
    const fakeMainEl = { tagName: 'MAIN', className: 'v-main' };

    // 1. JSDOM/Node mock safety: document.querySelector is absent -> returns null without throwing
    expect(globalThis.document.querySelector).toBeUndefined();
    const instNoQs = createErpTableVm({
      tableKey: 'test_tp_no_qs',
      headers,
      items: [],
    });
    expect(instNoQs.vm.resolveFullscreenTeleportTarget()).toBeNull();
    instNoQs.unmount();

    // 2. When document.querySelector('.v-main') returns .v-main and NOT in dialog -> returns .v-main
    globalThis.document.querySelector = vi.fn((sel) => (sel === '.v-main' ? fakeMainEl : null));
    const instPage = createErpTableVm({
      tableKey: 'test_tp_page',
      headers,
      items: [],
    });
    expect(instPage.vm.resolveFullscreenTeleportTarget()).toBe(fakeMainEl);
    expect(globalThis.document.querySelector).toHaveBeenCalledWith('.v-main');
    instPage.unmount();

    // 3. When fullscreenInDialog prop is true -> returns null (never teleports dialog table)
    const instDialogProp = createErpTableVm({
      tableKey: 'test_tp_dialog_prop',
      headers,
      items: [],
      fullscreenInDialog: true,
    });
    expect(instDialogProp.vm.effectiveFullscreenInDialog).toBe(true);
    expect(instDialogProp.vm.resolveFullscreenTeleportTarget()).toBeNull();
    instDialogProp.unmount();

    // 4. When auto-detected inside .v-overlay__content -> returns null
    const instDialogAuto = createErpTableVm(
      {
        tableKey: 'test_tp_dialog_auto',
        headers,
        items: [],
      },
      { inDialog: true }
    );
    expect(instDialogAuto.vm.effectiveFullscreenInDialog).toBe(true);
    expect(instDialogAuto.vm.resolveFullscreenTeleportTarget()).toBeNull();
    instDialogAuto.unmount();

    // 5. When .v-main is absent -> returns null
    globalThis.document.querySelector = vi.fn(() => null);
    const instMissingMain = createErpTableVm({
      tableKey: 'test_tp_no_main',
      headers,
      items: [],
    });
    expect(instMissingMain.vm.resolveFullscreenTeleportTarget()).toBeNull();
    instMissingMain.unmount();
  });

  it('toggleExpandedView populates fullscreenTeleportTarget and re-measures ResizeObserver on nextTick; exitExpandedView clears target and restores overflow', async () => {
    const fakeMainEl = { tagName: 'MAIN', className: 'v-main' };
    globalThis.document.querySelector = vi.fn((sel) => (sel === '.v-main' ? fakeMainEl : null));

    const observeSpy = vi.fn();
    const disconnectSpy = vi.fn();
    globalThis.window.ResizeObserver = class MockResizeObserver {
      constructor() {}
      observe(el) {
        observeSpy(el);
      }
      disconnect() {
        disconnectSpy();
      }
    };

    const { vm, unmount } = createErpTableVm(
      {
        tableKey: 'test_tp_toggle',
        headers,
        items: [{ id: 1, name: 'Row 1', val: 10 }],
      },
      { containerHeight: 400 }
    );

    await nextTick();
    expect(vm.isExpandedView).toBe(false);
    expect(vm.fullscreenTeleportTarget).toBeNull();
    expect(observeSpy).toHaveBeenCalledTimes(1);

    // Simulate viewport growth in fullscreen mode
    vm.$refs.tableWrap.clientHeight = 780;
    vm.toggleExpandedView();
    expect(vm.isExpandedView).toBe(true);
    expect(vm.fullscreenTeleportTarget).toBe(fakeMainEl);
    expect(globalThis.document.body.style.overflow).toBe('hidden');
    expect(globalThis.document.body.classList.contains('table-expanded-active')).toBe(true);
    expect(globalThis.document.documentElement.classList.contains('table-expanded-active')).toBe(true);

    await nextTick();
    expect(vm.tableContainerHeight).toBe(780);
    expect(observeSpy).toHaveBeenCalledTimes(2);
    expect(globalThis.window.dispatchEvent).toHaveBeenCalled();

    // Exit expanded view restores target, overflow, classes, and re-measures
    vm.$refs.tableWrap.clientHeight = 400;
    vm.exitExpandedView();
    expect(vm.isExpandedView).toBe(false);
    expect(vm.fullscreenTeleportTarget).toBeNull();
    expect(globalThis.document.body.style.overflow).toBe('');
    expect(globalThis.document.body.classList.contains('table-expanded-active')).toBe(false);
    expect(globalThis.document.documentElement.classList.contains('table-expanded-active')).toBe(false);

    await nextTick();
    expect(vm.tableContainerHeight).toBe(400);
    expect(observeSpy).toHaveBeenCalledTimes(3);

    unmount();
    expect(disconnectSpy).toHaveBeenCalledTimes(3);
  });

  it('exits expanded view automatically on $route.fullPath change (including ?tab= switches) and on keep-alive deactivated()', async () => {
    const fakeMainEl = { tagName: 'MAIN', className: 'v-main' };
    globalThis.document.querySelector = vi.fn((sel) => (sel === '.v-main' ? fakeMainEl : null));

    const observeSpy = vi.fn();
    const disconnectSpy = vi.fn();
    globalThis.window.ResizeObserver = class MockResizeObserver {
      constructor() {}
      observe(el) {
        observeSpy(el);
      }
      disconnect() {
        disconnectSpy();
      }
    };

    const route = reactive({ fullPath: '/parameters/production' });
    const { vm, deactivate, activate, unmount } = createErpTableVm(
      {
        tableKey: 'test_tp_route_cleanup',
        headers,
        items: [{ id: 1, name: 'Cat A', val: 1 }],
      },
      { route }
    );

    await nextTick();
    vm.toggleExpandedView();
    expect(vm.isExpandedView).toBe(true);
    expect(vm.fullscreenTeleportTarget).toBe(fakeMainEl);
    expect(globalThis.document.body.style.overflow).toBe('hidden');

    // Same-route ?tab= query change must exit expanded view cleanly
    route.fullPath = '/parameters/production?tab=details';
    expect(vm.isExpandedView).toBe(false);
    expect(vm.fullscreenTeleportTarget).toBeNull();
    expect(globalThis.document.body.style.overflow).toBe('');

    // Re-enter expanded view, then simulate <keep-alive> deactivated()
    vm.toggleExpandedView();
    expect(vm.isExpandedView).toBe(true);
    expect(vm.fullscreenTeleportTarget).toBe(fakeMainEl);

    const observeCountBeforeDeactivate = observeSpy.mock.calls.length;
    deactivate();
    expect(vm.isExpandedView).toBe(false);
    expect(vm.fullscreenTeleportTarget).toBeNull();
    expect(globalThis.document.body.style.overflow).toBe('');

    // Next tick after deactivate must NOT re-attach ResizeObserver
    await nextTick();
    expect(observeSpy.mock.calls.length).toBe(observeCountBeforeDeactivate);

    // Re-activate, expand, unmount -> watcher is unsubscribed cleanly
    activate();
    vm.toggleExpandedView();
    expect(vm.isExpandedView).toBe(true);
    unmount();
    expect(vm.isExpandedView).toBe(false);
    expect(vm.fullscreenTeleportTarget).toBeNull();
    expect(vm._unwatchRoute).toBeNull();

    // Route change after unmount should not throw or re-trigger anything
    route.fullPath = '/parameters/charge';
    expect(vm.isExpandedView).toBe(false);
    expect(disconnectSpy).toHaveBeenCalled();
  });

  it('compiles all 6 embedded Parameter components cleanly with zero info-color violations and stacking-context cleanup', () => {
    const embeddedComponents = [
      {
        relPath: 'resources/js/components/parameters/ProductionCategoryManagement/index.vue',
        embeddedClass: '.ccm-embedded',
      },
      {
        relPath: 'resources/js/components/parameters/DetailProductionCategoryManagement/index.vue',
        embeddedClass: '.dpcm-embedded',
      },
      {
        relPath: 'resources/js/components/parameters/ChargeCategoryManagement/index.vue',
        embeddedClass: '.ccm-embedded',
      },
      {
        relPath: 'resources/js/components/parameters/DetailChargeCategoryManagement/index.vue',
        embeddedClass: '.dccm-embedded',
      },
      {
        relPath: 'resources/js/components/parameters/ShippingCategoryManagement/index.vue',
        embeddedClass: '.scm-embedded',
      },
      {
        relPath: 'resources/js/components/parameters/DetailShippingCategoryManagement/index.vue',
        embeddedClass: '.dscm-embedded',
      },
    ];

    for (const { relPath, embeddedClass } of embeddedComponents) {
      const fullPath = path.join(ROOT_DIR, relPath);
      const source = fs.readFileSync(fullPath, 'utf8');

      // Zero forbidden info color usages
      expect(source).not.toMatch(/color\s*=\s*['"]info['"]/);
      expect(source).not.toMatch(/color\s*:\s*['"]info['"]/);
      expect(source).not.toContain('text-info');

      // Belt-and-suspenders stacking context cleanup on embedded wrapper class
      const escapedClass = embeddedClass.replace('.', '\\.');
      expect(source).toMatch(
        new RegExp(`${escapedClass}\\s*\\{[^}]*z-index:\\s*auto\\s*!important;[^}]*overflow:\\s*visible\\s*!important;`)
      );

      // Clean @vue/compiler-sfc compilation
      const { descriptor, errors } = parse(source, { filename: relPath });
      expect(errors).toEqual([]);
      const compiledScript = compileScript(descriptor, { id: `spec-${path.basename(path.dirname(relPath))}` });
      const compiledTpl = compileTemplate({
        source: descriptor.template.content,
        filename: relPath,
        id: `spec-${path.basename(path.dirname(relPath))}`,
        compilerOptions: { bindingMetadata: compiledScript.bindings },
      });
      expect(compiledTpl.errors).toEqual([]);
      for (const styleBlock of descriptor.styles) {
        const compiledStyle = compileStyle({
          source: styleBlock.content,
          filename: relPath,
          id: `data-v-${path.basename(path.dirname(relPath))}`,
          scoped: styleBlock.scoped,
        });
        expect(compiledStyle.errors).toEqual([]);
      }
    }
  });
});
