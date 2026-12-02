<template>
  <div class="wh-movements-journal-panel">
    <!-- Top Journal Controls & Server Totals -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <!-- Direction / Movement Type -->
        <v-col cols="12" sm="6" md="3">
          <v-select
            v-model="movementType"
            :items="movementTypeOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-swap-vertical"
            :label="tLabel('movement_direction', 'Movement Type')"
            @update:modelValue="onFilterChange"
          />
        </v-col>

        <!-- VCalendar Range Picker -->
        <v-col cols="12" sm="6" md="3">
          <v-menu v-model="dateMenuOpen" :close-on-content-click="false" location="bottom">
            <template #activator="{ props: menuProps }">
              <v-btn
                v-bind="menuProps"
                block
                size="small"
                variant="outlined"
                rounded="pill"
                :color="(dateFrom || dateTo) ? '#a21ee5' : undefined"
                class="text-none font-weight-bold"
                style="height: 40px;"
              >
                <v-icon start size="16">mdi-calendar-range</v-icon>
                {{ dateRangeLabel }}
              </v-btn>
            </template>
            <v-card class="pa-3 rounded-xl" elevation="8">
              <DatePicker
                v-model="dateRangeModel"
                is-range
                color="purple"
                :is-dark="isDark"
                :max-date="new Date()"
                @update:modelValue="onDateRangeSelected"
              />
              <div class="d-flex justify-end mt-2">
                <v-btn size="x-small" variant="text" color="warning" @click="clearDateRange">
                  {{ tLabel('clear', 'Clear') }}
                </v-btn>
              </div>
            </v-card>
          </v-menu>
        </v-col>

        <!-- Server-Computed Totals Strip -->
        <v-col cols="12" md="6">
          <div class="d-flex align-center justify-md-end flex-wrap ga-2">
            <v-skeleton-loader v-if="loading && !movements.length" type="chip" width="240" height="26" />
            <template v-else>
              <v-chip size="small" color="#a21ee5" variant="tonal" class="font-weight-bold tabular-nums">
                {{ formatInteger(totals.total_count) }} {{ tLabel('movements', 'Movements') }}
              </v-chip>
              <v-chip size="small" color="#00897B" variant="tonal" class="font-weight-bold tabular-nums">
                +{{ formatWeight(totals.total_in_weight) }} ({{ formatInteger(totals.total_in_boxes) }})
              </v-chip>
              <v-chip size="small" color="#E65100" variant="tonal" class="font-weight-bold tabular-nums">
                -{{ formatWeight(totals.total_out_weight) }} ({{ formatInteger(totals.total_out_boxes) }})
              </v-chip>
              <v-chip size="small" color="#1565C0" variant="tonal" class="font-weight-bold tabular-nums">
                {{ tLabel('net_balance', 'Net') }}: {{ formatWeight(totals.net_weight) }}
              </v-chip>
            </template>
          </div>
        </v-col>
      </v-row>

      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mt-3 pt-2.5 border-t">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            v-if="hasActiveColFilters"
            size="small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="clearColFilters"
          >
            <v-icon start size="15">mdi-filter-off</v-icon>
            {{ tLabel('clear_all', 'Clear Page Filters') }}
          </v-btn>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="#00897B"
            rounded="pill"
            :disabled="!visibleMovements.length"
            class="text-none font-weight-bold"
            @click="exportCsv"
          >
            <v-icon start size="16">mdi-file-delimited-outline</v-icon>
            {{ tLabel('export_csv', 'CSV') }}
          </v-btn>
        </div>
      </div>
    </v-card>

    <!-- Error Alert -->
    <v-alert v-if="loadError" type="error" variant="tonal" rounded="xl" class="mb-3">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ loadError }}</span>
        <v-btn size="small" color="error" variant="flat" @click="fetchJournal">
          {{ tLabel('refresh', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Server-Paginated Journal Table -->
    <v-card class="rounded-2xl border bg-surface overflow-hidden" elevation="0">
      <div class="wh-journal-table-scroll">
        <v-table density="compact" fixed-header class="wh-journal-table">
          <thead>
            <tr>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('date', 'Date') }}</th>
              <th class="text-left text-caption font-weight-bold text-uppercase">
                <div class="d-flex align-center ga-1">
                  <span>{{ tLabel('direction', 'Direction') }}</span>
                  <TableColumnFilter
                    v-model="colFilters.direction"
                    :options="journalFilterOptionsMap.direction || []"
                    :title="tLabel('direction', 'Direction')"
                    color="#a21ee5"
                  />
                </div>
              </th>
              <th class="text-left text-caption font-weight-bold text-uppercase">
                <div class="d-flex align-center ga-1">
                  <span>{{ tLabel('source_voucher', 'Document') }}</span>
                  <TableColumnFilter
                    v-model="colFilters.source"
                    :options="journalFilterOptionsMap.source || []"
                    :title="tLabel('source_voucher', 'Document')"
                    color="#a21ee5"
                  />
                </div>
              </th>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('reception_tracking_number', 'Tracking No.') }}</th>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('article', 'Article') }}</th>
              <th class="text-left text-caption font-weight-bold text-uppercase">
                <div class="d-flex align-center ga-1">
                  <span>{{ tLabel('warehouse', 'Chamber') }}</span>
                  <TableColumnFilter
                    v-model="colFilters.chamber"
                    :options="journalFilterOptionsMap.chamber || []"
                    :title="tLabel('warehouse', 'Chamber')"
                    color="#a21ee5"
                  />
                </div>
              </th>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('partner', 'Partner') }}</th>
              <th class="text-right text-caption font-weight-bold text-uppercase">{{ tLabel('weight', 'Weight (Kg)') }}</th>
              <th class="text-right text-caption font-weight-bold text-uppercase">{{ tLabel('boxes', 'Boxes') }}</th>
              <th class="text-right text-caption font-weight-bold text-uppercase">{{ tLabel('valuation', 'Amount') }}</th>
            </tr>
          </thead>

          <tbody v-if="loading">
            <WarehouseWorkspaceSkeleton variant="table" :count="8" :columns="10" />
          </tbody>

          <tbody v-else-if="!visibleMovements.length">
            <tr>
              <td colspan="10" class="text-center py-10 text-medium-emphasis">
                <v-icon size="38" color="#546E7A" class="mb-2">mdi-clipboard-text-clock-outline</v-icon>
                <div class="text-body-2 font-weight-bold">
                  {{ tLabel('no_movements_found', 'No movements found for these criteria.') }}
                </div>
              </td>
            </tr>
          </tbody>

          <tbody v-else>
            <tr v-for="mv in visibleMovements" :key="`${mv.source_type}_${mv.id}_${mv.date}`" class="wh-journal-row">
              <td class="text-caption tabular-nums">{{ formatDate(mv.date) }}</td>

              <td>
                <v-chip
                  size="x-small"
                  :color="mv.direction === 'IN' ? '#00897B' : '#E65100'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">{{ mv.direction === 'IN' ? 'mdi-arrow-down-left' : 'mdi-arrow-up-right' }}</v-icon>
                  {{ directionLabel(mv.direction) }}
                </v-chip>
              </td>

              <td>
                <v-chip
                  size="x-small"
                  :color="srcColor(mv.source_type)"
                  variant="outlined"
                  class="font-weight-bold cursor-pointer"
                  @click="openSourceDocument(mv)"
                >
                  {{ mv.clean_source || srcLabel(mv.source_type) }}
                  <span v-if="mv.reference_number || mv.source_id" class="ml-1">#{{ mv.reference_number || mv.source_id }}</span>
                </v-chip>
              </td>

              <td>
                <v-chip
                  v-if="mv.reception_tracking_number || mv.lot_number || mv.clean_lot_number"
                  size="x-small"
                  color="#a21ee5"
                  variant="tonal"
                  class="font-weight-bold cursor-pointer"
                  @click="emit('open-traceability-tab', mv.reception_tracking_number || mv.lot_number || mv.clean_lot_number)"
                >
                  {{ mv.reception_tracking_number || mv.lot_number || mv.clean_lot_number }}
                </v-chip>
                <span v-else class="text-caption text-medium-emphasis">-</span>
              </td>

              <td>
                <div class="text-caption font-weight-bold text-truncate" style="max-width: 190px;">
                  {{ mv.article_name || '-' }}
                </div>
                <div v-if="mv.clean_stockable_type" class="text-caption text-medium-emphasis" style="font-size: 11px;">
                  {{ articleTypeLabel(mv.clean_stockable_type) }}
                </div>
              </td>

              <td>
                <v-chip size="x-small" color="#1565C0" variant="tonal" class="font-weight-bold">
                  {{ mv.warehouse_name || '-' }}
                </v-chip>
              </td>

              <td class="text-caption text-truncate" style="max-width: 170px;">
                {{ formatPartnerLabel(mv.partner_name) }}
              </td>

              <td
                class="text-right text-caption font-weight-bold tabular-nums"
                :style="{ color: mv.direction === 'IN' ? '#00897B' : '#E65100' }"
              >
                {{ mv.direction === 'IN' ? '+' : '-' }}{{ formatWeight(mv.weight) }}
              </td>

              <td class="text-right text-caption font-weight-bold tabular-nums" style="color: #6D4C41;">
                {{ formatInteger(mv.boxes) }}
              </td>

              <td class="text-right text-caption tabular-nums">
                {{ formatCurrency(mv.total_price) }}
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>

      <!-- True Server-Side Pagination -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 px-4 py-3 border-t">
        <div class="d-flex align-center ga-2">
          <span class="text-caption text-medium-emphasis">{{ tLabel('per_page', 'Per page') }}:</span>
          <v-select
            v-model="perPage"
            :items="[25, 50, 100]"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            style="width: 92px;"
            @update:modelValue="onFilterChange"
          />
          <span class="text-caption text-medium-emphasis tabular-nums">
            {{ pagination.total }} {{ tLabel('records', 'Records') }}
          </span>
        </div>

        <v-pagination
          v-model="currentPage"
          :length="pagination.last_page || 1"
          :total-visible="5"
          density="compact"
          active-color="#a21ee5"
          @update:modelValue="fetchJournal"
        />
      </div>
    </v-card>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import moment from 'moment';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import { gqlGetStockMovementsJournal, isCancelError } from '@/services/warehouseGraphql';

