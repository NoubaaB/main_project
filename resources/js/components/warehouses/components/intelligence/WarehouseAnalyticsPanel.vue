<template>
  <div class="wh-analytics-root">
    <!-- Analytics Filters Toolbar (AddCharge Styling) -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <!-- Quick Period Presets -->
        <v-col cols="12" lg="4">
          <div class="d-flex align-center ga-2 flex-wrap">
            <v-chip
              v-for="preset in periodPresets"
              :key="preset.value"
              size="small"
              :color="activePreset === preset.value ? '#a21ee5' : undefined"
              :variant="activePreset === preset.value ? 'flat' : 'outlined'"
              class="cursor-pointer font-weight-bold"
              @click="applyPreset(preset.value)"
            >
              {{ preset.label }}
            </v-chip>

            <!-- Custom VCalendar Range Picker -->
            <v-menu v-model="dateMenuOpen" :close-on-content-click="false" location="bottom">
              <template #activator="{ props: menuProps }">
                <v-btn
                  v-bind="menuProps"
                  size="small"
                  variant="outlined"
                  rounded="pill"
                  :color="activePreset === 'custom' ? '#a21ee5' : undefined"
                  class="text-none font-weight-bold"
                >
                  <v-icon start size="15">mdi-calendar-range</v-icon>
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
                  @update:modelValue="onCalendarRangePicked"
                />
              </v-card>
            </v-menu>
          </div>
        </v-col>

        <!-- Granularity -->
        <v-col cols="12" sm="4" md="3" lg="2">
          <v-select
            v-model="granularity"
            :items="granularityOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-chart-timeline-variant"
            :label="tLabel('granularity', 'Granularity')"
            @update:modelValue="fetchAnalytics(true)"
          />
        </v-col>

        <!-- Stock Regime -->
        <v-col cols="12" sm="4" md="3" lg="2">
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
            @update:modelValue="fetchAnalytics(true)"
          />
        </v-col>

        <!-- Chamber Multi-Select -->
        <v-col cols="12" sm="4" md="4" lg="3">
          <v-autocomplete
            v-model="localWarehouseIds"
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
            @update:modelValue="onWarehousesChange"
          />
        </v-col>

        <!-- CSV Export -->
        <v-col cols="12" lg="1" class="d-flex justify-end">
          <v-btn
            size="small"
            variant="tonal"
            color="#00897B"
            rounded="pill"
            :disabled="!analytics"
            class="text-none font-weight-bold"
            @click="exportCsv"
          >
            <v-icon start size="16">mdi-file-delimited-outline</v-icon>
            {{ tLabel('export_csv', 'CSV') }}
          </v-btn>
        </v-col>
      </v-row>
    </v-card>

    <!-- Zero-CLS Skeletons while loading first time -->
    <template v-if="loading && !analytics">
      <!-- 1. 4 Executive KPI Cards -->
      <WarehouseWorkspaceSkeleton variant="kpi-strip" :count="4" class="mb-3" />

      <!-- 2. FEFO Aging Distribution Strip -->
      <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <v-skeleton-loader type="text" width="180" height="16" class="app-skel-cell" />
          <v-skeleton-loader type="text" width="140" height="12" class="app-skel-cell" />
        </div>
        <v-row dense>
          <v-col
            v-for="(accent, bIdx) in ['#00897B', '#1565C0', '#F9A825', '#C62828']"
            :key="'fefo-skel-' + bIdx"
            cols="6"
            sm="3"
          >
            <div class="pa-3 rounded-xl border h-100" :style="{ borderLeft: '4px solid ' + accent }">
              <v-skeleton-loader type="text" width="62%" height="12" class="app-skel-cell mb-1" />
              <v-skeleton-loader type="text" width="76%" height="16" class="app-skel-cell mb-1" />
              <v-skeleton-loader type="text" width="54%" height="11" class="app-skel-cell" />
            </div>
          </v-col>
        </v-row>
      </v-card>

      <!-- 3. Primary Charts Row (8 / 4 Split, 320px) -->
      <v-row dense class="mb-3">
        <v-col cols="12" lg="8">
          <v-card class="pa-3 pa-md-4 rounded-2xl border bg-surface h-100" elevation="0">
            <v-skeleton-loader type="heading" width="240" height="18" class="app-skel-cell mb-3" />
            <v-skeleton-loader type="image" height="320" class="rounded-xl app-skel-transparent wh-analytics-skel-img" />
          </v-card>
        </v-col>
        <v-col cols="12" lg="4">
          <v-card class="pa-3 pa-md-4 rounded-2xl border bg-surface h-100" elevation="0">
            <v-skeleton-loader type="heading" width="190" height="18" class="app-skel-cell mb-3" />
            <v-skeleton-loader type="image" height="320" class="rounded-xl app-skel-transparent wh-analytics-skel-img" />
          </v-card>
        </v-col>
      </v-row>

      <!-- 4. Secondary Charts Row (6 / 6 Split, 300px) -->
      <v-row dense class="mb-3">
        <v-col v-for="sc in 2" :key="'sec-chart-skel-' + sc" cols="12" lg="6">
          <v-card class="pa-3 pa-md-4 rounded-2xl border bg-surface h-100" elevation="0">
            <v-skeleton-loader type="heading" width="210" height="18" class="app-skel-cell mb-3" />
            <v-skeleton-loader type="image" height="300" class="rounded-xl app-skel-transparent wh-analytics-skel-img" />
          </v-card>
        </v-col>
      </v-row>

      <!-- 5. 3-Column Bottom Tables (Suppliers, Clients, Active Lots) -->
      <v-row dense>
        <v-col v-for="tb in 3" :key="'bot-tbl-skel-' + tb" cols="12" md="4">
          <v-card class="pa-3 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="d-flex align-center ga-2 mb-2">
              <div class="skel-bone skel-circle flex-shrink-0" style="width: 18px; height: 18px;"></div>
              <v-skeleton-loader type="text" width="136" height="15" class="app-skel-cell" />
            </div>
            <v-table density="compact">
              <tbody>
                <tr v-for="r in 5" :key="'bot-tbl-row-' + tb + '-' + r" class="app-skeleton-table-row">
                  <td>
                    <v-skeleton-loader type="text" width="70%" height="12" class="app-skel-cell" />
                  </td>
                  <td class="text-right">
                    <v-skeleton-loader type="text" width="68" height="12" class="app-skel-cell ml-auto" />
                  </td>
                </tr>
              </tbody>
            </v-table>
          </v-card>
        </v-col>
      </v-row>
    </template>

    <!-- Error State -->
    <v-alert v-else-if="loadError" type="error" variant="tonal" rounded="xl" class="mb-3">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ loadError }}</span>
        <v-btn size="small" color="error" variant="flat" @click="fetchAnalytics(true)">
          {{ tLabel('refresh', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Loaded Analytics Suite -->
    <template v-else-if="analytics">
      <!-- 4 Executive Analytics KPI Cards -->
      <v-row dense class="mb-3">
        <v-col cols="12" sm="6" lg="3">
          <v-card class="pa-4 rounded-2xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #00897B !important;">
            <div class="text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('total_inflows', 'Total Inflows') }}
            </div>
            <div class="text-h6 font-weight-bold tabular-nums mt-1" style="color: #00897B;">
              +{{ formatWeight(analytics.summary?.in_weight) }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ formatInteger(analytics.summary?.in_boxes) }} {{ tLabel('boxes', 'Boxes') }}
              • {{ formatCurrency(analytics.summary?.in_valuation) }}
            </div>
          </v-card>
        </v-col>

        <v-col cols="12" sm="6" lg="3">
          <v-card class="pa-4 rounded-2xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #E65100 !important;">
            <div class="text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('total_outflows', 'Total Outflows') }}
            </div>
            <div class="text-h6 font-weight-bold tabular-nums mt-1" style="color: #E65100;">
              -{{ formatWeight(analytics.summary?.out_weight) }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ formatInteger(analytics.summary?.out_boxes) }} {{ tLabel('boxes', 'Boxes') }}
              • {{ formatCurrency(analytics.summary?.out_valuation) }}
            </div>
          </v-card>
        </v-col>

        <v-col cols="12" sm="6" lg="3">
          <v-card class="pa-4 rounded-2xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #a21ee5 !important;">
            <div class="text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('net_stock_balance', 'Net Balance') }}
            </div>
            <div class="text-h6 font-weight-bold tabular-nums mt-1" style="color: #a21ee5;">
              {{ formatWeight(analytics.summary?.net_weight) }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ formatInteger(analytics.summary?.movements_count) }} {{ tLabel('movements', 'Movements') }}
              • {{ formatInteger(analytics.summary?.active_lots_count) }} {{ tLabel('lots', 'Lots') }}
            </div>
          </v-card>
        </v-col>

        <v-col cols="12" sm="6" lg="3">
          <v-card class="pa-4 rounded-2xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #1565C0 !important;">
            <div class="text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('destocking_rate', 'Destocking Rate') }}
            </div>
            <div class="text-h6 font-weight-bold tabular-nums mt-1" style="color: #1565C0;">
              {{ formatNumber(destockingRatePct, 1) }}%
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ tLabel('avg_days_in_stock', 'Avg Age') }}: {{ formatNumber(analytics.aging?.avg_age_days || 0, 1) }} {{ tLabel('days_short', 'd') }}
            </div>
          </v-card>
        </v-col>
      </v-row>

      <!-- Aging Distribution Strip -->
      <v-card v-if="agingBucketsList.length" class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <span class="text-subtitle-2 font-weight-bold">
            {{ tLabel('fefo_aging_distribution', 'FEFO Aging Buckets') }}
          </span>
          <span class="text-caption text-medium-emphasis tabular-nums">
            {{ formatInteger(analytics.aging?.total_lots) }} {{ tLabel('lots', 'Lots') }} • {{ formatWeight(analytics.aging?.total_weight) }}
          </span>
        </div>
        <v-row dense>
          <v-col v-for="bucket in agingBucketsList" :key="bucket.key" cols="6" sm="3">
            <div class="pa-3 rounded-xl border h-100" :style="{ borderLeft: '4px solid ' + bucket.color }">
              <div class="text-caption font-weight-bold" :style="{ color: bucket.color }">{{ bucket.label }}</div>
              <div class="text-subtitle-2 font-weight-bold tabular-nums mt-1">
                {{ formatWeight(bucket.weight) }}
              </div>
              <div class="text-caption text-medium-emphasis tabular-nums">
                {{ formatInteger(bucket.lots) }} {{ tLabel('lots', 'Lots') }} ({{ formatNumber(bucket.pct, 1) }}%)
              </div>
            </div>
          </v-col>
        </v-row>
      </v-card>

      <!-- Primary Charts Row -->
      <v-row dense class="mb-3">
        <v-col cols="12" lg="8">
          <v-card class="pa-3 pa-md-4 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <span class="text-subtitle-2 font-weight-bold">
                {{ tLabel('inflows_vs_outflows_timeline', 'Inflows vs Outflows & Cumulative Balance') }}
              </span>
              <v-progress-circular v-if="loading" indeterminate size="16" width="2" color="#a21ee5" />
            </div>
            <Suspense>
              <LazyApexChart
                type="line"
                height="320"
                :options="timelineChartOptions"
                :series="timelineChartSeries"
              />
              <template #fallback>
                <v-skeleton-loader type="image" height="320" class="rounded-xl app-skel-transparent wh-analytics-skel-img" />
              </template>
            </Suspense>
          </v-card>
        </v-col>

        <v-col cols="12" lg="4">
          <v-card class="pa-3 pa-md-4 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="text-subtitle-2 font-weight-bold mb-2">
              {{ tLabel('article_families_mix', 'Stock Families Breakdown') }}
            </div>
            <Suspense>
              <LazyApexChart
                type="donut"
                height="320"
                :options="familiesChartOptions"
                :series="familiesChartSeries"
              />
              <template #fallback>
                <v-skeleton-loader type="image" height="320" class="rounded-xl app-skel-transparent wh-analytics-skel-img" />
              </template>
            </Suspense>
          </v-card>
        </v-col>
      </v-row>

      <!-- Secondary Charts Row -->
      <v-row dense class="mb-3">
        <v-col cols="12" lg="6">
          <v-card class="pa-3 pa-md-4 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="text-subtitle-2 font-weight-bold mb-2">
              {{ tLabel('top_species_volume', 'Top Species Flow Volume (Kg)') }}
            </div>
            <Suspense>
              <LazyApexChart
                type="bar"
                height="300"
                :options="speciesChartOptions"
                :series="speciesChartSeries"
              />
              <template #fallback>
                <v-skeleton-loader type="image" height="300" class="rounded-xl app-skel-transparent wh-analytics-skel-img" />
              </template>
            </Suspense>
          </v-card>
        </v-col>

        <v-col cols="12" lg="6">
          <v-card class="pa-3 pa-md-4 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="text-subtitle-2 font-weight-bold mb-2">
              {{ tLabel('chamber_utilization_activity', 'Chamber Utilization & Activity (Kg)') }}
            </div>
            <Suspense>
              <LazyApexChart
                type="bar"
                height="300"
                :options="chambersChartOptions"
                :series="chambersChartSeries"
              />
              <template #fallback>
                <v-skeleton-loader type="image" height="300" class="rounded-xl app-skel-transparent wh-analytics-skel-img" />
              </template>
            </Suspense>
          </v-card>
        </v-col>
      </v-row>

      <!-- Suppliers, Clients & Top Tracking Numbers Tables -->
      <v-row dense>
        <v-col cols="12" md="4">
          <v-card class="pa-3 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center ga-2" style="color: #E65100;">
              <v-icon size="18" color="#E65100">mdi-truck-delivery-outline</v-icon>
              {{ tLabel('top_suppliers', 'Top Suppliers') }}
            </div>
            <v-table density="compact">
              <tbody>
                <tr v-for="sup in normalizedSuppliers.slice(0, 6)" :key="sup.partner_name">
                  <td class="text-caption font-weight-medium text-truncate" style="max-width: 150px;">{{ sup.partner_name }}</td>
                  <td class="text-caption text-right font-weight-bold tabular-nums" style="color: #00897B;">
                    {{ formatWeight(sup.total_weight) }}
                  </td>
                </tr>
                <tr v-if="!normalizedSuppliers.length">
                  <td colspan="2" class="text-caption text-medium-emphasis text-center py-4">{{ tLabel('no_data', 'No data') }}</td>
                </tr>
              </tbody>
            </v-table>
          </v-card>
        </v-col>

        <v-col cols="12" md="4">
          <v-card class="pa-3 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center ga-2" style="color: #00838F;">
              <v-icon size="18" color="#00838F">mdi-account-tie-outline</v-icon>
              {{ tLabel('top_clients', 'Top Clients') }}
            </div>
            <v-table density="compact">
              <tbody>
                <tr v-for="cli in normalizedClients.slice(0, 6)" :key="cli.partner_name">
                  <td class="text-caption font-weight-medium text-truncate" style="max-width: 150px;">{{ cli.partner_name }}</td>
                  <td class="text-caption text-right font-weight-bold tabular-nums" style="color: #00838F;">
                    {{ formatWeight(cli.total_weight) }}
                  </td>
                </tr>
                <tr v-if="!normalizedClients.length">
                  <td colspan="2" class="text-caption text-medium-emphasis text-center py-4">{{ tLabel('no_data', 'No data') }}</td>
                </tr>
              </tbody>
            </v-table>
          </v-card>
        </v-col>

        <v-col cols="12" md="4">
          <v-card class="pa-3 rounded-2xl border bg-surface h-100" elevation="0">
            <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center ga-2" style="color: #a21ee5;">
              <v-icon size="18" color="#a21ee5">mdi-barcode-scan</v-icon>
              {{ tLabel('top_tracking_numbers', 'Active Tracking Lots') }}
            </div>
            <v-table density="compact">
              <tbody>
                <tr
                  v-for="tr in (analytics.tracking_numbers || []).slice(0, 6)"
                  :key="tr.lot_number"
                  class="cursor-pointer"
                  @click="emit('inspect-tracking', tr.lot_number)"
                >
                  <td class="text-caption font-weight-bold" style="color: #a21ee5;">{{ tr.lot_number }}</td>
                  <td class="text-caption text-right tabular-nums" style="color: #00897B;">
                    {{ formatWeight(tr.net_weight ?? tr.in_weight) }}
                  </td>
                </tr>
                <tr v-if="!(analytics.tracking_numbers || []).length">
                  <td colspan="2" class="text-caption text-medium-emphasis text-center py-4">{{ tLabel('no_data', 'No data') }}</td>
                </tr>
              </tbody>
            </v-table>
          </v-card>
        </v-col>
      </v-row>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, defineAsyncComponent } from 'vue';
