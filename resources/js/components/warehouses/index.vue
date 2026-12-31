<template>
  <v-card :class="['wh-hub-shell', isDark ? 'wh-dark wh-dark-root' : 'wh-light']" elevation="0">
    <!-- Clean Warehouse Module Gradient Hero Header -->
    <div class="wh-hub-hero">
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <!-- Left: Scope Icon, Title, Subtitle & Live Sync Badge -->
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="wh-hub-hero-icon flex-shrink-0">
            <v-icon size="26" color="white">{{ scopeMeta.icon }}</v-icon>
          </div>

          <div class="min-w-0">
            <div class="d-flex align-center ga-2 flex-wrap">
              <h1 class="wh-hub-hero-title mb-0">
                {{ scopeMeta.title }}
              </h1>
              <v-chip
                size="x-small"
                color="white"
                variant="outlined"
                class="font-weight-bold wh-live-chip"
              >
                <span class="wh-pulse-dot mr-2"></span>
                {{ tLabel('wh_live_sync_active', 'Live Sync') }}
              </v-chip>
            </div>
            <div class="wh-hub-hero-sub text-caption text-white mt-1">
              {{ scopeMeta.subtitle }}
            </div>
          </div>
        </div>

        <!-- Right: Dashboard / Statistics Toggle + Compact Header Icon Actions -->
        <div class="d-flex align-center ga-2 flex-wrap">
          <div class="wh-mode-toggle-wrap">
            <SegmentedPillToggle
              v-model="currentMode"
              :items="modeToggleItems"
              color="#a21ee5"
              size="small"
            />
          </div>

          <div class="d-flex align-center ga-1">
            <v-tooltip :text="tLabel('refresh', 'Refresh')" location="bottom">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="small"
                  variant="tonal"
                  color="white"
                  rounded="pill"
                  :loading="overviewLoading"
                  @click="refreshAll(true)"
                >
                  <v-icon size="18">mdi-refresh</v-icon>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip :text="tLabel('recalculation', 'Stock Recalculation')" location="bottom">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="small"
                  variant="tonal"
                  color="white"
                  rounded="pill"
                  @click="openRecalculationModal"
                >
                  <v-icon size="18">mdi-calculator-variant-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip :text="tLabel('print', 'Print')" location="bottom">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="small"
                  variant="tonal"
                  color="white"
                  rounded="pill"
                  @click="openPrintDialog"
                >
                  <v-icon size="18">mdi-printer</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
          </div>
        </div>
      </div>
    </div>

    <!-- MODE 1: DASHBOARD VIEW -->
    <div v-if="currentMode === 'dashboard'" class="wh-hub-dashboard-pane">
      <WarehouseActionFilterBar
        :scope="scope"
        :warehouses="scopedWarehouses"
        :clients="clientsList"
        :inventory-markers="currentInventoryMarkers"
        v-model:filters="currentFilters"
        :loading="overviewLoading"
        @refresh="refreshAll(true)"
        @reset="resetFilters"
      />

      <WarehouseKpiStrip
        :scope="scope"
        :kpis="overviewData?.kpis"
        :unit="overviewData?.unit || (scope === 'packaging' ? 'units' : 'Kg')"
        :loading="overviewLoading"
      />

      <WarehouseHierarchyTable
        :scope="scope"
        :filters="currentFilters"
        :groups="overviewData?.groups || []"
        :category-counts="overviewData?.category_counts || {}"
        :unit="overviewData?.unit || (scope === 'packaging' ? 'units' : 'Kg')"
        :loading="overviewLoading"
        :refresh-version="hubRefreshVersion"
        @select-category="onSelectCategory"
        @edit-wap="openWapDialog"
        @quick-transfer="openQuickTransfer"
        @open-timeline="openTimelineDialog"
        @open-wap-chart="openArticleWapChart"
      />
    </div>

    <!-- MODE 2: LOT / BON LEDGER & STOCK ON ANY DAY VIEW -->
    <div v-else-if="currentMode === 'lots'" class="wh-hub-lots-pane">
      <StockLotLedgerPanel
        :scope="scope"
        :warehouses="scopedWarehouses"
        :refresh-version="hubRefreshVersion"
      />
    </div>

    <!-- MODE 3: STATISTICS OVER TIME VIEW -->
    <div v-else class="wh-hub-statistics-pane">
      <WarehouseStatisticsView
        :scope="scope"
        :warehouses="scopedWarehouses"
        :clients="clientsList"
        :inventory-markers="currentInventoryMarkers"
        :initial-filters="currentFilters"
        :refresh-version="hubRefreshVersion"
        @open-timeline="openTimelineDialog"
      />
    </div>

    <!-- Chronological Balance Timeline Modal -->
    <WarehouseBalanceTimelineDialog
      v-model="timelineDialogOpen"
      :balance="activeTimelineBalance"
      :scope="scope"
      :filters="currentFilters"
      :refresh-version="hubRefreshVersion"
      @quick-transfer="openQuickTransfer"
    />

    <!-- Quick WAP Edit Modal -->
    <WarehouseWapQuickDialog
      v-model="wapDialogOpen"
      :article="wapEditArticle"
      :warehouses="scopedWarehouses"
      @saved="onWapSaved"
    />

    <!-- Article WAP Over Time Chart Modal -->
    <WarehouseArticleWapChartDialog
      v-model="articleWapChartOpen"
      :article="activeWapChartArticle"
      :scope="scope"
      :filters="currentFilters"
      :refresh-version="hubRefreshVersion"
    />

    <!-- Lazy-Mounted Quick Transfer Modal -->
    <QuickTransferDialog
      v-if="quickTransferMounted"
      v-model="quickTransferOpen"
      :context="quickTransferContext"
      :warehouses="allMerchandiseWarehouses"
      @transferred="onTransferCompleted"
    />

    <!-- Lazy-Mounted Print Modal -->
    <WarehousePrintDialog
      v-if="printMounted"
      v-model="printModalOpen"
      :initial-view="printModalTargetView"
      :filter-context="printDialogFilterContext"
      @printed="onDocumentPrinted"
    />

    <!-- Lazy-Mounted Stock Recalculation Modal -->
    <v-dialog
      v-if="recalcMounted"
      v-model="recalcModalOpen"
      max-width="1180"
      width="95vw"
      scrollable
    >
      <v-card
        :class="['rounded-xl border bg-surface overflow-hidden', { 'wh-dark-root': isDark }]"
        style="border-radius: 20px !important;"
        elevation="16"
      >
        <div
          class="px-5 px-sm-6 py-4 text-white d-flex align-center justify-space-between ga-3"
          style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);"
        >
          <div class="d-flex align-center ga-3 min-w-0">
            <div class="wh-dialog-hero-icon flex-shrink-0">
              <v-icon color="white" size="22">mdi-calculator-variant-outline</v-icon>
            </div>
            <div class="min-w-0">
              <div class="font-weight-bold text-subtitle-1 text-white text-truncate">
                {{ tLabel('recalculation', 'Stock Recalculation') }}
              </div>
              <div class="text-caption text-white text-truncate" style="opacity: 0.9;">
                {{ scopeMeta.title }}
              </div>
            </div>
          </div>
          <v-btn
            icon
            size="small"
            variant="text"
            color="white"
            rounded="pill"
            @click="recalcModalOpen = false"
          >
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="pa-5 pa-md-6">
          <WarehouseRecalculation
            :warehouses="allMerchandiseWarehouses"
            @recalculated="onRecalculated"
          />
        </v-card-text>
      </v-card>
    </v-dialog>

    <!-- Rule 5: Coalesced Real-Time & CRUD Summary Snackbar with Countdown Progress Bar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      location="bottom right"
      :color="summarySnackbar.color || '#a21ee5'"
      :timeout="-1"
      elevation="12"
      rounded="xl"
      min-width="320"
      max-width="440"
      class="wh-summary-snackbar"
    >
      <div class="d-flex align-center ga-3">
        <v-avatar size="36" color="white" variant="tonal" rounded="lg">
          <v-icon size="20" color="white">{{ summarySnackbar.icon }}</v-icon>
        </v-avatar>
        <div class="flex-grow-1 min-w-0">
          <div class="font-weight-bold text-body-2 text-white">{{ summarySnackbar.title }}</div>
          <div class="text-caption text-white mt-1" style="opacity: 0.92;">{{ summarySnackbar.message }}</div>
        </div>
        <v-btn icon size="x-small" variant="text" color="white" @click="closeSummarySnackbar">
          <v-icon size="16">mdi-close</v-icon>
        </v-btn>
      </div>
      <v-progress-linear
        :model-value="snackbarProgress"
        color="white"
        height="3"
        class="mt-2 rounded"
      />
    </v-snackbar>
  </v-card>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onActivated, onBeforeUnmount, defineAsyncComponent } from 'vue';