defineOptions({ name: 'MovementsJournalPanel' });

const props = defineProps({
  stockRegime: { type: String, default: 'all' },
  stockType: { type: String, default: 'all' },
  search: { type: String, default: '' },
  chamberIds: { type: Array, default: () => [] },
  clientId: { type: Number, default: null },
  supplierId: { type: Number, default: null },
});

const emit = defineEmits(['open-traceability-tab']);

const router = useRouter();
const filters = useWarehouseFilters();
const {
  tLabel,
  isDark,
  currency,
  formatInteger,
  formatWeight,
  formatCurrency,
  formatDate,
  srcColor,
  srcLabel,
  articleTypeLabel,
  directionLabel,
  formatPartnerLabel,
  exportRowsToCsv,
} = useWarehouseFormatters();

const loading = ref(false);
const loadError = ref('');
const movements = ref([]);
const totals = ref({
  total_count: 0,
  total_in_weight: 0,
  total_out_weight: 0,
  net_weight: 0,
  total_in_boxes: 0,
  total_out_boxes: 0,
});
const pagination = ref({ current_page: 1, per_page: 50, total: 0, last_page: 1 });
const currentPage = ref(1);
const perPage = ref(50);

const movementType = ref('all');
const dateFrom = ref('');
const dateTo = ref('');
const dateMenuOpen = ref(false);
const dateRangeModel = ref(null);
const colFilters = reactive({ direction: [], source: [], chamber: [] });

