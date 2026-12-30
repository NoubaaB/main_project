<template>
  <div class="md-kpi-strip">
    <!-- Initial Loading Skeleton Row (Zero CLS, Theme-Adaptive Vuetify Skeletons) -->
    <v-row v-if="loading && !charts.length">
      <v-col
        v-for="idx in skeletonCount"
        :key="'kpi-skel-' + idx"
        cols="12"
        sm="6"
        md="6"
        lg="3"
      >
        <v-card class="kpi-stat-card rounded-xl border h-100 d-flex flex-column" elevation="0" style="min-height: 214px;">
          <v-card-text class="pa-5 pa-sm-6 d-flex flex-column justify-space-between flex-grow-1">
            <div>
              <div class="d-flex align-start justify-space-between ga-2 mb-3">
                <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
                  <v-skeleton-loader type="avatar" width="40" height="40" class="app-skel-cell app-skel-square flex-shrink-0" />
                  <div class="flex-grow-1 min-w-0">
                    <v-skeleton-loader type="text" width="75%" height="14" class="app-skel-cell mb-1" />
                    <v-skeleton-loader type="text" width="48%" height="11" class="app-skel-cell" />
                  </div>
                </div>
                <div class="d-flex align-center ga-1 flex-shrink-0">
                  <v-skeleton-loader type="button" width="24" height="24" class="app-skel-cell rounded-lg" />
                  <v-skeleton-loader type="button" width="24" height="24" class="app-skel-cell rounded-lg" />
                </div>
              </div>

              <v-skeleton-loader type="heading" width="66%" height="32" class="app-skel-cell rounded-lg mb-2" />
              <div class="d-flex align-center ga-2 mt-2">
                <v-skeleton-loader type="chip" width="104" height="20" class="app-skel-cell rounded-pill" />
                <v-skeleton-loader type="text" width="64" height="12" class="app-skel-cell" />
              </div>
            </div>

            <div class="d-flex align-center justify-space-between ga-2 pt-3 mt-4 border-t">
              <div class="d-flex align-center ga-1">
                <v-skeleton-loader type="chip" width="84" height="20" class="app-skel-cell rounded-pill" />
                <v-skeleton-loader type="chip" width="68" height="20" class="app-skel-cell rounded-pill" />
              </div>
              <v-skeleton-loader type="chip" width="84" height="20" class="app-skel-cell rounded-pill flex-shrink-0" />
            </div>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>

    <!-- Draggable / Responsive KPI Grid -->
    <draggable
      v-else
      v-model="draggableCharts"
      :disabled="!reorderMode"
      item-key="id"
      tag="div"
      class="v-row"
      handle=".kpi-drag-handle"
      :animation="200"
      ghost-class="kpi-reorder-ghost"
    >
      <template #item="{ element: chart, index }">
        <v-col
          cols="12"
          sm="6"
          :md="chart.grid_cols >= 6 ? chart.grid_cols : 6"
          :lg="chart.grid_cols || 3"
        >
          <v-card
            class="kpi-stat-card rounded-xl border h-100 d-flex flex-column"
            :class="{ 'kpi-card--reordering': reorderMode }"
            :style="{ '--kpi-accent': getKpiAccentColor(chart) }"
            elevation="0"
          >
            <v-card-text class="pa-5 pa-sm-6 d-flex flex-column justify-space-between flex-grow-1">
              <!-- Top Header: Icon, Title, Horizon & Actions -->
              <div>
                <div class="d-flex align-start justify-space-between ga-2 mb-3">
                  <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
                    <v-icon
                      v-if="reorderMode"
                      size="20"
                      color="#00838F"
                      class="kpi-drag-handle cursor-grab flex-shrink-0"
                    >
                      mdi-drag-vertical
                    </v-icon>

                    <div
                      class="kpi-icon-avatar flex-shrink-0"
                      :style="{ backgroundColor: getChartTypeBg(resolveIconType(chart)) }"
                    >
                      <v-icon size="20" :color="getKpiAccentColor(chart)">
                        {{ getChartTypeIcon('statistic') }}
                      </v-icon>
                    </div>

                    <div class="min-w-0 flex-grow-1">
                      <div
                        class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate"
                        :title="chart.title"
                      >
                        {{ chart.title }}
                      </div>
                      <div class="text-caption text-medium-emphasis text-truncate">
                        {{ formatHorizonLabel(chart) }}
                      </div>
                    </div>
                  </div>

                  <!-- Action Buttons -->
                  <div class="d-flex align-center ga-1 flex-shrink-0">
                    <template v-if="reorderMode">
                      <v-btn
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#00838F"
                        rounded="lg"
                        :disabled="index === 0"
                        @click="$emit('move', { id: chart.id, direction: -1 })"
                      >
                        <v-icon size="15">mdi-arrow-up</v-icon>
                        <v-tooltip activator="parent" location="top">{{ $t('move_up') }}</v-tooltip>
                      </v-btn>
                      <v-btn
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#00838F"
                        rounded="lg"
                        :disabled="index === charts.length - 1"
                        @click="$emit('move', { id: chart.id, direction: 1 })"
                      >
                        <v-icon size="15">mdi-arrow-down</v-icon>
                        <v-tooltip activator="parent" location="top">{{ $t('move_down') }}</v-tooltip>
                      </v-btn>
                    </template>
                    <template v-else>
                      <v-btn
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#00838F"
                        rounded="lg"
                        :loading="Boolean(refreshingIds[chart.id])"
                        @click="$emit('refresh', chart.id)"
                      >
                        <v-icon size="15">mdi-refresh</v-icon>
                        <v-tooltip activator="parent" location="top">{{ $t('refresh') }}</v-tooltip>
                      </v-btn>
                      <v-btn
                        v-if="canManage"
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#00838F"
                        rounded="lg"
                        @click="$emit('edit', chart)"
                      >
                        <v-icon size="15">mdi-pencil-outline</v-icon>
                        <v-tooltip activator="parent" location="top">{{ $t('edit_chart') }}</v-tooltip>
                      </v-btn>
                    </template>
                  </div>
                </div>

                <!-- Primary Metric Body (or Per-Card Skeleton until data arrives) -->
                <div v-if="!chartDataMap[chart.id]" class="py-1">
                  <v-skeleton-loader type="heading" width="68%" height="32" class="app-skel-cell rounded-lg mb-2" />
                  <div class="d-flex align-center ga-2 mt-2">
                    <v-skeleton-loader type="chip" width="108" height="20" class="app-skel-cell rounded-pill" />
                    <v-skeleton-loader type="text" width="64" height="12" class="app-skel-cell" />
                  </div>
                </div>

                <template v-else>
                  <div class="kpi-hero-metric fnm-currency-num" :style="{ color: getKpiAccentColor(chart) }">
                    {{ getStatSummary(chart).formatted }}
                  </div>

                  <!-- Aggregation Mode & Period Count Meta -->
                  <div class="d-flex align-center flex-wrap ga-2 mt-2">
                    <v-chip
                      size="x-small"
                      variant="tonal"
                      color="#00838F"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">
                        {{ getStatSummary(chart).aggregationMode === 'avg' ? 'mdi-chart-bell-curve-cumulative' : 'mdi-sigma' }}
                      </v-icon>
                      {{ formatAggregationMode(getStatSummary(chart).aggregationMode) }}
                    </v-chip>

                    <span
                      v-if="getStatSummary(chart).periodCount > 0"
                      class="text-caption text-medium-emphasis fnm-currency-num"
                    >
                      {{ getStatSummary(chart).periodCount }} {{ $t('periods_count') }}
                    </span>
                  </div>

                  <!-- Latest Period Sub-Metric & Delta Badge when > 1 period -->
                  <div
                    v-if="getStatSummary(chart).periodCount > 1 && getStatSummary(chart).latestPeriod"
                    class="kpi-latest-box rounded-lg px-3 py-2 mt-3 d-flex align-center justify-space-between flex-wrap ga-2"
                  >
                    <div class="text-caption text-medium-emphasis min-w-0">
                      <span>{{ $t('last_period') }}</span>
                      <span class="mx-1">({{ getStatSummary(chart).latestPeriod }})</span>:
                      <strong class="text-high-emphasis fnm-currency-num ml-1">
                        {{ getStatSummary(chart).latestFormatted }}
                      </strong>
                    </div>

                    <v-chip
                      v-if="getStatSummary(chart).deltaPct !== null && getStatSummary(chart).deltaPct !== undefined"
                      size="x-small"
                      variant="tonal"
                      :color="deltaColor(getStatSummary(chart).deltaPct)"
                      class="font-weight-bold fnm-currency-num flex-shrink-0"
                    >
                      <v-icon start size="12">{{ deltaIcon(getStatSummary(chart).deltaPct) }}</v-icon>
                      {{ formatDelta(getStatSummary(chart).deltaPct) }}
                    </v-chip>
                  </div>
                </template>
              </div>

              <!-- Footer: Series Pills & Date Horizon Chip -->
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 pt-3 mt-4 border-t">
                <div class="d-flex align-center flex-wrap ga-1 min-w-0">
                  <v-chip
                    v-for="(s, sIdx) in visibleSeries(chart).slice(0, 2)"
                    :key="`kpi-s-${chart.id}-${sIdx}`"
                    size="x-small"
                    variant="tonal"
                    class="font-weight-medium"
                  >
                    <span
                      class="kpi-series-dot mr-1"
                      :style="{ backgroundColor: s.color || getKpiAccentColor(chart) }"
                    ></span>
                    <span class="text-truncate" style="max-width: 110px;">{{ s.name }}</span>
                  </v-chip>
                  <v-chip
                    v-if="visibleSeries(chart).length > 2"
                    size="x-small"
                    variant="outlined"
                    class="text-caption"
                  >
                    +{{ visibleSeries(chart).length - 2 }}
                  </v-chip>
                </div>

                <v-chip
                  size="x-small"
                  :variant="chart.date_range_type === 'dynamic' ? 'tonal' : 'outlined'"
                  :color="chart.date_range_type === 'dynamic' ? '#00838F' : undefined"
                  class="font-weight-medium flex-shrink-0"
                >
                  <v-icon start size="11">mdi-calendar-range</v-icon>
                  {{ getDateRangeLabel(chart.date_range_type, $t) }}
                </v-chip>
              </div>
            </v-card-text>
          </v-card>
        </v-col>
      </template>
    </draggable>
  </div>
