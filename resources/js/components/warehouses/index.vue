<template>
  <v-card :class="['wh-shell-card', isDark ? 'wh-dark' : 'wh-light']" elevation="0">
    <!-- Hero Header & Global Reference Date / Config / Actions Strip -->
    <WarehouseHeroBar
      :loading="sync.syncLoading.value"
      :export-loading="exportLoading"
      @refresh="onHeroRefresh"
      @export="onHeroExport"
      @print="onOpenPrintDialog()"
      @date-change="onGlobalDateOrReset"
      @reset-filters="onGlobalDateOrReset"
    />

    <!-- 4-Workspace Top Navigation Bar (Zero 360px overflow via v-tabs show-arrows) -->
    <div class="border-b bg-surface px-2 px-md-4">
      <v-tabs v-model="sync.activeWorkspace.value" :color="activeTabAccent" show-arrows density="comfortable">
        <v-tab
          v-for="tab in workspaceTabs"
          :key="tab.value"
          :value="tab.value"
          :color="tab.color"
          class="text-none font-weight-bold"
        >
          <v-icon start size="18">{{ tab.icon }}</v-icon>
          <span>{{ tab.label }}</span>
          <v-chip v-if="tab.badge !== null" size="x-small" :color="tab.color" variant="tonal" class="ml-2 font-weight-bold">
            {{ tab.badge }}
          </v-chip>
          <v-icon
            v-if="sync.isWorkspaceStale(tab.value)"
            size="10"
            color="warning"
            class="ml-1"
            :title="tLabel('stale_needs_refresh', 'Updates available')"
          >
            mdi-circle
          </v-icon>
        </v-tab>
      </v-tabs>
    </div>

    <!-- Active Async Workspace with Keep-Alive Preservation -->
    <v-card-text class="pa-3 pa-md-4">
      <keep-alive>
        <component
          :is="activeWorkspaceComponent"
          :key="sync.activeWorkspace.value"
          ref="activeWorkspaceRef"
          v-bind="activeWorkspaceBindProps"
          @view-lot="onViewLot"
          @quick-transfer="onQuickTransfer"
          @open-traceability-tab="onOpenTraceabilityTab"
          @print="onOpenPrintDialog"
          @export="onHeroExport"
        />
      </keep-alive>
    </v-card-text>

    <!-- Lazy-Loaded Modals (mounted only on first open) -->
    <QuickTransferDialog
      v-if="quickTransferMounted"
      v-model="quickTransferOpen"
      :context="quickTransferContext"
      :warehouses="sync.allWarehouses.value"
      @transferred="onTransferCompleted"
    />

    <LotTraceabilityDialog
      v-if="traceabilityMounted"
      v-model="traceabilityOpen"
      :lot="activeTraceabilityLot"
      @open-in-tab="onOpenTraceabilityTab"
      @print="onOpenPrintDialog"
    />

    <WarehousePrintDialog
      v-if="printMounted"
      v-model="printModalOpen"
      :initial-view="printModalTargetView"
      :filter-context="printDialogFilterContext"
      @printed="onDocumentPrinted"
    />

    <!-- Rule 5: Coalesced Real-Time Summary Snackbar with Countdown Progress Bar -->
    <v-snackbar
      v-model="sync.summarySnackbar.show"
      location="bottom right"
      :color="sync.summarySnackbar.color || '#a21ee5'"
      :timeout="-1"
      elevation="12"
      rounded="xl"
      min-width="320"
      max-width="440"
      class="wh-summary-snackbar"
    >
      <div class="d-flex align-center ga-3">
        <v-avatar size="36" color="white" variant="tonal" rounded="lg">
          <v-icon size="20" color="white">{{ sync.summarySnackbar.icon }}</v-icon>
        </v-avatar>
        <div class="flex-grow-1 min-w-0">
          <div class="font-weight-bold text-body-2 text-white">{{ sync.summarySnackbar.title }}</div>
          <div class="text-caption text-white mt-0.5" style="opacity: 0.92;">{{ sync.summarySnackbar.message }}</div>
        </div>
        <v-btn icon size="x-small" variant="text" color="white" @click="sync.closeSummarySnackbar()">
          <v-icon size="16">mdi-close</v-icon>
        </v-btn>
      </div>
      <v-progress-linear :model-value="sync.snackbarProgress.value" color="white" height="3" class="mt-2 rounded" />
    </v-snackbar>
  </v-card>