import axios from 'axios';
import moment from 'moment';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import { useWarehouseSync } from '../../composables/useWarehouseSync';
import { gqlGetWarehouseAnalytics, isCancelError } from '@/services/warehouseGraphql';

defineOptions({ name: 'WarehouseAnalyticsPanel' });

const LazyApexChart = defineAsyncComponent(() => import('vue3-apexcharts'));

const emit = defineEmits(['inspect-tracking']);

const filters = useWarehouseFilters();
const sync = useWarehouseSync();
const {
  tLabel,
  isDark,
  currency,
  formatNumber,
  formatInteger,
  formatWeight,
  formatCurrency,
  exportRowsToCsv,
} = useWarehouseFormatters();

const loading = ref(false);
const loadError = ref('');
const analytics = ref(null);

const activePreset = ref('30d');
const dateFrom = ref(moment().subtract(30, 'days').format('YYYY-MM-DD'));
const dateTo = ref(moment().format('YYYY-MM-DD'));
const dateMenuOpen = ref(false);
const dateRangeModel = ref({
  start: moment().subtract(30, 'days').toDate(),
  end: moment().toDate(),
});
const granularity = ref('daily');
const stockRegime = ref('all');
const localWarehouseIds = ref([...(filters.selectedWarehouseIds.value || [])]);