</template>

<script>
import draggable from 'vuedraggable';
import {
  getChartTypeIcon,
  getChartTypeColor,
  getChartTypeBg,
  getDateRangeLabel,
  computeChartStatSummary,
} from '@/utils/chartMetadata';

export default {
  name: 'MainDashboardKpiGrid',
  components: { draggable },
  props: {
    charts: {
      type: Array,
      default: () => [],
    },
    chartDataMap: {
      type: Object,
      default: () => ({}),
    },
    loading: {
      type: Boolean,
      default: false,
    },
    refreshingIds: {
      type: Object,
      default: () => ({}),
    },
    canManage: {
      type: Boolean,
      default: false,
    },
    reorderMode: {
      type: Boolean,
      default: false,
    },
    dateRange: {
      type: Object,
      default: () => ({ start: null, end: null }),
    },
    skeletonCount: {
      type: Number,
      default: 4,
    },
  },
  emits: ['refresh', 'edit', 'move', 'update:charts'],
  computed: {
    draggableCharts: {
      get() {
        return this.charts;
      },
      set(val) {
        this.$emit('update:charts', val);
      },
    },
  },
  methods: {
    getChartTypeIcon,
    getChartTypeColor,
    getChartTypeBg,
    getDateRangeLabel,

    resolveIconType(chart) {
      return chart?.display_type === 'statistic' ? 'statistic' : (chart?.chart_type || 'statistic');
    },

    getKpiAccentColor(chart) {
      const firstSeriesColor = this.visibleSeries(chart)[0]?.color || chart?.series?.[0]?.color;
      return firstSeriesColor || getChartTypeColor('statistic');
    },

    visibleSeries(chart) {
      return (chart?.series || []).filter(s => s && s.is_visible !== false);
    },

    getStatSummary(chart) {
      return computeChartStatSummary(chart, this.chartDataMap?.[chart.id]);
    },

    formatAggregationMode(mode) {
      if (mode === 'avg') return this.$t('period_average');
      if (mode === 'min') return this.$t('kpi_min');
      if (mode === 'max') return this.$t('kpi_max');
      return this.$t('period_total');
    },

    deltaColor(delta) {
      const n = Number(delta);
      if (n > 0) return 'success';
      if (n < 0) return 'error';
      return '#00838F';
    },

    deltaIcon(delta) {
      const n = Number(delta);
      if (n > 0) return 'mdi-trending-up';
      if (n < 0) return 'mdi-trending-down';
      return 'mdi-minus';
    },

    formatDelta(delta) {
      const n = Number(delta);
      if (!Number.isFinite(n)) return '0.0%';
      const prefix = n > 0 ? '+' : '';
      return `${prefix}${n.toFixed(1)}%`;
    },

    formatDateApi(d) {
      if (!d) return '';
      const dt = d instanceof Date ? d : new Date(d);
      if (Number.isNaN(dt.getTime())) return '';
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },

    formatHorizonLabel(chart) {
      if (chart.date_range_type === 'all') return this.$t('all_dates');
      if (chart.date_range_type === 'fixed_year') return `${this.$t('fixed_year')} • ${chart.fixed_year}`;
      if (chart.date_range_type === 'fixed_month') {
        return `${this.$t('fixed_month')} • ${String(chart.fixed_month).padStart(2, '0')}/${chart.fixed_year}`;
      }
      const start = this.formatDateApi(this.dateRange?.start);
      const end = this.formatDateApi(this.dateRange?.end);
      return start && end ? `${start} → ${end}` : this.$t('dynamic_range');
    },
  },
};
</script>

