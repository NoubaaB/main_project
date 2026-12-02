<template>
  <div class="wh-intelligence-workspace">
    <!-- Sub-Navigation Pill Bar -->
    <v-card class="mb-3 rounded-2xl border bg-surface overflow-hidden" elevation="0">
      <v-tabs
        v-model="activeSubTab"
        color="#a21ee5"
        show-arrows
        density="comfortable"
      >
        <v-tab value="floorplan" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-floor-plan</v-icon>
          {{ tLabel('floorplan', '2D Floorplan') }}
        </v-tab>
        <v-tab value="analytics" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-chart-areaspline</v-icon>
          {{ tLabel('analytics', 'Analytics & Intelligence') }}
        </v-tab>
        <v-tab value="traceability" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-timeline-text-outline</v-icon>
          {{ tLabel('traceability', 'Lot Traceability') }}
        </v-tab>
        <v-tab value="recalculation" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-calculator-variant-outline</v-icon>
          {{ tLabel('recalculation', 'Stock Recalculation') }}
        </v-tab>
      </v-tabs>
    </v-card>

    <keep-alive>
      <component
        :is="activeComponent"
        :key="activeSubTab"
        ref="subPanelRef"
        v-bind="activeSubProps"
        @inspect-chamber="onInspectChamber"
        @inspect-tracking="onInspectTracking"
        @print="(payload) => emit('print', payload)"
        @recalculated="onRecalculated"
      />
    </keep-alive>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, defineAsyncComponent } from 'vue';
import { useWarehouseSync } from '../../composables/useWarehouseSync';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';

defineOptions({ name: 'IntelligenceWorkspace' });

const ColdStorageFloorplan = defineAsyncComponent(() => import('./ColdStorageFloorplan.vue'));
const WarehouseAnalyticsPanel = defineAsyncComponent(() => import('./WarehouseAnalyticsPanel.vue'));
const TraceabilityStepper = defineAsyncComponent(() => import('./TraceabilityStepper.vue'));
const WarehouseRecalculation = defineAsyncComponent(() => import('../../WarehouseRecalculation.vue'));

const props = defineProps({
  initialSubTab: {
    type: String,
    default: 'floorplan',
  },
  initialTrackingNumber: {
    type: String,
    default: '',
  },
});

const emit = defineEmits(['view-lot', 'quick-transfer', 'print']);

const sync = useWarehouseSync();
const filters = useWarehouseFilters();
const { tLabel } = useWarehouseFormatters();

const VALID_TABS = ['floorplan', 'analytics', 'traceability', 'recalculation'];
const activeSubTab = ref(VALID_TABS.includes(props.initialSubTab) ? props.initialSubTab : 'floorplan');
const trackingToken = ref(props.initialTrackingNumber || '');
const subPanelRef = ref(null);

const COMPONENT_MAP = {
  floorplan: ColdStorageFloorplan,
  analytics: WarehouseAnalyticsPanel,
  traceability: TraceabilityStepper,
  recalculation: WarehouseRecalculation,
};

const activeComponent = computed(() => COMPONENT_MAP[activeSubTab.value] || ColdStorageFloorplan);

const activeSubProps = computed(() => {
  if (activeSubTab.value === 'traceability') {
    return { initialTrackingNumber: trackingToken.value };
  }
  if (activeSubTab.value === 'recalculation') {
    return { warehouses: sync.allWarehouses.value };
  }
  return {};
});

function onInspectTracking(tracking) {
  trackingToken.value = String(tracking || '').trim();
  activeSubTab.value = 'traceability';
}

function onInspectChamber(chamber) {
  if (chamber?.id) {
    filters.setSelectedWarehouseIds([chamber.id]);
    sync.activeWorkspace.value = 'explorers';
  }
}

function onRecalculated() {
  sync.markAllOtherWorkspacesStale('intelligence');
}

function refreshActivePanel() {
  if (typeof subPanelRef.value?.refresh === 'function') {
    subPanelRef.value.refresh(true);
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
  () => props.initialTrackingNumber,
  (next) => {
    if (next) {
      trackingToken.value = String(next).trim();
      activeSubTab.value = 'traceability';
    }
  }
);

onMounted(() => {
  sync.registerWorkspaceRefresh('intelligence', refreshActivePanel);
});

defineExpose({
  refresh: refreshActivePanel,
});
</script>
