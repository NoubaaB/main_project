<template>
  <v-card class="lqc-card" elevation="0">
    <!-- Petrol-Cyan Hero Header (Matching ListCharge / ListProduction / ListShipping) -->
    <div class="lqc-hero">
      <div class="lqc-hero-glow"></div>
      <div class="lqc-hero-inner">
        <!-- Left: Frosted Icon + Title & Subtitle -->
        <div class="d-flex align-center ga-4 flex-wrap">
          <div class="lqc-hero-icon">
            <v-icon size="28" color="white">mdi-clipboard-check-outline</v-icon>
          </div>
          <div>
            <div class="lqc-hero-title">{{ $t('quality_control_list') }}</div>
            <div class="text-white text-caption" style="opacity: .84;">
              {{ $t('qc_list_subtitle') }}
            </div>
          </div>
        </div>

        <!-- Center: Inline Frosted Hero KPI Badges -->
        <div class="d-flex align-center ga-2 flex-wrap">
          <div class="lqc-hero-kpi">
            <div class="d-flex align-center ga-1">
              <v-icon size="14" color="white">mdi-counter</v-icon>
              <span class="lqc-kpi-val">{{ heroStats.total }}</span>
            </div>
            <span class="lqc-kpi-lbl">{{ $t('records') }}</span>
          </div>

          <div class="lqc-hero-kpi">
            <div class="d-flex align-center ga-1">
              <v-icon size="14" color="#6EE7B7">mdi-check-decagram-outline</v-icon>
              <span class="lqc-kpi-val">
                {{ heroStats.passRate }}%
                <small class="lqc-kpi-sub">· {{ heroStats.avgScore }}%</small>
              </span>
            </div>
            <span class="lqc-kpi-lbl">{{ $t('qc_pass_rate') }}</span>
          </div>

          <div class="lqc-hero-kpi">
            <div class="d-flex align-center ga-1">
              <v-icon size="14" color="white">mdi-weight-kilogram</v-icon>
              <span class="lqc-kpi-val">{{ main.formatDisplayNumber(heroStats.totalQty) }} <small>Kg</small></span>
            </div>
            <span class="lqc-kpi-lbl">{{ $t('qc_total_quantity_kg') }}</span>
          </div>

          <div
            class="lqc-hero-kpi lqc-hero-kpi--clickable"
            role="button"
            tabindex="0"
            :title="$t('qc_tab_pending')"
            @click="goToPendingTab"
            @keydown.enter.prevent="goToPendingTab"
          >
            <div class="d-flex align-center ga-1">
              <v-icon size="14" color="#FCD34D">mdi-clock-alert-outline</v-icon>
              <span class="lqc-kpi-val">{{ pendingInspections.length }}</span>
            </div>
            <span class="lqc-kpi-lbl">{{ $t('qc_pending_approvals') }}</span>
          </div>

          <div class="lqc-hero-kpi" :class="{ 'lqc-hero-kpi--alert': heroStats.failCount > 0 || heroStats.criticalCount > 0 }">
            <div class="d-flex align-center ga-1">
              <v-icon size="14" color="#FCA5A5">mdi-shield-alert-outline</v-icon>
              <span class="lqc-kpi-val">
                {{ heroStats.failCount }}
                <small v-if="heroStats.criticalCount > 0" class="lqc-kpi-ccp">· {{ heroStats.criticalCount }} CCP</small>
              </span>
            </div>
            <span class="lqc-kpi-lbl">{{ $t('qc_non_conformities') }}</span>
          </div>
        </div>

        <!-- Right: Contextual Print Selected + Refresh + Quality Management + New Inspection -->
        <div class="lqc-hero-actions">
          <v-btn
            v-if="selectedIds.length > 0"
            variant="flat"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-printer-outline"
            class="text-none font-weight-bold lqc-hero-cta flex-shrink-0"
            style="white-space: nowrap;"
            :loading="batchPrinting"
            @click="printSelectedRecords()"
          >
            {{ $t('qc_print_selected_count', { count: selectedIds.length }) }}
          </v-btn>

          <v-btn
            variant="tonal"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-refresh"
            class="text-none font-weight-medium flex-shrink-0"
            style="white-space: nowrap;"
            :loading="loadingInspections"
            @click="fetchInspections(true)"
          >
            {{ $t('refresh') }}
          </v-btn>

          <v-btn
            v-if="auth.hasPermission('settings.quality')"
            variant="tonal"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-tune-variant"
            class="text-none font-weight-medium flex-shrink-0"
            style="white-space: nowrap;"
            @click="$router.push({ name: 'quality_management' })"
          >
            {{ $t('quality_management') }}
          </v-btn>

          <v-btn
            v-if="canCreate"
            variant="flat"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-plus"
            class="text-none font-weight-bold lqc-hero-cta flex-shrink-0"
            style="white-space: nowrap;"
            @click="openNewInspection"
          >
            {{ $t('qc_new_inspection') }}
          </v-btn>
        </div>
      </div>
    </div>

    <!-- Top Segmented Pill Bar -->
    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mx-4 mt-3">
      <SegmentedPillToggle
        v-model="activeTab"
        :items="tabItems"
        color="#0E7490"
      />

      <div class="d-flex align-center flex-wrap ga-2">
        <v-chip
          v-if="datePreset !== 'all' && dateRange[0]"
          size="small"
          color="#0E7490"
          variant="tonal"
          rounded="pill"
          class="font-weight-bold"
          closable
          @click:close="resetDateFilterToAll"
        >
          <v-icon start size="14">mdi-calendar-range</v-icon>
          {{ formatDisplayDate(dateRange[0]) }} → {{ formatDisplayDate(dateRange[1] || dateRange[0]) }}
        </v-chip>

        <v-chip
          v-if="activeTab !== 'analytics'"
          size="small"
          color="#0E7490"
          :variant="showAnalyticsRow ? 'tonal' : 'outlined'"
          rounded="pill"
          class="font-weight-bold cursor-pointer lqc-analytics-toggle"
          @click="toggleAnalyticsRow"
        >
          <v-icon start size="15">
            {{ showAnalyticsRow ? 'mdi-chart-box-minus-outline' : 'mdi-chart-box-plus-outline' }}
          </v-icon>
          {{ $t(showAnalyticsRow ? 'qc_hide_analytics_row' : 'qc_show_analytics_row') }}
        </v-chip>
      </div>
    </div>

    <!-- TAB: All Inspections & Pending Approvals -->
    <v-card-text v-show="activeTab === 'all' || activeTab === 'pending'" class="pa-4 pt-3">
      <!-- 3-Column Analytics Row (Matching ListCharge / ListProduction / ListShipping) -->
      <v-expand-transition>
        <v-row v-if="showAnalyticsRow" dense class="mb-3">
          <!-- Left (md=3): Date Range Calendar Card -->
          <v-col cols="12" md="3">
            <div class="lqc-panel-card">
              <div class="lqc-panel-header d-flex align-center justify-space-between mb-2">
                <div class="d-flex align-center">
                  <v-icon size="16" color="#0E7490" class="mr-1">mdi-calendar-range</v-icon>
                  <span>{{ $t('date_range') }}</span>
                </div>
                <v-chip v-if="activePresetLabel" size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold">
                  {{ activePresetLabel }}
                </v-chip>
              </div>

              <!-- Quick Date Presets Segmented Pill Toggle -->
              <div class="mb-2 d-flex justify-center lqc-date-presets-wrapper">
                <SegmentedPillToggle
                  v-model="datePreset"
                  :items="datePresetOptions"
                  color="#0E7490"
                  size="x-small"
                  @update:model-value="onDatePresetChange"
                />
              </div>

              <!-- VCalendar Date Range Picker -->
              <DatePicker
                v-model.range="dateRangeVC"
                color="cyan"
                :is-dark="main.is_dark"
                :locale="main.lang?.short || 'en'"
                mode="date"
                :max-date="new Date()"
                expanded
                borderless
                transparent
                @update:model-value="onDateRangeChange"
              />

              <!-- Formatted Start -> End Chip Strip Below Calendar -->
              <div class="lqc-selected-range mt-2 pt-2 border-t d-flex align-center justify-center ga-2 flex-nowrap">
                <template v-if="datePreset !== 'all' && dateRange[0]">
                  <v-chip size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold" :title="$t('start_date')">
                    <v-icon start size="12">mdi-calendar-start</v-icon>
                    {{ formatDisplayDate(dateRange[0]) }}
                  </v-chip>
                  <v-icon size="12" color="grey">mdi-arrow-right</v-icon>
                  <v-chip size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold" :title="$t('end_date')">
                    <v-icon start size="12">mdi-calendar-end</v-icon>
                    {{ formatDisplayDate(dateRange[1] || dateRange[0]) }}
                  </v-chip>
                </template>
                <v-chip v-else size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold">
                  <v-icon start size="12">mdi-calendar-multiple</v-icon>
                  {{ $t('qc_period_all') }}
                </v-chip>
              </div>
            </div>
          </v-col>

          <!-- Center (md=6): Interactive Conformity Trend Chart Card -->
          <v-col cols="12" md="6">
            <div class="lqc-panel-card" style="height: 100%;">
              <div class="lqc-panel-header d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="d-flex align-center">
                  <v-icon size="16" color="#0E7490" class="mr-1">mdi-chart-areaspline</v-icon>
                  <span>{{ $t('qc_conformity_trend') }}</span>
                </div>
                <SegmentedPillToggle
                  v-model="chartMode"
                  :items="chartModeOptions"
                  color="#0E7490"
                  size="x-small"
                />
              </div>

              <!-- Skeleton while loading -->
              <div
                v-if="loadingInspections && inspections.length === 0"
                class="d-flex flex-column justify-space-between"
                style="height: 270px; padding: 16px;"
              >
                <div class="d-flex align-end justify-space-between ga-2" style="height: 210px; width: 100%;">
                  <div
                    v-for="b in 12"
                    :key="'lqc-chart-skel-' + b"
                    class="skel-bone"
                    :style="{ width: '5%', height: (25 + ((b * 19) % 65)) + '%', borderRadius: '4px 4px 0 0' }"
                  ></div>
                </div>
                <div class="d-flex justify-space-between mt-2">
                  <div
                    v-for="t in 6"
                    :key="'lqc-chart-lbl-' + t"
                    class="skel-bone"
                    style="width: 36px; height: 10px; border-radius: 4px;"
                  ></div>
                </div>
              </div>

              <!-- Theme-Aware Stacked Bar + Avg Score Line Chart -->
              <apexchart
                v-else-if="rowTrendData.categories.length > 0"
                type="line"
                :height="270"
                :options="rowTrendChartOptions"
                :series="rowTrendData.series"
              />

              <div v-else class="d-flex flex-column align-center justify-center" style="height: 240px; opacity: .5;">
                <v-icon size="46" color="grey">mdi-chart-line-variant</v-icon>
                <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
              </div>
            </div>
          </v-col>

          <!-- Right (md=3): Source & Grade Breakdown Statistics Card -->
          <v-col cols="12" md="3">
            <div class="lqc-panel-card lqc-stats-panel" style="height: 100%; overflow-y: auto;">
              <div class="lqc-panel-header d-flex align-center justify-space-between">
                <div class="d-flex align-center">
                  <v-icon size="16" color="#0E7490" class="mr-1">mdi-chart-box-outline</v-icon>
                  <span>{{ $t('qc_source_breakdown') }}</span>
                </div>
                <div v-if="loadingInspections && inspections.length === 0" class="skel-bone skel-pill" style="width: 32px; height: 20px;"></div>
                <v-chip v-else size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold">
                  {{ heroStats.total }}
                </v-chip>
              </div>

              <!-- Skeleton while loading -->
              <div v-if="loadingInspections && inspections.length === 0" class="d-flex flex-column py-1">
                <div v-for="s in 3" :key="'lqc-skel-stat-' + s" class="lqc-stat-item mb-2">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <div class="skel-bone skel-pill" style="width: 92px; height: 18px;"></div>
                    <div class="skel-bone skel-pill" style="width: 40px; height: 18px;"></div>
                  </div>
                  <div class="skel-bone skel-pill mb-1" style="width: 100%; height: 5px;"></div>
                  <div class="d-flex justify-space-between">
                    <div class="skel-bone" style="width: 68px; height: 11px;"></div>
                    <div class="skel-bone" style="width: 52px; height: 11px;"></div>
                  </div>
                </div>

                <v-divider class="my-2" color="#0E7490" />

                <!-- Grade Distribution Pills Skeleton -->
                <div class="d-flex align-center ga-1 mb-1">
                  <div class="skel-bone skel-circle flex-shrink-0" style="width: 13px; height: 13px;"></div>
                  <div class="skel-bone" style="width: 86px; height: 11px;"></div>
                </div>
                <div class="d-flex flex-wrap ga-1 mb-2">
                  <div class="skel-bone skel-pill" style="width: 62px; height: 20px;"></div>
                  <div class="skel-bone skel-pill" style="width: 54px; height: 20px;"></div>
                  <div class="skel-bone skel-pill" style="width: 54px; height: 20px;"></div>
                  <div class="skel-bone skel-pill" style="width: 78px; height: 20px;"></div>
                </div>

                <v-divider class="my-2" />

                <!-- Compact Totals Skeleton -->
                <div class="d-flex flex-column ga-1">
                  <div class="d-flex align-center justify-space-between">
                    <div class="d-flex align-center ga-1">
                      <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                      <div class="skel-bone" style="width: 92px; height: 11px;"></div>
                    </div>
                    <div class="skel-bone" style="width: 66px; height: 11px;"></div>
                  </div>
                  <div class="d-flex align-center justify-space-between">
                    <div class="d-flex align-center ga-1">
                      <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                      <div class="skel-bone" style="width: 104px; height: 11px;"></div>
                    </div>
                    <div class="skel-bone" style="width: 44px; height: 11px;"></div>
                  </div>
                </div>
              </div>

              <template v-else>
                <!-- Per-Source Breakdown -->
                <div
                  v-for="src in sourceBreakdown"
                  :key="src.key"
                  class="lqc-stat-item mb-2"
                  :class="{ 'lqc-stat-item--active': advFilter.sourceModules.includes(src.key) }"
                  role="button"
                  tabindex="0"
                  @click="toggleQuickSourceFilter(src.key)"
                  @keydown.enter.prevent="toggleQuickSourceFilter(src.key)"
                >
                  <div class="d-flex align-center justify-space-between mb-1">
                    <v-chip size="x-small" :color="src.color" variant="tonal" class="font-weight-bold">
                      <v-icon start size="12">{{ src.icon }}</v-icon>
                      {{ src.label }} ({{ src.count }})
                    </v-chip>
                    <v-chip size="x-small" :color="src.color" variant="flat" class="font-weight-bold text-white">
                      {{ src.share }}%
                    </v-chip>
                  </div>
                  <v-progress-linear
                    :model-value="src.share"
                    :color="src.color"
                    height="5"
                    rounded
                    class="mb-1"
                  />
                  <div class="d-flex align-center justify-space-between text-caption">
                    <span class="d-flex align-center ga-1 text-medium-emphasis">
                      <v-icon size="12" :color="src.color">mdi-weight-kilogram</v-icon>
                      <b :style="{ color: src.color }">{{ main.formatDisplayNumber(src.qty) }} Kg</b>
                    </span>
                    <span class="text-medium-emphasis">
                      {{ $t('qc_avg_conformity_score') }}: <b>{{ src.avgScore }}%</b>
                    </span>
                  </div>
                </div>

                <v-divider class="my-2" color="#0E7490" />

                <!-- Grade Distribution Pills -->
                <div class="text-caption font-weight-bold text-medium-emphasis mb-1 d-flex align-center ga-1">
                  <v-icon size="13" color="#0E7490">mdi-star-circle-outline</v-icon>
                  <span>{{ $t('qc_overall_grade') }}</span>
                </div>
                <div class="d-flex flex-wrap ga-1 mb-2">
                  <v-chip
                    v-for="g in gradeBreakdown"
                    :key="g.key"
                    size="x-small"
                    :color="g.color"
                    :variant="advFilter.grades.includes(g.key) ? 'flat' : 'tonal'"
                    :class="['font-weight-bold cursor-pointer', { 'text-white': advFilter.grades.includes(g.key) }]"
                    @click="toggleQuickGradeFilter(g.key)"
                  >
                    <v-icon start size="11">{{ g.icon }}</v-icon>
                    {{ g.label }}: {{ g.count }}
                  </v-chip>
                </div>

                <v-divider class="my-2" />

                <!-- Compact Totals -->
                <div class="d-flex flex-column ga-1 text-caption">
                  <div class="d-flex align-center justify-space-between">
                    <span class="d-flex align-center ga-1 font-weight-bold">
                      <v-icon size="14" color="#0E7490">mdi-sigma</v-icon>
                      {{ $t('qc_total_quantity_kg') }}
                    </span>
                    <b class="lqc-accent-text fnm-currency-num">{{ main.formatDisplayNumber(heroStats.totalQty) }} Kg</b>
                  </div>
                  <div class="d-flex align-center justify-space-between">
                    <span class="d-flex align-center ga-1 font-weight-bold">
                      <v-icon size="14" color="success">mdi-check-decagram-outline</v-icon>
                      {{ $t('qc_avg_conformity_score') }}
                    </span>
                    <b class="text-success fnm-currency-num">{{ heroStats.avgScore }}%</b>
                  </div>
                </div>
              </template>
            </div>
          </v-col>
        </v-row>
      </v-expand-transition>

      <!-- Main Unified ErpDataTable (Zero Pagination, Multi-Select, Expandable Criteria, Sticky Footer, Fullscreen Teleport) -->
      <ErpDataTable
        :key="activeTab"
        :table-key="activeTab === 'pending' ? 'qc_list_pending' : 'qc_list_inspections'"
        :items="tableItems"
        :headers="activeHeaders"
        :loading="loadingInspections"
        color="#0E7490"
        :title="activeTab === 'pending' ? $t('qc_tab_pending') : $t('quality_control_list')"
        :subtitle="$t('qc_list_subtitle')"
        :icon="activeTab === 'pending' ? 'mdi-clock-alert-outline' : 'mdi-clipboard-check-outline'"
        :export-filename="activeTab === 'pending' ? 'quality_control_pending_approvals' : 'quality_control_list'"
        :selectable="true"
        v-model:selected="selectedIds"
        :expandable="true"
        :show-footer="true"
        :actions-width="156"
        :external-filter-count="activeExternalFilterCount"
        :get-column-value="getColumnValue"
        :get-sort-value="getSortValue"
        :get-export-value="getExportValue"
        :can-create="canCreate"
        :create-label="$t('qc_new_inspection')"
        :empty-icon="'mdi-clipboard-text-search-outline'"
        :empty-title="activeTab === 'pending' ? $t('qc_no_pending_approvals') : $t('qc_no_record')"
        @create="openNewInspection"
        @clear-filters="clearAllFilters"
        @row-contextmenu="onRowContextMenu"
        @filtered-items-change="onTableFilteredItemsChange"
      >
        <!-- Fullscreen Expanded View KPI Strip -->
        <template #fullscreen-kpis="{ filteredItems, selected, selectedItems }">
          <v-chip size="small" variant="tonal" color="success" rounded="pill" class="font-weight-bold fnm-currency-num">
            <v-icon start size="14">mdi-check-decagram-outline</v-icon>
            {{ $t('qc_pass_rate') }}: {{ computeStatsForList(filteredItems).passRate }}%
          </v-chip>
          <v-chip size="small" variant="tonal" color="#0E7490" rounded="pill" class="font-weight-bold fnm-currency-num">
            <v-icon start size="14">mdi-weight-kilogram</v-icon>
            {{ main.formatDisplayNumber(computeStatsForList(filteredItems).totalQty) }} Kg
          </v-chip>
          <v-btn
            v-if="selected.length > 0"
            variant="flat"
            color="#0E7490"
            rounded="pill"
            size="small"
            prepend-icon="mdi-printer-outline"
            class="erp-dt-btn text-white font-weight-bold text-none"
            :loading="batchPrinting"
            @click="printSelectedRecords(selectedItems)"
          >
            {{ $t('qc_print_selected_count', { count: selected.length }) }}
          </v-btn>
        </template>

        <!-- Toolbar Left Extra: Conformity Spotlight Pills + Advanced Filters Toggle -->
        <template #toolbar-left-extra>
          <!-- Conformity Spotlight Pills (Matching ListCharge / ListProduction .erp-invoice-spotlight) -->
          <div class="erp-invoice-spotlight lqc-conformity-spotlight" role="group" :aria-label="$t('qc_status')">
            <button
              type="button"
              class="erp-invoice-spotlight__btn"
              :class="{ 'erp-invoice-spotlight__btn--active': conformityFilter === 'all' }"
              :aria-pressed="conformityFilter === 'all'"
              @click="conformityFilter = 'all'"
            >
              <span>{{ $t('all') }}</span>
              <span class="lqc-spotlight-count">{{ spotlightCounts.all }}</span>
            </button>
            <button
              type="button"
              class="erp-invoice-spotlight__btn lqc-spotlight-btn--pass"
              :class="{ 'erp-invoice-spotlight__btn--active': conformityFilter === 'pass' }"
              :aria-pressed="conformityFilter === 'pass'"
              @click="conformityFilter = conformityFilter === 'pass' ? 'all' : 'pass'"
            >
              <v-icon size="13" color="#059669">mdi-check-decagram</v-icon>
              <span>{{ $t('qc_pass') }}</span>
              <span class="lqc-spotlight-count lqc-spotlight-count--pass">{{ spotlightCounts.pass }}</span>
            </button>
            <button
              type="button"
              class="erp-invoice-spotlight__btn lqc-spotlight-btn--warning"
              :class="{ 'erp-invoice-spotlight__btn--active': conformityFilter === 'warning' }"
              :aria-pressed="conformityFilter === 'warning'"
              @click="conformityFilter = conformityFilter === 'warning' ? 'all' : 'warning'"
            >
              <v-icon size="13" color="#D97706">mdi-alert-circle-outline</v-icon>
              <span>{{ $t('qc_conformity_warning') }}</span>
              <span class="lqc-spotlight-count lqc-spotlight-count--warning">{{ spotlightCounts.warning }}</span>
            </button>
            <button
              type="button"
              class="erp-invoice-spotlight__btn lqc-spotlight-btn--fail"
              :class="{ 'erp-invoice-spotlight__btn--active': conformityFilter === 'fail' }"
              :aria-pressed="conformityFilter === 'fail'"
              @click="conformityFilter = conformityFilter === 'fail' ? 'all' : 'fail'"
            >
              <v-icon size="13" color="#DC2626">mdi-close-octagon-outline</v-icon>
              <span>{{ $t('qc_fail') }}</span>
              <span class="lqc-spotlight-count lqc-spotlight-count--fail">{{ spotlightCounts.fail }}</span>
            </button>
          </div>

          <!-- Advanced Filters Toggle Button -->
          <v-btn
            :variant="showAdvanced ? 'flat' : 'tonal'"
            color="#0E7490"
            rounded="pill"
            size="small"
            class="erp-dt-btn text-none"
            :class="{ 'text-white': showAdvanced }"
            @click="showAdvanced = !showAdvanced"
          >
            <v-icon size="16" class="mr-1">{{ showAdvanced ? 'mdi-chevron-up' : 'mdi-filter-variant' }}</v-icon>
            {{ $t('qc_advanced_filters') }}
            <v-badge
              v-if="activeAdvFilterCount > 0"
              :content="activeAdvFilterCount"
              :color="showAdvanced ? '#164E63' : '#0E7490'"
              inline
              class="ml-1"
            />
          </v-btn>
        </template>

        <!-- Toolbar Right Extra: + New Inspection CTA -->
        <template #toolbar-right-extra>
          <v-btn
            v-if="canCreate"
            color="#0E7490"
            variant="flat"
            rounded="pill"
            size="small"
            prepend-icon="mdi-plus"
            class="erp-dt-btn text-white text-none font-weight-bold px-4"
            @click="openNewInspection"
          >
            {{ $t('qc_new_inspection') }}
          </v-btn>
        </template>

        <!-- Toolbar Below: Selection Bulk Action Bar + Collapsible Advanced Filters Drawer (Works inside Fullscreen too!) -->
        <template #toolbar-below="{ selected, selectedItems, clearSelection }">
          <!-- Selection Bulk Action Bar -->
          <v-expand-transition>
            <div v-if="selected.length > 0" class="lqc-bulk-bar mt-2 pa-2 px-3 rounded-xl">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="d-flex align-center flex-wrap ga-2">
                  <v-chip size="small" color="#0E7490" variant="flat" rounded="pill" class="text-white font-weight-bold">
                    <v-icon start size="14">mdi-checkbox-multiple-marked-outline</v-icon>
                    {{ $t('qc_selected_summary', { count: selected.length }) }}
                  </v-chip>

                  <v-chip size="x-small" color="#0E7490" variant="tonal" rounded="pill" class="font-weight-bold fnm-currency-num">
                    <v-icon start size="12">mdi-weight-kilogram</v-icon>
                    {{ main.formatDisplayNumber(computeStatsForList(selectedItems).totalQty) }} Kg
                  </v-chip>

                  <v-chip size="x-small" color="success" variant="tonal" rounded="pill" class="font-weight-bold fnm-currency-num">
                    <v-icon start size="12">mdi-check-decagram-outline</v-icon>
                    {{ $t('qc_avg_conformity_score') }}: {{ computeStatsForList(selectedItems).avgScore }}%
                  </v-chip>
                </div>

                <div class="d-flex align-center flex-wrap ga-2">
                  <!-- PRIMARY CTA: Print Selected at Once -->
                  <v-btn
                    color="#0E7490"
                    variant="flat"
                    rounded="pill"
                    size="small"
                    prepend-icon="mdi-printer-outline"
                    class="erp-dt-btn text-white text-none font-weight-bold px-4"
                    :loading="batchPrinting"
                    @click="printSelectedRecords(selectedItems)"
                  >
                    {{ $t('qc_print_selected_count', { count: selected.length }) }}
                  </v-btn>

                  <!-- Approve Selected -->
                  <v-btn
                    v-if="canApprove"
                    color="success"
                    variant="tonal"
                    rounded="pill"
                    size="small"
                    prepend-icon="mdi-check-all"
                    class="erp-dt-btn text-none font-weight-medium"
                    :disabled="bulkActionLoading"
                    @click="openBulkApproveDialog('approved', selectedItems)"
                  >
                    {{ $t('qc_bulk_approve') }} ({{ selected.length }})
                  </v-btn>

                  <!-- Reject Selected -->
                  <v-btn
                    v-if="canApprove"
                    color="warning"
                    variant="tonal"
                    rounded="pill"
                    size="small"
                    prepend-icon="mdi-close-circle-outline"
                    class="erp-dt-btn text-none font-weight-medium"
                    :disabled="bulkActionLoading"
                    @click="openBulkApproveDialog('rejected', selectedItems)"
                  >
                    {{ $t('qc_bulk_reject') }} ({{ selected.length }})
                  </v-btn>

                  <!-- Delete Selected -->
                  <v-btn
                    v-if="canDelete"
                    color="error"
                    variant="tonal"
                    rounded="pill"
                    size="small"
                    prepend-icon="mdi-delete-outline"
                    class="erp-dt-btn text-none font-weight-medium"
                    :disabled="bulkActionLoading"
                    @click="openBulkDeleteDialog(selectedItems)"
                  >
                    {{ $t('qc_bulk_delete') }} ({{ selected.length }})
                  </v-btn>

                  <!-- Clear Selection -->
                  <v-btn
                    variant="text"
                    color="grey"
                    rounded="pill"
                    size="small"
                    prepend-icon="mdi-close"
                    class="erp-dt-btn text-none"
                    @click="clearSelection()"
                  >
                    {{ $t('qc_clear_selection') }}
                  </v-btn>
                </div>
              </div>
            </div>
          </v-expand-transition>

          <!-- Collapsible Advanced Filters Panel (AddCharge outlined / compact / rounded="lg" style) -->
          <v-expand-transition>
            <div v-if="showAdvanced" class="lqc-adv-panel erp-dt-adv-drawer pa-4 mt-2 rounded-xl">
              <div class="d-flex align-center justify-space-between mb-3 pb-2 border-b flex-wrap ga-2">
                <div class="d-flex align-center ga-2">
                  <v-avatar size="28" color="#0E7490" variant="tonal" rounded="lg">
                    <v-icon size="16" color="#0E7490">mdi-filter-cog-outline</v-icon>
                  </v-avatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold lqc-accent-text">{{ $t('qc_advanced_filters') }}</span>
                    <span class="text-caption text-medium-emphasis ml-2">
                      {{ $t('active_advanced_filters') }}: <b>{{ activeAdvFilterCount }}</b>
                    </span>
                  </div>
                </div>

                <div class="d-flex align-center ga-1">
                  <v-btn
                    v-if="activeAdvFilterCount > 0"
                    variant="tonal"
                    color="warning"
                    size="small"
                    rounded="lg"
                    prepend-icon="mdi-filter-off"
                    class="text-none"
                    @click="clearAdvFilters"
                  >
                    {{ $t('clear_advanced_filters') }}
                  </v-btn>
                  <v-btn
                    icon="mdi-close"
                    size="small"
                    variant="text"
                    @click="showAdvanced = false"
                  />
                </div>
              </div>

              <!-- Row 1: Source Module | Overall Grade | Decision | Approval Status -->
              <v-row dense class="mb-2">
                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.sourceModules"
                    :items="sourceModuleOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_source_module')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-source-branch"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" :color="item.raw.color || '#0E7490'" variant="tonal" size="small" rounded="lg">
                        <v-icon start size="13">{{ item.raw.icon }}</v-icon>
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.grades"
                    :items="gradeFilterOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_overall_grade')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-star-circle-outline"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" :color="item.raw.color || '#0E7490'" variant="tonal" size="small" rounded="lg">
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.decisions"
                    :items="decisionFilterOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_decision')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-gavel"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" :color="item.raw.color || '#0E7490'" variant="tonal" size="small" rounded="lg">
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.approvalStatuses"
                    :items="approvalFilterOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_approval_status')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-check-decagram-outline"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" :color="item.raw.color || '#0E7490'" variant="tonal" size="small" rounded="lg">
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>

              <!-- Row 2: Storage Type | Inspection Type | Template | Inspector -->
              <v-row dense class="mb-2">
                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.storageTypes"
                    :items="storageTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_storage_type')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-snowflake"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#0E7490" variant="tonal" size="small" rounded="lg">
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.inspectionTypes"
                    :items="inspectionTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_inspection_type')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-clipboard-pulse-outline"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#0E7490" variant="tonal" size="small" rounded="lg">
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.templateIds"
                    :items="templateFilterOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_template_select')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-file-document-edit-outline"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#0E7490" variant="tonal" size="small" rounded="lg">
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-autocomplete
                    v-model="advFilter.inspectors"
                    :items="inspectorFilterOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('qc_inspector')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-account-hard-hat"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#0E7490" variant="tonal" size="small" rounded="lg">
                        {{ item.title }}
                      </v-chip>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>

              <!-- Row 3: Quick Boolean Toggles -->
              <div class="d-flex align-center flex-wrap ga-6 pt-2 border-t">
                <v-switch
                  v-model="advFilter.reinspectionOnly"
                  :label="$t('qc_reinspection_only')"
                  color="#0E7490"
                  density="compact"
                  hide-details
                  inset
                />
                <v-switch
                  v-model="advFilter.criticalBreachOnly"
                  :label="$t('qc_critical_breach_only')"
                  color="#0E7490"
                  density="compact"
                  hide-details
                  inset
                />
              </div>
            </div>
          </v-expand-transition>
        </template>

        <!-- Reference & Lot -->
        <template #[`item.reference_code`]="{ item }">
          <div class="d-flex flex-column text-left">
            <span class="lqc-mono font-weight-bold lqc-accent-text">
              {{ item.reference_code || ('QC #' + item.id) }}
            </span>
            <span v-if="item.lot_id" class="text-caption text-medium-emphasis text-truncate" style="max-width: 135px;">
              {{ item.lot_id }}
            </span>
          </div>
        </template>

        <!-- Inspection Date -->
        <template #[`item.inspection_date`]="{ item }">
          <span class="text-caption font-weight-medium fnm-currency-num">
            {{ formatDate(item.inspection_date) }}
          </span>
        </template>

        <!-- Clickable Source Record Badge -->
        <template #[`item.source`]="{ item }">
          <v-chip
            size="small"
            :color="sourceColor(resolveSourceType(item))"
            variant="tonal"
            rounded="pill"
            class="font-weight-bold"
            :class="{ 'cursor-pointer': canNavigateToSource(item) }"
            @click.stop="navigateToSource(item)"
          >
            <v-icon start size="14">{{ sourceIcon(resolveSourceType(item)) }}</v-icon>
            <span class="text-truncate" style="max-width: 120px;">{{ formatSourceBadge(item) }}</span>
            <v-icon v-if="canNavigateToSource(item)" end size="12">mdi-open-in-new</v-icon>
          </v-chip>
        </template>

        <!-- Species & Storage Type -->
        <template #[`item.species`]="{ item }">
          <div class="d-flex flex-column text-left">
            <span class="font-weight-bold text-truncate" style="max-width: 150px;" :title="item.species || ''">
              {{ item.species || '—' }}
            </span>
            <span v-if="item.storage_type" class="text-caption text-medium-emphasis">
              {{ formatStorageLabel(item.storage_type) }}
            </span>
          </div>
        </template>

        <!-- Quantity (Kg) -->
        <template #[`item.quantity_kg`]="{ item }">
          <span
            v-if="item.quantity_kg !== null && item.quantity_kg !== undefined && item.quantity_kg !== ''"
            class="font-weight-bold fnm-currency-num"
          >
            {{ main.formatDisplayNumber(item.quantity_kg) }} Kg
          </span>
          <span v-else class="text-medium-emphasis">—</span>
        </template>

        <!-- Inspection Type -->
        <template #[`item.inspection_type`]="{ item }">
          <v-chip
            v-if="item.inspection_type"
            size="x-small"
            color="#0E7490"
            variant="outlined"
            class="font-weight-medium"
          >
            {{ formatInspectionTypeLabel(item.inspection_type) }}
          </v-chip>
          <span v-else class="text-medium-emphasis">—</span>
        </template>

        <!-- Temperature -->
        <template #[`item.temperature`]="{ item }">
          <v-chip
            v-if="item.temperature !== null && item.temperature !== undefined && item.temperature !== ''"
            size="x-small"
            color="#0E7490"
            variant="tonal"
            class="font-weight-bold fnm-currency-num"
          >
            <v-icon start size="12">mdi-thermometer</v-icon>
            {{ item.temperature }}°C
          </v-chip>
          <span v-else class="text-medium-emphasis">—</span>
        </template>

        <!-- Conformity Score -->
        <template #[`item.conformity_score`]="{ item }">
          <div class="d-flex flex-column align-center" style="min-width: 82px;">
            <div class="d-flex align-center justify-space-between w-100 text-caption">
              <span class="font-weight-bold fnm-currency-num" :style="{ color: conformityColor(item.conformity_status) }">
                {{ item.conformity_score != null ? Math.round(Number(item.conformity_score)) + '%' : '—' }}
              </span>
              <v-icon v-if="item.critical_failed" size="13" color="error" :title="$t('qc_critical_breach_alert')">
                mdi-shield-alert
              </v-icon>
            </div>
            <v-progress-linear
              :model-value="item.conformity_score != null ? Number(item.conformity_score) : 0"
              :color="conformityColor(item.conformity_status)"
              height="4"
              rounded
              class="w-100"
            />
          </div>
        </template>

        <!-- Conformity Status -->
        <template #[`item.conformity_status`]="{ item }">
          <v-chip
            size="x-small"
            :color="conformityColor(item.conformity_status)"
            variant="tonal"
            class="font-weight-bold"
          >
            <v-icon start size="12">{{ conformityIcon(item.conformity_status) }}</v-icon>
            {{ $t('qc_conformity_' + (item.conformity_status || 'pending')) }}
          </v-chip>
        </template>

        <!-- Overall Grade -->
        <template #[`item.overall_grade`]="{ item }">
          <v-chip
            v-if="item.overall_grade"
            size="small"
            :color="gradeColor(item.overall_grade)"
            variant="flat"
            class="font-weight-bold text-white"
          >
            <v-icon start size="13">{{ gradeIcon(item.overall_grade) }}</v-icon>
            {{ formatGradeLabel(item.overall_grade) }}
          </v-chip>
          <span v-else class="text-medium-emphasis">—</span>
        </template>

        <!-- Decision -->
        <template #[`item.decision`]="{ item }">
          <v-chip
            v-if="item.decision"
            size="small"
            :color="decisionColor(item.decision)"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ formatDecisionLabel(item.decision) }}
          </v-chip>
          <span v-else class="text-medium-emphasis">—</span>
        </template>

        <!-- Approval Status -->
        <template #[`item.approval_status`]="{ item }">
          <div class="d-flex align-center justify-center ga-1 flex-wrap">
            <v-chip
              size="x-small"
              :color="approvalColor(item.approval_status)"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ formatApprovalLabel(item.approval_status) }}
            </v-chip>
            <v-icon
              v-if="item.reinspection_required"
              size="15"
              color="warning"
              :title="$t('qc_reinspection_required')"
            >
              mdi-refresh-circle
            </v-icon>
          </div>
        </template>

        <!-- Inspector -->
        <template #[`item.inspector_name`]="{ item }">
          <div class="d-flex flex-column text-left">
            <span class="font-weight-medium text-truncate" style="max-width: 135px;">
              {{ item.inspector_name || item.creator?.name || '—' }}
            </span>
            <span v-if="item.template" class="text-caption text-medium-emphasis text-truncate" style="max-width: 135px;">
              {{ getLocalized(item.template, 'name') }}
            </span>
          </div>
        </template>

        <!-- Corrective Action (Pending Tab) -->
        <template #[`item.corrective_action`]="{ item }">
          <span
            class="text-caption text-truncate d-inline-block"
            style="max-width: 195px;"
            :title="item.corrective_action || item.notes || ''"
          >
            {{ item.corrective_action || item.notes || '—' }}
          </span>
        </template>

        <!-- Actions Column -->
        <template #[`item.actions`]="{ item }">
          <div class="lqc-actions-cell">
            <v-tooltip :text="canEdit ? $t('edit') : $t('view')" location="top">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="28"
                  variant="tonal"
                  color="#0E7490"
                  class="lqc-action-btn"
                  @click.stop="openEditInspection(item)"
                >
                  <v-icon size="15">{{ canEdit ? 'mdi-pencil-outline' : 'mdi-eye-outline' }}</v-icon>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip :text="$t('qc_print_certificate')" location="top">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="28"
                  variant="tonal"
                  color="#0E7490"
                  class="lqc-action-btn"
                  @click.stop="printInspection(item)"
                >
                  <v-icon size="15">mdi-printer-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>

            <FileContextMenu
              :sections="getQcMenuSections(item)"
              btn-color="#0E7490"
              btn-size="28"
              :icon-size="15"
            />
          </div>
        </template>

        <!-- Expanded Detail Row: Inline Evaluated QC Criteria Table -->
        <template #expanded-row="{ item }">
          <div class="lqc-expand-panel">
            <!-- Expanded Header Strip -->
            <div class="lqc-expand-header d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center flex-wrap ga-2">
                <v-chip size="x-small" color="#0E7490" variant="flat" class="text-white font-weight-bold lqc-mono">
                  {{ item.reference_code || ('QC #' + item.id) }}
                </v-chip>
                <span class="text-subtitle-2 font-weight-bold">{{ item.species || $t('quality_control') }}</span>
                <v-chip v-if="item.lot_id" size="x-small" color="#0E7490" variant="outlined" class="font-weight-medium">
                  {{ $t('qc_lot_id') }}: {{ item.lot_id }}
                </v-chip>
                <v-chip v-if="item.template" size="x-small" color="#0E7490" variant="tonal" class="font-weight-medium">
                  <v-icon start size="12">mdi-file-document-edit-outline</v-icon>
                  {{ getLocalized(item.template, 'name') }}
                </v-chip>
                <v-chip size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold">
                  {{ $t('qc_evaluated_criteria') }}: {{ getExpandedCriteriaRows(item).length }}
                </v-chip>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
                <v-btn
                  v-if="canNavigateToSource(item)"
                  size="x-small"
                  variant="outlined"
                  :color="sourceColor(resolveSourceType(item))"
                  rounded="pill"
                  prepend-icon="mdi-open-in-new"
                  class="text-none font-weight-medium"
                  @click="navigateToSource(item)"
                >
                  {{ $t('qc_open_source_record') }}
                </v-btn>
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#0E7490"
                  rounded="pill"
                  :prepend-icon="canEdit ? 'mdi-pencil-outline' : 'mdi-eye-outline'"
                  class="text-none font-weight-medium"
                  @click="openEditInspection(item)"
                >
                  {{ canEdit ? $t('edit') : $t('view') }}
                </v-btn>
                <v-btn
                  size="x-small"
                  variant="flat"
                  color="#0E7490"
                  rounded="pill"
                  prepend-icon="mdi-printer-outline"
                  class="text-none text-white font-weight-bold"
                  @click="printInspection(item)"
                >
                  {{ $t('qc_print_certificate') }}
                </v-btn>
              </div>
            </div>

            <!-- Inline Criteria Table -->
            <div class="lqc-criteria-wrap">
              <table class="lqc-criteria-table">
                <thead>
                  <tr>
                    <th style="width: 38px;" class="text-center">#</th>
                    <th style="width: 170px;">{{ $t('qc_parameter_category') }}</th>
                    <th>{{ $t('qc_criteria') }}</th>
                    <th style="width: 140px;" class="text-center">{{ $t('qc_value') }}</th>
                    <th style="width: 155px;" class="text-center">{{ $t('qc_thresholds') }}</th>
                    <th style="width: 130px;" class="text-center">{{ $t('status') }}</th>
                    <th>{{ $t('qc_notes') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(row, rIdx) in getExpandedCriteriaRows(item)"
                    :key="row.key || rIdx"
                    :class="{
                      'lqc-crit-row--fail': row.status === 'fail',
                      'lqc-crit-row--warn': row.status === 'warning',
                    }"
                  >
                    <td class="text-center text-medium-emphasis fnm-currency-num">{{ rIdx + 1 }}</td>
                    <td>
                      <v-chip size="x-small" :color="row.categoryColor" variant="tonal" class="font-weight-medium">
                        <v-icon start size="11">{{ row.categoryIcon }}</v-icon>
                        {{ row.categoryLabel }}
                      </v-chip>
                    </td>
                    <td>
                      <div class="d-flex align-center ga-1 flex-wrap">
                        <span class="font-weight-bold">{{ row.label }}</span>
                        <v-chip
                          v-if="row.isCritical"
                          size="x-small"
                          color="error"
                          variant="flat"
                          class="font-weight-bold text-white"
                          style="height: 17px; font-size: 9.5px;"
                        >
                          <v-icon start size="10">mdi-shield-alert</v-icon>
                          CCP
                        </v-chip>
                      </div>
                    </td>
                    <td class="text-center font-weight-bold fnm-currency-num">{{ row.observedDisplay }}</td>
                    <td class="text-center text-medium-emphasis fnm-currency-num">{{ row.targetDisplay }}</td>
                    <td class="text-center">
                      <v-chip
                        size="x-small"
                        :color="conformityColor(row.status)"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ row.statusLabel }}
                      </v-chip>
                    </td>
                    <td class="text-medium-emphasis">{{ row.notes || '—' }}</td>
                  </tr>
                  <tr v-if="getExpandedCriteriaRows(item).length === 0">
                    <td colspan="7" class="text-center py-4 text-medium-emphasis">
                      {{ $t('no_data_available') }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>

            <!-- Corrective Action, Alerts & Notes Strip -->
            <div
              v-if="item.critical_failed || item.reinspection_required || item.corrective_action || item.notes"
              class="d-flex flex-column ga-2 mt-3"
            >
              <div v-if="item.critical_failed || item.reinspection_required" class="d-flex align-center flex-wrap ga-2">
                <v-chip v-if="item.critical_failed" size="small" color="error" variant="flat" class="text-white font-weight-bold">
                  <v-icon start size="14">mdi-shield-alert</v-icon>
                  {{ $t('qc_critical_breach_alert') }}
                </v-chip>
                <v-chip v-if="item.reinspection_required" size="small" color="warning" variant="tonal" class="font-weight-bold">
                  <v-icon start size="14">mdi-refresh-circle</v-icon>
                  {{ $t('qc_reinspection_required') }}
                </v-chip>
              </div>

              <div v-if="item.corrective_action" class="lqc-remark-strip lqc-remark-strip--ca">
                <v-icon size="16" color="warning" class="flex-shrink-0">mdi-wrench-clock</v-icon>
                <div>
                  <div class="text-caption font-weight-bold text-warning">{{ $t('qc_corrective_action') }}</div>
                  <div class="text-caption">{{ item.corrective_action }}</div>
                </div>
              </div>

              <div v-if="item.notes" class="lqc-remark-strip lqc-remark-strip--note">
                <v-icon size="16" color="#0E7490" class="flex-shrink-0">mdi-note-text-outline</v-icon>
                <div>
                  <div class="text-caption font-weight-bold lqc-accent-text">{{ $t('qc_notes') }}</div>
                  <div class="text-caption">{{ item.notes }}</div>
                </div>
              </div>
            </div>
          </div>
        </template>

        <!-- Sticky Summary Footer Row -->
        <template #footer="{ headers, items, pinStyles }">
          <template v-for="fStats in [computeStatsForList(items)]" :key="'lqc-fstats'">
            <tr class="erp-tfoot--quality-control">
              <td
                class="erp-dt-td lqc-tfoot-td erp-dt-col-pin erp-tfoot-pin erp-tfoot-pin--checkbox text-center"
                :style="pinStyles['__checkbox']"
              >
                <span class="erp-tfoot-sigma-badge" :title="$t('table_totals_summary')">Σ</span>
              </td>
              <td
                v-for="h in headers"
                :key="'lqc-foot-' + h.key"
                class="erp-dt-td font-weight-bold"
                :class="[
                  h.align === 'center' ? 'text-center' : h.align === 'end' ? 'text-right' : 'text-left',
                  {
                    'lqc-tfoot-td': h.key !== 'actions',
                    'erp-dt-col-pin erp-tfoot-pin': Boolean(h.fixed || pinStyles[h.key]?.left !== undefined || pinStyles[h.key]?.right !== undefined),
                    'erp-dt-td-actions': h.key === 'actions',
                  },
                ]"
                :style="pinStyles[h.key]"
              >
                <!-- Summary Total + Selected Count -->
                <div
                  v-if="h.key === resolveFooterSummaryColKey(headers)"
                  class="lqc-tfoot-summary-wrap"
                >
                  <div class="erp-tfoot-summary-tag">
                    <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                    <span class="erp-tfoot-summary-tag__count">{{ fStats.total }}</span>
                  </div>
                  <span v-if="selectedIds.length > 0" class="lqc-tfoot-selected-pill">
                    {{ $t('qc_selected_summary', { count: selectedIds.length }) }}
                  </span>
                </div>

                <!-- Total Quantity (Kg) with Selected Subtotal Tooltip -->
                <v-tooltip
                  v-else-if="h.key === 'quantity_kg'"
                  :disabled="selectedIds.length === 0"
                  location="top"
                >
                  <template #activator="{ props: qtyTipProps }">
                    <div v-bind="qtyTipProps" class="d-inline-flex flex-column align-center ga-1 lqc-tfoot-cell-stack">
                      <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                        <span class="erp-tfoot-metric__sig">Σ</span>
                        <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(fStats.totalQty) }}</span>
                        <span class="erp-tfoot-metric__unit">Kg</span>
                      </div>
                      <span v-if="selectedIds.length > 0" class="lqc-tfoot-selected-pill">
                        {{ main.formatDisplayNumber(selectedStats.totalQty) }} Kg
                      </span>
                    </div>
                  </template>
                  <span>
                    {{ $t('qc_selected_summary', { count: selectedIds.length }) }}:
                    {{ main.formatDisplayNumber(selectedStats.totalQty) }} Kg
                  </span>
                </v-tooltip>

                <!-- Average Conformity Score (Compact Ø symbol prevents FR/ES label clipping) -->
                <v-tooltip v-else-if="h.key === 'conformity_score'" location="top">
                  <template #activator="{ props: avgTipProps }">
                    <div
                      v-bind="avgTipProps"
                      class="erp-tfoot-metric erp-tfoot-metric--subtle"
                      :title="$t('qc_avg_conformity_score')"
                    >
                      <span class="erp-tfoot-metric__sig">Ø</span>
                      <span class="erp-tfoot-metric__val">{{ fStats.avgScore }}%</span>
                    </div>
                  </template>
                  <span>{{ $t('qc_avg_conformity_score') }}: {{ fStats.avgScore }}%</span>
                </v-tooltip>

                <!-- Pass / Fail Counts -->
                <div
                  v-else-if="h.key === 'conformity_status'"
                  class="d-inline-flex align-center justify-center ga-1 flex-wrap lqc-tfoot-cell-stack"
                >
                  <span class="lqc-tfoot-pass-pill">
                    {{ $t('qc_pass') }} {{ fStats.passCount }}
                  </span>
                  <span class="lqc-tfoot-fail-pill">
                    {{ $t('qc_fail') }} {{ fStats.failCount }}
                  </span>
                </div>
              </td>
            </tr>
          </template>
        </template>
      </ErpDataTable>
    </v-card-text>

    <!-- TAB: Quality Analytics (Theme-Aware Deep-Dive ApexCharts Dashboard) -->
    <v-card-text v-if="activeTab === 'analytics'" class="pa-4 pt-3">
      <v-row dense>
        <!-- Conformity Pass / Warning / Fail Trend (Stacked Bar) -->
        <v-col cols="12" lg="8">
          <div class="lqc-chart-panel pa-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="#0E7490">mdi-chart-areaspline</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_conformity_trend') }}</span>
              </div>
              <SegmentedPillToggle
                v-model="chartMode"
                :items="chartModeOptions"
                color="#0E7490"
                size="x-small"
              />
            </div>

            <div
              v-if="loadingInspections && inspections.length === 0"
              class="d-flex flex-column justify-space-between"
              style="height: 310px; padding: 16px;"
            >
              <div class="d-flex align-end justify-space-between ga-2" style="height: 248px; width: 100%;">
                <div
                  v-for="b in 12"
                  :key="'lqc-an-trend-skel-' + b"
                  class="skel-bone"
                  :style="{ width: '5.5%', height: (28 + ((b * 23) % 64)) + '%', borderRadius: '4px 4px 0 0' }"
                ></div>
              </div>
              <div class="d-flex justify-space-between mt-2">
                <div
                  v-for="t in 6"
                  :key="'lqc-an-trend-lbl-' + t"
                  class="skel-bone"
                  style="width: 40px; height: 10px; border-radius: 4px;"
                ></div>
              </div>
            </div>
            <apexchart
              v-else-if="analyticsTrendData.categories.length > 0"
              type="bar"
              height="310"
              :options="analyticsTrendChartOptions"
              :series="analyticsTrendData.series"
            />
            <div v-else class="lqc-chart-empty" style="min-height: 310px;">
              <v-icon size="42" color="grey">mdi-chart-bar</v-icon>
              <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
            </div>
          </div>
        </v-col>

        <!-- Grade Distribution Donut -->
        <v-col cols="12" lg="4">
          <div class="lqc-chart-panel pa-4">
            <div class="d-flex align-center ga-2 mb-3">
              <v-icon size="18" color="#0E7490">mdi-chart-donut</v-icon>
              <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_grade_distribution') }}</span>
            </div>

            <div
              v-if="loadingInspections && inspections.length === 0"
              class="d-flex flex-column align-center justify-space-between"
              style="height: 310px; padding: 16px 8px;"
            >
              <div class="d-flex align-center justify-center flex-grow-1">
                <div class="position-relative d-flex align-center justify-center" style="width: 196px; height: 196px;">
                  <div class="skel-bone skel-circle" style="width: 196px; height: 196px;"></div>
                  <div
                    class="position-absolute d-flex flex-column align-center justify-center ga-1"
                    style="width: 118px; height: 118px; border-radius: 50%; background: rgb(var(--v-theme-surface));"
                  >
                    <div class="skel-bone" style="width: 44px; height: 18px;"></div>
                    <div class="skel-bone" style="width: 60px; height: 10px;"></div>
                  </div>
                </div>
              </div>
              <div class="d-flex flex-wrap justify-center ga-3 mt-2">
                <div v-for="lg in 4" :key="'lqc-an-donut-lbl-' + lg" class="d-flex align-center ga-1">
                  <div class="skel-bone skel-circle" style="width: 10px; height: 10px;"></div>
                  <div class="skel-bone" style="width: 46px; height: 10px;"></div>
                </div>
              </div>
            </div>
            <apexchart
              v-else-if="gradeDonutData.series.some(v => v > 0)"
              type="donut"
              height="310"
              :options="gradeDonutOptions"
              :series="gradeDonutData.series"
            />
            <div v-else class="lqc-chart-empty" style="min-height: 310px;">
              <v-icon size="42" color="grey">mdi-chart-donut</v-icon>
              <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
            </div>
          </div>
        </v-col>

        <!-- Top Defect Parameters Pareto Horizontal Bar -->
        <v-col cols="12" lg="7">
          <div class="lqc-chart-panel pa-4">
            <div class="d-flex align-center justify-space-between mb-3">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="error">mdi-chart-bar-stacked</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_defect_pareto') }}</span>
              </div>
            </div>

            <div
              v-if="loadingInspections && inspections.length === 0"
              class="d-flex flex-column justify-space-between"
              style="height: 290px; padding: 14px 16px;"
            >
              <div class="d-flex flex-column justify-space-between flex-grow-1 ga-2">
                <div
                  v-for="(w, idx) in [86, 72, 61, 49, 38, 29, 20]"
                  :key="'lqc-an-pareto-skel-' + idx"
                  class="d-flex align-center ga-3"
                >
                  <div class="skel-bone flex-shrink-0" style="width: 96px; height: 11px;"></div>
                  <div class="flex-grow-1">
                    <div class="skel-bone" :style="{ width: w + '%', height: '18px', borderRadius: '0 6px 6px 0' }"></div>
                  </div>
                </div>
              </div>
              <div class="d-flex justify-space-between mt-3" style="padding-left: 108px;">
                <div v-for="t in 5" :key="'lqc-an-pareto-lbl-' + t" class="skel-bone" style="width: 24px; height: 10px;"></div>
              </div>
            </div>
            <apexchart
              v-else-if="paretoData.categories.length > 0"
              type="bar"
              height="290"
              :options="paretoChartOptions"
              :series="paretoData.series"
            />
            <div v-else class="lqc-chart-empty" style="min-height: 290px;">
              <v-icon size="42" color="success">mdi-check-decagram-outline</v-icon>
              <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
            </div>
          </div>
        </v-col>

        <!-- Source Module Breakdown Bar Chart -->
        <v-col cols="12" lg="5">
          <div class="lqc-chart-panel pa-4">
            <div class="d-flex align-center justify-space-between mb-3">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="#0E7490">mdi-source-branch</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_source_breakdown') }}</span>
              </div>
            </div>

            <div
              v-if="loadingInspections && inspections.length === 0"
              class="d-flex flex-column justify-space-between"
              style="height: 290px; padding: 16px;"
            >
              <div class="d-flex align-end justify-space-around ga-4" style="height: 228px; width: 100%;">
                <div
                  v-for="(hPct, idx) in [76, 58, 86, 42]"
                  :key="'lqc-an-src-skel-' + idx"
                  class="skel-bone"
                  :style="{ width: '14%', height: hPct + '%', borderRadius: '6px 6px 0 0' }"
                ></div>
              </div>
              <div class="d-flex justify-space-around mt-2">
                <div v-for="t in 4" :key="'lqc-an-src-lbl-' + t" class="skel-bone" style="width: 56px; height: 10px;"></div>
              </div>
            </div>
            <apexchart
              v-else-if="sourceBarData.hasData"
              type="bar"
              height="290"
              :options="sourceBarChartOptions"
              :series="sourceBarData.series"
            />
            <div v-else class="lqc-chart-empty" style="min-height: 290px;">
              <v-icon size="42" color="grey">mdi-chart-box-outline</v-icon>
              <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
            </div>
          </div>
        </v-col>
      </v-row>
    </v-card-text>

    <!-- Right-Click Row Context Menu -->
    <v-menu
      v-model="rowContextMenu.show"
      :target="[rowContextMenu.x, rowContextMenu.y]"
      location="bottom start"
      :close-on-content-click="true"
    >
      <v-card v-if="rowContextMenu.item" class="rounded-lg lqc-ctx-menu" elevation="10" min-width="230">
        <div class="px-3 py-2 border-b d-flex align-center justify-space-between ga-2">
          <span class="text-caption font-weight-bold lqc-mono lqc-accent-text">
            {{ rowContextMenu.item.reference_code || ('QC #' + rowContextMenu.item.id) }}
          </span>
          <v-chip
            size="x-small"
            :color="conformityColor(rowContextMenu.item.conformity_status)"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ $t('qc_conformity_' + (rowContextMenu.item.conformity_status || 'pending')) }}
          </v-chip>
        </div>

        <v-list density="compact" nav class="pa-1">
          <v-list-item
            :prepend-icon="canEdit ? 'mdi-pencil-outline' : 'mdi-eye-outline'"
            :title="canEdit ? $t('edit') : $t('view')"
            @click="openEditInspection(rowContextMenu.item)"
          />
          <v-list-item
            prepend-icon="mdi-printer-outline"
            :title="$t('qc_print_certificate')"
            @click="printInspection(rowContextMenu.item)"
          />
          <v-list-item
            v-if="canNavigateToSource(rowContextMenu.item)"
            prepend-icon="mdi-open-in-new"
            :title="$t('qc_open_source_record')"
            @click="navigateToSource(rowContextMenu.item)"
          />
          <template v-if="canApprove">
            <v-divider class="my-1" />
            <v-list-item
              prepend-icon="mdi-check-decagram-outline"
              base-color="success"
              :title="$t('qc_quick_approve')"
              @click="quickApprove(rowContextMenu.item, 'approved')"
            />
            <v-list-item
              prepend-icon="mdi-close-circle-outline"
              base-color="error"
              :title="$t('qc_quick_reject')"
              @click="quickApprove(rowContextMenu.item, 'rejected')"
            />
            <v-list-item
              prepend-icon="mdi-refresh-circle"
              base-color="warning"
              :title="$t('qc_request_reinspection')"
              @click="quickApprove(rowContextMenu.item, 'needs_reinspection')"
            />
          </template>
          <template v-if="canDelete">
            <v-divider class="my-1" />
            <v-list-item
              prepend-icon="mdi-delete-outline"
              base-color="error"
              :title="$t('delete')"
              @click="promptDelete(rowContextMenu.item)"
            />
          </template>
        </v-list>
      </v-card>
    </v-menu>

    <!-- Unified Create / Edit Inspection Dialog -->
    <QualityControlDialog
      v-model="dialogOpen"
      :source-type="dialogSourceType"
      :source-record="dialogSourceRecord"
      :initial-qc-id="dialogInitialQcId"
      :allow-source-picker="dialogAllowSourcePicker"
      @saved="onDialogSaved"
      @deleted="onDialogDeleted"
    />

    <!-- Bulk Approve / Reject Dialog -->
    <v-dialog v-model="bulkApproveDialog" max-width="520">
      <v-card class="rounded-xl">
        <v-card-title class="pa-5 pb-2 d-flex align-center justify-space-between">
          <div class="d-flex align-center ga-2">
            <v-icon :color="bulkApproveStatus === 'approved' ? 'success' : 'warning'">
              {{ bulkApproveStatus === 'approved' ? 'mdi-check-all' : 'mdi-close-circle-outline' }}
            </v-icon>
            <span class="font-weight-bold">
              {{ bulkApproveStatus === 'approved' ? $t('qc_bulk_approve') : $t('qc_bulk_reject') }}
            </span>
          </div>
          <v-chip size="small" color="#0E7490" variant="tonal" class="font-weight-bold">
            {{ $t('qc_selected_summary', { count: bulkTargetItems.length }) }}
          </v-chip>
        </v-card-title>

        <v-card-text class="pa-5 pt-2">
          <!-- Selected Record Reference Preview Chips -->
          <div class="d-flex flex-wrap ga-1 mb-4">
            <v-chip
              v-for="rec in bulkTargetItems.slice(0, 6)"
              :key="'ba-' + rec.id"
              size="x-small"
              color="#0E7490"
              variant="tonal"
              class="lqc-mono font-weight-bold"
            >
              {{ rec.reference_code || ('QC #' + rec.id) }}
            </v-chip>
            <v-chip
              v-if="bulkTargetItems.length > 6"
              size="x-small"
              color="#0E7490"
              variant="outlined"
              class="font-weight-bold"
            >
              +{{ bulkTargetItems.length - 6 }}
            </v-chip>
          </div>

          <v-textarea
            v-model="bulkApproveNotes"
            :label="$t('qc_notes')"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#0E7490"
            rows="2"
            auto-grow
            class="mb-3"
          />

          <v-textarea
            v-model="bulkApproveCorrectiveAction"
            :label="$t('qc_corrective_action')"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#0E7490"
            rows="2"
            auto-grow
            hide-details
          />
        </v-card-text>

        <v-card-actions class="pa-5 pt-0 justify-end ga-2">
          <v-btn
            color="red-lighten-1"
            variant="text"
            rounded="pill"
            :disabled="bulkActionLoading"
            @click="bulkApproveDialog = false"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            :color="bulkApproveStatus === 'approved' ? 'success' : '#0E7490'"
            variant="flat"
            rounded="pill"
            class="text-white font-weight-bold px-5"
            :loading="bulkActionLoading"
            @click="executeBulkApprove"
          >
            {{ bulkApproveStatus === 'approved' ? $t('qc_quick_approve') : $t('qc_quick_reject') }}
            ({{ bulkTargetItems.length }})
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Single & Bulk Delete Confirm Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl pa-2">
        <v-card-title class="d-flex align-center ga-2 text-error font-weight-bold">
          <v-icon color="error">mdi-alert-circle-outline</v-icon>
          <span>{{ $t('confirm_delete') }}</span>
        </v-card-title>
        <v-card-text class="text-body-2">
          <template v-if="deleteBulk">
            {{ $t('qc_bulk_delete_confirm', { count: bulkTargetItems.length }) }}
          </template>
          <template v-else>
            {{ $t('qc_confirm_delete_message') }}
          </template>
        </v-card-text>
        <v-card-actions class="justify-end ga-2 px-4 pb-3">
          <v-btn color="red-lighten-1" variant="text" rounded="pill" :disabled="deleting" @click="deleteDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn color="error" variant="flat" rounded="pill" :loading="deleting" @click="confirmDelete">
            {{ $t('delete') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Multi-Record Batch Certificate Printer -->
    <QcCertificatePrint ref="certPrint" />

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="6500"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="430"
      @update:model-value="onSnackbarModelUpdate"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        color="#0E7490"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <v-divider v-if="summarySnackbar.subtitle" class="my-2" />
      <div v-if="summarySnackbar.subtitle" class="text-caption text-medium-emphasis">
        {{ summarySnackbar.subtitle }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useQualityControl } from '@/stores/QualityControl';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import QualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';
import QcCertificatePrint from '@/components/quality_control/QcCertificatePrint.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch';
import { fmtDate, getDatePresetRange, detectMatchingPreset } from '@/utils/datePresets';
import {
  QC_ACCENT,
  EU_GRADES,
  GRADE_COLORS,
  GRADE_ICONS,
  DECISION_COLORS,
  APPROVAL_COLORS,
  CONFORMITY_COLORS,
  CONFORMITY_ICONS,
  getCategoryMeta,
  getLocalizedParamField,
} from '@/utils/qcEvaluation';

const ANALYTICS_ROW_STORAGE_KEY = 'blueprintfish_qc_show_analytics_row';

const LEGACY_EU_KEYS = [
  'skin_grade',
  'eye_grade',
  'gills_grade',
  'abdomen_grade',
  'backbone_grade',
  'organs_grade',
  'texture_grade',
  'odor_grade',
];

function readSavedAnalyticsRowPref() {
  try {
    const raw = localStorage.getItem(ANALYTICS_ROW_STORAGE_KEY);
    if (raw === null) return true;
    return raw !== 'false';
  } catch (_) {
    return true;
  }
}

export default {
  name: 'ListQualityControl',
  components: {
    ErpDataTable,
    SegmentedPillToggle,
    QualityControlDialog,
    QcCertificatePrint,
  },
  mixins: [
    createSegmentedTabMixin({
      routeNames: 'quality_control',
      prop: 'activeTab',
      defaultTab: 'all',
      toQuery: (v) => (v === 'all' ? null : v),
      fromQuery: (q) => (['pending', 'analytics'].includes(q) ? q : 'all'),
    }),
  ],
  data() {
    return {
      // Analytics row visibility (persisted in localStorage)
      showAnalyticsRow: readSavedAnalyticsRowPref(),

      // Date range & presets (default 'all' so every inspection loads immediately)
      datePreset: 'all',
      dateRange: [null, null],
      _suppressNextDateRangeFetch: false,
      _lastRequestedRangeKey: 'all',

      // Chart aggregation mode
      chartMode: 'daily',

      // Conformity Spotlight & Advanced Filters
      conformityFilter: 'all',
      showAdvanced: false,
      advFilter: {
        sourceModules: [],
        grades: [],
        decisions: [],
        approvalStatuses: [],
        storageTypes: [],
        inspectionTypes: [],
        templateIds: [],
        inspectors: [],
        reinspectionOnly: false,
        criticalBreachOnly: false,
      },

      // Selection & Filtered items snapshot from ErpDataTable
      selectedIds: [],
      tableFilteredSnapshot: null,

      // Batch printing & bulk operations
      batchPrinting: false,
      bulkActionLoading: false,
      bulkApproveDialog: false,
      bulkApproveStatus: 'approved',
      bulkApproveNotes: '',
      bulkApproveCorrectiveAction: '',
      bulkTargetItems: [],

      // Create / Edit Inspection Dialog
      dialogOpen: false,
      dialogSourceType: 'production',
      dialogSourceRecord: null,
      dialogInitialQcId: null,
      dialogAllowSourcePicker: true,

      // Single & Bulk Delete Dialog
      deleteDialog: false,
      deleteBulk: false,
      deleteTarget: null,
      deleting: false,
      quickActionId: null,

      // Right-click row context menu
      rowContextMenu: {
        show: false,
        x: 0,
        y: 0,
        item: null,
      },

      // Keep-alive & WS real-time sync state
      _isActive: true,
      _wsDirty: false,
      _wsRefreshTimer: null,
      lastWsSeq: null,

      // Rule 5 Summary Snackbar
      snackbarTimer: null,
      snackbarProgress: 100,
      summarySnackbar: {
        show: false,
        isError: false,
        title: '',
        subtitle: '',
      },
    };
  },
  computed: {
    main() {
      return useMain();
    },
    auth() {
      return useAuth();
    },
    qcStore() {
      return useQualityControl();
    },
    lang() {
      return this.main.lang?.code || 'fr';
    },
    intlLocale() {
      const map = { fr: 'fr-FR', en: 'en-GB', es: 'es-ES' };
      return map[this.lang] || 'fr-FR';
    },
    canCreate() {
      return this.auth.hasPermission('quality_control.create');
    },
    canEdit() {
      return this.auth.hasPermission('quality_control.edit');
    },
    canDelete() {
      return this.auth.hasPermission('quality_control.delete');
    },
    canApprove() {
      return this.auth.hasPermission('quality_control.edit') || this.auth.hasPermission('quality_control.manage');
    },
    loadingInspections() {
      return Boolean(this.qcStore.loadingInspections);
    },
    inspections() {
      return Array.isArray(this.qcStore.inspections) ? this.qcStore.inspections : [];
    },
    kpis() {
      return this.qcStore.kpis || null;
    },
    tabItems() {
      return [
        {
          value: 'all',
          label: this.$t('qc_tab_all'),
          icon: 'mdi-clipboard-list-outline',
          badge: this.filteredAllInspections.length,
        },
        {
          value: 'pending',
          label: this.$t('qc_tab_pending'),
          icon: 'mdi-clock-alert-outline',
          badge: this.pendingInspections.length,
        },
        {
          value: 'analytics',
          label: this.$t('qc_tab_analytics'),
          icon: 'mdi-chart-box-outline',
        },
      ];
    },
    datePresetOptions() {
      return [
        { value: 'today', label: this.$t('today') },
        { value: 'this_week', label: this.$t('this_week') },
        { value: 'last_week', label: this.$t('last_week') },
        { value: 'this_month', label: this.$t('this_month') },
        { value: 'last_month', label: this.$t('last_month') },
        { value: 'all', label: this.$t('qc_period_all') },
      ];
    },
    activePresetLabel() {
      if (!this.datePreset) return '';
      if (this.datePreset === 'all') return this.$t('qc_period_all');
      return this.$te(this.datePreset) ? this.$t(this.datePreset) : this.datePreset;
    },
    dateRangeVC: {
      get() {
        if (!this.dateRange[0]) return null;
        return { start: this.dateRange[0], end: this.dateRange[1] || this.dateRange[0] };
      },
      set(v) {
        if (v && v.start) {
          this.dateRange = [v.start, v.end || v.start];
        } else {
          this.dateRange = [null, null];
        }
      },
    },
    chartModeOptions() {
      return [
        { value: 'daily', label: this.$t('qc_daily') },
        { value: 'monthly', label: this.$t('qc_monthly') },
        { value: 'yearly', label: this.$t('qc_yearly') },
      ];
    },

    // Filter Options
    sourceModuleOptions() {
      return [
        { value: 'production', title: this.$t('qc_source_production'), icon: 'mdi-factory', color: '#00897B' },
        { value: 'charge', title: this.$t('qc_source_charge'), icon: 'mdi-truck-cargo-container', color: '#42A5F5' },
        { value: 'shipping', title: this.$t('qc_source_shipping'), icon: 'mdi-truck-fast-outline', color: '#4643a0' },
        { value: 'standalone', title: this.$t('qc_source_standalone'), icon: 'mdi-clipboard-check-outline', color: QC_ACCENT },
      ];
    },
    gradeFilterOptions() {
      return (EU_GRADES || ['extra', 'a', 'b', 'non_admis']).map((g) => ({
        value: g,
        title: this.formatGradeLabel(g),
        color: GRADE_COLORS[g] || QC_ACCENT,
      }));
    },
    decisionFilterOptions() {
      return ['accepted_premium', 'accepted', 'accepted_restricted', 'rejected'].map((d) => ({
        value: d,
        title: this.formatDecisionLabel(d),
        color: DECISION_COLORS[d] || QC_ACCENT,
      }));
    },
    approvalFilterOptions() {
      return ['pending', 'approved', 'rejected', 'needs_reinspection'].map((a) => ({
        value: a,
        title: this.formatApprovalLabel(a),
        color: APPROVAL_COLORS[a] || QC_ACCENT,
      }));
    },
    storageTypeOptions() {
      return ['fresh', 'chilled', 'frozen'].map((s) => ({
        value: s,
        title: this.formatStorageLabel(s),
      }));
    },
    inspectionTypeOptions() {
      const defaults = ['reception', 'pre_freezing', 'post_freezing', 'export_release', 'recheck'];
      const set = new Set(defaults);
      this.inspections.forEach((it) => {
        if (it?.inspection_type) set.add(String(it.inspection_type));
      });
      return [...set].map((t) => ({
        value: t,
        title: this.formatInspectionTypeLabel(t),
      }));
    },
    templateFilterOptions() {
      const map = new Map();
      (this.qcStore.templates || []).forEach((tpl) => {
        if (tpl && tpl.id != null) {
          map.set(Number(tpl.id), this.getLocalized(tpl, 'name') || `#${tpl.id}`);
        }
      });
      this.inspections.forEach((it) => {
        if (it?.template?.id != null && !map.has(Number(it.template.id))) {
          map.set(Number(it.template.id), this.getLocalized(it.template, 'name') || `#${it.template.id}`);
        }
      });
      return [...map.entries()].map(([value, title]) => ({ value, title }));
    },
    inspectorFilterOptions() {
      const set = new Set();
      this.inspections.forEach((it) => {
        const name = (it?.inspector_name || it?.creator?.name || '').trim();
        if (name) set.add(name);
      });
      return [...set]
        .sort((a, b) => a.localeCompare(b))
        .map((name) => ({ value: name, title: name }));
    },

    // Active Filter Counts
    activeAdvFilterCount() {
      const af = this.advFilter;
      let count = 0;
      if (af.sourceModules.length) count += af.sourceModules.length;
      if (af.grades.length) count += af.grades.length;
      if (af.decisions.length) count += af.decisions.length;
      if (af.approvalStatuses.length) count += af.approvalStatuses.length;
      if (af.storageTypes.length) count += af.storageTypes.length;
      if (af.inspectionTypes.length) count += af.inspectionTypes.length;
      if (af.templateIds.length) count += af.templateIds.length;
      if (af.inspectors.length) count += af.inspectors.length;
      if (af.reinspectionOnly) count += 1;
      if (af.criticalBreachOnly) count += 1;
      return count;
    },
    activeExternalFilterCount() {
      let c = this.activeAdvFilterCount;
      if (this.conformityFilter !== 'all') c += 1;
      return c;
    },

    // Base lists per tab (before conformity spotlight so spotlight counts stay accurate)
    pendingInspections() {
      return this.inspections.filter((item) => {
        const st = item.approval_status || 'pending';
        return st === 'pending' || st === 'needs_reinspection' || Boolean(item.reinspection_required);
      });
    },
    advFilteredBase() {
      const base = this.activeTab === 'pending' ? this.pendingInspections : this.inspections;
      return this.applyAdvancedFilters(base);
    },
    spotlightCounts() {
      const list = this.advFilteredBase;
      let pass = 0;
      let warning = 0;
      let fail = 0;
      for (let i = 0; i < list.length; i += 1) {
        const st = list[i].conformity_status || 'pending';
        if (st === 'pass') pass += 1;
        else if (st === 'warning') warning += 1;
        else if (st === 'fail') fail += 1;
      }
      return { all: list.length, pass, warning, fail };
    },
    filteredAllInspections() {
      const list = this.applyAdvancedFilters(this.inspections);
      if (this.conformityFilter === 'all') return list;
      return list.filter((it) => (it.conformity_status || 'pending') === this.conformityFilter);
    },
    filteredPendingInspections() {
      const list = this.applyAdvancedFilters(this.pendingInspections);
      if (this.conformityFilter === 'all') return list;
      return list.filter((it) => (it.conformity_status || 'pending') === this.conformityFilter);
    },
    tableItems() {
      return this.activeTab === 'pending' ? this.filteredPendingInspections : this.filteredAllInspections;
    },
    effectiveDisplayItems() {
      if (this.activeTab === 'analytics') return this.filteredAllInspections;
      if (Array.isArray(this.tableFilteredSnapshot)) return this.tableFilteredSnapshot;
      return this.tableItems;
    },

    // Live Aggregated Stats (Hero + Analytics Row + Selection)
    heroStats() {
      return this.computeStatsForList(this.effectiveDisplayItems);
    },
    selectedSet() {
      return new Set((this.selectedIds || []).map((id) => Number(id)));
    },
    selectedRecords() {
      const set = this.selectedSet;
      if (!set.size) return [];
      const orderSource = this.effectiveDisplayItems.length ? this.effectiveDisplayItems : this.inspections;
      const ordered = [];
      const seen = new Set();
      for (let i = 0; i < orderSource.length; i += 1) {
        const item = orderSource[i];
        const id = Number(item?.id);
        if (set.has(id) && !seen.has(id)) {
          seen.add(id);
          ordered.push(item);
        }
      }
      if (ordered.length < set.size) {
        for (let i = 0; i < this.inspections.length; i += 1) {
          const item = this.inspections[i];
          const id = Number(item?.id);
          if (set.has(id) && !seen.has(id)) {
            seen.add(id);
            ordered.push(item);
          }
        }
      }
      return ordered;
    },
    selectedStats() {
      return this.computeStatsForList(this.selectedRecords);
    },

    // Source & Grade Breakdown (Right Card of 3-Column Analytics Row)
    sourceBreakdown() {
      const list = this.effectiveDisplayItems;
      const total = list.length;
      const defs = [
        { key: 'production', label: this.$t('qc_source_production'), icon: 'mdi-factory', color: '#00897B' },
        { key: 'charge', label: this.$t('qc_source_charge'), icon: 'mdi-truck-cargo-container', color: '#42A5F5' },
        { key: 'shipping', label: this.$t('qc_source_shipping'), icon: 'mdi-truck-fast-outline', color: '#4643a0' },
        { key: 'standalone', label: this.$t('qc_source_standalone'), icon: 'mdi-clipboard-check-outline', color: QC_ACCENT },
      ];
      const map = Object.fromEntries(
        defs.map((d) => [d.key, { ...d, count: 0, qty: 0, scoreSum: 0, scoreCount: 0 }])
      );
      for (let i = 0; i < list.length; i += 1) {
        const item = list[i];
        const key = this.resolveSourceType(item);
        const bucket = map[key] || map.standalone;
        bucket.count += 1;
        bucket.qty += Number(item.quantity_kg || 0);
        if (item.conformity_score != null && Number.isFinite(Number(item.conformity_score))) {
          bucket.scoreSum += Number(item.conformity_score);
          bucket.scoreCount += 1;
        }
      }
      return defs.map((d) => {
        const b = map[d.key];
        return {
          ...b,
          share: total > 0 ? Math.round((b.count / total) * 1000) / 10 : 0,
          avgScore: b.scoreCount > 0 ? Math.round((b.scoreSum / b.scoreCount) * 10) / 10 : 0,
        };
      });
    },
    gradeBreakdown() {
      const list = this.effectiveDisplayItems;
      const grades = EU_GRADES || ['extra', 'a', 'b', 'non_admis'];
      const counts = Object.fromEntries(grades.map((g) => [g, 0]));
      for (let i = 0; i < list.length; i += 1) {
        const g = list[i]?.overall_grade;
        if (g && counts[g] !== undefined) counts[g] += 1;
      }
      return grades.map((g) => ({
        key: g,
        label: this.formatGradeLabel(g),
        color: GRADE_COLORS[g] || QC_ACCENT,
        icon: GRADE_ICONS[g] || 'mdi-check-circle-outline',
        count: counts[g],
      }));
    },

    // Table Headers (Every header has explicit width, minWidth & skeletonType)
    allHeaders() {
      return [
        { title: this.$t('qc_reference_code'), key: 'reference_code', width: 155, minWidth: 135, skeletonType: 'text' },
        { title: this.$t('qc_inspection_date'), key: 'inspection_date', align: 'center', width: 125, minWidth: 110, skeletonType: 'text' },
        { title: this.$t('qc_source_module'), key: 'source', width: 175, minWidth: 150, skeletonType: 'chip' },
        { title: this.$t('qc_species'), key: 'species', width: 165, minWidth: 140, skeletonType: 'text' },
        { title: this.$t('qc_quantity_kg'), key: 'quantity_kg', align: 'center', width: 125, minWidth: 110, skeletonType: 'text' },
        { title: this.$t('qc_inspection_type'), key: 'inspection_type', align: 'center', width: 135, minWidth: 115, skeletonType: 'chip' },
        { title: this.$t('qc_temperature'), key: 'temperature', align: 'center', width: 108, minWidth: 95, skeletonType: 'chip' },
        { title: this.$t('qc_conformity_score'), key: 'conformity_score', align: 'center', width: 125, minWidth: 110, skeletonType: 'chip' },
        { title: this.$t('qc_status'), key: 'conformity_status', align: 'center', width: 145, minWidth: 125, skeletonType: 'chip' },
        { title: this.$t('qc_overall_grade'), key: 'overall_grade', align: 'center', width: 125, minWidth: 110, skeletonType: 'chip' },
        { title: this.$t('qc_decision'), key: 'decision', align: 'center', width: 160, minWidth: 140, skeletonType: 'chip' },
        { title: this.$t('qc_approval_status'), key: 'approval_status', align: 'center', width: 155, minWidth: 135, skeletonType: 'chip' },
        { title: this.$t('qc_inspector'), key: 'inspector_name', width: 150, minWidth: 130, skeletonType: 'text' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: 156, minWidth: 156, skeletonType: 'actions', skeletonCount: 3 },
      ];
    },
    pendingHeaders() {
      return [
        { title: this.$t('qc_reference_code'), key: 'reference_code', width: 155, minWidth: 135, skeletonType: 'text' },
        { title: this.$t('qc_inspection_date'), key: 'inspection_date', align: 'center', width: 125, minWidth: 110, skeletonType: 'text' },
        { title: this.$t('qc_source_module'), key: 'source', width: 175, minWidth: 150, skeletonType: 'chip' },
        { title: this.$t('qc_species'), key: 'species', width: 165, minWidth: 140, skeletonType: 'text' },
        { title: this.$t('qc_quantity_kg'), key: 'quantity_kg', align: 'center', width: 125, minWidth: 110, skeletonType: 'text' },
        { title: this.$t('qc_conformity_score'), key: 'conformity_score', align: 'center', width: 125, minWidth: 110, skeletonType: 'chip' },
        { title: this.$t('qc_status'), key: 'conformity_status', align: 'center', width: 145, minWidth: 125, skeletonType: 'chip' },
        { title: this.$t('qc_decision'), key: 'decision', align: 'center', width: 160, minWidth: 140, skeletonType: 'chip' },
        { title: this.$t('qc_approval_status'), key: 'approval_status', align: 'center', width: 165, minWidth: 140, skeletonType: 'chip' },
        { title: this.$t('qc_corrective_action'), key: 'corrective_action', width: 210, minWidth: 170, skeletonType: 'text' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: 156, minWidth: 156, skeletonType: 'actions', skeletonCount: 3 },
      ];
    },
    activeHeaders() {
      return this.activeTab === 'pending' ? this.pendingHeaders : this.allHeaders;
    },

    // Charts Data (3-Column Row & Analytics Tab)
    bucketedTrend() {
      const buckets = {};
      const list = this.effectiveDisplayItems;
      for (let i = 0; i < list.length; i += 1) {
        const item = list[i];
        const rawDate = item.inspection_date || item.created_at;
        if (!rawDate) continue;
        const ymd = String(rawDate).substring(0, 10);
        if (!/^\d{4}-\d{2}-\d{2}/.test(ymd)) continue;
        let key = ymd;
        if (this.chartMode === 'monthly') key = ymd.substring(0, 7);
        else if (this.chartMode === 'yearly') key = ymd.substring(0, 4);
        if (!buckets[key]) {
          buckets[key] = { pass: 0, warning: 0, fail: 0, scoreSum: 0, scoreCount: 0 };
        }
        const st = item.conformity_status || 'pending';
        if (st === 'pass') buckets[key].pass += 1;
        else if (st === 'warning') buckets[key].warning += 1;
        else if (st === 'fail') buckets[key].fail += 1;
        if (item.conformity_score != null && Number.isFinite(Number(item.conformity_score))) {
          buckets[key].scoreSum += Number(item.conformity_score);
          buckets[key].scoreCount += 1;
        }
      }
      const categories = Object.keys(buckets).sort();
      return {
        categories,
        pass: categories.map((k) => buckets[k].pass),
        warning: categories.map((k) => buckets[k].warning),
        fail: categories.map((k) => buckets[k].fail),
        avgScore: categories.map((k) =>
          buckets[k].scoreCount > 0 ? Math.round((buckets[k].scoreSum / buckets[k].scoreCount) * 10) / 10 : 0
        ),
      };
    },
    rowTrendData() {
      const t = this.bucketedTrend;
      return {
        categories: t.categories,
        series: [
          { name: this.$t('qc_conformity_pass'), type: 'column', data: t.pass },
          { name: this.$t('qc_conformity_warning'), type: 'column', data: t.warning },
          { name: this.$t('qc_conformity_fail'), type: 'column', data: t.fail },
          { name: `${this.$t('qc_avg_conformity_score')} (%)`, type: 'line', data: t.avgScore },
        ],
      };
    },
    rowTrendChartOptions() {
      const dark = Boolean(this.main.is_dark);
      const axisLabelColor = dark ? '#94A3B8' : '#475569';
      const passLabel = this.$t('qc_conformity_pass');
      const scoreLabel = `${this.$t('qc_avg_conformity_score')} (%)`;
      return {
        chart: {
          type: 'line',
          stacked: true,
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          toolbar: { show: false },
          animations: { enabled: true, easing: 'easeinout', speed: 450 },
        },
        colors: ['#059669', '#D97706', '#DC2626', QC_ACCENT],
        stroke: { width: [0, 0, 0, 2.5], curve: 'smooth' },
        plotOptions: {
          bar: { borderRadius: 4, columnWidth: '48%' },
        },
        markers: { size: [0, 0, 0, 3.5], strokeWidth: 0 },
        dataLabels: { enabled: false },
        xaxis: {
          categories: this.rowTrendData.categories,
          labels: {
            style: { colors: axisLabelColor, fontSize: '10px', fontWeight: 600 },
            rotate: -35,
          },
        },
        yaxis: [
          {
            seriesName: passLabel,
            min: 0,
            forceNiceScale: true,
            title: {
              text: this.$t('records'),
              style: { color: axisLabelColor, fontSize: '10px', fontWeight: 700 },
            },
            labels: {
              style: { colors: axisLabelColor, fontSize: '10px' },
              formatter: (v) => Math.round(v),
            },
          },
          { seriesName: passLabel, show: false, min: 0 },
          { seriesName: passLabel, show: false, min: 0 },
          {
            seriesName: scoreLabel,
            opposite: true,
            min: 0,
            max: 100,
            title: {
              text: '%',
              style: { color: dark ? '#22D3EE' : QC_ACCENT, fontSize: '10px', fontWeight: 700 },
            },
            labels: {
              style: { colors: dark ? '#22D3EE' : QC_ACCENT, fontSize: '10px' },
              formatter: (v) => `${Math.round(v)}%`,
            },
          },
        ],
        grid: {
          borderColor: dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)',
          strokeDashArray: 4,
        },
        legend: {
          position: 'top',
          horizontalAlign: 'right',
          fontSize: '11px',
          labels: { colors: dark ? '#E2E8F0' : '#334155' },
        },
        tooltip: { shared: true, intersect: false },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
    analyticsTrendData() {
      const t = this.bucketedTrend;
      return {
        categories: t.categories,
        series: [
          { name: this.$t('qc_conformity_pass'), data: t.pass },
          { name: this.$t('qc_conformity_warning'), data: t.warning },
          { name: this.$t('qc_conformity_fail'), data: t.fail },
        ],
      };
    },
    analyticsTrendChartOptions() {
      const dark = Boolean(this.main.is_dark);
      return {
        chart: {
          type: 'bar',
          stacked: true,
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          toolbar: { show: false },
        },
        colors: ['#059669', '#D97706', '#DC2626'],
        plotOptions: { bar: { borderRadius: 4, columnWidth: '50%' } },
        dataLabels: { enabled: false },
        xaxis: {
          categories: this.analyticsTrendData.categories,
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px' } },
        },
        yaxis: {
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px' } },
        },
        grid: {
          borderColor: dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)',
          strokeDashArray: 4,
        },
        legend: {
          position: 'top',
          horizontalAlign: 'right',
          labels: { colors: dark ? '#E2E8F0' : '#334155' },
        },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
    gradeDonutData() {
      const list = this.gradeBreakdown;
      return {
        labels: list.map((g) => g.label),
        colors: list.map((g) => g.color),
        series: list.map((g) => g.count),
      };
    },
    gradeDonutOptions() {
      const dark = Boolean(this.main.is_dark);
      return {
        chart: { type: 'donut', fontFamily: 'Inter, sans-serif', background: 'transparent' },
        labels: this.gradeDonutData.labels,
        colors: this.gradeDonutData.colors,
        legend: {
          position: 'bottom',
          labels: { colors: dark ? '#E2E8F0' : '#334155' },
        },
        plotOptions: { pie: { donut: { size: '64%' } } },
        dataLabels: {
          enabled: true,
          formatter: (val) => `${Math.round(val)}%`,
        },
        stroke: { show: false },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
    paretoData() {
      const counts = {};
      const paramsById = this.qcStore.parametersById || {};
      this.effectiveDisplayItems.forEach((qc) => {
        (qc.items || []).forEach((it) => {
          if (it.status !== 'fail' && it.status !== 'warning') return;
          const param = it.parameter || paramsById[it.quality_parameter_id];
          const label =
            (param ? getLocalizedParamField(param, 'name', this.lang) : '') ||
            it.check_name ||
            it.parameter_code ||
            '—';
          if (!counts[label]) counts[label] = { fail: 0, warning: 0 };
          if (it.status === 'fail') counts[label].fail += 1;
          else counts[label].warning += 1;
        });
      });
      const sorted = Object.entries(counts)
        .sort((a, b) => (b[1].fail + b[1].warning) - (a[1].fail + a[1].warning))
        .slice(0, 10);
      if (sorted.length > 0) {
        return {
          categories: sorted.map(([k]) => k),
          series: [
            { name: this.$t('qc_fail'), data: sorted.map(([, v]) => v.fail) },
            { name: this.$t('qc_conformity_warning'), data: sorted.map(([, v]) => v.warning) },
          ],
        };
      }
      const apiPareto = this.kpis?.defect_pareto;
      if (Array.isArray(apiPareto) && apiPareto.length > 0) {
        const top = apiPareto.slice(0, 10);
        return {
          categories: top.map(
            (r) => r[`name_${this.lang}`] || r.name_fr || r.name_en || r.name || r.label || r.code || '—'
          ),
          series: [
            { name: this.$t('qc_fail'), data: top.map((r) => Number(r.fail_count ?? r.count ?? 0)) },
            { name: this.$t('qc_conformity_warning'), data: top.map((r) => Number(r.warning_count ?? 0)) },
          ],
        };
      }
      return { categories: [], series: [] };
    },
    paretoChartOptions() {
      const dark = Boolean(this.main.is_dark);
      return {
        chart: {
          type: 'bar',
          stacked: true,
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          toolbar: { show: false },
        },
        colors: ['#DC2626', '#D97706'],
        plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '58%' } },
        dataLabels: { enabled: false },
        xaxis: {
          categories: this.paretoData.categories,
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px' } },
        },
        yaxis: {
          labels: { style: { colors: dark ? '#E2E8F0' : '#334155', fontSize: '12px' } },
        },
        grid: {
          borderColor: dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)',
          strokeDashArray: 4,
        },
        legend: {
          position: 'top',
          horizontalAlign: 'right',
          labels: { colors: dark ? '#E2E8F0' : '#334155' },
        },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
    sourceBarData() {
      const src = this.sourceBreakdown;
      return {
        hasData: src.some((s) => s.count > 0),
        categories: src.map((s) => s.label),
        colors: src.map((s) => s.color),
        series: [
          {
            name: this.$t('records'),
            data: src.map((s) => s.count),
          },
        ],
      };
    },
    sourceBarChartOptions() {
      const dark = Boolean(this.main.is_dark);
      return {
        chart: {
          type: 'bar',
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          toolbar: { show: false },
        },
        colors: this.sourceBarData.colors,
        plotOptions: {
          bar: { distributed: true, borderRadius: 6, columnWidth: '48%' },
        },
        dataLabels: {
          enabled: true,
          style: { fontSize: '11px', fontWeight: 700, colors: [dark ? '#F8FAFC' : '#0F172A'] },
        },
        xaxis: {
          categories: this.sourceBarData.categories,
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px', fontWeight: 600 } },
        },
        yaxis: {
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px' } },
        },
        grid: {
          borderColor: dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)',
          strokeDashArray: 4,
        },
        legend: { show: false },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
  },
  watch: {
    activeTab() {
      this.tableFilteredSnapshot = null;
      // Keep only selections visible in the newly active tab
      const validIds = new Set(this.tableItems.map((it) => Number(it.id)));
      this.selectedIds = (this.selectedIds || []).filter((id) => validIds.has(Number(id)));
    },
    inspections(next) {
      const validIds = new Set((next || []).map((it) => Number(it.id)));
      this.selectedIds = (this.selectedIds || []).filter((id) => validIds.has(Number(id)));
    },
  },
  mounted() {
    this._isActive = true;
    this.lastWsSeq = getWsReconnectSeq();
    this.fetchInspections();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (hasMissedWsSince(this.lastWsSeq) || this._wsDirty) {
      this._wsDirty = false;
      this.fetchInspections(true);
    }
    this.lastWsSeq = getWsReconnectSeq();
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onModelChanged);
    if (this.snackbarTimer) {
      clearInterval(this.snackbarTimer);
      this.snackbarTimer = null;
    }
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
    }
  },
  methods: {
    async fetchInspections(silent = false) {
      const params = {};
      if (this.datePreset !== 'all' && this.dateRange[0]) {
        params.date_start = fmtDate(this.dateRange[0]);
        params.date_end = fmtDate(this.dateRange[1] || this.dateRange[0]);
      }
      try {
        await Promise.all([
          this.qcStore.fetchInspections(params),
          this.qcStore.fetchParameters(),
          this.qcStore.fetchTemplates(),
          this.qcStore.fetchSettings(),
        ]);
        this.lastWsSeq = getWsReconnectSeq();
      } catch (e) {
        console.error('[ListQualityControl] fetchInspections failed:', e);
        if (!silent) {
          this.showSummarySnackbar({
            isError: true,
            title: e?.response?.data?.message || this.$t('qc_save_error'),
          });
        }
      }
    },

    // Analytics Row Toggle (Persisted)
    toggleAnalyticsRow() {
      this.showAnalyticsRow = !this.showAnalyticsRow;
      try {
        localStorage.setItem(ANALYTICS_ROW_STORAGE_KEY, String(this.showAnalyticsRow));
      } catch (_) {
        // ignore storage restrictions
      }
    },

    goToPendingTab() {
      if (typeof this.pushSegmentedTab === 'function') {
        this.pushSegmentedTab('pending');
      } else {
        this.activeTab = 'pending';
      }
    },

    // Date Preset & Calendar Range Handlers
    onDatePresetChange(preset) {
      if (!preset) return;
      this.datePreset = preset;
      if (preset === 'all') {
        this._suppressNextDateRangeFetch = true;
        this._lastRequestedRangeKey = 'all';
        this.dateRange = [null, null];
        this.$nextTick(() => {
          this._suppressNextDateRangeFetch = false;
        });
        this.fetchInspections(true);
        return;
      }
      const range = getDatePresetRange(preset);
      if (!range) return;
      const key = `${fmtDate(range.start)}|${fmtDate(range.end)}`;
      if (key === this._lastRequestedRangeKey) return;
      this._suppressNextDateRangeFetch = true;
      this._lastRequestedRangeKey = key;
      this.dateRange = [range.start, range.end];
      this.$nextTick(() => {
        this._suppressNextDateRangeFetch = false;
      });
      this.fetchInspections(true);
    },
    onDateRangeChange(val) {
      if (!val || !val.start) return;
      const start = val.start;
      const end = val.end || val.start;
      const key = `${fmtDate(start)}|${fmtDate(end)}`;
      this.dateRange = [start, end];
      const matched = detectMatchingPreset(start, end);
      this.datePreset = matched && ['today', 'this_week', 'last_week', 'this_month', 'last_month'].includes(matched)
        ? matched
        : '';
      if (this._suppressNextDateRangeFetch) {
        this._suppressNextDateRangeFetch = false;
        if (key === this._lastRequestedRangeKey) return;
      }
      if (key === this._lastRequestedRangeKey) return;
      this._lastRequestedRangeKey = key;
      this.fetchInspections(true);
    },
    resetDateFilterToAll() {
      this.onDatePresetChange('all');
    },

    // Filter Helpers
    applyAdvancedFilters(list) {
      const af = this.advFilter;
      const hasSource = af.sourceModules.length > 0;
      const hasGrade = af.grades.length > 0;
      const hasDecision = af.decisions.length > 0;
      const hasApproval = af.approvalStatuses.length > 0;
      const hasStorage = af.storageTypes.length > 0;
      const hasInspType = af.inspectionTypes.length > 0;
      const hasTemplate = af.templateIds.length > 0;
      const hasInspector = af.inspectors.length > 0;
      const needReinsp = Boolean(af.reinspectionOnly);
      const needCritical = Boolean(af.criticalBreachOnly);

      if (
        !hasSource &&
        !hasGrade &&
        !hasDecision &&
        !hasApproval &&
        !hasStorage &&
        !hasInspType &&
        !hasTemplate &&
        !hasInspector &&
        !needReinsp &&
        !needCritical
      ) {
        return list;
      }

      const tplSet = hasTemplate ? new Set(af.templateIds.map(Number)) : null;
      return list.filter((item) => {
        if (hasSource && !af.sourceModules.includes(this.resolveSourceType(item))) return false;
        if (hasGrade && !af.grades.includes(item.overall_grade || '')) return false;
        if (hasDecision && !af.decisions.includes(item.decision || '')) return false;
        if (hasApproval && !af.approvalStatuses.includes(item.approval_status || 'pending')) return false;
        if (hasStorage && !af.storageTypes.includes(item.storage_type || '')) return false;
        if (hasInspType && !af.inspectionTypes.includes(item.inspection_type || '')) return false;
        if (hasTemplate) {
          const tplId = Number(item.quality_template_id ?? item.template?.id ?? 0);
          if (!tplSet.has(tplId)) return false;
        }
        if (hasInspector) {
          const name = (item.inspector_name || item.creator?.name || '').trim();
          if (!af.inspectors.includes(name)) return false;
        }
        if (needReinsp && !item.reinspection_required) return false;
        if (needCritical && !item.critical_failed) return false;
        return true;
      });
    },
    toggleQuickSourceFilter(key) {
      const idx = this.advFilter.sourceModules.indexOf(key);
      if (idx > -1) this.advFilter.sourceModules.splice(idx, 1);
      else this.advFilter.sourceModules.push(key);
    },
    toggleQuickGradeFilter(key) {
      const idx = this.advFilter.grades.indexOf(key);
      if (idx > -1) this.advFilter.grades.splice(idx, 1);
      else this.advFilter.grades.push(key);
    },
    clearAdvFilters() {
      this.advFilter = {
        sourceModules: [],
        grades: [],
        decisions: [],
        approvalStatuses: [],
        storageTypes: [],
        inspectionTypes: [],
        templateIds: [],
        inspectors: [],
        reinspectionOnly: false,
        criticalBreachOnly: false,
      };
    },
    clearAllFilters() {
      this.conformityFilter = 'all';
      this.clearAdvFilters();
    },
    onTableFilteredItemsChange(items) {
      this.tableFilteredSnapshot = Array.isArray(items) ? items : null;
    },

    // Aggregation & Footer Helpers
    computeStatsForList(list) {
      const arr = Array.isArray(list) ? list : [];
      const total = arr.length;
      let passCount = 0;
      let warningCount = 0;
      let failCount = 0;
      let criticalCount = 0;
      let totalQty = 0;
      let scoreSum = 0;
      let scoreCount = 0;

      for (let i = 0; i < total; i += 1) {
        const it = arr[i];
        const st = it?.conformity_status || 'pending';
        if (st === 'pass') passCount += 1;
        else if (st === 'warning') warningCount += 1;
        else if (st === 'fail') failCount += 1;
        if (it?.critical_failed) criticalCount += 1;
        if (it?.quantity_kg != null && it.quantity_kg !== '' && Number.isFinite(Number(it.quantity_kg))) {
          totalQty += Number(it.quantity_kg);
        }
        if (it?.conformity_score != null && Number.isFinite(Number(it.conformity_score))) {
          scoreSum += Number(it.conformity_score);
          scoreCount += 1;
        }
      }

      return {
        total,
        passCount,
        warningCount,
        failCount,
        criticalCount,
        totalQty: Math.round(totalQty * 100) / 100,
        avgScore: scoreCount > 0 ? Math.round((scoreSum / scoreCount) * 10) / 10 : 0,
        passRate: total > 0 ? Math.round((passCount / total) * 1000) / 10 : 0,
      };
    },
    resolveFooterSummaryColKey(headers) {
      const list = Array.isArray(headers) ? headers : [];
      if (list.some((h) => h.key === 'reference_code')) return 'reference_code';
      const firstData = list.find((h) => !h.fixed && h.key !== 'expand' && h.key !== 'actions');
      return firstData ? firstData.key : 'reference_code';
    },

    // Label, Formatting & Source Helpers
    getLocalized(obj, field) {
      if (!obj) return '';
      return getLocalizedParamField(obj, field, this.lang) || '';
    },
    resolveSourceType(item) {
      if (item?.source_type) return item.source_type;
      if (item?.production_id) return 'production';
      if (item?.charge_id) return 'charge';
      if (item?.shipping_id) return 'shipping';
      return 'standalone';
    },
    resolveSourceId(item) {
      return item?.production_id || item?.charge_id || item?.shipping_id || null;
    },
    sourceColor(st) {
      const map = { production: '#00897B', charge: '#42A5F5', shipping: '#4643a0', standalone: QC_ACCENT };
      return map[st] || QC_ACCENT;
    },
    sourceIcon(st) {
      const map = {
        production: 'mdi-factory',
        charge: 'mdi-truck-cargo-container',
        shipping: 'mdi-truck-fast-outline',
        standalone: 'mdi-clipboard-check-outline',
      };
      return map[st] || 'mdi-clipboard-check-outline';
    },
    formatSourceBadge(item) {
      const st = this.resolveSourceType(item);
      const id = this.resolveSourceId(item);
      const label = this.$t('qc_source_' + st);
      const tracking =
        item?.production?.production_tracking_number ||
        (Array.isArray(item?.charge?.reception_tracking_number)
          ? item.charge.reception_tracking_number[0]
          : item?.charge?.reception_tracking_number) ||
        item?.shipping?.shipping_tracking_number ||
        null;
      if (tracking) return `${label} · ${tracking}`;
      return id ? `${label} #${id}` : label;
    },
    canNavigateToSource(item) {
      const st = this.resolveSourceType(item);
      const id = this.resolveSourceId(item);
      return Boolean(id && ['production', 'charge', 'shipping'].includes(st));
    },
    navigateToSource(item) {
      const st = this.resolveSourceType(item);
      const id = this.resolveSourceId(item);
      if (!id) return;
      if (st === 'production') {
        this.$router.push({ name: 'view_production', params: { id } });
      } else if (st === 'charge') {
        this.$router.push({ name: 'view_charge', params: { id } });
      } else if (st === 'shipping') {
        this.$router.push({ name: 'view_shipping', params: { id } });
      }
    },
    formatDate(val) {
      if (!val) return '—';
      const d = new Date(val);
      if (Number.isNaN(d.getTime())) return String(val).substring(0, 10);
      try {
        return new Intl.DateTimeFormat(this.intlLocale, {
          year: 'numeric',
          month: 'short',
          day: '2-digit',
        }).format(d);
      } catch (_) {
        return String(val).substring(0, 10);
      }
    },
    formatDisplayDate(val) {
      if (!val) return '—';
      if (typeof this.main.formateDate === 'function') {
        return this.main.formateDate(val);
      }
      return this.formatDate(val);
    },
    formatGradeLabel(g) {
      if (!g) return '—';
      const k = 'qc_grade_' + g;
      return this.$te(k) ? this.$t(k) : String(g);
    },
    formatDecisionLabel(d) {
      if (!d) return '—';
      const k = 'qc_decision_' + d;
      return this.$te(k) ? this.$t(k) : String(d);
    },
    formatApprovalLabel(a) {
      const key = 'qc_approval_' + (a || 'pending');
      return this.$te(key) ? this.$t(key) : String(a || 'pending');
    },
    formatStorageLabel(s) {
      if (!s) return '—';
      const key = 'qc_' + s;
      return this.$te(key) ? this.$t(key) : String(s);
    },
    formatInspectionTypeLabel(t) {
      if (!t) return '—';
      const key = 'qc_' + t;
      return this.$te(key) ? this.$t(key) : String(t).replace(/_/g, ' ');
    },
    gradeColor(g) {
      return (g && GRADE_COLORS[g]) || '#64748B';
    },
    gradeIcon(g) {
      return (g && GRADE_ICONS[g]) || 'mdi-check-circle-outline';
    },
    decisionColor(d) {
      return (d && DECISION_COLORS[d]) || '#64748B';
    },
    approvalColor(a) {
      return APPROVAL_COLORS[a || 'pending'] || '#D97706';
    },
    conformityColor(s) {
      return CONFORMITY_COLORS[s || 'pending'] || '#64748B';
    },
    conformityIcon(s) {
      return CONFORMITY_ICONS[s || 'pending'] || 'mdi-clock-outline';
    },

    // ErpDataTable Column / Sort / Export Value Accessors
    getColumnValue(item, key) {
      if (key === 'reference_code') return item.reference_code || `QC #${item.id}`;
      if (key === 'inspection_date') return this.formatDate(item.inspection_date);
      if (key === 'source') return this.formatSourceBadge(item);
      if (key === 'species') return item.species || '';
      if (key === 'quantity_kg') return item.quantity_kg != null && item.quantity_kg !== '' ? `${item.quantity_kg} Kg` : '';
      if (key === 'inspection_type') return item.inspection_type ? this.formatInspectionTypeLabel(item.inspection_type) : '';
      if (key === 'temperature') return item.temperature != null && item.temperature !== '' ? `${item.temperature}°C` : '';
      if (key === 'conformity_score') return item.conformity_score != null ? `${Math.round(Number(item.conformity_score))}%` : '';
      if (key === 'conformity_status') return this.$t('qc_conformity_' + (item.conformity_status || 'pending'));
      if (key === 'overall_grade') return item.overall_grade ? this.formatGradeLabel(item.overall_grade) : '';
      if (key === 'decision') return item.decision ? this.formatDecisionLabel(item.decision) : '';
      if (key === 'approval_status') return this.formatApprovalLabel(item.approval_status);
      if (key === 'inspector_name') return item.inspector_name || item.creator?.name || '';
      if (key === 'corrective_action') return item.corrective_action || item.notes || '';
      return item[key] ?? '';
    },
    getSortValue(item, key) {
      if (key === 'conformity_score') return Number(item.conformity_score ?? -1);
      if (key === 'quantity_kg') return Number(item.quantity_kg ?? -1);
      if (key === 'temperature') return Number(item.temperature ?? -999);
      if (key === 'inspection_date') return item.inspection_date ? String(item.inspection_date) : '';
      return this.getColumnValue(item, key);
    },
    getExportValue(item, key) {
      if (key === 'quantity_kg') return item.quantity_kg != null && item.quantity_kg !== '' ? Number(item.quantity_kg) : '';
      if (key === 'conformity_score') return item.conformity_score != null ? Number(item.conformity_score) : '';
      if (key === 'temperature') return item.temperature != null && item.temperature !== '' ? Number(item.temperature) : '';
      return this.getColumnValue(item, key);
    },

    // Expanded Row Inline Criteria Formatter (with Legacy EU 103/76 Fallback)
    formatThreshold(snapshot, param) {
      const src = snapshot && typeof snapshot === 'object' ? { ...(param || {}), ...snapshot } : (param || {});
      const type = src.input_type || src.parameter_type || '';
      const unit = src.unit ? ` ${src.unit}` : '';
      if (type === 'numeric_range') {
        const hasMin = src.min_value !== null && src.min_value !== undefined && src.min_value !== '';
        const hasMax = src.max_value !== null && src.max_value !== undefined && src.max_value !== '';
        if (hasMin && hasMax) return `${src.min_value} .. ${src.max_value}${unit}`;
        if (hasMin) return `≥ ${src.min_value}${unit}`;
        if (hasMax) return `≤ ${src.max_value}${unit}`;
        return '—';
      }
      if (type === 'eu_grade') {
        return `${this.$t('qc_grade_extra')} / ${this.$t('qc_grade_a')}`;
      }
      if (type === 'boolean') {
        return src.expected_boolean === false ? this.$t('qc_fail') : this.$t('qc_pass');
      }
      if (type === 'score_scale') {
        const sMin = src.scale_min ?? 1;
        const sMax = src.scale_max ?? 5;
        return `${sMin} – ${sMax}`;
      }
      return '—';
    },
    formatObserved(it, param) {
      const type = it.parameter_type || param?.input_type || '';
      const unit = it.unit || param?.unit || '';
      if (type === 'eu_grade' && it.value) {
        return this.formatGradeLabel(String(it.value).toLowerCase());
      }
      if (type === 'boolean') {
        if (it.boolean_value === true || it.value === 'true' || it.value === 'pass' || it.value === '1') {
          return this.$t('qc_pass');
        }
        if (it.boolean_value === false || it.value === 'false' || it.value === 'fail' || it.value === '0') {
          return this.$t('qc_fail');
        }
        return this.$t('qc_n_a');
      }
      if (type === 'numeric_range') {
        const raw =
          it.numeric_value !== null && it.numeric_value !== undefined && it.numeric_value !== ''
            ? it.numeric_value
            : it.value;
        if (raw === null || raw === undefined || raw === '') return '—';
        return unit ? `${raw} ${unit}` : String(raw);
      }
      if (type === 'score_scale') {
        const raw = it.numeric_value ?? it.value;
        if (raw === null || raw === undefined || raw === '') return '—';
        const sMax = param?.scale_max ?? it.threshold_snapshot?.scale_max ?? 5;
        return `${raw} / ${sMax}`;
      }
      if (type === 'select' && it.value && Array.isArray(param?.options)) {
        const opt = param.options.find((o) => String(o.value) === String(it.value));
        if (opt) return getLocalizedParamField(opt, 'label', this.lang) || opt.value;
      }
      if (it.value !== null && it.value !== undefined && it.value !== '') {
        return unit ? `${it.value} ${unit}` : String(it.value);
      }
      return '—';
    },
    getExpandedCriteriaRows(qc) {
      const paramsById = this.qcStore.parametersById || {};
      const items = Array.isArray(qc?.items) ? qc.items : [];
      const statusKeyMap = {
        pass: 'qc_pass',
        warning: 'qc_conformity_warning',
        fail: 'qc_fail',
        n_a: 'qc_n_a',
      };

      if (items.length > 0) {
        return [...items]
          .sort((a, b) => Number(a.display_order || 0) - Number(b.display_order || 0))
          .map((it, idx) => {
            const param = it.parameter || paramsById[it.quality_parameter_id] || null;
            const status = it.status || (it.result === 'pass' ? 'pass' : it.result === 'fail' ? 'fail' : 'n_a');
            const category = param?.category || it.threshold_snapshot?.category || 'custom';
            const catMeta = getCategoryMeta(category);
            return {
              key: it.id || it.parameter_code || idx,
              label:
                (param ? getLocalizedParamField(param, 'name', this.lang) : '') ||
                it.check_name ||
                it.parameter_code ||
                '—',
              categoryLabel: this.$te(catMeta.labelKey) ? this.$t(catMeta.labelKey) : category,
              categoryColor: catMeta.color || QC_ACCENT,
              categoryIcon: catMeta.icon || 'mdi-tune-variant',
              observedDisplay: this.formatObserved(it, param),
              targetDisplay: this.formatThreshold(it.threshold_snapshot, param),
              status,
              statusLabel: this.$t(statusKeyMap[status] || 'qc_n_a'),
              isCritical: Boolean(it.is_critical_breach || param?.is_critical),
              notes: it.notes || '',
            };
          });
      }

      // Legacy EU 103/76 fallback when normalized items[] is empty
      const rows = [];
      if (qc?.temperature != null && qc.temperature !== '') {
        const thermalMeta = getCategoryMeta('thermal');
        rows.push({
          key: 'legacy_temp',
          label: this.$t('qc_temperature'),
          categoryLabel: this.$t(thermalMeta.labelKey),
          categoryColor: thermalMeta.color,
          categoryIcon: thermalMeta.icon,
          observedDisplay: `${qc.temperature} °C`,
          targetDisplay: '—',
          status: 'pass',
          statusLabel: this.$t('qc_pass'),
          isCritical: false,
          notes: '',
        });
      }
      const orgMeta = getCategoryMeta('organoleptic');
      LEGACY_EU_KEYS.forEach((k) => {
        if (qc && qc[k]) {
          const val = String(qc[k]).toLowerCase();
          const st = val === 'non_admis' ? 'fail' : val === 'b' ? 'warning' : 'pass';
          rows.push({
            key: k,
            label: this.$te('qc_' + k) ? this.$t('qc_' + k) : k,
            categoryLabel: this.$t(orgMeta.labelKey),
            categoryColor: orgMeta.color,
            categoryIcon: orgMeta.icon,
            observedDisplay: this.formatGradeLabel(val),
            targetDisplay: `${this.$t('qc_grade_extra')} / ${this.$t('qc_grade_a')}`,
            status: st,
            statusLabel: this.$t(statusKeyMap[st]),
            isCritical: val === 'non_admis',
            notes: '',
          });
        }
      });
      return rows;
    },

    // Context Menus (FileContextMenu & Right-Click)
    getQcMenuSections(item) {
      if (!item) return [];
      const sections = [];

      const commonItems = [
        {
          title: this.canEdit ? this.$t('edit') : this.$t('view'),
          icon: this.canEdit ? 'mdi-pencil-outline' : 'mdi-eye-outline',
          color: QC_ACCENT,
          action: () => this.openEditInspection(item),
        },
        {
          title: this.$t('qc_print_certificate'),
          icon: 'mdi-printer-outline',
          color: QC_ACCENT,
          action: () => this.printInspection(item),
        },
        {
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(item.reference_code || `QC #${item.id}`),
        },
      ];
      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems,
      });

      const workflowItems = [];
      if (this.canApprove) {
        workflowItems.push(
          {
            title: this.$t('qc_quick_approve'),
            icon: 'mdi-check-decagram-outline',
            color: 'success',
            action: () => this.quickApprove(item, 'approved'),
          },
          {
            title: this.$t('qc_quick_reject'),
            icon: 'mdi-close-circle-outline',
            color: 'error',
            action: () => this.quickApprove(item, 'rejected'),
          },
          {
            title: this.$t('qc_request_reinspection'),
            icon: 'mdi-refresh-circle',
            color: 'warning',
            action: () => this.quickApprove(item, 'needs_reinspection'),
          }
        );
      }
      if (this.canNavigateToSource(item)) {
        workflowItems.push({
          title: this.$t('qc_open_source_record'),
          icon: this.sourceIcon(this.resolveSourceType(item)),
          color: this.sourceColor(this.resolveSourceType(item)),
          external: true,
          action: () => this.navigateToSource(item),
        });
      }
      if (workflowItems.length > 0) {
        sections.push({
          key: 'workflows',
          subheader: this.$t('workflows_quality'),
          items: workflowItems,
        });
      }

      if (this.canDelete) {
        sections.push({
          key: 'danger',
          subheader: this.$t('danger_zone'),
          items: [
            {
              title: this.$t('delete'),
              icon: 'mdi-delete-outline',
              color: 'error',
              destructive: true,
              shortcut: 'DELETE',
              action: () => this.promptDelete(item),
            },
          ],
        });
      }

      return sections;
    },
    onRowContextMenu({ item, event }) {
      if (!item || !event) return;
      event.preventDefault();
      this.rowContextMenu.show = false;
      this.$nextTick(() => {
        this.rowContextMenu = {
          show: true,
          x: event.clientX,
          y: event.clientY,
          item,
        };
      });
    },
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard
          .writeText(String(text))
          .then(() => {
            this.showSummarySnackbar({
              title: this.$t('copy_success'),
              subtitle: String(text),
            });
          })
          .catch(() => {});
      }
    },

    // Create / Edit Dialog
    openNewInspection() {
      this.dialogSourceType = 'production';
      this.dialogSourceRecord = null;
      this.dialogInitialQcId = null;
      this.dialogAllowSourcePicker = true;
      this.dialogOpen = true;
    },
    openEditInspection(item) {
      this.dialogSourceType = this.resolveSourceType(item);
      this.dialogSourceRecord = item.production || item.charge || item.shipping || null;
      this.dialogInitialQcId = item.id;
      this.dialogAllowSourcePicker = false;
      this.dialogOpen = true;
    },
    onDialogSaved() {
      this.fetchInspections(true);
    },
    onDialogDeleted() {
      this.fetchInspections(true);
    },

    // Single & Batch Certificate Printing
    async printInspection(item) {
      if (!item) return;
      let full = item;
      if (!Array.isArray(item.items)) {
        try {
          const res = await axios.get(`/api/quality-controls/${item.id}`);
          full = res.data?.quality_control || res.data?.data || item;
        } catch (_) {
          full = item;
        }
      }
      await this.$refs.certPrint?.print(full);
    },
    getOrderedSelectedRecords(selectedItemsArg = null) {
      const provided = Array.isArray(selectedItemsArg) && selectedItemsArg.length ? selectedItemsArg : null;
      const candidateSet = new Set(
        (provided ? provided.map((r) => Number(r?.id)) : this.selectedIds.map((id) => Number(id))).filter(Boolean)
      );
      if (!candidateSet.size) return [];

      // Preserve current visible table order first
      const source = this.effectiveDisplayItems.length ? this.effectiveDisplayItems : this.inspections;
      const ordered = [];
      const seen = new Set();
      for (let i = 0; i < source.length; i += 1) {
        const rec = source[i];
        const id = Number(rec?.id);
        if (candidateSet.has(id) && !seen.has(id)) {
          seen.add(id);
          ordered.push(rec);
        }
      }
      const fallbackPool = provided || this.inspections;
      for (let i = 0; i < fallbackPool.length; i += 1) {
        const rec = fallbackPool[i];
        const id = Number(rec?.id);
        if (candidateSet.has(id) && !seen.has(id)) {
          seen.add(id);
          ordered.push(rec);
        }
      }
      return ordered;
    },
    async printSelectedRecords(selectedItemsArg = null) {
      const ordered = this.getOrderedSelectedRecords(selectedItemsArg);
      if (!ordered.length || this.batchPrinting) return;
      const ids = ordered.map((r) => Number(r.id)).filter(Boolean);

      this.batchPrinting = true;
      this.showSummarySnackbar({
        title: this.$t('qc_preparing_batch_print', { count: ordered.length }),
        subtitle:
          ordered
            .slice(0, 4)
            .map((r) => r.reference_code || `QC #${r.id}`)
            .join(', ') + (ordered.length > 4 ? ` (+${ordered.length - 4})` : ''),
      });

      try {
        let printable = ordered;
        const needsHydration = ordered.some((r) => !Array.isArray(r.items));
        if (needsHydration && ids.length) {
          let fetched = [];
          if (typeof this.qcStore.fetchByIds === 'function') {
            fetched = await this.qcStore.fetchByIds(ids);
          } else {
            const res = await axios.get('/api/quality-controls', { params: { ids } });
            fetched = res.data?.quality_controls ?? res.data?.data ?? [];
          }
          if (Array.isArray(fetched) && fetched.length > 0) {
            const byId = new Map(fetched.map((r) => [Number(r.id), r]));
            printable = ids.map((id) => byId.get(id)).filter(Boolean);
          }
        }
        await this.$refs.certPrint?.print(printable);
      } catch (e) {
        console.error('[ListQualityControl] printSelectedRecords failed:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_save_error'),
        });
      } finally {
        this.batchPrinting = false;
      }
    },

    // Single Quick Approve / Reject / Re-inspect
    async quickApprove(item, status) {
      if (!this.canApprove || !item?.id) return;
      this.quickActionId = `${item.id}:${status}`;
      try {
        const res = await this.qcStore.approveInspection(item.id, { approval_status: status });
        const updatedQc = res?.quality_control || res?.data || res;
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'updated',
          record_id: Number(item.id),
          record_data: updatedQc || { ...item, approval_status: status },
          _local: true,
        });
        this.showSummarySnackbar({
          title: this.$t('qc_approval_updated'),
          subtitle: `${item.reference_code || ('QC #' + item.id)} — ${this.formatApprovalLabel(status)}`,
        });
        await this.fetchInspections(true);
      } catch (e) {
        console.error('[ListQualityControl] quickApprove failed:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_approval_error'),
        });
      } finally {
        this.quickActionId = null;
      }
    },

    // Bulk Approve / Reject
    openBulkApproveDialog(status, selectedItemsArg = null) {
      if (!this.canApprove) return;
      const targets = this.getOrderedSelectedRecords(selectedItemsArg);
      if (!targets.length) return;
      this.bulkTargetItems = targets;
      this.bulkApproveStatus = status;
      this.bulkApproveNotes = '';
      this.bulkApproveCorrectiveAction = '';
      this.bulkApproveDialog = true;
    },
    async executeBulkApprove() {
      if (!this.canApprove || !this.bulkTargetItems.length) return;
      const ids = this.bulkTargetItems.map((r) => Number(r.id)).filter(Boolean);
      const payload = {
        approval_status: this.bulkApproveStatus,
      };
      if (this.bulkApproveNotes && this.bulkApproveNotes.trim()) {
        payload.notes = this.bulkApproveNotes.trim();
      }
      if (this.bulkApproveCorrectiveAction && this.bulkApproveCorrectiveAction.trim()) {
        payload.corrective_action = this.bulkApproveCorrectiveAction.trim();
      }

      this.bulkActionLoading = true;
      try {
        let res;
        if (typeof this.qcStore.bulkApproveInspections === 'function') {
          res = await this.qcStore.bulkApproveInspections(ids, payload);
        } else {
          const r = await axios.post('/api/quality-controls/bulk-approve', { ids, ...payload });
          res = r.data;
        }
        const count = Number(res?.updated_count ?? ids.length);
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'updated',
          record_id: null,
          record_data: {
            updated_count: count,
            updated_ids: res?.updated_ids || ids,
            approval_status: this.bulkApproveStatus,
          },
          _local: true,
        });
        this.bulkApproveDialog = false;
        this.bulkTargetItems = [];
        this.selectedIds = [];
        this.showSummarySnackbar({
          title: this.$t('qc_bulk_approved_success', { count }),
          subtitle: this.formatApprovalLabel(this.bulkApproveStatus),
        });
        await this.fetchInspections(true);
      } catch (e) {
        console.error('[ListQualityControl] executeBulkApprove failed:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_approval_error'),
        });
      } finally {
        this.bulkActionLoading = false;
      }
    },

    // Single & Bulk Delete
    promptDelete(item) {
      if (!this.canDelete || !item?.id) return;
      this.deleteBulk = false;
      this.deleteTarget = item;
      this.bulkTargetItems = [];
      this.deleteDialog = true;
    },
    openBulkDeleteDialog(selectedItemsArg = null) {
      if (!this.canDelete) return;
      const targets = this.getOrderedSelectedRecords(selectedItemsArg);
      if (!targets.length) return;
      this.deleteBulk = true;
      this.deleteTarget = null;
      this.bulkTargetItems = targets;
      this.deleteDialog = true;
    },
    async confirmDelete() {
      if (this.deleteBulk) {
        await this.executeBulkDelete();
        return;
      }
      if (!this.deleteTarget?.id) return;
      this.deleting = true;
      const target = this.deleteTarget;
      try {
        await this.qcStore.deleteInspection(target.id);
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'deleted',
          record_id: Number(target.id),
          record_data: { id: target.id, source_type: this.resolveSourceType(target) },
          _local: true,
        });
        this.selectedIds = this.selectedIds.filter((id) => Number(id) !== Number(target.id));
        this.deleteDialog = false;
        this.deleteTarget = null;
        this.showSummarySnackbar({
          title: this.$t('qc_deleted'),
          subtitle: target.reference_code || `QC #${target.id}`,
        });
        await this.fetchInspections(true);
      } catch (e) {
        console.error('[ListQualityControl] confirmDelete failed:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_delete_error'),
        });
      } finally {
        this.deleting = false;
      }
    },
    async executeBulkDelete() {
      if (!this.canDelete || !this.bulkTargetItems.length) return;
      const ids = this.bulkTargetItems.map((r) => Number(r.id)).filter(Boolean);
      this.deleting = true;
      this.bulkActionLoading = true;
      try {
        let res;
        if (typeof this.qcStore.bulkDeleteInspections === 'function') {
          res = await this.qcStore.bulkDeleteInspections(ids);
        } else {
          const r = await axios.post('/api/quality-controls/bulk-delete', { ids });
          res = r.data;
        }
        const count = Number(res?.deleted_count ?? ids.length);
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'deleted',
          record_id: null,
          record_data: {
            deleted_count: count,
            deleted_ids: res?.deleted_ids || ids,
          },
          _local: true,
        });
        this.deleteDialog = false;
        this.deleteBulk = false;
        this.bulkTargetItems = [];
        this.selectedIds = [];
        this.showSummarySnackbar({
          title: this.$t('qc_bulk_deleted_success', { count }),
        });
        await this.fetchInspections(true);
      } catch (e) {
        console.error('[ListQualityControl] executeBulkDelete failed:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_delete_error'),
        });
      } finally {
        this.deleting = false;
        this.bulkActionLoading = false;
      }
    },

    // Real-Time WebSocket Cache Sync
    _scheduleSilentRefresh() {
      if (!this._isActive) {
        this._wsDirty = true;
        return;
      }
      if (this._wsRefreshTimer) clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = setTimeout(() => {
        this._wsRefreshTimer = null;
        this.fetchInspections(true);
      }, 250);
    },
    _onModelChanged(d) {
      const { model, action, recordId, recordData, isLocal } = extractWsPayload(d);
      if (model === 'QualityControl') {
        const isBulkWs = Boolean(
          recordData?.is_bulk_summary ||
          Number(recordData?.updated_count || 0) > 0 ||
          Number(recordData?.deleted_count || 0) > 0 ||
          (Array.isArray(recordData?.deleted_ids) && recordData.deleted_ids.length > 0) ||
          (Array.isArray(recordData?.updated_ids) && recordData.updated_ids.length > 0)
        );
        // Prune deleted IDs from selection immediately
        if (action === 'deleted') {
          const dropSet = new Set(
            [
              ...(Array.isArray(recordData?.deleted_ids) ? recordData.deleted_ids : []),
              recordId,
            ]
              .map(Number)
              .filter(Boolean)
          );
          if (dropSet.size) {
            this.selectedIds = this.selectedIds.filter((id) => !dropSet.has(Number(id)));
          }
        }
        if (!isLocal) {
          if (typeof this.qcStore.patchInspectionFromWs === 'function') {
            this.qcStore.patchInspectionFromWs(action, recordId, recordData);
          }
          // patchInspectionFromWs already schedules coalesced refresh for bulk payloads
          if (!isBulkWs) {
            this._scheduleSilentRefresh();
          } else if (!this._isActive) {
            this._wsDirty = true;
          }
          if (this._isActive) {
            const bulkCount = Number(recordData?.updated_count || recordData?.deleted_count || 0);
            const subtitle =
              bulkCount > 0
                ? `${bulkCount} ${this.$t('records')}`
                : recordData?.reference_code || (recordId ? `QC #${recordId}` : '');
            this.showSummarySnackbar({
              title: `${this.$t('realtime_sync')}: ${this.$t('quality_control')}`,
              subtitle,
            });
          }
        }
      } else if (model === 'QualityParameter' || model === 'QualityTemplate' || model === 'QualitySetting') {
        this.qcStore.fetchParameters(true);
        this.qcStore.fetchTemplates(true);
        this.qcStore.fetchSettings(true);
      }
    },

    // Rule 5 Summary Snackbar
    onSnackbarModelUpdate(val) {
      if (!val && this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },
    showSummarySnackbar({ isError = false, title = '', subtitle = '' }) {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar = { show: true, isError, title, subtitle };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.54);
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
        }
      }, 100);
    },
  },
};
</script>