<style scoped>
.kpi-stat-card {
  position: relative;
  border-radius: 18px !important;
  border-top: 3px solid var(--kpi-accent, #00838F) !important;
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(var(--v-theme-on-surface), 0.09);
  box-shadow: 0 4px 18px rgba(0, 131, 143, 0.05);
  transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease;
}

.kpi-stat-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 10px 26px rgba(0, 131, 143, 0.11);
}

.v-theme--dark .kpi-stat-card {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(255, 255, 255, 0.09);
  box-shadow: 0 6px 22px rgba(0, 0, 0, 0.28);
}

.kpi-card--reordering {
  border-style: dashed !important;
  border-color: rgba(0, 131, 143, 0.45) !important;
}

.kpi-reorder-ghost {
  opacity: 0.45;
  transform: scale(0.98);
}

.kpi-icon-avatar {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.kpi-hero-metric {
  font-size: clamp(24px, 2.5vw, 32px);
  font-weight: 800;
  line-height: 1.15;
  letter-spacing: -0.5px;
  word-break: break-word;
}

.kpi-latest-box {
  background: rgba(var(--v-theme-on-surface), 0.03);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.07);
}

.v-theme--dark .kpi-latest-box {
  background: rgba(255, 255, 255, 0.04);
  border-color: rgba(255, 255, 255, 0.08);
}

.kpi-series-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}

.cursor-grab {
  cursor: grab;
}

.cursor-grab:active {
  cursor: grabbing;
}

.min-w-0 {
  min-width: 0;
}
</style>