import { useRoute } from 'vue-router';
import axios from 'axios';
import moment from 'moment';
import mitt from '@/plugins/mitt';
import { useWarehouse } from '@/stores/Warehouse';
import { useClient } from '@/stores/Client';
import { normalizeStockType } from '@/utils/warehouseSelectHelper';
import { useSegmentedTabRoute } from '@/composables/useSegmentedTabRoute';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { useWarehouseFormatters } from './composables/useWarehouseFormatters';
import WarehouseActionFilterBar from './hub/WarehouseActionFilterBar.vue';
import WarehouseKpiStrip from './hub/WarehouseKpiStrip.vue';
import WarehouseWapQuickDialog from './hub/WarehouseWapQuickDialog.vue';
import WarehouseBalanceTimelineDialog from './hub/WarehouseBalanceTimelineDialog.vue';
import WarehouseArticleWapChartDialog from './hub/WarehouseArticleWapChartDialog.vue';
import WarehouseHierarchyTable from './hub/WarehouseHierarchyTable.vue';
import WarehouseStatisticsView from './hub/WarehouseStatisticsView.vue';
import StockLotLedgerPanel from './hub/StockLotLedgerPanel.vue';

defineOptions({ name: 'WarehouseDashboard' });

const QuickTransferDialog = defineAsyncComponent(() => import('./components/dialogs/QuickTransferDialog.vue'));
const WarehousePrintDialog = defineAsyncComponent(() => import('./WarehousePrintDialog.vue'));
const WarehouseRecalculation = defineAsyncComponent(() => import('./WarehouseRecalculation.vue'));

