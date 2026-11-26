<template>
  <v-card class="ai-chart-card rounded-xl border pa-3 pa-sm-4" elevation="0">
    <!-- Loading Skeleton State (Zero CLS, Light/Dark Adaptive) -->
    <template v-if="loading">
      <div class="d-flex align-center justify-space-between ga-2 mb-3 flex-wrap">
        <div class="d-flex flex-column ga-2 flex-grow-1" style="min-width: 140px;">
          <div class="text-caption text-charge font-weight-medium">{{ $t('ai_loading_chart') }}</div>
          <v-skeleton-loader type="heading" width="55%" class="app-skel-cell" />
          <v-skeleton-loader type="text" width="35%" class="app-skel-cell" />
        </div>
        <div class="d-flex align-center ga-2">
          <v-skeleton-loader type="button" width="96" height="28" class="app-skel-cell" />
          <v-skeleton-loader type="button" width="76" height="28" class="app-skel-cell" />
        </div>
      </div>

      <div class="ai-kpi-grid mb-3">
        <div
          v-for="k in 4"
          :key="'kpi-skel-' + k"
          class="ai-kpi-tile rounded-xl border pa-3 d-flex align-center ga-2"
        >
          <v-skeleton-loader type="avatar" width="34" height="34" class="app-skel-cell flex-shrink-0" />
          <div class="d-flex flex-column ga-2 flex-grow-1" style="min-width: 0;">
            <v-skeleton-loader type="text" width="60%" class="app-skel-cell" />
            <v-skeleton-loader type="heading" width="80%" class="app-skel-cell" />
          </div>
        </div>
      </div>

      <v-skeleton-loader type="image" height="250" class="rounded-xl app-skel-transparent" />
    </template>

    <!-- Loaded Chart + KPIs + Table -->
    <template v-else-if="hasValidChartData">
      <!-- Header Toolbar -->
      <div class="d-flex align-start justify-space-between ga-2 mb-3 flex-wrap">
        <div class="ai-chart-title-col" style="min-width: 0; flex: 1 1 180px;">
          <div class="d-flex align-center ga-2 flex-wrap">
            <v-icon size="18" color="#42A5F5" class="flex-shrink-0">mdi-chart-box-outline</v-icon>
            <span
              class="text-subtitle-2 font-weight-bold ai-wrap-anywhere"
              dir="auto"
              :title="chart.title"
            >
              {{ chart.title || $t('analytics_statistics') }}
            </span>
            <v-chip
              v-if="fiscalBadgeInfo"
              size="x-small"
              :color="fiscalBadgeInfo.appliesTva ? '#1565C0' : '#42A5F5'"
              variant="tonal"
              class="font-weight-bold flex-shrink-0"
            >
              <v-icon start size="12">{{ fiscalBadgeInfo.appliesTva ? 'mdi-percent-outline' : 'mdi-shield-check-outline' }}</v-icon>
              {{ fiscalBadgeInfo.text }}
            </v-chip>
          </div>
          <div v-if="chart.subtitle" class="text-caption text-medium-emphasis mt-1 ai-wrap-anywhere" dir="auto">
            {{ chart.subtitle }}
          </div>
        </div>

        <!-- View & 12-Type Chart Controls -->
        <div class="d-flex align-center ga-1 flex-wrap ai-chart-controls" style="min-width: 0; max-width: 100%;">
          <!-- Quick Chart Type Toggle (4 core + Menu for all 12 types) -->
          <template v-if="viewMode === 'chart'">
            <v-btn-toggle
              v-model="quickToggleProxy"
              density="compact"
              variant="outlined"
              color="#42A5F5"
              rounded="lg"
              divided
              class="ai-chart-type-toggle"
            >
              <v-btn value="bar" size="x-small" :title="$t('chart_bar')" class="px-2">
                <v-icon size="15">mdi-chart-bar</v-icon>
              </v-btn>
              <v-btn value="line" size="x-small" :title="$t('chart_line')" class="px-2">
                <v-icon size="15">mdi-chart-line</v-icon>
              </v-btn>
              <v-btn value="area" size="x-small" :title="$t('chart_area')" class="px-2">
                <v-icon size="15">mdi-chart-areaspline</v-icon>
              </v-btn>
              <v-btn
                v-if="canRenderCircular"
                value="donut"
                size="x-small"
                :title="$t('chart_donut')"
                class="px-2"
              >
                <v-icon size="15">mdi-chart-donut</v-icon>
              </v-btn>
            </v-btn-toggle>

            <!-- 12-Type Selector Menu -->
            <v-menu location="bottom end">
              <template #activator="{ props: typeMenuProps }">
                <v-btn
                  v-bind="typeMenuProps"
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="lg"
                  height="28"
                  class="text-none px-2 font-weight-bold"
                  :title="$t(activeTypeMeta.labelKey)"
                >
                  <v-icon size="14" start>{{ activeTypeMeta.icon }}</v-icon>
                  <span class="d-none d-sm-inline">{{ $t(activeTypeMeta.labelKey) }}</span>
                  <v-icon size="13" end>mdi-chevron-down</v-icon>
                </v-btn>
              </template>
              <v-list density="compact" rounded="lg" elevation="8" max-height="340">
                <v-list-item
                  v-for="opt in availableTypeOptions"
                  :key="opt.value"
                  :active="activeType === opt.value"
                  color="#42A5F5"
                  @click="activeType = opt.value"
                >
                  <template #prepend>
                    <v-icon size="16" :color="activeType === opt.value ? '#42A5F5' : undefined">{{ opt.icon }}</v-icon>
                  </template>
                  <v-list-item-title class="text-caption font-weight-medium">{{ $t(opt.labelKey) }}</v-list-item-title>
                </v-list-item>
              </v-list>
            </v-menu>
          </template>

          <!-- Chart / Table Mode Toggle -->
          <v-btn-toggle
            v-model="viewMode"
            mandatory
            density="compact"
            variant="outlined"
            color="#42A5F5"
            rounded="lg"
            divided
          >
            <v-btn value="chart" size="x-small" class="text-none px-2">
              <v-icon size="14" start>mdi-chart-bar</v-icon>
              <span>{{ $t('chart') }}</span>
            </v-btn>
            <v-btn value="table" size="x-small" class="text-none px-2">
              <v-icon size="14" start>mdi-table</v-icon>
              <span>{{ $t('table') }}</span>
            </v-btn>
          </v-btn-toggle>

          <!-- CSV Download -->
          <v-btn
            icon
            size="x-small"
            variant="tonal"
            color="#42A5F5"
            rounded="lg"
            :title="$t('export_csv')"
            @click="exportCsv"
          >
            <v-icon size="15">mdi-download</v-icon>
          </v-btn>
        </div>
      </div>

      <!-- KPI Metric Cards Row -->
      <div v-if="computedKpis.length" class="ai-kpi-grid mb-3">
        <div
          v-for="(kpi, idx) in computedKpis"
          :key="'kpi-' + idx"
          class="ai-kpi-tile rounded-xl border pa-3 d-flex align-start ga-2"
        >
          <div
            class="ai-kpi-icon-box rounded-lg d-flex align-center justify-center flex-shrink-0"
            :style="{ backgroundColor: hexToRgba(kpi.color || '#42A5F5', 0.14), color: kpi.color || '#42A5F5' }"
          >
            <v-icon size="18">{{ kpi.icon || 'mdi-chart-box-outline' }}</v-icon>
          </div>
          <div style="min-width: 0; flex: 1 1 auto;">
            <div
              class="text-caption text-medium-emphasis ai-kpi-label"
              :title="kpi.label"
              dir="auto"
            >
              {{ kpi.label }}
            </div>
            <div
              class="text-subtitle-2 font-weight-bold tabular-nums ai-kpi-val"
              :style="{ color: kpi.negative ? '#DC2626' : (kpi.color || 'inherit') }"
              :title="formatKpiValue(kpi)"
            >
              <bdi dir="ltr">{{ formatKpiValue(kpi) }}</bdi>
            </div>
          </div>
        </div>
      </div>

      <!-- ApexCharts View -->
      <div v-if="viewMode === 'chart'" class="ai-apex-wrapper" :style="{ minHeight: resolvedHeight + 'px' }">
        <apexchart
          :key="chartRenderKey"
          :type="apexChartPropType"
          :height="resolvedHeight"
          :options="apexOptions"
          :series="apexSeries"
        />
      </div>

      <!-- Data Table View (Paginated for 1,000+ rows perf) -->
      <div v-else class="ai-chart-table-wrap">
        <div class="d-flex align-center justify-space-between mb-2 ga-2 flex-wrap">
          <span class="text-caption text-medium-emphasis tabular-nums">
            {{ $t('ai_showing_rows', { shown: paginatedRows.length, total: normalizedTable.rows.length }) }}
          </span>
          <div v-if="totalTablePages > 1" class="d-flex align-center ga-1">
            <v-btn
              size="x-small"
              variant="tonal"
              color="#42A5F5"
              rounded="lg"
              :disabled="tablePage <= 1"
              @click="tablePage--"
            >
              {{ $t('ai_previous_page') }}
            </v-btn>
            <span class="text-caption font-weight-medium px-2 tabular-nums">
              {{ $t('ai_page_info', { page: tablePage, total: totalTablePages }) }}
            </span>
            <v-btn
              size="x-small"
              variant="tonal"
              color="#42A5F5"
              rounded="lg"
              :disabled="tablePage >= totalTablePages"
              @click="tablePage++"
            >
              {{ $t('ai_next_page') }}
            </v-btn>
          </div>
        </div>

        <v-table density="compact" fixed-header height="240" class="rounded-lg border ai-data-table">
          <thead>
            <tr>
              <th
                v-for="(hdr, hIdx) in normalizedTable.headers"
                :key="'th-' + hIdx"
                :class="[isNumericColumn(hIdx) ? 'text-end' : 'text-start', 'font-weight-bold text-caption text-no-wrap']"
              >
                <span class="text-no-wrap">{{ hdr }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, rIdx) in paginatedRows" :key="'tr-' + rIdx">
              <td
                v-for="(cell, cIdx) in row"
                :key="'td-' + rIdx + '-' + cIdx"
                :class="[isNumericColumn(cIdx) ? 'text-end tabular-nums font-weight-medium' : 'text-start']"
              >
                <bdi v-if="isNoWrapCell(cell, cIdx)" dir="ltr" class="text-no-wrap tabular-nums">{{ formatTableCell(cell, cIdx) }}</bdi>
                <span v-else class="ai-wrap-anywhere" dir="auto">{{ formatTableCell(cell, cIdx) }}</span>
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>

      <!-- Analytical Insight Takeaway Strip -->
      <div
        v-if="chart.insight"
        class="ai-chart-insight mt-3 px-3 py-2 rounded-lg border d-flex align-start ga-2"
      >
        <v-icon size="16" color="#42A5F5" class="flex-shrink-0 mt-0-5">mdi-lightbulb-on-outline</v-icon>
        <div class="text-caption ai-wrap-anywhere" dir="auto" style="line-height: 1.45;">
          <strong class="text-charge">{{ $t('ai_chart_insight') }}:</strong>
          <span class="ms-1">{{ chart.insight }}</span>
        </div>
      </div>
    </template>
  </v-card>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useCompanySettings } from '@/stores/CompanySettings';
