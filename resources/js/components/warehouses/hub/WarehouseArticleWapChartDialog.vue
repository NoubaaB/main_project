<template>
  <v-dialog
    v-model="dialogOpen"
    max-width="980"
    width="95vw"
    scrollable
  >
    <v-card
      :class="['wh-wap-chart-dialog-card rounded-xl border bg-surface overflow-hidden', { 'wh-dark-root': isDark }]"
      style="border-radius: 20px !important;"
      elevation="16"
    >
      <!-- Warehouse Module Gradient Header -->
      <div
        class="px-5 px-sm-6 py-4 text-white d-flex align-center justify-space-between ga-3"
        style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);"
      >
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="wh-wap-chart-hero-icon flex-shrink-0">
            <v-icon color="white" size="22">mdi-chart-timeline-variant-shimmer</v-icon>
          </div>

          <div class="min-w-0">
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="font-weight-bold text-subtitle-1 text-white text-truncate">
                {{ tLabel('wh_wap_history_title', 'Article WAP History Over Time') }}
              </span>
              <v-chip
                v-if="articleMeta.name"
                size="x-small"
                color="white"
                variant="tonal"
                class="font-weight-bold wh-wap-header-chip"
              >
                <v-icon start size="12" color="white">{{ tIcon(articleMeta.stockable_type) }}</v-icon>
                {{ articleMeta.name }}
              </v-chip>
              <v-chip
                v-if="articleMeta.process"
                size="x-small"
                color="white"
                variant="outlined"
                class="font-weight-bold wh-wap-header-chip"
              >
                {{ articleMeta.process }}
              </v-chip>
            </div>

            <div class="text-caption text-white text-truncate mt-1" style="opacity: 0.92;">
              <span v-if="articleMeta.family_name">{{ articleMeta.family_name }} &bull; </span>
              {{ tLabel('wh_wap_history_subtitle', 'Weighted average price trajectory, configured rules & period volume') }}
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
                @click="fetchHistory(true)"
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
      <v-card-text class="pa-5 pa-sm-6 wh-wap-chart-scroll-body">
        <div class="wh-wap-chart-stack">
          <!-- VCalendar Range Filter Bar (AddCharge Pill Styling) -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-3">
            <div class="d-flex align-center flex-wrap ga-2" style="min-width: 260px; flex: 1 1 320px; max-width: 380px;">
              <v-menu
                v-model="dateMenuOpen"
                :close-on-content-click="false"
                location="bottom start"
                max-width="760"
              >
                <template #activator="{ props: menuProps }">
                  <v-text-field
                    v-bind="menuProps"
                    :model-value="dateRangeDisplay"
                    readonly
                    density="compact"
                    variant="outlined"
                    rounded="pill"
                    hide-details
                    color="#a21ee5"
                    prepend-inner-icon="mdi-calendar-range"
                    :label="tLabel('date_range', 'Date Range')"
                    class="cursor-pointer w-100"
                  >
                    <template #append-inner>
                      <v-icon size="18" class="opacity-70">mdi-chevron-down</v-icon>
                    </template>
                  </v-text-field>
                </template>

                <v-card
                  :class="['wh-wap-cal-popover pa-4 rounded-xl border bg-surface', { 'wh-dark-root': isDark }]"
                  elevation="12"
                >
                  <div class="d-flex align-center flex-wrap ga-2 mb-3">
                    <v-chip
                      v-for="preset in quickPresets"
                      :key="preset.key"
                      size="small"
                      :variant="activePreset === preset.key ? 'flat' : 'tonal'"
                      :color="activePreset === preset.key ? '#a21ee5' : undefined"
                      :class="['cursor-pointer font-weight-bold', { 'text-white': activePreset === preset.key }]"
                      @click="applyQuickPreset(preset.key)"
                    >
                      {{ preset.label }}
                    </v-chip>
                  </div>

                  <DatePicker
                    v-model.range="dateRangeModel"
                    color="purple"
                    mode="date"
                    :is-dark="isDark"
                    :locale="langShort"
                    :columns="smAndUp ? 2 : 1"
                    :max-date="new Date()"
                    expanded
                    borderless
                    @update:modelValue="onCalendarRangePicked"
                  />

                  <div class="d-flex align-center justify-end mt-3 pt-2 border-t">
                    <v-btn
                      size="x-small"
                      variant="tonal"
                      color="#a21ee5"
                      rounded="pill"
                      class="text-none font-weight-bold px-3"
                      @click="dateMenuOpen = false"
                    >
                      <v-icon start size="14">mdi-check</v-icon>
                      {{ tLabel('done', 'Done') }}
                    </v-btn>
                  </div>
                </v-card>
              </v-menu>
            </div>

            <!-- Inline Quick Preset Chips -->
            <div class="d-flex align-center flex-wrap ga-2">
              <v-chip
                v-for="preset in quickPresets"
                :key="'bar-' + preset.key"
                size="small"
                :variant="activePreset === preset.key ? 'flat' : 'tonal'"
                :color="activePreset === preset.key ? '#a21ee5' : undefined"
                :class="['cursor-pointer font-weight-bold', { 'text-white': activePreset === preset.key }]"
                @click="applyQuickPreset(preset.key)"
              >
                {{ preset.label }}
              </v-chip>
            </div>
          </div>

          <!-- Error Banner -->
          <v-alert
            v-if="loadError"
            type="error"
            variant="tonal"
            rounded="xl"
            density="comfortable"
          >
            <div class="d-flex align-center justify-space-between flex-wrap ga-2">
              <span class="text-body-2 font-weight-medium">{{ loadError }}</span>
              <v-btn
                size="small"
                color="error"
                variant="flat"
                rounded="pill"
                prepend-icon="mdi-refresh"
                class="text-none font-weight-bold"
                @click="fetchHistory(true)"
              >
                {{ tLabel('retry', 'Retry') }}
              </v-btn>
            </div>
          </v-alert>

          <!-- Loading Skeleton State -->
          <template v-if="loading && !hasLoadedOnce">
            <v-row dense>
              <v-col
                v-for="(accent, idx) in ['#a21ee5', '#9742f5', '#00897B', '#059669']"
                :key="'wap-kpi-skel-' + idx"
                cols="12"
                sm="6"
                lg="3"
              >
                <div
                  class="wh-wap-kpi-card rounded-xl border pa-4 bg-surface h-100"
                  :style="{ borderTop: `3px solid ${accent} !important` }"
                >
                  <div class="d-flex align-center justify-space-between ga-2 mb-2">
                    <div class="skel-bone skel-m-label"></div>
                    <div class="skel-bone flex-shrink-0" style="width: 32px; height: 32px; border-radius: 10px;"></div>
                  </div>
                  <div class="skel-bone skel-m-val mb-2"></div>
                  <div class="skel-bone skel-m-sub"></div>
                </div>
              </v-col>
            </v-row>
            <v-card class="rounded-xl border bg-surface pa-4" elevation="0">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <div class="skel-bone skel-circle" style="width: 20px; height: 20px;"></div>
                  <div class="skel-bone" style="width: 190px; height: 16px;"></div>
                  <div class="skel-bone skel-pill" style="width: 56px; height: 20px;"></div>
                </div>
                <div class="skel-bone skel-pill" style="width: 168px; height: 26px;"></div>
              </div>
              <v-skeleton-loader type="image" height="310" class="rounded-xl app-skel-transparent wh-wap-skel-img" />
            </v-card>
          </template>

          <!-- Loaded Content -->
          <template v-else>
            <!-- 4 KPI Summary Cards -->
            <v-row dense>
              <!-- 1. Current Effective WAP -->
              <v-col cols="12" sm="6" lg="3">
                <v-card
                  class="wh-wap-kpi-card pa-4 rounded-xl border bg-surface h-100"
                  elevation="0"
                  style="border-top: 3px solid #a21ee5 !important;"
                >
                  <div class="d-flex align-center justify-space-between ga-2">
                    <span class="wh-wap-kpi-lbl text-uppercase font-weight-bold text-medium-emphasis">
                      {{ tLabel('wh_current_effective_wap', 'Current Effective WAP') }}
                    </span>
                    <div class="wh-wap-kpi-icon" style="background: rgba(162, 30, 229, 0.12); color: #a21ee5;">
                      <v-icon size="17" color="#a21ee5">mdi-cash-sync</v-icon>
                    </div>
                  </div>
                  <div class="wh-wap-kpi-val tabular-nums mt-2" style="color: #a21ee5;">
                    {{ formatNumber(summaryData.current_wap) }}
                    <span class="wh-wap-kpi-unit">{{ currency }}/{{ unitLabel }}</span>
                  </div>
                  <div class="mt-2">
                    <v-chip
                      size="x-small"
                      :color="isConfiguredActive ? '#00897B' : '#546E7A'"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{
                        isConfiguredActive
                          ? tLabel('wh_wap_configured', 'Configured WAP')
                          : tLabel('wh_wap_historical', 'Historical WAP')
                      }}
                    </v-chip>
                  </div>
                </v-card>
              </v-col>

              <!-- 2. Period Weighted WAP -->
              <v-col cols="12" sm="6" lg="3">
                <v-card
                  class="wh-wap-kpi-card pa-4 rounded-xl border bg-surface h-100"
                  elevation="0"
                  style="border-top: 3px solid #9742f5 !important;"
                >
                  <div class="d-flex align-center justify-space-between ga-2">
                    <span class="wh-wap-kpi-lbl text-uppercase font-weight-bold text-medium-emphasis">
                      {{ tLabel('wh_period_weighted_wap', 'Period Weighted WAP') }}
                    </span>
                    <div class="wh-wap-kpi-icon" style="background: rgba(151, 66, 245, 0.12); color: #9742f5;">
                      <v-icon size="17" color="#9742f5">mdi-scale-balance</v-icon>
                    </div>
                  </div>
                  <div class="wh-wap-kpi-val tabular-nums mt-2" style="color: #9742f5;">
                    {{ formatNumber(summaryData.period_wap) }}
                    <span class="wh-wap-kpi-unit">{{ currency }}/{{ unitLabel }}</span>
                  </div>
                  <div class="text-caption text-medium-emphasis tabular-nums mt-2">
                    {{ formatInteger(summaryData.operations_count) }} {{ tLabel('operations', 'Operations') }}
                  </div>
                </v-card>
              </v-col>

              <!-- 3. Min / Max WAP + Trend % -->
              <v-col cols="12" sm="6" lg="3">
                <v-card
                  class="wh-wap-kpi-card pa-4 rounded-xl border bg-surface h-100"
                  elevation="0"
                  style="border-top: 3px solid #00897B !important;"
                >
                  <div class="d-flex align-center justify-space-between ga-2">
                    <span class="wh-wap-kpi-lbl text-uppercase font-weight-bold text-medium-emphasis">
                      {{ tLabel('wh_min_max_wap', 'Min / Max WAP') }}
                    </span>
                    <div class="wh-wap-kpi-icon" style="background: rgba(0, 137, 123, 0.12); color: #00897B;">
                      <v-icon size="17" color="#00897B">mdi-chart-bell-curve-cumulative</v-icon>
                    </div>
                  </div>
                  <div class="wh-wap-kpi-val tabular-nums mt-2" style="color: #00897B;">
                    {{ formatNumber(summaryData.min_wap) }} – {{ formatNumber(summaryData.max_wap) }}
                    <span class="wh-wap-kpi-unit">{{ currency }}</span>
                  </div>
                  <div class="d-flex align-center ga-2 mt-2">
                    <span class="text-caption text-medium-emphasis">{{ tLabel('wh_wap_trend_delta', 'Period Trend') }}:</span>
                    <v-chip
                      size="x-small"
                      :color="trendMeta.color"
                      variant="tonal"
                      class="font-weight-bold tabular-nums"
                    >
                      <v-icon start size="12">{{ trendMeta.icon }}</v-icon>
                      {{ trendMeta.label }}
                    </v-chip>
                  </div>
                </v-card>
              </v-col>

              <!-- 4. Volume & Total Value -->
              <v-col cols="12" sm="6" lg="3">
                <v-card
                  class="wh-wap-kpi-card pa-4 rounded-xl border bg-surface h-100"
                  elevation="0"
                  style="border-top: 3px solid #059669 !important;"
                >
                  <div class="d-flex align-center justify-space-between ga-2">
                    <span class="wh-wap-kpi-lbl text-uppercase font-weight-bold text-medium-emphasis">
                      {{ tLabel('quantity', 'Volume') }} &amp; {{ tLabel('total_value', 'Total Value') }}
                    </span>
                    <div class="wh-wap-kpi-icon" style="background: rgba(5, 150, 105, 0.12); color: #059669;">
                      <v-icon size="17" color="#059669">mdi-cube-outline</v-icon>
                    </div>
                  </div>
                  <div class="wh-wap-kpi-val tabular-nums mt-2" style="color: #059669;">
                    {{ formatQty(summaryData.total_qty) }}
                  </div>
                  <div class="text-caption font-weight-semibold text-medium-emphasis tabular-nums mt-2">
                    {{ formatCurrency(summaryData.total_price) }}
                  </div>
                </v-card>
              </v-col>
            </v-row>

            <!-- ApexChart Card with Days | Months | Years SegmentedPillToggle -->
            <v-card class="rounded-xl border bg-surface pa-4" elevation="0">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <v-icon size="20" color="#a21ee5">mdi-chart-line</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">
                    {{ tLabel('wh_wap_history_title', 'Article WAP History Over Time') }}
                  </span>
                  <v-chip size="x-small" variant="tonal" color="#a21ee5" class="font-weight-bold">
                    {{ currency }}/{{ unitLabel }}
                  </v-chip>
                </div>

                <div class="d-flex align-center flex-wrap ga-2">
                  <SegmentedPillToggle
                    :model-value="granularity"
                    :items="chartGranularityItems"
                    color="#a21ee5"
                    size="x-small"
                    @update:model-value="onGranularityChange"
                  />
                  <v-progress-circular v-if="loading" indeterminate size="16" width="2" color="#a21ee5" />
                </div>
              </div>

              <div
                v-if="!seriesRows.length"
                class="wh-wap-chart-empty d-flex flex-column align-center justify-center text-medium-emphasis"
              >
                <v-icon size="42" color="#a21ee5" class="mb-2" style="opacity: 0.45;">mdi-chart-timeline-variant</v-icon>
                <span class="text-caption font-weight-medium">{{ tLabel('no_data', 'No data available') }}</span>
              </div>

              <Suspense v-else>
                <LazyApexChart
                  :key="'wap-chart-' + granularity + '-' + (summaryData.has_configured_rules ? 'cfg' : 'hist') + '-' + (isDark ? 'dark' : 'light')"
                  type="line"
                  height="310"
                  :options="chartOptions"
                  :series="chartSeries"
                />
                <template #fallback>
                  <v-skeleton-loader type="image" height="310" class="rounded-xl app-skel-transparent wh-wap-skel-img" />
                </template>
              </Suspense>
            </v-card>

            <!-- Period Breakdown Data Table -->
            <v-card class="rounded-xl border bg-surface overflow-hidden" elevation="0">
              <div class="px-4 py-3 border-b d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" color="#a21ee5">mdi-table</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">
                    {{ tLabel('wh_period_breakdown', 'Period Breakdown') }}
                  </span>
                </div>
                <div class="d-flex align-center flex-wrap ga-2">
                  <v-progress-circular
                    v-if="isWorkerBusy"
                    indeterminate
                    size="14"
                    width="2"
                    color="#a21ee5"
                  />
                  <v-btn
                    v-if="activeFilterCount > 0"
                    size="x-small"
                    variant="tonal"
                    color="warning"
                    rounded="pill"
                    prepend-icon="mdi-filter-off"
                    class="text-none font-weight-bold"
                    @click="clearAllFilters"
                  >
                    {{ tLabel('clear_filters', 'Clear Filters') }}
                  </v-btn>
                  <v-chip size="x-small" variant="tonal" color="#a21ee5" class="font-weight-bold tabular-nums">
                    {{
                      activeFilterCount > 0
                        ? `${formatInteger(filteredRows.length)} / ${formatInteger(seriesRows.length)}`
                        : formatInteger(seriesRows.length)
                    }}
                  </v-chip>
                </div>
              </div>

              <!-- Compact Active Filter Chips & Multi-Sort Strip -->
              <div
                v-if="activeFilterCount > 0 || colSorts.length > 0"
                class="wh-wap-active-filters-strip px-4 py-2 border-b d-flex align-center flex-wrap ga-2"
              >
                <template v-if="activeFilterCount > 0">
                  <span class="text-caption font-weight-semibold text-medium-emphasis d-inline-flex align-center ga-1">
                    <v-icon size="13" color="#a21ee5">mdi-filter-variant</v-icon>
                    {{ activeFilterCount }} {{ tLabel('active_filters', 'active filters') }}:
                  </span>
                  <v-chip
                    v-for="chip in activeFilterChips"
                    :key="'wap-dlg-filter-' + chip.key"
                    size="x-small"
                    rounded="pill"
                    color="#a21ee5"
                    variant="tonal"
                    closable
                    class="font-weight-bold"
                    @click:close="clearFilter(chip.key)"
                  >
                    {{ chip.title }}: {{ chip.values.slice(0, 2).join(', ') }}{{ chip.count > 2 ? ` (+${chip.count - 2})` : '' }}
                  </v-chip>
                </template>

                <v-chip
                  v-if="colSorts.length > 0"
                  size="x-small"
                  rounded="pill"
                  color="#9742f5"
                  variant="outlined"
                  closable
                  class="font-weight-bold"
                  @click:close="clearSorts"
                >
                  <v-icon start size="12">mdi-sort</v-icon>
                  {{ colSorts.map((s, idx) => `${colSorts.length > 1 ? (idx + 1) + '.' : ''}${breakdownColTitle(s.key)} (${s.dir.toUpperCase()})`).join(' · ') }}
                </v-chip>
              </div>

              <div class="wh-wap-breakdown-wrap" :class="{ 'wh-wap-breakdown-wrap--dark': isDark }">
                <table class="wh-wap-breakdown-table">
                  <thead>
                    <tr>
                      <th
                        v-for="col in breakdownColumns"
                        :key="'wap-dlg-th-' + col.key"
                        :class="`text-${col.align}`"
                      >
                        <div
                          class="wh-th-inner"
                          :class="col.align === 'right' ? 'justify-end' : 'justify-start'"
                        >
                          <span
                            class="wh-th-title"
                            :title="tLabel('multi_sort_hint', 'Shift+Click or click sort icon to multi-sort')"
                            @click="toggleSort(col.key, $event)"
                          >
                            {{ col.title }}
                          </span>
                          <v-btn
                            v-if="getSortDir(col.key)"
                            icon
                            variant="text"
                            size="14"
                            class="wh-sort-btn"
                            :title="getSortDir(col.key) === 'asc' ? 'ASC' : 'DESC'"
                            @click.stop="toggleSort(col.key, $event)"
                          >
                            <v-icon size="12" color="#a21ee5">
                              {{ getSortDir(col.key) === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down' }}
                            </v-icon>
                          </v-btn>
                          <span v-if="getSortIdx(col.key) && colSorts.length > 1" class="wh-sort-badge">
                            {{ getSortIdx(col.key) }}
                          </span>
                          <TableColumnFilter
                            v-model="colFilters[col.key]"
                            :options="filterOpts(col.key)"
                            :counts="filterCountsFor(col.key)"
                            :title="col.title"
                            color="#a21ee5"
                          />
                        </div>
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-if="!filteredRows.length && !isWorkerBusy">
                      <td colspan="6" class="text-center py-8 text-caption text-medium-emphasis">
                        <div class="d-flex flex-column align-center justify-center ga-2">
                          <span>{{ tLabel('no_data', 'No data available') }}</span>
                          <v-btn
                            v-if="activeFilterCount > 0"
                            size="x-small"
                            variant="tonal"
                            color="warning"
                            rounded="pill"
                            prepend-icon="mdi-filter-off"
                            class="text-none font-weight-bold"
                            @click="clearAllFilters"
                          >
                            {{ tLabel('clear_filters', 'Clear Filters') }}
                          </v-btn>
                        </div>
                      </td>
                    </tr>
                    <tr
                      v-for="row in filteredRows"
                      v-else
                      :key="row.bucket || row.label"
                      class="wh-wap-breakdown-row"
                    >
                      <td class="text-left font-weight-semibold tabular-nums text-no-wrap">
                        {{ formatBucketLabel(row) }}
                      </td>
                      <td class="text-right tabular-nums text-no-wrap">
                        {{ formatQty(row.qty) }}
                      </td>
                      <td class="text-right tabular-nums text-no-wrap font-weight-semibold" style="color: #059669;">
                        {{ formatCurrency(row.total_price) }}
                      </td>
                      <td class="text-right tabular-nums text-no-wrap">
                        <div class="d-inline-flex align-center justify-end ga-2">
                          <span v-if="row.wap !== null && row.wap !== undefined" class="font-weight-bold" style="color: #a21ee5;">
                            {{ formatNumber(row.wap) }}
                            <span class="text-caption text-medium-emphasis">{{ currency }}/{{ unitLabel }}</span>
                          </span>
                          <span v-else class="text-medium-emphasis">-</span>

                          <v-tooltip
                            v-if="row.configured_wap !== null && row.configured_wap !== undefined"
                            :text="`${tLabel('wh_configured_wap_rule', 'Configured WAP Rule')}: ${formatNumber(row.configured_wap)} ${currency}/${unitLabel}`"
                            location="top"
                          >
                            <template #activator="{ props: tipProps }">
                              <v-chip
                                v-bind="tipProps"
                                size="x-small"
                                color="#00897B"
                                variant="tonal"
                                class="font-weight-bold tabular-nums"
                              >
                                {{ formatNumber(row.configured_wap) }}
                              </v-chip>
                            </template>
                          </v-tooltip>
                        </div>
                      </td>
                      <td class="text-right tabular-nums text-no-wrap text-caption">
                        <template v-if="row.min_price !== null && row.min_price !== undefined && row.max_price !== null && row.max_price !== undefined">
                          {{ formatNumber(row.min_price) }} – {{ formatNumber(row.max_price) }}
                          <span class="text-medium-emphasis">{{ currency }}</span>
                        </template>
                        <span v-else class="text-medium-emphasis">-</span>
                      </td>
                      <td class="text-right tabular-nums text-no-wrap font-weight-medium">
                        {{ formatInteger(row.operations_count) }}
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </v-card>
          </template>
        </div>
      </v-card-text>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount, defineAsyncComponent } from 'vue';
import axios from 'axios';
import moment from 'moment';
import { useDisplay } from 'vuetify';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';
import { useWarehouseWorkerTable } from '@/components/warehouses/composables/useWarehouseWorkerTable.js';

defineOptions({ name: 'WarehouseArticleWapChartDialog' });

const LazyApexChart = defineAsyncComponent(() => import('vue3-apexcharts'));

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  article: {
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

const emit = defineEmits(['update:modelValue']);

const { smAndUp } = useDisplay();

const {
  main,
  isDark,
  currency,
  locale,
  tLabel,
  formatNumber,
  formatInteger,
  formatCurrency,
  formatDate,
  tIcon,
} = useWarehouseFormatters();

const langShort = computed(() => main.lang?.short || locale.value || 'en');

const dialogOpen = computed({
  get: () => Boolean(props.modelValue),
  set: (val) => emit('update:modelValue', val),
});

function computePresetDates(preset) {
  const end = moment();
  let start = end.month() < 2
    ? moment().subtract(12, 'months').startOf('month')
    : moment().startOf('year');

  if (preset === '30d') {
    start = moment().subtract(30, 'days');
  } else if (preset === 'month') {
    start = moment().startOf('month');
  } else if (preset === 'this_year') {
    start = end.month() < 2
      ? moment().subtract(12, 'months').startOf('month')
      : moment().startOf('year');
  } else if (preset === '3y') {
    start = moment().subtract(2, 'years').startOf('year');
  } else if (preset === 'all_time') {
    start = moment('2000-01-01', 'YYYY-MM-DD');
  }

  return {
    start: start.format('YYYY-MM-DD'),
    end: end.format('YYYY-MM-DD'),
  };
}

function resolveInitialDates() {
  const fStart = props.filters?.date_start;
  const fEnd = props.filters?.date_end;
  if (fStart && fEnd && moment(fStart).isValid() && moment(fEnd).isValid()) {
    return {
      start: moment(fStart).format('YYYY-MM-DD'),
      end: moment(fEnd).format('YYYY-MM-DD'),
      preset: 'custom',
    };
  }
  const base = computePresetDates('this_year');
  return { ...base, preset: 'this_year' };
}

const initDates = resolveInitialDates();
const dateStart = ref(initDates.start);
const dateEnd = ref(initDates.end);
const activePreset = ref(initDates.preset);
const dateMenuOpen = ref(false);
const dateRangeModel = ref({
  start: moment(initDates.start, 'YYYY-MM-DD').toDate(),
  end: moment(initDates.end, 'YYYY-MM-DD').toDate(),
});

const granularity = ref('monthly');
const loading = ref(false);
const hasLoadedOnce = ref(false);
const loadError = ref('');
const historyPayload = ref(null);

const historyCache = new Map();
let activeAbortController = null;
let pillResizeTimer = null;

const quickPresets = computed(() => [
  { key: '30d', label: tLabel('last_30_days', 'Last 30 Days') },
  { key: 'month', label: tLabel('this_month', 'This Month') },
  { key: 'this_year', label: tLabel('wh_preset_this_year', 'This Year') },
  { key: '3y', label: tLabel('wh_preset_last_3_years', 'Last 3 Years') },
  { key: 'all_time', label: tLabel('wh_preset_all_time', 'All Time') },
]);

const chartGranularityItems = computed(() => [
  { value: 'daily', label: tLabel('wh_granularity_days', 'Days') },
  { value: 'monthly', label: tLabel('wh_granularity_months', 'Months') },
  { value: 'yearly', label: tLabel('wh_granularity_years', 'Years') },
]);

const dateRangeDisplay = computed(() => `${formatDate(dateStart.value)} → ${formatDate(dateEnd.value)}`);

const articleMeta = computed(() => {
  const payloadArt = historyPayload.value?.article || {};
  const propArt = props.article || {};
  return {
    stockable_type: payloadArt.stockable_type || propArt.stockable_type || 'FishType',
    stockable_id: payloadArt.stockable_id || propArt.stockable_id || null,
    name: payloadArt.name || propArt.name || '',
    family_name: payloadArt.family_name || propArt.family_name || '',
    process: payloadArt.process || propArt.process || '',
    unit: payloadArt.unit || propArt.unit || (props.scope === 'packaging' ? 'units' : 'Kg'),
  };
});

const isPackageType = computed(
  () => articleMeta.value.stockable_type === 'PackageType' || articleMeta.value.unit === 'units'
);

const unitLabel = computed(() =>
  isPackageType.value ? tLabel('wh_units_label', 'units') : 'Kg'
);

const summaryData = computed(() => {
  const s = historyPayload.value?.summary || {};
  return {
    current_wap: Number(s.current_wap ?? props.article?.effective_wap ?? 0),
    period_wap: Number(s.period_wap ?? 0),
    min_wap: Number(s.min_wap ?? 0),
    max_wap: Number(s.max_wap ?? 0),
    trend_pct: s.trend_pct !== undefined && s.trend_pct !== null ? Number(s.trend_pct) : 0,
    total_qty: Number(s.total_qty ?? 0),
    total_price: Number(s.total_price ?? 0),
    operations_count: Number(s.operations_count ?? 0),
    has_configured_rules: Boolean(s.has_configured_rules),
  };
});

const isConfiguredActive = computed(
  () => summaryData.value.has_configured_rules || Boolean(props.article?.is_wap_configured)
);

const trendMeta = computed(() => {
  const pct = summaryData.value.trend_pct;
  if (!Number.isFinite(pct) || Math.abs(pct) < 0.01) {
    return {
      color: 'grey',
      icon: 'mdi-trending-neutral',
      label: '0.00%',
    };
  }
  if (pct > 0) {
    return {
      color: '#00897B',
      icon: 'mdi-trending-up',
      label: `+${formatNumber(pct, 2)}%`,
    };
  }
  return {
    color: '#E65100',
    icon: 'mdi-trending-down',
    label: `${formatNumber(pct, 2)}%`,
  };
});

const seriesRows = computed(() =>
  (historyPayload.value?.series || []).map((row) => ({
    bucket: row.bucket || row.label || '',
    label: row.label || row.bucket || '-',
    qty: Number(row.qty || 0),
    total_price: Number(row.total_price || 0),
    wap: row.wap !== null && row.wap !== undefined ? Number(row.wap) : null,
    in_wap: row.in_wap !== null && row.in_wap !== undefined ? Number(row.in_wap) : null,
    out_wap: row.out_wap !== null && row.out_wap !== undefined ? Number(row.out_wap) : null,
    configured_wap:
      row.configured_wap !== null && row.configured_wap !== undefined
        ? Number(row.configured_wap)
        : null,
    min_price: row.min_price !== null && row.min_price !== undefined ? Number(row.min_price) : null,
    max_price: row.max_price !== null && row.max_price !== undefined ? Number(row.max_price) : null,
    operations_count: Number(row.operations_count || 0),
  }))
);

const breakdownColumns = computed(() => [
  {
    key: 'period',
    title: tLabel('period', 'Period'),
    align: 'left',
    numeric: true,
    valueGetter: (row) => formatBucketLabel(row) || '-',
    numGetter: (row) => {
      const raw = row?.bucket || row?.label || '';
      const parsed = moment(raw, ['YYYY-MM-DD', 'YYYY-MM', 'YYYY'], true);
      return parsed.isValid() ? parsed.valueOf() : 0;
    },
  },
  {
    key: 'qty',
    title: `${tLabel('quantity', 'Volume')} (${unitLabel.value})`,
    align: 'right',
    numeric: true,
    valueGetter: (row) => formatQty(row?.qty ?? 0),
    numGetter: (row) => Number(row?.qty || 0),
  },
  {
    key: 'total_price',
    title: tLabel('total_value', 'Total Value'),
    align: 'right',
    numeric: true,
    valueGetter: (row) => formatCurrency(row?.total_price ?? 0),
    numGetter: (row) => Number(row?.total_price || 0),
  },
  {
    key: 'wap',
    title: tLabel('wh_wap_price', 'Effective WAP'),
    align: 'right',
    numeric: true,
    valueGetter: (row) =>
      row?.wap !== null && row?.wap !== undefined
        ? `${formatNumber(row.wap)} ${currency.value}/${unitLabel.value}`
        : '-',
    numGetter: (row) => (row?.wap !== null && row?.wap !== undefined ? Number(row.wap) : 0),
  },
  {
    key: 'min_max',
    title: tLabel('wh_min_max_wap', 'Min–Max Price'),
    align: 'right',
    numeric: true,
    valueGetter: (row) =>
      row?.min_price !== null &&
      row?.min_price !== undefined &&
      row?.max_price !== null &&
      row?.max_price !== undefined
        ? `${formatNumber(row.min_price)} – ${formatNumber(row.max_price)} ${currency.value}`
        : '-',
    numGetter: (row) => (row?.max_price !== null && row?.max_price !== undefined ? Number(row.max_price) : 0),
  },
  {
    key: 'operations_count',
    title: tLabel('operations', 'Operations'),
    align: 'right',
    numeric: true,
    valueGetter: (row) => formatInteger(row?.operations_count || 0),
    numGetter: (row) => Number(row?.operations_count || 0),
  },
]);

const {
  filteredRows,
  colFilters,
  colSorts,
  filterOpts,
  filterCountsFor,
  isWorkerBusy,
  activeFilterCount,
  activeFilterChips,
  toggleSort,
  getSortDir,
  getSortIdx,
  clearFilter,
  clearAllFilters,
  clearSorts,
} = useWarehouseWorkerTable({
  rows: seriesRows,
  columns: breakdownColumns,
  searchQuery: '',
});

function breakdownColTitle(key) {
  return breakdownColumns.value.find((c) => c.key === key)?.title || key;
}

function formatQty(val) {
  const decimals = isPackageType.value ? 0 : 2;
  return `${formatNumber(val, decimals)} ${unitLabel.value}`;
}

function formatBucketLabel(row) {
  const raw = row?.bucket || row?.label || '';
  if (!raw) return '-';
  const parsed = moment(raw, ['YYYY-MM-DD', 'YYYY-MM', 'YYYY'], true);
  const m = (parsed.isValid() ? parsed : moment(raw)).locale(langShort.value);
  if (!m.isValid()) {
    return String(row?.label || raw);
  }
  if (granularity.value === 'yearly') {
    return m.format('YYYY');
  }
  if (granularity.value === 'monthly') {
    return m.format('MMM YYYY');
  }
  const startYear = String(dateStart.value || '').slice(0, 4);
  const endYear = String(dateEnd.value || '').slice(0, 4);
  const spansYears = Boolean(startYear && endYear && startYear !== endYear);
  return m.format(spansYears ? 'DD/MM/YY' : 'DD/MM');
}

const chartSeries = computed(() => {
  const list = [
    {
      name: `${tLabel('wh_wap_price', 'Effective WAP')} (${currency.value}/${unitLabel.value})`,
      type: 'area',
      data: seriesRows.value.map((r) => (r.wap !== null ? Math.round(r.wap * 100) / 100 : null)),
    },
  ];
  if (summaryData.value.has_configured_rules) {
    list.push({
      name: `${tLabel('wh_configured_wap_rule', 'Configured WAP Rule')} (${currency.value}/${unitLabel.value})`,
      type: 'line',
      data: seriesRows.value.map((r) =>
        r.configured_wap !== null ? Math.round(r.configured_wap * 100) / 100 : null
      ),
    });
  }
  return list;
});

const chartOptions = computed(() => {
  const dark = isDark.value;
  const textColor = dark ? '#CBD5E1' : '#334155';
  const gridColor = dark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(15, 23, 42, 0.08)';
  const hasCfg = summaryData.value.has_configured_rules;

  return {
    chart: {
      background: 'transparent',
      foreColor: textColor,
      toolbar: { show: false },
      zoom: { enabled: false },
      fontFamily: 'inherit',
    },
    theme: { mode: dark ? 'dark' : 'light' },
    colors: hasCfg ? ['#a21ee5', '#00897B'] : ['#a21ee5'],
    stroke: {
      width: hasCfg ? [3, 2.5] : [3],
      curve: 'smooth',
      dashArray: hasCfg ? [0, 6] : [0],
      connectNulls: true,
    },
    markers: {
      size: seriesRows.value.length <= 12 ? 5 : 3.5,
      hover: { size: 7 },
      strokeWidth: 2,
    },
    fill: {
      type: hasCfg ? ['gradient', 'solid'] : ['gradient'],
      opacity: hasCfg ? [0.3, 1] : [0.3],
      gradient: {
        shadeIntensity: 1,
        opacityFrom: dark ? 0.34 : 0.26,
        opacityTo: 0.02,
        stops: [0, 95, 100],
      },
    },
    dataLabels: { enabled: false },
    grid: {
      borderColor: gridColor,
      strokeDashArray: 4,
    },
    xaxis: {
      categories: seriesRows.value.map((r) => formatBucketLabel(r)),
      labels: {
        rotate: -25,
        style: { colors: textColor, fontSize: '11px' },
      },
      axisBorder: { color: gridColor },
      axisTicks: { color: gridColor },
    },
    yaxis: {
      labels: {
        style: { colors: textColor, fontSize: '11px' },
        formatter: (val) =>
          val === null || val === undefined ? '-' : `${formatNumber(val, 2)} ${currency.value}`,
      },
    },
    tooltip: {
      theme: dark ? 'dark' : 'light',
      shared: true,
      intersect: false,
      y: {
        formatter: (val) =>
          val === null || val === undefined
            ? '-'
            : `${formatNumber(val, 2)} ${currency.value}/${unitLabel.value}`,
      },
    },
    legend: {
      position: 'top',
      horizontalAlign: 'left',
      labels: { colors: textColor },
    },
  };
});

function applyQuickPreset(preset) {
  activePreset.value = preset;
  const next = computePresetDates(preset);
  dateStart.value = next.start;
  dateEnd.value = next.end;
  dateRangeModel.value = {
    start: moment(next.start, 'YYYY-MM-DD').toDate(),
    end: moment(next.end, 'YYYY-MM-DD').toDate(),
  };
  dateMenuOpen.value = false;
}

function onCalendarRangePicked(range) {
  if (!range?.start || !range?.end) return;
  activePreset.value = 'custom';
  dateStart.value = moment(range.start).format('YYYY-MM-DD');
  dateEnd.value = moment(range.end).format('YYYY-MM-DD');
  dateMenuOpen.value = false;
}

function onGranularityChange(nextGranularity) {
  granularity.value = nextGranularity;
  if (activePreset.value === 'custom' || activePreset.value === 'all_time') {
    return;
  }
  if (nextGranularity === 'monthly' && ['30d', 'month'].includes(activePreset.value)) {
    applyQuickPreset('this_year');
  } else if (nextGranularity === 'yearly' && ['30d', 'month', 'this_year'].includes(activePreset.value)) {
    applyQuickPreset('3y');
  }
}

function buildParams() {
  if (!props.article?.stockable_type || !props.article?.stockable_id) {
    return null;
  }
  return {
    stockable_type: props.article.stockable_type,
    stockable_id: props.article.stockable_id,
    scope: props.scope || 'all',
    warehouse_ids:
      Array.isArray(props.filters?.warehouse_ids) && props.filters.warehouse_ids.length
        ? [...props.filters.warehouse_ids]
        : undefined,
    client_id:
      props.scope === 'client' && props.filters?.client_id
        ? props.filters.client_id
        : undefined,
    date_start: dateStart.value || undefined,
    date_end: dateEnd.value || undefined,
    granularity: granularity.value || 'monthly',
  };
}

async function fetchHistory(bypassCache = false) {
  if (!dialogOpen.value) return;
  const params = buildParams();
  if (!params) return;

  const cacheKey = JSON.stringify(params);
  if (!bypassCache && historyCache.has(cacheKey)) {
    historyPayload.value = historyCache.get(cacheKey);
    hasLoadedOnce.value = true;
    loadError.value = '';
    return;
  }

  if (activeAbortController) {
    activeAbortController.abort();
  }
  activeAbortController = new AbortController();

  loading.value = true;
  loadError.value = '';

  try {
    const res = await axios.get('/api/warehouses/hub/article-wap-history', {
      params,
      signal: activeAbortController.signal,
    });
    const data = res?.data || null;
    historyCache.set(cacheKey, data);
    historyPayload.value = data;
    hasLoadedOnce.value = true;
  } catch (err) {
    if (axios.isCancel(err) || err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') {
      return;
    }
    loadError.value =
      err?.response?.data?.message ||
      err?.message ||
      tLabel('no_data', 'Failed to load WAP history');
  } finally {
    loading.value = false;
  }
}

function close() {
  dialogOpen.value = false;
}

watch(
  () => [
    props.modelValue,
    props.article?.stockable_type,
    props.article?.stockable_id,
    props.refreshVersion,
  ],
  ([open, type, id, refreshVer], prevVal) => {
    const [prevOpen, prevType, prevId, prevRefreshVer] = Array.isArray(prevVal) ? prevVal : [];

    if (!open) {
      if (pillResizeTimer) {
        clearTimeout(pillResizeTimer);
        pillResizeTimer = null;
      }
      if (activeAbortController) {
        activeAbortController.abort();
      }
      return;
    }

    const articleChanged = type !== prevType || id !== prevId;
    const refreshed = refreshVer !== prevRefreshVer;

    if (articleChanged || refreshed) {
      historyCache.clear();
      if (articleChanged) {
        historyPayload.value = null;
        hasLoadedOnce.value = false;
        clearAllFilters();
        clearSorts();
      }
    }

    if (open && !prevOpen) {
      clearAllFilters();
      clearSorts();
      granularity.value = 'monthly';
      const initial = resolveInitialDates();
      dateStart.value = initial.start;
      dateEnd.value = initial.end;
      activePreset.value = initial.preset;
      dateRangeModel.value = {
        start: moment(initial.start, 'YYYY-MM-DD').toDate(),
        end: moment(initial.end, 'YYYY-MM-DD').toDate(),
      };
      if (pillResizeTimer) {
        clearTimeout(pillResizeTimer);
      }
      pillResizeTimer = setTimeout(() => {
        window.dispatchEvent(new Event('resize'));
      }, 180);
    }

    fetchHistory(refreshed);
  },
  { immediate: true }
);

watch([dateStart, dateEnd, granularity], () => {
  if (!dialogOpen.value) return;
  fetchHistory(false);
});

onBeforeUnmount(() => {
  if (pillResizeTimer) {
    clearTimeout(pillResizeTimer);
    pillResizeTimer = null;
  }
  if (activeAbortController) {
    activeAbortController.abort();
  }
});
</script>

<style scoped>
.wh-wap-chart-dialog-card {
  background: rgb(var(--v-theme-surface));
}

.wh-wap-chart-hero-icon {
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

.wh-wap-header-chip {
  border-color: rgba(255, 255, 255, 0.42) !important;
}

.wh-wap-chart-scroll-body {
  max-height: 78vh;
}

.wh-wap-chart-stack {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.wh-wap-cal-popover {
  border-radius: 16px !important;
}

.wh-wap-kpi-card {
  background: rgba(var(--v-theme-on-surface), 0.018);
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
  transition: transform 0.16s ease, box-shadow 0.16s ease;
}

.wh-wap-kpi-card:hover {
  transform: translateY(-2px);
}

.wh-wap-kpi-lbl {
  font-size: 0.7rem;
  letter-spacing: 0.04em;
  line-height: 1.25;
}

.wh-wap-kpi-icon {
  width: 32px;
  height: 32px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.wh-wap-kpi-val {
  font-size: 1.15rem;
  font-weight: 800;
  line-height: 1.25;
  white-space: nowrap;
}

.wh-wap-kpi-unit {
  font-size: 0.72rem;
  font-weight: 600;
  opacity: 0.8;
}

.wh-wap-chart-empty {
  min-height: 310px;
}

.wh-wap-breakdown-wrap {
  max-height: 280px;
  overflow: auto;
}

.wh-wap-breakdown-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 12.5px;
}

.wh-wap-breakdown-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #f8fafc;
  color: #475569;
  font-size: 10.5px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  padding: 9px 12px;
  border-bottom: 1px solid rgba(15, 23, 42, 0.1);
  white-space: nowrap;
}

.wh-wap-breakdown-wrap--dark .wh-wap-breakdown-table thead th {
  background: #162032;
  color: #cbd5e1;
  border-bottom: 1px solid rgba(255, 255, 255, 0.1);
}

.wh-wap-breakdown-table tbody td {
  padding: 8px 12px;
  border-bottom: 1px solid rgba(15, 23, 42, 0.06);
  vertical-align: middle;
}

.wh-wap-breakdown-wrap--dark .wh-wap-breakdown-table tbody td {
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}

.wh-wap-breakdown-row:hover {
  background: rgba(162, 30, 229, 0.045);
}

.wh-dark-root .wh-wap-breakdown-row:hover {
  background: rgba(162, 30, 229, 0.11);
}

.wh-wap-active-filters-strip {
  background: rgba(162, 30, 229, 0.035);
}

.wh-dark-root .wh-wap-active-filters-strip {
  background: rgba(162, 30, 229, 0.08);
}

.wh-th-inner {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  width: 100%;
}

.wh-th-title {
  cursor: pointer;
  user-select: none;
  transition: color 0.15s ease;
}

.wh-th-title:hover {
  color: #a21ee5;
}

.wh-sort-btn {
  min-width: 16px !important;
  width: 16px !important;
  height: 16px !important;
}

.wh-sort-badge {
  font-size: 9px;
  background: #a21ee5;
  color: #fff;
  border-radius: 50%;
  width: 14px;
  height: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
  flex-shrink: 0;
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
  animation: whWapSkelShimmer 1.4s infinite;
}

.wh-dark-root .skel-bone::after {
  background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.1), transparent);
}

@keyframes whWapSkelShimmer {
  100% {
    transform: translateX(100%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .skel-bone::after {
    animation: none !important;
  }
}

.wh-wap-skel-img :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
  margin: 0 !important;
}

.skel-m-label {
  width: 60%;
  height: 11px;
}

.skel-m-val {
  width: 80%;
  height: 22px;
}

.skel-m-sub {
  width: 52%;
  height: 11px;
}
</style>