const VALID_SCOPES = new Set(['company', 'client', 'packaging']);

function createDefaultFilters(scopeKey) {
  return {
    warehouse_ids: [],
    article_category: scopeKey === 'packaging' ? 'PackageType' : 'all',
    client_id: null,
    status: 'in_stock',
    valuation_mode: 'auto',
    date_start: null,
    date_end: null,
    search: '',
  };
}

function createScopeState(scopeKey) {
  return {
    mode: 'dashboard',
    filters: createDefaultFilters(scopeKey),
    overviewData: null,
    overviewLoading: false,
    overviewLoaded: false,
    inventoryMarkers: [],
    markersLoaded: false,
    stale: false,
    markersStale: false,
    lastFetchKey: '',
  };
}

// Persistent per-scope workspace cache (Rule 3: switching sub-navs preserves live state)
const scopeCache = reactive({
  company: createScopeState('company'),
  client: createScopeState('client'),
  packaging: createScopeState('packaging'),
});

const route = useRoute();
const warehouseStore = useWarehouse();
const clientStore = useClient();
const { tLabel, formatNumber, currency, isDark } = useWarehouseFormatters();

const scope = computed(() => {
  const raw = route.meta?.warehouseScope;
  return VALID_SCOPES.has(raw) ? raw : 'company';
});

const activeState = computed(() => scopeCache[scope.value]);

const VALID_MODES = ['dashboard', 'lots', 'statistics'];

const { setSegmentedTab: setWarehouseModeTab } = useSegmentedTabRoute({
  routeNames: ['warehouses_company', 'warehouses_client', 'warehouses_packaging'],
  defaultTab: 'dashboard',
  toQuery: (val) => (val === 'lots' || val === 'statistics' ? val : null),
  fromQuery: (q) => (q === 'lots' || q === 'statistics' ? q : 'dashboard'),
  getTab: () => activeState.value.mode,
  setTab: (val) => {
    activeState.value.mode = VALID_MODES.includes(val) ? val : 'dashboard';
  },
});

