import { ref, reactive, computed, provide, inject, onBeforeUnmount, getCurrentInstance } from 'vue';
import moment from 'moment';

const WAREHOUSE_FILTERS_KEY = Symbol('WarehouseFilters');

function safeReadLocalStorage(key, fallback = null) {
  try {
    const val = localStorage.getItem(key);
    return val !== null ? val : fallback;
  } catch {
    return fallback;
  }
}

function safeWriteLocalStorage(key, value) {
  try {
    if (value === null || value === undefined || value === '') {
      localStorage.removeItem(key);
    } else {
      localStorage.setItem(key, String(value));
    }
  } catch {
    // ignore storage errors
  }
}

function createWarehouseFiltersState() {
  const today = moment().toDate();

  let initialWhIds = [];
  try {
    const cachedWh = safeReadLocalStorage('last_selected_warehouses');
    if (cachedWh) {
      const parsed = JSON.parse(cachedWh);
      if (Array.isArray(parsed)) {
        initialWhIds = parsed.map(Number).filter((n) => Number.isFinite(n) && n > 0);
      }
    }
  } catch {
    initialWhIds = [];
  }

  const savedDensity = safeReadLocalStorage('wh_table_density', 'spacious');
  const initialDensity = ['spacious', 'comfortable', 'compact'].includes(savedDensity) ? savedDensity : 'spacious';

  const savedValuationMode = safeReadLocalStorage('wh_valuation_mode', 'auto');
  const initialValuationMode = ['auto', 'ongoing', 'dated', 'historical'].includes(savedValuationMode)
    ? savedValuationMode
    : 'auto';

  const valuationDatePreset = ref('today'); // 'today' | 'inventory_20261101' | 'custom'
  const customValuationDate = ref('');
  const valuationDatePickerModel = ref(today);
  const maxValuationDate = today;

  const valuationMode = ref(initialValuationMode);
  const selectedWarehouseIds = ref(initialWhIds);
  const selectedPartnerKey = ref(safeReadLocalStorage('wh_selected_partner', null));
  const stockTypeCategory = ref('all'); // 'all' | 'fish' | 'guano' | 'emballage'
  const tableDensity = ref(initialDensity);

  // Shared hero badge metrics (populated by workspaces / store so hero shows skeleton until loaded)
  const heroStats = reactive({
    loaded: false,
    company_chambers_count: 0,
    third_party_chambers_count: 0,
    company_weight: 0,
    third_party_weight: 0,
    total_weight: 0,
    company_valuation: 0,
    third_party_valuation: 0,
    company_sejour_amount: 0,
    client_sejour_amount: 0,
    total_sejour_amount: 0,
  });

  function setHeroStats(patch = {}) {
    if (!patch || typeof patch !== 'object') return;
    Object.assign(heroStats, patch, { loaded: true });
    if (patch.total_weight === undefined) {
      heroStats.total_weight = Number(heroStats.company_weight || 0) + Number(heroStats.third_party_weight || 0);
    }
    if (patch.total_sejour_amount === undefined) {
      heroStats.total_sejour_amount = Number(heroStats.company_sejour_amount || 0) + Number(heroStats.client_sejour_amount || 0);
    }
  }

  const activeValuationDate = computed(() => {
    const todayStr = moment().format('YYYY-MM-DD');
    if (valuationDatePreset.value === 'inventory_20261101') {
      return '2026-11-01';
    }
    if (valuationDatePreset.value === 'custom' && customValuationDate.value) {
      const parsed = moment(customValuationDate.value).format('YYYY-MM-DD');
      return parsed > todayStr ? todayStr : parsed;
    }
    return todayStr;
  });

  const isHistoricalValuationDate = computed(() => activeValuationDate.value !== moment().format('YYYY-MM-DD'));

  const selectedClientId = computed(() => {
    if (!selectedPartnerKey.value || !String(selectedPartnerKey.value).startsWith('client:')) return null;
    const id = Number(String(selectedPartnerKey.value).split(':')[1]);
    return Number.isFinite(id) && id > 0 ? id : null;
  });

  const selectedSupplierId = computed(() => {
    if (!selectedPartnerKey.value || !String(selectedPartnerKey.value).startsWith('supplier:')) return null;
    const id = Number(String(selectedPartnerKey.value).split(':')[1]);
    return Number.isFinite(id) && id > 0 ? id : null;
  });

  // AbortController registry (per query key)
  const abortControllers = new Map();
  const debounceTimers = new Map();

  function getAbortSignal(queryKey) {
    if (!queryKey) return undefined;
    const prev = abortControllers.get(queryKey);
    if (prev) {
      prev.abort();
    }
    const next = new AbortController();
    abortControllers.set(queryKey, next);
    return next.signal;
  }

  function abortQuery(queryKey) {
    const ctrl = abortControllers.get(queryKey);
    if (ctrl) {
      ctrl.abort();
      abortControllers.delete(queryKey);
    }
  }

  function abortAllQueries() {
    abortControllers.forEach((ctrl) => {
      try {
        ctrl.abort();
      } catch {
        // ignore
      }
    });
    abortControllers.clear();
    debounceTimers.forEach((timerId) => clearTimeout(timerId));
    debounceTimers.clear();
  }

  function createDebouncedFn(key, fn, delay = 300) {
    return (...args) => {
      const existing = debounceTimers.get(key);
      if (existing) clearTimeout(existing);
      const timerId = setTimeout(() => {
        debounceTimers.delete(key);
        fn(...args);
      }, delay);
      debounceTimers.set(key, timerId);
    };
  }

  function setValuationDatePreset(preset) {
    valuationDatePreset.value = preset || 'today';
    if (valuationDatePreset.value === 'today') {
      customValuationDate.value = '';
      valuationDatePickerModel.value = moment().toDate();
    } else if (valuationDatePreset.value === 'inventory_20261101') {
      customValuationDate.value = '2026-11-01';
      valuationDatePickerModel.value = moment('2026-11-01').toDate();
    }
  }

  function setValuationCalendarDate(val) {
    if (!val) {
      clearValuationDateToToday();
      return;
    }
    const todayStr = moment().format('YYYY-MM-DD');
    let selectedStr = moment(val).format('YYYY-MM-DD');
    if (selectedStr > todayStr) selectedStr = todayStr;
    customValuationDate.value = selectedStr;
    valuationDatePreset.value = selectedStr === todayStr ? 'today' : 'custom';
    valuationDatePickerModel.value = moment(selectedStr).toDate();
  }

  function clearValuationDateToToday() {
    valuationDatePreset.value = 'today';
    customValuationDate.value = '';
    valuationDatePickerModel.value = moment().toDate();
  }

  function setValuationMode(mode) {
    const valid = ['auto', 'ongoing', 'dated', 'historical'].includes(mode) ? mode : 'auto';
    valuationMode.value = valid;
    safeWriteLocalStorage('wh_valuation_mode', valid);
  }

  function setSelectedWarehouseIds(ids) {
    const normalized = Array.isArray(ids)
      ? ids.map(Number).filter((n) => Number.isFinite(n) && n > 0)
      : [];
    selectedWarehouseIds.value = normalized;
    safeWriteLocalStorage('last_selected_warehouses', JSON.stringify(normalized));
  }

  function setSelectedPartnerKey(partnerKey) {
    selectedPartnerKey.value = partnerKey || null;
    safeWriteLocalStorage('wh_selected_partner', selectedPartnerKey.value);
  }

  function setStockTypeCategory(category) {
    stockTypeCategory.value = category || 'all';
  }

  function setTableDensity(density) {
    if (!['spacious', 'comfortable', 'compact'].includes(density)) return;
    tableDensity.value = density;
    safeWriteLocalStorage('wh_table_density', density);
  }

  function resetGlobalFilters() {
    clearValuationDateToToday();
    setValuationMode('auto');
    setSelectedWarehouseIds([]);
    setSelectedPartnerKey(null);
    setStockTypeCategory('all');
  }

  function buildQueryParams(overrides = {}) {
    return {
      date: activeValuationDate.value,
      valuation_mode: valuationMode.value || 'auto',
      stock_regime: overrides.stock_regime ?? 'all',
      stock_type: overrides.stock_type ?? stockTypeCategory.value ?? 'all',
      warehouse_ids: overrides.warehouse_ids !== undefined
        ? overrides.warehouse_ids
        : (selectedWarehouseIds.value.length ? selectedWarehouseIds.value : null),
      client_id: overrides.client_id !== undefined ? overrides.client_id : selectedClientId.value,
      supplier_id: overrides.supplier_id !== undefined ? overrides.supplier_id : selectedSupplierId.value,
      ...overrides,
    };
  }

  return {
    valuationDatePreset,
    customValuationDate,
    valuationDatePickerModel,
    maxValuationDate,
    activeValuationDate,
    isHistoricalValuationDate,
    valuationMode,
    selectedWarehouseIds,
    selectedPartnerKey,
    selectedClientId,
    selectedSupplierId,
    stockTypeCategory,
    tableDensity,
    heroStats,
    setHeroStats,
    setValuationDatePreset,
    setValuationCalendarDate,
    clearValuationDateToToday,
    setValuationMode,
    setSelectedWarehouseIds,
    setSelectedPartnerKey,
    setStockTypeCategory,
    setTableDensity,
    resetGlobalFilters,
    buildQueryParams,
    getAbortSignal,
    abortQuery,
    abortAllQueries,
    createDebouncedFn,
  };
}

export function provideWarehouseFilters() {
  const state = createWarehouseFiltersState();
  provide(WAREHOUSE_FILTERS_KEY, state);
  onBeforeUnmount(() => {
    state.abortAllQueries();
  });
  return state;
}

export function useWarehouseFilters() {
  const injected = inject(WAREHOUSE_FILTERS_KEY, null);
  if (injected) return injected;

  const localState = createWarehouseFiltersState();
  if (getCurrentInstance()) {
    onBeforeUnmount(() => {
      localState.abortAllQueries();
    });
  }
  return localState;
}