import enApexLocale from '@/locales/en/apexcharts.json';
import frApexLocale from '@/locales/fr/apexcharts.json';
import esApexLocale from '@/locales/es/apexcharts.json';

const apexLocales = {
  en: enApexLocale,
  fr: frApexLocale,
  es: esApexLocale,
};

const CHART_PALETTE = [
  '#42A5F5',
  '#1565C0',
  '#00897B',
  '#E65100',
  '#7E57C2',
  '#00838F',
  '#F9A825',
  '#388E3C',
  '#EC407A',
  '#5C6BC0',
  '#26C6DA',
  '#8D6E63',
];

const CHART_TYPE_OPTIONS = [
  { value: 'bar', icon: 'mdi-chart-bar', labelKey: 'chart_bar' },
  { value: 'horizontalBar', icon: 'mdi-chart-gantt', labelKey: 'chart_horizontal_bar' },
  { value: 'stackedBar', icon: 'mdi-chart-bar-stacked', labelKey: 'chart_stacked_bar' },
  { value: 'line', icon: 'mdi-chart-line', labelKey: 'chart_line' },
  { value: 'area', icon: 'mdi-chart-areaspline', labelKey: 'chart_area' },
  { value: 'donut', icon: 'mdi-chart-donut', labelKey: 'chart_donut' },
  { value: 'pie', icon: 'mdi-chart-pie', labelKey: 'chart_pie' },
  { value: 'radialBar', icon: 'mdi-gauge', labelKey: 'chart_radial' },
  { value: 'radar', icon: 'mdi-hexagon-outline', labelKey: 'chart_radar' },
  { value: 'mixed', icon: 'mdi-chart-timeline-variant', labelKey: 'chart_mixed' },
  { value: 'treemap', icon: 'mdi-view-grid-outline', labelKey: 'chart_treemap' },
  { value: 'scatter', icon: 'mdi-chart-scatter-plot', labelKey: 'chart_scatter' },
];