const currentMode = computed({
  get: () => activeState.value.mode,
  set: (val) => {
    const next = VALID_MODES.includes(val) ? val : 'dashboard';
    setWarehouseModeTab(next);
  },
});

const currentFilters = computed({
  get: () => activeState.value.filters,
  set: (val) => {
    activeState.value.filters = val;
  },
});

const overviewData = computed(() => activeState.value.overviewData);
const overviewLoading = computed(() => activeState.value.overviewLoading);
const currentInventoryMarkers = computed(() => activeState.value.inventoryMarkers);

const hubRefreshVersion = ref(0);

// Modals state
const timelineDialogOpen = ref(false);
const activeTimelineBalance = ref(null);

const wapDialogOpen = ref(false);
const wapEditArticle = ref(null);

const articleWapChartOpen = ref(false);
const activeWapChartArticle = ref(null);

const quickTransferMounted = ref(false);
const quickTransferOpen = ref(false);
const quickTransferContext = ref(null);

const printMounted = ref(false);
const printModalOpen = ref(false);
const printModalTargetView = ref('chambers');

const recalcMounted = ref(false);
const recalcModalOpen = ref(false);

// Rule 5 Summary Snackbar
const summarySnackbar = reactive({
  show: false,
  title: '',
  message: '',
  color: '#a21ee5',
  icon: 'mdi-check-circle',
});
const snackbarProgress = ref(100);
let snackbarInterval = null;

function closeSummarySnackbar() {
  if (snackbarInterval) {
    clearInterval(snackbarInterval);
    snackbarInterval = null;
  }
  summarySnackbar.show = false;
}

function triggerSummarySnackbar({
  title,
  message,
  color = '#a21ee5',
  icon = 'mdi-check-circle',
}) {
  if (snackbarInterval) {
    clearInterval(snackbarInterval);
    snackbarInterval = null;
  }
  summarySnackbar.title = title || '';
  summarySnackbar.message = message || '';
  summarySnackbar.color = color || '#a21ee5';
  summarySnackbar.icon = icon || 'mdi-check-circle';
  summarySnackbar.show = true;
  snackbarProgress.value = 100;

  const step = 100 / 80; // 8000ms countdown
  snackbarInterval = setInterval(() => {
    snackbarProgress.value = Math.max(0, snackbarProgress.value - step);
    if (snackbarProgress.value <= 0) {
      closeSummarySnackbar();
    }
  }, 100);
}

const scopeMeta = computed(() => {
  if (scope.value === 'client') {
    return {
      icon: 'mdi-account-tie-outline',
      title: tLabel('warehouses_client', 'Client Custody Warehouses'),
      subtitle: tLabel('wh_client_subtitle', 'Third-party partner chambers, custody valuation & séjour tracking'),
    };
  }
  if (scope.value === 'packaging') {
    return {
      icon: 'mdi-package-variant-closed',
      title: tLabel('warehouses_packaging', 'Packaging Warehouses'),
      subtitle: tLabel('wh_packaging_subtitle', 'Packaging & carton stocks tracked in units with full flow traceability'),
    };
  }
  return {
    icon: 'mdi-factory',
    title: tLabel('warehouses_company', 'Company Warehouses'),
    subtitle: tLabel('wh_company_subtitle', 'Company cold-storage chambers, article-type WAP valuation & stock hierarchy'),
  };
});

const modeToggleItems = computed(() => [
  {
    value: 'dashboard',
    label: tLabel('wh_mode_dashboard', 'Dashboard'),
    icon: 'mdi-view-dashboard-outline',
  },
  {
    value: 'lots',
    label: tLabel('wh_mode_lots', 'Lot Ledger'),
    icon: 'mdi-barcode-scan',
  },
  {
    value: 'statistics',
    label: tLabel('wh_mode_statistics', 'Statistics Over Time'),
    icon: 'mdi-chart-timeline-variant-shimmer',
  },
]);

