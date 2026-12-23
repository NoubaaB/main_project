<template>
  <div v-if="chartEntries.length > 0" class="kpi-charts-panel">
    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
      <div class="d-flex align-center ga-2">
        <v-icon size="20" color="#7B1FA2">mdi-chart-areaspline</v-icon>
        <h2 class="text-subtitle-1 font-weight-bold text-high-emphasis">
          {{ $t('kpi_analytics_charts') }}
        </h2>
        <v-chip size="x-small" variant="tonal" color="#7B1FA2" class="font-weight-bold fnm-currency-num">
          {{ chartEntries.length }}
        </v-chip>
      </div>
    </div>

    <v-row>
      <v-col
        v-for="entry in chartEntries"
        :key="entry.key"
        cols="12"
        :lg="chartEntries.length === 1 ? 12 : 6"
      >
        <v-card class="kpi-chart-card rounded-xl border h-100 d-flex flex-column" elevation="0">
          <v-card-text class="pa-5 d-flex flex-column flex-grow-1">
            <!-- Chart Header -->
            <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
                <div class="kpi-chart-icon-box flex-shrink-0">
                  <v-icon size="20" color="#7B1FA2">{{ getChartIcon(entry.chart.chart_type) }}</v-icon>
                </div>
                <div class="min-w-0 flex-grow-1">
                  <h3 class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate">
                    {{ translateChartTitle(entry.key, entry.chart) }}
                  </h3>
                  <div class="text-caption text-medium-emphasis">
                    {{ $t(`kpi_chart_type_${entry.chart.chart_type || 'line'}`) }}
                  </div>
                </div>
              </div>

              <!-- Donut Series Metric Toggle (e.g. Weight vs Valuation) -->
              <div
                v-if="entry.chart.chart_type === 'donut' && entry.chart.series.length > 1"
                class="flex-shrink-0"
              >
                <SegmentedPillToggle
                  :model-value="getDonutSeriesKey(entry.key, entry.chart)"
                  :items="getDonutToggleItems(entry.chart)"
                  color="#7B1FA2"
                  size="x-small"
                  @update:model-value="(val) => setDonutSeriesKey(entry.key, val)"
                />
              </div>
            </div>

            <v-divider class="mb-3" />

            <!-- Authorized ApexChart (Zero Decorative / Sample Data) -->
            <div class="kpi-chart-canvas flex-grow-1">
              <apexchart
                :key="`${entry.key}-${intlLocale}-${isDark ? 'dark' : 'light'}-${weightUnit}-${getDonutSeriesKey(entry.key, entry.chart)}`"
                :type="resolveApexType(entry.chart.chart_type)"
                :height="310"
                :options="buildChartOptions(entry.key, entry.chart)"
                :series="buildChartSeries(entry.key, entry.chart)"
              />
            </div>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>
  </div>
</template>

<script>
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';

const CHART_PALETTE = ['#7B1FA2', '#00897B', '#E65100', '#1565C0', '#00838F', '#F9A825'];

