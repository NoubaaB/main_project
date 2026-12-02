<template>
  <div class="wh-global-explorers-workspace">
    <!-- Unified Explorer Sub-Tabs -->
    <v-card class="mb-3 rounded-2xl border bg-surface overflow-hidden" elevation="0">
      <v-tabs
        v-model="activeSubTab"
        color="#a21ee5"
        show-arrows
        density="comfortable"
      >
        <v-tab value="stock_par_lot" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-barcode-scan</v-icon>
          {{ tLabel('lots_by_tracking', 'Lots by Tracking No.') }}
        </v-tab>
        <v-tab value="species" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-fish</v-icon>
          {{ tLabel('species_catalog', 'Species Catalog') }}
        </v-tab>
        <v-tab value="journal" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-clipboard-text-clock-outline</v-icon>
          {{ tLabel('movements_journal', 'Movements Journal') }}
        </v-tab>
      </v-tabs>
    </v-card>

    <!-- Shared AddCharge-Style Scope Filters (Search, Regime, Partner, Chambers, Category) -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <v-col cols="12" sm="6" lg="3">
          <v-text-field
            v-model="explorerSearch"
            density="compact"
            variant="outlined"
            rounded
            clearable
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-magnify"
            :label="tLabel('search_chambers_species_lots', 'Search tracking no., species, supplier...')"
          />
        </v-col>

        <v-col cols="12" sm="6" lg="2">
          <v-select
            v-model="stockRegime"
            :items="regimeOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-shield-account-outline"
            :label="tLabel('stock_regime', 'Regime')"
          />
        </v-col>

        <v-col cols="12" sm="6" lg="3">
          <v-autocomplete
            v-model="selectedPartner"
            :items="partnerOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            clearable
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-account-tie-outline"
            :label="tLabel('partner', 'Partner (Client / Supplier)')"
          />
        </v-col>

        <v-col cols="12" sm="6" lg="2">
          <v-autocomplete
            v-model="selectedChamberIds"
            :items="sync.allWarehouses.value"
            item-title="name"
            item-value="id"
            multiple
            chips
            closable-chips
            density="compact"
            variant="outlined"
            rounded
            clearable
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-snowflake"
            :label="tLabel('chambers', 'Chambers')"
          />
        </v-col>

        <v-col cols="12" sm="6" lg="2">
          <v-select
            v-model="stockType"
            :items="articleTypeOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-shape-outline"
            :label="tLabel('article_category', 'Article Type')"
          />
        </v-col>
      </v-row>
    </v-card>

    <!-- Active Explorer View (Keep-Alive State Preserved) -->
    <keep-alive>
      <component
        :is="activeExplorerComponent"
        :key="activeSubTab"
        ref="activeExplorerRef"
        :stock-regime="stockRegime"
        :stock-type="stockType"
        :search="explorerSearch || ''"
        :chamber-ids="selectedChamberIds"
        :client-id="activeClientId"
        :supplier-id="activeSupplierId"
        @view-lot="(lot) => emit('view-lot', lot)"
        @quick-transfer="(payload) => emit('quick-transfer', payload)"
        @open-traceability-tab="(lot) => emit('open-traceability-tab', lot)"
        @print="(payload) => emit('print', payload)"
        @drill-to-lots="onDrillToLots"
      />
    </keep-alive>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, defineAsyncComponent } from 'vue';
import { useClient } from '@/stores/Client';
import { useSupplier } from '@/stores/Supplier';
import { useWarehouseSync } from '../../composables/useWarehouseSync';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';

defineOptions({ name: 'GlobalExplorersWorkspace' });

const StockParLotTable = defineAsyncComponent(() => import('./StockParLotTable.vue'));
const SpeciesCatalogTable = defineAsyncComponent(() => import('./SpeciesCatalogTable.vue'));
const MovementsJournalPanel = defineAsyncComponent(() => import('./MovementsJournalPanel.vue'));

const props = defineProps({
  initialSubTab: {
    type: String,
    default: 'stock_par_lot',
  },
  initialSearch: {
    type: String,
    default: '',
  },
});

const emit = defineEmits([
  'view-lot',
  'quick-transfer',
  'open-traceability-tab',
  'print',
  'export',
]);