function isPackagingWh(w) {
  return Boolean(w?.is_carton_source) || String(w?.warehouse_type || '').toLowerCase() === 'packagetype';
}

const scopedWarehouses = computed(() => {
  let raw = [];
  if (scope.value === 'company') {
    raw = Array.isArray(warehouseStore.companyStockWarehouses)
      ? warehouseStore.companyStockWarehouses
      : (warehouseStore.list || []).filter(
          (w) => w && normalizeStockType(w.stock_type) === 'company' && !isPackagingWh(w)
        );
  } else if (scope.value === 'client') {
    raw = Array.isArray(warehouseStore.clientStockWarehouses)
      ? warehouseStore.clientStockWarehouses
      : (warehouseStore.list || []).filter(
          (w) => w && normalizeStockType(w.stock_type) === 'third_party' && !isPackagingWh(w)
        );
  } else {
    raw = Array.isArray(warehouseStore.packagingWarehouses)
      ? warehouseStore.packagingWarehouses
      : (warehouseStore.list || []).filter(
          (w) => w && normalizeStockType(w.stock_type) !== 'spare_parts' && isPackagingWh(w)
        );
  }
  return raw.map((w) => ({
    ...w,
    title: w.name,
    value: w.id,
  }));
});

const allMerchandiseWarehouses = computed(() =>
  (warehouseStore.merchandiseWarehouses || []).map((w) => ({
    ...w,
    title: w.name,
    value: w.id,
  }))
);

const clientsList = computed(() =>
  (clientStore.list || []).map((c) => ({
    ...c,
    title: c.name,
    value: c.id,
  }))
);

const printDialogFilterContext = computed(() => {
  const f = currentFilters.value;
  return {
    date: f.date_end || moment().format('YYYY-MM-DD'),
    date_from: f.date_start || null,
    date_to: f.date_end || null,
    valuation_mode: f.valuation_mode || 'auto',
    stock_regime: scope.value === 'company' ? 'company' : (scope.value === 'client' ? 'third_party' : 'all'),
    stock_type: scope.value === 'packaging' ? 'emballage' : 'all',
    client_id: f.client_id || null,
    warehouse_ids: Array.isArray(f.warehouse_ids) ? f.warehouse_ids : [],
    summary: overviewData.value?.kpis || {},
  };
});

function buildOverviewParams(scopeKey) {
  const f = scopeCache[scopeKey].filters;
  const params = {
    scope: scopeKey,
    status: f.status || 'in_stock',
    valuation_mode: scopeKey === 'packaging' ? 'auto' : (f.valuation_mode || 'auto'),
  };
  if (Array.isArray(f.warehouse_ids) && f.warehouse_ids.length > 0) {
    params.warehouse_ids = f.warehouse_ids;
  }
  if (f.article_category && f.article_category !== 'all') {
    params.article_category = f.article_category;
  }
  if (scopeKey === 'client' && f.client_id) {
    params.client_id = f.client_id;
  }
  if (f.date_start) params.date_start = f.date_start;
  if (f.date_end) params.date_end = f.date_end;
  if (f.search && String(f.search).trim() !== '') {
    params.search = String(f.search).trim();
  }
  return params;
}

const overviewSeqByScope = { company: 0, client: 0, packaging: 0 };
let filterFetchTimer = null;

async function fetchOverview(scopeKey = scope.value, force = false) {
  const state = scopeCache[scopeKey];
  if (!state) return;

  const params = buildOverviewParams(scopeKey);
  const fetchKey = JSON.stringify(params);

  if (!force && state.overviewLoaded && !state.stale && state.lastFetchKey === fetchKey) {
    return;
  }

  const seq = ++overviewSeqByScope[scopeKey];
  state.overviewLoading = true;

  try {
    const res = await axios.get('/api/warehouses/hub/overview', { params });
    if (seq !== overviewSeqByScope[scopeKey]) return;
    state.overviewData = res.data || null;
    state.overviewLoaded = true;
    state.stale = false;
    state.lastFetchKey = fetchKey;
  } catch (err) {
    console.error('[WarehouseHub] overview fetch error:', err);
  } finally {
    if (seq === overviewSeqByScope[scopeKey]) {
      state.overviewLoading = false;
    }
  }
}

