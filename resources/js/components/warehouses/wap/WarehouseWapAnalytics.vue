<template>
  <v-card :class="['wh-wap-shell', isDark ? 'wh-dark wh-dark-root' : 'wh-light']" elevation="0">
    <!-- Hero Header (Warehouse Module Gradient #c015b4 -> #a21ee5 -> #9742f5) -->
    <div class="wh-wap-hero">
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <!-- Left: Icon, Title, Subtitle & Live Sync Pill -->
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="wh-wap-hero-icon flex-shrink-0">
            <v-icon size="26" color="white">mdi-chart-timeline-variant-shimmer</v-icon>
          </div>

          <div class="min-w-0">
            <div class="d-flex align-center ga-2 flex-wrap">
              <h1 class="wh-wap-hero-title mb-0">
                {{ $t('warehouses_wap_analytics') }}
              </h1>
              <v-chip
                size="x-small"
                color="white"
                variant="outlined"
                class="font-weight-bold wh-live-chip"
              >
                <span class="wh-pulse-dot mr-2"></span>
                {{ tLabel('wh_live_sync_active', 'Live sync active') }}
              </v-chip>
            </div>
            <div class="wh-wap-hero-sub text-caption text-white mt-1">
              {{ tLabel('wh_wap_analytics_subtitle', 'Multi-client & multi-article WAP, weight, and revenue analytics over time') }}
            </div>
          </div>
        </div>

        <!-- Right: CSV Export & Refresh -->
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            size="small"
            variant="tonal"
            color="white"
            rounded="pill"
            class="text-none font-weight-bold px-4"
            :disabled="!filteredRows.length"
            @click="exportSummaryCsv"
          >
            <v-icon start size="16">mdi-file-delimited-outline</v-icon>
            {{ tLabel('export_csv', 'Export CSV') }}
          </v-btn>

          <v-btn
            size="small"
            variant="tonal"
            color="white"
            rounded="pill"
            class="text-none font-weight-bold px-4"
            :loading="analyticsLoading || filtersLoading"
            @click="forceRefresh"
          >
            <v-icon start size="16">mdi-refresh</v-icon>
            {{ tLabel('refresh', 'Refresh') }}
          </v-btn>
        </div>
      </div>
    </div>

    <!-- Filter Bar (AddCharge Pill Styling) -->
    <v-card class="wh-wap-card wh-wap-filter-card pa-4 pa-md-5 rounded-xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <!-- 1. Multi-select Article Types -->
        <v-col cols="12" md="6" lg="4">
          <v-autocomplete
            v-model="selectedArticleKeys"
            :items="articleOptions"
            item-title="display_name"
            item-value="key"
            :custom-filter="filterArticleOption"
            multiple
            chips
            closable-chips
            clearable
            density="compact"
            variant="outlined"
            rounded="pill"
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-fish"
            :label="tLabel('wh_select_articles', 'Select Article Types')"
            :loading="filtersLoading"
          >
            <template #chip="{ props: chipProps, item, index }">
              <v-chip
                v-if="index < 2"
                v-bind="chipProps"
                size="x-small"
                :color="tColor(item.raw?.stockable_type)"
                variant="tonal"
                class="font-weight-bold"
                closable
              >
                <v-icon start size="12">{{ tIcon(item.raw?.stockable_type) }}</v-icon>
                {{ resolveArticleName(item.raw) }}
              </v-chip>
              <span
                v-else-if="index === 2"
                class="text-caption font-weight-bold ml-1"
                style="color: #a21ee5;"
              >
                +{{ selectedArticleKeys.length - 2 }}
              </span>
            </template>

            <template #item="{ props: itemProps, item }">
              <v-list-item v-bind="itemProps" :title="undefined" rounded="lg" class="my-1">
                <template #prepend="{ isSelected }">
                  <v-checkbox-btn :model-value="isSelected" color="#a21ee5" density="compact" />
                  <v-icon size="16" :color="tColor(item.raw?.stockable_type)" class="mr-2">
                    {{ tIcon(item.raw?.stockable_type) }}
                  </v-icon>
                </template>
                <div class="d-flex align-center justify-space-between ga-2 flex-wrap">
                  <span class="text-body-2 font-weight-semibold">
                    {{ resolveArticleName(item.raw) }}
                  </span>
                  <div class="d-flex align-center ga-1">
                    <v-chip
                      size="x-small"
                      variant="tonal"
                      :color="tColor(item.raw?.stockable_type)"
                      class="font-weight-bold"
                    >
                      {{ articleSubLabel(item.raw) }}
                    </v-chip>
                    <v-chip
                      size="x-small"
                      variant="outlined"
                      color="#a21ee5"
                      class="font-weight-bold tabular-nums"
                    >
                      {{ formatInteger(item.raw?.activity_count || 0) }}
                    </v-chip>
                  </div>
                </div>
              </v-list-item>
            </template>
          </v-autocomplete>
        </v-col>

        <!-- 2. Multi-select Clients (with distinct client-color pills) -->
        <v-col cols="12" md="6" lg="4">
          <v-autocomplete
            v-model="selectedClientIds"
            :items="clientOptions"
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
            prepend-inner-icon="mdi-account-tie-outline"
            :label="tLabel('wh_select_clients', 'Select Clients')"
            :loading="filtersLoading"
          >
            <template #chip="{ props: chipProps, item, index }">
              <v-chip
                v-if="index < 3"
                v-bind="chipProps"
                size="x-small"
                :color="getClientColor(item.raw?.id ?? item.value)"
                variant="flat"
                class="font-weight-bold text-white"
                closable
              >
                {{ item.raw?.name || item.title }}
              </v-chip>
              <span
                v-else-if="index === 3"
                class="text-caption font-weight-bold ml-1"
                style="color: #a21ee5;"
              >
                +{{ selectedClientIds.length - 3 }}
              </span>
            </template>

            <template #item="{ props: itemProps, item }">
              <v-list-item v-bind="itemProps" :title="undefined" rounded="lg" class="my-1">
                <template #prepend="{ isSelected }">
                  <v-checkbox-btn
                    :model-value="isSelected"
                    :color="isSelected ? getClientColor(item.raw?.id) : '#a21ee5'"
                    density="compact"
                  />
                  <span
                    class="wh-client-dot mr-2"
                    :style="{ backgroundColor: getClientColor(item.raw?.id) }"
                  ></span>
                </template>
                <div class="d-flex align-center justify-space-between ga-2 flex-wrap">
                  <span class="text-body-2 font-weight-semibold">
                    {{ item.raw?.name || item.title }}
                  </span>
                  <v-chip
                    size="x-small"
                    variant="tonal"
                    color="#a21ee5"
                    class="font-weight-bold tabular-nums"
                  >
                    {{ formatInteger(item.raw?.activity_count || 0) }}
                  </v-chip>
                </div>
              </v-list-item>
            </template>
          </v-autocomplete>
        </v-col>

        <!-- 3. VCalendar Range Picker -->
        <v-col cols="12" md="12" lg="4">
          <v-menu
            v-model="dateMenuOpen"
            :close-on-content-click="false"
            location="bottom end"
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
                class="wh-wap-date-input cursor-pointer"
              >
                <template #append-inner>
                  <v-icon size="18" class="opacity-70">mdi-chevron-down</v-icon>
                </template>
              </v-text-field>
            </template>

            <v-card class="wh-calendar-popover pa-4 rounded-xl border bg-surface" elevation="10">
              <!-- Quick Range Presets -->
              <div class="d-flex align-center flex-wrap ga-2 mb-3">
                <v-chip
                  size="small"
                  :variant="activePreset === '30d' ? 'flat' : 'tonal'"
                  :color="activePreset === '30d' ? '#a21ee5' : undefined"
                  :class="['cursor-pointer font-weight-bold', { 'text-white': activePreset === '30d' }]"
                  @click="applyQuickPreset('30d')"
                >
                  {{ tLabel('last_30_days', 'Last 30 Days') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === 'month' ? 'flat' : 'tonal'"
                  :color="activePreset === 'month' ? '#a21ee5' : undefined"
                  :class="['cursor-pointer font-weight-bold', { 'text-white': activePreset === 'month' }]"
                  @click="applyQuickPreset('month')"
                >
                  {{ tLabel('this_month', 'This Month') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === 'this_year' ? 'flat' : 'tonal'"
                  :color="activePreset === 'this_year' ? '#a21ee5' : undefined"
                  :class="['cursor-pointer font-weight-bold', { 'text-white': activePreset === 'this_year' }]"
                  @click="applyQuickPreset('this_year')"
                >
                  {{ tLabel('wh_preset_this_year', 'This Year') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === '3y' ? 'flat' : 'tonal'"
                  :color="activePreset === '3y' ? '#a21ee5' : undefined"
                  :class="['cursor-pointer font-weight-bold', { 'text-white': activePreset === '3y' }]"
                  @click="applyQuickPreset('3y')"
                >
                  {{ tLabel('wh_preset_last_3_years', 'Last 3 Years') }}
                </v-chip>
                <v-chip
                  size="small"
                  :variant="activePreset === 'all_time' ? 'flat' : 'tonal'"
                  :color="activePreset === 'all_time' ? '#a21ee5' : undefined"
                  :class="['cursor-pointer font-weight-bold', { 'text-white': activePreset === 'all_time' }]"
                  @click="applyQuickPreset('all_time')"
                >
                  {{ tLabel('wh_preset_all_time', 'All Time') }}
                </v-chip>
              </div>

              <!-- VCalendar Range Picker -->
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
        </v-col>
      </v-row>

      <!-- Second Toolbar Row: Data Source Toggle + Quick Helpers -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-3 mt-3 pt-3 border-t">
        <SegmentedPillToggle
          v-model="dataSource"
          :items="dataSourceItems"
          color="#a21ee5"
          size="small"
        />

        <div class="d-flex align-center flex-wrap ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="#a21ee5"
            rounded="pill"
            class="text-none font-weight-bold"
            :disabled="!articleOptions.length && !clientOptions.length"
            @click="selectTopActive"
          >
            <v-icon start size="15">mdi-star-outline</v-icon>
            {{ tLabel('wh_select_top_active', 'Top Active') }}
          </v-btn>

          <v-btn
            size="small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="text-none font-weight-bold"
            :disabled="!selectedArticleKeys.length && !selectedClientIds.length"
            @click="clearSelection"
          >
            <v-icon start size="15">mdi-filter-off</v-icon>
            {{ tLabel('wh_clear_selection', 'Clear') }}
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
          {{ tLabel('retry', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- 4 KPI Summary Cards -->
    <v-row v-if="analyticsLoading && !hasLoadedOnce" dense>
      <v-col
        v-for="(accent, idx) in ['#00897B', '#a21ee5', '#E65100', '#9742f5']"
        :key="'wap-kpi-skel-' + idx"
        cols="12"
        sm="6"
        lg="3"
      >
        <v-card
          class="wh-wap-card rounded-xl border pa-4 pa-md-5 bg-surface h-100"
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
      <!-- KPI 1: Total Weight / Qty -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-wap-kpi-card wh-wap-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #00897B !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-wap-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('total_weight', 'Total Weight') }}
            </span>
            <div class="wh-wap-kpi-icon" style="background: rgba(0, 137, 123, 0.12); color: #00897B;">
              <v-icon size="18" color="#00897B">
                {{ dominantUnit === 'units' ? 'mdi-package-variant-closed' : 'mdi-weight-kilogram' }}
              </v-icon>
            </div>
          </div>
          <div class="wh-wap-kpi-value tabular-nums mt-3" style="color: #00897B;">
            {{ formatQtyByUnit(kpis.total_weight, dominantUnit) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ dateRangeDisplay }}
          </div>
        </v-card>
      </v-col>

      <!-- KPI 2: Total Value (Dh) -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-wap-kpi-card wh-wap-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #a21ee5 !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-wap-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('total_value', 'Total Value') }}
            </span>
            <div class="wh-wap-kpi-icon" style="background: rgba(162, 30, 229, 0.12); color: #a21ee5;">
              <v-icon size="18" color="#a21ee5">mdi-cash-multiple</v-icon>
            </div>
          </div>
          <div class="wh-wap-kpi-value tabular-nums mt-3" style="color: #a21ee5;">
            {{ formatCurrency(kpis.total_price) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ activeDataSourceLabel }}
          </div>
        </v-card>
      </v-col>

      <!-- KPI 3: Weighted Avg WAP -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-wap-kpi-card wh-wap-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #E65100 !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-wap-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('wh_period_weighted_wap', 'Period Weighted WAP') }}
            </span>
            <div class="wh-wap-kpi-icon" style="background: rgba(230, 81, 0, 0.12); color: #E65100;">
              <v-icon size="18" color="#E65100">mdi-chart-line</v-icon>
            </div>
          </div>
          <div class="wh-wap-kpi-value tabular-nums mt-3" style="color: #E65100;">
            {{ formatWapValue(kpis.overall_wap, dominantUnit) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ formatInteger(enrichedSeries.length) }} {{ tLabel('series', 'Series') }}
          </div>
        </v-card>
      </v-col>

      <!-- KPI 4: Selected Clients x Articles & Operations -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="wh-wap-kpi-card wh-wap-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0" style="border-top: 3px solid #9742f5 !important;">
          <div class="d-flex align-center justify-space-between ga-2">
            <span class="wh-wap-kpi-title text-caption text-uppercase font-weight-bold text-medium-emphasis">
              {{ tLabel('clients', 'Clients') }} &times; {{ tLabel('articles', 'Articles') }}
            </span>
            <div class="wh-wap-kpi-icon" style="background: rgba(151, 66, 245, 0.12); color: #9742f5;">
              <v-icon size="18" color="#9742f5">mdi-account-multiple-check-outline</v-icon>
            </div>
          </div>
          <div class="wh-wap-kpi-value tabular-nums mt-3" style="color: #9742f5;">
            {{ formatInteger(kpis.clients_count || selectedClientIds.length) }} &times; {{ formatInteger(kpis.articles_count || selectedArticleKeys.length) }}
          </div>
          <div class="text-caption font-weight-medium text-medium-emphasis tabular-nums mt-1">
            {{ formatInteger(kpis.operations_count) }} {{ tLabel('operations', 'Operations') }}
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Interactive Series Legend Matrix Card -->
    <v-card
      v-if="enrichedSeries.length > 0"
      class="wh-wap-card pa-4 rounded-xl border bg-surface"
      elevation="0"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3 pb-2 border-b">
        <div class="d-flex align-center flex-wrap ga-2">
          <v-chip size="x-small" variant="tonal" color="#a21ee5" class="font-weight-bold">
            <v-icon start size="13">mdi-palette-outline</v-icon>
            {{ tLabel('wh_legend_color_client', 'Color = Client') }}
          </v-chip>
          <v-chip size="x-small" variant="tonal" color="#00897B" class="font-weight-bold">
            <v-icon start size="13">mdi-chart-line-variant</v-icon>
            {{ tLabel('wh_legend_style_article', 'Line Style = Article') }}
          </v-chip>

          <!-- Article Line Style Guide -->
          <div class="d-flex align-center flex-wrap ga-2 ml-2">
            <span
              v-for="artLegend in articleStyleLegend"
              :key="artLegend.article_key"
              class="wh-style-guide-pill d-inline-flex align-center ga-2 text-caption"
            >
              <svg width="24" height="10" viewBox="0 0 24 10" aria-hidden="true">
                <line
                  x1="1"
                  y1="5"
                  x2="23"
                  y2="5"
                  stroke="currentColor"
                  stroke-width="2.5"
                  stroke-linecap="round"
                  :stroke-dasharray="artLegend.svgDash || undefined"
                />
              </svg>
              <span class="font-weight-semibold">{{ artLegend.article_name }}</span>
              <span class="text-medium-emphasis">({{ artLegend.dashLabel }})</span>
            </span>
          </div>
        </div>

        <v-btn
          v-if="spotlightSeriesKey"
          size="x-small"
          variant="flat"
          color="#a21ee5"
          rounded="pill"
          class="text-none text-white font-weight-bold px-3"
          @click="spotlightSeriesKey = null"
        >
          <v-icon start size="13">mdi-eye-outline</v-icon>
          {{ tLabel('wh_show_all_series', 'Show All Series') }}
        </v-btn>
      </div>

      <!-- Clickable Client x Article Chips -->
      <div class="d-flex align-center flex-wrap ga-2">
        <button
          v-for="s in enrichedSeries"
          :key="s.series_key"
          type="button"
          class="wh-series-chip"
          :class="{
            'wh-series-chip--active': spotlightSeriesKey === s.series_key,
            'wh-series-chip--dimmed': Boolean(spotlightSeriesKey && spotlightSeriesKey !== s.series_key),
          }"
          :style="{
            '--series-color': s.color,
          }"
          @click="toggleSpotlight(s.series_key)"
        >
          <svg width="26" height="10" viewBox="0 0 26 10" aria-hidden="true" class="flex-shrink-0">
            <line
              x1="1"
              y1="5"
              x2="25"
              y2="5"
              :stroke="s.color"
              stroke-width="2.6"
              stroke-linecap="round"
              :stroke-dasharray="s.svgDash || undefined"
            />
            <circle cx="13" cy="5" r="3" :fill="s.color" />
          </svg>
          <span class="font-weight-bold" :style="{ color: s.color }">{{ s.client_name }}</span>
          <span class="opacity-60">&bull;</span>
          <span class="font-weight-medium">{{ s.article_name }}</span>
          <v-chip
            v-if="spotlightSeriesKey === s.series_key"
            size="x-small"
            color="#a21ee5"
            variant="flat"
            class="text-white font-weight-bold ml-1"
          >
            {{ tLabel('wh_isolated_series', 'Spotlight') }}
          </v-chip>
        </button>
      </div>
    </v-card>

    <!-- 2 Synchronized Multi-Series ApexCharts -->
    <v-row dense>
      <!-- Chart 1: Client x Article WAP Over Time -->
      <v-col cols="12" lg="6">
        <v-card class="wh-wap-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <v-icon size="20" color="#a21ee5">mdi-chart-timeline-variant</v-icon>
              <span class="text-subtitle-2 font-weight-bold">
                {{ tLabel('wh_chart_wap_by_client_article', 'WAP Comparison by Client & Article') }}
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
                {{ currency }}/{{ dominantUnitShort }}
              </v-chip>
              <v-progress-circular v-if="analyticsLoading" indeterminate size="16" width="2" color="#a21ee5" />
            </div>
          </div>

          <v-skeleton-loader v-if="analyticsLoading && !hasLoadedOnce" type="image" height="340" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
          <div v-else-if="!hasChartData" class="wh-chart-empty d-flex flex-column align-center justify-center text-center text-medium-emphasis pa-4">
            <v-icon size="42" color="#a21ee5" class="mb-2" style="opacity: 0.45;">mdi-chart-line</v-icon>
            <div class="text-body-2 font-weight-bold">{{ tLabel('wh_no_wap_data_title', 'No matching WAP data') }}</div>
            <div class="text-caption mt-1" style="max-width: 340px;">
              {{ tLabel('wh_no_wap_data_desc', 'Select at least one article and one client, or widen the VCalendar date range.') }}
            </div>
          </div>
          <Suspense v-else>
            <LazyApexChart
              :key="'wap-chart-' + granularity + '-' + displayedSeries.length + '-' + (spotlightSeriesKey || 'all') + '-' + (isDark ? 'dark' : 'light')"
              type="line"
              height="340"
              :options="wapChartOptions"
              :series="wapChartSeries"
            />
            <template #fallback>
              <v-skeleton-loader type="image" height="340" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
            </template>
          </Suspense>
        </v-card>
      </v-col>

      <!-- Chart 2: Weight / Total Price by Client x Article Over Time -->
      <v-col cols="12" lg="6">
        <v-card class="wh-wap-card pa-4 pa-md-5 rounded-xl border bg-surface h-100" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <v-icon size="20" color="#a21ee5">mdi-chart-areaspline</v-icon>
              <span class="text-subtitle-2 font-weight-bold">
                {{ tLabel('wh_chart_volume_value_over_time', 'Weight & Revenue by Client & Article') }}
              </span>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <SegmentedPillToggle
                v-model="volumeMetric"
                :items="volumeMetricItems"
                color="#a21ee5"
                size="x-small"
              />
              <SegmentedPillToggle
                :model-value="granularity"
                :items="chartGranularityItems"
                color="#a21ee5"
                size="x-small"
                @update:model-value="onGranularityChange"
              />
              <v-chip size="x-small" variant="tonal" color="#00897B" class="font-weight-bold">
                {{ volumeMetric === 'total_price' ? currency : dominantUnitShort }}
              </v-chip>
              <v-progress-circular v-if="analyticsLoading" indeterminate size="16" width="2" color="#a21ee5" />
            </div>
          </div>

          <v-skeleton-loader v-if="analyticsLoading && !hasLoadedOnce" type="image" height="340" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
          <div v-else-if="!hasChartData" class="wh-chart-empty d-flex flex-column align-center justify-center text-center text-medium-emphasis pa-4">
            <v-icon size="42" color="#00897B" class="mb-2" style="opacity: 0.45;">mdi-cash-clock</v-icon>
            <div class="text-body-2 font-weight-bold">{{ tLabel('wh_no_wap_data_title', 'No matching WAP data') }}</div>
            <div class="text-caption mt-1" style="max-width: 340px;">
              {{ tLabel('wh_no_wap_data_desc', 'Select at least one article and one client, or widen the VCalendar date range.') }}
            </div>
          </div>
          <Suspense v-else>
            <LazyApexChart
              :key="'volume-chart-' + granularity + '-' + volumeMetric + '-' + displayedSeries.length + '-' + (spotlightSeriesKey || 'all') + '-' + (isDark ? 'dark' : 'light')"
              type="line"
              height="340"
              :options="volumeChartOptions"
              :series="volumeChartSeries"
            />
            <template #fallback>
              <v-skeleton-loader type="image" height="340" class="rounded-xl app-skel-transparent wh-skel-chart-img" />
            </template>
          </Suspense>
        </v-card>
      </v-col>
    </v-row>

    <!-- Client x Article Statistics Data Table -->
    <v-card :class="['wh-wap-card rounded-xl border bg-surface overflow-hidden', 'density-' + tableDensity]" elevation="0">
      <!-- Table Toolbar: Title + Density Toggle + Search -->
      <div class="pa-4 d-flex align-center justify-space-between flex-wrap ga-3 border-b">
        <div class="d-flex align-center flex-wrap ga-2">
          <v-icon size="20" color="#a21ee5">mdi-table-large</v-icon>
          <span class="text-subtitle-1 font-weight-bold">
            {{ tLabel('wh_client_article_breakdown', 'Client × Article Statistics') }}
          </span>
          <v-chip size="small" variant="tonal" color="#a21ee5" class="font-weight-bold tabular-nums">
            {{ formatInteger(filteredRows.length) }} / {{ formatInteger(summaryRows.length) }} {{ $t('records') }}
          </v-chip>
          <v-chip
            v-if="isWorkerBusy"
            size="x-small"
            variant="tonal"
            color="#a21ee5"
            class="font-weight-bold"
          >
            <v-progress-circular indeterminate size="10" width="2" color="#a21ee5" class="mr-1" />
            {{ $t('wh_worker_processing') }}
          </v-chip>
        </div>

        <div class="d-flex align-center flex-wrap ga-2">
          <v-btn
            v-if="activeFilterCount > 0"
            size="small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="clearAllFilters"
          >
            <v-icon start size="15">mdi-filter-off</v-icon>
            {{ $t('clear_filters') }}
          </v-btn>
          <!-- Display Density Toggle (3-mode .erp-dt-density-group) -->
          <div class="erp-dt-density-group" role="group" :aria-label="$t('density_toggle')">
            <v-btn
              size="x-small"
              icon
              :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
              :color="tableDensity === 'comfortable' ? '#a21ee5' : 'grey'"
              :class="{ 'text-white': tableDensity === 'comfortable' }"
              :title="$t('density_comfortable')"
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
              :title="$t('density_compact')"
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
              :title="$t('density_dense')"
              @click="setTableDensity('dense')"
            >
              <v-icon size="15">mdi-view-sequential-outline</v-icon>
            </v-btn>
          </div>

          <div class="wh-wap-search-wrap">
            <v-text-field
              v-model="tableSearch"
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
        </div>
      </div>

      <!-- Active Filter Chips & Multi-Sort Strip -->
      <div
        v-if="activeFilterCount > 0 || colSorts.length > 0"
        class="wh-wap-filter-strip px-4 py-2 border-b d-flex align-center flex-wrap ga-2"
      >
        <template v-if="activeFilterCount > 0">
          <span class="text-caption font-weight-bold d-flex align-center ga-1" style="color: #a21ee5;">
            <v-icon size="14" color="#a21ee5">mdi-filter-variant</v-icon>
            {{ $t('active_filters') }}:
          </span>
          <v-chip
            v-for="chip in activeFilterChips"
            :key="'wap-filter-' + chip.key"
            size="x-small"
            rounded="lg"
            color="#a21ee5"
            variant="tonal"
            closable
            class="font-weight-medium"
            @click:close="clearFilter(chip.key)"
          >
            <strong class="mr-1">{{ chip.title }}:</strong>
            <span>{{ chip.values.slice(0, 2).join(', ') }}{{ chip.count > 2 ? ' +' + (chip.count - 2) : '' }}</span>
          </v-chip>
          <v-btn
            size="x-small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="clearAllFilters"
          >
            <v-icon start size="13">mdi-filter-off</v-icon>
            {{ $t('clear_filters') }}
          </v-btn>
        </template>

        <template v-if="colSorts.length > 0">
          <span class="text-caption font-weight-bold d-flex align-center ga-1 ml-1" style="color: #a21ee5;">
            <v-icon size="14" color="#a21ee5">mdi-sort</v-icon>
            {{ $t('sorted_by') }}:
          </span>
          <v-chip
            v-for="(s, sIdx) in colSorts"
            :key="'wap-sort-' + s.key"
            size="x-small"
            rounded="lg"
            color="#a21ee5"
            variant="flat"
            closable
            class="text-white font-weight-medium cursor-pointer"
            @click="toggleSort(s.key, { shiftKey: true })"
            @click:close="removeSort(s.key)"
          >
            <span class="font-weight-bold mr-1">{{ sIdx + 1 }}.</span>
            <span>{{ getWapColTitle(s.key) }}</span>
            <v-icon end size="12">{{ s.dir === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down' }}</v-icon>
          </v-chip>
          <v-btn
            size="x-small"
            variant="text"
            color="error"
            class="text-none font-weight-medium"
            @click="clearSorts"
          >
            {{ $t('clear_sorts') }}
          </v-btn>
        </template>
      </div>

      <!-- Table Scroll Wrapper -->
      <div class="wh-wap-table-wrap" :class="{ 'wh-wap-table-wrap--dark': isDark }">
        <v-progress-linear v-if="isWorkerBusy" indeterminate color="#a21ee5" height="2" />
        <table class="wh-wap-table">
          <thead>
            <tr>
              <th class="text-left">{{ tLabel('series', 'Series') }}</th>
              <th
                v-for="col in wapFilterColumns"
                :key="col.key"
                :class="col.align === 'right' ? 'text-right' : 'text-left'"
              >
                <div
                  class="wh-wap-th-inner"
                  :class="col.align === 'right' ? 'justify-end' : 'justify-start'"
                >
                  <span
                    class="wh-wap-th-title"
                    :title="$t('multi_sort_hint')"
                    @click="toggleSort(col.key, $event)"
                  >
                    {{ col.title }}
                  </span>
                  <v-btn
                    v-if="getSortDir(col.key)"
                    icon
                    variant="text"
                    size="16"
                    class="wh-wap-sort-btn"
                    :title="getSortDir(col.key) === 'asc' ? 'ASC' : 'DESC'"
                    @click.stop="toggleSort(col.key, { shiftKey: true })"
                  >
                    <v-icon size="12" color="#a21ee5">
                      {{ getSortDir(col.key) === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down' }}
                    </v-icon>
                  </v-btn>
                  <span
                    v-if="getSortIdx(col.key) && colSorts.length > 1"
                    class="sort-badge"
                  >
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
            <template v-if="analyticsLoading && !hasLoadedOnce">
              <tr v-for="r in 5" :key="'wap-dt-skel-' + r" class="app-skeleton-table-row">
                <td
                  v-for="c in 9"
                  :key="'wap-dt-skel-' + r + '-' + c"
                  :class="c === 9 ? 'text-center' : (c >= 4 && c <= 8 ? 'text-right' : 'text-left')"
                >
                  <v-skeleton-loader
                    :type="c === 1 || c === 2 || c === 6 || c === 8 ? 'chip' : (c === 9 ? 'avatar' : 'text')"
                    :width="c === 9 ? 24 : (c === 1 ? 56 : (c === 2 ? 96 : (c === 3 ? 132 : (c === 6 ? 88 : (c === 8 ? 58 : 76)))))"
                    :height="c === 9 ? 24 : (c === 1 || c === 2 || c === 6 || c === 8 ? 20 : 12)"
                    :class="[
                      'app-skel-cell',
                      c === 9 ? 'mx-auto' : (c >= 4 && c <= 8 ? 'ml-auto' : '')
                    ]"
                  />
                </td>
              </tr>
            </template>

            <!-- Empty State -->
            <tr v-else-if="!filteredRows.length">
              <td colspan="9" class="text-center py-10 text-medium-emphasis">
                <div class="d-flex flex-column align-center justify-center ga-2">
                  <v-icon size="38" color="#a21ee5" style="opacity: 0.45;">mdi-database-search-outline</v-icon>
                  <span class="text-body-2 font-weight-bold">{{ tLabel('wh_no_wap_data_title', 'No matching WAP data') }}</span>
                  <span class="text-caption">{{ tLabel('wh_no_wap_data_desc', 'Select at least one article and one client, or widen the VCalendar date range.') }}</span>
                  <v-btn
                    v-if="activeFilterCount > 0 || tableSearch"
                    size="x-small"
                    variant="tonal"
                    color="warning"
                    rounded="pill"
                    class="text-none font-weight-bold mt-1"
                    @click="clearTableFiltersAndSearch"
                  >
                    <v-icon start size="13">mdi-filter-off</v-icon>
                    {{ $t('clear_filters') }}
                  </v-btn>
                </div>
              </td>
            </tr>

            <!-- Summary Rows -->
            <tr
              v-for="row in filteredRows"
              v-else
              :key="row.series_key"
              class="wh-wap-table-row"
              :class="{ 'wh-wap-table-row--spotlight': spotlightSeriesKey === row.series_key }"
            >
              <!-- Series Badge -->
              <td class="text-left text-no-wrap">
                <button
                  type="button"
                  class="wh-table-series-btn"
                  :title="tLabel('wh_isolated_series', 'Spotlight')"
                  @click="toggleSpotlight(row.series_key)"
                >
                  <span class="wh-client-dot" :style="{ backgroundColor: row.color }"></span>
                  <svg width="24" height="10" viewBox="0 0 24 10" aria-hidden="true">
                    <line
                      x1="1"
                      y1="5"
                      x2="23"
                      y2="5"
                      :stroke="row.color"
                      stroke-width="2.5"
                      stroke-linecap="round"
                      :stroke-dasharray="row.svgDash || undefined"
                    />
                  </svg>
                </button>
              </td>

              <!-- Client Name -->
              <td class="text-left font-weight-semibold">
                <span class="d-inline-flex align-center ga-2">
                  <v-chip
                    size="x-small"
                    :color="row.color"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ row.client_name }}
                  </v-chip>
                </span>
              </td>

              <!-- Article Type (+ Category Badge) -->
              <td class="text-left">
                <div class="d-flex align-center ga-2 flex-wrap">
                  <v-icon size="16" :color="tColor(row.stockable_type)">
                    {{ tIcon(row.stockable_type) }}
                  </v-icon>
                  <span class="font-weight-semibold">{{ row.display_article_name }}</span>
                  <v-chip
                    size="x-small"
                    variant="tonal"
                    :color="tColor(row.stockable_type)"
                    class="font-weight-bold"
                  >
                    {{ articleTypeLabel(row.stockable_type) }}
                  </v-chip>
                </div>
              </td>

              <!-- Total Weight / Qty -->
              <td class="text-right font-weight-bold tabular-nums text-no-wrap" style="color: #00897B;">
                {{ formatQtyByUnit(row.total_weight, row.unit) }}
              </td>

              <!-- Total Price -->
              <td class="text-right font-weight-bold tabular-nums text-no-wrap">
                {{ formatCurrency(row.total_price) }}
              </td>

              <!-- Weighted Avg WAP (Clickable pill opening WarehouseArticleWapChartDialog) -->
              <td class="text-right text-no-wrap">
                <v-tooltip :text="tLabel('wh_click_wap_chart_tooltip', 'View WAP price history over time')" location="top">
                  <template #activator="{ props: tipProps }">
                    <button
                      v-bind="tipProps"
                      type="button"
                      class="wh-wap-trend-btn tabular-nums"
                      @click.stop="openArticleWapChart(row)"
                    >
                      <v-icon size="13" color="#a21ee5">mdi-chart-line</v-icon>
                      <span>{{ formatWapValue(row.wap, row.unit) }}</span>
                    </button>
                  </template>
                </v-tooltip>
              </td>

              <!-- Min - Max WAP -->
              <td class="text-right tabular-nums text-no-wrap text-medium-emphasis">
                <template v-if="row.min_wap !== null && row.max_wap !== null">
                  {{ formatNumber(row.min_wap, 2) }} – {{ formatNumber(row.max_wap, 2) }}
                  <span class="text-caption">{{ currency }}</span>
                </template>
                <span v-else>-</span>
              </td>

              <!-- Operations Count -->
              <td class="text-right text-no-wrap">
                <div class="d-inline-flex align-center justify-end ga-1">
                  <v-chip size="x-small" variant="tonal" color="#a21ee5" class="font-weight-bold tabular-nums">
                    {{ formatInteger(row.operations_count) }}
                  </v-chip>
                  <span v-if="row.shippings_ops || row.custody_ops" class="text-caption text-medium-emphasis tabular-nums">
                    ({{ formatInteger(row.shippings_ops || 0) }} / {{ formatInteger(row.custody_ops || 0) }})
                  </span>
                </div>
              </td>

              <!-- Actions -->
              <td class="text-center text-no-wrap">
                <v-tooltip :text="tLabel('wh_click_wap_chart_tooltip', 'View WAP price history over time')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="x-small"
                      variant="tonal"
                      color="#a21ee5"
                      rounded="pill"
                      @click.stop="openArticleWapChart(row)"
                    >
                      <v-icon size="15">mdi-chart-timeline-variant</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </td>
            </tr>
          </tbody>

          <!-- Sticky .erp-tfoot Grand Totals Footer -->
          <tfoot v-if="filteredRows.length > 0" class="erp-tfoot erp-tfoot--storage-invoice">
            <tr>
              <td colspan="3" class="text-left">
                <div class="d-inline-flex align-center ga-2">
                  <span class="erp-tfoot-sigma-badge">&Sigma;</span>
                  <div class="erp-tfoot-summary-tag">
                    <span class="erp-tfoot-summary-tag__label">{{ tLabel('total', 'TOTAL') }}</span>
                    <span class="erp-tfoot-summary-tag__count">{{ formatInteger(filteredRows.length) }}</span>
                  </div>
                </div>
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                  <span class="erp-tfoot-metric__val">{{ formatNumber(tableTotals.total_weight, tableTotals.unit === 'units' ? 0 : 2) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ unitDisplayLabel(tableTotals.unit) }}</span>
                </div>
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--money">
                  <span class="erp-tfoot-metric__val">{{ formatCurrency(tableTotals.total_price) }}</span>
                </div>
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                  <span class="erp-tfoot-metric__val">{{ formatNumber(tableTotals.weighted_wap, 2) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ currency }}/{{ unitShortLabel(tableTotals.unit) }}</span>
                </div>
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                  <span class="erp-tfoot-metric__val">
                    <template v-if="tableTotals.min_wap !== null && tableTotals.max_wap !== null">
                      {{ formatNumber(tableTotals.min_wap, 2) }} – {{ formatNumber(tableTotals.max_wap, 2) }}
                    </template>
                    <template v-else>-</template>
                  </span>
                </div>
              </td>
              <td class="text-right">
                <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                  <span class="erp-tfoot-metric__sig">&Sigma;</span>
                  <span class="erp-tfoot-metric__val">{{ formatInteger(tableTotals.operations_count) }}</span>
                </div>
              </td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </v-card>

    <!-- Article WAP History Over Time Dialog -->
    <WarehouseArticleWapChartDialog
      v-if="wapChartDialogMounted"
      v-model="wapChartDialogOpen"
      :article="activeWapChartArticle"
      scope="all"
      :filters="wapChartDialogFilters"
      :refresh-version="wapRefreshVersion"
    />

    <!-- Rule 5: Real-Time Summary Snackbar with Countdown Progress Bar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      location="bottom right"
      :color="summarySnackbar.color || '#a21ee5'"
      :timeout="-1"
      elevation="12"
      rounded="xl"
      min-width="320"
      max-width="440"
      class="wh-summary-snackbar"
    >
      <div class="d-flex align-center ga-3">
        <v-avatar size="36" color="white" variant="tonal" rounded="lg">
          <v-icon size="20" color="white">{{ summarySnackbar.icon }}</v-icon>
        </v-avatar>
        <div class="flex-grow-1 min-w-0">
          <div class="font-weight-bold text-body-2 text-white">{{ summarySnackbar.title }}</div>
          <div class="text-caption text-white mt-1" style="opacity: 0.92;">{{ summarySnackbar.message }}</div>
        </div>
        <v-btn icon size="x-small" variant="text" color="white" @click="closeSummarySnackbar">
          <v-icon size="16">mdi-close</v-icon>
        </v-btn>
      </div>
      <v-progress-linear
        :model-value="snackbarProgress"
        color="white"
        height="3"
        class="mt-2 rounded"
      />
    </v-snackbar>
  </v-card>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onActivated, onBeforeUnmount, defineAsyncComponent } from 'vue';
import axios from 'axios';
import moment from 'moment';
import { useDisplay } from 'vuetify';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import mitt from '@/plugins/mitt';
import { useWarehouse } from '@/stores/Warehouse';
import { useClient } from '@/stores/Client';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';
import { useWarehouseWorkerTable } from '../composables/useWarehouseWorkerTable';

defineOptions({ name: 'WarehouseWapAnalytics' });

const LazyApexChart = defineAsyncComponent(() => import('vue3-apexcharts'));
const WarehouseArticleWapChartDialog = defineAsyncComponent(() =>
  import('../hub/WarehouseArticleWapChartDialog.vue')
);

const CLIENT_PALETTE = [
  '#a21ee5',
  '#00897B',
  '#E65100',
  '#2563EB',
  '#DB2777',
  '#D97706',
  '#0891B2',
  '#65A30D',
  '#7C3AED',
  '#DC2626',
];
const ARTICLE_DASH_PATTERNS = [0, 7, 2, 12];
const CLIENT_MARKER_SHAPES = ['circle', 'square', 'triangle', 'diamond'];
const DENSITY_STORAGE_KEY = 'wh_wap_analytics_density';
const VALID_DENSITIES = new Set(['comfortable', 'compact', 'dense']);

const WAP_SYNC_MODELS = new Set([
  'Warehouse',
  'WarehouseBalance',
  'WarehouseBalanceOperation',
  'FishTypeWap',
  'FishType',
  'GuanoType',
  'PackageType',
  'Shipping',
  'DetailShipping',
  'Client',
]);

const { smAndUp } = useDisplay();
const warehouseStore = useWarehouse();
const clientStore = useClient();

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
  tColor,
  articleTypeLabel,
  exportRowsToCsv,
} = useWarehouseFormatters();

const langShort = computed(() => main.lang?.short || locale.value || 'en');

// Date Range State (Default: This Year + Monthly granularity)
function computePresetDates(preset) {
  const end = moment();
  let start = moment().startOf('year');
  if (preset === '30d') {
    start = moment().subtract(29, 'days');
  } else if (preset === 'month') {
    start = moment().startOf('month');
  } else if (preset === 'this_year') {
    start = end.month() < 2
      ? moment().subtract(12, 'months').startOf('month')
      : moment().startOf('year');
  } else if (preset === '3y') {
    start = moment().subtract(2, 'years').startOf('year');
  } else if (preset === 'all_time') {
    start = moment('2020-01-01', 'YYYY-MM-DD');
  }
  return {
    startStr: start.format('YYYY-MM-DD'),
    endStr: end.format('YYYY-MM-DD'),
    startDate: start.toDate(),
    endDate: end.toDate(),
  };
}

const initialDates = computePresetDates('this_year');
const dateStart = ref(initialDates.startStr);
const dateEnd = ref(initialDates.endStr);
const activePreset = ref('this_year');
const dateMenuOpen = ref(false);
const dateRangeModel = ref({
  start: initialDates.startDate,
  end: initialDates.endDate,
});

// Filters & Controls State
const rawArticles = ref([]);
const rawClients = ref([]);
const defaultArticleKeys = ref([]);
const defaultClientIds = ref([]);
const selectedArticleKeys = ref([]);
const selectedClientIds = ref([]);
const dataSource = ref('all');
const granularity = ref('monthly');
const volumeMetric = ref('weight');
const spotlightSeriesKey = ref(null);
const tableSearch = ref('');

// Density State (persisted in localStorage)
function loadSavedDensity() {
  try {
    const saved = localStorage.getItem(DENSITY_STORAGE_KEY);
    return VALID_DENSITIES.has(saved) ? saved : 'compact';
  } catch {
    return 'compact';
  }
}
const tableDensity = ref(loadSavedDensity());
function setTableDensity(mode) {
  if (!VALID_DENSITIES.has(mode)) return;
  tableDensity.value = mode;
  try {
    localStorage.setItem(DENSITY_STORAGE_KEY, mode);
  } catch {
    // ignore storage errors
  }
}

// Fetch & Cache State
const filtersLoading = ref(false);
const analyticsLoading = ref(false);
const hasLoadedOnce = ref(false);
const loadError = ref('');
const analyticsPayload = ref(null);
const analyticsCache = new Map();
const wapRefreshVersion = ref(0);
const wsStale = ref(false);

let activeAnalyticsController = null;
let activeFiltersController = null;
let fetchDebounceTimer = null;
let wsCoalesceTimer = null;
let suppressNextHubVersionWatch = false;

// Article WAP Chart Dialog State
const wapChartDialogMounted = ref(false);
const wapChartDialogOpen = ref(false);
const activeWapChartArticle = ref(null);
const activeWapChartClientId = ref(null);

const wapChartDialogFilters = computed(() => ({
  client_id: activeWapChartClientId.value || null,
  date_start: dateStart.value,
  date_end: dateEnd.value,
}));

// Rule 5 Summary Snackbar State
const summarySnackbar = reactive({
  show: false,
  title: '',
  message: '',
  color: '#a21ee5',
  icon: 'mdi-sync',
});
const snackbarProgress = ref(100);
let snackbarInterval = null;

function closeSummarySnackbar() {
  if (snackbarInterval) {
    clearInterval(snackbarInterval);
    snackbarInterval = null;
  }
  summarySnackbar.show = false;
}

function triggerSummarySnackbar({
  title,
  message,
  color = '#a21ee5',
  icon = 'mdi-sync',
}) {
  if (snackbarInterval) {
    clearInterval(snackbarInterval);
    snackbarInterval = null;
  }
  summarySnackbar.title = title || '';
  summarySnackbar.message = message || '';
  summarySnackbar.color = color || '#a21ee5';
  summarySnackbar.icon = icon || 'mdi-sync';
  summarySnackbar.show = true;
  snackbarProgress.value = 100;

  const step = 100 / 80;
  snackbarInterval = setInterval(() => {
    snackbarProgress.value = Math.max(0, snackbarProgress.value - step);
    if (snackbarProgress.value <= 0) {
      closeSummarySnackbar();
    }
  }, 100);
}

// SegmentedPillToggle Items
const chartGranularityItems = computed(() => [
  { value: 'daily', label: tLabel('wh_granularity_days', 'Days') },
  { value: 'monthly', label: tLabel('wh_granularity_months', 'Months') },
  { value: 'yearly', label: tLabel('wh_granularity_years', 'Years') },
]);

const dataSourceItems = computed(() => [
  { value: 'all', label: tLabel('wh_source_all_client', 'All Client Activity'), icon: 'mdi-layers-outline' },
  { value: 'shippings', label: tLabel('wh_source_shippings', 'Sales / Shippings'), icon: 'mdi-truck-fast-outline' },
  { value: 'client_warehouses', label: tLabel('wh_source_custody', 'Client Custody Stock'), icon: 'mdi-warehouse' },
]);

const volumeMetricItems = computed(() => [
  { value: 'weight', label: tLabel('wh_metric_weight', 'Weight') },
  { value: 'total_price', label: tLabel('wh_metric_total_price', 'Total Price') },
]);

// Locale-Aware Article Helpers
function resolveArticleName(item) {
  if (!item) return '-';
  const lang = String(langShort.value || 'en').toLowerCase();
  if (lang.startsWith('fr')) {
    return item.name_fr || item.name || item.article_name || `#${item.id || ''}`;
  }
  if (lang.startsWith('es')) {
    return item.name_es || item.name || item.article_name || `#${item.id || ''}`;
  }
  return item.name_en || item.name || item.article_name || `#${item.id || ''}`;
}

function articleSubLabel(item) {
  if (!item) return '';
  const parts = [];
  if (item.family_name) parts.push(item.family_name);
  if (item.process) parts.push(item.process);
  if (parts.length > 0) return parts.join(' • ');
  return articleTypeLabel(item.stockable_type);
}

const articleOptions = computed(() =>
  (Array.isArray(rawArticles.value) ? rawArticles.value : []).map((a) => ({
    ...a,
    display_name: resolveArticleName(a),
  }))
);

const articleMapByKey = computed(() => {
  const map = new Map();
  articleOptions.value.forEach((a) => {
    if (a?.key) map.set(a.key, a);
  });
  return map;
});

function filterArticleOption(itemTitle, queryText, item) {
  const q = String(queryText || '').trim().toLowerCase();
  if (!q) return true;
  const raw = item?.raw || {};
  const haystack = [
    raw.name,
    raw.name_en,
    raw.name_fr,
    raw.name_es,
    raw.family_name,
    raw.process,
    raw.stockable_type,
    articleTypeLabel(raw.stockable_type),
    itemTitle,
  ]
    .filter(Boolean)
    .join(' ')
    .toLowerCase();
  return haystack.includes(q);
}

const clientOptions = computed(() =>
  (Array.isArray(rawClients.value) ? rawClients.value : []).map((c) => ({
    ...c,
    id: Number(c.id),
  }))
);

// Visual Distinction System: Client Color + Article Dash Pattern + Client Marker Shape
const clientColorMap = computed(() => {
  const map = new Map();
  const ids = Array.isArray(selectedClientIds.value) ? selectedClientIds.value : [];
  ids.forEach((cid, idx) => {
    const numId = Number(cid);
    if (Number.isFinite(numId) && !map.has(numId)) {
      map.set(numId, CLIENT_PALETTE[idx % CLIENT_PALETTE.length]);
    }
  });
  return map;
});

function getClientColor(clientId) {
  const numId = Number(clientId);
  if (clientColorMap.value.has(numId)) {
    return clientColorMap.value.get(numId);
  }
  const idx = Math.abs(Number.isFinite(numId) ? numId : 0) % CLIENT_PALETTE.length;
  return CLIENT_PALETTE[idx];
}

function getClientMarkerShape(clientId) {
  const ids = Array.isArray(selectedClientIds.value) ? selectedClientIds.value : [];
  const idx = ids.findIndex((id) => Number(id) === Number(clientId));
  const safeIdx = idx >= 0 ? idx : Math.abs(Number(clientId) || 0);
  return CLIENT_MARKER_SHAPES[safeIdx % CLIENT_MARKER_SHAPES.length];
}

const articleDashMap = computed(() => {
  const map = new Map();
  const keys = Array.isArray(selectedArticleKeys.value) ? selectedArticleKeys.value : [];
  keys.forEach((key, idx) => {
    if (key && !map.has(key)) {
      map.set(key, ARTICLE_DASH_PATTERNS[idx % ARTICLE_DASH_PATTERNS.length]);
    }
  });
  return map;
});

function getArticleDash(articleKey) {
  if (articleDashMap.value.has(articleKey)) {
    return articleDashMap.value.get(articleKey);
  }
  return 0;
}

function getDashMeta(dashVal) {
  if (dashVal === 7) return { svgDash: '6 4', label: tLabel('wh_line_dashed', 'Dashed') };
  if (dashVal === 2) return { svgDash: '2 3', label: tLabel('wh_line_dotted', 'Dotted') };
  if (dashVal === 12) return { svgDash: '10 4', label: tLabel('wh_line_long_dash', 'Long Dash') };
  return { svgDash: '', label: tLabel('wh_line_solid', 'Solid') };
}

// Display Formatting Helpers
const dateRangeDisplay = computed(() => `${formatDate(dateStart.value)} → ${formatDate(dateEnd.value)}`);

const activeDataSourceLabel = computed(() => {
  const found = dataSourceItems.value.find((i) => i.value === dataSource.value);
  return found ? found.label : '';
});

function unitShortLabel(unit) {
  if (unit === 'units') return tLabel('wh_units_label', 'Units');
  return unit || 'Kg';
}

function unitDisplayLabel(unit) {
  if (unit === 'units') return tLabel('wh_units_label', 'Units');
  return unit || 'Kg';
}

function formatQtyByUnit(val, unit = 'Kg') {
  const decimals = unit === 'units' ? 0 : 2;
  return `${formatNumber(val, decimals)} ${unitDisplayLabel(unit)}`;
}

function formatWapValue(val, unit = 'Kg') {
  if (val === null || val === undefined || !Number.isFinite(Number(val))) return '-';
  return `${formatNumber(val, 2)} ${currency.value}/${unitShortLabel(unit)}`;
}

function escHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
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

// Normalized Backend Payload Computeds
const buckets = computed(() =>
  Array.isArray(analyticsPayload.value?.buckets) ? analyticsPayload.value.buckets : []
);

const bucketCategories = computed(() =>
  buckets.value.map((b) => formatBucketLabel(b))
);

const kpis = computed(() => {
  const k = analyticsPayload.value?.kpis || {};
  return {
    total_weight: Number(k.total_weight || 0),
    total_price: Number(k.total_price || 0),
    overall_wap: Number(k.overall_wap || 0),
    clients_count: Number(k.clients_count || 0),
    articles_count: Number(k.articles_count || 0),
    operations_count: Number(k.operations_count || 0),
  };
});

const enrichedSeries = computed(() => {
  const raw = Array.isArray(analyticsPayload.value?.series) ? analyticsPayload.value.series : [];
  return raw.map((s) => {
    const color = getClientColor(s.client_id);
    const dashArray = getArticleDash(s.article_key);
    const dashMeta = getDashMeta(dashArray);
    const markerShape = getClientMarkerShape(s.client_id);
    const artMeta = articleMapByKey.value.get(s.article_key);
    const localizedName = artMeta ? resolveArticleName(artMeta) : (s.article_name || '-');
    return {
      ...s,
      article_name: localizedName,
      color,
      dashArray,
      svgDash: dashMeta.svgDash,
      dashLabel: dashMeta.label,
      markerShape,
      legendName: `${s.client_name} • ${localizedName}`,
    };
  });
});

const dominantUnit = computed(() => {
  const units = new Set(enrichedSeries.value.map((s) => s.unit).filter(Boolean));
  if (units.size === 1 && units.has('units')) return 'units';
  return 'Kg';
});

const dominantUnitShort = computed(() => unitShortLabel(dominantUnit.value));

const articleStyleLegend = computed(() => {
  const seen = new Map();
  enrichedSeries.value.forEach((s) => {
    if (!seen.has(s.article_key)) {
      seen.set(s.article_key, {
        article_key: s.article_key,
        article_name: s.article_name,
        svgDash: s.svgDash,
        dashLabel: s.dashLabel,
      });
    }
  });
  return Array.from(seen.values());
});

const displayedSeries = computed(() => {
  if (spotlightSeriesKey.value) {
    const match = enrichedSeries.value.filter((s) => s.series_key === spotlightSeriesKey.value);
    if (match.length > 0) return match;
  }
  return enrichedSeries.value;
});

const hasChartData = computed(
  () =>
    selectedArticleKeys.value.length > 0 &&
    selectedClientIds.value.length > 0 &&
    buckets.value.length > 0 &&
    displayedSeries.value.length > 0
);

function toggleSpotlight(seriesKey) {
  spotlightSeriesKey.value = spotlightSeriesKey.value === seriesKey ? null : seriesKey;
}

// ApexCharts Series & Options (Chart 1: WAP)
const wapChartSeries = computed(() =>
  displayedSeries.value.map((s) => ({
    name: s.legendName,
    data: (Array.isArray(s.data) ? s.data : []).map((pt) =>
      pt?.wap === null || pt?.wap === undefined ? null : Math.round(Number(pt.wap) * 100) / 100
    ),
  }))
);

function buildCustomTooltipHtml(dataPointIndex, mode) {
  const dark = isDark.value;
  const bg = dark ? '#131B2E' : '#FFFFFF';
  const border = dark ? 'rgba(255,255,255,0.12)' : 'rgba(15,23,42,0.12)';
  const textPrimary = dark ? '#F8FAFC' : '#0F172A';
  const textMuted = dark ? '#94A3B8' : '#64748B';
  const bucketRow = buckets.value[dataPointIndex];
  const headerLabel = bucketRow ? formatBucketLabel(bucketRow) : '';

  const rowsHtml = displayedSeries.value
    .map((s) => {
      const pt = Array.isArray(s.data) ? s.data[dataPointIndex] : null;
      if (!pt) return '';
      const hasAny =
        (pt.wap !== null && pt.wap !== undefined) ||
        Number(pt.weight || 0) > 0 ||
        Number(pt.total_price || 0) > 0 ||
        Number(pt.ops_count || 0) > 0;
      if (!hasAny) return '';

      const wapTxt = pt.wap !== null && pt.wap !== undefined
        ? `${formatNumber(pt.wap, 2)} ${currency.value}/${unitShortLabel(s.unit)}`
        : '-';
      const weightTxt = formatQtyByUnit(pt.weight || 0, s.unit || 'Kg');
      const priceTxt = formatCurrency(pt.total_price || 0);
      const opsTxt = formatInteger(pt.ops_count || 0);

      const primaryMetric = mode === 'wap'
        ? wapTxt
        : (volumeMetric.value === 'total_price' ? priceTxt : weightTxt);

      return `
        <div style="padding: 6px 0; border-top: 1px solid ${border};">
          <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
            <div style="display:flex; align-items:center; gap:6px; min-width:0;">
              <span style="width:9px; height:9px; border-radius:50%; background:${s.color}; flex-shrink:0; display:inline-block;"></span>
              <span style="font-weight:700; color:${textPrimary}; font-size:12px;">${escHtml(s.client_name)}</span>
              <span style="color:${textMuted}; font-size:11px;">&bull; ${escHtml(s.article_name)}</span>
            </div>
            <span style="font-weight:800; color:${s.color}; font-size:12px; font-variant-numeric:tabular-nums;">${escHtml(primaryMetric)}</span>
          </div>
          <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:3px; padding-left:15px; font-size:11px; color:${textMuted}; font-variant-numeric:tabular-nums;">
            <span>WAP: <strong style="color:${textPrimary};">${escHtml(wapTxt)}</strong></span>
            <span>${escHtml(tLabel('wh_metric_weight', 'Weight'))}: <strong style="color:${textPrimary};">${escHtml(weightTxt)}</strong></span>
            <span>${escHtml(tLabel('total_price', 'Total'))}: <strong style="color:${textPrimary};">${escHtml(priceTxt)}</strong></span>
            <span>Ops: <strong style="color:${textPrimary};">${escHtml(opsTxt)}</strong></span>
          </div>
        </div>
      `;
    })
    .filter(Boolean)
    .join('');

  if (!rowsHtml) {
    return `<div style="padding:8px 12px; background:${bg}; color:${textMuted}; border:1px solid ${border}; border-radius:10px; font-size:12px;">${escHtml(headerLabel)} — ${escHtml(tLabel('no_data', 'No data'))}</div>`;
  }

  return `
    <div style="min-width:260px; max-width:380px; padding:10px 12px; background:${bg}; color:${textPrimary}; border:1px solid ${border}; border-radius:12px; box-shadow:0 10px 25px rgba(0,0,0,0.18);">
      <div style="font-weight:800; font-size:12px; margin-bottom:6px; color:#a21ee5;">${escHtml(headerLabel)}</div>
      ${rowsHtml}
    </div>
  `;
}

const wapChartOptions = computed(() => {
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
    colors: displayedSeries.value.map((s) => s.color),
    stroke: {
      width: 3,
      curve: 'smooth',
      dashArray: displayedSeries.value.map((s) => s.dashArray),
    },
    markers: {
      size: buckets.value.length <= 4 ? 5 : 4,
      shape: displayedSeries.value.map((s) => s.markerShape),
      strokeWidth: 2,
      showNullDataPoints: false,
      hover: { size: 7 },
    },
    dataLabels: { enabled: false },
    grid: {
      borderColor: gridColor,
      strokeDashArray: 4,
    },
    xaxis: {
      categories: bucketCategories.value,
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
        formatter: (val) => (val === null || val === undefined ? '' : `${formatNumber(val, 2)} ${currency.value}`),
      },
    },
    tooltip: {
      theme: dark ? 'dark' : 'light',
      shared: true,
      intersect: false,
      custom: ({ dataPointIndex }) => buildCustomTooltipHtml(dataPointIndex, 'wap'),
    },
    legend: {
      show: false,
    },
  };
});

// ApexCharts Series & Options (Chart 2: Weight / Total Price)
const volumeChartSeries = computed(() =>
  displayedSeries.value.map((s) => ({
    name: s.legendName,
    data: (Array.isArray(s.data) ? s.data : []).map((pt) => {
      const val = volumeMetric.value === 'total_price' ? Number(pt?.total_price || 0) : Number(pt?.weight || 0);
      return Math.round(val * 100) / 100;
    }),
  }))
);

const volumeChartOptions = computed(() => {
  const dark = isDark.value;
  const textColor = dark ? '#CBD5E1' : '#334155';
  const gridColor = dark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(15, 23, 42, 0.08)';
  const isPrice = volumeMetric.value === 'total_price';
  return {
    chart: {
      background: 'transparent',
      foreColor: textColor,
      toolbar: { show: false },
      zoom: { enabled: false },
      fontFamily: 'inherit',
    },
    theme: { mode: dark ? 'dark' : 'light' },
    colors: displayedSeries.value.map((s) => s.color),
    stroke: {
      width: 3,
      curve: 'smooth',
      dashArray: displayedSeries.value.map((s) => s.dashArray),
    },
    markers: {
      size: buckets.value.length <= 4 ? 5 : 4,
      shape: displayedSeries.value.map((s) => s.markerShape),
      strokeWidth: 2,
      showNullDataPoints: false,
      hover: { size: 7 },
    },
    dataLabels: { enabled: false },
    grid: {
      borderColor: gridColor,
      strokeDashArray: 4,
    },
    xaxis: {
      categories: bucketCategories.value,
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
          `${formatNumber(val, 0)} ${isPrice ? currency.value : dominantUnitShort.value}`,
      },
    },
    tooltip: {
      theme: dark ? 'dark' : 'light',
      shared: true,
      intersect: false,
      custom: ({ dataPointIndex }) => buildCustomTooltipHtml(dataPointIndex, 'volume'),
    },
    legend: {
      show: false,
    },
  };
});

// Summary Data Table Rows & Totals
const summaryRows = computed(() => {
  const raw = Array.isArray(analyticsPayload.value?.client_article_summary)
    ? analyticsPayload.value.client_article_summary
    : [];
  return raw.map((row) => {
    const color = getClientColor(row.client_id);
    const dashArray = getArticleDash(row.article_key);
    const dashMeta = getDashMeta(dashArray);
    const artMeta = articleMapByKey.value.get(row.article_key);
    return {
      ...row,
      color,
      dashArray,
      svgDash: dashMeta.svgDash,
      display_article_name: artMeta ? resolveArticleName(artMeta) : (row.article_name || '-'),
      unit: row.unit || 'Kg',
      total_weight: Number(row.total_weight || 0),
      total_price: Number(row.total_price || 0),
      wap: row.wap === null || row.wap === undefined ? null : Number(row.wap),
      min_wap: row.min_wap === null || row.min_wap === undefined ? null : Number(row.min_wap),
      max_wap: row.max_wap === null || row.max_wap === undefined ? null : Number(row.max_wap),
      operations_count: Number(row.operations_count || 0),
      shippings_ops: Number(row.shippings_ops || 0),
      custody_ops: Number(row.custody_ops || 0),
    };
  });
});

const wapFilterColumns = computed(() => [
  {
    key: 'client_name',
    title: tLabel('client', 'Client'),
    align: 'left',
    numeric: false,
    valueGetter: (r) => r.client_name || '-',
  },
  {
    key: 'display_article_name',
    title: tLabel('article', 'Article'),
    align: 'left',
    numeric: false,
    valueGetter: (r) => r.display_article_name || '-',
  },
  {
    key: 'total_weight',
    title: tLabel('total_weight', 'Total Weight'),
    align: 'right',
    numeric: true,
    valueGetter: (r) => formatQtyByUnit(r.total_weight, r.unit),
    numGetter: (r) => Number(r.total_weight || 0),
  },
  {
    key: 'total_price',
    title: tLabel('total_price', 'Total Price'),
    align: 'right',
    numeric: true,
    valueGetter: (r) => formatCurrency(r.total_price),
    numGetter: (r) => Number(r.total_price || 0),
  },
  {
    key: 'wap',
    title: tLabel('wh_period_weighted_wap', 'Weighted Avg WAP'),
    align: 'right',
    numeric: true,
    valueGetter: (r) => formatWapValue(r.wap, r.unit),
    numGetter: (r) => (r.wap === null || r.wap === undefined || !Number.isFinite(Number(r.wap)) ? 0 : Number(r.wap)),
  },
  {
    key: 'min_max',
    title: tLabel('wh_min_max_wap', 'Min / Max WAP'),
    align: 'right',
    numeric: true,
    valueGetter: (r) => (
      r.min_wap !== null && r.max_wap !== null
        ? `${formatNumber(r.min_wap, 2)} – ${formatNumber(r.max_wap, 2)} ${currency.value}`
        : '-'
    ),
    numGetter: (r) => (
      r.max_wap !== null && Number.isFinite(Number(r.max_wap))
        ? Number(r.max_wap)
        : (r.min_wap !== null && Number.isFinite(Number(r.min_wap)) ? Number(r.min_wap) : 0)
    ),
  },
  {
    key: 'operations_count',
    title: tLabel('operations', 'Operations'),
    align: 'right',
    numeric: true,
    valueGetter: (r) => formatInteger(r.operations_count),
    numGetter: (r) => Number(r.operations_count || 0),
  },
]);

const wapWorkerColumns = computed(() => [
  ...wapFilterColumns.value,
  {
    key: '_search_meta',
    title: 'meta',
    filterable: false,
    sortable: false,
    searchable: true,
    valueGetter: (r) => [r.article_name, r.stockable_type, articleTypeLabel(r.stockable_type)].filter(Boolean).join(' '),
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
  rows: summaryRows,
  columns: wapWorkerColumns,
  searchQuery: tableSearch,
  sumKeys: ['total_weight', 'total_price', 'operations_count'],
});

function getWapColTitle(key) {
  const found = wapFilterColumns.value.find((c) => c.key === key);
  return found ? found.title : key;
}

function removeSort(key) {
  colSorts.value = colSorts.value.filter((s) => s.key !== key);
}

function clearTableFiltersAndSearch() {
  tableSearch.value = '';
  clearAllFilters();
}

const tableTotals = computed(() => {
  const totalWeight = Number(workerTotals.value?.total_weight || 0);
  const totalPrice = Number(workerTotals.value?.total_price || 0);
  const totalOps = Number(workerTotals.value?.operations_count || 0);
  let minWap = null;
  let maxWap = null;
  const unitSet = new Set();

  filteredRows.value.forEach((r) => {
    unitSet.add(r.unit || 'Kg');
    if (r.min_wap !== null && Number.isFinite(r.min_wap)) {
      minWap = minWap === null ? r.min_wap : Math.min(minWap, r.min_wap);
    }
    if (r.max_wap !== null && Number.isFinite(r.max_wap)) {
      maxWap = maxWap === null ? r.max_wap : Math.max(maxWap, r.max_wap);
    }
  });

  const weightedWap = totalWeight > 0 ? totalPrice / totalWeight : 0;
  const resolvedUnit = unitSet.size === 1 && unitSet.has('units') ? 'units' : 'Kg';

  return {
    total_weight: totalWeight,
    total_price: totalPrice,
    weighted_wap: weightedWap,
    min_wap: minWap,
    max_wap: maxWap,
    operations_count: totalOps,
    unit: resolvedUnit,
  };
});

// Preset & Granularity Handlers
function applyQuickPreset(preset) {
  activePreset.value = preset;
  const computedDates = computePresetDates(preset);
  dateStart.value = computedDates.startStr;
  dateEnd.value = computedDates.endStr;
  dateRangeModel.value = {
    start: computedDates.startDate,
    end: computedDates.endDate,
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

function selectTopActive() {
  spotlightSeriesKey.value = null;
  if (defaultArticleKeys.value.length > 0) {
    selectedArticleKeys.value = [...defaultArticleKeys.value];
  } else {
    selectedArticleKeys.value = articleOptions.value.slice(0, 2).map((a) => a.key);
  }
  if (defaultClientIds.value.length > 0) {
    selectedClientIds.value = [...defaultClientIds.value];
  } else {
    selectedClientIds.value = clientOptions.value.slice(0, 3).map((c) => Number(c.id));
  }
}

function clearSelection() {
  spotlightSeriesKey.value = null;
  selectedArticleKeys.value = [];
  selectedClientIds.value = [];
  analyticsPayload.value = null;
}

function openArticleWapChart(row) {
  if (!row || !row.stockable_type || !row.stockable_id) return;
  activeWapChartArticle.value = {
    stockable_type: row.stockable_type,
    stockable_id: Number(row.stockable_id),
    name: row.display_article_name || row.article_name,
    article_name: row.display_article_name || row.article_name,
    unit: row.unit || 'Kg',
    effective_wap: row.wap ?? 0,
  };
  activeWapChartClientId.value = row.client_id ? Number(row.client_id) : null;
  wapChartDialogMounted.value = true;
  wapChartDialogOpen.value = true;
}

// API Fetching
async function fetchFilters(applyDefaults = false) {
  if (activeFiltersController) {
    activeFiltersController.abort();
  }
  activeFiltersController = new AbortController();
  filtersLoading.value = true;
  try {
    const resp = await axios.get('/api/warehouses/hub/wap-analytics/filters', {
      signal: activeFiltersController.signal,
    });
    const data = resp?.data || {};
    rawArticles.value = Array.isArray(data.articles) ? data.articles : [];
    rawClients.value = Array.isArray(data.clients) ? data.clients : [];
    defaultArticleKeys.value = Array.isArray(data.default_articles) ? data.default_articles : [];
    defaultClientIds.value = Array.isArray(data.default_client_ids)
      ? data.default_client_ids.map(Number).filter((id) => Number.isFinite(id) && id > 0)
      : [];

    if (applyDefaults) {
      if (selectedArticleKeys.value.length === 0) {
        selectedArticleKeys.value = defaultArticleKeys.value.length > 0
          ? [...defaultArticleKeys.value]
          : rawArticles.value.slice(0, 2).map((a) => a.key);
      }
      if (selectedClientIds.value.length === 0) {
        selectedClientIds.value = defaultClientIds.value.length > 0
          ? [...defaultClientIds.value]
          : rawClients.value.slice(0, 3).map((c) => Number(c.id));
      }
    }
  } catch (err) {
    if (axios.isCancel(err) || err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') {
      return;
    }
    loadError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to load filters');
  } finally {
    filtersLoading.value = false;
  }
}

function buildAnalyticsParams() {
  return {
    articles: [...selectedArticleKeys.value],
    client_ids: [...selectedClientIds.value],
    data_source: dataSource.value || 'all',
    date_start: dateStart.value,
    date_end: dateEnd.value,
    granularity: granularity.value || 'monthly',
  };
}

async function fetchAnalytics(bypassCache = false) {
  if (!selectedArticleKeys.value.length || !selectedClientIds.value.length) {
    analyticsPayload.value = null;
    hasLoadedOnce.value = true;
    loadError.value = '';
    return;
  }

  const params = buildAnalyticsParams();
  const cacheKey = JSON.stringify(params);

  if (!bypassCache && analyticsCache.has(cacheKey)) {
    analyticsPayload.value = analyticsCache.get(cacheKey);
    hasLoadedOnce.value = true;
    loadError.value = '';
    return;
  }

  if (activeAnalyticsController) {
    activeAnalyticsController.abort();
  }
  activeAnalyticsController = new AbortController();
  analyticsLoading.value = true;
  loadError.value = '';

  try {
    const resp = await axios.get('/api/warehouses/hub/wap-analytics', {
      params,
      signal: activeAnalyticsController.signal,
    });
    const data = resp?.data || {};
    analyticsCache.set(cacheKey, data);
    analyticsPayload.value = data;
    hasLoadedOnce.value = true;
    wsStale.value = false;
  } catch (err) {
    if (axios.isCancel(err) || err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') {
      return;
    }
    loadError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to load WAP analytics');
  } finally {
    analyticsLoading.value = false;
  }
}

function scheduleAnalyticsFetch(delay = 160, bypassCache = false) {
  if (fetchDebounceTimer) {
    clearTimeout(fetchDebounceTimer);
  }
  fetchDebounceTimer = setTimeout(() => {
    fetchAnalytics(bypassCache);
  }, delay);
}

async function forceRefresh() {
  analyticsCache.clear();
  wapRefreshVersion.value += 1;
  await fetchFilters(false);
  await fetchAnalytics(true);
}

function exportSummaryCsv() {
  if (!filteredRows.value.length) return;
  const headers = [
    tLabel('client', 'Client'),
    tLabel('article', 'Article'),
    tLabel('category', 'Category'),
    tLabel('total_weight', 'Total Weight'),
    `${tLabel('total_price', 'Total Price')} (${currency.value})`,
    `${tLabel('wh_period_weighted_wap', 'Weighted Avg WAP')} (${currency.value})`,
    `${tLabel('wh_min_max_wap', 'Min / Max WAP')} (${currency.value})`,
    tLabel('operations', 'Operations'),
  ];
  const rows = filteredRows.value.map((r) => [
    r.client_name || '',
    r.display_article_name || '',
    articleTypeLabel(r.stockable_type),
    `${r.total_weight} ${unitDisplayLabel(r.unit)}`,
    r.total_price,
    r.wap ?? '',
    r.min_wap !== null && r.max_wap !== null ? `${r.min_wap} - ${r.max_wap}` : '',
    r.operations_count,
  ]);
  exportRowsToCsv({
    headers,
    rows,
    filename: `warehouse_wap_analytics_${dateStart.value}_${dateEnd.value}.csv`,
  });
}

// Watchers (Safe array guards on every prev/next comparison)
watch(
  [
    () => [...(Array.isArray(selectedArticleKeys.value) ? selectedArticleKeys.value : [])],
    () => [...(Array.isArray(selectedClientIds.value) ? selectedClientIds.value : [])],
    dataSource,
    dateStart,
    dateEnd,
    granularity,
  ],
  (nextVals, prevVals) => {
    const safePrev = Array.isArray(prevVals) ? prevVals : [];
    const nextArts = Array.isArray(nextVals?.[0]) ? nextVals[0] : [];
    const prevArts = Array.isArray(safePrev[0]) ? safePrev[0] : [];
    const nextClients = Array.isArray(nextVals?.[1]) ? nextVals[1] : [];
    const prevClients = Array.isArray(safePrev[1]) ? safePrev[1] : [];

    if (
      spotlightSeriesKey.value &&
      (nextArts.join(',') !== prevArts.join(',') || nextClients.join(',') !== prevClients.join(','))
    ) {
      spotlightSeriesKey.value = null;
    }

    scheduleAnalyticsFetch(150, false);
  }
);

// WebSocket Real-Time Sync (hubVersion + mitt model-changed)
const bufferedSyncModels = new Map();
let wsBound = false;

function flushWsUpdates() {
  wsCoalesceTimer = null;
  const parts = [];
  bufferedSyncModels.forEach((count, model) => {
    parts.push(count > 1 ? `${model} ×${count}` : model);
  });
  bufferedSyncModels.clear();

  analyticsCache.clear();
  wapRefreshVersion.value += 1;
  wsStale.value = false;

  fetchFilters(false);
  fetchAnalytics(true);

  triggerSummarySnackbar({
    title: tLabel('wh_wap_realtime_updated', 'WAP analytics synchronized in real time'),
    message: parts.length ? parts.join(', ') : tLabel('wh_realtime_updated', 'Warehouse data updated in real time'),
    color: '#a21ee5',
    icon: 'mdi-sync',
  });
}

function scheduleWsSync(modelLabel = 'WarehouseBalance') {
  bufferedSyncModels.set(modelLabel, (bufferedSyncModels.get(modelLabel) || 0) + 1);
  if (wsCoalesceTimer) clearTimeout(wsCoalesceTimer);
  wsCoalesceTimer = setTimeout(flushWsUpdates, 900);
}

function onWsModelChanged(eventData) {
  if (!eventData || !eventData.model || !WAP_SYNC_MODELS.has(eventData.model)) return;
  suppressNextHubVersionWatch = true;
  scheduleWsSync(eventData.model);
}

watch(
  () => warehouseStore.hubVersion,
  (nextVer, prevVer) => {
    if (prevVer === undefined || nextVer === prevVer) return;
    if (suppressNextHubVersionWatch) {
      suppressNextHubVersionWatch = false;
      return;
    }
    scheduleWsSync('WarehouseHub');
  }
);

function bindWs() {
  warehouseStore.initSync();
  clientStore.initSync();
  if (wsBound) return;
  wsBound = true;
  mitt.on('model-changed', onWsModelChanged);
}

function unbindWs() {
  if (!wsBound) return;
  wsBound = false;
  mitt.off('model-changed', onWsModelChanged);
}

onMounted(async () => {
  bindWs();
  await fetchFilters(true);
  await fetchAnalytics(false);
});

onActivated(() => {
  bindWs();
  if (wsStale.value) {
    forceRefresh();
  }
});

onBeforeUnmount(() => {
  unbindWs();
  if (fetchDebounceTimer) clearTimeout(fetchDebounceTimer);
  if (wsCoalesceTimer) clearTimeout(wsCoalesceTimer);
  if (activeAnalyticsController) activeAnalyticsController.abort();
  if (activeFiltersController) activeFiltersController.abort();
  closeSummarySnackbar();
});
</script>

<style scoped>
.wh-wap-shell {
  background: transparent;
  font-family: inherit;
  padding: 16px 20px 28px;
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.wh-wap-hero {
  background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);
  border-radius: 18px;
  padding: 16px 22px;
  color: #ffffff;
  box-shadow: 0 10px 28px -10px rgba(162, 30, 229, 0.45);
}

.wh-wap-hero-icon {
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  border-radius: 14px;
  width: 46px;
  height: 46px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.wh-wap-hero-title {
  font-size: 1.25rem;
  font-weight: 800;
  letter-spacing: -0.02em;
  line-height: 1.2;
  color: #ffffff;
}

.wh-wap-hero-sub {
  opacity: 0.9;
  font-size: 0.8rem;
}

.wh-live-chip {
  border-color: rgba(255, 255, 255, 0.45) !important;
}

.wh-pulse-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background-color: #69F0AE;
  display: inline-block;
  animation: whWapPulse 1.8s infinite;
}

@keyframes whWapPulse {
  0% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(105, 240, 174, 0.7);
  }
  70% {
    transform: scale(1.15);
    box-shadow: 0 0 0 7px rgba(105, 240, 174, 0);
  }
  100% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(105, 240, 174, 0);
  }
}

.wh-wap-card,
.wh-calendar-popover {
  border-radius: 16px !important;
}

.wh-wap-filter-card {
  border-color: rgba(162, 30, 229, 0.18) !important;
}

.wh-wap-date-input :deep(input) {
  cursor: pointer;
}

.wh-client-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}

.wh-wap-kpi-card {
  transition: transform 0.18s ease, box-shadow 0.18s ease;
}

.wh-wap-kpi-card:hover {
  transform: translateY(-2px);
}

.wh-wap-kpi-title {
  line-height: 1.3;
  letter-spacing: 0.04em;
}

.wh-wap-kpi-value {
  font-size: clamp(1.05rem, 1.35vw, 1.42rem);
  font-weight: 800;
  line-height: 1.25;
  white-space: nowrap;
  width: 100%;
}

.wh-wap-kpi-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.wh-style-guide-pill {
  padding: 2px 10px;
  border-radius: 9999px;
  background: rgba(15, 23, 42, 0.04);
  border: 1px solid rgba(15, 23, 42, 0.08);
}

.wh-dark-root .wh-style-guide-pill {
  background: rgba(255, 255, 255, 0.06);
  border-color: rgba(255, 255, 255, 0.12);
}

.wh-series-chip {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 5px 12px;
  border-radius: 9999px;
  border: 1px solid rgba(15, 23, 42, 0.12);
  background: rgba(15, 23, 42, 0.025);
  color: inherit;
  font-size: 12px;
  cursor: pointer;
  transition: all 0.16s ease;
}

.wh-series-chip:hover {
  border-color: var(--series-color);
  background: rgba(162, 30, 229, 0.06);
  transform: translateY(-1px);
}

.wh-series-chip--active {
  border-color: var(--series-color);
  box-shadow: 0 0 0 2px rgba(162, 30, 229, 0.18);
  background: rgba(162, 30, 229, 0.08);
}

.wh-series-chip--dimmed {
  opacity: 0.45;
}

.wh-dark-root .wh-series-chip {
  border-color: rgba(255, 255, 255, 0.12);
  background: rgba(255, 255, 255, 0.04);
}

.wh-chart-empty {
  min-height: 340px;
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

.wh-wap-search-wrap {
  width: 240px;
  min-width: 180px;
}

.wh-wap-table-wrap {
  max-height: 480px;
  overflow: auto;
  position: relative;
}

.wh-wap-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 13px;
}

.wh-wap-table thead th {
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
  border-bottom: 1px solid rgba(162, 30, 229, 0.22);
  white-space: nowrap;
}

.wh-wap-filter-strip {
  background: rgba(162, 30, 229, 0.05);
}

.wh-dark-root .wh-wap-filter-strip {
  background: rgba(162, 30, 229, 0.1);
}

.wh-wap-th-inner {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  width: 100%;
}

.wh-wap-th-title {
  cursor: pointer;
  user-select: none;
  transition: color 140ms ease;
}

.wh-wap-th-title:hover {
  color: #a21ee5;
}

.wh-wap-sort-btn {
  min-width: 0 !important;
  padding: 0 !important;
}

.sort-badge {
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

.wh-wap-table-wrap--dark .wh-wap-table thead th {
  background: #162032;
  color: #cbd5e1;
  border-bottom: 1px solid rgba(255, 255, 255, 0.1);
}

.wh-wap-table tbody td {
  padding: 9px 12px;
  border-bottom: 1px solid rgba(15, 23, 42, 0.06);
  vertical-align: middle;
}

.wh-wap-table-wrap--dark .wh-wap-table tbody td {
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}

.wh-wap-table-row {
  transition: background-color 140ms ease;
}

.wh-wap-table-row:hover {
  background: rgba(162, 30, 229, 0.045);
}

.wh-wap-table-row--spotlight {
  background: rgba(162, 30, 229, 0.08);
}

.wh-table-series-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 8px;
  border-radius: 9999px;
  border: 1px solid rgba(162, 30, 229, 0.18);
  background: transparent;
  cursor: pointer;
  transition: background-color 150ms ease, border-color 150ms ease;
}

.wh-table-series-btn:hover {
  background: rgba(162, 30, 229, 0.08);
  border-color: #a21ee5;
}

.wh-wap-trend-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 3px 10px;
  border-radius: 9999px;
  border: 1px solid rgba(162, 30, 229, 0.24);
  background: rgba(162, 30, 229, 0.07);
  color: #a21ee5;
  font-weight: 700;
  font-size: 12px;
  cursor: pointer;
  transition: all 150ms ease;
}

.wh-wap-trend-btn:hover {
  background: #a21ee5;
  color: #ffffff;
  border-color: #a21ee5;
}

.wh-wap-trend-btn:hover :deep(.v-icon) {
  color: #ffffff !important;
}

.wh-dark-root .wh-wap-trend-btn {
  background: rgba(162, 30, 229, 0.16);
  color: #e9d5ff;
  border-color: rgba(162, 30, 229, 0.38);
}

/* Display Density Styles */
.density-comfortable .wh-wap-table thead th {
  padding: 12px 14px;
}

.density-comfortable .wh-wap-table tbody td {
  padding: 12px 14px;
  font-size: 13px;
}

.density-compact .wh-wap-table thead th {
  padding: 9px 10px;
}

.density-compact .wh-wap-table tbody td {
  padding: 8px 10px;
  font-size: 12px;
}

.density-dense .wh-wap-table thead th {
  padding: 6px 8px;
  font-size: 10px;
}

.density-dense .wh-wap-table tbody td {
  padding: 4px 8px;
  font-size: 11px;
}

.density-dense .v-chip {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 6px !important;
}

.density-dense .wh-wap-trend-btn {
  padding: 2px 7px;
  font-size: 11px;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
  font-feature-settings: "tnum" 1;
}

@media (max-width: 768px) {
  .wh-wap-shell {
    padding: 12px 12px 20px;
  }
  .wh-wap-hero {
    padding: 14px 16px;
  }
  .wh-wap-hero-title {
    font-size: 1.08rem;
  }
}
</style>
