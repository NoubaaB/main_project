<template>
  <v-dialog
    v-model="dialogOpen"
    max-width="1060"
    width="95vw"
    scrollable
  >
    <v-card
      :class="['wh-tl-dialog-card rounded-xl border bg-surface overflow-hidden', { 'wh-dark-root': isDark }]"
      style="border-radius: 20px !important;"
      elevation="16"
    >
      <!-- Warehouse Module Gradient Header -->
      <div
        class="wh-tl-dialog-header px-5 px-sm-6 py-4 text-white d-flex align-center justify-space-between ga-3"
        style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);"
      >
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="wh-tl-hero-icon flex-shrink-0">
            <v-icon color="white" size="22">mdi-timeline-clock-outline</v-icon>
          </div>

          <div class="min-w-0">
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="font-weight-bold text-subtitle-1 text-white">
                {{ tLabel('wh_timeline_dialog_title', 'Chronological Balance Timeline') }}
              </span>
              <v-chip
                size="x-small"
                color="white"
                variant="tonal"
                class="font-weight-bold font-mono wh-tl-header-chip"
              >
                #{{ summary.lotNumber }}
              </v-chip>
            </div>

            <div class="d-flex align-center flex-wrap ga-2 mt-1 text-caption text-white wh-tl-header-sub">
              <span v-if="summary.articleName" class="font-weight-semibold text-truncate">
                {{ summary.articleName }}
              </span>
              <span v-if="summary.articleName && summary.warehouseName" class="opacity-70">&bull;</span>
              <span v-if="summary.warehouseName" class="d-inline-flex align-center ga-1 text-truncate">
                <v-icon size="13" color="white">mdi-warehouse</v-icon>
                {{ summary.warehouseName }}
              </span>
              <v-chip
                v-if="summary.partnerName"
                size="x-small"
                color="white"
                variant="outlined"
                class="font-weight-bold wh-tl-partner-chip"
              >
                <v-icon start size="11" color="white">mdi-account-tie-outline</v-icon>
                {{ summary.partnerName }}
              </v-chip>
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-1 flex-shrink-0">
          <v-tooltip :text="tLabel('refresh', 'Refresh')" location="bottom">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-bind="tipProps"
                icon
                size="small"
                variant="tonal"
                color="white"
                rounded="pill"
                :loading="loading"
                @click="fetchTimeline"
              >
                <v-icon size="18">mdi-refresh</v-icon>
              </v-btn>
            </template>
          </v-tooltip>

          <v-tooltip :text="tLabel('close', 'Close')" location="bottom">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-bind="tipProps"
                icon
                size="small"
                variant="text"
                color="white"
                rounded="pill"
                @click="close"
              >
                <v-icon size="18">mdi-close</v-icon>
              </v-btn>
            </template>
          </v-tooltip>
        </div>
      </div>

      <!-- Scrollable Dialog Body -->
      <v-card-text class="pa-5 pa-sm-6 wh-tl-scroll-body">
        <div class="wh-tl-body-stack">
          <!-- Loading Skeleton State -->
          <template v-if="loading">
            <div class="wh-tl-metrics-grid">
              <div
                v-for="idx in 5"
                :key="'tl-skel-metric-' + idx"
                class="wh-tl-metric-card rounded-xl border pa-4"
              >
                <div class="skel-bone skel-m-label mb-2"></div>
                <div class="skel-bone skel-m-val mb-2"></div>
                <div class="skel-bone skel-m-sub"></div>
              </div>
            </div>

            <div class="d-flex align-center justify-space-between flex-wrap ga-3">
              <div class="skel-bone skel-toolbar-pill"></div>
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-toolbar-search"></div>
                <div class="skel-bone skel-toolbar-btn"></div>
              </div>
            </div>

            <div class="wh-tl-feed">
              <div
                v-for="rowIdx in 3"
                :key="'tl-skel-ev-' + rowIdx"
                class="wh-tl-step"
              >
                <div class="wh-tl-node-col">
                  <span class="wh-tl-node-circle wh-tl-node-circle--skel"></span>
                </div>
                <div class="wh-tl-event-card rounded-xl border pa-4 mb-3">
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-2">
                      <div class="skel-bone skel-chip"></div>
                      <div class="skel-bone skel-chip"></div>
                      <div class="skel-bone skel-chip-lg"></div>
                    </div>
                    <div class="skel-bone skel-chip"></div>
                  </div>
                  <div class="wh-tl-ev-metrics">
                    <div v-for="mIdx in 5" :key="'tl-skel-m-' + mIdx" class="skel-bone skel-ev-cell"></div>
                  </div>
                </div>
              </div>
            </div>
          </template>

          <!-- Error State -->
          <v-alert
            v-else-if="loadError"
            type="error"
            variant="tonal"
            rounded="xl"
            density="comfortable"
          >
            <div class="d-flex align-center justify-space-between flex-wrap ga-3">
              <div class="d-flex align-center ga-2">
                <span class="text-body-2 font-weight-medium">{{ loadError }}</span>
              </div>
              <v-btn
                size="small"
                color="error"
                variant="flat"
                rounded="pill"
                prepend-icon="mdi-refresh"
                class="font-weight-bold text-none"
                @click="fetchTimeline"
              >
                {{ tLabel('retry', 'Retry') }}
              </v-btn>
            </div>
          </v-alert>

          <!-- Loaded Content -->
          <template v-else>
            <!-- Subtle Subtitle Context Bar -->
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption text-medium-emphasis">
              <span class="d-inline-flex align-center ga-2">
                <v-icon size="15" color="#a21ee5">mdi-information-outline</v-icon>
                <span>
                  {{
                    tLabel(
                      'wh_timeline_dialog_subtitle',
                      'Chronological inflow & outflow trace with running balance and WAP valuation'
                    )
                  }}
                </span>
              </span>
              <span v-if="hasActiveRange" class="d-inline-flex align-center ga-1 font-weight-semibold" style="color: #a21ee5;">
                <span class="wh-tl-range-dot"></span>
                {{ tLabel('date_range', 'Date Range') }}: {{ formatDate(filters?.date_start) }}
                <span v-if="filters?.date_end"> &rarr; {{ formatDate(filters?.date_end) }}</span>
              </span>
            </div>

            <!-- 5-Metric Summary Grid -->
            <div class="wh-tl-metrics-grid">
              <!-- 1. Initial Stock In -->
              <div class="wh-tl-metric-card wh-tl-metric-card--in rounded-xl border pa-4">
                <div class="d-flex align-center justify-space-between ga-2 mb-1">
                  <span class="wh-tl-metric-lbl">{{ tLabel('wh_stock_in', 'Initial Stock In') }}</span>
                  <v-icon size="16" color="#00897B">mdi-arrow-down-bold-circle-outline</v-icon>
                </div>
                <div class="wh-tl-metric-val tabular-nums" style="color: #00897B;">
                  +{{ formatQty(summary.initialQty) }}
                  <span class="wh-tl-metric-unit">{{ unitLabel }}</span>
                </div>
                <div class="wh-tl-metric-sub text-caption text-medium-emphasis tabular-nums mt-1">
                  {{ formatInteger(summary.initialBoxes) }} {{ tLabel('boxes', 'Boxes') }}
                  <span v-if="summary.entryDate"> &bull; {{ formatDate(summary.entryDate) }}</span>
                </div>
              </div>

              <!-- 2. Total Outflows -->
              <div class="wh-tl-metric-card wh-tl-metric-card--out rounded-xl border pa-4">
                <div class="d-flex align-center justify-space-between ga-2 mb-1">
                  <span class="wh-tl-metric-lbl">{{ tLabel('wh_stock_out', 'Total Outflows') }}</span>
                  <v-icon size="16" color="#E65100">mdi-arrow-up-bold-circle-outline</v-icon>
                </div>
                <div class="wh-tl-metric-val tabular-nums" style="color: #E65100;">
                  -{{ formatQty(summary.totalOutflows) }}
                  <span class="wh-tl-metric-unit">{{ unitLabel }}</span>
                </div>
                <div class="wh-tl-metric-sub text-caption text-medium-emphasis tabular-nums mt-1">
                  {{ outflowCount }} {{ tLabel('wh_timeline_events_count', 'movements') }}
                </div>
              </div>

              <!-- 3. Current Remaining (with fill progress bar) -->
              <div class="wh-tl-metric-card wh-tl-metric-card--rem rounded-xl border pa-4">
                <div class="d-flex align-center justify-space-between ga-2 mb-1">
                  <span class="wh-tl-metric-lbl">{{ tLabel('wh_remaining_stock', 'Current Remaining') }}</span>
                  <span class="text-caption font-weight-bold tabular-nums" style="color: #a21ee5;">
                    {{ remainingFillPct }}%
                  </span>
                </div>
                <div class="wh-tl-metric-val tabular-nums" style="color: #a21ee5;">
                  {{ formatQty(summary.remainingQty) }}
                  <span class="wh-tl-metric-unit">{{ unitLabel }}</span>
                </div>
                <v-progress-linear
                  :model-value="remainingFillPct"
                  color="#a21ee5"
                  height="5"
                  rounded
                  class="mt-2 mb-1"
                />
                <div class="wh-tl-metric-sub text-caption text-medium-emphasis tabular-nums">
                  {{ formatInteger(summary.remainingBoxes) }} {{ tLabel('boxes', 'Boxes') }}
                </div>
              </div>

              <!-- 4. Live WAP Price -->
              <div class="wh-tl-metric-card wh-tl-metric-card--wap rounded-xl border pa-4">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-1">
                  <span class="wh-tl-metric-lbl">{{ tLabel('wh_wap_price', 'Live WAP Price') }}</span>
                  <v-chip
                    size="x-small"
                    :color="summary.isWapConfigured ? '#a21ee5' : '#546E7A'"
                    variant="tonal"
                    class="font-weight-bold flex-shrink-0"
                  >
                    {{
                      summary.isWapConfigured
                        ? tLabel('wh_wap_configured', 'Configured')
                        : tLabel('wh_wap_historical', 'Historical')
                    }}
                  </v-chip>
                </div>
                <div class="wh-tl-metric-val tabular-nums" style="color: #a21ee5;">
                  {{ formatNumber(summary.effectiveWap) }}
                  <span class="wh-tl-metric-unit">{{ currency }}/{{ unitLabel }}</span>
                </div>
                <div class="wh-tl-metric-sub text-caption text-medium-emphasis mt-1">
                  {{ wapMeta.scopeLabel || wapMeta.label }}
                </div>
              </div>

              <!-- 5. Current Valuation -->
              <div class="wh-tl-metric-card wh-tl-metric-card--val rounded-xl border pa-4">
                <div class="d-flex align-center justify-space-between ga-2 mb-1">
                  <span class="wh-tl-metric-lbl">{{ tLabel('wh_total_valuation', 'Current Valuation') }}</span>
                  <v-icon size="16" color="#059669">mdi-cash-multiple</v-icon>
                </div>
                <div class="wh-tl-metric-val tabular-nums" style="color: #059669;">
                  {{ formatNumber(summary.totalValuation) }}
                  <span class="wh-tl-metric-unit">{{ currency }}</span>
                </div>
                <div class="wh-tl-metric-sub text-caption text-medium-emphasis tabular-nums mt-1">
                  {{ formatQty(summary.remainingQty) }} {{ unitLabel }} &times; {{ formatNumber(summary.effectiveWap) }}
                </div>
              </div>
            </div>

            <!-- Toolbar: Segmented Direction Filter + Pill Search + CSV Export -->
            <div class="wh-tl-toolbar d-flex align-center justify-space-between flex-wrap ga-3">
              <div class="flex-shrink-0 wh-tl-toggle-wrap">
                <SegmentedPillToggle
                  v-model="directionFilter"
                  :items="directionToggleItems"
                  color="#a21ee5"
                  size="small"
                />
              </div>

              <div class="d-flex align-center flex-wrap ga-3 flex-grow-1 justify-end min-w-0">
                <v-text-field
                  v-model="searchQuery"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#a21ee5"
                  prepend-inner-icon="mdi-magnify"
                  clearable
                  hide-details
                  :placeholder="tLabel('wh_timeline_search_placeholder', 'Search source, partner, voucher #...')"
                  class="wh-tl-search-input"
                />

                <v-btn
                  size="small"
                  variant="tonal"
                  color="#a21ee5"
                  rounded="pill"
                  prepend-icon="mdi-file-delimited-outline"
                  class="font-weight-bold text-none px-4"
                  :disabled="!filteredEvents.length"
                  @click="exportCsv"
                >
                  {{ tLabel('wh_timeline_export_csv', 'Export CSV') }}
                </v-btn>
              </div>
            </div>

            <!-- Empty State -->
            <div
              v-if="!filteredEvents.length"
              class="wh-tl-empty rounded-xl border pa-8 text-center"
            >
              <div class="wh-tl-empty-ring rounded-circle d-inline-flex align-center justify-center mb-3">
                <v-icon size="30" color="#a21ee5">mdi-timeline-alert-outline</v-icon>
              </div>
              <div class="text-subtitle-2 font-weight-bold mb-1">
                {{ tLabel('wh_no_operations_in_timeline', 'No operations recorded for this balance.') }}
              </div>
              <div v-if="directionFilter !== 'all' || searchQuery" class="text-caption text-medium-emphasis">
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#a21ee5"
                  rounded="pill"
                  class="mt-2 font-weight-bold text-none"
                  @click="resetLocalToolbar"
                >
                  {{ tLabel('reset', 'Reset Filters') }}
                </v-btn>
              </div>
            </div>

            <!-- Visual Connected Vertical Timeline -->
            <div v-else class="wh-tl-feed">
              <div
                v-for="(ev, idx) in filteredEvents"
                :key="ev.uid || idx"
                class="wh-tl-step"
              >
                <!-- Left Rail Node Column -->
                <div class="wh-tl-node-col">
                  <div
                    class="wh-tl-node-circle"
                    :class="ev.isInflow ? 'wh-tl-node-circle--in' : 'wh-tl-node-circle--out'"
                  >
                    <v-icon size="14" color="white">
                      {{ ev.isInflow ? 'mdi-arrow-down-bold' : 'mdi-arrow-up-bold' }}
                    </v-icon>
                  </div>
                </div>

                <!-- Spaced Timeline Event Card -->
                <v-card
                  elevation="0"
                  :class="[
                    'wh-tl-event-card rounded-xl border pa-4',
                    idx < filteredEvents.length - 1 ? 'mb-3' : 'mb-0',
                    {
                      'wh-tl-event-card--in': ev.isInflow,
                      'wh-tl-event-card--out': !ev.isInflow,
                      'wh-tl-event-card--in-range': hasActiveRange && ev.inSelectedRange,
                    },
                  ]"
                >
                  <!-- Event Header Row: Date + Direction + Source Voucher + Partner -->
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                      <!-- Date Chip -->
                      <v-chip
                        size="small"
                        :color="hasActiveRange && ev.inSelectedRange ? '#a21ee5' : undefined"
                        :variant="hasActiveRange && ev.inSelectedRange ? 'tonal' : 'outlined'"
                        class="font-weight-bold tabular-nums"
                      >
                        <span
                          v-if="hasActiveRange && ev.inSelectedRange"
                          class="wh-tl-range-dot mr-1"
                        ></span>
                        <v-icon start size="13">mdi-calendar-outline</v-icon>
                        {{ formatDate(ev.date) }}
                      </v-chip>

                      <!-- Direction Pill -->
                      <v-chip
                        size="small"
                        :color="ev.isInflow ? '#00897B' : '#E65100'"
                        variant="tonal"
                        class="font-weight-black"
                      >
                        <v-icon start size="13">
                          {{ ev.isInflow ? 'mdi-arrow-down-bold' : 'mdi-arrow-up-bold' }}
                        </v-icon>
                        {{
                          ev.isInitialEntry
                            ? tLabel('wh_timeline_initial_entry', 'Initial Entry')
                            : (ev.isInflow
                              ? tLabel('direction_inflow', 'INFLOW')
                              : tLabel('direction_outflow', 'OUTFLOW'))
                        }}
                      </v-chip>

                      <!-- Source Voucher Chip -->
                      <v-chip
                        size="small"
                        :color="srcColor(ev.sourceType)"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="13">{{ sourceIcon(ev.sourceType) }}</v-icon>
                        {{ formatVoucherText(ev) }}
                      </v-chip>
                    </div>

                    <!-- Partner Name -->
                    <v-chip
                      v-if="ev.partnerLabel && ev.partnerLabel !== '-'"
                      size="small"
                      color="#546E7A"
                      variant="outlined"
                      class="font-weight-semibold"
                    >
                      <v-icon start size="13">mdi-domain</v-icon>
                      {{ ev.partnerLabel }}
                    </v-chip>
                  </div>

                  <!-- Event Metrics Strip + Running Balance Pill -->
                  <div class="wh-tl-ev-metrics">
                    <!-- Qty Delta -->
                    <div class="wh-tl-ev-cell">
                      <span class="wh-tl-ev-lbl">{{ tLabel('quantity', 'Qty Delta') }}</span>
                      <span
                        class="wh-tl-ev-val tabular-nums"
                        :style="{ color: ev.isInflow ? '#00897B' : '#E65100' }"
                      >
                        {{ ev.isInflow ? '+' : '-' }}{{ formatQty(Math.abs(ev.deltaQty)) }}
                        <span class="wh-tl-ev-unit">{{ unitLabel }}</span>
                      </span>
                    </div>

                    <!-- Boxes Delta -->
                    <div class="wh-tl-ev-cell">
                      <span class="wh-tl-ev-lbl">{{ tLabel('boxes', 'Boxes') }}</span>
                      <span
                        v-if="ev.deltaBoxes !== 0"
                        class="wh-tl-ev-val tabular-nums"
                        :style="{ color: ev.isInflow ? '#00897B' : '#E65100' }"
                      >
                        {{ ev.isInflow ? '+' : '-' }}{{ formatInteger(Math.abs(ev.deltaBoxes)) }}
                      </span>
                      <span v-else class="wh-tl-ev-val text-medium-emphasis">-</span>
                    </div>

                    <!-- Unit Price -->
                    <div class="wh-tl-ev-cell">
                      <span class="wh-tl-ev-lbl">{{ tLabel('unit_price', 'Unit Price') }}</span>
                      <span class="wh-tl-ev-val tabular-nums">
                        {{ formatNumber(ev.unitPrice) }}
                        <span class="wh-tl-ev-unit">{{ currency }}</span>
                      </span>
                    </div>

                    <!-- Line Total Price -->
                    <div class="wh-tl-ev-cell">
                      <span class="wh-tl-ev-lbl">{{ tLabel('total_price', 'Line Total') }}</span>
                      <span class="wh-tl-ev-val tabular-nums" style="color: #059669;">
                        {{ formatCurrency(ev.linePrice) }}
                      </span>
                    </div>

                    <!-- Visual Remaining After Step Pill + Mini Progress Bar -->
                    <div class="wh-tl-ev-cell wh-tl-ev-cell--rem">
                      <div class="wh-tl-step-rem-pill rounded-xl px-3 py-2">
                        <div class="d-flex align-center justify-space-between ga-2 mb-1">
                          <span class="wh-tl-ev-lbl">
                            {{ tLabel('wh_timeline_step_remaining', 'Remaining after step') }}
                          </span>
                          <span class="text-caption font-weight-bold tabular-nums" style="color: #a21ee5;">
                            {{ ev.stepRemainingPct }}%
                          </span>
                        </div>
                        <div class="d-flex flex-column ga-1">
                          <span class="wh-tl-ev-val font-weight-bold text-no-wrap tabular-nums" style="color: #a21ee5;">
                            {{ formatQty(ev.runningQty) }}
                            <span class="wh-tl-ev-unit">{{ unitLabel }}</span>
                          </span>
                          <span
                            v-if="ev.runningBoxes !== null"
                            class="text-caption text-medium-emphasis text-no-wrap tabular-nums"
                          >
                            ({{ formatInteger(ev.runningBoxes) }} {{ tLabel('boxes', 'Boxes') }})
                          </span>
                        </div>
                        <v-progress-linear
                          :model-value="ev.stepRemainingPct"
                          color="#a21ee5"
                          height="4"
                          rounded
                          class="mt-2"
                        />
                      </div>
                    </div>
                  </div>
                </v-card>
              </div>
            </div>
          </template>
        </div>
      </v-card-text>

      <v-divider />

      <!-- Unified Footer -->
      <v-card-actions class="px-5 px-sm-6 py-4 bg-surface d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center ga-2 text-caption text-medium-emphasis">
          <v-chip
            size="small"
            color="#a21ee5"
            variant="tonal"
            class="font-weight-bold tabular-nums"
          >
            {{ formatInteger(filteredEvents.length) }}
            <span v-if="filteredEvents.length !== normalizedEvents.length" class="ml-1 opacity-75">
              / {{ formatInteger(normalizedEvents.length) }}
            </span>
            <span class="ml-1">{{ tLabel('wh_timeline_events_count', 'movements') }}</span>
          </v-chip>
        </div>

        <div class="d-flex align-center ga-3 flex-wrap ml-auto">
          <v-btn
            v-if="canQuickTransfer"
            variant="tonal"
            color="#a21ee5"
            rounded="pill"
            prepend-icon="mdi-swap-horizontal"
            class="font-weight-bold text-none px-5"
            @click="handleQuickTransfer"
          >
            {{ tLabel('quick_transfer_title', 'Quick Transfer') }}
          </v-btn>

          <v-btn
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            class="font-weight-bold text-none px-5"
            @click="close"
          >
            {{ tLabel('close', 'Close') }}
          </v-btn>
        </div>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';