const movementTypeOptions = computed(() => [
  { value: 'all', title: tLabel('all_movements', 'All Movements') },
  { value: 'in', title: tLabel('inflows_only', 'Inflows Only') },
  { value: 'out', title: tLabel('outflows_only', 'Outflows Only') },
]);

const dateRangeLabel = computed(() => {
  if (dateFrom.value && dateTo.value) return `${dateFrom.value} → ${dateTo.value}`;
  return tLabel('date_range', 'Period');
});

const hasActiveColFilters = computed(
  () => colFilters.direction.length > 0 || colFilters.source.length > 0 || colFilters.chamber.length > 0
);

// Memoized column-filter options computed Map (zero <thead> template array scanning)
const journalFilterOptionsMap = computed(() => {
  const dirMap = new Map();
  const srcMap = new Map();
  const chMap = new Map();

  movements.value.forEach((mv) => {
    if (mv.direction) {
      dirMap.set(mv.direction, { value: mv.direction, title: directionLabel(mv.direction) });
    }
    const sKey = mv.clean_source || mv.source_type || '-';
    srcMap.set(sKey, { value: sKey, title: sKey });
    const cKey = mv.warehouse_name || '-';
    chMap.set(cKey, { value: cKey, title: cKey });
  });

  return {
    direction: Array.from(dirMap.values()),
    source: Array.from(srcMap.values()),
    chamber: Array.from(chMap.values()),
  };
});

const visibleMovements = computed(() => {
  const dSet = new Set(colFilters.direction);
  const sSet = new Set(colFilters.source);
  const cSet = new Set(colFilters.chamber);

  return movements.value.filter((mv) => {
    if (dSet.size && !dSet.has(mv.direction)) return false;
    const sKey = mv.clean_source || mv.source_type || '-';
    if (sSet.size && !sSet.has(sKey)) return false;
    const cKey = mv.warehouse_name || '-';
    if (cSet.size && !cSet.has(cKey)) return false;
    return true;
  });
});

