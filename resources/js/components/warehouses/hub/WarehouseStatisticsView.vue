<template>
  <div class="wh-stats-root wh-stats-view" :class="{ 'wh-dark-root': isDark }">
    <!-- Toolbar Card (AddCharge Pill Styling) -->
    <v-card class="wh-stats-toolbar pa-4 pa-md-5 rounded-xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <!-- 1. Scoped Warehouses Multi-Select -->
        <v-col cols="12" md="6" lg="4">
          <v-autocomplete
            v-model="localWarehouseIds"
            :items="warehouses"
            item-title="name"
            item-value="id"
            multiple
            chips
            closable-chips
            clearable
            density="compact"
            variant="outlined"
            rounded="pill"
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-warehouse"
            :label="warehouseSelectLabel"
            :placeholder="tLabel('wh_all_scoped_warehouses', 'All Scoped Warehouses')"
          >
            <template #chip="{ props: chipProps, item, index }">
              <v-chip
                v-if="index < 2"
                v-bind="chipProps"
                size="x-small"
                color="#a21ee5"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ item.title }}
              </v-chip>
              <span
                v-else-if="index === 2"
                class="text-caption font-weight-bold ml-1"
                style="color: #a21ee5;"
              >
                +{{ localWarehouseIds.length - 2 }}
              </span>
            </template>
          </v-autocomplete>
        </v-col>

        <!-- 2. VCalendar Range DatePicker Popover with Inventory Checkpoint Dots -->
        <v-col cols="12" sm="6" md="6" lg="3">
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
                :label="tLabel('date', 'Date')"
                class="wh-stats-date-input cursor-pointer"
              >
                <template #append-inner>
                  <v-tooltip v-if="markersInSelectedRangeCount > 0" location="top">
                    <template #activator="{ props: tipProps }">
                      <span
                        v-bind="tipProps"
                        class="wh-inv-range-badge mr-1"
                      >
                        <span class="wh-inv-range-dot"></span>
                        {{ markersInSelectedRangeCount }}
                      </span>
                    </template>
                    <span>
                      {{ tLabel('wh_inventory_checkpoint', 'Inventory Checkpoint') }} ({{ markersInSelectedRangeCount }})
                    </span>
                  </v-tooltip>
                  <v-icon size="18" class="opacity-70">mdi-chevron-down</v-icon>
                </template>
              </v-text-field>
            </template>

            <v-card class="wh-calendar-popover pa-4 rounded-xl border bg-surface" elevation="10">
              <!-- Quick Range Presets -->
              <div class="d-flex align-center flex-wrap ga-2 mb-3">
                <v-chip
                  size="small"
                  :variant="activePreset === '7d' ? 'flat' : 'tonal'"
                  :color="activePreset === '7d' ? '#a21ee5' : undefined"
                  class="cursor-pointer font-weight-bold"
                  @click="applyQuickPreset('7d')"
                >
                  {{ tLabel('last_7_days', 'Last 7 Days') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === '30d' ? 'flat' : 'tonal'"
                  :color="activePreset === '30d' ? '#a21ee5' : undefined"
                  class="cursor-pointer font-weight-bold"
                  @click="applyQuickPreset('30d')"
                >
                  {{ tLabel('last_30_days', 'Last 30 Days') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === 'month' ? 'flat' : 'tonal'"
                  :color="activePreset === 'month' ? '#a21ee5' : undefined"
                  class="cursor-pointer font-weight-bold"
                  @click="applyQuickPreset('month')"
                >
                  {{ tLabel('this_month', 'This Month') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === 'this_year' ? 'flat' : 'tonal'"
                  :color="activePreset === 'this_year' ? '#a21ee5' : undefined"
                  class="cursor-pointer font-weight-bold"
                  @click="applyQuickPreset('this_year')"
                >
                  {{ tLabel('wh_preset_this_year', 'This Year') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === '3y' ? 'flat' : 'tonal'"
                  :color="activePreset === '3y' ? '#a21ee5' : undefined"
                  class="cursor-pointer font-weight-bold"
                  @click="applyQuickPreset('3y')"
                >
                  {{ tLabel('wh_preset_last_3_years', 'Last 3 Years') }}
                </v-chip>
                <v-chip
                  v-if="latestInventoryDate"
                  size="small"
                  :variant="activePreset === 'inventory' ? 'flat' : 'tonal'"
                  color="#E65100"
                  class="cursor-pointer font-weight-bold"
                  @click="applyInventoryCheckpoint(latestInventoryDate)"
                >
                  <v-icon start size="14">mdi-clipboard-check-outline</v-icon>
                  {{ tLabel('wh_since_last_inventory', 'Since Last Inventory') }}
                </v-chip>
              </div>

              <!-- VCalendar Range Picker -->
              <DatePicker
                v-model.range="dateRangeModel"
                color="purple"
                mode="date"
                :is-dark="isDark"
                :locale="langShort"
                :attributes="calendarAttributes"
                :columns="smAndUp ? 2 : 1"
                :max-date="new Date()"
                expanded
                borderless
                @update:modelValue="onCalendarRangePicked"
              />

              <!-- Inventory Checkpoint Legend & Quick Jump -->
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mt-3 pt-2 border-t">
                <div class="d-flex align-center flex-wrap ga-2">
                  <span class="d-inline-flex align-center ga-2 text-caption text-medium-emphasis">
                    <span class="wh-inv-legend-dot"></span>
                    {{ tLabel('wh_inventory_dot_legend', 'Inventory Checkpoint Date') }}
                  </span>
                  <template v-if="recentInventoryCheckpoints.length">
                    <v-chip
                      v-for="cp in recentInventoryCheckpoints"
                      :key="cp.date"
                      size="x-small"
                      variant="tonal"
                      color="#E65100"
                      class="cursor-pointer font-weight-bold tabular-nums"
                      @click="applyInventoryCheckpoint(cp.date)"
                    >
                      {{ formatDate(cp.date) }} ({{ cp.matchedWarehouses.length }})
                    </v-chip>
                  </template>
                </div>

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
        </v-col>

        <!-- 3. Optional Article Category Filter (Company & Client Scopes) -->
        <v-col v-if="scope !== 'packaging'" cols="12" sm="6" md="4" lg="2">
          <v-select
            v-model="articleCategory"
            :items="articleCategoryOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded="pill"
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-shape-outline"
            :label="tLabel('wh_article_category', 'Category')"
          />
        </v-col>

        <!-- 4. Optional Client Filter (Client Scope) -->
        <v-col v-if="scope === 'client'" cols="12" sm="6" md="4" lg="3">
          <v-autocomplete
            v-model="clientId"
            :items="clients"
            item-title="name"
            item-value="id"
            clearable
            density="compact"
            variant="outlined"
            rounded="pill"
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-account-tie-outline"
            :label="tLabel('wh_filter_by_client', 'Client')"
            :placeholder="tLabel('wh_all_clients', 'All Clients')"
          />
        </v-col>

        <!-- Valuation Mode selector for Company when Client col is hidden -->
        <v-col v-else-if="scope === 'company'" cols="12" sm="6" md="4" lg="3">
          <v-select
            v-model="valuationMode"
            :items="valuationModeOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded="pill"
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-cash-multiple"
            :label="tLabel('wh_valuation_mode', 'Valuation Mode')"
          />
        </v-col>
      </v-row>

      <!-- Second Row: Direction Filter + Live Sync & Refresh -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-3 mt-3 pt-3 border-t">
        <div class="d-flex align-center flex-wrap ga-3">
          <!-- Direction Filter -->
          <SegmentedPillToggle
            v-model="direction"
            :items="directionItems"
            color="#a21ee5"
            size="small"
          />
        </div>

        <div class="d-flex align-center flex-wrap ga-2">
          <!-- Live Sync Indicator -->
          <v-chip
            size="small"
            variant="tonal"
            color="#00897B"
            class="font-weight-bold"
          >
            <span class="wh-live-dot mr-2"></span>
            {{ tLabel('wh_live_sync_active', 'Live Sync') }}
          </v-chip>

          <!-- CSV Export -->
          <v-btn
            size="small"
            variant="tonal"
            color="#00897B"
            rounded="pill"
            :disabled="!filteredRows.length"
            class="text-none font-weight-bold"
            @click="exportLedgerCsv"
          >
            <v-icon start size="16">mdi-file-delimited-outline</v-icon>
            {{ tLabel('export_csv', 'Export CSV') }}
          </v-btn>

          <!-- Refresh Button -->
          <v-btn
            size="small"
            variant="flat"
            color="#a21ee5"
            rounded="pill"
            :loading="loading"
            class="text-none text-white font-weight-bold px-4"
            @click="forceRefresh"
          >
            <v-icon start size="16">mdi-refresh</v-icon>
            {{ tLabel('refresh', 'Refresh') }}
          </v-btn>
        </div>
      </div>
    </v-card>

    <!-- Error Banner -->
    <v-alert
      v-if="loadError"
      type="error"
      variant="tonal"
      rounded="xl"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ loadError }}</span>
        <v-btn size="small" color="error" variant="flat" rounded="pill" @click="forceRefresh">
          {{ tLabel('refresh', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- 1. 4 Period KPI Summary Cards -->
    <v-row v-if="loading && !hasLoadedOnce" dense>
      <v-col
        v-for="(accent, idx) in ['#00897B', '#E65100', '#a21ee5', '#9742f5']"
        :key="'kpi-skel-' + idx"
        cols="12"
        sm="6"
        lg="3"
      >
        <v-card
          class="wh-stats-card rounded-xl border pa-4 pa-md-5 bg-surface h-100"
          elevation="0"
          :style="{ minHeight: '118px', borderTop: `3px solid ${accent} !important` }"
        >
          <div class="d-flex align-center justify-space-between ga-2">
            <v-skeleton-loader type="text" width="108" height="12" class="app-skel-cell" />
            <v-skeleton-loader type="avatar" width="34" height="34" class="app-skel-cell wh-skel-kpi-icon flex-shrink-0" />
          </div>
          <v-skeleton-loader type="heading" width="144" height="24" class="app-skel-cell mt-3" />
          <v-skeleton-loader type="text" width="96" height="13" class="app-skel-cell mt-1" />
        </v-card>
      </v-col>
    </v-row>

    <v-row v-else dense>
      <!-- KPI 1: Total Stock In -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-stats-kpi-card wh-stats-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #00897B !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-stats-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('wh_stock_in', 'Stock In') }}
            </span>
            <div class="wh-stats-kpi-icon" style="background: rgba(0, 137, 123, 0.12); color: #00897B;">
              <v-icon size="18" color="#00897B">mdi-arrow-down-bold-circle-outline</v-icon>
            </div>
          </div>
          <div class="wh-stats-kpi-value tabular-nums mt-3" style="color: #00897B;">
            +{{ formatQty(summary.total_in_qty) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ formatCurrency(summary.total_in_price) }}
          </div>
        </v-card>
      </v-col>

      <!-- KPI 2: Total Stock Out -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-stats-kpi-card wh-stats-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #E65100 !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-stats-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('wh_stock_out', 'Stock Out') }}
            </span>
            <div class="wh-stats-kpi-icon" style="background: rgba(230, 81, 0, 0.12); color: #E65100;">
              <v-icon size="18" color="#E65100">mdi-arrow-up-bold-circle-outline</v-icon>
            </div>
          </div>
          <div class="wh-stats-kpi-value tabular-nums mt-3" style="color: #E65100;">
            -{{ formatQty(summary.total_out_qty) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ formatCurrency(summary.total_out_price) }}
          </div>
        </v-card>
      </v-col>

      <!-- KPI 3: Net Period Delta -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-stats-kpi-card wh-stats-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #a21ee5 !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-stats-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('wh_net_flow', 'Net Flow') }}
            </span>
            <div class="wh-stats-kpi-icon" style="background: rgba(162, 30, 229, 0.12); color: #a21ee5;">
              <v-icon size="18" color="#a21ee5">mdi-scale-balance</v-icon>
            </div>
          </div>
          <div class="wh-stats-kpi-value tabular-nums mt-3" style="color: #a21ee5;">
            {{ summary.net_qty > 0 ? '+' : '' }}{{ formatQty(summary.net_qty) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ summary.net_price > 0 ? '+' : '' }}{{ formatCurrency(summary.net_price) }}
          </div>
        </v-card>
      </v-col>

      <!-- KPI 4: Total Operations Count -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-stats-kpi-card wh-stats-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #9742f5 !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-stats-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('operations', 'Operations') }}
            </span>
            <div class="wh-stats-kpi-icon" style="background: rgba(151, 66, 245, 0.12); color: #9742f5;">
              <v-icon size="18" color="#9742f5">mdi-swap-horizontal-bold</v-icon>
            </div>
          </div>
          <div class="wh-stats-kpi-value tabular-nums mt-3" style="color: #9742f5;">
            {{ formatInteger(summary.operations_count) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ dateRangeDisplay }}
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- 2. 2 Reactive ApexCharts -->
    <v-row dense>
      <!-- Chart A: Weight / Units Flow Over Time -->
      <v-col cols="12" lg="6">
        <v-card class="wh-stats-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
            <div class="d-flex align-center ga-2">
              <v-icon size="20" color="#a21ee5">mdi-chart-bar</v-icon>
              <span class="text-subtitle-2 font-weight-bold">
                {{ flowChartTitle }}
              </span>
            </div>
            <div class="d-flex align-center flex-wrap ga-2">
              <SegmentedPillToggle
                :model-value="granularity"
                :items="chartGranularityItems"
                color="#a21ee5"
                size="x-small"
                @update:model-value="onGranularityChange"
              />
              <v-chip size="x-small" variant="tonal" color="#a21ee5" class="font-weight-bold">
                {{ activeUnit }}
              </v-chip>
              <v-progress-circular v-if="loading" indeterminate size="16" width="2" color="#a21ee5" />
            </div>
          </div>

          <v-skeleton-loader v-if="loading && !hasLoadedOnce" type="image" height="320" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
          <div v-else-if="!seriesData.length" class="wh-chart-empty d-flex flex-column align-center justify-center text-medium-emphasis">
            <v-icon size="40" color="#a21ee5" class="mb-2" style="opacity: 0.45;">mdi-chart-timeline-variant</v-icon>
            <span class="text-caption font-weight-medium">{{ tLabel('no_data', 'No data available') }}</span>
          </div>
          <Suspense v-else>
            <LazyApexChart
              :key="'flow-chart-' + granularity + '-' + (isDark ? 'dark' : 'light')"
              type="line"
              height="320"
              :options="flowChartOptions"
              :series="flowChartSeries"
            />
            <template #fallback>
              <v-skeleton-loader type="image" height="320" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
            </template>
          </Suspense>
        </v-card>
      </v-col>

      <!-- Chart B: Monetary Value / Price Over Time -->
      <v-col cols="12" lg="6">
        <v-card class="wh-stats-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
            <div class="d-flex align-center ga-2">
              <v-icon size="20" color="#a21ee5">mdi-chart-areaspline</v-icon>
              <span class="text-subtitle-2 font-weight-bold">
                {{ tLabel('wh_stats_price_over_time', 'Monetary Value Over Time') }}
              </span>
            </div>
            <div class="d-flex align-center flex-wrap ga-2">
              <SegmentedPillToggle
                :model-value="granularity"
                :items="chartGranularityItems"
                color="#a21ee5"
                size="x-small"
                @update:model-value="onGranularityChange"
              />
              <v-chip size="x-small" variant="tonal" color="#00838F" class="font-weight-bold">
                {{ currency }}
              </v-chip>
              <v-progress-circular v-if="loading" indeterminate size="16" width="2" color="#a21ee5" />
            </div>
          </div>

          <v-skeleton-loader v-if="loading && !hasLoadedOnce" type="image" height="320" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
          <div v-else-if="!seriesData.length" class="wh-chart-empty d-flex flex-column align-center justify-center text-medium-emphasis">
            <v-icon size="40" color="#00838F" class="mb-2" style="opacity: 0.45;">mdi-cash-clock</v-icon>
            <span class="text-caption font-weight-medium">{{ tLabel('no_data', 'No data available') }}</span>
          </div>
          <Suspense v-else>
            <LazyApexChart
              :key="'price-chart-' + granularity + '-' + (isDark ? 'dark' : 'light')"
              type="area"
              height="320"
              :options="priceChartOptions"
              :series="priceChartSeries"
            />
            <template #fallback>
              <v-skeleton-loader type="image" height="320" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
            </template>
          </Suspense>
        </v-card>
      </v-col>
    </v-row>

    <!-- 3. Period Operations Ledger Data Table -->
    <v-card
      class="wh-stats-card rounded-xl border bg-surface overflow-hidden"
      :class="'density-' + tableDensity"
      elevation="0"
    >
      <!-- Ledger Header, Density & Search Input -->
      <div class="pa-4 d-flex align-center justify-space-between flex-wrap ga-3 border-b">
        <div class="d-flex align-center flex-wrap ga-2">
          <v-icon size="20" color="#a21ee5">mdi-format-list-bulleted-square</v-icon>
          <span class="text-subtitle-1 font-weight-bold">
            {{ tLabel('wh_stats_operations_ledger', 'Operations Ledger') }}
          </span>
          <v-chip size="small" variant="tonal" color="#a21ee5" class="font-weight-bold tabular-nums">
            {{ formatInteger(totalOperationsCount) }}
          </v-chip>
          <v-chip
            v-if="operationsTruncated"
            size="x-small"
            variant="tonal"
            color="#E65100"
            class="font-weight-bold tabular-nums"
          >
            {{ formatInteger(operations.length) }} / {{ formatInteger(totalOperationsCount) }}
          </v-chip>
          <v-chip
            v-if="operations.length > 0"
            size="x-small"
            variant="tonal"
            color="#a21ee5"
            class="font-weight-bold tabular-nums"
          >
            {{ formatInteger(filteredRows.length) }} / {{ formatInteger(operations.length) }}
            {{ tLabel('wh_filtered_records', 'Filtered') }}
          </v-chip>
          <v-chip
            v-if="isWorkerBusy"
            size="x-small"
            variant="tonal"
            color="#a21ee5"
            class="font-weight-bold"
          >
            <v-progress-circular indeterminate size="10" width="2" color="#a21ee5" class="mr-1" />
            {{ tLabel('wh_worker_processing', 'Processing...') }}
          </v-chip>
        </div>

        <div class="d-flex align-center flex-wrap ga-2 ml-auto">
          <div class="wh-stats-search-wrap">
            <v-text-field
              v-model="search"
              density="compact"
              variant="outlined"
              rounded="pill"
              color="#a21ee5"
              prepend-inner-icon="mdi-magnify"
              clearable
              hide-details
              :placeholder="tLabel('search', 'Search') + '...'"
            />
          </div>

          <!-- Display Density Toggle (Charge List Style) -->
          <div class="erp-dt-density-group" role="group" :aria-label="tLabel('density_toggle', 'Display Density')">
            <v-btn
              size="x-small"
              icon
              :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
              :color="tableDensity === 'comfortable' ? '#a21ee5' : 'grey'"
              :class="{ 'text-white': tableDensity === 'comfortable' }"
              :title="tLabel('density_comfortable', 'Comfortable')"
              @click="setTableDensity('comfortable')"
            >
              <v-icon size="15">mdi-view-headline</v-icon>
            </v-btn>
            <v-btn
              size="x-small"
              icon
              :variant="tableDensity === 'compact' ? 'flat' : 'text'"
              :color="tableDensity === 'compact' ? '#a21ee5' : 'grey'"
              :class="{ 'text-white': tableDensity === 'compact' }"
              :title="tLabel('density_compact', 'Compact')"
              @click="setTableDensity('compact')"
            >
              <v-icon size="15">mdi-view-agenda-outline</v-icon>
            </v-btn>
            <v-btn
              size="x-small"
              icon
              :variant="tableDensity === 'dense' ? 'flat' : 'text'"
              :color="tableDensity === 'dense' ? '#a21ee5' : 'grey'"
              :class="{ 'text-white': tableDensity === 'dense' }"
              :title="tLabel('density_dense', 'Dense')"
              @click="setTableDensity('dense')"
            >
              <v-icon size="15">mdi-view-sequential-outline</v-icon>
            </v-btn>
          </div>
        </div>
      </div>

      <!-- Active Filter & Multi-Sort Strip (Charge List Style) -->
      <div
        v-if="activeFilterCount > 0 || colSorts.length > 0 || isWorkerBusy"
        class="wh-active-filters-strip px-4 py-2 border-b d-flex align-center justify-space-between flex-wrap ga-2"
      >
        <div class="d-flex align-center flex-wrap ga-2">
          <template v-if="activeFilterCount > 0">
            <span class="text-caption font-weight-semibold text-medium-emphasis d-inline-flex align-center ga-1">
              <v-icon size="14" color="#a21ee5">mdi-filter-variant</v-icon>
              {{ activeFilterCount }} {{ tLabel('active_filters', 'active filters') }}:
            </span>
            <v-chip
              v-for="chip in activeFilterChips"
              :key="'stat-filter-' + chip.key"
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

          <template v-if="colSorts.length > 0">
            <v-chip
              size="x-small"
              rounded="pill"
              color="#9742f5"
              variant="outlined"
              closable
              class="font-weight-bold"
              @click:close="clearSorts"
            >
              <v-icon start size="12">mdi-sort</v-icon>
              {{ colSorts.map((s, idx) => `${colSorts.length > 1 ? (idx + 1) + '.' : ''}${ledgerColTitle(s.key)} (${s.dir.toUpperCase()})`).join(' · ') }}
            </v-chip>
          </template>

          <span
            v-if="isWorkerBusy"
            class="text-caption font-weight-medium d-inline-flex align-center ga-1"
            style="color: #a21ee5;"
          >
            <v-progress-circular indeterminate size="12" width="2" color="#a21ee5" />
            {{ tLabel('wh_worker_processing', 'Processing...') }}
          </span>
        </div>

        <v-btn
          v-if="activeFilterCount > 0"
          size="x-small"
          variant="tonal"
          color="warning"
          rounded="pill"
          prepend-icon="mdi-filter-off"
          class="text-none font-weight-bold ml-auto"
          @click="clearAllFilters"
        >
          {{ tLabel('clear_filters', 'Clear Filters') }}
        </v-btn>
      </div>

      <!-- Bounded Scroll Table Container -->
      <div class="wh-stats-ledger-wrap" :class="{ 'wh-stats-ledger-wrap--dark': isDark }">
        <table class="wh-stats-ledger-table">
          <thead>
            <tr>
              <th
                v-for="col in ledgerWorkerColumns"
                :key="'th-' + col.key"
                :class="`text-${col.align}`"
              >
                <div
                  class="wh-th-inner"
                  :class="col.align === 'right' ? 'justify-end' : (col.align === 'center' ? 'justify-center' : 'justify-start')"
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
              <th class="text-center">{{ tLabel('actions', 'Actions') }}</th>
            </tr>
          </thead>

          <tbody>
            <!-- Loading Skeleton Rows -->
            <template v-if="(loading && !operations.length) || (isWorkerBusy && operations.length && !filteredRows.length)">
              <tr v-for="r in 6" :key="'ledger-skel-' + r" class="app-skeleton-table-row">
                <td
                  v-for="c in 11"
                  :key="'ledger-skel-' + r + '-' + c"
                  :class="c === 2 || c === 11 ? 'text-center' : (c >= 7 && c <= 10 ? 'text-right' : 'text-left')"
                >
                  <v-skeleton-loader
                    :type="c === 2 || c === 4 ? 'chip' : (c === 11 ? 'avatar' : 'text')"
                    :width="c === 11 ? 24 : (c === 2 ? 76 : (c === 4 ? 92 : (c >= 7 && c <= 10 ? 68 : (c === 1 ? 80 : 112))))"
                    :height="c === 11 ? 24 : (c === 2 || c === 4 ? 20 : 12)"
                    :class="[
                      'app-skel-cell',
                      c === 2 || c === 11 ? 'mx-auto' : (c >= 7 && c <= 10 ? 'ml-auto' : '')
                    ]"
                  />
                </td>
              </tr>
            </template>

            <!-- Empty State -->
            <tr v-else-if="!filteredRows.length">
              <td colspan="11" class="text-center py-10 text-medium-emphasis">
                <div class="d-flex flex-column align-center justify-center ga-2">
                  <v-icon size="38" color="#a21ee5" style="opacity: 0.45;">mdi-database-search-outline</v-icon>
                  <span class="text-body-2 font-weight-medium">{{ tLabel('no_data', 'No data available') }}</span>
                  <v-btn
                    v-if="activeFilterCount > 0"
                    size="x-small"
                    variant="tonal"
                    color="warning"
                    rounded="pill"
                    prepend-icon="mdi-filter-off"
                    class="text-none font-weight-bold mt-1"
                    @click="clearAllFilters"
                  >
                    {{ tLabel('clear_filters', 'Clear Filters') }}
                  </v-btn>
                </div>
              </td>
            </tr>

            <!-- Operations Rows -->
            <tr
              v-for="op in filteredRows"
              v-else
              :key="op.uid || `${op.direction}-${op.balance_id}-${op.date}-${op.source_id}`"
              class="wh-stats-ledger-row"
            >
              <td class="text-left tabular-nums font-weight-medium text-no-wrap">
                {{ formatDate(op.date) }}
              </td>

              <td class="text-center text-no-wrap">
                <v-chip
                  size="x-small"
                  variant="tonal"
                  :color="isStockIn(op) ? '#00897B' : '#E65100'"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">
                    {{ isStockIn(op) ? 'mdi-arrow-down-bold' : 'mdi-arrow-up-bold' }}
                  </v-icon>
                  {{ isStockIn(op) ? tLabel('wh_direction_in', 'Stock In') : tLabel('wh_direction_out', 'Stock Out') }}
                </v-chip>
              </td>

              <td class="text-left font-weight-medium">
                <span class="text-truncate d-inline-block" style="max-width: 170px;" :title="op.warehouse_name">
                  {{ op.warehouse_name || '-' }}
                </span>
              </td>

              <td class="text-left text-no-wrap">
                <v-chip
                  size="x-small"
                  variant="tonal"
                  :color="srcColor(op.source_type)"
                  class="font-weight-bold"
                >
                  {{ formatVoucherLabel(op) }}
                </v-chip>
              </td>

              <td class="text-left">
                <div class="d-flex align-center ga-2 flex-wrap">
                  <v-icon size="15" :color="tColor(op.stockable_type)">
                    {{ tIcon(op.stockable_type) }}
                  </v-icon>
                  <span class="font-weight-semibold text-truncate" style="max-width: 160px;" :title="op.article_name">
                    {{ op.article_name || '-' }}
                  </span>
                  <v-chip
                    v-if="op.lot_number"
                    size="x-small"
                    variant="outlined"
                    color="#a21ee5"
                    class="font-weight-bold tabular-nums"
                  >
                    {{ op.lot_number }}
                  </v-chip>
                </div>
              </td>

              <td class="text-left">
                <span class="text-truncate d-inline-block" style="max-width: 160px;" :title="formatPartnerLabel(op.partner_name)">
                  {{ formatPartnerLabel(op.partner_name) }}
                </span>
              </td>

              <td
                class="text-right font-weight-bold tabular-nums text-no-wrap"
                :style="{ color: isStockIn(op) ? '#00897B' : '#E65100' }"
              >
                {{ isStockIn(op) ? '+' : '-' }}{{ formatNumber(Math.abs(Number(op.qty || 0)), 2) }}
                <span class="text-caption opacity-75">{{ op.unit || activeUnit }}</span>
              </td>

              <td class="text-right tabular-nums text-no-wrap">
                {{ formatInteger(op.boxes || 0) }}
              </td>

              <td class="text-right tabular-nums text-no-wrap">
                {{ formatCurrency(op.unit_price || 0) }}
              </td>

              <td class="text-right font-weight-bold tabular-nums text-no-wrap">
                {{ formatCurrency(op.total_price || 0) }}
              </td>

              <td class="text-center text-no-wrap">
                <v-btn
                  v-if="op.balance_id"
                  icon
                  size="x-small"
                  variant="tonal"
                  color="#a21ee5"
                  rounded="pill"
                  :title="tLabel('wh_open_balance_timeline', 'Chronological Timeline')"
                  @click.stop="$emit('open-timeline', { id: op.balance_id, lot_number: op.lot_number, article_name: op.article_name, warehouse_name: op.warehouse_name, unit: op.unit, stockable_type: op.stockable_type })"
                >
                  <v-icon size="15">mdi-timeline-clock-outline</v-icon>
                </v-btn>
                <span v-else class="text-caption text-medium-emphasis">-</span>
              </td>
            </tr>
          </tbody>

          <!-- Sticky .erp-tfoot Summary Footer -->
          <tfoot v-if="filteredRows.length > 0" class="erp-tfoot erp-tfoot--storage-invoice">
            <tr>
              <td colspan="2" class="text-left">
                <div class="d-inline-flex align-center ga-2">
                  <span class="erp-tfoot-sigma-badge">Σ</span>
                  <div class="erp-tfoot-summary-tag">
                    <span class="erp-tfoot-summary-tag__label">{{ tLabel('total', 'TOTAL') }}</span>
                    <span class="erp-tfoot-summary-tag__count">{{ formatInteger(footerOperationsCount) }}</span>
                  </div>
                </div>
              </td>
              <td colspan="4" class="text-left">
                <div class="d-inline-flex align-center flex-wrap ga-2">
                  <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                    <span class="erp-tfoot-metric__sig">+</span>
                    <span class="erp-tfoot-metric__val" style="color: #00897B;">{{ formatNumber(footerTotalInQty, 2) }}</span>
                    <span class="erp-tfoot-metric__unit">{{ activeUnit }}</span>
                  </div>
                  <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                    <span class="erp-tfoot-metric__sig">-</span>
                    <span class="erp-tfoot-metric__val" style="color: #E65100;">{{ formatNumber(footerTotalOutQty, 2) }}</span>
                    <span class="erp-tfoot-metric__unit">{{ activeUnit }}</span>
                  </div>
                </div>
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                  <span class="erp-tfoot-metric__sig">Δ</span>
                  <span class="erp-tfoot-metric__val">
                    {{ footerNetQty > 0 ? '+' : '' }}{{ formatNumber(footerNetQty, 2) }}
                  </span>
                  <span class="erp-tfoot-metric__unit">{{ activeUnit }}</span>
                </div>
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ formatInteger(footerTotalBoxes) }}</span>
                </div>
              </td>
              <td class="text-right text-caption font-weight-bold text-medium-emphasis">
                {{ tLabel('wh_net_flow', 'Net') }}
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--money">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ formatCurrency(footerTotalPrice) }}</span>
                </div>
              </td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </v-card>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, defineAsyncComponent } from 'vue';
import axios from 'axios';
import moment from 'moment';
import { useDisplay } from 'vuetify';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';
import { useWarehouseWorkerTable } from '@/components/warehouses/composables/useWarehouseWorkerTable.js';

defineOptions({ name: 'WarehouseStatisticsView' });

const emit = defineEmits(['open-timeline']);

const LazyApexChart = defineAsyncComponent(() => import('vue3-apexcharts'));

const props = defineProps({
  scope: {
    type: String,
    default: 'company',
  },
  warehouses: {
    type: Array,
    default: () => [],
  },
  clients: {
    type: Array,
    default: () => [],
  },
  inventoryMarkers: {
    type: Array,
    default: () => [],
  },
  initialFilters: {
    type: Object,
    default: () => ({}),
  },
  refreshVersion: {
    type: Number,
    default: 0,
  },
});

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
  formatPartnerLabel,
  srcLabel,
  srcColor,
  tIcon,
  tColor,
  exportRowsToCsv,
} = useWarehouseFormatters();

const langShort = computed(() => main.lang?.short || locale.value || 'en');

// Default date window: initialFilters range if set, else last 30 days
function resolveInitialDates() {
  const initStart = props.initialFilters?.date_start;
  const initEnd = props.initialFilters?.date_end;
  if (initStart && initEnd && moment(initStart).isValid() && moment(initEnd).isValid()) {
    return {
      start: moment(initStart).format('YYYY-MM-DD'),
      end: moment(initEnd).format('YYYY-MM-DD'),
      preset: 'custom',
    };
  }
  return {
    start: moment().subtract(30, 'days').format('YYYY-MM-DD'),
    end: moment().format('YYYY-MM-DD'),
    preset: '30d',
  };
}

const initialDateState = resolveInitialDates();

const localWarehouseIds = ref(
  Array.isArray(props.initialFilters?.warehouse_ids)
    ? props.initialFilters.warehouse_ids.map(Number).filter((id) => Number.isFinite(id) && id > 0)
    : []
);
const dateStart = ref(initialDateState.start);
const dateEnd = ref(initialDateState.end);
const activePreset = ref(initialDateState.preset);
const dateMenuOpen = ref(false);
const dateRangeModel = ref({
  start: moment(initialDateState.start, 'YYYY-MM-DD').toDate(),
  end: moment(initialDateState.end, 'YYYY-MM-DD').toDate(),
});

const granularity = ref('daily');
const direction = ref('all');
const articleCategory = ref(
  props.scope === 'packaging' ? 'all' : (props.initialFilters?.article_category || 'all')
);
const clientId = ref(props.scope === 'client' ? (props.initialFilters?.client_id || null) : null);
const valuationMode = ref(props.initialFilters?.valuation_mode || 'auto');
const search = ref(props.initialFilters?.search || '');

const loading = ref(false);
const hasLoadedOnce = ref(false);
const loadError = ref('');
const statsPayload = ref(null);

const statsCache = new Map();
let activeAbortController = null;
let debounceTimer = null;

const isPackagingScope = computed(
  () => props.scope === 'packaging' || articleCategory.value === 'PackageType'
);

const activeUnit = computed(() => {
  if (statsPayload.value?.unit) return statsPayload.value.unit;
  return isPackagingScope.value ? 'units' : 'Kg';
});

const warehouseSelectLabel = computed(() => {
  if (props.scope === 'client') {
    return tLabel('wh_select_client_warehouses', 'Select Client Warehouses');
  }
  if (props.scope === 'packaging') {
    return tLabel('wh_select_packaging_warehouses', 'Select Packaging Warehouses');
  }
  return tLabel('wh_select_company_warehouses', 'Select Company Warehouses');
});

const dateRangeDisplay = computed(() => `${formatDate(dateStart.value)} → ${formatDate(dateEnd.value)}`);

const articleCategoryOptions = computed(() => [
  { value: 'all', title: tLabel('wh_cat_all', 'All Categories') },
  { value: 'FishType', title: tLabel('wh_cat_fish', 'Fish') },
  { value: 'GuanoType', title: tLabel('wh_cat_guano', 'Guano') },
  { value: 'PackageType', title: tLabel('wh_cat_package', 'Packaging') },
]);

const valuationModeOptions = computed(() => [
  { value: 'auto', title: tLabel('wh_val_auto', 'Auto (Live WAP)') },
  { value: 'ongoing', title: tLabel('wh_val_ongoing', 'Ongoing Rules') },
  { value: 'dated', title: tLabel('wh_val_dated', 'Dated Rules') },
  { value: 'historical', title: tLabel('wh_val_historical', 'Historical Avg') },
]);

const chartGranularityItems = computed(() => [
  { value: 'daily', label: tLabel('wh_granularity_days', 'Days') },
  { value: 'monthly', label: tLabel('wh_granularity_months', 'Months') },
  { value: 'yearly', label: tLabel('wh_granularity_years', 'Years') },
]);

const directionItems = computed(() => [
  { value: 'all', label: tLabel('wh_direction_all', 'All'), icon: 'mdi-swap-vertical' },
  { value: 'in', label: tLabel('wh_direction_in', 'Stock In'), icon: 'mdi-arrow-down-bold-circle-outline' },
  { value: 'out', label: tLabel('wh_direction_out', 'Stock Out'), icon: 'mdi-arrow-up-bold-circle-outline' },
]);

// Normalize inventory markers and filter to selected warehouses (if any)
const normalizedInventoryMarkers = computed(() => {
  const rawList = Array.isArray(props.inventoryMarkers)
    ? props.inventoryMarkers
    : (props.inventoryMarkers?.markers || []);
  const selectedSet = new Set((localWarehouseIds.value || []).map(Number));

  return rawList
    .map((m) => {
      if (!m?.date) return null;
      const whList = Array.isArray(m.warehouses) ? m.warehouses : [];
      const matched = selectedSet.size
        ? whList.filter((w) => selectedSet.has(Number(w.warehouse_id)))
        : whList;
      if (selectedSet.size && whList.length && !matched.length) return null;
      return {
        ...m,
        matchedWarehouses: matched,
      };
    })
    .filter(Boolean);
});

const calendarAttributes = computed(() =>
  normalizedInventoryMarkers.value.map((marker) => {
    const whNames = marker.matchedWarehouses
      .map((w) => {
        const count = Number(w.items_count || 0);
        return count > 0 ? `${w.warehouse_name} (${count})` : w.warehouse_name;
      })
      .filter(Boolean);
    const labelPrefix = tLabel('inventory', 'Inventory');
    const tooltipLabel = whNames.length
      ? `${labelPrefix}: ${whNames.join(', ')}`
      : `${labelPrefix} (${marker.total_items || 0})`;

    return {
      key: `inv-${marker.date}`,
      dates: moment(marker.date, 'YYYY-MM-DD').toDate(),
      dot: {
        color: 'orange',
        class: 'wh-inv-dot',
      },
      popover: {
        label: tooltipLabel,
        visibility: 'hover',
      },
    };
  })
);

const latestInventoryDate = computed(() => normalizedInventoryMarkers.value[0]?.date || null);
const recentInventoryCheckpoints = computed(() => normalizedInventoryMarkers.value.slice(0, 3));

const markersInSelectedRangeCount = computed(() =>
  normalizedInventoryMarkers.value.filter(
    (m) => m.date >= dateStart.value && m.date <= dateEnd.value
  ).length
);

// Normalized Response Computeds
const summary = computed(() => {
  const s = statsPayload.value?.summary || {};
  const inQty = Number(s.total_in_qty || 0);
  const outQty = Number(s.total_out_qty || 0);
  const inPrice = Number(s.total_in_price || 0);
  const outPrice = Number(s.total_out_price || 0);
  return {
    total_in_qty: inQty,
    total_out_qty: outQty,
    net_qty: s.net_qty !== undefined ? Number(s.net_qty) : inQty - outQty,
    total_in_price: inPrice,
    total_out_price: outPrice,
    net_price: s.net_price !== undefined ? Number(s.net_price) : inPrice - outPrice,
    operations_count: Number(s.operations_count ?? statsPayload.value?.total_operations_count ?? 0),
  };
});

const seriesData = computed(() =>
  (statsPayload.value?.series || []).map((row) => ({
    bucket: row.bucket || row.label || '',
    label: row.label || row.bucket || '-',
    in_qty: Number(row.in_qty || 0),
    out_qty: Number(row.out_qty || 0),
    net_qty: Number(row.net_qty ?? (Number(row.in_qty || 0) - Number(row.out_qty || 0))),
    in_price: Number(row.in_price || 0),
    out_price: Number(row.out_price || 0),
  }))
);

const operations = computed(() =>
  (statsPayload.value?.operations || []).map((op) => {
    const absQty = Math.abs(Number(op.qty || 0));
    const isIn = isStockIn(op);
    return {
      ...op,
      in_qty: isIn ? absQty : 0,
      out_qty: isIn ? 0 : absQty,
      signed_qty: isIn ? absQty : -absQty,
    };
  })
);
const operationsTruncated = computed(() => Boolean(statsPayload.value?.operations_truncated));
const totalOperationsCount = computed(() =>
  Number(statsPayload.value?.total_operations_count ?? summary.value.operations_count ?? operations.value.length)
);

const LEDGER_DENSITY_KEY = 'wh_stats_ledger_density';
function readSavedDensity() {
  try {
    const v = localStorage.getItem(LEDGER_DENSITY_KEY);
    if (v === 'comfortable' || v === 'compact' || v === 'dense') return v;
  } catch {
    // ignore storage errors
  }
  return 'comfortable';
}
const tableDensity = ref(readSavedDensity());
function setTableDensity(density) {
  tableDensity.value = density;
  try {
    localStorage.setItem(LEDGER_DENSITY_KEY, density);
  } catch {
    // ignore storage errors
  }
}

const ledgerWorkerColumns = computed(() => [
  {
    key: 'date',
    title: tLabel('date', 'Date'),
    align: 'left',
    numeric: true,
    valueGetter: (op) => formatDate(op?.date) || '-',
    numGetter: (op) => (op?.date ? moment(op.date).valueOf() || 0 : 0),
  },
  {
    key: 'direction',
    title: tLabel('movement_direction', 'Direction'),
    align: 'center',
    numeric: false,
    valueGetter: (op) => (isStockIn(op) ? tLabel('wh_direction_in', 'Stock In') : tLabel('wh_direction_out', 'Stock Out')),
  },
  {
    key: 'warehouse_name',
    title: tLabel('warehouse', 'Warehouse'),
    align: 'left',
    numeric: false,
    valueGetter: (op) => op?.warehouse_name || '-',
  },
  {
    key: 'source',
    title: tLabel('source', 'Source'),
    align: 'left',
    numeric: false,
    valueGetter: (op) => formatVoucherLabel(op) || '-',
  },
  {
    key: 'article_name',
    title: `${tLabel('article', 'Article')} / ${tLabel('lot_number', 'Lot #')}`,
    align: 'left',
    numeric: false,
    valueGetter: (op) => op?.article_name || '-',
  },
  {
    key: 'partner_name',
    title: tLabel('partner', 'Partner / Client'),
    align: 'left',
    numeric: false,
    valueGetter: (op) => formatPartnerLabel(op?.partner_name) || '-',
  },
  {
    key: 'qty',
    title: `${tLabel('quantity', 'Qty')} (${activeUnit.value})`,
    align: 'right',
    numeric: true,
    valueGetter: (op) => `${isStockIn(op) ? '+' : '-'}${formatNumber(Math.abs(Number(op?.qty || 0)), 2)} ${op?.unit || activeUnit.value}`,
    numGetter: (op) => (isStockIn(op) ? Math.abs(Number(op?.qty || 0)) : -Math.abs(Number(op?.qty || 0))),
  },
  {
    key: 'boxes',
    title: tLabel('boxes', 'Boxes'),
    align: 'right',
    numeric: true,
    valueGetter: (op) => formatInteger(op?.boxes || 0),
    numGetter: (op) => Number(op?.boxes || 0),
  },
  {
    key: 'unit_price',
    title: tLabel('wh_wap_price', 'Unit Price / WAP'),
    align: 'right',
    numeric: true,
    valueGetter: (op) => formatCurrency(op?.unit_price || 0),
    numGetter: (op) => Number(op?.unit_price || 0),
  },
  {
    key: 'total_price',
    title: tLabel('total_price', 'Total Price'),
    align: 'right',
    numeric: true,
    valueGetter: (op) => formatCurrency(op?.total_price || 0),
    numGetter: (op) => Number(op?.total_price || 0),
  },
]);

const {
  filteredRows,
  colFilters,
  colSorts,
  filterOpts,
  filterCountsFor,
  workerTotals,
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
  rows: operations,
  columns: ledgerWorkerColumns,
  searchQuery: '',
  sumKeys: ['in_qty', 'out_qty', 'signed_qty', 'boxes', 'total_price'],
});

function ledgerColTitle(key) {
  return ledgerWorkerColumns.value.find((c) => c.key === key)?.title || key;
}

const ledgerTotalBoxes = computed(() =>
  operations.value.reduce((acc, op) => acc + (Number(op.boxes) || 0), 0)
);

const footerOperationsCount = computed(() =>
  activeFilterCount.value > 0 ? filteredRows.value.length : summary.value.operations_count
);

const footerTotalInQty = computed(() =>
  activeFilterCount.value > 0 ? Number(workerTotals.value.in_qty || 0) : summary.value.total_in_qty
);

const footerTotalOutQty = computed(() =>
  activeFilterCount.value > 0 ? Number(workerTotals.value.out_qty || 0) : summary.value.total_out_qty
);

const footerNetQty = computed(() =>
  activeFilterCount.value > 0 ? Number(workerTotals.value.signed_qty || 0) : summary.value.net_qty
);

const footerTotalBoxes = computed(() =>
  activeFilterCount.value > 0 ? Number(workerTotals.value.boxes || 0) : ledgerTotalBoxes.value
);

const footerTotalPrice = computed(() => {
  if (activeFilterCount.value > 0) return Number(workerTotals.value.total_price || 0);
  if (direction.value === 'in') return summary.value.total_in_price;
  if (direction.value === 'out') return summary.value.total_out_price;
  return summary.value.net_price;
});

// Chart A: Weight / Units Flow Over Time
const flowChartTitle = computed(() =>
  isPackagingScope.value
    ? tLabel('wh_stats_units_over_time', 'Units Flow Over Time')
    : tLabel('wh_stats_weight_over_time', 'Weight Flow Over Time')
);

const flowChartSeries = computed(() => [
  {
    name: `${tLabel('wh_stock_in', 'Stock In')} (${activeUnit.value})`,
    type: 'column',
    data: seriesData.value.map((d) => Math.round(d.in_qty * 100) / 100),
  },
  {
    name: `${tLabel('wh_stock_out', 'Stock Out')} (${activeUnit.value})`,
    type: 'column',
    data: seriesData.value.map((d) => Math.round(d.out_qty * 100) / 100),
  },
  {
    name: `${tLabel('wh_net_flow', 'Net Flow')} (${activeUnit.value})`,
    type: 'line',
    data: seriesData.value.map((d) => Math.round(d.net_qty * 100) / 100),
  },
]);

const flowChartOptions = computed(() => {
  const dark = isDark.value;
  const textColor = dark ? '#CBD5E1' : '#334155';
  const gridColor = dark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(15, 23, 42, 0.08)';
  const decimals = isPackagingScope.value ? 0 : 2;
  return {
    chart: {
      background: 'transparent',
      foreColor: textColor,
      toolbar: { show: false },
      zoom: { enabled: false },
      fontFamily: 'inherit',
    },
    theme: { mode: dark ? 'dark' : 'light' },
    colors: ['#00897B', '#E65100', '#a21ee5'],
    stroke: {
      width: [0, 0, 3],
      curve: 'smooth',
    },
    markers: {
      size: seriesData.value.length <= 3 ? 5 : 0,
      hover: { size: 7 },
    },
    plotOptions: {
      bar: {
        borderRadius: 5,
        columnWidth: '52%',
      },
    },
    dataLabels: { enabled: false },
    grid: {
      borderColor: gridColor,
      strokeDashArray: 4,
    },
    xaxis: {
      categories: seriesData.value.map((d) => formatBucketLabel(d)),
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
        formatter: (val) => `${formatNumber(val, 0)} ${activeUnit.value}`,
      },
    },
    tooltip: {
      theme: dark ? 'dark' : 'light',
      shared: true,
      intersect: false,
      y: {
        formatter: (val) => `${formatNumber(val, decimals)} ${activeUnit.value}`,
      },
    },
    legend: {
      position: 'top',
      horizontalAlign: 'left',
      labels: { colors: textColor },
    },
  };
});

// Chart B: Monetary Value / Price Over Time
const priceChartSeries = computed(() => [
  {
    name: `${tLabel('wh_stock_in', 'Stock In')} (${currency.value})`,
    data: seriesData.value.map((d) => Math.round(d.in_price * 100) / 100),
  },
  {
    name: `${tLabel('wh_stock_out', 'Stock Out')} (${currency.value})`,
    data: seriesData.value.map((d) => Math.round(d.out_price * 100) / 100),
  },
]);

const priceChartOptions = computed(() => {
  const dark = isDark.value;
  const textColor = dark ? '#CBD5E1' : '#334155';
  const gridColor = dark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(15, 23, 42, 0.08)';
  return {
    chart: {
      background: 'transparent',
      foreColor: textColor,
      toolbar: { show: false },
      zoom: { enabled: false },
      fontFamily: 'inherit',
    },
    theme: { mode: dark ? 'dark' : 'light' },
    colors: ['#a21ee5', '#00838F'],
    stroke: {
      width: 3,
      curve: 'smooth',
    },
    markers: {
      size: seriesData.value.length <= 3 ? 5 : 0,
      hover: { size: 7 },
    },
    fill: {
      type: 'gradient',
      gradient: {
        shadeIntensity: 1,
        opacityFrom: dark ? 0.36 : 0.28,
        opacityTo: 0.03,
        stops: [0, 95, 100],
      },
    },
    dataLabels: { enabled: false },
    grid: {
      borderColor: gridColor,
      strokeDashArray: 4,
    },
    xaxis: {
      categories: seriesData.value.map((d) => formatBucketLabel(d)),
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
        formatter: (val) => `${formatNumber(val, 0)} ${currency.value}`,
      },
    },
    tooltip: {
      theme: dark ? 'dark' : 'light',
      shared: true,
      intersect: false,
      y: {
        formatter: (val) => formatCurrency(val),
      },
    },
    legend: {
      position: 'top',
      horizontalAlign: 'left',
      labels: { colors: textColor },
    },
  };
});

// Helpers
function formatQty(val) {
  const decimals = isPackagingScope.value ? 0 : 2;
  return `${formatNumber(val, decimals)} ${activeUnit.value}`;
}

function isStockIn(op) {
  return String(op?.direction || '').toLowerCase() === 'in';
}

function formatVoucherLabel(op) {
  const base = srcLabel(op?.source_type);
  return op?.source_id ? `${base} #${op.source_id}` : base;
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

function onGranularityChange(nextGranularity) {
  granularity.value = nextGranularity;
  if (activePreset.value === 'custom' || activePreset.value === 'inventory') {
    return;
  }
  if (nextGranularity === 'monthly' && ['7d', '30d', 'month'].includes(activePreset.value)) {
    applyQuickPreset('this_year');
  } else if (nextGranularity === 'yearly' && ['7d', '30d', 'month', 'this_year'].includes(activePreset.value)) {
    applyQuickPreset('3y');
  }
}

function applyQuickPreset(preset) {
  activePreset.value = preset;
  const end = moment();
  let start = moment().subtract(30, 'days');
  if (preset === '7d') {
    start = moment().subtract(7, 'days');
  } else if (preset === 'month') {
    start = moment().startOf('month');
  } else if (preset === 'this_year') {
    start = end.month() < 2
      ? moment().subtract(12, 'months').startOf('month')
      : moment().startOf('year');
  } else if (preset === '3y') {
    start = moment().subtract(2, 'years').startOf('year');
  }
  dateStart.value = start.format('YYYY-MM-DD');
  dateEnd.value = end.format('YYYY-MM-DD');
  dateRangeModel.value = { start: start.toDate(), end: end.toDate() };
  dateMenuOpen.value = false;
}

function applyInventoryCheckpoint(checkpointDate) {
  if (!checkpointDate || !moment(checkpointDate).isValid()) return;
  activePreset.value = 'inventory';
  const start = moment(checkpointDate, 'YYYY-MM-DD');
  const end = moment();
  dateStart.value = start.format('YYYY-MM-DD');
  dateEnd.value = end.format('YYYY-MM-DD');
  dateRangeModel.value = { start: start.toDate(), end: end.toDate() };
  dateMenuOpen.value = false;
}

function onCalendarRangePicked(range) {
  if (!range?.start || !range?.end) return;
  activePreset.value = 'custom';
  dateStart.value = moment(range.start).format('YYYY-MM-DD');
  dateEnd.value = moment(range.end).format('YYYY-MM-DD');
  dateMenuOpen.value = false;
}

function buildQueryParams() {
  return {
    scope: props.scope || 'company',
    warehouse_ids: localWarehouseIds.value.length ? [...localWarehouseIds.value] : undefined,
    article_category: props.scope === 'packaging' ? 'all' : (articleCategory.value || 'all'),
    client_id: props.scope === 'client' && clientId.value ? clientId.value : undefined,
    valuation_mode: valuationMode.value || 'auto',
    date_start: dateStart.value,
    date_end: dateEnd.value,
    granularity: granularity.value || 'daily',
    direction: direction.value || 'all',
    search: search.value?.trim() || undefined,
  };
}

function buildCacheKey(params) {
  return JSON.stringify(params);
}

async function fetchStatistics(bypassCache = false) {
  const params = buildQueryParams();
  const cacheKey = buildCacheKey(params);

  if (!bypassCache && statsCache.has(cacheKey)) {
    statsPayload.value = statsCache.get(cacheKey);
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
    const resp = await axios.get('/api/warehouses/hub/statistics', {
      params,
      signal: activeAbortController.signal,
    });
    const data = resp?.data || {};
    statsCache.set(cacheKey, data);
    statsPayload.value = data;
    hasLoadedOnce.value = true;
  } catch (err) {
    if (axios.isCancel(err) || err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') {
      return;
    }
    loadError.value =
      err?.response?.data?.message ||
      err?.message ||
      tLabel('error', 'Failed to load warehouse statistics');
  } finally {
    loading.value = false;
  }
}

function scheduleFetch(delay = 160, bypassCache = false) {
  if (debounceTimer) {
    clearTimeout(debounceTimer);
  }
  debounceTimer = setTimeout(() => {
    fetchStatistics(bypassCache);
  }, delay);
}

function forceRefresh() {
  statsCache.clear();
  fetchStatistics(true);
}

function exportLedgerCsv() {
  if (!filteredRows.value.length) return;
  const headers = [
    tLabel('date', 'Date'),
    tLabel('movement_direction', 'Direction'),
    tLabel('warehouse', 'Warehouse'),
    tLabel('source', 'Source'),
    tLabel('article', 'Article'),
    tLabel('lot_number', 'Lot #'),
    tLabel('partner', 'Partner / Client'),
    `${tLabel('quantity', 'Qty')} (${activeUnit.value})`,
    tLabel('boxes', 'Boxes'),
    `${tLabel('wh_wap_price', 'Unit Price / WAP')} (${currency.value})`,
    `${tLabel('total_price', 'Total Price')} (${currency.value})`,
  ];
  const rows = filteredRows.value.map((op) => [
    op.date || '',
    isStockIn(op) ? tLabel('wh_direction_in', 'Stock In') : tLabel('wh_direction_out', 'Stock Out'),
    op.warehouse_name || '',
    formatVoucherLabel(op),
    op.article_name || '',
    op.lot_number || '',
    formatPartnerLabel(op.partner_name),
    isStockIn(op) ? Number(op.qty || 0) : -Math.abs(Number(op.qty || 0)),
    Number(op.boxes || 0),
    Number(op.unit_price || 0),
    Number(op.total_price || 0),
  ]);
  exportRowsToCsv({
    headers,
    rows,
    filename: `warehouse_statistics_${props.scope}_${dateStart.value}_${dateEnd.value}.csv`,
  });
}

// Watchers
watch(
  [localWarehouseIds, dateStart, dateEnd, granularity, direction, articleCategory, clientId, valuationMode],
  () => {
    scheduleFetch(160, false);
  },
  { deep: true }
);

watch(search, () => {
  scheduleFetch(340, false);
});

watch(
  () => props.scope,
  (newScope) => {
    statsCache.clear();
    const validIds = new Set((props.warehouses || []).map((w) => Number(w.id)));
    localWarehouseIds.value = localWarehouseIds.value.filter((id) => validIds.has(Number(id)));
    if (newScope === 'packaging') {
      articleCategory.value = 'all';
      clientId.value = null;
    } else if (newScope !== 'client') {
      clientId.value = null;
    }
    scheduleFetch(80, true);
  }
);

watch(
  () => props.initialFilters?.valuation_mode,
  (nextMode) => {
    if (nextMode && nextMode !== valuationMode.value) {
      valuationMode.value = nextMode;
    }
  }
);

watch(
  () => props.refreshVersion,
  () => {
    statsCache.clear();
    scheduleFetch(180, true);
  }
);

onMounted(() => {
  fetchStatistics(false);
});

onBeforeUnmount(() => {
  if (debounceTimer) clearTimeout(debounceTimer);
  if (activeAbortController) activeAbortController.abort();
});

defineExpose({
  refresh: forceRefresh,
});
</script>

<style scoped>
.wh-stats-view {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.wh-stats-card,
.wh-stats-toolbar,
.wh-calendar-popover {
  border-radius: 16px !important;
}

.wh-stats-toolbar {
  border-color: rgba(162, 30, 229, 0.16) !important;
}

.wh-stats-kpi-card {
  transition: transform 0.18s ease, box-shadow 0.18s ease;
}

.wh-stats-kpi-title {
  line-height: 1.3;
  letter-spacing: 0.04em;
}

.wh-stats-kpi-value {
  font-size: clamp(1.05rem, 1.35vw, 1.42rem);
  font-weight: 800;
  line-height: 1.25;
  white-space: nowrap;
  width: 100%;
}

.wh-stats-kpi-card:hover {
  transform: translateY(-2px);
}

.wh-stats-kpi-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.wh-stats-search-wrap {
  width: 100%;
  max-width: 280px;
}

.wh-chart-empty {
  min-height: 320px;
}

.wh-skel-kpi-icon :deep(.v-skeleton-loader__avatar) {
  width: 34px !important;
  min-width: 34px !important;
  max-width: 34px !important;
  height: 34px !important;
  min-height: 34px !important;
  max-height: 34px !important;
  border-radius: 10px !important;
  margin: 0 !important;
}

.wh-skel-chart-img :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
  margin: 0 !important;
}

.wh-inv-range-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 1px 7px;
  border-radius: 9999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(230, 81, 0, 0.12);
  color: #E65100;
}

.wh-inv-range-dot,
.wh-inv-legend-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background-color: #E65100;
  display: inline-block;
  flex-shrink: 0;
}