defineOptions({ name: 'WarehouseBalanceTimelineDialog' });

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  balance: {
    type: Object,
    default: null,
  },
  scope: {
    type: String,
    default: 'company',
  },
  filters: {
    type: Object,
    default: () => ({}),
  },
  refreshVersion: {
    type: Number,
    default: 0,
  },
});

const emit = defineEmits(['update:modelValue', 'quick-transfer']);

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
  getWapBadgeMeta,
  exportRowsToCsv,
} = useWarehouseFormatters();

const loading = ref(false);
const loadError = ref('');
const timelineData = ref(null);
const directionFilter = ref('all');
const searchQuery = ref('');
let activeController = null;
let pillResizeTimer = null;

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val),
});

const targetBalanceId = computed(
  () => props.balance?.id ?? props.balance?.balance_id ?? props.balance?.warehouse_balance_id ?? null
);

const hasActiveRange = computed(() => Boolean(props.filters?.date_start || props.filters?.date_end));

const effectiveBalance = computed(() => {
  const td = timelineData.value || {};
  const bal = props.balance || {};
  const id = td.balance_id ?? bal.id ?? bal.balance_id ?? bal.warehouse_balance_id ?? null;
  const remainingQty = Number(td.remaining_qty ?? bal.remaining_qty ?? bal.remaining_weight ?? 0);
  const remainingBoxes = Number(td.remaining_boxes ?? bal.remaining_boxes ?? bal.package_count ?? 0);

  return {
    ...bal,
    id,
    balance_id: id,
    warehouse_id: td.warehouse_id ?? bal.warehouse_id ?? null,
    warehouse_name: td.warehouse_name || bal.warehouse_name || '',
    article_name: td.article_name || bal.article_name || bal.name || '',
    stockable_type: td.stockable_type || bal.stockable_type || '',
    stockable_id: td.stockable_id ?? bal.stockable_id ?? null,
    lot_number: td.lot_number || bal.lot_number || bal.reception_tracking_number || '',
    unit: td.unit || bal.unit || '',
    initial_qty: Number(td.initial_qty ?? bal.initial_qty ?? 0),
    initial_boxes: Number(td.initial_boxes ?? bal.initial_boxes ?? 0),
    remaining_qty: remainingQty,
    remaining_weight: remainingQty,
    remaining_boxes: remainingBoxes,
    effective_wap: Number(td.effective_wap ?? bal.effective_wap ?? bal.unit_price ?? 0),
    configured_wap: td.configured_wap ?? bal.configured_wap ?? null,
    is_wap_configured: Boolean(td.is_wap_configured ?? bal.is_wap_configured),
    wap_source: td.wap_source || bal.wap_source || 'historical',
    wap_scope: td.wap_scope || bal.wap_scope || 'historical',
    total_valuation: Number(td.total_valuation ?? bal.total_valuation ?? 0),
    client_name: td.client_name || bal.client_name || '',
    supplier_name: td.supplier_name || bal.supplier_name || '',
    partner_name: td.partner_name || bal.partner_name || bal.client_name || bal.supplier_name || '',
  };
});

