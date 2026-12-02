<template>
  <div class="wh-species-catalog-panel">
    <!-- Top Summary & Export Toolbar -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center flex-wrap ga-2">
          <v-chip size="small" color="#a21ee5" variant="tonal" class="font-weight-bold tabular-nums">
            {{ formatInteger(filteredSpecies.length) }} {{ tLabel('species', 'Species') }}
          </v-chip>
          <v-chip size="small" color="#00897B" variant="tonal" class="font-weight-bold tabular-nums">
            {{ formatWeight(totals.weight) }}
          </v-chip>
          <v-chip size="small" color="#6D4C41" variant="tonal" class="font-weight-bold tabular-nums">
            {{ formatInteger(totals.boxes) }} {{ tLabel('boxes', 'Boxes') }}
          </v-chip>
          <v-chip size="small" color="#E65100" variant="tonal" class="font-weight-bold tabular-nums">
            {{ formatCurrency(totals.valuation) }}
          </v-chip>
          <v-btn
            v-if="hasColFilters"
            size="small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="clearColFilters"
          >
            <v-icon start size="15">mdi-filter-off</v-icon>
            {{ tLabel('clear_all', 'Clear Filters') }}
          </v-btn>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="#00897B"
            rounded="pill"
            :disabled="!filteredSpecies.length"
            class="text-none font-weight-bold"
            @click="exportExcel"
          >
            <v-icon start size="16">mdi-microsoft-excel</v-icon>
            Excel
          </v-btn>
          <v-btn
            size="small"
            variant="tonal"
            color="#1565C0"
            rounded="pill"
            :disabled="!filteredSpecies.length"
            class="text-none font-weight-bold"
            @click="exportCsv"
          >
            <v-icon start size="16">mdi-file-delimited-outline</v-icon>
            CSV
          </v-btn>
        </div>
      </div>
    </v-card>

    <!-- Error Alert -->
    <v-alert v-if="loadError" type="error" variant="tonal" rounded="xl" class="mb-3">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ loadError }}</span>
        <v-btn size="small" color="error" variant="flat" @click="fetchSpecies">
          {{ tLabel('refresh', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Species Catalog Table -->
    <v-card class="rounded-2xl border bg-surface overflow-hidden" elevation="0">
      <div class="wh-species-table-scroll">
        <v-table density="compact" fixed-header class="wh-species-table">
          <thead>
            <tr>
              <th class="text-left text-caption font-weight-bold text-uppercase cursor-pointer" @click="toggleSort('article_name')">
                {{ tLabel('species', 'Species / Article') }}
                <v-icon size="14">{{ sortIcon('article_name') }}</v-icon>
              </th>
              <th class="text-left text-caption font-weight-bold text-uppercase">
                <div class="d-flex align-center ga-1">
                  <span>{{ tLabel('fish_family', 'Family') }}</span>
                  <TableColumnFilter
                    v-model="colFilters.family"
                    :options="speciesFilterOptionsMap.family || []"
                    :title="tLabel('fish_family', 'Family')"
                    color="#a21ee5"
                  />
                </div>
              </th>
              <th class="text-left text-caption font-weight-bold text-uppercase">
                <div class="d-flex align-center ga-1">
                  <span>{{ tLabel('process', 'Process') }}</span>
                  <TableColumnFilter
                    v-model="colFilters.process"
                    :options="speciesFilterOptionsMap.process || []"
                    :title="tLabel('process', 'Process')"
                    color="#a21ee5"
                  />
                </div>
              </th>
              <th class="text-right text-caption font-weight-bold text-uppercase cursor-pointer" @click="toggleSort('total_weight')">
                {{ tLabel('weight', 'Weight (Kg)') }}
                <v-icon size="14">{{ sortIcon('total_weight') }}</v-icon>
              </th>
              <th class="text-right text-caption font-weight-bold text-uppercase cursor-pointer" @click="toggleSort('total_boxes')">
                {{ tLabel('boxes', 'Boxes') }}
                <v-icon size="14">{{ sortIcon('total_boxes') }}</v-icon>
              </th>
              <th class="text-right text-caption font-weight-bold text-uppercase cursor-pointer" @click="toggleSort('configured_wap')">
                {{ tLabel('wap', 'WAP') }}
                <v-icon size="14">{{ sortIcon('configured_wap') }}</v-icon>
              </th>
              <th class="text-right text-caption font-weight-bold text-uppercase cursor-pointer" @click="toggleSort('total_valuation')">
                {{ tLabel('valuation', 'Valuation') }}
                <v-icon size="14">{{ sortIcon('total_valuation') }}</v-icon>
              </th>
              <th class="text-right text-caption font-weight-bold text-uppercase cursor-pointer" @click="toggleSort('lots_count')">
                {{ tLabel('lots', 'Lots') }}
                <v-icon size="14">{{ sortIcon('lots_count') }}</v-icon>
              </th>
              <th class="text-center text-caption font-weight-bold text-uppercase">
                {{ tLabel('actions', 'Actions') }}
              </th>
            </tr>
          </thead>

          <tbody v-if="loading && !speciesRows.length">
            <WarehouseWorkspaceSkeleton variant="table" :count="6" :columns="9" />
          </tbody>

          <tbody v-else-if="!paginatedSpecies.length">
            <tr>
              <td colspan="9" class="text-center py-10 text-medium-emphasis">
                <v-icon size="38" color="#546E7A" class="mb-2">mdi-fish-off</v-icon>
                <div class="text-body-2 font-weight-bold">
                  {{ tLabel('no_stock_data', 'No species in stock for current filters.') }}
                </div>
              </td>
            </tr>
          </tbody>

          <tbody v-else>
            <tr v-for="sp in paginatedSpecies" :key="`${sp.stockable_type}_${sp.stockable_id}`" class="wh-species-row">
              <td>
                <div class="font-weight-bold text-caption">{{ sp.article_name }}</div>
                <div class="text-caption text-medium-emphasis" style="font-size: 11px;">
                  {{ articleTypeLabel(sp.stockable_type) }}
                </div>
              </td>
              <td class="text-caption">{{ sp.family_name || '-' }}</td>
              <td class="text-caption">{{ sp.process_name || '-' }}</td>
              <td class="text-right text-caption font-weight-bold tabular-nums" style="color: #00897B;">
                {{ formatWeight(sp.total_weight) }}
              </td>
              <td class="text-right text-caption font-weight-bold tabular-nums" style="color: #6D4C41;">
                {{ formatInteger(sp.total_boxes) }}
              </td>
              <td class="text-right text-caption tabular-nums">
                <v-chip
                  v-if="sp.wap_source"
                  size="x-small"
                  :color="getWapBadgeMeta(sp).color"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ formatNumber(sp.configured_wap ?? sp.wap) }} {{ currency }}
                </v-chip>
                <span v-else>{{ formatNumber(sp.wap) }} {{ currency }}</span>
              </td>
              <td class="text-right text-caption font-weight-bold tabular-nums" style="color: #E65100;">
                {{ formatCurrency(sp.total_valuation) }}
              </td>
              <td class="text-right text-caption tabular-nums">
                <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold">
                  {{ sp.lots_count || 0 }}
                </v-chip>
              </td>
              <td class="text-center">
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#a21ee5"
                  rounded="pill"
                  class="text-none font-weight-bold"
                  @click="emit('drill-to-lots', sp)"
                >
                  <v-icon start size="13">mdi-barcode-scan</v-icon>
                  {{ tLabel('view_lots', 'View Lots') }}
                </v-btn>
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>

      <!-- Pagination -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 px-4 py-3 border-t">
        <span class="text-caption text-medium-emphasis tabular-nums">
          {{ filteredSpecies.length }} {{ tLabel('species', 'Species') }}
        </span>
        <v-pagination
          v-model="page"
          :length="totalPages"
          :total-visible="5"
          density="compact"
          active-color="#a21ee5"
        />
      </div>
    </v-card>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
import moment from 'moment';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import { gqlGetSpeciesOverview, isCancelError } from '@/services/warehouseGraphql';

defineOptions({ name: 'SpeciesCatalogTable' });

const props = defineProps({
  stockRegime: { type: String, default: 'all' },
  stockType: { type: String, default: 'all' },
  search: { type: String, default: '' },
  chamberIds: { type: Array, default: () => [] },
  clientId: { type: Number, default: null },
  supplierId: { type: Number, default: null },
});

const emit = defineEmits(['drill-to-lots']);

const filters = useWarehouseFilters();
const {
  tLabel,
  currency,
  formatNumber,
  formatInteger,
  formatWeight,
  formatCurrency,
  getWapBadgeMeta,
  articleTypeLabel,
  exportRowsToCsv,
  exportRowsToXlsx,
} = useWarehouseFormatters();

const loading = ref(false);
const loadError = ref('');
const speciesRows = ref([]);
const page = ref(1);
const perPage = 25;
const sortKey = ref('total_weight');
const sortDir = ref('desc');
const colFilters = reactive({ family: [], process: [] });

const hasColFilters = computed(() => colFilters.family.length > 0 || colFilters.process.length > 0);

// Memoized column-filter options computed Map (never scan arrays inside <thead>)
const speciesFilterOptionsMap = computed(() => {
  const fams = new Map();
  const procs = new Map();
  speciesRows.value.forEach((s) => {
    const f = s.family_name || '-';
    const p = s.process_name || '-';
    fams.set(f, { value: f, title: f });
    procs.set(p, { value: p, title: p });
  });
  return {
    family: Array.from(fams.values()),
    process: Array.from(procs.values()),
  };
});

const filteredSpecies = computed(() => {
  const fSet = new Set(colFilters.family);
  const pSet = new Set(colFilters.process);
  const list = speciesRows.value.filter((s) => {
    if (fSet.size && !fSet.has(s.family_name || '-')) return false;
    if (pSet.size && !pSet.has(s.process_name || '-')) return false;
    return true;
  });

  const dir = sortDir.value === 'asc' ? 1 : -1;
  return [...list].sort((a, b) => {
    const av = a[sortKey.value];
    const bv = b[sortKey.value];
    if (typeof av === 'string' || typeof bv === 'string') {
      return String(av || '').localeCompare(String(bv || '')) * dir;
    }
    return (Number(av || 0) - Number(bv || 0)) * dir;
  });
});

const totalPages = computed(() => Math.max(1, Math.ceil(filteredSpecies.value.length / perPage)));

const paginatedSpecies = computed(() => {
  const start = (page.value - 1) * perPage;
  return filteredSpecies.value.slice(start, start + perPage);
});

const totals = computed(() =>
  filteredSpecies.value.reduce(
    (acc, sp) => {
      acc.weight += Number(sp.total_weight || 0);
      acc.boxes += Number(sp.total_boxes || 0);
      acc.valuation += Number(sp.total_valuation || 0);
      return acc;
    },
    { weight: 0, boxes: 0, valuation: 0 }
  )
);

function toggleSort(key) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'desc' ? 'asc' : 'desc';
  } else {
    sortKey.value = key;
    sortDir.value = key === 'article_name' ? 'asc' : 'desc';
  }
}