.wh-live-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background-color: #00897B;
  display: inline-block;
  box-shadow: 0 0 0 0 rgba(0, 137, 123, 0.6);
  animation: wh-pulse-dot 2s infinite;
}

@keyframes wh-pulse-dot {
  0% {
    box-shadow: 0 0 0 0 rgba(0, 137, 123, 0.55);
  }
  70% {
    box-shadow: 0 0 0 6px rgba(0, 137, 123, 0);
  }
  100% {
    box-shadow: 0 0 0 0 rgba(0, 137, 123, 0);
  }
}

.wh-stats-ledger-wrap {
  max-height: 440px;
  overflow: auto;
  position: relative;
}

.wh-stats-ledger-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 13px;
}

.wh-stats-ledger-table thead th {
  position: sticky;
  top: 0;
  z-index: 4;
  background: #f8fafc;
  color: #475569;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  padding: 10px 12px;
  border-bottom: 1px solid rgba(15, 23, 42, 0.1);
  white-space: nowrap;
}

.wh-stats-ledger-wrap--dark .wh-stats-ledger-table thead th {
  background: #162032;
  color: #cbd5e1;
  border-bottom: 1px solid rgba(255, 255, 255, 0.1);
}

.wh-stats-ledger-table tbody td {
  padding: 9px 12px;
  border-bottom: 1px solid rgba(15, 23, 42, 0.06);
  vertical-align: middle;
}

