<template>
  <div class="wh-floorplan-root">
    <!-- Top Zone & Thermal Filter Toolbar -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center ga-2 flex-wrap">
          <div class="wh-zone-icon rounded-xl pa-2" style="background: rgba(162, 30, 229, 0.12);">
            <v-icon color="#a21ee5" size="22">mdi-floor-plan</v-icon>
          </div>
          <div>
            <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
              {{ tLabel('cold_storage_floorplan', '2D Cold Storage Facility Blueprint') }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ zoneSummarySubtitle }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-wrap">
          <!-- Zone Toggle (Defaults to Company 13 chambers so floorplan never crowds) -->
          <v-btn-toggle
            v-model="zoneMode"
            mandatory
            divided
            density="compact"
            rounded="pill"
            variant="outlined"
            :color="zoneMode === 'third_party' ? '#00838F' : '#a21ee5'"
          >
            <v-btn value="company" size="small" class="text-none font-weight-bold px-3">
              <v-icon start size="15">mdi-factory</v-icon>
              {{ tLabel('floorplan_zone_company', 'Company Zone') }}
              <v-chip size="x-small" color="#a21ee5" variant="tonal" class="ml-1.5 font-weight-bold">
                {{ companyCount }}
              </v-chip>
            </v-btn>
            <v-btn value="third_party" size="small" class="text-none font-weight-bold px-3">
              <v-icon start size="15">mdi-account-group-outline</v-icon>
              {{ tLabel('floorplan_zone_client', 'Client Zone') }}
              <v-chip size="x-small" color="#00838F" variant="tonal" class="ml-1.5 font-weight-bold">
                {{ clientCount }}
              </v-chip>
            </v-btn>
            <v-btn value="all" size="small" class="text-none font-weight-bold px-3">
              <v-icon start size="15">mdi-view-grid-outline</v-icon>
              {{ tLabel('all', 'All') }}
              <v-chip size="x-small" color="#546E7A" variant="tonal" class="ml-1.5 font-weight-bold">
                {{ allChambers.length }}
              </v-chip>
            </v-btn>
          </v-btn-toggle>
        </div>
      </div>

      <!-- Secondary Filters & Occupancy Legend -->
      <v-row dense align="center" class="mt-2 pt-2 border-t">
        <v-col cols="12" sm="6" md="4">
          <v-text-field
            v-model="searchQuery"
            density="compact"
            variant="outlined"
            rounded
            clearable
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-magnify"
            :label="tLabel('search_chambers_species_lots', 'Search chamber, partner, species...')"
          />
        </v-col>
        <v-col cols="12" sm="6" md="3">
          <v-select
            v-model="occupancyFilter"
            :items="occupancyOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-filter-variant"
            :label="tLabel('status', 'Status')"
          />
        </v-col>
        <v-col cols="12" md="5">
          <div class="d-flex align-center justify-md-end flex-wrap ga-3 text-caption">
            <span class="d-inline-flex align-center ga-1.5">
              <span class="wh-legend-dot" style="background: #a21ee5;" />
              {{ tLabel('company_stock', 'Company') }}
            </span>
            <span class="d-inline-flex align-center ga-1.5">
              <span class="wh-legend-dot" style="background: #00838F;" />
              {{ tLabel('client', 'Client') }}
            </span>
            <span class="d-inline-flex align-center ga-1.5">
              <span class="wh-legend-dot" style="background: #00897B;" />
              {{ tLabel('ultra_cold', 'Ultra-Cold ≤ -25°C') }}
            </span>
            <span class="d-inline-flex align-center ga-1.5">
              <span class="wh-legend-dot" style="background: #1E88E5;" />
              {{ tLabel('standard_cold', 'Standard Cold') }}
            </span>
          </div>
        </v-col>
      </v-row>
    </v-card>

    <!-- Zero-CLS Floorplan Skeleton -->
    <WarehouseWorkspaceSkeleton
      v-if="loading && !loadedOnce"
      variant="floorplan"
      :height="360"
      class="mb-3"
    />

    <!-- Error State -->
    <v-alert
      v-else-if="loadError"
      type="error"
      variant="tonal"
      rounded="xl"
      class="mb-3"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ loadError }}</span>
        <v-btn size="small" color="error" variant="flat" @click="fetchFloorplan(true)">
          <v-icon start size="16">mdi-refresh</v-icon>
          {{ tLabel('refresh', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Empty Filtered Result -->
    <v-card v-else-if="!displayedChambers.length" class="text-center py-10 rounded-2xl border bg-surface" elevation="0">
      <v-icon size="48" color="#546E7A">mdi-snowflake-off</v-icon>
      <div class="text-subtitle-1 font-weight-bold mt-2">
        {{ tLabel('no_stock_data', 'No chamber matches this view') }}
      </div>
      <div class="text-caption text-medium-emphasis mt-1">
        {{ tLabel('try_adjusting_filters', 'Adjust zone, occupancy filter or search query.') }}
      </div>
      <v-btn
        v-if="zoneMode !== 'all' || occupancyFilter !== 'all' || searchQuery"
        size="small"
        variant="tonal"
        color="#a21ee5"
        class="mt-3 text-none font-weight-bold"
        @click="resetLocalFilters"
      >
        {{ tLabel('reset_filters', 'Reset Filters') }}
      </v-btn>
    </v-card>

    <!-- 2D Spatial Architectural Blueprint Grid + Side/Bottom Inspection Card -->
    <v-row v-else dense align="start">
      <v-col cols="12" :lg="selectedChamber ? 8 : 12">
        <v-card class="wh-blueprint-canvas pa-3 pa-md-4 rounded-2xl border" elevation="0">
          <!-- Blueprint North Access Corridor Header -->
          <div class="wh-corridor-banner rounded-lg px-3 py-1.5 mb-3 d-flex align-center justify-space-between flex-wrap ga-2">
            <span class="text-caption font-weight-bold text-uppercase d-flex align-center ga-1.5">
              <v-icon size="15" color="#a21ee5">mdi-arrow-left-right-bold</v-icon>
              {{ zoneCorridorTitle }}
            </span>
            <span class="text-caption text-medium-emphasis tabular-nums">
              {{ displayedChambers.length }} {{ tLabel('chambers', 'Chambers') }}
              • {{ formatWeight(zoneTotals.weight) }}
              • {{ formatInteger(zoneTotals.boxes) }} {{ tLabel('boxes', 'Boxes') }}
            </span>
          </div>

          <!-- Responsive Architectural Chamber Bays -->
          <div class="wh-bay-grid">
            <button
              v-for="ch in displayedChambers"
              :key="ch.id"
              type="button"
              class="wh-bay-card text-left rounded-xl pa-3"
              :class="{
                'wh-bay-selected': selectedChamber && selectedChamber.id === ch.id,
                'wh-bay-empty': Number(ch.total_weight || 0) <= 0,
              }"
              :style="bayCardStyle(ch)"
              @click="selectChamber(ch)"
            >
              <!-- Top Bay Code + Thermal Badge -->
              <div class="d-flex align-center justify-space-between ga-1.5 mb-2">
                <div class="d-flex align-center ga-1.5 min-w-0">
                  <v-icon size="16" :color="chamberAccent(ch)">
                    {{ getOwnershipMeta(ch).icon }}
                  </v-icon>
                  <span class="font-weight-bold text-body-2 text-truncate text-high-emphasis">
                    {{ ch.name }}
                  </span>
                </div>
                <v-chip
                  size="x-small"
                  :color="tempColor(ch.target_temperature)"
                  variant="flat"
                  class="font-weight-bold text-white flex-shrink-0"
                >
                  {{ formatTemp(ch.target_temperature) }}
                </v-chip>
              </div>

              <!-- Partner / Zone Pill -->
              <div class="d-flex align-center justify-space-between ga-1 mb-2">
                <v-chip
                  size="x-small"
                  :color="chamberAccent(ch)"
                  variant="tonal"
                  class="font-weight-bold text-truncate"
                  style="max-width: 100%;"
                >
                  {{ getOwnershipMeta(ch).shortLabel }}
                </v-chip>
                <span v-if="ch.num_chambre" class="text-caption text-medium-emphasis font-mono">
                  #{{ ch.num_chambre }}
                </span>
              </div>

              <!-- Mini 2D Occupancy Bar (SVG for sharp thermal gauge) -->
              <div class="mb-2">
                <div class="d-flex align-center justify-space-between text-caption mb-1" style="font-size: 11px;">
                  <span class="font-weight-bold tabular-nums" style="color: #00897B;">
                    {{ formatWeight(ch.total_weight) }}
                  </span>
                  <span class="text-medium-emphasis tabular-nums">
                    {{ chamberPct(ch) }}%
                  </span>
                </div>
                <v-progress-linear
                  :model-value="chamberPct(ch)"
                  :color="chamberAccent(ch)"
                  height="6"
                  rounded
                />
              </div>

              <!-- Bottom Bay Telemetry -->
              <div class="d-flex align-center justify-space-between flex-wrap ga-1 text-caption pt-1 border-t" style="font-size: 11px;">
                <span class="tabular-nums font-weight-medium" style="color: #6D4C41;">
                  {{ formatInteger(ch.total_boxes) }} {{ tLabel('boxes', 'Boxes') }}
                </span>
                <span class="text-medium-emphasis tabular-nums">
                  {{ ch.species_count || (ch.species?.length || 0) }} {{ tLabel('species', 'Species') }}
                  • {{ ch.lots_count || 0 }} {{ tLabel('lots', 'Lots') }}
                </span>
              </div>
            </button>
          </div>
        </v-card>
      </v-col>

      <!-- Selected Chamber Inspector Side/Bottom Panel -->
      <v-col v-if="selectedChamber" cols="12" lg="4">
        <v-card
          class="rounded-2xl border bg-surface pa-4"
          elevation="0"
          :style="{ borderTop: '3px solid ' + chamberAccent(selectedChamber) + ' !important' }"
        >
          <div class="d-flex align-start justify-space-between ga-2 mb-3">
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-icon :color="chamberAccent(selectedChamber)" size="20">
                  {{ getOwnershipMeta(selectedChamber).icon }}
                </v-icon>
                <span class="text-subtitle-1 font-weight-bold text-high-emphasis">
                  {{ selectedChamber.name }}
                </span>
                <v-chip size="x-small" :color="tempColor(selectedChamber.target_temperature)" variant="flat" class="text-white font-weight-bold">
                  {{ formatTemp(selectedChamber.target_temperature) }}
                </v-chip>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ getOwnershipMeta(selectedChamber).label }}
              </div>
            </div>
            <v-btn icon size="x-small" variant="text" @click="selectedChamberId = null">
              <v-icon size="18">mdi-close</v-icon>
            </v-btn>
          </div>

          <!-- Metric Grid -->
          <v-row dense class="mb-3">
            <v-col cols="6">
              <div class="wh-inspector-stat rounded-xl pa-2.5 border">
                <div class="text-caption text-medium-emphasis">{{ tLabel('weight', 'Weight') }}</div>
                <div class="font-weight-bold text-body-1 tabular-nums" style="color: #00897B;">
                  {{ formatWeight(selectedChamber.total_weight) }}
                </div>
              </div>
            </v-col>
            <v-col cols="6">
              <div class="wh-inspector-stat rounded-xl pa-2.5 border">
                <div class="text-caption text-medium-emphasis">{{ tLabel('boxes', 'Boxes') }}</div>
                <div class="font-weight-bold text-body-1 tabular-nums" style="color: #6D4C41;">
                  {{ formatInteger(selectedChamber.total_boxes) }}
                </div>
              </div>
            </v-col>
            <v-col cols="6">
              <div class="wh-inspector-stat rounded-xl pa-2.5 border">
                <div class="text-caption text-medium-emphasis">{{ tLabel('valuation', 'Valuation') }}</div>
                <div class="font-weight-bold text-body-1 tabular-nums" style="color: #E65100;">
                  {{ formatCurrency(selectedChamber.total_valuation) }}
                </div>
              </div>
            </v-col>
            <v-col cols="6">
              <div class="wh-inspector-stat rounded-xl pa-2.5 border">
                <div class="text-caption text-medium-emphasis">{{ tLabel('avg_days_in_stock', 'Avg Stay') }}</div>
                <div class="font-weight-bold text-body-1 tabular-nums" style="color: #1565C0;">
                  {{ selectedChamber.avg_stay_days || 0 }} {{ tLabel('days_short', 'd') }}
                </div>
              </div>
            </v-col>
          </v-row>

          <!-- Sejour Chip if Client Chamber -->
          <div v-if="selectedChamber.has_sejour" class="mb-3 pa-2.5 rounded-xl border d-flex align-center justify-space-between ga-2">
            <div class="d-flex align-center ga-1.5">
              <v-icon size="16" color="#00838F">mdi-timer-sand</v-icon>
              <span class="text-caption font-weight-bold">{{ tLabel('sejour_amount', 'Séjour') }}</span>
            </div>
            <span class="font-weight-bold text-body-2 tabular-nums" style="color: #00838F;">
              {{ formatCurrency(selectedChamber.sejour_amount) }}
            </span>
          </div>

          <!-- Top Species Breakdown inside Selected Chamber -->
          <div class="text-caption font-weight-bold text-uppercase text-medium-emphasis mb-2">
            {{ tLabel('species_breakdown', 'Species Inside Chamber') }}
          </div>
          <div v-if="(selectedChamber.species || []).length" class="d-flex flex-column ga-2 mb-3">
            <div
              v-for="sp in (selectedChamber.species || []).slice(0, 6)"
              :key="`${sp.stockable_type}_${sp.stockable_id}_${sp.package_type_id || 0}`"
              class="pa-2 rounded-lg border"
            >
              <div class="d-flex align-center justify-space-between ga-2 text-caption mb-1">
                <span class="font-weight-bold text-truncate">{{ sp.name || sp.article_name }}</span>
                <span class="tabular-nums font-weight-bold" style="color: #00897B;">
                  {{ formatWeight(sp.total_weight) }}
                </span>
              </div>
              <v-progress-linear
                :model-value="sp.chamber_percentage || 0"
                :color="chamberAccent(selectedChamber)"
                height="4"
                rounded
              />
            </div>
          </div>
          <div v-else class="text-caption text-medium-emphasis mb-3">
            {{ tLabel('chamber_empty', 'This chamber currently holds no active stock.') }}
          </div>

          <v-btn
            block
            size="small"
            variant="tonal"
            :color="chamberAccent(selectedChamber)"
            class="text-none font-weight-bold"
            @click="emit('inspect-chamber', selectedChamber)"
          >
            <v-icon start size="16">mdi-table-search</v-icon>
            {{ tLabel('explore_chamber_lots', 'Inspect Lots in Explorer') }}
          </v-btn>
        </v-card>
      </v-col>
    </v-row>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import { useWarehouseSync } from '../../composables/useWarehouseSync';
