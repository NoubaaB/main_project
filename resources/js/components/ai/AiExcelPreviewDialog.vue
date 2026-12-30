<template>
  <v-dialog
    :model-value="modelValue"
    @update:model-value="emit('update:modelValue', $event)"
    :fullscreen="isCompactViewport"
    :max-width="isCompactViewport ? undefined : 1180"
    :width="isCompactViewport ? '100%' : '95vw'"
    scrollable
    :z-index="2600"
    content-class="ai-excel-preview-dialog-content"
  >
    <v-card
      class="ai-dialog-surface ai-excel-modal d-flex flex-column overflow-hidden elevation-10"
      :class="[
        isDark ? 'v-theme--dark ai-excel-modal--dark' : 'v-theme--light',
        isCompactViewport ? 'rounded-0 ai-excel-modal--fullscreen' : 'rounded-xl',
      ]"
    >
      <!-- Sticky AI Hero Header + Sheet Tabs -->
      <div class="ai-dialog-header ai-excel-hero flex-shrink-0">
        <div class="ai-excel-hero-inner">
          <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
            <div class="ai-excel-hero-icon flex-shrink-0">
              <v-icon size="24" color="white">mdi-microsoft-excel</v-icon>
            </div>
            <div class="min-w-0 flex-grow-1">
              <div class="d-flex align-center ga-2 flex-wrap min-w-0">
                <span class="ai-excel-hero-title text-truncate" :title="normalizedWorkbook.fileName || ''">
                  {{ normalizedWorkbook.fileName || $t('ai_excel_preview_title') }}
                </span>
                <v-chip
                  v-if="normalizedWorkbook.fileSizeLabel"
                  size="x-small"
                  color="white"
                  variant="outlined"
                  class="font-weight-bold text-white ai-tabular-nums"
                  style="border-color: rgba(255,255,255,0.4);"
                >
                  {{ normalizedWorkbook.fileSizeLabel }}
                </v-chip>
                <v-chip
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white ai-tabular-nums"
                >
                  {{ normalizedWorkbook.sheets.length }}
                  {{ normalizedWorkbook.sheets.length === 1 ? $t('sheet') : $t('sheets') }}
                </v-chip>
              </div>
              <div v-if="!isCompactViewport" class="text-caption text-white mt-1" style="opacity: 0.85;">
                {{ $t('excel_import_analysis_desc') }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-shrink-0">
            <v-btn
              v-if="normalizedWorkbook.fileName && !isCompactViewport"
              size="small"
              variant="tonal"
              color="red-lighten-1"
              rounded="pill"
              prepend-icon="mdi-delete-outline"
              class="ai-excel-btn ai-excel-remove-btn text-none font-weight-bold"
              @click="handleRemoveFile"
            >
              {{ $t('excel_remove_file') }}
            </v-btn>
            <v-btn
              icon="mdi-close"
              size="small"
              variant="text"
              color="white"
              class="ai-excel-btn"
              :title="$t('close')"
              :aria-label="$t('close')"
              @click="emit('update:modelValue', false)"
            />
          </div>
        </div>

        <!-- Multi-Sheet Tabs Bar -->
        <div v-if="normalizedWorkbook.sheets.length > 0 && !loading" class="px-3 px-sm-4 pb-1">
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
                class="ms-2 font-weight-bold text-white ai-tabular-nums"
              >
                {{ formatCount(sheet.rowCount) }}
              </v-chip>
            </v-tab>
          </v-tabs>
        </div>
      </div>

      <!-- Scrollable Dialog Body -->
      <v-card-text class="ai-dialog-body ai-scroll-pane pa-3 pa-sm-4 ai-excel-body">
        <!-- Skeleton Loader State (Zero CLS) -->
        <div v-if="loading" class="d-flex flex-column ga-4">
          <!-- Quick Actions Strip Skeleton -->
          <div class="ai-quick-actions-strip pa-3 rounded-xl d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-2">
              <div class="skel-bone skel-circle" style="width: 18px; height: 18px;"></div>
              <div class="skel-bone" style="width: 148px; height: 13px;"></div>
            </div>
            <div class="d-flex align-center flex-wrap ga-2">
              <div class="skel-bone skel-pill" style="width: 112px; height: 28px;"></div>
              <div class="skel-bone skel-pill" style="width: 120px; height: 28px;"></div>
              <div class="skel-bone skel-pill" style="width: 118px; height: 28px;"></div>
            </div>
          </div>

          <!-- KPI Pills Strip Skeleton -->
          <div class="ai-excel-kpi-strip">
            <div
              v-for="k in 6"
              :key="'xl-kpi-' + k"
              class="ai-excel-kpi-pill"
            >
              <div class="skel-bone skel-circle" style="width: 14px; height: 14px;"></div>
              <div class="skel-bone" :style="{ width: (68 + (k * 11) % 34) + 'px', height: '12px' }"></div>
              <div class="skel-bone" style="width: 28px; height: 13px;"></div>
            </div>
          </div>

          <!-- Column Stats & Mini Chart Skeleton -->
          <v-row dense>
            <v-col cols="12" md="6">
              <v-card class="ai-excel-surface rounded-xl h-100 d-flex flex-column app-skel-card" elevation="0">
                <div class="d-flex align-center justify-space-between px-3 py-3 border-b">
                  <div class="skel-bone" style="width: 48%; height: 16px;"></div>
                  <div class="skel-bone" style="width: 64px; height: 12px;"></div>
                </div>
                <div class="pa-3 d-flex flex-column ga-2">
                  <div
                    v-for="r in 4"
                    :key="'xl-stat-' + r"
                    class="ai-col-stat-item rounded-xl pa-3 d-flex flex-column ga-2"
                  >
                    <div class="d-flex align-center justify-space-between ga-2">
                      <div class="d-flex align-center ga-2 flex-grow-1">
                        <div class="skel-bone" style="width: 16px; height: 16px; border-radius: 4px;"></div>
                        <div class="skel-bone" :style="{ width: (92 + (r * 19) % 54) + 'px', height: '13px' }"></div>
                      </div>
                      <div class="d-flex align-center ga-1">
                        <div class="skel-bone skel-pill" style="width: 54px; height: 18px;"></div>
                        <div class="skel-bone skel-pill" style="width: 40px; height: 18px;"></div>
                      </div>
                    </div>
                    <div class="skel-bone skel-pill" style="width: 100%; height: 4px;"></div>
                    <div class="d-flex align-center ga-3">
                      <div class="skel-bone" style="width: 72px; height: 11px;"></div>
                      <div class="skel-bone" style="width: 66px; height: 11px;"></div>
                      <div class="skel-bone" style="width: 82px; height: 11px;"></div>
                    </div>
                  </div>
                </div>
              </v-card>
            </v-col>
            <v-col cols="12" md="6">
              <v-card class="ai-excel-surface rounded-xl h-100 pa-3 d-flex flex-column app-skel-card" elevation="0">
                <div class="d-flex align-center justify-space-between ga-2 mb-3">
                  <div class="skel-bone rounded-pill flex-grow-1" style="height: 36px; max-width: 240px;"></div>
                  <div class="skel-bone skel-pill flex-shrink-0" style="width: 96px; height: 28px;"></div>
                </div>
                <div class="skel-bone rounded-xl w-100" style="height: 260px;"></div>
              </v-card>
            </v-col>
          </v-row>

          <!-- Paginated Sheet Data Table Skeleton -->
          <v-card class="ai-excel-surface rounded-xl overflow-hidden app-skel-card" elevation="0">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 pa-3 border-b">
              <div class="d-flex align-center ga-2">
                <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 120px; height: 15px;"></div>
                <div class="skel-bone skel-pill" style="width: 56px; height: 20px;"></div>
              </div>
              <div class="skel-bone rounded-pill" style="width: 220px; height: 34px;"></div>
            </div>
            <v-table density="compact" class="bg-transparent">
              <thead>
                <tr>
                  <th v-for="c in 6" :key="'xl-th-' + c">
                    <div class="skel-bone" :style="{ width: (54 + (c * 13) % 36) + 'px', height: '12px' }"></div>
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="t in 5" :key="'xl-row-' + t" class="app-skeleton-table-row">
                  <td v-for="c in 6" :key="'xl-cell-' + t + '-' + c">
                    <div
                      class="skel-bone"
                      :class="c >= 5 ? 'ml-auto' : ''"
                      :style="{ width: (52 + ((t * 11 + c * 17) % 38)) + '%', height: '12px' }"
                    ></div>
                  </td>
                </tr>
              </tbody>
            </v-table>
          </v-card>
        </div>

        <!-- Active Sheet Workspace -->
        <div v-else-if="activeSheet" class="d-flex flex-column ga-4">
          <!-- Quick Prompt Action Bar -->
          <div class="ai-quick-actions-strip pa-3 rounded-xl d-flex align-center justify-space-between flex-wrap ga-2">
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
                class="ai-excel-btn text-white text-none font-weight-bold"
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
                class="ai-excel-btn text-none font-weight-bold"
                prepend-icon="mdi-link-variant"
                @click="triggerQuickAction('match_db')"
              >
                {{ $t('ai_excel_action_match_db') }}
              </v-btn>
              <v-btn
                size="small"
                color="#42A5F5"
                variant="outlined"
                rounded="pill"
                class="ai-excel-btn text-none font-weight-bold"
                prepend-icon="mdi-database-import-outline"
                @click="triggerQuickAction('import')"
              >
                {{ $t('ai_excel_action_import_db') }}
              </v-btn>
            </div>
          </div>

          <!-- Responsive KPI Summary Pills -->
          <div class="ai-excel-kpi-strip">
            <div class="ai-excel-kpi-pill">
              <v-icon size="15" color="#42A5F5">mdi-table-row</v-icon>
              <span class="ai-excel-kpi-label">{{ $t('total_rows') }}</span>
              <strong class="ai-excel-kpi-val ai-tabular-nums">{{ formatCount(activeSheet.rowCount) }}</strong>
            </div>

            <div class="ai-excel-kpi-pill">
              <v-icon size="15" color="#42A5F5">mdi-table-column</v-icon>
              <span class="ai-excel-kpi-label">{{ $t('total_columns') }}</span>
              <strong class="ai-excel-kpi-val ai-tabular-nums">{{ formatCount(activeSheet.columnCount) }}</strong>
            </div>

            <div class="ai-excel-kpi-pill">
              <v-icon size="15" color="#42A5F5">mdi-layers-outline</v-icon>
              <span class="ai-excel-kpi-label">{{ normalizedWorkbook.sheets.length === 1 ? $t('sheet') : $t('sheets') }}</span>
              <strong class="ai-excel-kpi-val ai-tabular-nums">{{ formatCount(normalizedWorkbook.sheets.length) }}</strong>
            </div>

            <div class="ai-excel-kpi-pill">
              <v-icon size="15" color="teal">mdi-numeric</v-icon>
              <span class="ai-excel-kpi-label">{{ $t('numeric_columns') }}</span>
              <strong class="ai-excel-kpi-val ai-tabular-nums">{{ formatCount(numericColumns.length) }}</strong>
            </div>

            <div class="ai-excel-kpi-pill">
              <v-icon size="15" color="indigo-lighten-1">mdi-format-list-bulleted</v-icon>
              <span class="ai-excel-kpi-label">{{ $t('categorical_columns') }}</span>
              <strong class="ai-excel-kpi-val ai-tabular-nums">{{ formatCount(categoricalColumns.length) }}</strong>
            </div>

            <div class="ai-excel-kpi-pill">
              <v-icon size="15" color="success">mdi-check-circle-outline</v-icon>
              <span class="ai-excel-kpi-label">{{ $t('excel_fill_rate') }}</span>
              <strong class="ai-excel-kpi-val ai-tabular-nums text-success">{{ overallFillRate }}%</strong>
            </div>

            <div v-if="primaryNumericKpi" class="ai-excel-kpi-pill ai-excel-kpi-pill--accent">
              <v-icon size="15" color="white">mdi-sigma</v-icon>
              <span class="ai-excel-kpi-label text-white" style="opacity: 0.9;">
                {{ primaryNumericKpi.name }} ({{ $t('excel_sum') }})
              </span>
              <strong class="ai-excel-kpi-val text-white ai-tabular-nums">
                {{ formatColValue(primaryNumericKpi.sum, primaryNumericKpi) }}
              </strong>
            </div>
          </div>

          <!-- Column Stats & Mini ApexCharts Breakdown -->
          <v-row dense>
            <!-- Column Statistical Breakdown -->
            <v-col cols="12" md="6">
              <v-card class="ai-excel-surface rounded-xl h-100 d-flex flex-column" elevation="0">
                <div class="d-flex align-center justify-space-between px-3 py-3 border-b">
                  <div class="d-flex align-center ga-2 min-w-0">
                    <v-icon size="17" color="#42A5F5">mdi-poll</v-icon>
                    <span class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate">
                      {{ $t('excel_statistical_breakdown') }}
                    </span>
                  </div>
                  <span class="text-caption text-medium-emphasis ai-tabular-nums flex-shrink-0">
                    {{ activeSheet.columnStats.length }} {{ $t('total_columns') }}
                  </span>
                </div>

                <div v-if="activeSheet.columnStats.length === 0" class="pa-6 text-center text-caption text-medium-emphasis">
                  {{ $t('ai_excel_col_stats_empty') }}
                </div>

                <div v-else class="ai-col-stats-scroll ai-scroll-pane pa-3 d-flex flex-column ga-2">
                  <div
                    v-for="stat in activeSheet.columnStats"
                    :key="`col-stat-${stat.name}`"
                    class="ai-col-stat-item rounded-xl pa-3 cursor-pointer"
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
                        <v-chip size="x-small" variant="outlined" color="success" class="ai-tabular-nums">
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

                    <div v-if="stat.type === 'numeric'" class="d-flex flex-wrap ga-x-3 ga-y-1 text-caption ai-tabular-nums">
                      <span><span class="text-medium-emphasis">{{ $t('excel_sum') }}:</span> <strong>{{ formatColValue(stat.sum, stat) }}</strong></span>
                      <span><span class="text-medium-emphasis">{{ $t('kpi_average') }}:</span> <strong>{{ formatColValue(stat.avg, stat) }}</strong></span>
                      <span><span class="text-medium-emphasis">{{ $t('excel_median') }}:</span> <strong>{{ formatColValue(stat.median, stat) }}</strong></span>
                      <span><span class="text-medium-emphasis">{{ $t('min') }}/{{ $t('max') }}:</span> <strong>{{ formatColValue(stat.min, stat) }} – {{ formatColValue(stat.max, stat) }}</strong></span>
                    </div>

                    <div v-else class="d-flex flex-wrap ga-x-3 ga-y-1 text-caption ai-tabular-nums">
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
              <v-card class="ai-excel-surface rounded-xl h-100 pa-3 d-flex flex-column" elevation="0">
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
                    class="ai-input-outlined text-ai-input flex-grow-1"
                    hide-details
                    prepend-inner-icon="mdi-chart-box-outline"
                    style="min-width: 170px;"
                  />

                  <v-btn-toggle
                    v-model="miniChartType"
                    density="compact"
                    variant="outlined"
                    color="#42A5F5"
                    rounded="pill"
                    mandatory
                  >
                    <v-btn value="bar" size="x-small" :title="$t('chart_bar')" :aria-label="$t('chart_bar')">
                      <v-icon size="15">mdi-chart-bar</v-icon>
                    </v-btn>
                    <v-btn value="area" size="x-small" :title="$t('chart_area')" :aria-label="$t('chart_area')">
                      <v-icon size="15">mdi-chart-areaspline</v-icon>
                    </v-btn>
                    <v-btn value="donut" size="x-small" :title="$t('chart_donut')" :aria-label="$t('chart_donut')">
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

          <!-- Paginated Sheet Data Table with Sticky Header & Horizontal Scroll -->
          <v-card class="ai-excel-surface rounded-xl overflow-hidden" elevation="0">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 pa-3 border-b">
              <div class="d-flex align-center ga-2 min-w-0">
                <v-icon size="18" color="#42A5F5">mdi-table</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate">
                  {{ activeSheet.name }}
                </span>
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold ai-tabular-nums">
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
                class="ai-input-outlined text-ai-input ai-excel-table-search"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
              />
            </div>

            <div class="ai-table-scroll">
              <v-data-table
                :headers="tableHeaders"
                :items="activeSheet.rows"
                :search="tableSearch"
                v-model:items-per-page="itemsPerPage"
                :items-per-page-options="[10, 25, 50]"
                density="compact"
                fixed-header
                height="360"
                hover
                class="ai-excel-table bg-transparent"
              >
                <template
                  v-for="col in tableHeaders"
                  :key="`xl-cell-${col.key}`"
                  #[`item.${col.key}`]="{ value }"
                >
                  <span :class="col.align === 'end' ? 'font-weight-medium text-no-wrap ai-tabular-nums' : 'text-no-wrap'">
                    {{ formatTableCell(value, col) }}
                  </span>
                </template>
              </v-data-table>
            </div>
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

      <!-- Sticky Footer Actions -->
      <v-divider />
      <v-card-actions class="ai-dialog-footer px-4 py-3 justify-space-between flex-wrap ga-2 flex-shrink-0">
        <div class="d-flex align-center ga-2 min-w-0">
          <v-btn
            v-if="normalizedWorkbook.fileName && isCompactViewport"
            size="small"
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            prepend-icon="mdi-delete-outline"
            class="ai-excel-btn text-none font-weight-bold"
            @click="handleRemoveFile"
          >
            {{ $t('excel_remove_file') }}
          </v-btn>
          <span v-else-if="activeSheet" class="text-caption text-medium-emphasis ai-tabular-nums text-truncate">
            {{ activeSheet.name }} — {{ formatCount(activeSheet.rowCount) }} × {{ formatCount(activeSheet.columnCount) }}
          </span>
        </div>
        <v-btn
          color="#42A5F5"
          variant="flat"
          rounded="pill"
          size="small"
          class="ai-excel-btn text-white text-none font-weight-bold px-4"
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
import { useDisplay, useTheme } from 'vuetify';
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
const { t, locale } = useI18n();
const theme = useTheme();
const display = useDisplay();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 640);