const sync = useWarehouseSync();
const filters = useWarehouseFilters();
const clientStore = useClient();
const supplierStore = useSupplier();
const { tLabel } = useWarehouseFormatters();

const VALID_TABS = ['stock_par_lot', 'species', 'journal'];
const activeSubTab = ref(VALID_TABS.includes(props.initialSubTab) ? props.initialSubTab : 'stock_par_lot');
const explorerSearch = ref(props.initialSearch || '');
const stockRegime = ref('all');
const stockType = ref(filters.stockTypeCategory.value || 'all');
const selectedChamberIds = ref([...(filters.selectedWarehouseIds.value || [])]);
const selectedPartner = ref(filters.selectedPartnerKey.value || null);
const activeExplorerRef = ref(null);

const COMPONENT_MAP = {
  stock_par_lot: StockParLotTable,
  species: SpeciesCatalogTable,
  journal: MovementsJournalPanel,
};

const activeExplorerComponent = computed(() => COMPONENT_MAP[activeSubTab.value] || StockParLotTable);

const regimeOptions = computed(() => [
  { value: 'all', title: tLabel('all', 'All Regimes') },
  { value: 'company', title: tLabel('company_stock', 'Company Stock') },
  { value: 'third_party', title: tLabel('client_chambers', 'Client Chambers') },
]);

const articleTypeOptions = computed(() => [
  { value: 'all', title: tLabel('all', 'All Types') },
  { value: 'fish', title: tLabel('fish_species', 'Fish') },
  { value: 'guano', title: tLabel('guano', 'Guano / By-product') },
  { value: 'emballage', title: tLabel('packaging', 'Packaging') },
]);

const partnerOptions = computed(() => {
  const opts = [];
  (clientStore.list || []).forEach((c) => {
    opts.push({
      value: `client:${c.id}`,
      title: `${tLabel('client', 'Client')}: ${c.name}`,
    });
  });
  (supplierStore.list || []).forEach((s) => {
    opts.push({
      value: `supplier:${s.id}`,
      title: `${tLabel('supplier', 'Supplier')}: ${s.name}`,
    });
  });
  return opts;
});

const activeClientId = computed(() => {
  if (!selectedPartner.value || !String(selectedPartner.value).startsWith('client:')) return null;
  const id = Number(String(selectedPartner.value).split(':')[1]);
  return Number.isFinite(id) && id > 0 ? id : null;
});

const activeSupplierId = computed(() => {
  if (!selectedPartner.value || !String(selectedPartner.value).startsWith('supplier:')) return null;
  const id = Number(String(selectedPartner.value).split(':')[1]);
  return Number.isFinite(id) && id > 0 ? id : null;
});

function onDrillToLots(sp) {
  if (sp?.article_name) {
    explorerSearch.value = sp.article_name;
  }
  activeSubTab.value = 'stock_par_lot';
}

function refreshActiveExplorer() {
  if (typeof activeExplorerRef.value?.refresh === 'function') {
    activeExplorerRef.value.refresh();
  }
}

watch(
  () => props.initialSubTab,
  (next) => {
    if (next && VALID_TABS.includes(next)) {
      activeSubTab.value = next;
    }
  }
);

watch(
  () => props.initialSearch,
  (next) => {
    if (next !== undefined && next !== null) {
      explorerSearch.value = String(next);
    }
  }
);

watch(
  () => filters.selectedWarehouseIds.value,
  (ids) => {
    if (Array.isArray(ids) && ids.length) {
      selectedChamberIds.value = [...ids];
    }
  },
  { deep: true }
);

onMounted(() => {
  sync.ensureWarehousesLoaded(false);
  if (!clientStore.list?.length && typeof clientStore.fetchClients === 'function') {
    clientStore.fetchClients().catch(() => {});
  }
  if (!supplierStore.list?.length && typeof supplierStore.fetchSuppliers === 'function') {
    supplierStore.fetchSuppliers().catch(() => {});
  }
  sync.registerWorkspaceRefresh('explorers', refreshActiveExplorer);
});

defineExpose({
  refresh: refreshActiveExplorer,
});
</script>