import { gqlGetHierarchicalStock, isCancelError } from '@/services/warehouseGraphql';

defineOptions({ name: 'ColdStorageFloorplan' });

const props = defineProps({
  chambers: {
    type: Array,
    default: null,
  },
});

const emit = defineEmits(['select-chamber', 'inspect-chamber']);

const filters = useWarehouseFilters();
const sync = useWarehouseSync();
const {
  tLabel,
  formatWeight,
  formatInteger,
  formatCurrency,
  isCompanyChamber,
  getOwnershipMeta,
} = useWarehouseFormatters();

const loading = ref(false);
const loadedOnce = ref(false);
const loadError = ref('');
const fetchedChambers = ref([]);

const zoneMode = ref('company'); // Defaults to Company Zone (13 chambers) for clutter-free readability
const occupancyFilter = ref('all');
const searchQuery = ref('');
const selectedChamberId = ref(null);

const allChambers = computed(() => {
  if (Array.isArray(props.chambers) && props.chambers.length > 0) {
    return props.chambers;
  }
  return fetchedChambers.value;
});

const companyCount = computed(() => allChambers.value.filter((c) => isCompanyChamber(c)).length);
const clientCount = computed(() => allChambers.value.filter((c) => !isCompanyChamber(c)).length);

const occupancyOptions = computed(() => [
  { value: 'all', title: tLabel('all', 'All Chambers') },
  { value: 'occupied', title: tLabel('occupied_only', 'Occupied Only') },
  { value: 'empty', title: tLabel('empty_chambers', 'Empty Only') },
]);