</template>

<script setup>
import { ref, computed, h, defineAsyncComponent } from 'vue';
import { provideWarehouseSync } from './composables/useWarehouseSync';
import { provideWarehouseFilters } from './composables/useWarehouseFilters';
import { useWarehouseFormatters } from './composables/useWarehouseFormatters';
import WarehouseHeroBar from './components/WarehouseHeroBar.vue';
import WarehouseWorkspaceSkeleton from './components/WarehouseWorkspaceSkeleton.vue';

defineOptions({ name: 'WarehouseDashboard' });

const sync = provideWarehouseSync('company');
const filters = provideWarehouseFilters();
const { tLabel, isDark } = useWarehouseFormatters();

function makeAsyncWorkspace(loader, skeletonVariant = 'chamber-list') {
  return defineAsyncComponent({
    loader,
    loadingComponent: () => h(WarehouseWorkspaceSkeleton, { variant: skeletonVariant, count: 4 }),
    delay: 80,
  });
}

const CompanyStockWorkspace = makeAsyncWorkspace(() => import('./components/company/CompanyStockWorkspace.vue'), 'kpi-strip');
const ClientChambersWorkspace = makeAsyncWorkspace(() => import('./components/clients/ClientChambersWorkspace.vue'), 'kpi-strip');
const GlobalExplorersWorkspace = makeAsyncWorkspace(() => import('./components/explorers/GlobalExplorersWorkspace.vue'), 'chamber-list');
const IntelligenceWorkspace = makeAsyncWorkspace(() => import('./components/intelligence/IntelligenceWorkspace.vue'), 'floorplan');

const QuickTransferDialog = defineAsyncComponent(() => import('./components/dialogs/QuickTransferDialog.vue'));
const LotTraceabilityDialog = defineAsyncComponent(() => import('./components/dialogs/LotTraceabilityDialog.vue'));
const WarehousePrintDialog = defineAsyncComponent(() => import('./WarehousePrintDialog.vue'));

const WORKSPACE_MAP = {
  company: CompanyStockWorkspace,
  clients: ClientChambersWorkspace,
  explorers: GlobalExplorersWorkspace,
  intelligence: IntelligenceWorkspace,
};

const activeWorkspaceRef = ref(null);
const exportLoading = ref(false);
const explorersSubTab = ref(null);
const explorersSearch = ref('');
const intelligenceSubTab = ref('floorplan');
const intelligenceTrackingNumber = ref('');

const quickTransferMounted = ref(false);
const quickTransferOpen = ref(false);
const quickTransferContext = ref(null);

const traceabilityMounted = ref(false);
const traceabilityOpen = ref(false);
const activeTraceabilityLot = ref(null);

const printMounted = ref(false);
const printModalOpen = ref(false);
const printModalTargetView = ref('chambers');

const workspaceTabs = computed(() => [
  {
    value: 'company',
    label: tLabel('workspace_company_stock', 'Company Stock'),
    icon: 'mdi-factory',
    color: '#a21ee5',
    badge: sync.companyWarehouses.value.length || null,
  },
  {
    value: 'clients',
    label: tLabel('workspace_client_chambers', 'Client Chambers'),
    icon: 'mdi-account-group-outline',
    color: '#00838F',
    badge: sync.thirdPartyWarehouses.value.length || null,
  },
  {
    value: 'explorers',
    label: tLabel('workspace_global_explorers', 'Global Matrix & Explorers'),
    icon: 'mdi-table-search',
    color: '#a21ee5',
    badge: null,
  },
  {
    value: 'intelligence',
    label: tLabel('workspace_intelligence', 'Floorplan, Analytics & Traceability'),
    icon: 'mdi-floor-plan',
    color: '#a21ee5',
    badge: null,
  },
]);