const DATE_LOCALE_MAP = { en: 'en-US', fr: 'fr-FR', es: 'es-ES' };
const resolvedIntlLocale = computed(() => {
  const code = String(locale.value || 'en').toLowerCase().split(/[-_]/)[0];
  return DATE_LOCALE_MAP[code] || 'en-US';
});

const activeSheetIdx = ref(0);
const selectedChartCol = ref('');
const miniChartType = ref('bar');
const tableSearch = ref('');
const itemsPerPage = ref(10);

function formatCount(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return String(val ?? '0');
  return new Intl.NumberFormat(resolvedIntlLocale.value).format(n);
}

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
  max-height: 92vh;
  background: var(--ai-canvas, #F8FAFC);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.ai-excel-modal--fullscreen {
  max-height: 100dvh;
  height: 100dvh;
  border: none;
}

.ai-excel-modal--dark {
  background: var(--ai-canvas, #0B1221);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.22));
}

.ai-excel-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 45%, #42A5F5 100%);
  color: #FFFFFF;
}

.ai-excel-modal--dark .ai-excel-hero {
  background: linear-gradient(135deg, #0B1F44 0%, #102F66 52%, #15458F 100%);
}

.ai-excel-hero-inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 18px 10px;
  min-width: 0;
}

.ai-excel-hero-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-excel-hero-title {
  font-size: 0.98rem;
  font-weight: 800;
  letter-spacing: 0.1px;
  color: #FFFFFF;
  max-width: min(460px, 60vw);
}