const zoneSummarySubtitle = computed(() => {
  if (zoneMode.value === 'company') {
    return tLabel('company_chambers_zone_hint', 'Company operational chambers displayed by default for spatial clarity');
  }
  if (zoneMode.value === 'third_party') {
    return tLabel('client_chambers_zone_hint', 'Client-dedicated Sous-Traitance cold storage chambers');
  }
  return tLabel('all_chambers_zone_hint', 'Full cold-storage facility across company and client zones');
});

const zoneCorridorTitle = computed(() => {
  if (zoneMode.value === 'company') return tLabel('floorplan_zone_company', 'Company Processing & Cold Zone');
  if (zoneMode.value === 'third_party') return tLabel('floorplan_zone_client', 'Client Custody Zone (Sous-Traitance)');
  return tLabel('cold_storage_corridor', 'Main Cold Storage Bays');
});

const displayedChambers = computed(() => {
  let list = allChambers.value;
  if (zoneMode.value === 'company') {
    list = list.filter((c) => isCompanyChamber(c));
  } else if (zoneMode.value === 'third_party') {
    list = list.filter((c) => !isCompanyChamber(c));
  }

  if (occupancyFilter.value === 'occupied') {
    list = list.filter((c) => Number(c.total_weight || 0) > 0);
  } else if (occupancyFilter.value === 'empty') {
    list = list.filter((c) => Number(c.total_weight || 0) <= 0);
  }

  const q = String(searchQuery.value || '').trim().toLowerCase();
  if (q) {
    list = list.filter((c) => {
      const owner = getOwnershipMeta(c);
      const speciesMatch = (c.species || []).some((s) =>
        String(s.name || s.article_name || '').toLowerCase().includes(q)
      );
      return (
        String(c.name || '').toLowerCase().includes(q) ||
        String(c.num_chambre || '').toLowerCase().includes(q) ||
        String(owner.label || '').toLowerCase().includes(q) ||
        speciesMatch
      );
    });
  }
  return list;
});