<style scoped>
.lqc-card {
  font-family: 'Inter', sans-serif;
  border-radius: 20px !important;
  overflow: hidden;
  background: rgb(var(--v-theme-surface));
}

/* Petrol-Cyan Hero Header */
.lqc-hero {
  position: relative;
  overflow: hidden;
  background: linear-gradient(135deg, #164E63 0%, #0E7490 45%, #06B6D4 100%);
  color: #ffffff;
  min-height: 98px;
}
.lqc-hero-glow {
  position: absolute;
  top: -70px;
  right: -40px;
  width: 280px;
  height: 280px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.2) 0%, rgba(255, 255, 255, 0) 70%);
  pointer-events: none;
}
.lqc-hero-inner {
  position: relative;
  z-index: 1;
  padding: 20px 24px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
}
.lqc-hero-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.2);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.lqc-hero-title {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: -0.25px;
}
.lqc-hero-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.lqc-hero-cta {
  color: #164E63 !important;
}

/* Inline Frosted Hero KPI Badges */
.lqc-hero-kpi {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  padding: 6px 14px;
  background: rgba(255, 255, 255, 0.14);
  backdrop-filter: blur(8px);
  border-radius: 12px;
  border: 1px solid rgba(255, 255, 255, 0.22);
  min-width: 92px;
  transition: transform 0.16s ease, background-color 0.16s ease;
}
.lqc-hero-kpi--clickable {
  cursor: pointer;
}
.lqc-hero-kpi--clickable:hover {
  background: rgba(255, 255, 255, 0.24);
  transform: translateY(-1px);
}
.lqc-hero-kpi--alert {
  background: rgba(220, 38, 38, 0.34);
  border-color: rgba(252, 165, 165, 0.45);
}
.lqc-kpi-val {
  font-size: 14px;
  font-weight: 800;
  line-height: 1.2;
  color: #ffffff;
  font-variant-numeric: tabular-nums;
}
.lqc-kpi-sub {
  font-size: 11px;
  font-weight: 600;
  opacity: 0.85;
}
.lqc-kpi-ccp {
  font-size: 10.5px;
  font-weight: 800;
  color: #FEE2E2;
}
.lqc-kpi-lbl {
  font-size: 10px;
  text-transform: uppercase;
  letter-spacing: 0.45px;
  opacity: 0.86;
  color: #ECFEFF;
}

