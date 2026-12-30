<template>
  <div class="wh-balance-timeline pa-3 pa-md-4" :class="{ 'wh-dark-root': isDark }">
    <!-- Loading Skeleton (Zero-CLS) -->
    <div v-if="loading" class="wh-timeline-card rounded-xl border overflow-hidden">
      <div class="wh-timeline-header px-3 px-md-4 py-3 d-flex align-center justify-space-between flex-wrap ga-3 border-b">
        <div class="d-flex align-center ga-3 flex-wrap min-w-0">
          <div class="skel-bone flex-shrink-0" style="width: 28px; height: 28px; border-radius: 8px;"></div>
          <v-skeleton-loader type="text" width="124" height="12" class="app-skel-cell" />
          <v-skeleton-loader type="chip" width="96" height="22" class="app-skel-cell wh-tl-skel-chip" />
        </div>
        <div class="wh-tl-pills d-flex align-center flex-wrap">
          <v-skeleton-loader
            v-for="i in 5"
            :key="'tl-kpi-' + i"
            type="chip"
            width="110"
            height="24"
            class="app-skel-cell wh-tl-skel-chip"
          />
        </div>
      </div>
      <div class="wh-timeline-scroll">
        <v-table density="compact" class="wh-timeline-table">
          <tbody>
            <tr v-for="r in 3" :key="'tl-skel-' + r" class="app-skeleton-table-row">
              <td>
                <v-skeleton-loader type="chip" width="88" height="20" class="app-skel-cell wh-tl-skel-chip" />
              </td>
              <td class="text-center">
                <v-skeleton-loader type="chip" width="54" height="20" class="app-skel-cell wh-tl-skel-chip mx-auto" />
              </td>
              <td>
                <v-skeleton-loader type="chip" width="104" height="20" class="app-skel-cell wh-tl-skel-chip" />
              </td>
              <td>
                <v-skeleton-loader type="text" width="110" height="12" class="app-skel-cell" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="text" width="72" height="12" class="app-skel-cell ml-auto" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="text" width="44" height="12" class="app-skel-cell ml-auto" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="text" width="66" height="12" class="app-skel-cell ml-auto" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="text" width="78" height="12" class="app-skel-cell ml-auto" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="chip" width="92" height="22" class="app-skel-cell wh-tl-skel-chip ml-auto" />
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>
    </div>

    <!-- Error State -->
    <v-alert
      v-else-if="loadError"
      type="error"
      variant="tonal"
      density="compact"
      rounded="xl"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span class="text-caption">{{ loadError }}</span>
        <v-btn size="x-small" color="error" variant="flat" rounded="pill" @click="fetchTimeline">
          {{ tLabel('retry', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Loaded Timeline Card -->
    <div v-else class="wh-timeline-card rounded-xl border overflow-hidden">
      <!-- Summary Header -->
      <div class="wh-timeline-header px-3 px-md-4 py-3 d-flex align-center justify-space-between flex-wrap ga-3 border-b">
        <div class="d-flex align-center ga-3 flex-wrap min-w-0">
          <div class="wh-tl-icon-box rounded-lg d-flex align-center justify-center flex-shrink-0">
            <v-icon size="16" color="#a21ee5">mdi-timeline-text-outline</v-icon>
          </div>
          <span class="text-caption font-weight-bold text-uppercase" style="letter-spacing: 0.4px;">
            {{ tLabel('wh_balance_timeline', 'Balance Timeline') }}
          </span>
          <v-chip
            size="x-small"
            color="#a21ee5"
            variant="tonal"
            class="font-weight-bold font-mono"
          >
            #{{ summary.lotNumber }}
          </v-chip>
          <span v-if="summary.warehouseName" class="text-caption text-medium-emphasis font-weight-medium text-truncate">
            {{ summary.warehouseName }}
          </span>
        </div>

        <!-- 5 Summary KPI Pills -->
        <div class="wh-tl-pills d-flex align-center flex-wrap">
          <div class="wh-tl-pill wh-tl-pill--in">
            <span class="wh-tl-pill__lbl">{{ tLabel('wh_stock_in', 'Stock In') }}</span>
            <span class="wh-tl-pill__val tabular-nums">{{ formatNumber(summary.initialQty) }} {{ unitLabel }}</span>
          </div>
          <div class="wh-tl-pill wh-tl-pill--out">
            <span class="wh-tl-pill__lbl">{{ tLabel('wh_stock_out', 'Stock Out') }}</span>
            <span class="wh-tl-pill__val tabular-nums">{{ formatNumber(summary.totalOutflows) }} {{ unitLabel }}</span>
          </div>
          <div class="wh-tl-pill wh-tl-pill--rem">
            <span class="wh-tl-pill__lbl">{{ tLabel('remaining', 'Remaining') }}</span>
            <span class="wh-tl-pill__val tabular-nums">{{ formatNumber(summary.remainingQty) }} {{ unitLabel }}</span>
          </div>
          <div class="wh-tl-pill wh-tl-pill--wap">
            <span class="wh-tl-pill__lbl">{{ tLabel('wh_wap_price', 'WAP') }}</span>
            <span class="wh-tl-pill__val tabular-nums">
              {{ formatNumber(summary.effectiveWap) }} {{ currency }}/{{ unitLabel }}
            </span>
            <v-icon v-if="summary.isWapConfigured" size="12" color="#a21ee5" :title="tLabel('wh_wap_configured', 'Configured WAP')">
              mdi-check-decagram
            </v-icon>
          </div>
          <div class="wh-tl-pill wh-tl-pill--val">
            <span class="wh-tl-pill__lbl">{{ tLabel('valuation', 'Valuation') }}</span>
            <span class="wh-tl-pill__val tabular-nums">{{ formatCurrency(summary.totalValuation) }}</span>
          </div>
        </div>
      </div>

      <!-- Empty Timeline -->
      <div v-if="!normalizedEvents.length" class="text-center py-6 px-4 text-caption text-medium-emphasis">
        <v-icon size="24" color="#546E7A" class="mb-1">mdi-timeline-alert-outline</v-icon>
        <div>{{ tLabel('wh_no_operations_in_timeline', 'No operations recorded for this balance.') }}</div>
      </div>

      <!-- Chronological Operations Table -->
      <div v-else>
        <!-- Compact Active Filter Chips Strip -->
        <div
          v-if="activeFilterCount > 0 || isWorkerBusy"
          class="wh-tl-filter-bar px-3 px-md-4 py-2 border-b d-flex align-center justify-space-between flex-wrap ga-2"
        >
          <div class="d-flex align-center flex-wrap ga-2">
            <span class="text-caption font-weight-bold d-inline-flex align-center ga-1" style="color: #a21ee5;">
              <v-icon size="14" color="#a21ee5">mdi-filter-check-outline</v-icon>
              {{ tLabel('active_filters', 'Active Filters') }}:
            </span>
            <v-chip
              v-for="chip in activeFilterChips"
              :key="'tl-chip-' + chip.key"
              size="x-small"
              color="#a21ee5"
              variant="tonal"
              rounded="pill"
              closable
              class="font-weight-semibold"
              @click:close="clearFilter(chip.key)"
            >
              <span>{{ chip.title }}:</span>
              <span class="ml-1 font-weight-bold">
                {{ chip.values.length <= 2 ? chip.values.join(', ') : chip.count }}
              </span>
            </v-chip>
            <v-chip
              v-if="activeFilterCount > 0"
              size="x-small"
              color="#a21ee5"
              variant="outlined"
              rounded="pill"
              class="font-weight-bold tabular-nums"
            >
              {{ tLabel('wh_filtered_records', 'Filtered') }}:
              {{ formatInteger(filteredEvents.length) }} / {{ formatInteger(normalizedEvents.length) }}
            </v-chip>
          </div>

          <div class="d-flex align-center ga-2">
            <v-chip
              v-if="isWorkerBusy"
              size="x-small"
              color="#a21ee5"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold"
            >
              <v-progress-circular
                indeterminate
                size="11"
                width="2"
                color="#a21ee5"
                class="mr-2"
              />
              {{ tLabel('wh_worker_processing', 'Processing...') }}
            </v-chip>
            <v-btn
              v-if="activeFilterCount > 0"
              size="x-small"
              variant="tonal"
              color="warning"
              rounded="pill"
              class="text-none font-weight-bold"
              prepend-icon="mdi-filter-off"
              @click="clearAllFilters"
            >
              {{ tLabel('clear_filters', 'Clear Filters') }}
            </v-btn>
          </div>
        </div>

        <div class="wh-timeline-scroll">
          <v-table density="compact" class="wh-timeline-table">
            <thead>
              <tr>
                <th
                  v-for="h in timelineColumns"
                  :key="'tl-h-' + h.key"
                  :class="[
                    h.align === 'right' ? 'text-right' : (h.align === 'center' ? 'text-center' : 'text-left'),
                    'text-caption font-weight-bold text-uppercase'
                  ]"
                >
                  <div
                    class="wh-tl-th-inner"
                    :class="h.align === 'right' ? 'wh-tl-th-inner--end' : (h.align === 'center' ? 'wh-tl-th-inner--center' : 'wh-tl-th-inner--start')"
                  >
                    <span
                      class="wh-tl-th-title"
                      :title="$t('multi_sort_hint')"
                      @click="toggleSort(h.key, $event)"
                    >
                      {{ h.title }}
                    </span>
                    <v-btn
                      v-if="getSortDir(h.key)"
                      icon
                      variant="text"
                      size="14"
                      class="wh-tl-sort-btn"
                      @click.stop="toggleSort(h.key, $event)"
                    >
                      <v-icon size="12" color="#a21ee5">
                        mdi-arrow-{{ getSortDir(h.key) === 'asc' ? 'up' : 'down' }}
                      </v-icon>
                    </v-btn>
                    <span
                      v-if="getSortIdx(h.key) && colSorts.length > 1"
                      class="wh-tl-sort-badge"
                    >
                      {{ getSortIdx(h.key) }}
                    </span>
                    <TableColumnFilter
                      v-model="colFilters[h.key]"
                      :options="filterOpts(h.key)"
                      :counts="filterCountsFor(h.key)"
                      :title="h.title"
                      color="#a21ee5"
                    />
                  </div>
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!filteredEvents.length">
                <td :colspan="9" class="text-center py-5 text-caption text-medium-emphasis">
                  <div class="d-flex flex-column align-center ga-2">
                    <span>{{ tLabel('wh_empty_stock_title', 'No warehouse stock matches your filters') }}</span>
                    <v-btn
                      v-if="activeFilterCount > 0"
                      size="x-small"
                      variant="tonal"
                      color="warning"
                      rounded="pill"
                      prepend-icon="mdi-filter-off"
                      @click="clearAllFilters"
                    >
                      {{ tLabel('clear_filters', 'Clear Filters') }}
                    </v-btn>
                  </div>
                </td>
              </tr>
              <tr
                v-for="(ev, idx) in filteredEvents"
                :key="ev.uid || idx"
                :class="[
                  'wh-tl-row',
                  { 'wh-tl-row--in-range': hasActiveRange && ev.inSelectedRange }
                ]"
              >
              <!-- Date Pill with Timeline Node -->
              <td class="text-no-wrap">
                <div class="d-flex align-center ga-2">
                  <span
                    class="wh-tl-node"
                    :style="{ backgroundColor: ev.isInflow ? '#00897B' : '#E65100' }"
                  />
                  <v-chip
                    size="x-small"
                    :color="hasActiveRange && ev.inSelectedRange ? '#a21ee5' : undefined"
                    :variant="hasActiveRange && ev.inSelectedRange ? 'tonal' : 'outlined'"
                    class="font-weight-bold tabular-nums"
                  >
                    {{ formatDate(ev.date) }}
                  </v-chip>
                </div>
              </td>

              <!-- Direction Badge -->
              <td class="text-center">
                <v-chip
                  size="x-small"
                  :color="ev.isInflow ? '#00897B' : '#E65100'"
                  variant="tonal"
                  class="font-weight-black"
                >
                  <v-icon start size="11">
                    {{ ev.isInflow ? 'mdi-arrow-down-bold' : 'mdi-arrow-up-bold' }}
                  </v-icon>
                  {{ ev.isInflow ? tLabel('direction_inflow', 'IN') : tLabel('direction_outflow', 'OUT') }}
                </v-chip>
              </td>

              <!-- Source Voucher Chip -->
              <td class="text-no-wrap">
                <v-chip
                  size="x-small"
                  :color="srcColor(ev.sourceType)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ srcLabel(ev.sourceType) }}
                  <span v-if="ev.sourceId" class="ml-1 font-mono">#{{ ev.sourceId }}</span>
                </v-chip>
              </td>

              <!-- Partner / Client -->
              <td class="text-caption">
                <span class="font-weight-medium">{{ ev.partnerLabel }}</span>
              </td>

              <!-- Delta Qty -->
              <td class="text-right text-no-wrap tabular-nums">
                <span
                  class="font-weight-bold text-caption"
                  :style="{ color: ev.isInflow ? '#00897B' : '#E65100' }"
                >
                  {{ ev.isInflow ? '+' : '-' }}{{ formatNumber(Math.abs(ev.deltaQty)) }}
                </span>
                <span class="text-caption text-medium-emphasis ml-1">{{ unitLabel }}</span>
              </td>

              <!-- Boxes Delta -->
              <td class="text-right text-no-wrap tabular-nums text-caption">
                <span
                  v-if="ev.deltaBoxes !== 0"
                  :style="{ color: ev.isInflow ? '#00897B' : '#E65100' }"
                  class="font-weight-semibold"
                >
                  {{ ev.isInflow ? '+' : '-' }}{{ formatInteger(Math.abs(ev.deltaBoxes)) }}
                </span>
                <span v-else class="text-medium-emphasis">-</span>
              </td>

              <!-- WAP / Unit Price -->
              <td class="text-right text-no-wrap tabular-nums text-caption">
                {{ formatNumber(ev.unitPrice) }}
                <span class="text-medium-emphasis">{{ currency }}</span>
              </td>

              <!-- Line Price -->
              <td class="text-right text-no-wrap tabular-nums text-caption font-weight-semibold" style="color: #059669;">
                {{ formatCurrency(ev.linePrice) }}
              </td>

              <!-- Running Balance -->
              <td class="text-right text-no-wrap tabular-nums">
                <div class="d-inline-flex align-center ga-1 px-2 py-1 rounded-pill wh-tl-running-pill">
                  <span class="font-weight-bold text-caption">{{ formatNumber(ev.runningQty) }}</span>
                  <span class="text-caption text-medium-emphasis">{{ unitLabel }}</span>
                  <span v-if="ev.runningBoxes !== null" class="text-caption text-medium-emphasis ml-1">
                    ({{ formatInteger(ev.runningBoxes) }})
                  </span>
                </div>
              </td>
              </tr>
            </tbody>
          </v-table>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import { useWarehouseFormatters } from '@/components/warehouses/composables/useWarehouseFormatters';
import { useWarehouseWorkerTable } from '@/components/warehouses/composables/useWarehouseWorkerTable.js';

const props = defineProps({
  balance: {
    type: Object,
    required: true,
  },
  dateStart: {
    type: String,
    default: null,
  },
  dateEnd: {
    type: String,
    default: null,
  },
  valuationMode: {
    type: String,
    default: 'auto',
  },
  refreshVersion: {
    type: Number,
    default: 0,
  },
  unit: {
    type: String,
    default: '',
  },
});

const {
  isDark,
  currency,
  tLabel,
  formatNumber,
  formatInteger,
  formatCurrency,
  formatDate,
  srcLabel,
  srcColor,
  formatPartnerLabel,
} = useWarehouseFormatters();

const loading = ref(false);
const loadError = ref('');
const timelineData = ref(null);
let activeController = null;

const hasActiveRange = computed(() => Boolean(props.dateStart || props.dateEnd));

const resolvedUnit = computed(() => {
  const raw =
    timelineData.value?.unit ||
    props.balance?.unit ||
    props.unit ||
    (String(props.balance?.stockable_type || '').includes('PackageType') ? 'units' : 'Kg');
  return raw;
});

const unitLabel = computed(() =>
  resolvedUnit.value === 'units' ? tLabel('wh_units_label', 'units') : 'Kg'
);

const normalizedEvents = computed(() => {
  const rawList =
    timelineData.value?.timeline ||
    timelineData.value?.events ||
    timelineData.value?.operations ||
    [];

  if (!Array.isArray(rawList)) return [];

  const fallbackPrice = Number(
    timelineData.value?.effective_wap ??
      timelineData.value?.configured_wap ??
      props.balance?.unit_price ??
      0
  );

  return rawList.map((ev, idx) => {
    const dir = String(ev.direction || '').toLowerCase();
    const isInflow = dir === 'in' || dir === 'inflow' || Boolean(ev.is_inflow);
    const deltaQty = Number(ev.qty ?? ev.delta_qty ?? ev.weight ?? ev.quantity ?? 0);
    const deltaBoxes = Number(ev.boxes ?? ev.delta_boxes ?? ev.package_count ?? 0);
    const unitPrice = Number(ev.unit_price ?? ev.wap ?? fallbackPrice);
    const linePrice = Number(
      ev.total_price ?? ev.line_price ?? Math.abs(deltaQty) * unitPrice
    );
    const runningQty = Number(ev.running_qty ?? ev.running_balance ?? 0);
    const runningBoxes =
      ev.running_boxes !== undefined && ev.running_boxes !== null
        ? Number(ev.running_boxes)
        : null;
    const rawPartner = ev.partner_name || ev.client_name || ev.supplier_name || '';

    return {
      uid: ev.uid || `${ev.id || idx}-${ev.direction || dir}`,
      date: ev.date,
      isInflow,
      inSelectedRange: Boolean(ev.in_selected_range ?? ev.in_range),
      sourceType: ev.source_type || (isInflow ? props.balance?.source_type : 'Operation'),
      sourceId: ev.source_id || ev.id || null,
      partnerLabel: formatPartnerLabel(rawPartner),
      deltaQty,
      deltaBoxes,
      unitPrice,
      linePrice,
      runningQty,
      runningBoxes,
    };
  });
});

const timelineColumns = computed(() => [
  {
    key: 'date',
    title: tLabel('date', 'Date'),
    align: 'left',
    numeric: true,
    valueGetter: (ev) => formatDate(ev?.date),
    numGetter: (ev) => Date.parse(ev?.date || '') || 0,
  },
  {
    key: 'direction',
    title: tLabel('direction', 'Direction'),
    align: 'center',
    numeric: false,
    valueGetter: (ev) =>
      ev?.isInflow ? tLabel('direction_inflow', 'IN') : tLabel('direction_outflow', 'OUT'),
  },
  {
    key: 'source',
    title: tLabel('source', 'Source'),
    align: 'left',
    numeric: false,
    valueGetter: (ev) =>
      ev?.sourceId ? `${srcLabel(ev.sourceType)} #${ev.sourceId}` : srcLabel(ev?.sourceType),
  },
  {
    key: 'partnerLabel',
    title: tLabel('partner', 'Partner'),
    align: 'left',
    numeric: false,
    valueGetter: (ev) => ev?.partnerLabel || '-',
  },
  {
    key: 'deltaQty',
    title: tLabel('quantity', 'Delta Qty'),
    align: 'right',
    numeric: true,
    valueGetter: (ev) =>
      `${ev?.isInflow ? '+' : '-'}${formatNumber(Math.abs(ev?.deltaQty || 0))}`,
    numGetter: (ev) =>
      ev?.isInflow
        ? Math.abs(Number(ev?.deltaQty || 0))
        : -Math.abs(Number(ev?.deltaQty || 0)),
  },
  {
    key: 'deltaBoxes',
    title: tLabel('boxes', 'Boxes'),
    align: 'right',
    numeric: true,
    valueGetter: (ev) =>
      ev?.deltaBoxes !== 0
        ? `${ev.isInflow ? '+' : '-'}${formatInteger(Math.abs(ev.deltaBoxes))}`
        : '-',
    numGetter: (ev) =>
      ev?.deltaBoxes !== 0
        ? ev.isInflow
          ? Math.abs(Number(ev.deltaBoxes))
          : -Math.abs(Number(ev.deltaBoxes))
        : 0,
  },
  {
    key: 'unitPrice',
    title: tLabel('unit_price', 'WAP / Unit Price'),
    align: 'right',
    numeric: true,
    valueGetter: (ev) => formatNumber(ev?.unitPrice),
    numGetter: (ev) => Number(ev?.unitPrice || 0),
  },
  {
    key: 'linePrice',
    title: tLabel('total_price', 'Line Price'),
    align: 'right',
    numeric: true,
    valueGetter: (ev) => formatNumber(ev?.linePrice),
    numGetter: (ev) => Number(ev?.linePrice || 0),
  },
  {
    key: 'runningQty',
    title: tLabel('wh_running_balance', 'Running Balance'),
    align: 'right',
    numeric: true,
    valueGetter: (ev) => formatNumber(ev?.runningQty),
    numGetter: (ev) => Number(ev?.runningQty || 0),
  },
]);

const {
  filteredRows: workerFilteredEvents,
  colFilters,
  colSorts,
  filterOpts,
  filterCountsFor,
  isWorkerBusy,
  activeFilterCount,
  activeFilterChips,
  toggleSort,
  getSortDir,
  getSortIdx,
  clearFilter,
  clearAllFilters,
} = useWarehouseWorkerTable({
  rows: () => normalizedEvents.value,
  columns: timelineColumns,
  sumKeys: ['deltaQty', 'deltaBoxes', 'linePrice'],
});

const hasCompletedInitialWorkerRun = ref(false);
watch(workerFilteredEvents, (nextVal, prevVal) => {
  const prevLen = Array.isArray(prevVal) ? prevVal.length : 0;
  if (Array.isArray(nextVal) || prevLen >= 0) {
    hasCompletedInitialWorkerRun.value = true;
  }
});

const filteredEvents = computed(() => {
  if (
    !hasCompletedInitialWorkerRun.value &&
    normalizedEvents.value.length > 0 &&
    activeFilterCount.value === 0
  ) {
    return normalizedEvents.value;
  }
  return workerFilteredEvents.value;
});

const summary = computed(() => {
  const td = timelineData.value || {};
  const bal = props.balance || {};
  const initialQty = Number(td.initial_qty ?? bal.initial_qty ?? 0);
  const remainingQty = Number(td.remaining_qty ?? bal.remaining_qty ?? 0);
  const outflowSum = normalizedEvents.value
    .filter((e) => !e.isInflow)
    .reduce((acc, e) => acc + Math.abs(e.deltaQty), 0);
  const totalOutflows =
    normalizedEvents.value.length > 0
      ? outflowSum
      : Number(bal.exited_qty ?? Math.max(0, initialQty - remainingQty));
  const effectiveWap = Number(
    td.effective_wap ?? td.configured_wap ?? bal.unit_price ?? 0
  );
  const totalValuation = Number(
    td.total_valuation ?? bal.total_valuation ?? remainingQty * effectiveWap
  );

  return {
    lotNumber: td.lot_number || bal.lot_number || `#${bal.id || '-'}`,
    warehouseName: td.warehouse_name || bal.warehouse_name || '',
    initialQty,
    totalOutflows,
    remainingQty,
    effectiveWap,
    totalValuation,
    isWapConfigured: Boolean(td.is_wap_configured ?? bal.is_wap_configured),
  };
});

async function fetchTimeline() {
  const balanceId = props.balance?.id;
  if (!balanceId) return;

  if (activeController) {
    activeController.abort();
  }
  activeController = new AbortController();

  loading.value = true;
  loadError.value = '';

  try {
    const res = await axios.get(`/api/warehouses/hub/balance-timeline/${balanceId}`, {
      params: {
        date_start: props.dateStart || undefined,
        date_end: props.dateEnd || undefined,
        valuation_mode: props.valuationMode || 'auto',
      },
      signal: activeController.signal,
    });
    timelineData.value = res.data || null;
  } catch (err) {
    if (err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') return;
    loadError.value =
      err?.response?.data?.message ||
      err?.message ||
      tLabel('no_data', 'Failed to load balance timeline');
  } finally {
    loading.value = false;
  }
}

watch(
  () => [
    props.balance?.id,
    props.dateStart,
    props.dateEnd,
    props.valuationMode,
    props.refreshVersion,
  ],
  () => {
    fetchTimeline();
  },
  { immediate: true }
);

onBeforeUnmount(() => {
  if (activeController) {
    activeController.abort();
  }
});
</script>

<style scoped>
.wh-balance-timeline {
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.wh-timeline-card {
  background: rgb(var(--v-theme-surface));
  border-left: 3px solid #4643a0 !important;
  border-radius: 16px !important;
}

.wh-timeline-header {
  background: rgba(162, 30, 229, 0.04);
}

.wh-tl-filter-bar {
  background: rgba(162, 30, 229, 0.04);
}

.wh-tl-th-inner {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  max-width: 100%;
}

.wh-tl-th-inner--start {
  justify-content: flex-start;
}

.wh-tl-th-inner--end {
  justify-content: flex-end;
}

.wh-tl-th-inner--center {
  justify-content: center;
}

.wh-tl-th-title {
  cursor: pointer;
  user-select: none;
  transition: color 120ms ease;
}

.wh-tl-th-title:hover {
  color: #a21ee5;
}

.wh-tl-sort-btn {
  min-width: 0 !important;
  padding: 0 !important;
}

.wh-tl-sort-badge {
  font-size: 9px;
  background: #a21ee5;
  color: #fff;
  border-radius: 50%;
  width: 14px;
  height: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
  flex-shrink: 0;
}

.wh-tl-pills {
  gap: 6px;
}

.wh-tl-icon-box {
  width: 28px;
  height: 28px;
  background: rgba(162, 30, 229, 0.12);
}

.wh-tl-skel-chip :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  height: 100% !important;
  min-height: 0 !important;
  max-height: 100% !important;
  border-radius: 9999px !important;
  margin: 0 !important;
}

.wh-tl-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 9px;
  border-radius: 9999px;
  font-size: 11px;
  line-height: 1.3;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  background: rgba(var(--v-theme-on-surface), 0.03);
}

.wh-tl-pill__lbl {
  font-weight: 600;
  opacity: 0.72;
}

.wh-tl-pill__val {
  font-weight: 800;
}

.wh-tl-pill--in {
  border-color: rgba(0, 137, 123, 0.28);
  background: rgba(0, 137, 123, 0.08);
  color: #00897B;
}

.wh-tl-pill--out {
  border-color: rgba(230, 81, 0, 0.28);
  background: rgba(230, 81, 0, 0.08);
  color: #E65100;
}

.wh-tl-pill--rem {
  border-color: rgba(162, 30, 229, 0.28);
  background: rgba(162, 30, 229, 0.08);
  color: #a21ee5;
}

.wh-tl-pill--val {
  border-color: rgba(5, 150, 105, 0.28);
  background: rgba(5, 150, 105, 0.08);
  color: #059669;
}

.wh-timeline-scroll {
  max-height: 320px;
  overflow: auto;
}

.wh-timeline-table {
  background: transparent !important;
}

.wh-timeline-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: rgb(var(--v-theme-surface)) !important;
  font-size: 10.5px !important;
  white-space: nowrap;
  padding: 8px 10px !important;
}

.wh-timeline-table tbody td {
  padding: 8px 10px !important;
  vertical-align: middle;
}

.wh-tl-node {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
  box-shadow: 0 0 0 3px rgba(var(--v-theme-on-surface), 0.06);
}

.wh-tl-row--in-range {
  background: rgba(162, 30, 229, 0.05) !important;
}

.wh-tl-running-pill {
  background: rgba(var(--v-theme-on-surface), 0.06);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

.wh-balance-timeline.wh-dark-root .wh-timeline-header,
.wh-balance-timeline.wh-dark-root .wh-tl-filter-bar {
  background: rgba(162, 30, 229, 0.1);
}

.wh-balance-timeline.wh-dark-root .wh-tl-pill--in {
  color: #4DB6AC;
}

.wh-balance-timeline.wh-dark-root .wh-tl-pill--out {
  color: #FFB74D;
}

.wh-balance-timeline.wh-dark-root .wh-tl-pill--rem {
  color: #CE93D8;
}

.wh-balance-timeline.wh-dark-root .wh-tl-pill--val {
  color: #34D399;
}
</style>
