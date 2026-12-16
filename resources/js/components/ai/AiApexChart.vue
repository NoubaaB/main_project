<template>
  <div
    ref="wrapperRef"
    class="ai-apex-chart-wrap"
    :class="{ 'ai-apex-chart-wrap--dark': isDark }"
  >
    <!-- Optional Header -->
    <div v-if="title || subtitle || allowTypeSwitch" class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
      <div class="ai-apex-title-group d-flex align-center ga-2 min-w-0">
        <v-avatar size="28" rounded="lg" color="#42A5F5" variant="tonal" class="flex-shrink-0">
          <v-icon size="16" color="#42A5F5">{{ headerIcon }}</v-icon>
        </v-avatar>
        <div class="min-w-0 flex-grow-1">
          <div v-if="title" class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate" :title="title">
            {{ title }}
          </div>
          <div v-if="subtitle" class="text-caption text-medium-emphasis text-truncate" :title="subtitle">
            {{ subtitle }}
          </div>
        </div>
      </div>

      <div class="d-flex align-center ga-1 flex-shrink-0">
        <v-chip
          v-if="unitBadgeText"
          size="x-small"
          color="#42A5F5"
          variant="tonal"
          class="font-weight-bold"
          :title="effectiveUnit === 'currency' ? $t('ai_currency_mad_hint') : unitBadgeText"
        >
          {{ unitBadgeText }}
        </v-chip>

        <v-btn-toggle
          v-if="allowTypeSwitch && !isCircularType"
          v-model="localTypeOverride"
          density="compact"
          variant="outlined"
          color="#42A5F5"
          rounded="pill"
          mandatory
          class="ai-chart-type-toggle"
          :aria-label="$t('ai_chart_type_switch')"
        >
          <v-btn value="bar" size="x-small" :title="$t('chart_bar')" :aria-label="$t('chart_bar')">
            <v-icon size="14">mdi-chart-bar</v-icon>
          </v-btn>
          <v-btn value="line" size="x-small" :title="$t('chart_line')" :aria-label="$t('chart_line')">
            <v-icon size="14">mdi-chart-line</v-icon>
          </v-btn>
          <v-btn value="area" size="x-small" :title="$t('chart_area')" :aria-label="$t('chart_area')">
            <v-icon size="14">mdi-chart-areaspline</v-icon>
          </v-btn>
        </v-btn-toggle>
      </div>
    </div>

    <!-- Loading Skeleton Mirroring Exact Chart Height (Zero CLS) -->
    <div
      v-if="loading"
      class="ai-apex-skeleton rounded-xl border pa-4 d-flex flex-column justify-space-between"
      :style="{ height: numericHeight + 'px' }"
      role="status"
      :aria-label="$t('ai_loading_chart')"
    >
      <div class="d-flex align-center justify-space-between">
        <v-skeleton-loader type="heading" width="38%" class="app-skel-cell" />
        <v-skeleton-loader type="chip" width="72" class="app-skel-cell" />
      </div>

      <div v-if="isCircularType" class="d-flex align-center justify-center flex-grow-1 ga-6">
        <div
          class="skel-bone skel-circle"
          :style="{ width: Math.min(148, numericHeight - 96) + 'px', height: Math.min(148, numericHeight - 96) + 'px' }"
        ></div>
        <div class="d-flex flex-column ga-2">
          <div v-for="n in 4" :key="'circ-leg-' + n" class="skel-bone skel-pill" style="width: 84px; height: 12px;"></div>
        </div>
      </div>

      <div v-else class="d-flex align-end justify-space-between flex-grow-1 ga-2 pt-3" style="min-height: 0;">
        <div
          v-for="b in 10"
          :key="'bar-skel-' + b"
          class="skel-bone flex-grow-1"
          :style="{ height: (24 + ((b * 23) % 72)) + '%', borderRadius: '6px 6px 2px 2px' }"
        ></div>
      </div>

      <div class="d-flex justify-space-between ga-2 pt-2">
        <div v-for="l in 5" :key="'lbl-skel-' + l" class="skel-bone" style="width: 44px; height: 10px;"></div>
      </div>
    </div>

    <!-- Empty State Matching Chart Height -->
    <div
      v-else-if="!hasChartData"
      class="ai-apex-empty rounded-xl border d-flex flex-column align-center justify-center text-center pa-4"
      :style="{ height: numericHeight + 'px' }"
    >
      <v-avatar size="48" color="#42A5F5" variant="tonal" class="mb-2">
        <v-icon size="24" color="#42A5F5">mdi-chart-box-outline</v-icon>
      </v-avatar>
      <div class="text-subtitle-2 font-weight-medium text-high-emphasis">
        {{ $t('no_chart_data') }}
      </div>
      <div class="text-caption text-medium-emphasis mt-1" style="max-width: 280px;">
        {{ $t('ai_no_chart_data_hint') }}
      </div>
    </div>

    <!-- Live Theme-Adaptive ApexCharts Canvas -->
    <div v-else class="ai-apex-canvas" :style="{ minHeight: numericHeight + 'px' }">
      <VueApexCharts
        ref="apexRef"
        :key="renderKey"
        :type="resolvedType"
        :height="numericHeight"
        width="100%"
        :options="safeOptions"
        :series="safeSeries"
      />
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useTheme } from 'vuetify';
import VueApexCharts from 'vue3-apexcharts';
import {
  CIRCULAR_CHART_TYPES,
  detectUnitFromHint,
  extractCircularLabels,
  formatAiMetricValue,
  normalizeApexChartType,
  normalizeCartesianSeries,
  normalizeCircularSeries,
  sanitizeApexChartOptions,
  toFiniteNumber,
} from '@/utils/aiComponentCompiler.js';