/* 3-Column Analytics Cards */
.lqc-panel-card {
  border: 1.5px solid rgba(14, 116, 144, 0.16);
  border-radius: 14px;
  padding: 12px;
  background: rgb(var(--v-theme-surface));
}
.lqc-panel-header {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  color: rgba(var(--v-theme-on-surface), 0.72);
  margin-bottom: 8px;
  display: flex;
  align-items: center;
}
.lqc-stats-panel {
  max-height: 390px;
}
.lqc-stat-item {
  padding: 8px 10px;
  border-radius: 10px;
  background: rgba(14, 116, 144, 0.04);
  border: 1px solid rgba(14, 116, 144, 0.1);
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}
.lqc-stat-item:hover {
  border-color: rgba(14, 116, 144, 0.34);
  background: rgba(14, 116, 144, 0.08);
}
.lqc-stat-item--active {
  border-color: #0E7490;
  background: rgba(14, 116, 144, 0.12);
}
.lqc-date-presets-wrapper {
  width: 100%;
  overflow-x: auto;
  scrollbar-width: none;
}
.lqc-date-presets-wrapper::-webkit-scrollbar {
  display: none;
}

/* Accent text (Light & Dark adaptive) */
.lqc-accent-text {
  color: #0E7490;
}
:deep(.v-theme--dark) .lqc-accent-text,
.v-theme--dark .lqc-accent-text {
  color: #22D3EE;
}