const maxDisplayedWeight = computed(() =>
  Math.max(1, ...displayedChambers.value.map((c) => Number(c.total_weight || 0)))
);

const zoneTotals = computed(() =>
  displayedChambers.value.reduce(
    (acc, ch) => {
      acc.weight += Number(ch.total_weight || 0);
      acc.boxes += Number(ch.total_boxes || 0);
      return acc;
    },
    { weight: 0, boxes: 0 }
  )
);

const selectedChamber = computed(() => {
  if (!selectedChamberId.value) return null;
  return displayedChambers.value.find((c) => Number(c.id) === Number(selectedChamberId.value)) || null;
});

function chamberAccent(ch) {
  return getOwnershipMeta(ch).color || '#a21ee5';
}

function tempColor(temp) {
  const num = Number(temp ?? -22);
  return num <= -25 ? '#00897B' : '#1E88E5';
}

function formatTemp(temp) {
  const num = temp !== null && temp !== undefined && temp !== '' ? temp : -22;
  return `${num}°C`;
}

function chamberPct(ch) {
  const w = Number(ch.total_weight || 0);
  if (w <= 0) return 0;
  return Math.min(100, Math.max(4, Math.round((w / maxDisplayedWeight.value) * 100)));
}

function bayCardStyle(ch) {
  const accent = chamberAccent(ch);
  const selected = selectedChamber.value && selectedChamber.value.id === ch.id;
  return {
    borderLeft: `4px solid ${accent}`,
    boxShadow: selected ? `0 0 0 2px ${accent}55` : undefined,
  };
}