const props = defineProps({
  chartType: {
    type: String,
    default: 'bar',
  },
  series: {
    type: Array,
    default: () => [],
  },
  categories: {
    type: Array,
    default: () => [],
  },
  options: {
    type: Object,
    default: () => ({}),
  },
  title: {
    type: String,
    default: '',
  },
  subtitle: {
    type: String,
    default: '',
  },
  unit: {
    type: String,
    default: 'number',
  },
  height: {
    type: [Number, String],
    default: 260,
  },
  loading: {
    type: Boolean,
    default: false,
  },
  colors: {
    type: Array,
    default: () => [],
  },
  stacked: {
    type: Boolean,
    default: false,
  },
  horizontal: {
    type: Boolean,
    default: false,
  },
  allowTypeSwitch: {
    type: Boolean,
    default: false,
  },
});

const theme = useTheme();
const wrapperRef = ref(null);
const apexRef = ref(null);
const localTypeOverride = ref(null);
const containerWidth = ref(0);
let resizeObserver = null;
let resizeTimer = null;

const isDark = computed(() => Boolean(theme?.global?.current?.value?.dark));

const numericHeight = computed(() => {
  const val = toFiniteNumber(props.height, 260);
  return Math.max(180, Math.min(560, val));
});

const normalizedTypeMeta = computed(() => {
  const requested = localTypeOverride.value || props.chartType || 'bar';
  return normalizeApexChartType(requested, props.options);
});

const resolvedType = computed(() => normalizedTypeMeta.value.type);
const isCircularType = computed(() => CIRCULAR_CHART_TYPES.has(resolvedType.value));

const effectiveUnit = computed(() => {
  return detectUnitFromHint(String(props.unit || props.title || ''), 'number');
});

const resolvedCurrencyLabel = computed(() => {
  const hint = `${props.unit || ''} ${props.title || ''} ${props.subtitle || ''}`;
  if (/\bdh\b|\bdirham/i.test(hint) && !/\bmad\b/i.test(hint)) {
    return 'DH';
  }
  return 'MAD';
});