const VALID_CHART_TYPES = CHART_TYPE_OPTIONS.map((o) => o.value);

function normalizeChartType(rawType, chartObj = null) {
  const lower = String(rawType || 'bar').trim().toLowerCase();
  const aliasMap = {
    bar: 'bar',
    column: 'bar',
    horizontalbar: 'horizontalBar',
    horizontal_bar: 'horizontalBar',
    'horizontal-bar': 'horizontalBar',
    hbar: 'horizontalBar',
    stackedbar: 'stackedBar',
    stacked_bar: 'stackedBar',
    'stacked-bar': 'stackedBar',
    stacked: 'stackedBar',
    line: 'line',
    area: 'area',
    donut: 'donut',
    doughnut: 'donut',
    pie: 'pie',
    radialbar: 'radialBar',
    radial_bar: 'radialBar',
    'radial-bar': 'radialBar',
    radial: 'radialBar',
    gauge: 'radialBar',
    radar: 'radar',
    spider: 'radar',
    mixed: 'mixed',
    combo: 'mixed',
    composed: 'mixed',
    treemap: 'treemap',
    tree_map: 'treemap',
    'tree-map': 'treemap',
    scatter: 'scatter',
    bubble: 'scatter',
  };
  let resolved = aliasMap[lower] || 'bar';
  if (resolved === 'bar' && chartObj?.horizontal) resolved = 'horizontalBar';
  else if (resolved === 'bar' && chartObj?.stacked) resolved = 'stackedBar';
  return VALID_CHART_TYPES.includes(resolved) ? resolved : 'bar';
}

function roundMetric(val) {
  const num = Number(val);
  return Number.isFinite(num) ? Math.round((num + Number.EPSILON) * 100) / 100 : 0;
}

function extractPointY(pt) {
  if (pt === null || pt === undefined) return 0;
  if (typeof pt === 'number') return roundMetric(pt);
  if (Array.isArray(pt)) return roundMetric(pt[1] ?? pt[0]);
  if (typeof pt === 'object') return roundMetric(pt.y ?? pt.value ?? pt.v ?? 0);
  return roundMetric(pt);
}

function extractPointX(pt, idx, categories = []) {
  if (Array.isArray(pt) && pt.length >= 2) return pt[0];
  if (pt && typeof pt === 'object' && pt.x !== undefined && pt.x !== null) return pt.x;
  if (categories[idx] !== undefined) return categories[idx];
  return idx + 1;
}