/* Conformity Spotlight Pills */
.lqc-spotlight-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 16px;
  padding: 0 5px;
  border-radius: 9999px;
  font-size: 10px;
  font-weight: 700;
  background-color: rgba(15, 23, 42, 0.08);
  color: inherit;
  font-variant-numeric: tabular-nums;
}
.lqc-spotlight-count--pass {
  background-color: rgba(5, 150, 105, 0.14);
  color: #047857;
}
.lqc-spotlight-count--warning {
  background-color: rgba(217, 119, 6, 0.15);
  color: #B45309;
}
.lqc-spotlight-count--fail {
  background-color: rgba(220, 38, 38, 0.14);
  color: #B91C1C;
}
.lqc-spotlight-btn--pass.erp-invoice-spotlight__btn--active {
  color: #047857 !important;
  border-color: rgba(5, 150, 105, 0.36) !important;
}
.lqc-spotlight-btn--warning.erp-invoice-spotlight__btn--active {
  color: #B45309 !important;
  border-color: rgba(217, 119, 6, 0.36) !important;
}
.lqc-spotlight-btn--fail.erp-invoice-spotlight__btn--active {
  color: #B91C1C !important;
  border-color: rgba(220, 38, 38, 0.36) !important;
}

/* Selection Bulk Action Bar */
.lqc-bulk-bar {
  background: rgba(14, 116, 144, 0.08);
  border: 1.5px solid rgba(14, 116, 144, 0.3);
}