async function fetchInventoryMarkers(scopeKey = scope.value, force = false) {
  const state = scopeCache[scopeKey];
  if (!state) return;
  const whIds = state.filters.warehouse_ids || [];
  if (!force && state.markersLoaded && !state.markersStale) {
    return;
  }

  try {
    const params = { scope: scopeKey };
    if (whIds.length > 0) {
      params.warehouse_ids = whIds;
    }
    const res = await axios.get('/api/warehouses/hub/inventory-markers', { params });
    state.inventoryMarkers = Array.isArray(res.data?.markers) ? res.data.markers : [];
    state.markersLoaded = true;
    state.markersStale = false;
  } catch (err) {
    console.error('[WarehouseHub] inventory markers fetch error:', err);
  }
}

function markOtherScopesStale(activeScope = scope.value, includeMarkers = false) {
  ['company', 'client', 'packaging'].forEach((k) => {
    if (k !== activeScope) {
      scopeCache[k].stale = true;
      if (includeMarkers) {
        scopeCache[k].markersStale = true;
      }
    }
  });
}

async function refreshAll(force = true) {
  const active = scope.value;
  if (force) {
    hubRefreshVersion.value += 1;
    markOtherScopesStale(active, true);
  }
  await Promise.all([
    fetchInventoryMarkers(active, force),
    activeState.value.mode === 'dashboard' ? fetchOverview(active, force) : Promise.resolve(),
  ]);
}

function resetFilters() {
  const active = scope.value;
  scopeCache[active].filters = createDefaultFilters(active);
  scopeCache[active].markersStale = true;
  refreshAll(true);
}

function onSelectCategory(category) {
  const nextCat = category || 'all';
  if (activeState.value.filters.article_category !== nextCat) {
    activeState.value.filters = {
      ...activeState.value.filters,
      article_category: nextCat,
    };
  }
}

function openTimelineDialog(balanceRow) {
  if (!balanceRow) return;
  const resolvedId =
    balanceRow.id ?? balanceRow.balance_id ?? balanceRow.warehouse_balance_id ?? null;
  if (!resolvedId) return;
  activeTimelineBalance.value = {
    ...balanceRow,
    id: resolvedId,
    balance_id: resolvedId,
  };
  timelineDialogOpen.value = true;
}

function openWapDialog(article) {
  if (!article) return;
  wapEditArticle.value = article;
  wapDialogOpen.value = true;
}

function openArticleWapChart(article) {
  if (!article || !article.stockable_type || !article.stockable_id) return;
  activeWapChartArticle.value = article;
  articleWapChartOpen.value = true;
}

function onWapSaved(payload) {
  hubRefreshVersion.value += 1;
  markOtherScopesStale(scope.value, false);
  fetchOverview(scope.value, true);

  const artName = payload?.article?.name || payload?.summary_snackbar?.title || '';
  const wapVal = payload?.wap?.wap ?? payload?.summary_snackbar?.wap ?? 0;
  const wapCreatedMsg = tLabel('wh_wap_created_snackbar', 'WAP price rule created successfully');
  triggerSummarySnackbar({
    title: tLabel('wh_edit_wap', 'Edit Article WAP'),
    message: `${artName ? artName + ' • ' : ''}${formatNumber(wapVal)} ${currency.value}/Kg — ${wapCreatedMsg}`,
    color: '#a21ee5',
    icon: 'mdi-cash-sync',
  });
}

function openQuickTransfer(balanceRow) {
  if (!balanceRow) return;
  quickTransferContext.value = {
    ...balanceRow,
    remaining_weight: balanceRow.remaining_weight ?? balanceRow.remaining_qty ?? 0,
  };
  quickTransferMounted.value = true;
  quickTransferOpen.value = true;
}

