<template>
  <div
    class="ai-dynamic-renderer"
    :class="{
      'ai-dynamic-renderer--compact': compact,
      'ai-dynamic-renderer--dark': isDark,
    }"
  >
    <!-- Skeleton Loader State (Zero CLS, container-responsive) -->
    <div v-if="loading" class="d-flex flex-column ga-3">
      <div class="ai-kpi-grid ai-kpi-grid--many">
        <v-card
          v-for="k in 3"
          :key="'dyn-kpi-skel-' + k"
          class="ai-kpi-card ai-card-surface rounded-xl border pa-3 pa-sm-4 app-skel-card"
          elevation="0"
        >
          <div class="d-flex align-start justify-space-between ga-2">
            <div class="min-w-0 flex-grow-1">
              <div class="skel-bone" style="width: 55%; height: 12px;"></div>
              <div class="skel-bone mt-2" style="width: 70%; height: 22px;"></div>
            </div>
            <div class="skel-bone rounded-lg flex-shrink-0" style="width: 34px; height: 34px;"></div>
          </div>
          <div class="d-flex align-center ga-2 mt-3 pt-2 ai-kpi-footer">
            <div class="skel-bone skel-pill" style="width: 54px; height: 18px;"></div>
            <div class="skel-bone" style="width: 40%; height: 11px;"></div>
          </div>
        </v-card>
      </div>

      <v-card class="ai-ui-card ai-card-surface rounded-xl border pa-4 app-skel-card" elevation="0">
        <div class="d-flex align-center justify-space-between ga-2 mb-3">
          <div class="skel-bone" style="width: 35%; height: 18px;"></div>
          <div class="skel-bone skel-pill" style="width: 72px; height: 22px;"></div>
        </div>
        <div class="skel-bone rounded-xl w-100" style="height: 220px;"></div>
      </v-card>
    </div>

    <!-- Normalized Declarative UI Components -->
    <div v-else-if="normalizedComponents.length > 0" class="d-flex flex-column ga-3">
      <template v-for="comp in normalizedComponents" :key="comp.id">
        <!-- 1. KPI CARDS (Container-Query Auto-Fit Grid: 4 -> 2x2 -> 1) -->
        <div v-if="comp.type === 'kpi_cards'" class="ai-ui-section">
          <div v-if="comp.title || comp.subtitle" class="ai-section-heading d-flex align-center flex-wrap ga-2 mb-2">
            <v-icon size="15" color="#42A5F5">mdi-view-dashboard-outline</v-icon>
            <span v-if="comp.title" class="text-caption font-weight-bold ai-section-title">{{ comp.title }}</span>
            <span v-if="comp.subtitle" class="text-caption ai-section-subtitle">{{ comp.subtitle }}</span>
          </div>

          <div class="ai-kpi-grid" :class="kpiGridClass(comp.cards.length)">
            <v-card
              v-for="(card, cIdx) in comp.cards"
              :key="`${comp.id}-kpi-${cIdx}`"
              class="ai-kpi-card ai-card-surface rounded-xl border pa-3 pa-sm-4 h-100 d-flex flex-column justify-space-between"
              :class="{ 'ai-kpi-card--clickable ai-card-surface--interactive': Boolean(card.route) }"
              elevation="0"
              :role="card.route ? 'button' : undefined"
              :tabindex="card.route ? 0 : undefined"
              @click="card.route ? handleNavigate(card.route) : null"
              @keydown.enter.space.prevent="card.route ? handleNavigate(card.route) : null"
            >
              <div class="d-flex align-start justify-space-between ga-2">
                <div class="min-w-0 flex-grow-1">
                  <div
                    class="text-caption font-weight-medium ai-kpi-label"
                    :title="card.label"
                  >
                    {{ card.label }}
                  </div>
                  <div class="ai-kpi-value font-weight-bold mt-2">
                    {{ card.formattedValue }}
                  </div>
                </div>
                <v-avatar size="34" rounded="lg" :color="card.color" variant="tonal" class="flex-shrink-0">
                  <v-icon size="18" :color="card.color">{{ card.icon }}</v-icon>
                </v-avatar>
              </div>

              <div
                v-if="card.trend || card.subtitle || card.route"
                class="d-flex align-center justify-space-between flex-wrap ga-2 mt-3 pt-2 ai-kpi-footer"
              >
                <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                  <v-chip
                    v-if="card.trend"
                    size="x-small"
                    variant="tonal"
                    :color="card.trendDirection === 'up' ? 'success' : (card.trendDirection === 'down' ? 'error' : '#42A5F5')"
                    class="font-weight-bold ai-tabular"
                  >
                    <v-icon start size="12">
                      {{ card.trendDirection === 'up' ? 'mdi-trending-up' : (card.trendDirection === 'down' ? 'mdi-trending-down' : 'mdi-minus') }}
                    </v-icon>
                    {{ card.trend }}
                  </v-chip>
                  <span v-if="card.subtitle" class="text-caption ai-kpi-subtitle" :title="card.subtitle">
                    {{ card.subtitle }}
                  </span>
                </div>
                <v-icon
                  v-if="card.route"
                  size="14"
                  color="#42A5F5"
                  class="ai-kpi-arrow flex-shrink-0"
                >
                  mdi-arrow-top-right
                </v-icon>
              </div>
            </v-card>
          </div>
        </div>

        <!-- 2. APEX CHART (Self-Framed Card — Zero Double Borders) -->
        <AiApexChart
          v-else-if="comp.type === 'apex_chart'"
          :chart-type="comp.chartType"
          :series="comp.series"
          :categories="comp.categories"
          :options="comp.options"
          :title="comp.title"
          :subtitle="comp.subtitle"
          :unit="comp.unit"
          :height="comp.height || 260"
          :colors="comp.colors"
          :stacked="comp.stacked"
          :horizontal="comp.horizontal"
          :allow-type-switch="true"
          :framed="true"
        />

        <!-- 3. SEARCHABLE DATA TABLE -->
        <v-card
          v-else-if="comp.type === 'data_table'"
          class="ai-ui-card ai-card-surface rounded-xl border overflow-hidden"
          elevation="0"
        >
          <div class="ai-dt-header d-flex align-center justify-space-between flex-wrap ga-2 pa-3 pa-sm-4 border-b">
            <div class="ai-dt-title-group d-flex align-center ga-2 min-w-0">
              <div class="ai-dt-icon-badge d-flex align-center justify-center flex-shrink-0">
                <v-icon size="16" color="#42A5F5">mdi-table-large</v-icon>
              </div>
              <div class="min-w-0 flex-grow-1">
                <div class="d-flex align-center ga-2 flex-wrap">
                  <span class="text-subtitle-2 font-weight-bold ai-card-title text-truncate">
                    {{ comp.title || $t('table') }}
                  </span>
                  <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold ai-tabular flex-shrink-0">
                    {{ comp.rows.length === 1 ? $t('ai_row_count_one') : $t('ai_row_count_many', { count: comp.rows.length }) }}
                  </v-chip>
                </div>
                <div v-if="comp.subtitle" class="text-caption ai-card-subtitle mt-1">
                  {{ comp.subtitle }}
                </div>
              </div>
            </div>

            <div class="ai-dt-controls d-flex align-center flex-wrap ga-2">
              <v-text-field
                v-if="comp.searchable && comp.rows.length > 0"
                v-model="tableSearch[comp.id]"
                :placeholder="$t('search')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-table-search ai-input-outlined text-ai-input"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
              />
              <v-btn
                v-if="comp.rows.length > 0"
                type="button"
                size="small"
                variant="flat"
                color="#42A5F5"
                rounded="pill"
                class="ai-ui-btn text-white text-none font-weight-bold px-3 flex-shrink-0"
                prepend-icon="mdi-microsoft-excel"
                :loading="Boolean(tableExportingExcel[comp.id])"
                :title="$t('ai_ui_export_table_excel')"
                @click="exportTableExcel(comp)"
              >
                {{ $t('export_excel') }}
              </v-btn>
              <v-btn
                v-if="comp.rows.length > 0"
                type="button"
                size="small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="ai-ui-btn text-none font-weight-bold px-3 flex-shrink-0"
                prepend-icon="mdi-file-delimited-outline"
                :title="$t('ai_ui_export_table_csv')"
                @click="exportTableCsv(comp)"
              >
                {{ $t('export_csv') }}
              </v-btn>
            </div>
          </div>

          <div v-if="comp.rows.length === 0" class="pa-6 text-center text-medium-emphasis text-body-2">
            <v-icon size="30" color="#42A5F5" class="mb-2">mdi-table-off</v-icon>
            <div>{{ $t('ai_no_data_table') }}</div>
          </div>

          <div v-else class="ai-dt-scroll-frame ai-table-scroll">
            <v-data-table
              :headers="comp.headers"
              :items="comp.rows"
              :search="tableSearch[comp.id] || ''"
              :items-per-page="comp.pageSize"
              :hide-default-footer="comp.rows.length <= comp.pageSize"
              density="compact"
              hover
              class="ai-data-table bg-transparent"
            >
              <template
                v-for="col in comp.headers"
                :key="`slot-${comp.id}-${col.key}`"
                #[`item.${col.key}`]="{ value }"
              >
                <v-chip
                  v-if="isBadgeColumn(col, value)"
                  size="x-small"
                  variant="tonal"
                  :color="getStatusChipColor(value)"
                  class="font-weight-medium"
                >
                  {{ formatTableCell(value, col, comp.currencyLabel) }}
                </v-chip>
                <span
                  v-else
                  :class="col.align === 'end' ? 'font-weight-medium text-no-wrap ai-table-cell-num ai-tabular' : 'ai-table-cell-text'"
                >
                  {{ formatTableCell(value, col, comp.currencyLabel) }}
                </span>
              </template>
            </v-data-table>
          </div>

          <div
            v-if="comp.summary && Object.keys(comp.summary).length > 0"
            class="ai-table-summary d-flex align-center flex-wrap ga-3 px-4 py-3 border-t text-caption"
          >
            <div
              v-for="(val, key) in comp.summary"
              :key="`${comp.id}-sum-${key}`"
              class="ai-summary-pill d-inline-flex align-center ga-1 min-w-0"
            >
              <span class="ai-card-subtitle">{{ formatKeyTitle(key) }}:</span>
              <strong class="ai-card-title ai-tabular">{{ formatSummaryVal(val, key, comp.currencyLabel) }}</strong>
            </div>
          </div>
        </v-card>

        <!-- 4. ROUTE NAVIGATION BUTTONS -->
        <v-card
          v-else-if="comp.type === 'route_buttons'"
          class="ai-ui-card ai-card-surface rounded-xl border pa-3 pa-sm-4"
          elevation="0"
        >
          <div v-if="comp.title" class="d-flex align-center ga-2 mb-3">
            <v-icon size="16" color="#42A5F5">mdi-compass-outline</v-icon>
            <span class="text-caption font-weight-bold ai-card-title">{{ comp.title }}</span>
          </div>

          <div class="d-flex flex-wrap ga-2">
            <v-btn
              v-for="(btn, bIdx) in comp.buttons"
              :key="`${comp.id}-btn-${bIdx}`"
              type="button"
              :color="btn.color || '#42A5F5'"
              :variant="btn.variant || 'tonal'"
              size="small"
              rounded="pill"
              class="ai-route-btn ai-ui-btn text-none font-weight-bold px-3"
              :prepend-icon="btn.icon"
              append-icon="mdi-arrow-top-right"
              :title="btn.description || btn.routePath"
              @click="handleNavigate(btn)"
            >
              {{ btn.label }}
            </v-btn>
          </div>
        </v-card>

        <!-- 5. COMPARISON GRID -->
        <v-card
          v-else-if="comp.type === 'comparison_grid'"
          class="ai-ui-card ai-card-surface rounded-xl border pa-3 pa-sm-4"
          elevation="0"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2 min-w-0">
              <div class="ai-dt-icon-badge d-flex align-center justify-center flex-shrink-0">
                <v-icon size="16" color="#42A5F5">mdi-scale-balance</v-icon>
              </div>
              <div class="min-w-0">
                <div class="text-subtitle-2 font-weight-bold ai-card-title">
                  {{ comp.title || $t('ai_ui_delta') }}
                </div>
                <div v-if="comp.subtitle" class="text-caption ai-card-subtitle mt-1">
                  {{ comp.subtitle }}
                </div>
              </div>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <v-chip size="x-small" color="#42A5F5" variant="flat" class="text-white font-weight-bold">
                {{ comp.leftLabel || $t('ai_ui_comparison_current') }}
              </v-chip>
              <v-chip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                {{ comp.rightLabel || $t('ai_ui_comparison_previous') }}
              </v-chip>
            </div>
          </div>

          <div class="d-flex flex-column ga-2">
            <div
              v-for="(row, rIdx) in comp.rows"
              :key="`${comp.id}-cmp-${rIdx}`"
              class="ai-compare-row rounded-xl border pa-3"
            >
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2 min-w-0">
                  <v-icon size="15" color="#42A5F5" class="flex-shrink-0">{{ row.icon }}</v-icon>
                  <span class="text-body-2 font-weight-bold ai-card-title ai-compare-label">{{ row.label }}</span>
                </div>
                <v-chip
                  size="x-small"
                  variant="tonal"
                  :color="row.better === 'up' || row.better === 'left' ? 'success' : (row.better === 'down' ? 'error' : '#42A5F5')"
                  class="font-weight-bold ai-tabular"
                >
                  {{ row.deltaFormatted }}
                  <template v-if="row.deltaPercent !== null">
                    ({{ row.deltaPercent > 0 ? '+' : '' }}{{ row.deltaPercent }}%)
                  </template>
                </v-chip>
              </div>

              <div class="ai-compare-bars-grid">
                <div class="min-w-0">
                  <div class="d-flex align-center justify-space-between ga-2 text-caption mb-1">
                    <span class="ai-card-subtitle text-truncate">{{ comp.leftLabel }}</span>
                    <strong class="ai-card-title ai-tabular flex-shrink-0">{{ row.leftFormatted }}</strong>
                  </div>
                  <v-progress-linear
                    :model-value="row.leftRatio"
                    color="#42A5F5"
                    height="7"
                    rounded
                  />
                </div>
                <div class="min-w-0">
                  <div class="d-flex align-center justify-space-between ga-2 text-caption mb-1">
                    <span class="ai-card-subtitle text-truncate">{{ comp.rightLabel }}</span>
                    <strong class="ai-card-title ai-tabular flex-shrink-0">{{ row.rightFormatted }}</strong>
                  </div>
                  <v-progress-linear
                    :model-value="row.rightRatio"
                    color="secondary"
                    height="7"
                    rounded
                  />
                </div>
              </div>
            </div>
          </div>
        </v-card>

        <!-- 6. ALERT BANNER -->
        <v-alert
          v-else-if="comp.type === 'alert_banner'"
          :type="comp.variant"
          variant="tonal"
          rounded="xl"
          border="start"
          :icon="comp.icon"
          class="ai-ui-alert pa-3 pa-sm-4"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-3">
            <div class="min-w-0 flex-grow-1">
              <div v-if="comp.title" class="text-subtitle-2 font-weight-bold mb-1">{{ comp.title }}</div>
              <div class="text-body-2">{{ comp.message }}</div>
            </div>
            <v-btn
              v-if="comp.route"
              type="button"
              size="small"
              variant="tonal"
              :color="comp.variant === 'info' ? '#42A5F5' : comp.variant"
              rounded="pill"
              class="ai-route-btn ai-ui-btn text-none font-weight-bold flex-shrink-0 px-3"
              append-icon="mdi-arrow-top-right"
              @click="handleNavigate(comp.route)"
            >
              {{ comp.routeLabel || $t('ai_ui_open_page') }}
            </v-btn>
          </div>
        </v-alert>

        <!-- 7. DECLARATIVE CUSTOM VUETIFY TREE (CSP-SAFE) -->
        <v-card
          v-else-if="comp.type === 'custom_vuetify'"
          class="ai-ui-card ai-card-surface rounded-xl border pa-3 pa-sm-4"
          elevation="0"
        >
          <div v-if="comp.title" class="d-flex align-center ga-2 mb-3">
            <v-icon size="16" color="#42A5F5">mdi-widgets-outline</v-icon>
            <span class="text-subtitle-2 font-weight-bold ai-card-title">{{ comp.title }}</span>
          </div>
          <AiCustomVuetifyTree
            v-for="(node, nIdx) in comp.nodes"
            :key="`${comp.id}-node-${nIdx}`"
            :node="node"
            @navigate="handleNavigate"
            @prompt="p => emit('prompt', p)"
          />
        </v-card>

        <!-- 8. SERVER-SIDE TABULAR FILE EXPORT CARD (Excel .xlsx & CSV .csv) -->
        <v-card
          v-else-if="comp.type === 'file_export'"
          class="ai-ui-card ai-export-card ai-card-surface rounded-xl border overflow-hidden"
          elevation="0"
        >
          <div class="ai-export-accent-bar" aria-hidden="true"></div>
          <div class="pa-3 pa-sm-4">
            <!-- Header Row -->
            <div class="d-flex align-start justify-space-between flex-wrap ga-3">
              <div class="d-flex align-start ga-3 min-w-0 flex-grow-1">
                <v-avatar
                  size="40"
                  rounded="lg"
                  color="#42A5F5"
                  variant="tonal"
                  class="flex-shrink-0"
                >
                  <v-icon size="22" color="#42A5F5">mdi-file-download-outline</v-icon>
                </v-avatar>
                <div class="min-w-0 flex-grow-1">
                  <div class="text-subtitle-2 font-weight-bold ai-card-title ai-export-title">
                    {{ comp.title || $t('ai_export_ready_title') }}
                  </div>
                  <div class="text-caption ai-card-subtitle mt-1">
                    {{ comp.subtitle || $t('ai_export_ready_subtitle', { count: comp.row_count.toLocaleString() }) }}
                  </div>
                </div>
              </div>

              <v-chip
                size="small"
                color="#42A5F5"
                variant="tonal"
                prepend-icon="mdi-table-row"
                class="font-weight-bold ai-tabular flex-shrink-0"
              >
                {{ comp.row_count === 1 ? $t('ai_row_count_one') : $t('ai_row_count_many', { count: comp.row_count.toLocaleString() }) }}
              </v-chip>
            </div>

            <!-- Filename & File Size Metadata Strip -->
            <div
              v-if="comp.filename_base || comp.xlsx_size_bytes || comp.csv_size_bytes"
              class="d-flex align-center flex-wrap ga-2 mt-3"
            >
              <span
                v-if="comp.filename_base"
                class="ai-export-filename-pill d-inline-flex align-center ga-1 text-caption"
                dir="ltr"
              >
                <v-icon size="13" color="#42A5F5">mdi-file-outline</v-icon>
                <code>{{ comp.filename_base }}</code>
              </span>
              <v-chip
                v-if="comp.xlsx_size_bytes"
                size="x-small"
                color="#42A5F5"
                variant="tonal"
                prepend-icon="mdi-microsoft-excel"
                class="font-weight-medium ai-tabular"
              >
                XLSX · {{ formatByteSize(comp.xlsx_size_bytes) }}
              </v-chip>
              <v-chip
                v-if="comp.csv_size_bytes"
                size="x-small"
                color="#42A5F5"
                variant="tonal"
                prepend-icon="mdi-file-delimited-outline"
                class="font-weight-medium ai-tabular"
              >
                CSV · {{ formatByteSize(comp.csv_size_bytes) }}
              </v-chip>
            </div>

            <!-- Truncated Row-Limit Warning Banner -->
            <v-alert
              v-if="comp.truncated"
              type="warning"
              variant="tonal"
              density="compact"
              rounded="lg"
              border="start"
              color="#F57C00"
              icon="mdi-alert-outline"
              class="ai-export-truncated-alert text-caption mt-3"
            >
              {{ $t('ai_export_truncated_notice', { count: comp.row_count.toLocaleString() }) }}
            </v-alert>

            <!-- Columns Preview Strip (up to 8 chips + overflow badge) -->
            <div v-if="comp.columns.length > 0" class="mt-3">
              <div class="d-flex align-center ga-1 text-caption ai-card-subtitle mb-2">
                <v-icon size="13" color="#42A5F5">mdi-view-column-outline</v-icon>
                <span>{{ $t('ai_export_columns_label', { count: comp.columns.length }) }}</span>
              </div>
              <div class="d-flex flex-wrap ga-1">
                <v-chip
                  v-for="(colName, colIdx) in comp.columns.slice(0, 8)"
                  :key="`${comp.id}-col-${colIdx}`"
                  size="x-small"
                  color="#42A5F5"
                  variant="tonal"
                  class="ai-export-col-chip font-weight-medium"
                >
                  {{ colName }}
                </v-chip>
                <v-chip
                  v-if="comp.columns.length > 8"
                  size="x-small"
                  color="#42A5F5"
                  variant="outlined"
                  class="ai-export-col-chip font-weight-bold ai-tabular"
                  :title="comp.columns.slice(8).join(', ')"
                >
                  +{{ comp.columns.length - 8 }}
                </v-chip>
              </div>
            </div>

            <!-- Action Buttons + Subtle Expiry Note -->
            <div class="ai-export-footer d-flex align-center justify-space-between flex-wrap ga-2 mt-4 pt-3">
              <div class="ai-export-actions d-flex align-center flex-wrap ga-2">
                <v-btn
                  v-if="comp.formats.includes('xlsx') && comp.xlsx_url"
                  type="button"
                  size="small"
                  variant="flat"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-ui-btn ai-export-cta text-white text-none font-weight-bold px-4"
                  prepend-icon="mdi-microsoft-excel"
                  :loading="isExporting(comp, 'xlsx')"
                  :disabled="isAnyExporting(comp)"
                  @click="handleDownloadExport(comp, 'xlsx')"
                >
                  {{ $t('ai_export_download_excel') }}
                </v-btn>
                <v-btn
                  v-if="comp.formats.includes('csv') && comp.csv_url"
                  type="button"
                  size="small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-ui-btn ai-export-cta text-none font-weight-bold px-4"
                  prepend-icon="mdi-file-delimited-outline"
                  :loading="isExporting(comp, 'csv')"
                  :disabled="isAnyExporting(comp)"
                  @click="handleDownloadExport(comp, 'csv')"
                >
                  {{ $t('ai_export_download_csv') }}
                </v-btn>
              </div>

              <div
                v-if="comp.expires_at"
                class="ai-export-expiry d-inline-flex align-center ga-1 text-caption ai-card-subtitle"
              >
                <v-icon size="13" color="#42A5F5">mdi-clock-outline</v-icon>
                <span>{{ $t('ai_export_expires_at', { time: formatExportExpiry(comp.expires_at) }) }}</span>
              </div>
            </div>
          </div>
        </v-card>
      </template>
    </div>
  </div>