const isUnits = computed(() => {
  const rawUnit = effectiveBalance.value.unit;
  const sType = String(effectiveBalance.value.stockable_type || '');
  return props.scope === 'packaging' || rawUnit === 'units' || sType.includes('PackageType');
});

const unitLabel = computed(() =>
  isUnits.value ? tLabel('wh_units_label', 'units') : 'Kg'
);

function formatQty(val) {
  return isUnits.value ? formatInteger(val) : formatNumber(val);
}

const wapMeta = computed(() => getWapBadgeMeta(effectiveBalance.value));

const normalizedEvents = computed(() => {
  const rawList =
    timelineData.value?.timeline ||
    timelineData.value?.events ||
    timelineData.value?.operations ||
    [];

  if (!Array.isArray(rawList)) return [];

  const initialQtyBase = Number(
    timelineData.value?.initial_qty ?? props.balance?.initial_qty ?? 0
  );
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
    const pctBase = initialQtyBase > 0 ? initialQtyBase : Math.max(runningQty, 0);
    const stepRemainingPct =
      pctBase > 0 ? Math.max(0, Math.min(100, Math.round((runningQty / pctBase) * 100))) : 0;

    return {
      uid: ev.uid || `${ev.id || idx}-${ev.direction || dir}`,
      isInitialEntry: idx === 0 && isInflow,
      date: ev.date,
      isInflow,
      direction: isInflow ? 'in' : 'out',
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
      stepRemainingPct,
    };
  });
});