export default {
  name: 'AiChartRenderer',
  props: {
    chart: {
      type: Object,
      default: null,
    },
    loading: {
      type: Boolean,
      default: false,
    },
  },
  data() {
    return {
      activeType: 'bar',
      viewMode: 'chart',
      tablePage: 1,
      pageSize: 25,
    };
  },
  computed: {
    main() {
      return useMain();
    },
    companySettings() {
      return useCompanySettings();
    },
    isDark() {
      return Boolean(this.main.is_dark);
    },
    localeCode() {
      const code = this.main.lang?.code || 'en';
      return ['en', 'fr', 'es'].includes(code) ? code : 'en';
    },
    numberLocale() {
      if (this.localeCode === 'fr') return 'fr-FR';
      if (this.localeCode === 'es') return 'es-ES';
      return 'en-US';
    },
    valueFormatMode() {
      const vf = String(this.chart?.value_format || '').toLowerCase();
      if (['currency', 'weight', 'percent', 'number'].includes(vf)) return vf;
      if (this.isCurrencyChart) return 'currency';
      const text = `${this.chart?.unit || ''} ${this.chart?.title || ''}`.toLowerCase();
      if (/\b(kg|ton|tonne|weight|poids)\b/i.test(text) || String(this.chart?.unit || '').toLowerCase() === 'kg') {
        return 'weight';
      }
      if (this.chart?.unit === '%' || /\b(percent|pourcentage|taux|rate|%)\b/i.test(text)) {
        return 'percent';
      }
      return 'number';
    },
    isCurrencyChart() {
      if (!this.chart) return false;
      if (this.chart.value_format) return this.chart.value_format === 'currency';
      if (this.chart.is_currency !== undefined) return Boolean(this.chart.is_currency);
      if (this.chart.currency) return true;
      const text = `${this.chart.title || ''} ${this.chart.subtitle || ''}`.toLowerCase();
      return /(dh|mad|price|prix|montant|facture|invoice|charge|revenue|ca|solde|paiement|payment)/i.test(text);
    },
    currencyLabel() {
      if (this.valueFormatMode === 'weight') return this.chart?.unit || 'Kg';
      if (this.valueFormatMode === 'percent') return '%';
      if (this.valueFormatMode === 'number') return this.chart?.unit || '';
      return this.chart?.currency || this.chart?.unit || 'DH';
    },
    unitSuffix() {
      if (!this.currencyLabel) return '';
      return this.currencyLabel === '%' ? '%' : ` ${this.currencyLabel}`;
    },
    fiscalBadgeInfo() {
      if (!this.chart) return null;
      const explicitBadge = this.chart.fiscal_badge;
      const cs = this.companySettings;
      if (explicitBadge) {
        const applies = this.chart.applies_tva !== undefined
          ? Boolean(this.chart.applies_tva)
          : !Boolean(this.chart.dakhla_zero_tva ?? !cs.appliesTva);
        return { text: String(explicitBadge), appliesTva: applies };
      }
      if (this.chart.company_city) {
        const applies = this.chart.applies_tva !== undefined ? Boolean(this.chart.applies_tva) : cs.appliesTva;
        const rate = this.chart.default_tva_rate ?? cs.defaultTvaRate ?? (applies ? 20 : 0);
        return {
          text: applies ? `${this.chart.company_city} · TVA ${rate}%` : `${this.chart.company_city} · 0% TVA`,
          appliesTva: applies,
        };
      }
      if (this.isCurrencyChart || this.chart.dakhla_zero_tva !== undefined || this.chart.zero_tva !== undefined) {
        return {
          text: cs.tvaBadgeLabel,
          appliesTva: cs.appliesTva,
        };
      }
      return null;
    },
    chartColors() {
      const custom = this.chart?.colors;
      if (Array.isArray(custom) && custom.length > 0) {
        return custom.filter((c) => typeof c === 'string' && c.trim().length > 0);
      }
      return CHART_PALETTE;
    },
    resolvedHeight() {
      const defaultH = this.chart?.layout === 'half' ? 255 : 285;
      const raw = Number(this.chart?.height || defaultH);
      if (!Number.isFinite(raw)) return defaultH;
      return Math.min(400, Math.max(220, Math.round(raw)));
    },
    normalizedCategories() {
      const cats = Array.isArray(this.chart?.categories) ? this.chart.categories : [];
      if (cats.length > 0) {
        return cats.map((c) => (c === null || c === undefined || c === '' ? '—' : String(c)));
      }
      // Infer categories from { x, y } objects if chart omitted categories[]
      const firstSeries = Array.isArray(this.chart?.series) ? this.chart.series[0] : null;
      const pts = Array.isArray(firstSeries?.data) ? firstSeries.data : [];
      return pts.map((pt, idx) => {
        if (pt && typeof pt === 'object' && !Array.isArray(pt) && pt.x !== undefined) return String(pt.x);
        if (Array.isArray(pt) && pt.length >= 2) return String(pt[0]);
        return `#${idx + 1}`;
      });
    },
    rawSeries() {
      const raw = Array.isArray(this.chart?.series) ? this.chart.series : [];
      return raw.map((s, idx) => {
        if (typeof s === 'number') {
          return { name: `Series ${idx + 1}`, data: [roundMetric(s)], rawData: [s], type: null };
        }
        const dataArr = Array.isArray(s?.data) ? s.data : [];
        return {
          name: s?.name || `Series ${idx + 1}`,
          data: dataArr.map(extractPointY),
          rawData: dataArr,
          type: s?.type ? String(s.type).toLowerCase() : null,
        };
      });
    },
    normalizedSeries() {
      return this.rawSeries.map((s) => ({
        name: s.name,
        data: s.data,
        ...(s.type ? { type: s.type } : {}),
      }));
    },
    hasValidChartData() {
      if (!this.chart) return false;
      if (this.rawSeries.length === 0) return false;
      return this.rawSeries.some((s) => s.rawData.length > 0);
    },
    canRenderCircular() {
      return this.normalizedSeries.length >= 1 && (this.normalizedSeries[0]?.data?.length || 0) > 0;
    },
    availableTypeOptions() {
      return CHART_TYPE_OPTIONS.filter((o) => {
        if (['donut', 'pie', 'radialBar'].includes(o.value)) return this.canRenderCircular;
        return true;
      });
    },
    activeTypeMeta() {
      return CHART_TYPE_OPTIONS.find((o) => o.value === this.activeType) || CHART_TYPE_OPTIONS[0];
    },
    quickToggleProxy: {
      get() {
        return ['bar', 'line', 'area', 'donut'].includes(this.activeType) ? this.activeType : null;
      },
      set(val) {
        if (val) this.activeType = val;
      },
    },
    computedKpis() {
      if (Array.isArray(this.chart?.kpis) && this.chart.kpis.length > 0) {
        return this.chart.kpis.slice(0, 6).map((k) => ({
          ...k,
          negative: typeof k.rawValue === 'number' ? k.rawValue < 0 : (typeof k.value === 'number' && k.value < 0),
        }));
      }
      const firstSeries = this.normalizedSeries[0]?.data || [];
      if (!firstSeries.length) return [];
      const sum = firstSeries.reduce((a, b) => a + b, 0);
      const avg = sum / firstSeries.length;
      const max = Math.max(...firstSeries);
      const sfx = this.currencyLabel;
      const useInt = this.valueFormatMode === 'number' && !sfx && firstSeries.every((n) => Number.isInteger(n));
      return [
        { label: this.$t('kpi_total'), value: sum, suffix: sfx, icon: this.valueFormatMode === 'currency' ? 'mdi-cash-multiple' : 'mdi-sigma', color: '#42A5F5', negative: sum < 0, isInteger: useInt },
        { label: this.$t('kpi_average'), value: avg, suffix: sfx, icon: 'mdi-chart-line', color: '#1565C0', negative: avg < 0 },
        { label: this.$t('kpi_max'), value: max, suffix: sfx, icon: 'mdi-arrow-up-bold-circle-outline', color: '#059669', negative: max < 0 },
        { label: this.$t('kpi_count'), value: firstSeries.length, suffix: '', icon: 'mdi-counter', color: '#0284C7', isInteger: true },
      ];
    },
    radialMeta() {
      const first = this.normalizedSeries[0]?.data || [];
      const absVals = first.map((v) => Math.abs(Number(v) || 0));
      const maxVal = Math.max(...absVals, 0);
      const isPercentScale = this.valueFormatMode === 'percent' || (maxVal <= 100 && maxVal > 0 && this.currencyLabel === '%');
      const scaleMax = isPercentScale ? 100 : (maxVal > 0 ? maxVal : 100);
      const scaled = absVals.map((v) => (scaleMax > 0 ? Math.min(100, Math.round((v / scaleMax) * 1000) / 10) : 0));
      return { raw: first, scaled, isPercentScale, total: first.reduce((a, b) => a + b, 0) };
    },
    apexChartPropType() {
      if (['bar', 'horizontalBar', 'stackedBar'].includes(this.activeType)) return 'bar';
      if (this.activeType === 'mixed') return 'line';
      return this.activeType;
    },
    apexSeries() {
      if (this.activeType === 'donut' || this.activeType === 'pie') {
        const first = this.normalizedSeries[0]?.data || [];
        return first.map((v) => Math.abs(Number(v) || 0));
      }
      if (this.activeType === 'radialBar') {
        return this.radialMeta.scaled;
      }
      if (this.activeType === 'treemap') {
        return this.rawSeries.map((s) => ({
          name: s.name,
          data: s.rawData.map((pt, idx) => ({
            x: String(extractPointX(pt, idx, this.normalizedCategories)),
            y: Math.abs(extractPointY(pt)),
          })),
        }));
      }
      if (this.activeType === 'scatter') {
        return this.rawSeries.map((s) => ({
          name: s.name,
          data: s.rawData.map((pt, idx) => {
            if (Array.isArray(pt) && pt.length >= 2) {
              const xVal = Number(pt[0]);
              return { x: Number.isFinite(xVal) ? xVal : String(pt[0]), y: extractPointY(pt) };
            }
            if (pt && typeof pt === 'object' && pt.x !== undefined) {
              const xVal = Number(pt.x);
              return { x: Number.isFinite(xVal) && typeof pt.x === 'number' ? xVal : String(pt.x), y: extractPointY(pt) };
            }
            return { x: this.normalizedCategories[idx] ?? idx + 1, y: extractPointY(pt) };
          }),
        }));
      }
      if (this.activeType === 'mixed') {
        return this.normalizedSeries.map((s, idx) => {
          let sType = s.type;
          if (sType === 'bar') sType = 'column';
          if (!['column', 'line', 'area'].includes(sType)) {
            sType = idx === 0 ? 'column' : (idx === 1 ? 'line' : 'area');
          }
          return {
            name: s.name,
            type: sType,
            data: s.data,
          };
        });
      }
      return this.normalizedSeries.map((s) => ({ name: s.name, data: s.data }));
    },
    chartRenderKey() {
      return `${this.activeType}-${this.isDark ? 'd' : 'l'}-${this.localeCode}-${this.chart?.title || ''}-${this.normalizedCategories.length}-${this.normalizedSeries.length}-${this.chartColors.slice(0, 3).join('')}`;
    },
    apexOptions() {
      const textColor = this.isDark ? '#CBD5E1' : '#334155';
      const gridColor = this.isDark ? 'rgba(255,255,255,0.08)' : 'rgba(15,23,42,0.08)';
      const activeLocaleObj = apexLocales[this.localeCode] || apexLocales.en;
      const suffix = this.unitSuffix;
      const isStacked = this.activeType === 'stackedBar' || (this.activeType !== 'horizontalBar' && Boolean(this.chart?.stacked));
      const isHorizontal = this.activeType === 'horizontalBar';

      const base = {
        chart: {
          background: 'transparent',
          foreColor: textColor,
          fontFamily: 'Inter, Roboto, sans-serif',
          stacked: isStacked,
          toolbar: {
            show: true,
            tools: { download: true, selection: false, zoom: false, zoomin: false, zoomout: false, pan: false, reset: false },
          },
          locales: [activeLocaleObj],
          defaultLocale: this.localeCode,
          animations: {
            enabled: this.normalizedCategories.length <= 40,
            speed: 350,
          },
        },
        theme: {
          mode: this.isDark ? 'dark' : 'light',
        },
        colors: this.chartColors,
        legend: {
          position: 'bottom',
          fontSize: '11px',
          labels: { colors: textColor },
          itemMargin: { horizontal: 8, vertical: 4 },
        },
        dataLabels: {
          enabled: Boolean(this.chart?.show_data_labels ?? ['donut', 'pie', 'treemap'].includes(this.activeType)),
        },
        tooltip: {
          theme: this.isDark ? 'dark' : 'light',
          y: {
            formatter: (val) => `${this.formatNum(val)}${suffix}`,
          },
        },
      };

      // 1. Donut / Pie
      if (this.activeType === 'donut' || this.activeType === 'pie') {
        const total = this.apexSeries.reduce((a, b) => a + b, 0);
        return {
          ...base,
          labels: this.normalizedCategories.map((c) => this.truncateLabel(c, 28)),
          stroke: { width: 1.5, colors: [this.isDark ? '#1e293b' : '#ffffff'] },
          plotOptions: {
            pie: {
              donut: this.activeType === 'donut'
                ? {
                    size: '64%',
                    labels: {
                      show: true,
                      name: { show: true, fontSize: '12px', color: textColor },
                      value: {
                        show: true,
                        fontSize: '14px',
                        fontWeight: 700,
                        color: textColor,
                        formatter: (val) => `${this.formatNum(Number(val))}${suffix}`,
                      },
                      total: {
                        show: true,
                        label: this.$t('kpi_total'),
                        color: textColor,
                        formatter: () => `${this.formatNum(total)}${suffix}`,
                      },
                    },
                  }
                : undefined,
            },
          },
        };
      }

      // 2. Radial Bar / Gauge
      if (this.activeType === 'radialBar') {
        const { raw, isPercentScale, total } = this.radialMeta;
        return {
          ...base,
          labels: this.normalizedCategories.map((c) => this.truncateLabel(c, 24)),
          plotOptions: {
            radialBar: {
              hollow: { size: '34%' },
              track: { background: gridColor, strokeWidth: '94%' },
              dataLabels: {
                name: { fontSize: '12px', color: textColor },
                value: {
                  fontSize: '13px',
                  fontWeight: 700,
                  color: textColor,
                  formatter: (pctVal, opts) => {
                    const idx = opts?.seriesIndex;
                    const real = idx !== undefined && raw[idx] !== undefined ? raw[idx] : Number(pctVal);
                    return isPercentScale ? `${this.formatNum(real)}%` : `${this.formatNum(real)}${suffix}`;
                  },
                },
                total: {
                  show: true,
                  label: this.$t('kpi_total'),
                  color: textColor,
                  formatter: () => `${this.formatNum(total)}${suffix}`,
                },
              },
            },
          },
          tooltip: {
            theme: this.isDark ? 'dark' : 'light',
            y: {
              formatter: (pctVal, opts) => {
                const idx = opts?.seriesIndex;
                const real = idx !== undefined && raw[idx] !== undefined ? raw[idx] : Number(pctVal);
                return isPercentScale ? `${this.formatNum(real)}%` : `${this.formatNum(real)}${suffix} (${pctVal}%)`;
              },
            },
          },
        };
      }

      // 3. Radar
      if (this.activeType === 'radar') {
        return {
          ...base,
          labels: [],
          stroke: { width: 2 },
          fill: { opacity: 0.22 },
          markers: { size: 3.5 },
          xaxis: {
            categories: this.normalizedCategories.map((c) => this.truncateLabel(c, 16)),
            labels: { style: { colors: this.normalizedCategories.map(() => textColor), fontSize: '11px' } },
          },
          yaxis: {
            tickAmount: 4,
            labels: {
              style: { colors: textColor, fontSize: '10px' },
              formatter: (val) => this.formatCompactNum(val),
            },
          },
        };
      }

      // 4. Treemap
      if (this.activeType === 'treemap') {
        return {
          ...base,
          stroke: { width: 1.5, colors: [this.isDark ? '#0f172a' : '#ffffff'] },
          plotOptions: {
            treemap: {
              distributed: this.apexSeries.length <= 1,
              enableShades: true,
              shadeIntensity: 0.35,
            },
          },
          dataLabels: {
            enabled: true,
            style: { fontSize: '12px', fontWeight: 700 },
            formatter: (text, op) => [this.truncateLabel(text, 20), `${this.formatCompactNum(op.value)}${suffix}`],
          },
        };
      }

      // 5. Scatter
      if (this.activeType === 'scatter') {
        const sampleX = this.apexSeries[0]?.data?.[0]?.x;
        const isNumericX = typeof sampleX === 'number';
        return {
          ...base,
          labels: [],
          stroke: { width: 0 },
          markers: { size: 6, strokeWidth: 1.5, hover: { size: 8 } },
          grid: { borderColor: gridColor, strokeDashArray: 4, xaxis: { lines: { show: true } } },
          xaxis: {
            type: isNumericX ? 'numeric' : 'category',
            tickAmount: isNumericX ? 8 : undefined,
            labels: {
              style: { colors: textColor, fontSize: '11px' },
              formatter: (val) => (isNumericX ? this.formatCompactNum(val) : this.truncateLabel(val, 16)),
            },
            axisBorder: { color: gridColor },
            axisTicks: { color: gridColor },
          },
          yaxis: {
            labels: {
              style: { colors: textColor, fontSize: '11px' },
              formatter: (val) => this.formatCompactNum(val),
            },
          },
        };
      }

      // 6. Horizontal Bar (swapped axes!)
      if (isHorizontal) {
        return {
          ...base,
          labels: [],
          stroke: { width: 0 },
          plotOptions: {
            bar: {
              horizontal: true,
              borderRadius: 6,
              borderRadiusApplication: 'end',
              barHeight: this.normalizedCategories.length > 8 ? '68%' : '54%',
              distributed: this.apexSeries.length === 1 && this.normalizedCategories.length <= 10,
            },
          },
          fill: { opacity: 0.94 },
          grid: { borderColor: gridColor, strokeDashArray: 4 },
          xaxis: {
            categories: this.normalizedCategories,
            labels: {
              style: { colors: textColor, fontSize: '11px' },
              formatter: (val) => this.formatCompactNum(val),
            },
            axisBorder: { color: gridColor },
            axisTicks: { color: gridColor },
          },
          yaxis: {
            labels: {
              maxWidth: 155,
              style: { colors: textColor, fontSize: '11px' },
              formatter: (val) => this.truncateLabel(val, 22),
            },
          },
        };
      }

      // 7. Mixed Combo (column + line + area)
      if (this.activeType === 'mixed') {
        const seriesList = this.apexSeries;
        const widths = seriesList.map((s) => (s.type === 'column' ? 0 : s.type === 'area' ? 2 : 3));
        const opacities = seriesList.map((s) => (s.type === 'area' ? 0.28 : s.type === 'column' ? 0.88 : 1));
        let yaxisOpt = {
          labels: {
            style: { colors: textColor, fontSize: '11px' },
            formatter: (val) => this.formatCompactNum(val),
          },
        };
        if (seriesList.length === 2) {
          const max0 = Math.max(...(seriesList[0].data || [0]).map((v) => Math.abs(v)), 0);
          const max1 = Math.max(...(seriesList[1].data || [0]).map((v) => Math.abs(v)), 0);
          const ratio = max0 > 0 && max1 > 0 ? Math.max(max0 / max1, max1 / max0) : 1;
          if (ratio >= 5) {
            yaxisOpt = [
              {
                title: { text: this.truncateLabel(seriesList[0].name, 20), style: { fontSize: '11px', color: this.chartColors[0] } },
                labels: { style: { colors: textColor, fontSize: '11px' }, formatter: (v) => this.formatCompactNum(v) },
              },
              {
                opposite: true,
                title: { text: this.truncateLabel(seriesList[1].name, 20), style: { fontSize: '11px', color: this.chartColors[1] } },
                labels: { style: { colors: textColor, fontSize: '11px' }, formatter: (v) => this.formatCompactNum(v) },
              },
            ];
          }
        }
        return {
          ...base,
          labels: [],
          stroke: { curve: 'smooth', width: widths },
          plotOptions: {
            bar: {
              borderRadius: 5,
              borderRadiusApplication: 'end',
              columnWidth: this.normalizedCategories.length > 10 ? '64%' : '46%',
            },
          },
          fill: { opacity: opacities },
          markers: { size: 3 },
          grid: { borderColor: gridColor, strokeDashArray: 4 },
          xaxis: {
            categories: this.normalizedCategories,
            labels: {
              rotate: this.normalizedCategories.length > 8 ? -30 : 0,
              trim: true,
              maxHeight: 64,
              style: { colors: textColor, fontSize: '11px' },
              formatter: (val) => this.truncateLabel(val, 18),
            },
            axisBorder: { color: gridColor },
            axisTicks: { color: gridColor },
          },
          yaxis: yaxisOpt,
          tooltip: {
            shared: true,
            intersect: false,
            theme: this.isDark ? 'dark' : 'light',
            y: {
              formatter: (val) => `${this.formatNum(val)}${suffix}`,
            },
          },
        };
      }

      // 8. Standard Bar, Stacked Bar, Line, Area
      return {
        ...base,
        labels: [],
        stroke: {
          curve: 'smooth',
          width: this.activeType === 'bar' || this.activeType === 'stackedBar' ? 0 : 2.5,
        },
        markers: {
          size: this.activeType === 'line' && this.normalizedCategories.length <= 16 ? 4 : 0,
        },
        plotOptions: {
          bar: {
            borderRadius: this.activeType === 'stackedBar' ? 4 : 6,
            borderRadiusApplication: 'end',
            columnWidth: this.normalizedCategories.length > 10 ? '68%' : '48%',
          },
        },
        fill: this.activeType === 'area'
          ? {
              type: 'gradient',
              gradient: {
                shadeIntensity: 1,
                opacityFrom: 0.42,
                opacityTo: 0.04,
                stops: [0, 95, 100],
              },
            }
          : { opacity: 1 },
        grid: {
          borderColor: gridColor,
          strokeDashArray: 4,
        },
        xaxis: {
          categories: this.normalizedCategories,
          labels: {
            rotate: this.normalizedCategories.length > 8 ? -30 : 0,
            trim: true,
            maxHeight: 64,
            style: { colors: textColor, fontSize: '11px' },
            formatter: (val) => this.truncateLabel(val, 18),
          },
          axisBorder: { color: gridColor },
          axisTicks: { color: gridColor },
        },
        yaxis: {
          labels: {
            style: { colors: textColor, fontSize: '11px' },
            formatter: (val) => this.formatCompactNum(val),
          },
        },
      };
    },
    normalizedTable() {
      if (this.chart?.table && Array.isArray(this.chart.table.headers) && Array.isArray(this.chart.table.rows)) {
        return {
          headers: this.chart.table.headers,
          rows: this.chart.table.rows.map((row) =>
            Array.isArray(row)
              ? row.map((cell) => (cell && typeof cell === 'object' ? extractPointY(cell) : cell))
              : [row]
          ),
        };
      }
      const headers = ['Category', ...this.normalizedSeries.map((s) => s.name)];
      const rowCount = Math.max(
        this.normalizedCategories.length,
        ...this.normalizedSeries.map((s) => s.data.length),
        0
      );
      const rows = Array.from({ length: rowCount }, (_, rIdx) => [
        this.normalizedCategories[rIdx] ?? `#${rIdx + 1}`,
        ...this.normalizedSeries.map((s) => s.data[rIdx] ?? 0),
      ]);
      return { headers, rows };
    },
    totalTablePages() {
      return Math.max(1, Math.ceil(this.normalizedTable.rows.length / this.pageSize));
    },
    paginatedRows() {
      const start = (this.tablePage - 1) * this.pageSize;
      return this.normalizedTable.rows.slice(start, start + this.pageSize);
    },
  },
  watch: {
    chart: {
      immediate: true,
      handler(val) {
        this.activeType = normalizeChartType(val?.type, val);
        this.tablePage = 1;
      },
    },
  },
  methods: {
    truncateLabel(str, maxLen = 20) {
      const s = String(str ?? '');
      return s.length > maxLen ? s.slice(0, maxLen - 1) + '…' : s;
    },
    formatNum(num) {
      if (num === null || num === undefined || Number.isNaN(Number(num))) return '0';
      const cleaned = Math.round((Number(num) + Number.EPSILON) * 100) / 100;
      return new Intl.NumberFormat(this.numberLocale, {
        minimumFractionDigits: cleaned % 1 === 0 ? 0 : 2,
        maximumFractionDigits: 2,
      }).format(cleaned);
    },
    formatCompactNum(num) {
      if (num === null || num === undefined || Number.isNaN(Number(num))) return '0';
      const n = Number(num);
      if (Math.abs(n) >= 1000000) {
        return new Intl.NumberFormat(this.numberLocale, { notation: 'compact', maximumFractionDigits: 1 }).format(n);
      }
      return this.formatNum(n);
    },
    formatKpiValue(kpi) {
      if (kpi.value === null || kpi.value === undefined) return '—';
      if (typeof kpi.value === 'string') {
        const trimmed = kpi.value.trim();
        if (!trimmed) return '—';
        if (kpi.suffix) return kpi.suffix === '%' ? `${trimmed}%` : `${trimmed} ${kpi.suffix}`;
        return trimmed;
      }
      const num = Number(kpi.value);
      if (!Number.isFinite(num)) return '0';
      const formatted = kpi.isInteger
        ? new Intl.NumberFormat(this.numberLocale, { maximumFractionDigits: 0 }).format(num)
        : this.formatNum(num);
      const labelLower = String(kpi.label || '').toLowerCase();
      const nonCurrencyMetric = /(count|rows|categories|lots|items|nombre|nb|pct|%|rate|taux|weight|poids|kg|tonnage)/i.test(labelLower);
      const defaultCurrencySfx = (kpi.isCurrency === true || (this.isCurrencyChart && !nonCurrencyMetric && !kpi.isInteger))
        ? this.currencyLabel
        : '';
      const sfx = kpi.suffix !== undefined ? kpi.suffix : defaultCurrencySfx;
      if (!sfx) return formatted;
      return sfx === '%' ? `${formatted}%` : `${formatted} ${sfx}`;
    },
    isNumericColumn(colIdx) {
      const hdr = String(this.normalizedTable.headers[colIdx] || '').toLowerCase();
      if (/\b(date|recorded_at)\b/i.test(hdr)) return false;
      const firstRow = this.normalizedTable.rows[0];
      if (!firstRow) return colIdx > 0;
      const cell = firstRow[colIdx];
      if (typeof cell === 'number') return true;
      if (typeof cell === 'string') {
        const trimmed = cell.trim();
        if (/^-?[\d,.\s]+(\s*(dh|mad|kg|t|%))?$/i.test(trimmed)) return true;
      }
      return false;
    },
    isNoWrapCell(cell, colIdx) {
      if (typeof cell === 'number') return true;
      const s = String(cell ?? '').trim();
      if (!s) return true;
      if (/^\d{4}-\d{2}-\d{2}(?:[T\s].*)?$/.test(s)) return true;
      if (/^-?[\d,.\s]+(?:\s*(?:dh|mad|kg|t|%))?$/i.test(s)) return true;
      const hdr = String(this.normalizedTable.headers[colIdx] || '').toLowerCase();
      return /\b(id|tva|date)\b/i.test(hdr);
    },
    isCurrencyTableColumn(colIdx) {
      if (!this.isCurrencyChart || !this.currencyLabel) return false;
      const hdr = String(this.normalizedTable.headers[colIdx] || '').toLowerCase();
      if (/\b(id|index|count|rows|nbr|qty|quantit|weight|poids|kg|tonnage|tva|%|pct|rate|taux|date|year|month|day)\b/i.test(hdr)) {
        return false;
      }
      if (/(dh|mad|price|prix|montant|amount|total_ht|net|ttc|solde|balance|cout|cost|revenue|ca|paiement|payment)/i.test(hdr)) {
        return true;
      }
      return colIdx > 0 && this.normalizedTable.headers.length <= 2;
    },
    formatTableCell(cell, colIdx) {
      if (cell === null || cell === undefined || cell === '') return '—';
      if (typeof cell === 'number') {
        const hdr = String(this.normalizedTable.headers[colIdx] || '').toLowerCase();
        if (hdr === 'id' || hdr.endsWith('_id')) {
          return new Intl.NumberFormat(this.numberLocale, { maximumFractionDigits: 0 }).format(cell);
        }
        const formatted = this.formatNum(cell);
        if (this.valueFormatMode === 'percent') return `${formatted}%`;
        if (this.valueFormatMode === 'weight') return `${formatted} ${this.currencyLabel}`;
        return this.isCurrencyTableColumn(colIdx) ? `${formatted} ${this.currencyLabel}` : formatted;
      }
      const s = String(cell).trim();
      const dhMatch = s.match(/^(-?\d+(?:\.\d+)?)\s*(dh|mad)$/i);
      if (dhMatch) {
        return `${this.formatNum(Number(dhMatch[1]))} ${dhMatch[2].toUpperCase()}`;
      }
      return s;
    },
    hexToRgba(hex, alpha = 0.14) {
      if (!hex || typeof hex !== 'string' || !hex.startsWith('#')) {
        return `rgba(66, 165, 245, ${alpha})`;
      }
      const clean = hex.replace('#', '');
      const full = clean.length === 3 ? clean.split('').map((c) => c + c).join('') : clean;
      const num = parseInt(full, 16);
      if (Number.isNaN(num)) return `rgba(66, 165, 245, ${alpha})`;
      const r = (num >> 16) & 255;
      const g = (num >> 8) & 255;
      const b = num & 255;
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    },
    exportCsv() {
      const { headers, rows } = this.normalizedTable;
      const escapeCsv = (val) => {
        const s = String(val ?? '');
        if (/[",\n\r]/.test(s)) return `"${s.replaceAll('"', '""')}"`;
        return s;
      };
      const lines = [
        headers.map(escapeCsv).join(','),
        ...rows.map((r) => r.map(escapeCsv).join(',')),
      ];
      const blob = new Blob(['\uFEFF' + lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      const safeName = (this.chart?.title || 'ai_analytics').replace(/[^a-z0-9_-]+/gi, '_').slice(0, 48);
      a.download = `${safeName}.csv`;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
    },
  },
};
</script>

<style scoped>
.ai-chart-card {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  background: rgb(var(--v-theme-surface));
  min-width: 0;
  overflow: hidden;
  height: 100%;
  display: flex;
  flex-direction: column;
}

.ai-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 8px;
}

.ai-kpi-tile {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  min-width: 0;
}

.ai-kpi-icon-box {
  width: 34px;
  height: 34px;
}

.ai-kpi-label {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  line-height: 1.3;
  overflow-wrap: anywhere;
}

.ai-kpi-val {
  line-height: 1.25;
  overflow-wrap: anywhere;
}

.ai-chart-controls :deep(.v-btn-toggle) {
  max-width: 100%;
}

.ai-wrap-anywhere {
  overflow-wrap: anywhere;
  word-break: normal;
}

.ai-apex-wrapper {
  width: 100%;
  min-height: 220px;
}

.ai-chart-insight {
  background: rgba(66, 165, 245, 0.06);
  border-color: rgba(66, 165, 245, 0.24) !important;
}

.ai-data-table {
  background: transparent;
}

.ai-chart-card :deep(.app-skel-cell.v-skeleton-loader),
.ai-chart-card :deep(.app-skel-transparent.v-skeleton-loader) {
  background: transparent !important;
}

.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__bone),
.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__text),
.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__heading),
.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__chip),
.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__button),
.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__avatar),
.ai-chart-card :deep(.app-skel-transparent .v-skeleton-loader__image) {
  margin: 0 !important;
}

.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__avatar) {
  width: 100% !important;
  height: 100% !important;
  min-width: 100% !important;
  min-height: 100% !important;
}

.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__text) {
  height: 12px !important;
  border-radius: 6px !important;
}

.ai-chart-card :deep(.app-skel-cell .v-skeleton-loader__heading) {
  height: 18px !important;
  border-radius: 8px !important;
}

.ai-chart-controls :deep(.v-btn) {
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1), background-color 150ms ease;
}

.ai-chart-controls :deep(.v-btn:active) {
  transform: scale(0.97);
}

@media (prefers-reduced-motion: reduce) {
  .ai-chart-controls :deep(.v-btn) {
    transition: none !important;
  }
}
</style>
