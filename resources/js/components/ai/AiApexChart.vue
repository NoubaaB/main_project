<template>
  <div
    ref="wrapperRef"
    class="ai-apex-chart-wrap"
    :class="{
      'ai-apex-chart-wrap--framed': framed,
      'ai-apex-chart-wrap--dark': isDark,
      'ai-apex-chart-wrap--narrow': isNarrowChart,
    }"
  >
    <!-- Responsive Header Toolbar -->
    <div
      v-if="showHeader"
      class="ai-apex-header d-flex align-center justify-space-between flex-wrap ga-2"
      :class="{ 'ai-apex-header--bordered': framed }"
    >
      <div class="ai-apex-title-group d-flex align-center ga-2 min-w-0">
        <div class="ai-apex-icon-badge d-flex align-center justify-center flex-shrink-0">
          <v-icon size="16" color="#42A5F5">{{ headerIcon }}</v-icon>
        </div>
        <div class="min-w-0 flex-grow-1">
          <div
            v-if="title"
            class="ai-apex-title text-subtitle-2 font-weight-bold text-truncate"
            :title="title"
          >
            {{ title }}
          </div>
          <div
            v-if="subtitle"
            class="ai-apex-subtitle text-caption text-truncate"
            :title="subtitle"
          >
            {{ subtitle }}
          </div>
        </div>
      </div>

      <div class="ai-apex-toolbar d-flex align-center flex-wrap ga-2 flex-shrink-0">
        <v-chip
          v-if="unitBadgeText"
          size="x-small"
          color="#42A5F5"
          variant="tonal"
          class="ai-apex-unit-chip font-weight-bold"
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
          <v-btn
            value="bar"
            size="x-small"
            class="ai-chart-toggle-btn"
            :title="$t('chart_bar')"
            :aria-label="$t('chart_bar')"
          >
            <v-icon size="14">mdi-chart-bar</v-icon>
          </v-btn>
          <v-btn
            value="line"
            size="x-small"
            class="ai-chart-toggle-btn"
            :title="$t('chart_line')"
            :aria-label="$t('chart_line')"
          >
            <v-icon size="14">mdi-chart-line</v-icon>
          </v-btn>
          <v-btn
            value="area"
            size="x-small"
            class="ai-chart-toggle-btn"
            :title="$t('chart_area')"
            :aria-label="$t('chart_area')"
          >
            <v-icon size="14">mdi-chart-areaspline</v-icon>
          </v-btn>
        </v-btn-toggle>

        <v-btn
          v-if="hasChartData && !loading"
          type="button"
          icon
          size="x-small"
          variant="tonal"
          color="#42A5F5"
          rounded="lg"
          class="ai-chart-export-btn"
          :loading="exportingPng"
          :title="$t('ai_chart_export_png')"
          :aria-label="$t('ai_chart_export_png')"
          @click.stop="exportChartPng"
        >
          <v-icon size="15">mdi-download-outline</v-icon>
        </v-btn>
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
      <div class="d-flex align-center justify-space-between ga-2">
        <v-skeleton-loader type="heading" width="38%" height="18" class="app-skel-cell" />
        <v-skeleton-loader type="chip" width="72" height="22" class="app-skel-cell" />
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
      <v-avatar size="46" color="#42A5F5" variant="tonal" class="mb-2">
        <v-icon size="22" color="#42A5F5">mdi-chart-box-outline</v-icon>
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
  framed: {
    type: Boolean,
    default: true,
  },
});

const theme = useTheme();
const wrapperRef = ref(null);
const apexRef = ref(null);
const localTypeOverride = ref(null);
const containerWidth = ref(0);
const exportingPng = ref(false);
const prefersReducedMotion = ref(false);

let resizeObserver = null;
let resizeTimer = null;
let resizeRaf = null;
let motionQuery = null;

const isDark = computed(() => Boolean(theme?.global?.current?.value?.dark));
const isNarrowChart = computed(() => containerWidth.value > 0 && containerWidth.value < 440);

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

const showHeader = computed(() =>
  Boolean(props.title || props.subtitle || props.allowTypeSwitch || (hasChartData.value && !props.loading))
);

const safeLabels = computed(() => {
  if (isCircularType.value) {
    return extractCircularLabels(props.series, props.categories);
  }
  return (Array.isArray(props.categories) ? props.categories : []).map(c => String(c ?? ''));
});