const periodPresets = computed(() => [
  { value: '7d', label: '7D' },
  { value: '30d', label: '30D' },
  { value: '90d', label: '90D' },
  { value: 'ytd', label: tLabel('year_to_date', 'YTD') },
]);

const granularityOptions = computed(() => [
  { value: 'daily', title: tLabel('daily', 'Daily') },
  { value: 'weekly', title: tLabel('weekly', 'Weekly') },
  { value: 'monthly', title: tLabel('monthly', 'Monthly') },
]);

const regimeOptions = computed(() => [
  { value: 'all', title: tLabel('all', 'All Regimes') },
  { value: 'company', title: tLabel('company_stock', 'Company') },
  { value: 'third_party', title: tLabel('client_chambers', 'Client Chambers') },
]);

const dateRangeLabel = computed(() => `${dateFrom.value} → ${dateTo.value}`);

const destockingRatePct = computed(() => {
  const r = analytics.value?.ratios || {};
  return Number(r.destocking_rate ?? r.turnover_ratio_weight ?? 0);
});

const agingBucketsList = computed(() => {
  const buckets = analytics.value?.aging?.buckets;
  if (!buckets) return [];
  const defs = [
    { key: 'fresh', defaultColor: '#00897B', fallbackLabel: tLabel('age_bucket_fresh', 'Fresh (≤ 30d)') },
    { key: 'optimal', defaultColor: '#1565C0', fallbackLabel: tLabel('age_bucket_normal', 'Normal (31-90d)') },
    { key: 'warning', defaultColor: '#F9A825', fallbackLabel: tLabel('age_bucket_watch', 'Watch (91-180d)') },
    { key: 'alert', defaultColor: '#C62828', fallbackLabel: tLabel('age_bucket_critical', 'Critical (> 180d)') },
  ];
  return defs
    .map((d) => {
      const raw = buckets[d.key];
      if (!raw) return null;
      return {
        key: d.key,
        label: raw.label || d.fallbackLabel,
        weight: Number(raw.weight || 0),
        lots: Number(raw.lots || 0),
        pct: Number(raw.pct || 0),
        color: raw.color || d.defaultColor,
      };
    })
    .filter(Boolean);
});