function onTransferCompleted() {
  hubRefreshVersion.value += 1;
  markOtherScopesStale(scope.value, false);
  fetchOverview(scope.value, true);
  triggerSummarySnackbar({
    title: tLabel('transfer_success_msg', 'Transfer Completed'),
    message: tLabel('wh_realtime_updated', 'Warehouse balances refreshed'),
    color: '#a21ee5',
    icon: 'mdi-swap-horizontal',
  });
}

function openPrintDialog() {
  printModalTargetView.value = currentMode.value === 'statistics' ? 'analytics' : 'chambers';
  printMounted.value = true;
  printModalOpen.value = true;
}

function onDocumentPrinted() {
  triggerSummarySnackbar({
    title: tLabel('print', 'Print'),
    message: tLabel('print_triggered_success', 'Document prepared for printing.'),
    color: '#a21ee5',
    icon: 'mdi-printer',
  });
}

function openRecalculationModal() {
  recalcMounted.value = true;
  recalcModalOpen.value = true;
}

function onRecalculated() {
  hubRefreshVersion.value += 1;
  markOtherScopesStale(scope.value, true);
  refreshAll(true);
  triggerSummarySnackbar({
    title: tLabel('recalculation', 'Stock Recalculation'),
    message: tLabel('wh_realtime_updated', 'Stock recalculated and refreshed'),
    color: '#a21ee5',
    icon: 'mdi-calculator-variant-outline',
  });
}

// Watch scope switch -> load cached or fresh data without resetting existing filters
watch(
  scope,
  (nextScope) => {
    if (nextScope === 'client' && (!clientStore.list || clientStore.list.length === 0)) {
      clientStore.fetchClients();
    }
    fetchInventoryMarkers(nextScope, scopeCache[nextScope].markersStale);
    if (scopeCache[nextScope].mode === 'dashboard') {
      fetchOverview(nextScope, scopeCache[nextScope].stale);
    }
  },
  { immediate: true }
);

// Watch current scope filters -> debounced overview fetch & marker refresh when warehouses change
watch(
  () => JSON.stringify(activeState.value.filters),
  () => {
    if (filterFetchTimer) clearTimeout(filterFetchTimer);
    filterFetchTimer = setTimeout(() => {
      if (activeState.value.mode === 'dashboard') {
        fetchOverview(scope.value, true);
      }
    }, 150);
  }
);

watch(
  () => JSON.stringify(activeState.value.filters.warehouse_ids),
  () => {
    fetchInventoryMarkers(scope.value, true);
  }
);

watch(currentMode, (nextMode) => {
  if (nextMode === 'dashboard' && (activeState.value.stale || !activeState.value.overviewLoaded)) {
    fetchOverview(scope.value, true);
  }
});

// WebSocket Real-Time Sync Listener (Rule 3 & Rule 5)
const HUB_SYNC_MODELS = new Set([
  'Warehouse',
  'WarehouseBalance',
  'WarehouseBalanceOperation',
  'StockLot',
  'StockLotMovement',
  'FishTypeWap',
  'Inventory',
  'WarehouseTransfer',
  'WarehouseStockReset',
  'Charge',
  'DetailCharge',
  'Production',
  'DetailProduction',
  'DetailProductionPackage',
  'PackageSecondaryConfig',
  'Shipping',
  'DetailShipping',
  'Client',
  'SejourRate',
]);

let wsCoalesceTimer = null;
const bufferedModels = new Map();
let wsBound = false;

function flushWsEvents() {
  wsCoalesceTimer = null;
  if (bufferedModels.size === 0) return;

  const changedModels = Array.from(bufferedModels.keys());
  const parts = [];
  bufferedModels.forEach((count, model) => {
    parts.push(count > 1 ? `${model} ×${count}` : model);
  });
  bufferedModels.clear();

  if (changedModels.some((m) => m === 'Warehouse' || m === 'SejourRate')) {
    warehouseStore.fetchWarehouses();
  }
  if (changedModels.includes('Client')) {
    clientStore.fetchClients();
  }

  const markersAffected = changedModels.some((m) =>
    ['Inventory', 'WarehouseStockReset', 'Warehouse'].includes(m)
  );

  hubRefreshVersion.value += 1;
  markOtherScopesStale(scope.value, markersAffected);

  if (markersAffected) {
    fetchInventoryMarkers(scope.value, true);
  }
  if (activeState.value.mode === 'dashboard') {
    fetchOverview(scope.value, true);
  } else {
    activeState.value.stale = true;
  }

  triggerSummarySnackbar({
    title: tLabel('wh_realtime_updated', 'Real-Time Stock Sync'),
    message: parts.join(', '),
    color: '#a21ee5',
    icon: 'mdi-sync',
  });
}