const safeOptions = computed(() => {
  const raw = props.options && typeof props.options === 'object' ? props.options : {};
  const narrow = isNarrowChart.value;
  const dark = isDark.value;

  const textPrimary = dark ? '#F1F5F9' : '#0F172A';
  const textSecondary = dark ? '#94A3B8' : '#475569';
  const gridBorder = dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)';
  const surfaceBorder = dark ? '#131B2E' : '#FFFFFF';

  const merged = {
    ...raw,
    chart: {
      ...(raw.chart || {}),
      type: resolvedType.value,
      stacked: props.stacked || normalizedTypeMeta.value.isStacked,
      toolbar: {
        ...(raw.chart?.toolbar || {}),
        // Our custom header toolbar handles PNG download & type switching cleanly without colliding with legends
        show: raw.chart?.toolbar?.show ?? false,
      },
      animations: {
        ...(raw.chart?.animations || {}),
        enabled: !prefersReducedMotion.value && (raw.chart?.animations?.enabled ?? true),
        speed: 320,
      },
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

  const sanitized = sanitizeApexChartOptions(merged, effectiveUnit.value, dark);

  // Enhance Dark/Light legibility and container-width responsiveness
  sanitized.chart = {
    ...sanitized.chart,
    foreColor: textPrimary,
  };

  sanitized.legend = {
    ...(sanitized.legend || {}),
    position: raw.legend?.position || (isCircularType.value || narrow ? 'bottom' : 'top'),
    horizontalAlign: narrow ? 'center' : (raw.legend?.horizontalAlign || 'center'),
    fontSize: narrow ? '11px' : '12px',
    fontWeight: 600,
    labels: {
      ...(sanitized.legend?.labels || {}),
      colors: textPrimary,
    },
    itemMargin: {
      horizontal: narrow ? 6 : 10,
      vertical: narrow ? 3 : 4,
    },
  };

  if (isCircularType.value && (resolvedType.value === 'donut' || resolvedType.value === 'pie' || resolvedType.value === 'polarArea')) {
    sanitized.stroke = {
      ...(sanitized.stroke || {}),
      colors: [surfaceBorder],
    };
  }

  if (!isCircularType.value) {
    sanitized.grid = {
      ...(sanitized.grid || {}),
      borderColor: gridBorder,
      padding: {
        top: 4,
        right: narrow ? 6 : 12,
        bottom: 0,
        left: narrow ? 4 : 10,
        ...(raw.grid?.padding || {}),
      },
    };

    if (sanitized.xaxis?.labels) {
      sanitized.xaxis.labels = {
        ...sanitized.xaxis.labels,
        rotate: narrow ? -32 : (raw.xaxis?.labels?.rotate ?? -20),
        maxHeight: narrow ? 54 : (raw.xaxis?.labels?.maxHeight ?? 68),
        trim: true,
        style: {
          ...(sanitized.xaxis.labels.style || {}),
          fontSize: narrow ? '10.5px' : '11px',
          colors: textSecondary,
        },
      };
    }

    const polishYAxis = (y) => {
      if (!y || typeof y !== 'object') return y;
      return {
        ...y,
        labels: {
          ...(y.labels || {}),
          style: {
            ...(y.labels?.style || {}),
            fontSize: narrow ? '10.5px' : '11px',
            colors: textSecondary,
          },
        },
      };
    };

    if (Array.isArray(sanitized.yaxis)) {
      sanitized.yaxis = sanitized.yaxis.map(polishYAxis);
    } else if (sanitized.yaxis) {
      sanitized.yaxis = polishYAxis(sanitized.yaxis);
    }
  }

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

async function exportChartPng() {
  const chartInstance = apexRef.value?.chart;
  if (!chartInstance || typeof chartInstance.dataURI !== 'function' || exportingPng.value) return;
  exportingPng.value = true;
  try {
    const res = await chartInstance.dataURI({ scale: 2 });
    const uri = res?.imgURI;
    if (!uri) return;
    const link = document.createElement('a');
    const safeName = String(props.title || 'ai_chart')
      .toLowerCase()
      .replace(/[^a-z0-9_-]+/g, '_')
      .replace(/^_+|_+$/g, '') || 'ai_chart';
    link.href = uri;
    link.setAttribute('download', `${safeName}.png`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
  } catch {
    // Ignore transient chart export errors
  } finally {
    exportingPng.value = false;
  }
}

watch(
  () => props.chartType,
  () => {
    localTypeOverride.value = null;
  }
);

watch(
  () => [props.series, props.categories, isDark.value, isNarrowChart.value],
  () => {
    nextTick(() => {
      if (apexRef.value && typeof apexRef.value.updateOptions === 'function') {
        try {
          apexRef.value.updateOptions(safeOptions.value, false, false);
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
    resizeTimer = null;
  }, 60);
}

function handleMotionChange(e) {
  prefersReducedMotion.value = Boolean(e?.matches);
}

onMounted(() => {
  if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
    motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    prefersReducedMotion.value = motionQuery.matches;
    if (typeof motionQuery.addEventListener === 'function') {
      motionQuery.addEventListener('change', handleMotionChange);
    }
  }

  if (wrapperRef.value) {
    containerWidth.value = wrapperRef.value.getBoundingClientRect().width || 0;
  }

  if (typeof ResizeObserver !== 'undefined' && wrapperRef.value) {
    resizeObserver = new ResizeObserver((entries) => {
      const w = entries?.[0]?.contentRect?.width || 0;
      if (w > 0 && Math.abs(w - containerWidth.value) > 2) {
        if (resizeRaf) cancelAnimationFrame(resizeRaf);
        resizeRaf = requestAnimationFrame(() => {
          containerWidth.value = w;
          scheduleResize();
          resizeRaf = null;
        });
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
  if (resizeRaf) {
    cancelAnimationFrame(resizeRaf);
    resizeRaf = null;
  }
  if (motionQuery && typeof motionQuery.removeEventListener === 'function') {
    motionQuery.removeEventListener('change', handleMotionChange);
    motionQuery = null;
  }
});
</script>

<style scoped>
.ai-apex-chart-wrap {
  container-type: inline-size;
  container-name: ai-chart;
  width: 100%;
  min-width: 0;
  position: relative;
}

.ai-apex-chart-wrap--framed {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.13));
  border-radius: 16px;
  padding: 14px 16px;
  box-shadow: var(--ai-card-shadow, 0 1px 3px rgba(15, 23, 42, 0.04));
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-apex-chart-wrap--dark.ai-apex-chart-wrap--framed {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
  box-shadow: var(--ai-card-shadow, 0 4px 16px rgba(0, 0, 0, 0.28));
}

.ai-apex-header {
  margin-bottom: 10px;
}

.ai-apex-header--bordered {
  padding-bottom: 10px;
  border-bottom: 1px solid var(--ai-border, rgba(21, 101, 192, 0.10));
}

.ai-apex-chart-wrap--dark .ai-apex-header--bordered {
  border-bottom-color: var(--ai-border, rgba(66, 165, 245, 0.14));
}

.ai-apex-icon-badge {
  width: 28px;
  height: 28px;
  border-radius: 9px;
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.12));
}

.ai-apex-title-group {
  flex: 1 1 160px;
  min-width: 0;
}

.ai-apex-title {
  color: var(--ai-text-primary, #0F172A);
  line-height: 1.3;
}

.ai-apex-chart-wrap--dark .ai-apex-title {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-apex-subtitle {
  color: var(--ai-text-muted, #64748B);
  line-height: 1.3;
}

.ai-apex-chart-wrap--dark .ai-apex-subtitle {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-apex-unit-chip {
  font-variant-numeric: tabular-nums;
}

.ai-apex-toolbar {
  max-width: 100%;
}

.ai-chart-type-toggle {
  height: 28px !important;
  border-color: var(--ai-border, rgba(21, 101, 192, 0.18)) !important;
  background: var(--ai-surface-subtle, #F1F5F9);
}

.ai-apex-chart-wrap--dark .ai-chart-type-toggle {
  border-color: var(--ai-border, rgba(66, 165, 245, 0.22)) !important;
  background: var(--ai-surface-elevated, #1E293B);
}

.ai-chart-toggle-btn,
.ai-chart-export-btn {
  transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1), background-color 150ms ease;
}

.ai-chart-toggle-btn:active,
.ai-chart-export-btn:active {
  transform: scale(0.96);
}

.ai-chart-export-btn {
  width: 28px !important;
  height: 28px !important;
}

.ai-apex-skeleton {
  background: var(--ai-surface-subtle, #F8FAFC);
  border-color: var(--ai-border, rgba(21, 101, 192, 0.12)) !important;
}

.ai-apex-chart-wrap--dark .ai-apex-skeleton {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18)) !important;
}

.ai-apex-empty {
  background: var(--ai-surface-subtle, #F8FAFC);
  border-style: dashed !important;
  border-color: var(--ai-border-strong, rgba(21, 101, 192, 0.24)) !important;
}

.ai-apex-chart-wrap--dark .ai-apex-empty {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border-strong, rgba(66, 165, 245, 0.26)) !important;
}

.ai-apex-canvas {
  width: 100%;
  overflow: hidden;
  font-variant-numeric: tabular-nums;
}

.ai-apex-canvas :deep(.apexcharts-legend-text) {
  color: var(--ai-text-primary, #0F172A) !important;
}

.ai-apex-chart-wrap--dark .ai-apex-canvas :deep(.apexcharts-legend-text) {
  color: var(--ai-text-secondary, #CBD5E1) !important;
}

.ai-apex-canvas :deep(.apexcharts-tooltip) {
  border-radius: 10px !important;
  box-shadow: 0 10px 26px rgba(15, 23, 42, 0.18) !important;
}

@container ai-chart (max-width: 440px) {
  .ai-apex-chart-wrap--framed {
    padding: 12px;
    border-radius: 14px;
  }

  .ai-apex-title-group {
    flex-basis: 100%;
  }

  .ai-apex-toolbar {
    width: 100%;
    justify-content: flex-end;
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-apex-chart-wrap--framed,
  .ai-chart-toggle-btn,
  .ai-chart-export-btn {
    transition-duration: 0.01ms !important;
  }

  .ai-chart-toggle-btn:active,
  .ai-chart-export-btn:active {
    transform: none !important;
  }
}
</style>