const summary = computed(() => {
  const td = timelineData.value || {};
  const bal = effectiveBalance.value;
  const initialQty = Number(td.initial_qty ?? bal.initial_qty ?? 0);
  const initialBoxes = Number(td.initial_boxes ?? bal.initial_boxes ?? 0);
  const remainingQty = Number(td.remaining_qty ?? bal.remaining_qty ?? 0);
  const remainingBoxes = Number(td.remaining_boxes ?? bal.remaining_boxes ?? 0);
  const outflowSum = normalizedEvents.value
    .filter((e) => !e.isInflow)
    .reduce((acc, e) => acc + Math.abs(e.deltaQty), 0);
  const totalOutflows =
    normalizedEvents.value.length > 0
      ? outflowSum
      : Number(td.total_out_qty ?? bal.exited_qty ?? Math.max(0, initialQty - remainingQty));
  const effectiveWap = Number(td.effective_wap ?? td.configured_wap ?? bal.effective_wap ?? 0);
  const totalValuation = Number(
    td.total_valuation ?? bal.total_valuation ?? remainingQty * effectiveWap
  );

  const firstPartner = normalizedEvents.value.find(
    (e) => e.partnerLabel && e.partnerLabel !== '-'
  )?.partnerLabel;

  return {
    lotNumber: bal.lot_number || `#${bal.id || '-'}`,
    articleName: bal.article_name || '',
    warehouseName: bal.warehouse_name || '',
    partnerName: bal.partner_name || firstPartner || '',
    entryDate: td.date || bal.date || '',
    initialQty,
    initialBoxes,
    totalOutflows,
    remainingQty,
    remainingBoxes,
    effectiveWap,
    totalValuation,
    isWapConfigured: Boolean(td.is_wap_configured ?? bal.is_wap_configured),
  };
});