</template>

<script setup>
import { computed, defineComponent, h, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { useTheme } from 'vuetify';
import {
  VAlert,
  VAvatar,
  VBadge,
  VBtn,
  VCard,
  VCardActions,
  VCardSubtitle,
  VCardText,
  VCardTitle,
  VChip,
  VCol,
  VDivider,
  VIcon,
  VList,
  VListItem,
  VListItemSubtitle,
  VListItemTitle,
  VProgressCircular,
  VProgressLinear,
  VRow,
  VSheet,
  VSpacer,
  VTab,
  VTable,
  VTabs,
} from 'vuetify/components';
import AiApexChart from '@/components/ai/AiApexChart.vue';
import {
  detectUnitFromHint,
  formatAiMetricValue,
  normalizeUiComponentsList,
  resolveSafeRoute,
  toFiniteNumber,
} from '@/utils/aiComponentCompiler.js';

const VUETIFY_TAG_MAP = {
  'v-row': VRow,
  'v-col': VCol,
  'v-card': VCard,
  'v-card-title': VCardTitle,
  'v-card-subtitle': VCardSubtitle,
  'v-card-text': VCardText,
  'v-card-actions': VCardActions,
  'v-sheet': VSheet,
  'v-avatar': VAvatar,
  'v-chip': VChip,
  'v-icon': VIcon,
  'v-btn': VBtn,
  'v-alert': VAlert,
  'v-divider': VDivider,
  'v-progress-linear': VProgressLinear,
  'v-progress-circular': VProgressCircular,
  'v-list': VList,
  'v-list-item': VListItem,
  'v-list-item-title': VListItemTitle,
  'v-list-item-subtitle': VListItemSubtitle,
  'v-table': VTable,
  'v-tabs': VTabs,
  'v-tab': VTab,
  'v-badge': VBadge,
  'v-spacer': VSpacer,
};

const AiCustomVuetifyTree = defineComponent({
  name: 'AiCustomVuetifyTree',
  props: {
    node: {
      type: Object,
      required: true,
    },
  },
  emits: ['navigate', 'prompt'],
  setup(nodeProps, { emit: nodeEmit }) {
    const renderNode = (node) => {
      if (!node || typeof node !== 'object') return null;
      const targetTag = VUETIFY_TAG_MAP[node.tag] || node.tag || 'div';
      const boundProps = { ...(node.props || {}) };

      if (node.route) {
        boundProps.onClick = () => nodeEmit('navigate', node.route);
        boundProps.style = { ...(boundProps.style || {}), cursor: 'pointer' };
      } else if (node.prompt) {
        boundProps.onClick = () => nodeEmit('prompt', node.prompt);
        boundProps.style = { ...(boundProps.style || {}), cursor: 'pointer' };
      }

      const childVNodes = [];
      if (node.text) {
        childVNodes.push(node.text);
      }
      if (Array.isArray(node.children)) {
        for (const ch of node.children) {
          const rendered = renderNode(ch);
          if (rendered !== null) childVNodes.push(rendered);
        }
      }

      return h(targetTag, boundProps, childVNodes.length > 0 ? childVNodes : undefined);
    };

    return () => renderNode(nodeProps.node);
  },
});

const props = defineProps({
  components: {
    type: [Array, Object, String],
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
  compact: {
    type: Boolean,
    default: false,
  },
  exportingDownloads: {
    type: Object,
    default: () => ({}),
  },
});

const emit = defineEmits(['navigate', 'prompt', 'download-export', 'table-exported']);
const { t, locale } = useI18n();
const router = useRouter();
const theme = useTheme();
const tableSearch = reactive({});
const tableExportingExcel = reactive({});

const isDark = computed(() => Boolean(theme?.global?.current?.value?.dark));

function resolvePreferredCurrencyLabel(hintText = '') {
  const hint = String(hintText || '');
  if (/\bdh\b|\bdirham/i.test(hint) && !/\bmad\b/i.test(hint)) {
    return 'DH';
  }
  return 'MAD';
}

const normalizedComponents = computed(() => {
  const list = normalizeUiComponentsList(props.components, isDark.value);
  return list.map((comp) => {
    if (comp.type === 'kpi_cards') {
      const sectionHint = `${comp.title || ''} ${comp.subtitle || ''}`;
      return {
        ...comp,
        cards: comp.cards.map((card) => {
          if (card.unit !== 'currency') return card;
          const currencyLabel = resolvePreferredCurrencyLabel(`${card.label || ''} ${card.subtitle || ''} ${sectionHint}`);
          const numericVal = typeof card.value === 'number' ? card.value : toFiniteNumber(card.value, NaN);
          if (Number.isFinite(numericVal) && /\b(?:DH|MAD)\b$/i.test(String(card.formattedValue || ''))) {
            return {
              ...card,
              formattedValue: formatAiMetricValue(numericVal, 'currency', { currencyLabel }),
            };
          }
          return card;
        }),
      };
    }

    if (comp.type === 'data_table') {
      const colHints = (comp.headers || []).map((h) => `${h.key || ''} ${h.title || ''}`).join(' ');
      const currencyLabel = resolvePreferredCurrencyLabel(`${comp.title || ''} ${comp.subtitle || ''} ${colHints}`);
      return { ...comp, currencyLabel };
    }

    if (comp.type === 'comparison_grid') {
      const sectionHint = `${comp.title || ''} ${comp.subtitle || ''}`;
      return {
        ...comp,
        rows: comp.rows.map((row) => {
          if (row.unit !== 'currency') return row;
          const currencyLabel = resolvePreferredCurrencyLabel(`${row.label || ''} ${sectionHint}`);
          const opts = { currencyLabel };
          return {
            ...row,
            leftFormatted: formatAiMetricValue(row.leftValue, 'currency', opts),
            rightFormatted: formatAiMetricValue(row.rightValue, 'currency', opts),
            deltaFormatted: `${row.delta > 0 ? '+' : ''}${formatAiMetricValue(row.delta, 'currency', opts)}`,
          };
        }),
      };
    }

    return comp;
  });
});

function kpiGridClass(count) {
  if (count <= 1) return 'ai-kpi-grid--1';
  if (count === 2) return 'ai-kpi-grid--2';
  return 'ai-kpi-grid--many';
}

function isBadgeColumn(col, value) {
  if (value === null || value === undefined || value === '') return false;
  const key = String(col.key || '').toLowerCase();
  return ['status', 'state', 'type', 'regime', 'category', 'scope', 'tva'].some(k => key.includes(k))
    && String(value).length <= 28;
}

function getStatusChipColor(value) {
  const s = String(value || '').toLowerCase();
  if (/(active|paid|settled|success|approved|completed|0%|dakhla)/.test(s)) return 'success';
  if (/(pending|draft|partial|warning|medium)/.test(s)) return 'warning';
  if (/(error|failed|blocked|cancelled|overdue|unpaid)/.test(s)) return 'error';
  return '#42A5F5';
}

function formatTableCell(value, col, currencyLabel = 'MAD') {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'boolean') return value ? '✓' : '—';
  const currencyOpts = { currencyLabel };
  if (col.format && col.format !== 'text') {
    return formatAiMetricValue(value, col.format, currencyOpts);
  }
  if (typeof value === 'number') {
    return formatAiMetricValue(value, col.unit || 'number', currencyOpts);
  }
  return String(value);
}

function formatKeyTitle(key) {
  return String(key || '').replace(/[_-]+/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}

function formatSummaryVal(val, key, currencyLabel = 'MAD') {
  if (typeof val === 'number') {
    return formatAiMetricValue(val, detectUnitFromHint(String(key), 'number'), { currencyLabel });
  }
  return String(val ?? '—');
}

function handleNavigate(routeTarget) {
  const resolved = resolveSafeRoute(routeTarget);
  if (!resolved) return;

  emit('navigate', resolved);
  if (router && typeof router.push === 'function') {
    if (resolved.routePath) {
      router.push(resolved.routePath).catch(() => {});
    } else if (resolved.routeName) {
      router.push({ name: resolved.routeName, query: resolved.query }).catch(() => {});
    }
  }
}

function exportDownloadKey(block, format) {
  const safeFormat = String(format || 'xlsx').toLowerCase() === 'csv' ? 'csv' : 'xlsx';
  const idPart = block?.export_uuid || (safeFormat === 'csv' ? block?.csv_url : block?.xlsx_url) || '';
  return `${idPart}:${safeFormat}`;
}

function isExporting(block, format) {
  return Boolean(props.exportingDownloads?.[exportDownloadKey(block, format)]);
}

function isAnyExporting(block) {
  return isExporting(block, 'xlsx') || isExporting(block, 'csv');
}

function handleDownloadExport(block, format) {
  emit('download-export', { block, format });
}

function formatByteSize(bytes) {
  const n = Number(bytes || 0);
  if (!Number.isFinite(n) || n <= 0) return '';
  if (n < 1024) return `${Math.round(n)} B`;
  if (n < 1024 * 1024) {
    const kb = n / 1024;
    return `${kb < 10 ? kb.toFixed(1) : Math.round(kb)} KB`;
  }
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

function formatExportExpiry(isoStr) {
  if (!isoStr) return '';
  const dt = new Date(isoStr);
  if (Number.isNaN(dt.getTime())) return String(isoStr);
  try {
    return new Intl.DateTimeFormat(locale.value || undefined, {
      dateStyle: 'medium',
      timeStyle: 'short',
    }).format(dt);
  } catch {
    return dt.toLocaleString();
  }
}

function neutralizeSpreadsheetFormula(val) {
  if (typeof val !== 'string') return val;
  if (/^[=+@\t\r]/.test(val) || /^-(?!\d)/.test(val)) {
    return `'${val}`;
  }
  return val;
}

function exportTableCsv(comp) {
  if (!comp || !Array.isArray(comp.headers) || !Array.isArray(comp.rows) || comp.rows.length === 0) return;

  const escapeCsv = (val) => {
    const safeVal = neutralizeSpreadsheetFormula(val === null || val === undefined ? '' : val);
    const str = String(safeVal);
    if (/[",\n\r;]/.test(str)) {
      return `"${str.replace(/"/g, '""')}"`;
    }
    return str;
  };

  const headerLine = comp.headers.map(h => escapeCsv(h.title)).join(',');
  const dataLines = comp.rows.map(row =>
    comp.headers.map(h => escapeCsv(row[h.key])).join(',')
  );
  const csvContent = '\uFEFF' + [headerLine, ...dataLines].join('\r\n');
  const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);

  const link = document.createElement('a');
  const safeName = (comp.title || 'ai_table').toLowerCase().replace(/[^a-z0-9_-]+/g, '_').replace(/^_+|_+$/g, '') || 'ai_table';
  const filename = `${safeName}.csv`;
  link.href = url;
  link.setAttribute('download', filename);
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);

  emit('table-exported', {
    title: comp.title || t('table'),
    filename,
    format: 'csv',
    rowCount: comp.rows.length,
  });
}

async function exportTableExcel(comp) {
  if (!comp || !Array.isArray(comp.headers) || !Array.isArray(comp.rows) || comp.rows.length === 0) return;
  if (tableExportingExcel[comp.id]) return;

  tableExportingExcel[comp.id] = true;
  try {
    const XLSX = await import('xlsx');
    const headers = comp.headers.map((h) => neutralizeSpreadsheetFormula(String(h.title || h.key || '')));
    const rows = comp.rows.map((row) =>
      comp.headers.map((h) => {
        const val = row[h.key];
        if (val === null || val === undefined) return '';
        if (typeof val === 'number' || typeof val === 'boolean') return val;
        return neutralizeSpreadsheetFormula(String(val));
      })
    );

    const ws = XLSX.utils.aoa_to_sheet([headers, ...rows]);
    ws['!cols'] = comp.headers.map((h, colIdx) => {
      const maxLen = Math.max(
        String(headers[colIdx] || '').length,
        ...rows.slice(0, 100).map((r) => String(r[colIdx] ?? '').length)
      );
      return { wch: Math.min(42, Math.max(12, maxLen + 2)) };
    });

    const wb = XLSX.utils.book_new();
    const sheetTitle = String(comp.title || 'Export').replace(/[\\/?*[\]:]/g, ' ').trim().slice(0, 31) || 'Export';
    XLSX.utils.book_append_sheet(wb, ws, sheetTitle);

    const safeName = (comp.title || 'ai_table').toLowerCase().replace(/[^a-z0-9_-]+/g, '_').replace(/^_+|_+$/g, '') || 'ai_table';
    const filename = `${safeName}.xlsx`;
    XLSX.writeFile(wb, filename);

    emit('table-exported', {
      title: comp.title || t('table'),
      filename,
      format: 'xlsx',
      rowCount: comp.rows.length,
    });
  } finally {
    tableExportingExcel[comp.id] = false;
  }
}
</script>

<style scoped>
.ai-dynamic-renderer {
  container-type: inline-size;
  container-name: ai-dynamic;
  width: 100%;
  min-width: 0;
}

.ai-tabular {
  font-variant-numeric: tabular-nums;
}

/* Container-Responsive KPI Grid (Graceful 4 -> 2x2 -> 1 reflow!) */
.ai-kpi-grid {
  display: grid;
  gap: 10px;
  width: 100%;
  min-width: 0;
}

.ai-kpi-grid--1 {
  grid-template-columns: 1fr;
}

.ai-kpi-grid--2 {
  grid-template-columns: repeat(auto-fit, minmax(min(180px, 100%), 1fr));
}

.ai-kpi-grid--many {
  grid-template-columns: repeat(auto-fit, minmax(min(162px, 100%), 1fr));
}

.ai-section-title,
.ai-card-title {
  color: var(--ai-text-primary, #0F172A);
}

.ai-section-subtitle,
.ai-card-subtitle {
  color: var(--ai-text-muted, #64748B);
}

.ai-dynamic-renderer--dark .ai-section-title,
.ai-dynamic-renderer--dark .ai-card-title {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-dynamic-renderer--dark .ai-section-subtitle,
.ai-dynamic-renderer--dark .ai-card-subtitle {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-ui-card,
.ai-kpi-card {
  background: var(--ai-surface, #FFFFFF);
  border-color: var(--ai-border, rgba(21, 101, 192, 0.13)) !important;
  box-shadow: var(--ai-card-shadow, 0 1px 3px rgba(15, 23, 42, 0.04));
  min-width: 0;
  max-width: 100%;
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-dynamic-renderer--dark .ai-ui-card,
.ai-dynamic-renderer--dark .ai-kpi-card {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18)) !important;
  box-shadow: var(--ai-card-shadow, 0 4px 14px rgba(0, 0, 0, 0.28));
}

.ai-kpi-card--clickable {
  cursor: pointer;
}

.ai-kpi-card--clickable:focus-visible {
  outline: 2px solid #42A5F5;
  outline-offset: 2px;
}

.ai-kpi-card--clickable:active {
  transform: scale(0.97);
}

.ai-kpi-label {
  color: var(--ai-text-muted, #64748B);
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  line-height: 1.35;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-dynamic-renderer--dark .ai-kpi-label {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-kpi-value {
  color: var(--ai-text-primary, #0F172A);
  font-size: 1.12rem;
  letter-spacing: -0.015em;
  line-height: 1.25;
  overflow-wrap: anywhere;
  word-break: break-word;
  font-variant-numeric: tabular-nums;
}

.ai-dynamic-renderer--dark .ai-kpi-value {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-kpi-footer {
  border-top: 1px solid var(--ai-border, rgba(21, 101, 192, 0.08));
}

.ai-dynamic-renderer--dark .ai-kpi-footer {
  border-top-color: var(--ai-border, rgba(66, 165, 245, 0.12));
}

.ai-kpi-subtitle {
  color: var(--ai-text-muted, #64748B);
  overflow-wrap: anywhere;
  word-break: break-word;
  line-height: 1.3;
}

.ai-dynamic-renderer--dark .ai-kpi-subtitle {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-kpi-arrow {
  opacity: 0.72;
  transition: transform 160ms cubic-bezier(0.23, 1, 0.32, 1), opacity 160ms ease;
}

/* Dynamic Data Table Frame */
.ai-dt-header {
  border-color: var(--ai-border, rgba(21, 101, 192, 0.12)) !important;
}

.ai-dynamic-renderer--dark .ai-dt-header {
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16)) !important;
}

.ai-dt-icon-badge {
  width: 28px;
  height: 28px;
  border-radius: 9px;
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.12));
}

.ai-dt-title-group {
  flex: 1 1 170px;
  min-width: 0;
}

.ai-dt-controls {
  flex: 0 1 auto;
  max-width: 100%;
}

.ai-table-search {
  min-width: 140px;
  max-width: 230px;
  flex: 1 1 150px;
}

.ai-dt-scroll-frame {
  width: 100%;
  max-width: 100%;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  border: none !important;
  border-radius: 0 !important;
  margin: 0 !important;
  background: transparent !important;
}

.ai-data-table :deep(.v-table__wrapper) {
  overflow-x: auto;
  max-height: 420px;
  -webkit-overflow-scrolling: touch;
  max-width: 100%;
}

.ai-data-table :deep(thead th) {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #EFF6FF !important;
  color: #1E293B !important;
  font-size: 11.5px !important;
  font-weight: 700 !important;
  letter-spacing: 0.015em;
  white-space: nowrap;
  padding: 10px 14px !important;
  border-bottom: 1px solid rgba(21, 101, 192, 0.16) !important;
}

.ai-dynamic-renderer--dark .ai-data-table :deep(thead th) {
  background: #182338 !important;
  color: #E2E8F0 !important;
  border-bottom: 1px solid rgba(66, 165, 245, 0.22) !important;
}

.ai-data-table :deep(tbody td) {
  font-size: 12.5px !important;
  padding: 8px 14px !important;
  color: var(--ai-text-primary, #0F172A);
  border-bottom: 1px solid rgba(21, 101, 192, 0.07) !important;
}

.ai-dynamic-renderer--dark .ai-data-table :deep(tbody td) {
  color: var(--ai-text-primary, #F1F5F9);
  border-bottom: 1px solid rgba(66, 165, 245, 0.11) !important;
}

.ai-data-table :deep(tbody tr:nth-child(even) td) {
  background: rgba(241, 245, 249, 0.65);
}

.ai-dynamic-renderer--dark .ai-data-table :deep(tbody tr:nth-child(even) td) {
  background: rgba(30, 41, 59, 0.36);
}

.ai-table-cell-text {
  display: inline-block;
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
  min-width: 90px;
  max-width: 260px;
  line-height: 1.38;
}

.ai-table-cell-num {
  font-variant-numeric: tabular-nums;
}

.ai-data-table :deep(.v-data-table-footer) {
  flex-wrap: wrap;
  gap: 6px;
  padding: 8px 12px;
  border-top: 1px solid var(--ai-border, rgba(21, 101, 192, 0.10));
}

.ai-table-summary {
  background: var(--ai-surface-subtle, #F8FAFC);
  border-color: var(--ai-border, rgba(21, 101, 192, 0.12)) !important;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-dynamic-renderer--dark .ai-table-summary {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16)) !important;
}

.ai-summary-pill {
  padding: 3px 9px;
  border-radius: 9999px;
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
}

.ai-dynamic-renderer--dark .ai-summary-pill {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

/* Comparison Grid (Container-Responsive) */
.ai-compare-row {
  background: var(--ai-surface-subtle, #F8FAFC);
  border-color: var(--ai-border, rgba(21, 101, 192, 0.10)) !important;
  min-width: 0;
}

.ai-dynamic-renderer--dark .ai-compare-row {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16)) !important;
}

.ai-compare-bars-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(190px, 100%), 1fr));
  gap: 10px 14px;
}

.ai-compare-label,
.ai-ui-alert {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-ui-btn,
.ai-route-btn {
  max-width: 100%;
  transition:
    transform 150ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-route-btn {
  height: auto !important;
  min-height: 30px;
  padding-top: 5px !important;
  padding-bottom: 5px !important;
}

.ai-route-btn :deep(.v-btn__content) {
  white-space: normal;
  text-align: start;
  line-height: 1.3;
}

.ai-ui-btn:active,
.ai-route-btn:active {
  transform: scale(0.97);
}

.text-ai-input :deep(.v-field--focused .v-field__outline) {
  color: #42A5F5 !important;
}

/* File Export Card */
.ai-export-accent-bar {
  height: 3px;
  width: 100%;
  background: linear-gradient(90deg, #1565C0 0%, #1E88E5 45%, #42A5F5 100%);
}

.ai-export-title {
  line-height: 1.3;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-export-filename-pill {
  padding: 3px 10px;
  border-radius: 9999px;
  background: var(--ai-surface-subtle, #F1F5F9);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
  color: var(--ai-text-primary, #0F172A);
  max-width: 100%;
  overflow-wrap: anywhere;
}

.ai-export-filename-pill code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 11.5px;
  font-weight: 600;
}

.ai-dynamic-renderer--dark .ai-export-filename-pill {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.22));
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-export-col-chip {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 11px !important;
}

.ai-export-truncated-alert {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-export-footer {
  border-top: 1px solid var(--ai-border, rgba(21, 101, 192, 0.10));
}

.ai-dynamic-renderer--dark .ai-export-footer {
  border-top-color: var(--ai-border, rgba(66, 165, 245, 0.14));
}

.ai-export-cta {
  letter-spacing: 0.01em;
}

.ai-export-expiry {
  white-space: nowrap;
}

@container ai-dynamic (max-width: 480px) {
  .ai-dt-title-group {
    flex-basis: 100%;
  }

  .ai-dt-controls {
    width: 100%;
  }

  .ai-table-search {
    max-width: none;
    flex: 1 1 130px;
  }

  .ai-kpi-value {
    font-size: 1.04rem;
  }

  .ai-export-actions {
    width: 100%;
  }

  .ai-export-cta {
    flex: 1 1 140px;
  }
}

@media (hover: hover) and (pointer: fine) {
  .ai-kpi-card--clickable:hover {
    border-color: var(--ai-border-strong, rgba(66, 165, 245, 0.45)) !important;
    transform: translateY(-1px);
    box-shadow: var(--ai-card-shadow-hover, 0 8px 20px rgba(21, 101, 192, 0.12));
  }

  .ai-kpi-card--clickable:hover .ai-kpi-arrow {
    opacity: 1;
    transform: translate(1px, -1px);
  }

  .ai-route-btn:hover {
    transform: translateY(-1px);
  }

  .ai-data-table :deep(tbody tr:hover td) {
    background: var(--ai-surface-hover, rgba(66, 165, 245, 0.08)) !important;
  }

  .ai-dynamic-renderer--dark .ai-data-table :deep(tbody tr:hover td) {
    background: var(--ai-surface-hover, rgba(66, 165, 245, 0.14)) !important;
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-ui-card,
  .ai-kpi-card,
  .ai-ui-btn,
  .ai-route-btn,
  .ai-kpi-arrow {
    transition: border-color 150ms ease, box-shadow 150ms ease;
  }

  .ai-kpi-card--clickable:hover,
  .ai-kpi-card--clickable:active,
  .ai-kpi-card--clickable:hover .ai-kpi-arrow,
  .ai-ui-btn:active,
  .ai-route-btn:hover,
  .ai-route-btn:active {
    transform: none;
  }
}
</style>