const normalizedTimeline = computed(() =>
  (analytics.value?.timeline || []).map((row) => ({
    label: row.date || row.label || '-',
    in_weight: Number(row.in_weight || 0),
    out_weight: Number(row.out_weight || 0),
    net_weight: Number(row.net_weight || 0),
    cumulative_net_weight: Number(row.cumulative_net_weight ?? row.net_weight ?? 0),
    in_boxes: Number(row.in_boxes || 0),
    out_boxes: Number(row.out_boxes || 0),
    in_valuation: Number(row.in_valuation || 0),
    out_valuation: Number(row.out_valuation || 0),
    movements_count: Number(row.movements_count || 0),
  }))
);

const normalizedSpecies = computed(() =>
  (analytics.value?.species || []).slice(0, 10).map((s) => ({
    name: s.article_name || s.name || '-',
    stockable_type: s.stockable_type || 'FishType',
    in_weight: Number(s.in_weight || 0),
    out_weight: Number(s.out_weight || 0),
    net_weight: Number(s.net_weight || 0),
    total_flow: Number(s.total_flow ?? s.weight ?? (Number(s.in_weight || 0) + Number(s.out_weight || 0))),
    total_boxes: Number(s.total_boxes || 0),
    share_pct: Number(s.share_pct || 0),
  }))
);