function onWsModelChanged(eventData) {
  if (!eventData || !eventData.model || !HUB_SYNC_MODELS.has(eventData.model)) return;
  bufferedModels.set(eventData.model, (bufferedModels.get(eventData.model) || 0) + 1);
  if (wsCoalesceTimer) clearTimeout(wsCoalesceTimer);
  wsCoalesceTimer = setTimeout(flushWsEvents, 900);
}

function bindWs() {
  warehouseStore.initSync();
  clientStore.initSync();
  if (wsBound) return;
  wsBound = true;
  mitt.on('model-changed', onWsModelChanged);
}

function unbindWs() {
  if (!wsBound) return;
  wsBound = false;
  mitt.off('model-changed', onWsModelChanged);
}

onMounted(() => {
  bindWs();
  if (!warehouseStore.list || warehouseStore.list.length === 0) {
    warehouseStore.fetchWarehouses();
  }
  if (!clientStore.list || clientStore.list.length === 0) {
    clientStore.fetchClients();
  }
});

onActivated(() => {
  bindWs();
  if (activeState.value.stale && activeState.value.mode === 'dashboard') {
    fetchOverview(scope.value, true);
  }
  if (activeState.value.markersStale) {
    fetchInventoryMarkers(scope.value, true);
  }
});

onBeforeUnmount(() => {
  unbindWs();
  if (filterFetchTimer) clearTimeout(filterFetchTimer);
  if (wsCoalesceTimer) clearTimeout(wsCoalesceTimer);
  closeSummarySnackbar();
});
</script>

<style scoped>
.wh-hub-shell {
  background: transparent;
  font-family: inherit;
  padding: 16px 20px 28px;
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.wh-hub-dashboard-pane,
.wh-hub-lots-pane,
.wh-hub-statistics-pane {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.wh-dialog-hero-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  display: flex;
  align-items: center;
  justify-content: center;
}

.wh-hub-hero {
  background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);
  border-radius: 18px;
  padding: 16px 22px;
  color: #ffffff;
  box-shadow: 0 10px 28px -10px rgba(162, 30, 229, 0.45);
}

.wh-hub-hero-icon {
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  border-radius: 14px;
  width: 46px;
  height: 46px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.wh-hub-hero-title {
  font-size: 1.25rem;
  font-weight: 800;
  letter-spacing: -0.02em;
  line-height: 1.2;
  color: #ffffff;
}

.wh-hub-hero-sub {
  opacity: 0.9;
  font-size: 0.8rem;
}

.wh-live-chip {
  border-color: rgba(255, 255, 255, 0.45) !important;
}

.wh-pulse-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background-color: #69F0AE;
  display: inline-block;
  animation: whHubPulse 1.8s infinite;
}

@keyframes whHubPulse {
  0% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(105, 240, 174, 0.7);
  }
  70% {
    transform: scale(1.15);
    box-shadow: 0 0 0 7px rgba(105, 240, 174, 0);
  }
  100% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(105, 240, 174, 0);
  }
}

.wh-mode-toggle-wrap {
  background: rgba(255, 255, 255, 0.96);
  border-radius: 9999px;
  padding: 2px;
  box-shadow: 0 4px 14px rgba(15, 23, 42, 0.16);
}

.wh-dark-root .wh-mode-toggle-wrap {
  background: rgba(15, 23, 42, 0.78);
  border: 1px solid rgba(255, 255, 255, 0.16);
}

@media (max-width: 768px) {
  .wh-hub-shell {
    padding: 12px 12px 20px;
  }
  .wh-hub-hero {
    padding: 14px 16px;
  }
  .wh-hub-hero-title {
    font-size: 1.08rem;
  }
}
</style>