const unitBadgeText = computed(() => {
  if (effectiveUnit.value === 'currency') return resolvedCurrencyLabel.value;
  if (effectiveUnit.value === 'kg') return 'kg';
  if (effectiveUnit.value === 'ton') return 't';
  if (effectiveUnit.value === 'percent') return '%';
  return '';
});

const headerIcon = computed(() => {
  const t = resolvedType.value;
  if (t === 'pie') return 'mdi-chart-pie';
  if (t === 'donut') return 'mdi-chart-donut';
  if (t === 'line') return 'mdi-chart-line';
  if (t === 'area') return 'mdi-chart-areaspline';
  if (t === 'scatter') return 'mdi-chart-scatter-plot';
  return 'mdi-chart-box-outline';
});

const safeSeries = computed(() => {
  try {
    if (isCircularType.value) {
      return normalizeCircularSeries(props.series, props.categories);
    }
    return normalizeCartesianSeries(props.series, props.categories, resolvedType.value);
  } catch {
    return [];
  }
});

const hasChartData = computed(() => {
  if (!Array.isArray(safeSeries.value) || safeSeries.value.length === 0) return false;
  if (isCircularType.value) {
    return safeSeries.value.some(v => Number.isFinite(v) && v > 0);
  }
  return safeSeries.value.some(
    s => Array.isArray(s?.data) && s.data.some(pt => pt !== null && pt !== undefined)
  );
});

const safeLabels = computed(() => {
  if (isCircularType.value) {
    return extractCircularLabels(props.series, props.categories);
  }
  return (Array.isArray(props.categories) ? props.categories : []).map(c => String(c ?? ''));
});

const safeOptions = computed(() => {
  const raw = props.options && typeof props.options === 'object' ? props.options : {};
  const merged = {
    ...raw,
    chart: {
      ...(raw.chart || {}),
      type: resolvedType.value,
      stacked: props.stacked || normalizedTypeMeta.value.isStacked,
    },
    plotOptions: {
      ...(raw.plotOptions || {}),
      bar: {
        ...(raw.plotOptions?.bar || {}),
        horizontal: props.horizontal || normalizedTypeMeta.value.isHorizontal,
      },
    },
    ...(Array.isArray(props.colors) && props.colors.length ? { colors: props.colors } : {}),
    ...(isCircularType.value
      ? { labels: safeLabels.value }
      : {
          xaxis: {
            ...(raw.xaxis || {}),
            categories: safeLabels.value,
          },
        }),
  };

  const sanitized = sanitizeApexChartOptions(merged, effectiveUnit.value, isDark.value);

  if (effectiveUnit.value === 'currency') {
    const currencyOpts = { currencyLabel: resolvedCurrencyLabel.value };
    const formatCurrency = (val) => formatAiMetricValue(val, 'currency', currencyOpts);
    const isHorizontal = Boolean(sanitized.plotOptions?.bar?.horizontal);

    if (typeof raw.tooltip?.y?.formatter !== 'function' && sanitized.tooltip?.y) {
      sanitized.tooltip.y.formatter = formatCurrency;
    }
    if (!isCircularType.value) {
      if (isHorizontal) {
        if (typeof raw.xaxis?.labels?.formatter !== 'function' && sanitized.xaxis?.labels) {
          sanitized.xaxis.labels.formatter = formatCurrency;
        }
      } else if (Array.isArray(sanitized.yaxis)) {
        sanitized.yaxis = sanitized.yaxis.map((y, idx) => {
          const rawY = Array.isArray(raw.yaxis) ? raw.yaxis[idx] : null;
          if (typeof rawY?.labels?.formatter !== 'function' && y?.labels) {
            return { ...y, labels: { ...y.labels, formatter: formatCurrency } };
          }
          return y;
        });
      } else if (typeof raw.yaxis?.labels?.formatter !== 'function' && sanitized.yaxis?.labels) {
        sanitized.yaxis.labels.formatter = formatCurrency;
      }

      if (sanitized.dataLabels?.enabled && typeof raw.dataLabels?.formatter !== 'function') {
        sanitized.dataLabels.formatter = formatCurrency;
      }
    } else if (resolvedType.value === 'donut' && sanitized.plotOptions?.pie?.donut?.labels) {
      const donutLabels = sanitized.plotOptions.pie.donut.labels;
      const rawDonutLabels = raw.plotOptions?.pie?.donut?.labels;
      if (typeof rawDonutLabels?.value?.formatter !== 'function' && donutLabels.value) {
        donutLabels.value.formatter = formatCurrency;
      }
      if (typeof rawDonutLabels?.total?.formatter !== 'function' && donutLabels.total) {
        donutLabels.total.formatter = (w) => {
          const totals = w?.globals?.seriesTotals;
          if (!Array.isArray(totals) || totals.length === 0) return formatCurrency(0);
          const sum = totals.reduce((acc, n) => acc + toFiniteNumber(n, 0), 0);
          return formatCurrency(sum);
        };
      }
    }
  }

  return sanitized;
});