const activeTabAccent = computed(() => (sync.activeWorkspace.value === 'clients' ? '#00838F' : '#a21ee5'));
const activeWorkspaceComponent = computed(() => WORKSPACE_MAP[sync.activeWorkspace.value] || CompanyStockWorkspace);

const activeWorkspaceBindProps = computed(() => {
  if (sync.activeWorkspace.value === 'explorers') {
    return { initialSubTab: explorersSubTab.value, initialSearch: explorersSearch.value };
  }
  if (sync.activeWorkspace.value === 'intelligence') {
    return { initialSubTab: intelligenceSubTab.value, initialTrackingNumber: intelligenceTrackingNumber.value };
  }
  return {};
});

const printDialogFilterContext = computed(() => ({
  date: filters.activeValuationDate.value,
  valuation_mode: filters.valuationMode.value,
  stock_regime: sync.activeWorkspace.value === 'company' ? 'company' : (sync.activeWorkspace.value === 'clients' ? 'third_party' : 'all'),
  stock_type: filters.stockTypeCategory.value || 'all',
  client_id: filters.selectedClientId.value,
  supplier_id: filters.selectedSupplierId.value,
  warehouse_ids: filters.selectedWarehouseIds.value,
  summary: filters.heroStats,
}));

function onViewLot(payload) {
  const lot = payload?.lot || payload;
  if (!lot) return;
  activeTraceabilityLot.value = lot;
  traceabilityMounted.value = true;
  traceabilityOpen.value = true;
}

function onQuickTransfer(payload) {
  if (!payload) return;
  quickTransferContext.value = payload;
  quickTransferMounted.value = true;
  quickTransferOpen.value = true;
}

function onTransferCompleted() {
  sync.markAllOtherWorkspacesStale(sync.activeWorkspace.value);
  sync.refreshActiveWorkspace(true);
}

function onOpenTraceabilityTab(lotOrTracking) {
  const raw = (typeof lotOrTracking === 'object' && lotOrTracking !== null)
    ? (lotOrTracking.reception_tracking_number || lotOrTracking.lot_number || lotOrTracking.raw_lot || '')
    : (lotOrTracking || '');
  intelligenceSubTab.value = 'traceability';
  intelligenceTrackingNumber.value = String(raw).trim();
  sync.activeWorkspace.value = 'intelligence';
}

function onGlobalDateOrReset() {
  sync.refreshActiveWorkspace(true);
}

function onHeroRefresh() {
  sync.refreshActiveWorkspace(true);
}

async function onHeroExport() {
  const instance = activeWorkspaceRef.value;
  if (!instance) return;
  exportLoading.value = true;
  try {
    if (typeof instance.exportCompanyStock === 'function') await instance.exportCompanyStock();
    else if (typeof instance.exportActiveView === 'function') await instance.exportActiveView();
    else if (typeof instance.exportData === 'function') await instance.exportData();
    else onOpenPrintDialog();
  } finally {
    exportLoading.value = false;
  }
}

function onOpenPrintDialog(viewOverride = null) {
  const defaultMap = { company: 'chambers', clients: 'chambers', explorers: 'stock_par_lot', intelligence: 'analytics' };
  printModalTargetView.value = (typeof viewOverride === 'string' && viewOverride)
    ? viewOverride
    : (defaultMap[sync.activeWorkspace.value] || 'stock_par_lot');
  printMounted.value = true;
  printModalOpen.value = true;
}

function onDocumentPrinted() {
  sync.triggerSummarySnackbar({
    title: tLabel('print', 'Print'),
    message: tLabel('print_triggered_success', 'Document prepared for printing.'),
    color: '#a21ee5',
    icon: 'mdi-printer',
  });
}
</script>

<style scoped>
.wh-shell-card {
  background: transparent;
  font-family: inherit;
}
</style>