const normalizedFamilies = computed(() =>
  (analytics.value?.families || []).map((f) => ({
    label: f.label || f.stockable_type || '-',
    total_flow: Number(f.total_flow ?? f.in_weight ?? 0),
    color: f.color || '#a21ee5',
  }))
);

const normalizedChambers = computed(() =>
  (analytics.value?.chambers || []).slice(0, 12).map((c) => ({
    name: c.name || '-',
    in_weight: Number(c.in_weight || 0),
    out_weight: Number(c.out_weight || 0),
    current_stock: Number(c.current_stock ?? c.net_weight ?? 0),
    activity_pct: Number(c.activity_pct || 0),
  }))
);

const normalizedSuppliers = computed(() => {
  const p = analytics.value?.partners;
  if (Array.isArray(p)) return p;
  return p?.suppliers || [];
});

const normalizedClients = computed(() => {
  const p = analytics.value?.partners;
  return Array.isArray(p) ? [] : (p?.clients || []);
});

const baseChartTheme = computed(() => ({
  mode: isDark.value ? 'dark' : 'light',
}));

const timelineChartSeries = computed(() => [
  { name: `${tLabel('inflows', 'Inflows')} (Kg)`, type: 'column', data: normalizedTimeline.value.map((d) => d.in_weight) },
  { name: `${tLabel('outflows', 'Outflows')} (Kg)`, type: 'column', data: normalizedTimeline.value.map((d) => d.out_weight) },
  { name: `${tLabel('cumulative_balance', 'Cumulative')} (Kg)`, type: 'line', data: normalizedTimeline.value.map((d) => d.cumulative_net_weight) },
]);