function selectChamber(ch) {
  selectedChamberId.value = Number(selectedChamberId.value) === Number(ch.id) ? null : ch.id;
  emit('select-chamber', ch);
}

function resetLocalFilters() {
  zoneMode.value = 'company';
  occupancyFilter.value = 'all';
  searchQuery.value = '';
}

async function fetchFloorplan(force = false) {
  if (Array.isArray(props.chambers) && props.chambers.length > 0 && !force) {
    loadedOnce.value = true;
    return;
  }
  const signal = filters.getAbortSignal('intelligence_floorplan');
  loading.value = true;
  loadError.value = '';
  try {
    const res = await gqlGetHierarchicalStock({
      date: filters.activeValuationDate.value,
      valuation_mode: filters.valuationMode.value,
      stock_regime: 'all',
      stock_type: filters.stockTypeCategory.value,
      include_lots: false,
      signal,
    });
    fetchedChambers.value = res?.chambers || [];
    loadedOnce.value = true;
  } catch (err) {
    if (isCancelError(err)) return;
    loadError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to load floorplan');
  } finally {
    loading.value = false;
  }
}

watch(
  () => [filters.activeValuationDate.value, filters.valuationMode.value, filters.stockTypeCategory.value],
  () => {
    fetchFloorplan(true);
  }
);

onMounted(() => {
  sync.ensureWarehousesLoaded(false);
  fetchFloorplan(false);
});

defineExpose({
  refresh: () => fetchFloorplan(true),
});
</script>

<style scoped>
.wh-blueprint-canvas {
  background: rgba(var(--v-theme-on-surface), 0.02);
  background-image:
    linear-gradient(rgba(162, 30, 229, 0.04) 1px, transparent 1px),
    linear-gradient(90deg, rgba(162, 30, 229, 0.04) 1px, transparent 1px);
  background-size: 24px 24px;
}

.wh-corridor-banner {
  background: rgb(var(--v-theme-surface));
  border: 1px dashed rgba(162, 30, 229, 0.35);
}

.wh-bay-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(175px, 1fr));
  gap: 12px;
}

.wh-bay-card {
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  cursor: pointer;
  transition: transform 0.16s ease, box-shadow 0.16s ease;
  min-width: 0;
  width: 100%;
}

.wh-bay-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(162, 30, 229, 0.12);
}

.wh-bay-empty {
  opacity: 0.72;
}

.wh-inspector-stat {
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.wh-legend-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}

@media (max-width: 600px) {
  .wh-bay-grid {
    grid-template-columns: repeat(auto-fill, minmax(145px, 1fr));
    gap: 8px;
  }
}
</style>