/* Collapsible Advanced Filters Drawer */
.lqc-adv-panel {
  border: 1.5px solid rgba(14, 116, 144, 0.2);
  background: rgba(14, 116, 144, 0.035);
}

/* Actions Cell */
.lqc-actions-cell {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  white-space: nowrap;
}
.lqc-action-btn {
  flex-shrink: 0;
}

/* Expanded QC Criteria Panel */
.lqc-expand-panel {
  padding: 14px 20px;
  background: rgba(14, 116, 144, 0.03);
  border-top: 1px solid rgba(14, 116, 144, 0.14);
}
.lqc-criteria-wrap {
  border: 1px solid rgba(var(--v-border-color), 0.14);
  border-radius: 10px;
  overflow-x: auto;
  background: rgb(var(--v-theme-surface));
}
.lqc-criteria-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.lqc-criteria-table th {
  padding: 7px 10px;
  font-size: 10.5px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.35px;
  color: rgba(var(--v-theme-on-surface), 0.65);
  background: rgba(14, 116, 144, 0.07);
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  text-align: left;
  white-space: nowrap;
}
.lqc-criteria-table td {
  padding: 7px 10px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
  vertical-align: middle;
}
.lqc-criteria-table tbody tr:last-child td {
  border-bottom: none;
}
.lqc-crit-row--fail {
  background: rgba(220, 38, 38, 0.06);
}
.lqc-crit-row--warn {
  background: rgba(217, 119, 6, 0.06);
}