const remainingFillPct = computed(() => {
  const init = summary.value.initialQty;
  const rem = summary.value.remainingQty;
  if (init <= 0) return rem > 0 ? 100 : 0;
  return Math.max(0, Math.min(100, Math.round((rem / init) * 100)));
});

const outflowCount = computed(
  () => normalizedEvents.value.filter((e) => !e.isInflow).length
);

const directionToggleItems = computed(() => [
  {
    value: 'all',
    label: tLabel('wh_direction_all', 'All Movements'),
    icon: 'mdi-swap-vertical',
  },
  {
    value: 'in',
    label: tLabel('wh_direction_in', 'Inbound Only'),
    icon: 'mdi-arrow-down-bold',
  },
  {
    value: 'out',
    label: tLabel('wh_direction_out', 'Outbound Only'),
    icon: 'mdi-arrow-up-bold',
  },
]);

const filteredEvents = computed(() => {
  let list = normalizedEvents.value;
  if (directionFilter.value === 'in') {
    list = list.filter((e) => e.isInflow);
  } else if (directionFilter.value === 'out') {
    list = list.filter((e) => !e.isInflow);
  }

  const q = String(searchQuery.value || '').trim().toLowerCase();
  if (q) {
    list = list.filter((e) => {
      const voucherText = formatVoucherText(e).toLowerCase();
      const partner = String(e.partnerLabel || '').toLowerCase();
      const dateTxt = String(e.date || '').toLowerCase();
      const formattedDate = String(formatDate(e.date) || '').toLowerCase();
      return (
        voucherText.includes(q) ||
        partner.includes(q) ||
        dateTxt.includes(q) ||
        formattedDate.includes(q) ||
        String(e.sourceId || '').includes(q)
      );
    });
  }
  return list;
});