.wh-stats-ledger-wrap--dark .wh-stats-ledger-table tbody td {
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}

.wh-stats-ledger-row:hover {
  background: rgba(162, 30, 229, 0.04);
}

.wh-active-filters-strip {
  background: rgba(162, 30, 229, 0.035);
}

.wh-dark-root .wh-active-filters-strip {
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

/* Display Density Controls */
.wh-stats-card.density-comfortable .wh-stats-ledger-table thead th {
  padding: 10px 12px;
}

.wh-stats-card.density-comfortable .wh-stats-ledger-table tbody td {
  padding: 9px 12px;
  font-size: 13px;
}

.wh-stats-card.density-compact .wh-stats-ledger-table thead th {
  padding: 7px 10px;
}

.wh-stats-card.density-compact .wh-stats-ledger-table tbody td {
  padding: 6px 10px;
  font-size: 12px;
}

.wh-stats-card.density-dense .wh-stats-ledger-table thead th {
  padding: 5px 8px;
  font-size: 10px;
}

.wh-stats-card.density-dense .wh-stats-ledger-table tbody td {
  padding: 3px 8px;
  font-size: 11px;
}

.wh-stats-card.density-dense .wh-stats-ledger-row .v-chip {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 5px !important;
}

.wh-stats-card.density-dense .wh-stats-ledger-row .v-btn--icon {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
  font-feature-settings: "tnum" 1;
}
</style>