/* Expanded Remark Strips */
.lqc-remark-strip {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 8px 12px;
  border-radius: 10px;
  border: 1px solid transparent;
}
.lqc-remark-strip--ca {
  background: rgba(217, 119, 6, 0.08);
  border-color: rgba(217, 119, 6, 0.28);
}
.lqc-remark-strip--note {
  background: rgba(14, 116, 144, 0.07);
  border-color: rgba(14, 116, 144, 0.22);
}

/* Sticky Footer Custom Cells & Pills (Scoped overflow guard matching ErpDataTable) */
.lqc-tfoot-td {
  padding: 8px 6px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  box-sizing: border-box;
}
.lqc-tfoot-cell-stack {
  max-width: 100%;
  overflow: hidden;
}
.lqc-tfoot-summary-wrap {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  max-width: 100%;
  overflow: hidden;
}
.lqc-tfoot-summary-wrap .erp-tfoot-summary-tag {
  max-width: 100%;
  overflow: hidden;
}
.lqc-tfoot-selected-pill {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 1px 7px;
  border-radius: 9999px;
  font-size: 10px;
  font-weight: 700;
  background: rgba(14, 116, 144, 0.16);
  color: #0E7490;
  font-variant-numeric: tabular-nums;
}
.lqc-tfoot-pass-pill {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 2px 7px;
  border-radius: 9999px;
  font-size: 10.5px;
  font-weight: 700;
  background: rgba(5, 150, 105, 0.14);
  color: #047857;
  font-variant-numeric: tabular-nums;
}
.lqc-tfoot-fail-pill {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 2px 7px;
  border-radius: 9999px;
  font-size: 10.5px;
  font-weight: 700;
  background: rgba(220, 38, 38, 0.14);
  color: #B91C1C;
  font-variant-numeric: tabular-nums;
}