const renderKey = computed(() => {
  const themeKey = isDark.value ? 'dark' : 'light';
  const len = safeSeries.value.length;
  const catLen = safeLabels.value.length;
  return `${resolvedType.value}-${themeKey}-${effectiveUnit.value}-${resolvedCurrencyLabel.value}-${len}-${catLen}`;
});

watch(
  () => props.chartType,
  () => {
    localTypeOverride.value = null;
  }
);

watch(
  () => [props.series, props.categories, isDark.value],
  () => {
    nextTick(() => {
      if (apexRef.value && typeof apexRef.value.updateOptions === 'function') {
        try {
          apexRef.value.updateOptions(safeOptions.value, false, true);
        } catch {
          // renderKey handles clean remount if structure changed
        }
      }
    });
  }
);

function scheduleResize() {
  if (resizeTimer) clearTimeout(resizeTimer);
  resizeTimer = setTimeout(() => {
    const chartInstance = apexRef.value?.chart;
    if (chartInstance && typeof chartInstance.resize === 'function') {
      try {
        chartInstance.resize();
      } catch {
        // Ignore transient resize errors during unmount
      }
    } else if (typeof window !== 'undefined') {
      window.dispatchEvent(new Event('resize'));
    }
  }, 80);
}

onMounted(() => {
  if (typeof ResizeObserver !== 'undefined' && wrapperRef.value) {
    resizeObserver = new ResizeObserver((entries) => {
      const w = entries?.[0]?.contentRect?.width || 0;
      if (w > 0 && Math.abs(w - containerWidth.value) > 4) {
        containerWidth.value = w;
        scheduleResize();
      }
    });
    resizeObserver.observe(wrapperRef.value);
  }
});

onBeforeUnmount(() => {
  if (resizeObserver) {
    resizeObserver.disconnect();
    resizeObserver = null;
  }
  if (resizeTimer) {
    clearTimeout(resizeTimer);
    resizeTimer = null;
  }
});
</script>

<style scoped>
.ai-apex-chart-wrap {
  width: 100%;
  min-width: 0;
  position: relative;
}

.ai-apex-title-group {
  flex: 1 1 160px;
}

.ai-apex-skeleton {
  background: rgba(var(--v-theme-surface), 0.72);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}

.ai-apex-chart-wrap--dark .ai-apex-skeleton {
  background: rgba(15, 23, 42, 0.72);
  border-color: rgba(66, 165, 245, 0.2) !important;
}

.ai-apex-empty {
  background: rgba(var(--v-theme-surface), 0.45);
  border-style: dashed !important;
  border-color: rgba(var(--v-theme-on-surface), 0.14) !important;
}

.ai-apex-chart-wrap--dark .ai-apex-empty {
  background: rgba(15, 23, 42, 0.55);
  border-color: rgba(66, 165, 245, 0.24) !important;
}

.ai-apex-canvas {
  width: 100%;
  overflow: hidden;
}

.ai-chart-type-toggle {
  height: 26px !important;
}
</style>