.ai-excel-remove-btn {
  background: rgba(255, 255, 255, 0.94) !important;
}

.ai-excel-body {
  min-height: 0;
  flex: 1 1 auto;
  overflow-y: auto;
  overflow-x: hidden;
}

.ai-excel-surface {
  background: var(--ai-surface, #FFFFFF) !important;
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14)) !important;
}

.ai-excel-modal--dark .ai-excel-surface {
  background: var(--ai-surface, #131B2E) !important;
  border-color: var(--ai-border, rgba(66, 165, 245, 0.2)) !important;
}

.ai-quick-actions-strip {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid rgba(66, 165, 245, 0.24);
}

.ai-excel-modal--dark .ai-quick-actions-strip {
  background: var(--ai-surface, #131B2E);
  border-color: rgba(66, 165, 245, 0.26);
}

/* ── KPI Pills Strip ────────────────────────────────────────── */
.ai-excel-kpi-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.ai-excel-kpi-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 11px;
  border-radius: 999px;
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
  font-size: 0.75rem;
}

.ai-excel-modal--dark .ai-excel-kpi-pill {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.2));
}

.ai-excel-kpi-pill--accent {
  background: linear-gradient(135deg, #1565C0 0%, #42A5F5 100%) !important;
  border-color: transparent !important;
}

.ai-excel-kpi-label {
  color: var(--ai-text-muted, #64748B);
  font-weight: 600;
}

.ai-excel-kpi-val {
  color: var(--ai-text-primary, #0F172A);
  font-weight: 800;
}

.ai-excel-modal--dark .ai-excel-kpi-val {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-col-stats-scroll {
  max-height: 315px;
  overflow-y: auto;
}

.ai-col-stat-item {
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
  background: var(--ai-surface-subtle, #F8FAFC);
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-excel-modal--dark .ai-col-stat-item {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16));
}

.ai-col-stat-item--active {
  border-color: #42A5F5 !important;
  background: rgba(66, 165, 245, 0.1) !important;
}

.ai-excel-table-search {
  flex: 1 1 200px;
  max-width: 300px;
  min-width: 0;
}

.ai-excel-table :deep(th) {
  font-size: 12px !important;
  font-weight: 700 !important;
  white-space: nowrap;
}

.ai-excel-table :deep(td) {
  font-size: 12.5px !important;
}

.ai-tabular-nums {
  font-variant-numeric: tabular-nums;
}

.ai-excel-btn {
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-excel-btn:active {
  transform: scale(0.97);
}

.text-ai-input :deep(.v-field--focused .v-field__outline) {
  color: #42A5F5 !important;
}

@media (max-width: 639.98px) {
  .ai-excel-table-search {
    max-width: 100%;
    width: 100%;
  }
}

@media (hover: hover) and (pointer: fine) {
  .ai-col-stat-item:hover {
    border-color: rgba(66, 165, 245, 0.45);
    background: rgba(66, 165, 245, 0.06);
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-col-stat-item,
  .ai-excel-btn {
    transition: none;
    transform: none !important;
  }
}
</style>