/* Analytics Tab Panels */
.lqc-chart-panel {
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), 0.14);
  height: 100%;
}
.lqc-chart-empty {
  min-height: 260px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  opacity: 0.7;
}
.lqc-mono {
  font-family: 'Consolas', 'Courier New', monospace;
}

/* Dark Theme Adaptations */
:deep(.v-theme--dark) .lqc-panel-card,
.v-theme--dark .lqc-panel-card {
  border-color: rgba(34, 211, 238, 0.18);
}
:deep(.v-theme--dark) .lqc-bulk-bar,
.v-theme--dark .lqc-bulk-bar {
  background: rgba(14, 116, 144, 0.2);
  border-color: rgba(34, 211, 238, 0.36);
}
:deep(.v-theme--dark) .lqc-adv-panel,
.v-theme--dark .lqc-adv-panel {
  background: rgba(14, 116, 144, 0.1);
  border-color: rgba(34, 211, 238, 0.24);
}
:deep(.v-theme--dark) .lqc-spotlight-count,
.v-theme--dark .lqc-spotlight-count {
  background-color: rgba(255, 255, 255, 0.1);
}
:deep(.v-theme--dark) .lqc-spotlight-count--pass,
.v-theme--dark .lqc-spotlight-count--pass {
  background-color: rgba(5, 150, 105, 0.24);
  color: #6EE7B7;
}
:deep(.v-theme--dark) .lqc-spotlight-count--warning,
.v-theme--dark .lqc-spotlight-count--warning {
  background-color: rgba(217, 119, 6, 0.24);
  color: #FCD34D;
}
:deep(.v-theme--dark) .lqc-spotlight-count--fail,
.v-theme--dark .lqc-spotlight-count--fail {
  background-color: rgba(220, 38, 38, 0.24);
  color: #FCA5A5;
}
:deep(.v-theme--dark) .lqc-spotlight-btn--pass.erp-invoice-spotlight__btn--active,
.v-theme--dark .lqc-spotlight-btn--pass.erp-invoice-spotlight__btn--active {
  color: #6EE7B7 !important;
  background-color: rgba(5, 150, 105, 0.2) !important;
  border-color: rgba(5, 150, 105, 0.45) !important;
}
:deep(.v-theme--dark) .lqc-spotlight-btn--warning.erp-invoice-spotlight__btn--active,
.v-theme--dark .lqc-spotlight-btn--warning.erp-invoice-spotlight__btn--active {
  color: #FCD34D !important;
  background-color: rgba(217, 119, 6, 0.2) !important;
  border-color: rgba(217, 119, 6, 0.45) !important;
}
:deep(.v-theme--dark) .lqc-spotlight-btn--fail.erp-invoice-spotlight__btn--active,
.v-theme--dark .lqc-spotlight-btn--fail.erp-invoice-spotlight__btn--active {
  color: #FCA5A5 !important;
  background-color: rgba(220, 38, 38, 0.2) !important;
  border-color: rgba(220, 38, 38, 0.45) !important;
}
:deep(.v-theme--dark) .lqc-tfoot-selected-pill,
.v-theme--dark .lqc-tfoot-selected-pill {
  background: rgba(34, 211, 238, 0.2);
  color: #67E8F9;
}
:deep(.v-theme--dark) .lqc-tfoot-pass-pill,
.v-theme--dark .lqc-tfoot-pass-pill {
  background: rgba(5, 150, 105, 0.24);
  color: #6EE7B7;
}
:deep(.v-theme--dark) .lqc-tfoot-fail-pill,
.v-theme--dark .lqc-tfoot-fail-pill {
  background: rgba(220, 38, 38, 0.24);
  color: #FCA5A5;
}
:deep(.v-theme--dark) .lqc-expand-panel,
.v-theme--dark .lqc-expand-panel {
  background: rgba(14, 116, 144, 0.08);
  border-top-color: rgba(34, 211, 238, 0.2);
}
:deep(.v-theme--dark) .lqc-crit-row--fail,
.v-theme--dark .lqc-crit-row--fail {
  background: rgba(220, 38, 38, 0.14);
}
:deep(.v-theme--dark) .lqc-crit-row--warn,
.v-theme--dark .lqc-crit-row--warn {
  background: rgba(217, 119, 6, 0.14);
}
</style>