function sortIcon(key) {
  if (sortKey.value !== key) return 'mdi-unfold-more-horizontal';
  return sortDir.value === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down';
}

function clearColFilters() {
  colFilters.family = [];
  colFilters.process = [];
}

async function fetchSpecies() {
  const signal = filters.getAbortSignal('species_catalog');
  loading.value = true;
  loadError.value = '';
  try {
    const res = await gqlGetSpeciesOverview({
      warehouse_ids: props.chamberIds?.length ? props.chamberIds : null,
      stock_regime: props.stockRegime || 'all',
      stock_type: props.stockType || 'all',
      client_id: props.clientId || null,
      supplier_id: props.supplierId || null,
      date: filters.activeValuationDate.value,
      valuation_mode: filters.valuationMode.value,
      search: props.search || null,
      signal,
    });
    speciesRows.value = Array.isArray(res) ? res : [];
    page.value = 1;
  } catch (err) {
    if (isCancelError(err)) return;
    loadError.value = err?.response?.data?.message || err?.message || tLabel('error_loading_data', 'Unable to load species catalog');
  } finally {
    loading.value = false;
  }
}

const debouncedFetch = filters.createDebouncedFn('species_catalog_search', fetchSpecies, 300);

function buildExportData() {
  return filteredSpecies.value.map((s) => ({
    [tLabel('species', 'Species')]: s.article_name,
    [tLabel('fish_family', 'Family')]: s.family_name || '-',
    [tLabel('process', 'Process')]: s.process_name || '-',
    [tLabel('weight', 'Weight (Kg)')]: Number(s.total_weight || 0),
    [tLabel('boxes', 'Boxes')]: Number(s.total_boxes || 0),
    [tLabel('wap', 'WAP')]: Number(s.configured_wap ?? s.wap ?? 0),
    [`${tLabel('valuation', 'Valuation')} (${currency.value})`]: Number(s.total_valuation || 0),
    [tLabel('lots', 'Lots')]: Number(s.lots_count || 0),
  }));
}