const canQuickTransfer = computed(
  () => Number(effectiveBalance.value?.remaining_qty || 0) > 0 && props.scope !== 'packaging'
);

function sourceIcon(sourceType) {
  if (!sourceType) return 'mdi-swap-horizontal';
  if (sourceType.includes('Shipping')) return 'mdi-truck-fast-outline';
  if (sourceType.includes('Production')) return 'mdi-cogs';
  if (sourceType.includes('Charge')) return 'mdi-fish';
  if (sourceType.includes('Transfer')) return 'mdi-swap-horizontal';
  if (sourceType.includes('Inventory')) return 'mdi-clipboard-check-outline';
  return 'mdi-file-document-outline';
}

function formatVoucherText(ev) {
  const lbl = srcLabel(ev?.sourceType);
  if (ev?.sourceId) {
    return `${lbl} #${ev.sourceId}`;
  }
  return lbl;
}

function resetLocalToolbar() {
  directionFilter.value = 'all';
  searchQuery.value = '';
}

function close() {
  dialogOpen.value = false;
}

function handleQuickTransfer() {
  emit('quick-transfer', {
    ...effectiveBalance.value,
    remaining_weight: effectiveBalance.value.remaining_qty,
  });
  close();
}

function exportCsv() {
  if (!filteredEvents.value.length) return;
  const headers = [
    tLabel('date', 'Date'),
    tLabel('direction', 'Direction'),
    tLabel('source', 'Source'),
    tLabel('partner', 'Partner'),
    `${tLabel('quantity', 'Qty Delta')} (${unitLabel.value})`,
    tLabel('boxes', 'Boxes'),
    `${tLabel('unit_price', 'Unit Price')} (${currency.value})`,
    `${tLabel('total_price', 'Line Total')} (${currency.value})`,
    `${tLabel('wh_timeline_step_remaining', 'Remaining after step')} (${unitLabel.value})`,
    tLabel('boxes', 'Remaining Boxes'),
  ];

  const rows = filteredEvents.value.map((ev) => [
    formatDate(ev.date),
    ev.isInitialEntry
      ? tLabel('wh_timeline_initial_entry', 'Initial Entry')
      : (ev.isInflow ? tLabel('direction_inflow', 'INFLOW') : tLabel('direction_outflow', 'OUTFLOW')),
    formatVoucherText(ev),
    ev.partnerLabel || '-',
    `${ev.isInflow ? '+' : '-'}${Math.abs(ev.deltaQty)}`,
    ev.deltaBoxes !== 0 ? `${ev.isInflow ? '+' : '-'}${Math.abs(ev.deltaBoxes)}` : '0',
    ev.unitPrice,
    ev.linePrice,
    ev.runningQty,
    ev.runningBoxes ?? '',
  ]);

  const safeLot = String(summary.value.lotNumber || 'balance').replace(/[^a-zA-Z0-9_-]/g, '_');
  exportRowsToCsv({
    headers,
    rows,
    filename: `Balance_Timeline_${safeLot}.csv`,
  });
}