const timelineChartOptions = computed(() => ({
  chart: { background: 'transparent', toolbar: { show: false }, zoom: { enabled: false } },
  theme: baseChartTheme.value,
  colors: ['#00897B', '#E65100', '#a21ee5'],
  stroke: { width: [0, 0, 3], curve: 'smooth' },
  plotOptions: { bar: { borderRadius: 4, columnWidth: '52%' } },
  xaxis: { categories: normalizedTimeline.value.map((d) => d.label), labels: { rotate: -30 } },
  yaxis: { labels: { formatter: (val) => `${Math.round(val)} Kg` } },
  tooltip: { shared: true, intersect: false },
  legend: { position: 'top' },
}));

const familiesChartSeries = computed(() => normalizedFamilies.value.map((f) => Math.round(f.total_flow * 100) / 100));

const familiesChartOptions = computed(() => ({
  chart: { background: 'transparent' },
  theme: baseChartTheme.value,
  labels: normalizedFamilies.value.map((f) => f.label),
  colors: normalizedFamilies.value.length ? normalizedFamilies.value.map((f) => f.color) : ['#a21ee5', '#00897B', '#6D4C41'],
  legend: { position: 'bottom' },
  dataLabels: { enabled: true },
}));

const speciesChartSeries = computed(() => [
  { name: `${tLabel('inflows', 'Inflows')} (Kg)`, data: normalizedSpecies.value.map((s) => s.in_weight) },
  { name: `${tLabel('outflows', 'Outflows')} (Kg)`, data: normalizedSpecies.value.map((s) => s.out_weight) },
]);

const speciesChartOptions = computed(() => ({
  chart: { background: 'transparent', stacked: false, toolbar: { show: false } },
  theme: baseChartTheme.value,
  colors: ['#00897B', '#E65100'],
  plotOptions: { bar: { horizontal: true, barHeight: '62%', borderRadius: 4 } },
  xaxis: { labels: { formatter: (val) => `${Math.round(val)} Kg` } },
  yaxis: { categories: normalizedSpecies.value.map((s) => s.name) },
  legend: { position: 'top' },
}));

const chambersChartSeries = computed(() => [
  { name: `${tLabel('current_stock', 'Stock')} (Kg)`, data: normalizedChambers.value.map((c) => c.current_stock) },
  { name: `${tLabel('inflows', 'In')} (Kg)`, data: normalizedChambers.value.map((c) => c.in_weight) },
  { name: `${tLabel('outflows', 'Out')} (Kg)`, data: normalizedChambers.value.map((c) => c.out_weight) },
]);

