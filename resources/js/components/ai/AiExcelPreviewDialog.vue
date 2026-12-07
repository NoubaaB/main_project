<template>
  <v-dialog
    :model-value="modelValue"
    @update:model-value="emit('update:modelValue', $event)"
    max-width="1180"
    width="95vw"
    scrollable
    :z-index="2600"
    content-class="ai-excel-preview-dialog-content"
  >
    <v-card class="ai-excel-modal rounded-xl overflow-hidden elevation-8">
      <!-- Futuristic AI Hero Header (#1565C0 -> #1E88E5 -> #42A5F5) -->
      <div class="ai-excel-hero">
        <div class="ai-excel-hero-inner d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3 min-w-0">
            <div class="ai-excel-hero-icon flex-shrink-0">
              <v-icon size="26" color="white">mdi-microsoft-excel</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <span class="ai-excel-hero-title text-truncate">
                  {{ normalizedWorkbook.fileName || $t('ai_excel_preview_title') }}
                </span>
                <v-chip
                  v-if="normalizedWorkbook.fileSizeLabel"
                  size="x-small"
                  color="white"
                  variant="outlined"
                  class="font-weight-bold"
                  style="border-color: rgba(255,255,255,0.4);"
                >
                  {{ normalizedWorkbook.fileSizeLabel }}
                </v-chip>
                <v-chip
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white"
                >
                  {{ normalizedWorkbook.sheets.length }}
                  {{ normalizedWorkbook.sheets.length === 1 ? $t('sheet') : $t('sheets') }}
                </v-chip>
              </div>
              <div class="text-caption text-white" style="opacity: 0.86;">
                {{ $t('excel_import_analysis_desc') }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-shrink-0">
            <v-btn
              v-if="normalizedWorkbook.fileName"
              size="small"
              variant="tonal"
              color="red-lighten-1"
              rounded="pill"
              prepend-icon="mdi-delete-outline"
              class="bg-white text-none font-weight-bold"
              @click="handleRemoveFile"
            >
              {{ $t('excel_remove_file') }}
            </v-btn>
            <v-btn
              icon="mdi-close"
              size="small"
              variant="text"
              color="white"
              :title="$t('close')"
              @click="emit('update:modelValue', false)"
            />
          </div>
        </div>

        <!-- Multi-Sheet Tabs Bar -->
        <div v-if="normalizedWorkbook.sheets.length > 0 && !loading" class="px-4 pb-1">
          <v-tabs
            v-model="activeSheetIdx"
            bg-color="transparent"
            color="white"
            slider-color="white"
            density="compact"
            show-arrows
            class="ai-sheet-tabs"
          >
            <v-tab
              v-for="(sheet, idx) in normalizedWorkbook.sheets"
              :key="`sheet-tab-${idx}-${sheet.name}`"
              :value="idx"
              class="text-none text-white font-weight-semibold"
            >
              <v-icon start size="15">mdi-table-large</v-icon>
              <span>{{ sheet.name }}</span>
              <v-chip
                size="x-small"
                color="white"
                variant="tonal"
                class="ml-2 font-weight-bold text-white"
              >
                {{ sheet.rowCount }}
              </v-chip>
            </v-tab>
          </v-tabs>
        </div>
      </div>

      <!-- Dialog Body -->
      <v-card-text class="pa-4 ai-excel-body">
        <!-- Skeleton Loader State (Zero CLS) -->
        <div v-if="loading" class="d-flex flex-column ga-4">
          <div class="d-flex flex-wrap ga-2">
            <v-skeleton-loader v-for="k in 5" :key="'xl-kpi-' + k" type="chip" width="136" class="app-skel-cell" />
          </div>
          <v-row dense>
            <v-col cols="12" md="6">
              <v-card class="rounded-xl border pa-3 app-skel-card" elevation="0">
                <v-skeleton-loader type="heading" width="48%" class="app-skel-cell mb-3" />
                <v-skeleton-loader v-for="r in 5" :key="'xl-stat-' + r" type="list-item-two-line" class="app-skel-cell mb-1" />
              </v-card>
            </v-col>
            <v-col cols="12" md="6">
              <v-card class="rounded-xl border pa-3 app-skel-card" elevation="0">
                <v-skeleton-loader type="heading" width="44%" class="app-skel-cell mb-3" />
                <v-skeleton-loader type="image" height="260" class="rounded-xl app-skel-transparent" />
              </v-card>
            </v-col>
          </v-row>
          <v-card class="rounded-xl border pa-3 app-skel-card" elevation="0">
            <v-skeleton-loader v-for="t in 5" :key="'xl-row-' + t" type="table-row" class="app-skel-cell" />
          </v-card>
        </div>

        <!-- Active Sheet Workspace -->
        <div v-else-if="activeSheet" class="d-flex flex-column ga-4">
          <!-- Quick Prompt Action Pills -->
          <div class="ai-quick-actions-strip pa-3 rounded-xl border d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-2">
              <v-icon size="18" color="#42A5F5">mdi-creation</v-icon>
              <span class="text-caption font-weight-bold text-high-emphasis">
                {{ $t('excel_import_analysis') }}
              </span>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <v-btn
                size="small"
                color="#42A5F5"
                variant="flat"
                rounded="pill"
                class="text-white text-none font-weight-bold"
                prepend-icon="mdi-chart-box-outline"
                @click="triggerQuickAction('analyze')"
              >
                {{ $t('ai_excel_action_analyze') }}
              </v-btn>
              <v-btn
                size="small"
                color="#42A5F5"
                variant="tonal"
                rounded="pill"
                class="text-none font-weight-bold"
                prepend-icon="mdi-link-variant"
                @click="triggerQuickAction('match_db')"
              >
                {{ $t('ai_excel_action_match_db') }}
              </v-btn>
              <v-btn
                size="small"
                color="#1565C0"
                variant="outlined"
                rounded="pill"
                class="text-none font-weight-bold"
                prepend-icon="mdi-database-import-outline"
                @click="triggerQuickAction('import')"
              >
                {{ $t('ai_excel_action_import_db') }}
              </v-btn>
            </div>
          </div>

          <!-- KPI Chips Row -->
          <div class="d-flex align-center flex-wrap ga-2">
            <v-chip color="#42A5F5" variant="tonal" size="small" class="font-weight-bold" prepend-icon="mdi-table-row">
              {{ $t('total_rows') }}: {{ activeSheet.rowCount }}
            </v-chip>
            <v-chip color="#1565C0" variant="tonal" size="small" class="font-weight-bold" prepend-icon="mdi-table-column">
              {{ $t('total_columns') }}: {{ activeSheet.columnCount }}
            </v-chip>
            <v-chip color="teal" variant="tonal" size="small" class="font-weight-bold" prepend-icon="mdi-numeric">
              {{ $t('numeric_columns') }}: {{ numericColumns.length }}
            </v-chip>
            <v-chip color="indigo" variant="tonal" size="small" class="font-weight-bold" prepend-icon="mdi-format-list-bulleted">
              {{ $t('categorical_columns') }}: {{ categoricalColumns.length }}
            </v-chip>
            <v-chip color="success" variant="tonal" size="small" class="font-weight-bold" prepend-icon="mdi-check-circle-outline">
              {{ $t('excel_fill_rate') }}: {{ overallFillRate }}%
            </v-chip>
            <v-chip
              v-if="primaryNumericKpi"
              color="#42A5F5"
              variant="flat"
              size="small"
              class="text-white font-weight-bold"
              prepend-icon="mdi-sigma"
            >
              {{ primaryNumericKpi.name }} ({{ $t('excel_sum') }}): {{ formatColValue(primaryNumericKpi.sum, primaryNumericKpi) }}
            </v-chip>
          </div>

          <!-- Column Stats & Mini ApexCharts Breakdown -->
          <v-row dense>
            <!-- Column Statistical Breakdown -->
            <v-col cols="12" md="6">
              <v-card class="rounded-xl border h-100 d-flex flex-column" elevation="0">
                <div class="d-flex align-center justify-space-between px-3 py-3 border-b">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="17" color="#42A5F5">mdi-poll</v-icon>
                    <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                      {{ $t('excel_statistical_breakdown') }}
                    </span>
                  </div>
                  <span class="text-caption text-medium-emphasis">
                    {{ activeSheet.columnStats.length }} {{ $t('total_columns') }}
                  </span>
                </div>

                <div v-if="activeSheet.columnStats.length === 0" class="pa-6 text-center text-caption text-medium-emphasis">
                  {{ $t('ai_excel_col_stats_empty') }}
                </div>

                <div v-else class="ai-col-stats-scroll pa-3 d-flex flex-column ga-2">
                  <div
                    v-for="stat in activeSheet.columnStats"
                    :key="`col-stat-${stat.name}`"
                    class="ai-col-stat-item rounded-lg border pa-3 cursor-pointer"
                    :class="{ 'ai-col-stat-item--active': selectedChartCol === stat.name }"
                    @click="selectedChartCol = stat.name"
                  >
                    <div class="d-flex align-center justify-space-between ga-2 mb-1">
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-icon size="15" color="#42A5F5">
                          {{ stat.type === 'numeric' ? 'mdi-numeric' : (stat.type === 'date' ? 'mdi-calendar-month-outline' : 'mdi-format-text') }}
                        </v-icon>
                        <span class="text-body-2 font-weight-bold text-high-emphasis text-truncate">
                          {{ stat.name }}
                        </span>
                      </div>
                      <div class="d-flex align-center ga-1 flex-shrink-0">
                        <v-chip
                          size="x-small"
                          variant="tonal"
                          :color="stat.type === 'numeric' ? 'teal' : (stat.type === 'date' ? 'amber-darken-2' : '#42A5F5')"
                        >
                          {{ $t('ai_excel_type_' + stat.type) }}
                        </v-chip>
                        <v-chip size="x-small" variant="outlined" color="success">
                          {{ stat.fillRate }}%
                        </v-chip>
                      </div>
                    </div>

                    <v-progress-linear
                      :model-value="stat.fillRate"
                      color="#42A5F5"
                      height="4"
                      rounded
                      class="mb-2"
                    />

                    <div v-if="stat.type === 'numeric'" class="d-flex flex-wrap ga-3 text-caption">
                      <span><span class="text-medium-emphasis">{{ $t('excel_sum') }}:</span> <strong>{{ formatColValue(stat.sum, stat) }}</strong></span>
                      <span><span class="text-medium-emphasis">{{ $t('kpi_average') }}:</span> <strong>{{ formatColValue(stat.avg, stat) }}</strong></span>
                      <span><span class="text-medium-emphasis">{{ $t('excel_median') }}:</span> <strong>{{ formatColValue(stat.median, stat) }}</strong></span>
                      <span><span class="text-medium-emphasis">{{ $t('min') }}/{{ $t('max') }}:</span> <strong>{{ formatColValue(stat.min, stat) }} – {{ formatColValue(stat.max, stat) }}</strong></span>
                    </div>

                    <div v-else class="d-flex flex-wrap ga-3 text-caption">
                      <span><span class="text-medium-emphasis">{{ $t('non_null_count') }}:</span> <strong>{{ stat.nonNullCount }}</strong></span>
                      <span><span class="text-medium-emphasis">{{ $t('unique_values') }}:</span> <strong>{{ stat.uniqueCount }}</strong></span>
                      <span v-if="stat.topValue"><span class="text-medium-emphasis">{{ $t('top_value') }}:</span> <strong>{{ stat.topValue }}</strong> ({{ stat.topCount }})</span>
                    </div>
                  </div>
                </div>
              </v-card>
            </v-col>

            <!-- Mini ApexCharts Breakdown -->
            <v-col cols="12" md="6">
              <v-card class="rounded-xl border h-100 pa-3 d-flex flex-column" elevation="0">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <v-select
                    v-model="selectedChartCol"
                    :items="chartableColumnItems"
                    item-title="title"
                    item-value="value"
                    :label="$t('ai_excel_select_chart_col')"
                    density="compact"
                    variant="outlined"
                    rounded
                    color="#42A5F5"
                    class="text-ai-input flex-grow-1"
                    hide-details
                    prepend-inner-icon="mdi-chart-box-outline"
                    style="min-width: 180px;"
                  />

                  <v-btn-toggle
                    v-model="miniChartType"
                    density="compact"
                    variant="outlined"
                    color="#42A5F5"
                    rounded="pill"
                    mandatory
                  >
                    <v-btn value="bar" size="x-small" :title="$t('chart_bar')">
                      <v-icon size="15">mdi-chart-bar</v-icon>
                    </v-btn>
                    <v-btn value="area" size="x-small" :title="$t('chart_area')">
                      <v-icon size="15">mdi-chart-areaspline</v-icon>
                    </v-btn>
                    <v-btn value="donut" size="x-small" :title="$t('chart_donut')">
                      <v-icon size="15">mdi-chart-donut</v-icon>
                    </v-btn>
                  </v-btn-toggle>
                </div>

                <AiApexChart
                  :chart-type="miniChartPayload.chartType"
                  :series="miniChartPayload.series"
                  :categories="miniChartPayload.categories"
                  :unit="miniChartPayload.unit"
                  :height="260"
                  :title="miniChartPayload.title"
                />
              </v-card>
            </v-col>
          </v-row>

          <!-- Paginated Sheet Data Table -->
          <v-card class="rounded-xl border overflow-hidden" elevation="0">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 pa-3 border-b">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="#42A5F5">mdi-table</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                  {{ activeSheet.name }}
                </span>
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                  {{ activeSheet.rows.length === 1 ? $t('ai_row_count_one') : $t('ai_row_count_many', { count: activeSheet.rows.length }) }}
                </v-chip>
              </div>

              <v-text-field
                v-model="tableSearch"
                :placeholder="$t('search')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="text-ai-input"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
                style="min-width: 220px; max-width: 300px;"
              />
            </div>

            <v-data-table
              :headers="tableHeaders"
              :items="activeSheet.rows"
              :search="tableSearch"
              v-model:items-per-page="itemsPerPage"
              :items-per-page-options="[10, 25, 50]"
              density="compact"
              hover
              class="ai-excel-table bg-transparent"
            >
              <template
                v-for="col in tableHeaders"
                :key="`xl-cell-${col.key}`"
                #[`item.${col.key}`]="{ value }"
              >
                <span :class="col.align === 'end' ? 'font-weight-medium text-no-wrap' : ''">
                  {{ formatTableCell(value, col) }}
                </span>
              </template>
            </v-data-table>
          </v-card>
        </div>

        <!-- Empty Workbook State -->
        <div v-else class="pa-8 text-center">
          <v-avatar size="56" color="#42A5F5" variant="tonal" class="mb-3">
            <v-icon size="28" color="#42A5F5">mdi-microsoft-excel</v-icon>
          </v-avatar>
          <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
            {{ $t('ai_no_data_table') }}
          </div>
        </div>
      </v-card-text>

      <!-- Footer Actions -->
      <v-divider />
      <v-card-actions class="pa-3 px-4 justify-space-between flex-wrap ga-2">
        <div class="text-caption text-medium-emphasis">
          <span v-if="activeSheet">
            {{ activeSheet.name }} — {{ activeSheet.rowCount }} × {{ activeSheet.columnCount }}
          </span>
        </div>
        <v-btn
          color="#42A5F5"
          variant="tonal"
          rounded="pill"
          class="text-none font-weight-bold"
          @click="emit('update:modelValue', false)"
        >
          {{ $t('close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AiApexChart from '@/components/ai/AiApexChart.vue';
import {
  detectUnitFromHint,
  formatAiMetricValue,
  toFiniteNumber,
} from '@/utils/aiComponentCompiler.js';

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  workbook: {
    type: Object,
    default: null,
  },
  excelData: {
    type: Object,
    default: null,
  },
  loading: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['update:modelValue', 'use-prompt', 'remove-file']);
const { t } = useI18n();

const activeSheetIdx = ref(0);
const selectedChartCol = ref('');
const miniChartType = ref('bar');
const tableSearch = ref('');
const itemsPerPage = ref(10);

function formatFileSize(bytes) {
  const num = Number(bytes);
  if (!Number.isFinite(num) || num <= 0) return '';
  if (num < 1024) return `${num} B`;
  if (num < 1024 * 1024) return `${(num / 1024).toFixed(1)} KB`;
  return `${(num / (1024 * 1024)).toFixed(2)} MB`;
}

function computeColumnStats(headers, rows) {
  const total = rows.length;
  return headers.map((h) => {
    const key = h.key;
    const rawValues = rows.map(r => r[key]);
    const nonNull = rawValues.filter(v => v !== null && v !== undefined && String(v).trim() !== '');
    const fillRate = total > 0 ? Math.round((nonNull.length / total) * 100) : 0;

    const parsedNums = nonNull
      .map(v => (typeof v === 'number' ? v : toFiniteNumber(v, NaN)))
      .filter(n => Number.isFinite(n));

    const looksNumeric = nonNull.length > 0 && parsedNums.length >= Math.ceil(nonNull.length * 0.75);
    const looksDate = !looksNumeric && nonNull.length > 0 && nonNull.every(v => /^\d{4}-\d{2}-\d{2}|^\d{1,2}\/\d{1,2}\/\d{2,4}/.test(String(v).trim()));

    const type = looksNumeric ? 'numeric' : (looksDate ? 'date' : 'categorical');
    const unit = detectUnitFromHint(`${key} ${h.title}`, type === 'numeric' ? 'number' : 'text');

    if (type === 'numeric' && parsedNums.length > 0) {
      const sorted = [...parsedNums].sort((a, b) => a - b);
      const sum = parsedNums.reduce((acc, v) => acc + v, 0);
      const avg = sum / parsedNums.length;
      const mid = Math.floor(sorted.length / 2);
      const median = sorted.length % 2 === 0 ? (sorted[mid - 1] + sorted[mid]) / 2 : sorted[mid];

      return {
        name: h.title,
        key,
        type: 'numeric',
        unit,
        nonNullCount: nonNull.length,
        fillRate,
        sum,
        avg,
        median,
        min: sorted[0],
        max: sorted[sorted.length - 1],
        uniqueCount: new Set(parsedNums).size,
        topDistribution: [],
      };
    }

    const freq = new Map();
    for (const v of nonNull) {
      const s = String(v).trim();
      freq.set(s, (freq.get(s) || 0) + 1);
    }
    const sortedFreq = [...freq.entries()].sort((a, b) => b[1] - a[1]);

    return {
      name: h.title,
      key,
      type,
      unit: 'text',
      nonNullCount: nonNull.length,
      fillRate,
      uniqueCount: freq.size,
      topValue: sortedFreq[0]?.[0] || '',
      topCount: sortedFreq[0]?.[1] || 0,
      topDistribution: sortedFreq.slice(0, 8).map(([label, count]) => ({ label, count })),
    };
  });
}

function normalizeColumnStatType(rawType) {
  const tStr = String(rawType || '').toLowerCase().trim();
  if (tStr === 'number' || tStr === 'numeric' || tStr === 'float' || tStr === 'integer') {
    return 'numeric';
  }
  if (tStr === 'date' || tStr === 'datetime') {
    return 'date';
  }
  return 'categorical';
}

function normalizeSheet(rawSheet, idx) {
  const s = rawSheet && typeof rawSheet === 'object' ? rawSheet : {};
  const rawRows = Array.isArray(s.rows) ? s.rows : (Array.isArray(s.data) ? s.data : []);
  const rawHeaders = Array.isArray(s.headers) ? s.headers : (Array.isArray(s.columns) ? s.columns : []);

  let headers = [];
  if (rawHeaders.length > 0) {
    headers = rawHeaders.map((h, hIdx) => {
      if (typeof h === 'string') {
        return { key: h, title: h };
      }
      const key = String(h?.key ?? h?.field ?? h?.name ?? `col_${hIdx}`);
      const title = String(h?.title ?? h?.label ?? h?.name ?? key);
      return { key, title };
    });
  } else if (rawRows.length > 0) {
    if (Array.isArray(rawRows[0])) {
      headers = rawRows[0].map((val, cIdx) => ({ key: `col_${cIdx}`, title: String(val || `Col ${cIdx + 1}`) }));
    } else if (typeof rawRows[0] === 'object') {
      headers = Object.keys(rawRows[0]).map(k => ({ key: k, title: k }));
    }
  }

  let rows = [];
  if (rawRows.length > 0 && Array.isArray(rawRows[0])) {
    const startIdx = rawHeaders.length > 0 ? 0 : 1;
    rows = rawRows.slice(startIdx).map((arr) => {
      if (Array.isArray(arr)) {
        const obj = {};
        headers.forEach((h, cIdx) => {
          obj[h.key] = arr[cIdx] ?? '';
        });
        return obj;
      }
      return arr && typeof arr === 'object' ? arr : {};
    });
  } else {
    rows = rawRows
      .filter(r => r && typeof r === 'object')
      .map((r) => {
        if (Array.isArray(r)) {
          const obj = {};
          headers.forEach((h, cIdx) => {
            obj[h.key] = r[cIdx] ?? '';
          });
          return obj;
        }
        return r;
      });
  }

  const providedStats = Array.isArray(s.columnStats)
    ? s.columnStats
    : (Array.isArray(s.stats) ? s.stats : null);

  const columnStats = providedStats && providedStats.length > 0
    ? providedStats.map(st => {
        const normType = normalizeColumnStatType(st.type);
        const colName = String(st.name || st.label || st.key || '');
        const colKey = String(st.key || st.name || st.label || '');
        const rawTopList = Array.isArray(st.topDistribution)
          ? st.topDistribution
          : (Array.isArray(st.topValues)
            ? st.topValues
            : (Array.isArray(st.top_values) ? st.top_values : []));
        const topDistribution = rawTopList.map(item => ({
          label: String(item?.label ?? item?.value ?? ''),
          count: Number(item?.count ?? 0),
        })).filter(item => item.label !== '');

        return {
          ...st,
          name: colName,
          key: colKey,
          type: normType,
          unit: detectUnitFromHint(st.unit || `${colName} ${colKey}`, normType === 'numeric' ? 'number' : 'text'),
          fillRate: Number(st.fillRate ?? st.fill_rate ?? 0),
          nonNullCount: Number(st.nonNullCount ?? st.non_null_count ?? 0),
          uniqueCount: Number(st.uniqueCount ?? st.unique_count ?? 0),
          sum: st.sum !== undefined && st.sum !== null ? Number(st.sum) : 0,
          avg: st.avg !== undefined && st.avg !== null ? Number(st.avg) : 0,
          median: st.median !== undefined && st.median !== null ? Number(st.median) : 0,
          min: st.min !== undefined && st.min !== null ? Number(st.min) : 0,
          max: st.max !== undefined && st.max !== null ? Number(st.max) : 0,
          topValue: st.topValue ?? st.top_value ?? topDistribution[0]?.label ?? '',
          topCount: Number(st.topCount ?? st.top_count ?? topDistribution[0]?.count ?? 0),
          topDistribution,
        };
      })
    : computeColumnStats(headers, rows);

  return {
    name: String(s.name || s.sheetName || `Sheet ${idx + 1}`),
    headers,
    rows,
    rowCount: Number(s.rowCount ?? s.row_count ?? rows.length),
    columnCount: Number(s.columnCount ?? s.column_count ?? headers.length),
    columnStats,
    chart: s.chart || null,
  };
}

const normalizedWorkbook = computed(() => {
  const src = props.workbook || props.excelData;
  if (!src || typeof src !== 'object') {
    return { fileName: '', fileSizeLabel: '', activeSheetName: '', sheets: [] };
  }

  const rawSheets = Array.isArray(src.sheets)
    ? src.sheets
    : (Array.isArray(src.sheets_data)
      ? src.sheets_data
      : ((src.rows || src.headers || src.data) ? [{ name: src.sheetName || 'Sheet 1', headers: src.headers || src.columns, rows: src.rows || src.data, columnStats: src.columnStats }] : []));

  return {
    fileName: String(src.fileName || src.file_name || src.name || ''),
    fileSizeLabel: src.fileSizeLabel || src.fileSizeFormatted || formatFileSize(src.fileSize || src.file_size || src.size),
    activeSheetName: String(src.activeSheet || src.active_sheet || ''),
    sheets: rawSheets.map((s, idx) => normalizeSheet(s, idx)),
  };
});

const activeSheet = computed(() => {
  const sheets = normalizedWorkbook.value.sheets;
  if (!sheets.length) return null;
  return sheets[activeSheetIdx.value] || sheets[0];
});

const numericColumns = computed(() =>
  (activeSheet.value?.columnStats || []).filter(c => c.type === 'numeric')
);

const categoricalColumns = computed(() =>
  (activeSheet.value?.columnStats || []).filter(c => c.type !== 'numeric')
);

const overallFillRate = computed(() => {
  const stats = activeSheet.value?.columnStats || [];
  if (!stats.length) return 100;
  const total = stats.reduce((acc, s) => acc + (s.fillRate || 0), 0);
  return Math.round(total / stats.length);
});

const primaryNumericKpi = computed(() => numericColumns.value[0] || null);

const chartableColumnItems = computed(() =>
  (activeSheet.value?.columnStats || []).map(c => ({
    title: `${c.name} (${t('ai_excel_type_' + c.type)})`,
    value: c.name,
  }))
);

const selectedColumnStat = computed(() => {
  const stats = activeSheet.value?.columnStats || [];
  return stats.find(c => c.name === selectedChartCol.value) || numericColumns.value[0] || stats[0] || null;
});

const tableHeaders = computed(() => {
  const sheet = activeSheet.value;
  if (!sheet) return [];
  const statsMap = new Map(sheet.columnStats.map(s => [s.key, s]));
  return sheet.headers.map(h => {
    const st = statsMap.get(h.key);
    return {
      key: h.key,
      title: h.title,
      align: st?.type === 'numeric' ? 'end' : 'start',
      sortable: true,
      _stat: st,
    };
  });
});

const miniChartPayload = computed(() => {
  const sheet = activeSheet.value;
  const col = selectedColumnStat.value;
  if (!sheet || !col) {
    return { chartType: 'bar', series: [], categories: [], unit: 'number', title: '' };
  }

  if (col.type === 'numeric') {
    const labelCol = categoricalColumns.value[0] || sheet.headers[0];
    const sampleRows = sheet.rows.slice(0, 14);
    const categories = sampleRows.map((r, idx) => {
      const lbl = labelCol && labelCol.key !== col.key ? r[labelCol.key || labelCol.name] : null;
      return String(lbl || `#${idx + 1}`).slice(0, 24);
    });
    const values = sampleRows.map(r => toFiniteNumber(r[col.key], 0));

    if (miniChartType.value === 'donut') {
      return {
        chartType: 'donut',
        title: col.name,
        categories,
        series: values,
        unit: col.unit || 'number',
      };
    }

    return {
      chartType: miniChartType.value,
      title: col.name,
      categories,
      series: [{ name: col.name, data: values }],
      unit: col.unit || 'number',
    };
  }

  // Categorical column -> frequency breakdown
  let dist = Array.isArray(col.topDistribution) && col.topDistribution.length > 0 ? col.topDistribution : [];
  if (!dist.length && sheet.rows.length > 0) {
    const freq = new Map();
    for (const r of sheet.rows) {
      const val = String(r[col.key] ?? '').trim();
      if (!val) continue;
      freq.set(val, (freq.get(val) || 0) + 1);
    }
    dist = [...freq.entries()]
      .sort((a, b) => b[1] - a[1])
      .slice(0, 8)
      .map(([label, count]) => ({ label, count }));
  }

  const categories = dist.map(d => d.label);
  const counts = dist.map(d => d.count);

  if (miniChartType.value === 'donut') {
    return {
      chartType: 'donut',
      title: col.name,
      categories,
      series: counts,
      unit: 'integer',
    };
  }

  return {
    chartType: miniChartType.value,
    title: col.name,
    categories,
    series: [{ name: col.name, data: counts }],
    unit: 'integer',
  };
});

watch(
  () => [props.modelValue, normalizedWorkbook.value.sheets.length, normalizedWorkbook.value.activeSheetName],
  () => {
    const sheets = normalizedWorkbook.value.sheets;
    const matchIdx = normalizedWorkbook.value.activeSheetName
      ? sheets.findIndex(s => s.name === normalizedWorkbook.value.activeSheetName)
      : 0;
    activeSheetIdx.value = matchIdx >= 0 ? matchIdx : 0;
    tableSearch.value = '';
    const firstSheet = sheets[activeSheetIdx.value] || sheets[0];
    if (firstSheet) {
      const firstNum = firstSheet.columnStats.find(c => c.type === 'numeric');
      selectedChartCol.value = firstNum?.name || firstSheet.columnStats[0]?.name || '';
      miniChartType.value = firstNum ? 'bar' : 'donut';
    }
  },
  { immediate: true }
);

watch(activeSheetIdx, () => {
  tableSearch.value = '';
  const sheet = activeSheet.value;
  if (sheet) {
    const firstNum = sheet.columnStats.find(c => c.type === 'numeric');
    selectedChartCol.value = firstNum?.name || sheet.columnStats[0]?.name || '';
    miniChartType.value = firstNum ? 'bar' : 'donut';
  }
});

function formatColValue(val, stat) {
  return formatAiMetricValue(val, stat?.unit || 'number');
}

function formatTableCell(value, col) {
  if (value === null || value === undefined || value === '') return '—';
  if (col._stat?.type === 'numeric') {
    return formatAiMetricValue(value, col._stat.unit || 'number');
  }
  return String(value);
}

function triggerQuickAction(actionKey) {
  const sheetName = activeSheet.value?.name || 'Sheet1';
  const fileName = normalizedWorkbook.value.fileName || 'workbook.xlsx';
  const rows = activeSheet.value?.rowCount || 0;

  const promptKeyMap = {
    analyze: 'ai_excel_prompt_analyze',
    match_db: 'ai_excel_prompt_match_db',
    import: 'ai_excel_prompt_import_db',
    import_db: 'ai_excel_prompt_import_db',
  };
  const key = promptKeyMap[actionKey] || promptKeyMap.analyze;
  const prompt = t(key, { fileName, sheetName, rows });

  emit('use-prompt', {
    action: actionKey,
    prompt,
    fileName,
    sheetName,
  });
  emit('update:modelValue', false);
}

function handleRemoveFile() {
  emit('remove-file');
  emit('update:modelValue', false);
}
</script>

<style scoped>
.ai-excel-modal {
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
}

.ai-excel-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  color: #FFFFFF;
}

.ai-excel-hero-inner {
  padding: 16px 20px 12px;
}

.ai-excel-hero-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-excel-hero-title {
  font-size: 16px;
  font-weight: 800;
  letter-spacing: 0.15px;
  color: #FFFFFF;
}

.ai-quick-actions-strip {
  background: rgba(66, 165, 245, 0.06);
  border-color: rgba(66, 165, 245, 0.22) !important;
}

.ai-col-stats-scroll {
  max-height: 310px;
  overflow-y: auto;
}

.ai-col-stat-item {
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
  transition: border-color 0.18s ease, background-color 0.18s ease;
}

.ai-col-stat-item:hover {
  border-color: rgba(66, 165, 245, 0.4) !important;
  background: rgba(66, 165, 245, 0.04);
}

.ai-col-stat-item--active {
  border-color: #42A5F5 !important;
  background: rgba(66, 165, 245, 0.08);
}

.ai-excel-table :deep(th) {
  font-size: 12px !important;
  font-weight: 700 !important;
  white-space: nowrap;
}

.ai-excel-table :deep(td) {
  font-size: 12.5px !important;
}

.text-ai-input :deep(.v-field--focused .v-field__outline) {
  color: #42A5F5 !important;
}
</style>