export default {
  name: 'KpiChartsPanel',
  components: {
    SegmentedPillToggle,
  },
  props: {
    charts: {
      type: Object,
      default: () => ({}),
    },
    locale: {
      type: String,
      default: 'en',
    },
    isDark: {
      type: Boolean,
      default: false,
    },
    weightUnit: {
      type: String,
      default: 'kg',
    },
  },
  data() {
    return {
      donutSelectedSeries: {},
    };
  },
  computed: {
    intlLocale() {
      const code = String(this.locale || this.$i18n?.locale || 'en').slice(0, 2);
      if (code === 'fr') return 'fr-FR';
      if (code === 'es') return 'es-ES';
      return 'en-US';
    },
    chartEntries() {
      if (!this.charts || typeof this.charts !== 'object') return [];
      return Object.entries(this.charts)
        .filter(([, chart]) => {
          if (!chart || !Array.isArray(chart.series) || chart.series.length === 0) return false;
          if (!Array.isArray(chart.categories) || chart.categories.length === 0) return false;
          return true;
        })
        .map(([key, chart]) => ({ key, chart }));
    },
  },
  methods: {
    getChartIcon(type) {
      if (type === 'donut' || type === 'pie') return 'mdi-chart-donut';
      if (type === 'bar') return 'mdi-chart-bar';
      if (type === 'area') return 'mdi-chart-areaspline';
      return 'mdi-chart-line';
    },

    resolveApexType(type) {
      if (type === 'donut' || type === 'pie' || type === 'bar' || type === 'area' || type === 'line') {
        return type;
      }
      return 'line';
    },

    translateChartTitle(key, chart) {
      const titleKey = chart?.title_key || `kpi_chart_${key}`;
      return this.$te && this.$te(titleKey) ? this.$t(titleKey) : titleKey;
    },

    translateSeriesName(series) {
      const key = series?.label_key || `kpi_series_${series?.key}`;
      return this.$te && this.$te(key) ? this.$t(key) : (series?.key || '');
    },

    translateCategory(cat) {
      const str = String(cat ?? '');
      if (/^\d{4}-\d{2}-\d{2}$/.test(str)) {
        const d = new Date(`${str}T00:00:00`);
        if (!Number.isNaN(d.getTime())) {
          return new Intl.DateTimeFormat(this.intlLocale, {
            day: '2-digit',
            month: 'short',
          }).format(d);
        }
      }
      if (/^\d{4}-\d{2}$/.test(str)) {
        const d = new Date(`${str}-01T00:00:00`);
        if (!Number.isNaN(d.getTime())) {
          return new Intl.DateTimeFormat(this.intlLocale, {
            month: 'short',
            year: 'numeric',
          }).format(d);
        }
      }
      if (this.$te && this.$te(str)) {
        return this.$t(str);
      }
      return str;
    },

    getDonutSeriesKey(chartKey, chart) {
      const stored = this.donutSelectedSeries[chartKey];
      if (stored && chart.series.some((s) => s.key === stored)) {
        return stored;
      }
      return chart.series[0]?.key || '';
    },

    setDonutSeriesKey(chartKey, seriesKey) {
      this.donutSelectedSeries = {
        ...this.donutSelectedSeries,
        [chartKey]: seriesKey,
      };
    },

    getDonutToggleItems(chart) {
      return (chart.series || []).map((s) => ({
        value: s.key,
        label: this.translateSeriesName(s),
      }));
    },

    formatDisplayUnit(unit) {
      if (unit === 'kg' && this.weightUnit === 'tonnes') {
        return this.$t('kpi_unit_tonnes');
      }
      if (unit === 'kg') return this.$t('kpi_unit_kg');
      if (unit === 'MAD') return this.$t('kpi_currency_mad');
      return unit || '';
    },

    convertValueForDisplay(val, unit) {
      const num = Number(val ?? 0);
      if (!Number.isFinite(num)) return 0;
      if (unit === 'kg' && this.weightUnit === 'tonnes') {
        return Number((num / 1000).toFixed(3));
      }
      return Number(num.toFixed(2));
    },

    formatChartValue(val, unit) {
      const num = Number(val ?? 0);
      if (!Number.isFinite(num)) return '—';
      const decimals = unit === 'kg' && this.weightUnit === 'tonnes' ? 3 : 2;
      const formatted = new Intl.NumberFormat(this.intlLocale, {
        minimumFractionDigits: 0,
        maximumFractionDigits: decimals,
      }).format(num);
      const unitLabel = this.formatDisplayUnit(unit);
      return unitLabel ? `${formatted} ${unitLabel}` : formatted;
    },

    buildChartSeries(chartKey, chart) {
      if (chart.chart_type === 'donut' || chart.chart_type === 'pie') {
        const activeKey = this.getDonutSeriesKey(chartKey, chart);
        const activeSeries = chart.series.find((s) => s.key === activeKey) || chart.series[0];
        const unit = activeSeries?.unit || '';
        return (activeSeries?.data || []).map((v) => this.convertValueForDisplay(v, unit));
      }

      return (chart.series || []).map((s) => ({
        name: this.translateSeriesName(s),
        data: (s.data || []).map((v) => this.convertValueForDisplay(v, s.unit)),
      }));
    },

    buildChartOptions(chartKey, chart) {
      const isCircular = chart.chart_type === 'donut' || chart.chart_type === 'pie';
      const categories = (chart.categories || []).map((c) => this.translateCategory(c));
      const foreColor = this.isDark ? '#CBD5E1' : '#334155';
      const gridColor = this.isDark ? 'rgba(255,255,255,0.08)' : 'rgba(15,23,42,0.08)';

      if (isCircular) {
        const activeKey = this.getDonutSeriesKey(chartKey, chart);
        const activeSeries = chart.series.find((s) => s.key === activeKey) || chart.series[0];
        const unit = activeSeries?.unit || '';

        return {
          chart: {
            type: this.resolveApexType(chart.chart_type),
            background: 'transparent',
            foreColor,
            toolbar: { show: false },
            fontFamily: 'Inter, sans-serif',
          },
          theme: {
            mode: this.isDark ? 'dark' : 'light',
          },
          colors: CHART_PALETTE,
          labels: categories,
          legend: {
            position: 'bottom',
            fontSize: '12px',
            labels: { colors: foreColor },
          },
          dataLabels: {
            enabled: true,
            formatter: (val) => `${Number(val).toFixed(1)}%`,
          },
          tooltip: {
            theme: this.isDark ? 'dark' : 'light',
            y: {
              formatter: (val) => this.formatChartValue(val, unit),
            },
          },
          stroke: {
            colors: [this.isDark ? '#131b2e' : '#ffffff'],
            width: 2,
          },
        };
      }

      const primaryUnit = chart.series[0]?.unit || '';
      const seriesUnits = (chart.series || []).map((s) => s.unit || primaryUnit);

      return {
        chart: {
          type: this.resolveApexType(chart.chart_type),
          background: 'transparent',
          foreColor,
          toolbar: {
            show: true,
            tools: {
              download: true,
              selection: false,
              zoom: false,
              zoomin: false,
              zoomout: false,
              pan: false,
              reset: false,
            },
          },
          fontFamily: 'Inter, sans-serif',
        },
        theme: {
          mode: this.isDark ? 'dark' : 'light',
        },
        colors: CHART_PALETTE,
        stroke: {
          curve: 'smooth',
          width: chart.chart_type === 'bar' ? 0 : 2.5,
        },
        plotOptions: {
          bar: {
            borderRadius: 6,
            columnWidth: '56%',
          },
        },
        dataLabels: {
          enabled: false,
        },
        grid: {
          borderColor: gridColor,
          strokeDashArray: 4,
        },
        xaxis: {
          categories,
          labels: {
            rotate: -25,
            trim: true,
            style: { colors: foreColor, fontSize: '11px' },
          },
          axisBorder: { color: gridColor },
          axisTicks: { color: gridColor },
        },
        yaxis: {
          labels: {
            style: { colors: foreColor, fontSize: '11px' },
            formatter: (val) => {
              const decimals = primaryUnit === 'kg' && this.weightUnit === 'tonnes' ? 2 : 0;
              return new Intl.NumberFormat(this.intlLocale, {
                notation: Math.abs(Number(val)) >= 100000 ? 'compact' : 'standard',
                maximumFractionDigits: decimals,
              }).format(Number(val || 0));
            },
          },
        },
        legend: {
          position: 'top',
          horizontalAlign: 'left',
          fontSize: '12px',
          labels: { colors: foreColor },
        },
        tooltip: {
          theme: this.isDark ? 'dark' : 'light',
          shared: true,
          intersect: false,
          y: {
            formatter: (val, opts) => {
              const idx = opts?.seriesIndex ?? 0;
              const unit = seriesUnits[idx] || primaryUnit;
              return this.formatChartValue(val, unit);
            },
          },
        },
      };
    },
  },
};
</script>

<style scoped>
.kpi-chart-card {
  border-color: rgba(var(--v-theme-on-surface), 0.09) !important;
}

.kpi-chart-icon-box {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(123, 31, 162, 0.11);
  border: 1px solid rgba(123, 31, 162, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}

.kpi-chart-canvas {
  min-height: 310px;
}
</style>