async function exportExcel() {
  await exportRowsToXlsx({
    data: buildExportData(),
    sheetName: 'Species_Catalog',
    filename: `Species_Catalog_${moment().format('YYYY-MM-DD')}.xlsx`,
  });
}

function exportCsv() {
  const rowsObj = buildExportData();
  if (!rowsObj.length) return;
  const headers = Object.keys(rowsObj[0]);
  const rows = rowsObj.map((r) => headers.map((h) => r[h]));
  exportRowsToCsv({
    headers,
    rows,
    filename: `Species_Catalog_${moment().format('YYYY-MM-DD')}.csv`,
  });
}

watch(
  () => [filters.activeValuationDate.value, filters.valuationMode.value, props.stockRegime, props.stockType, props.chamberIds, props.clientId, props.supplierId],
  () => {
    fetchSpecies();
  },
  { deep: true }
);

watch(
  () => props.search,
  () => {
    debouncedFetch();
  }
);

onMounted(() => {
  fetchSpecies();
});

defineExpose({
  refresh: fetchSpecies,
});
</script>

<style scoped>
.wh-species-table-scroll {
  overflow-x: auto;
  width: 100%;
  -webkit-overflow-scrolling: touch;
}
.wh-species-table {
  min-width: 820px;
}
.wh-species-row:hover {
  background: rgba(162, 30, 229, 0.04) !important;
}
</style>