async function fetchTimeline() {
  const balanceId = targetBalanceId.value;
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
        date_start: props.filters?.date_start || undefined,
        date_end: props.filters?.date_end || undefined,
        valuation_mode: props.filters?.valuation_mode || 'auto',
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
  () => [props.modelValue, targetBalanceId.value, props.refreshVersion],
  ([open, id], prevVal = []) => {
    const [prevOpen, prevId] = Array.isArray(prevVal) ? prevVal : [];
    if (!open) {
      if (pillResizeTimer) {
        clearTimeout(pillResizeTimer);
        pillResizeTimer = null;
      }
      if (activeController) {
        activeController.abort();
      }
      return;
    }
    if (open && !prevOpen) {
      resetLocalToolbar();
      if (id !== prevId) {
        timelineData.value = null;
      }
      if (pillResizeTimer) {
        clearTimeout(pillResizeTimer);
      }
      pillResizeTimer = setTimeout(() => {
        window.dispatchEvent(new Event('resize'));
      }, 180);
    }
    if (id) {
      fetchTimeline();
    }
  },
  { immediate: true }
);

onBeforeUnmount(() => {
  if (pillResizeTimer) {
    clearTimeout(pillResizeTimer);
    pillResizeTimer = null;
  }
  if (activeController) {
    activeController.abort();
  }
});
</script>

<style scoped>
.wh-tl-dialog-card {
  background: rgb(var(--v-theme-surface));
}

.wh-tl-hero-icon {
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

.wh-tl-header-sub {
  opacity: 0.94;
}

.wh-tl-header-chip,
.wh-tl-partner-chip {
  border-color: rgba(255, 255, 255, 0.4) !important;
}

.wh-tl-scroll-body {
  max-height: 76vh;
}

.wh-tl-body-stack {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

/* 5-Metric Summary Grid */
.wh-tl-metrics-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 12px;
}

@media (max-width: 1024px) {
  .wh-tl-metrics-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .wh-tl-metrics-grid {
    grid-template-columns: repeat(1, minmax(0, 1fr));
  }
}

.wh-tl-metric-card {
  min-width: 0;
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
  transition: transform 0.16s ease, box-shadow 0.16s ease;
}

.wh-tl-metric-card--in {
  border-top: 3px solid #00897B !important;
}

.wh-tl-metric-card--out {
  border-top: 3px solid #E65100 !important;
}

.wh-tl-metric-card--rem {
  border-top: 3px solid #a21ee5 !important;
}

.wh-tl-metric-card--wap {
  border-top: 3px solid #9742f5 !important;
}

.wh-tl-metric-card--val {
  border-top: 3px solid #059669 !important;
}

.wh-tl-metric-lbl {
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  opacity: 0.72;
}

.wh-tl-metric-val {
  font-size: 1.08rem;
  font-weight: 800;
  line-height: 1.25;
  white-space: nowrap;
}

.wh-tl-metric-unit {
  font-size: 0.72rem;
  font-weight: 600;
  opacity: 0.8;
}

.wh-tl-metric-sub {
  font-size: 0.72rem !important;
  line-height: 1.25;
}

/* Toolbar */
.wh-tl-toggle-wrap {
  max-width: 100%;
}

.wh-tl-search-input {
  min-width: 210px;
  max-width: 280px;
}

@media (max-width: 640px) {
  .wh-tl-search-input {
    max-width: 100%;
    width: 100%;
  }
}

.wh-tl-range-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #a21ee5;
  box-shadow: 0 0 0 2px rgba(162, 30, 229, 0.25);
  display: inline-block;
  flex-shrink: 0;
}