function clearColFilters() {
  colFilters.direction = [];
  colFilters.source = [];
  colFilters.chamber = [];
}

function onFilterChange() {
  currentPage.value = 1;
  fetchJournal();
}

function onDateRangeSelected(range) {
  if (!range?.start || !range?.end) return;
  dateFrom.value = moment(range.start).format('YYYY-MM-DD');
  dateTo.value = moment(range.end).format('YYYY-MM-DD');
  dateMenuOpen.value = false;
  onFilterChange();
}

function clearDateRange() {
  dateFrom.value = '';
  dateTo.value = '';
  dateRangeModel.value = null;
  dateMenuOpen.value = false;
  onFilterChange();
}

function openSourceDocument(mv) {
  const id = mv?.source_id;
  const st = String(mv?.source_type || '');
  if (!id) return;
  if (st.includes('Charge')) router.push(`/charges/view/${id}`);
  else if (st.includes('Production')) router.push(`/productions/view/${id}`);
  else if (st.includes('WarehouseTransfer') || st.includes('Transfer')) router.push(`/warehouse-transfers/view/${id}`);
  else if (st.includes('Shipping')) router.push(`/shippings/view/${id}`);
}

async function fetchJournal() {
  const signal = filters.getAbortSignal('movements_journal');
  loading.value = true;
  loadError.value = '';
  try {
    const res = await gqlGetStockMovementsJournal({
      warehouse_ids: props.chamberIds?.length ? props.chamberIds : null,
      stock_regime: props.stockRegime || 'all',
      stock_type: props.stockType || 'all',
      client_id: props.clientId || null,
      supplier_id: props.supplierId || null,
      date_from: dateFrom.value || null,
      date_to: dateTo.value || null,
      movement_type: movementType.value || 'all',
      search: props.search || null,
      page: currentPage.value,
      per_page: perPage.value,
      no_pagination: false,
      signal,
    });
    movements.value = res?.movements || [];
    totals.value = res?.totals || {
      total_count: movements.value.length,
      total_in_weight: 0,
      total_out_weight: 0,
      net_weight: 0,
      total_in_boxes: 0,
      total_out_boxes: 0,
    };
    pagination.value = res?.pagination || {
      current_page: currentPage.value,
      per_page: perPage.value,
      total: movements.value.length,
      last_page: 1,
    };
  } catch (err) {
    if (isCancelError(err)) return;
    loadError.value = err?.response?.data?.message || err?.message || tLabel('error_loading_data', 'Unable to load movements journal');
  } finally {
    loading.value = false;
  }
}

const debouncedFetch = filters.createDebouncedFn('movements_journal_search', () => {
  currentPage.value = 1;
  fetchJournal();
}, 300);

function exportCsv() {
  if (!visibleMovements.value.length) return;
  const headers = [
    tLabel('date', 'Date'),
    tLabel('direction', 'Direction'),
    tLabel('source_voucher', 'Document'),
    tLabel('reception_tracking_number', 'Tracking No.'),
    tLabel('article', 'Article'),
    tLabel('warehouse', 'Chamber'),
    tLabel('partner', 'Partner'),
    tLabel('weight', 'Weight (Kg)'),
    tLabel('boxes', 'Boxes'),
    `${tLabel('valuation', 'Amount')} (${currency.value})`,
  ];
  const rows = visibleMovements.value.map((mv) => [
    mv.date || '-',
    directionLabel(mv.direction),
    `${mv.clean_source || srcLabel(mv.source_type)} #${mv.reference_number || mv.source_id || ''}`.trim(),
    mv.reception_tracking_number || mv.lot_number || mv.clean_lot_number || '-',
    mv.article_name || '-',
    mv.warehouse_name || '-',
    formatPartnerLabel(mv.partner_name),
    mv.weight ?? 0,
    mv.boxes ?? 0,
    mv.total_price ?? 0,
  ]);
  exportRowsToCsv({
    headers,
    rows,
    filename: `Movements_Journal_P${currentPage.value}_${moment().format('YYYY-MM-DD')}.csv`,
  });
}

watch(
  () => [props.stockRegime, props.stockType, props.chamberIds, props.clientId, props.supplierId],
  () => {
    onFilterChange();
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
  fetchJournal();
});

defineExpose({
  refresh: fetchJournal,
});
</script>

<style scoped>
.wh-journal-table-scroll {
  overflow-x: auto;
  width: 100%;
  -webkit-overflow-scrolling: touch;
}
.wh-journal-table {
  min-width: 960px;
}
.wh-journal-row:hover {
  background: rgba(162, 30, 229, 0.04) !important;
}
</style>