const chambersChartOptions = computed(() => ({
  chart: { background: 'transparent', toolbar: { show: false } },
  theme: baseChartTheme.value,
  colors: ['#a21ee5', '#00897B', '#E65100'],
  plotOptions: { bar: { borderRadius: 4, columnWidth: '58%' } },
  xaxis: { categories: normalizedChambers.value.map((c) => c.name), labels: { rotate: -25 } },
  legend: { position: 'top' },
}));

function applyPreset(preset) {
  activePreset.value = preset;
  const end = moment();
  let start = moment().subtract(30, 'days');
  if (preset === '7d') start = moment().subtract(7, 'days');
  else if (preset === '90d') start = moment().subtract(90, 'days');
  else if (preset === 'ytd') start = moment().startOf('year');

  dateFrom.value = start.format('YYYY-MM-DD');
  dateTo.value = end.format('YYYY-MM-DD');
  dateRangeModel.value = { start: start.toDate(), end: end.toDate() };
  fetchAnalytics(true);
}

function onCalendarRangePicked(range) {
  if (!range?.start || !range?.end) return;
  activePreset.value = 'custom';
  dateFrom.value = moment(range.start).format('YYYY-MM-DD');
  dateTo.value = moment(range.end).format('YYYY-MM-DD');
  dateMenuOpen.value = false;
  fetchAnalytics(true);
}

function onWarehousesChange(ids) {
  localWarehouseIds.value = ids || [];
  fetchAnalytics(true);
}

async function fetchAnalytics() {
  const signal = filters.getAbortSignal('analytics_panel');
  loading.value = true;
  loadError.value = '';

  const payload = {
    warehouse_ids: localWarehouseIds.value.length ? localWarehouseIds.value : null,
    stockable_types: filters.stockTypeCategory.value && filters.stockTypeCategory.value !== 'all'
      ? [filters.stockTypeCategory.value]
      : null,
    stock_regime: stockRegime.value || 'all',
    stock_type: filters.stockTypeCategory.value || 'all',
    client_id: filters.selectedClientId.value,
    supplier_id: filters.selectedSupplierId.value,
    date_from: dateFrom.value,
    date_to: dateTo.value,
    granularity: granularity.value,
  };

  try {
    // Use REST endpoint when extended regime/partner filters are set so nothing is dropped
    const needsExtendedFilters =
      payload.stock_regime !== 'all' ||
      payload.stock_type !== 'all' ||
      Boolean(payload.client_id) ||
      Boolean(payload.supplier_id);

    if (needsExtendedFilters) {
      const resp = await axios.get('/api/warehouses/analytics', { params: payload, signal });
      analytics.value = resp.data || null;
    } else {
      analytics.value = await gqlGetWarehouseAnalytics({ ...payload, signal });
    }
  } catch (err) {
    if (isCancelError(err)) return;
    loadError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to load analytics');
  } finally {
    loading.value = false;
  }
}

function exportCsv() {
  if (!normalizedTimeline.value.length) return;
  const headers = [
    tLabel('date', 'Date'),
    tLabel('csv_inflows_kg', 'Inflows (Kg)'),
    tLabel('csv_outflows_kg', 'Outflows (Kg)'),
    tLabel('csv_net_balance_kg', 'Net Balance (Kg)'),
    tLabel('csv_cumulative_kg', 'Cumulative Balance (Kg)'),
    tLabel('csv_boxes_in', 'Boxes In'),
    tLabel('csv_boxes_out', 'Boxes Out'),
    `${tLabel('csv_value_in', 'Value In')} (${currency.value})`,
    `${tLabel('csv_value_out', 'Value Out')} (${currency.value})`,
    tLabel('csv_movements', 'Movements'),
  ];
  const rows = normalizedTimeline.value.map((d) => [
    d.label,
    d.in_weight,
    d.out_weight,
    d.net_weight,
    d.cumulative_net_weight,
    d.in_boxes,
    d.out_boxes,
    d.in_valuation,
    d.out_valuation,
    d.movements_count,
  ]);
  exportRowsToCsv({
    headers,
    rows,
    filename: `warehouse_analytics_${dateFrom.value}_${dateTo.value}.csv`,
  });
}

watch(
  () => [filters.stockTypeCategory.value, filters.selectedPartnerKey.value],
  () => {
    fetchAnalytics();
  }
);

onMounted(() => {
  sync.ensureWarehousesLoaded(false);
  fetchAnalytics();
});

defineExpose({
  refresh: fetchAnalytics,
});
</script>

<style scoped>
.wh-analytics-skel-img :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
  margin: 0 !important;
}
</style>