/* Connected Vertical Timeline */
.wh-tl-feed {
  position: relative;
  display: flex;
  flex-direction: column;
}

.wh-tl-feed::before {
  content: '';
  position: absolute;
  left: 15px;
  top: 16px;
  bottom: 16px;
  width: 2px;
  background: linear-gradient(180deg, #00897B 0%, rgba(100, 116, 139, 0.28) 50%, #a21ee5 100%);
  border-radius: 9999px;
}

.wh-dark-root .wh-tl-feed::before {
  background: linear-gradient(180deg, #26A69A 0%, rgba(148, 163, 184, 0.28) 50%, #c084fc 100%);
}

.wh-tl-step {
  position: relative;
  display: flex;
  align-items: flex-start;
  gap: 16px;
}

.wh-tl-node-col {
  width: 32px;
  padding-top: 14px;
  display: flex;
  justify-content: center;
  flex-shrink: 0;
  position: relative;
  z-index: 2;
}

.wh-tl-node-circle {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 2px solid rgb(var(--v-theme-surface));
}

.wh-tl-node-circle--in {
  background: #00897B;
  box-shadow: 0 0 0 4px rgba(0, 137, 123, 0.16);
}

.wh-tl-node-circle--out {
  background: #E65100;
  box-shadow: 0 0 0 4px rgba(230, 81, 0, 0.16);
}

.wh-tl-node-circle--skel {
  background: rgba(15, 23, 42, 0.14);
}

.wh-dark-root .wh-tl-node-circle--skel {
  background: rgba(255, 255, 255, 0.14);
}

.wh-tl-event-card {
  flex: 1 1 auto;
  min-width: 0;
  background: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
  transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.wh-tl-event-card--in {
  border-left: 3px solid #00897B !important;
}

.wh-tl-event-card--out {
  border-left: 3px solid #E65100 !important;
}

.wh-tl-event-card--in-range {
  background: rgba(162, 30, 229, 0.035);
  border-color: rgba(162, 30, 229, 0.35) !important;
  box-shadow: 0 4px 16px -6px rgba(162, 30, 229, 0.18);
}

.wh-dark-root .wh-tl-event-card--in-range {
  background: rgba(162, 30, 229, 0.09);
}

.wh-tl-ev-metrics {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr)) minmax(195px, 1.45fr);
  gap: 12px;
  align-items: center;
}

@media (max-width: 900px) {
  .wh-tl-ev-metrics {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .wh-tl-ev-cell--rem {
    grid-column: span 2;
  }
}

@media (max-width: 520px) {
  .wh-tl-ev-metrics {
    grid-template-columns: repeat(1, minmax(0, 1fr));
  }
  .wh-tl-ev-cell--rem {
    grid-column: span 1;
  }
}

.wh-tl-ev-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.wh-tl-ev-lbl {
  font-size: 0.68rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  opacity: 0.68;
}

.wh-tl-ev-val {
  font-size: 0.9rem;
  font-weight: 800;
  line-height: 1.25;
}

.wh-tl-ev-unit {
  font-size: 0.72rem;
  font-weight: 600;
  opacity: 0.78;
}

.wh-tl-step-rem-pill {
  min-width: 195px;
  background: rgba(162, 30, 229, 0.06);
  border: 1px solid rgba(162, 30, 229, 0.22);
}

.wh-dark-root .wh-tl-step-rem-pill {
  background: rgba(162, 30, 229, 0.13);
  border-color: rgba(192, 132, 252, 0.28);
}

.wh-tl-empty {
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.wh-tl-empty-ring {
  width: 60px;
  height: 60px;
  background: rgba(162, 30, 229, 0.1);
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

/* Theme-Adaptive .skel-bone Shimmer */
.skel-bone {
  position: relative;
  overflow: hidden;
  border-radius: 8px;
  background: rgba(15, 23, 42, 0.08);
}

.wh-dark-root .skel-bone {
  background: rgba(255, 255, 255, 0.08);
}

.skel-bone::after {
  content: '';
  position: absolute;
  inset: 0;
  transform: translateX(-100%);
  background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.45), transparent);
  animation: whTlSkelShimmer 1.4s infinite;
}

.wh-dark-root .skel-bone::after {
  background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.1), transparent);
}

@keyframes whTlSkelShimmer {
  100% {
    transform: translateX(100%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .skel-bone::after {
    animation: none !important;
  }
}

.skel-m-label {
  width: 62%;
  height: 11px;
}

.skel-m-val {
  width: 82%;
  height: 22px;
}

.skel-m-sub {
  width: 54%;
  height: 11px;
}

.skel-toolbar-pill {
  width: 280px;
  height: 34px;
  border-radius: 9999px;
}

.skel-toolbar-search {
  width: 220px;
  height: 36px;
  border-radius: 9999px;
}

.skel-toolbar-btn {
  width: 116px;
  height: 34px;
  border-radius: 9999px;
}

.skel-chip {
  width: 96px;
  height: 24px;
  border-radius: 9999px;
}

.skel-chip-lg {
  width: 136px;
  height: 24px;
  border-radius: 9999px;
}

.skel-ev-cell {
  height: 38px;
  border-radius: 10px;
}
</style>
